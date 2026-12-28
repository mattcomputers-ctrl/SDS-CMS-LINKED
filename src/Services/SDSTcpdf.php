<?php

declare(strict_types=1);

namespace SDS\Services;

/**
 * SDSTcpdf — Thin TCPDF subclass for SDS PDF rendering.
 *
 * - Header with logo + translated document title on the first page only
 *   (pages 2+ have no header; PDFService::buildPdf() lowers the top margin
 *   after page 1 so later pages start at the normal margin — audit #41)
 * - Footer with product code, page number, and revision date on every page
 * - No "Powered by TCPDF" meta link on the last page (audit #41)
 */
class SDSTcpdf extends \TCPDF
{
    /** @var float Height (mm) of the page 1 header band: logo + title, above the separator line. */
    private const HEADER_HEIGHT = 16;

    /** @var float Widest a header logo prints (mm), about 2". */
    private const LOGO_WIDTH = 51;

    /** @var string Absolute filesystem path to the header logo image. */
    protected string $absoluteLogoPath = '';

    /** @var string Product code shown in the footer. */
    protected string $footerProductCode = '';

    /** @var string Version / effective date text shown in the footer (prefix included). */
    protected string $footerRevisionDate = '';

    /** @var array Translated document-level strings. */
    protected array $documentStrings = [];

    /** @var array<string, float> Cell paddings (T, R, B, L) the document was created with. */
    protected array $defaultCellPaddings = [];

    /**
     * Same signature as TCPDF::__construct(). TCPDF re-enables its
     * "Powered by TCPDF (www.tcpdf.org)" last-page link INSIDE its
     * constructor, so a property default cannot switch it off — it has to
     * be cleared after the parent has run (audit #41).
     */
    public function __construct($orientation = 'P', $unit = 'mm', $format = 'A4', $unicode = true, $encoding = 'UTF-8', $diskcache = false, $pdfa = false)
    {
        parent::__construct($orientation, $unit, $format, $unicode, $encoding, $diskcache, $pdfa);
        // TCPDF 6 only: TCPDF 7 (the tc-lib-pdf facade) adds no such link and
        // has no such property (assigning it would create a dynamic property).
        if (property_exists($this, 'tcpdflink')) {
            $this->tcpdflink = false;
        }
        $this->defaultCellPaddings = $this->getCellPaddings();
    }

    public function setAbsoluteLogoPath(string $path): void
    {
        $this->absoluteLogoPath = $path;
    }

    public function setFooterInfo(string $productCode, string $revisionDate): void
    {
        $this->footerProductCode = $productCode;
        $this->footerRevisionDate = $revisionDate;
    }

    public function setDocumentStrings(array $strings): void
    {
        $this->documentStrings = $strings;
    }

    /**
     * Header — first page only: logo (left) + document title (right).
     *
     * Pages 2+ draw nothing here. Their top margin is NOT adjusted from this
     * method: TCPDF records tMargin in pagedim[] before Header() runs and
     * setPage() restores it from there, so a switch made here is one page
     * late on a MultiCell page break. PDFService::buildPdf() sets the
     * continuation margin once, right after the first AddPage() (audit #41).
     */
    public function Header(): void // @phpcs:ignore
    {
        // Only show header on first page
        if ($this->getPage() > 1) {
            return;
        }

        if (!$this->print_header) {
            return;
        }

        // TCPDF 6 restores its default graphic state here; TCPDF 7 draws
        // headers in their own state and has no setGraphicVars().
        if (method_exists($this, 'setGraphicVars')) {
            $this->setGraphicVars($this->default_graphic_vars);
        } else {
            // What that reset gives the title on TCPDF 6: black text (TCPDF
            // 7 draws the headers when the document is closed, in the last
            // colour the body used) and the default cell padding (1 mm left
            // and right, which keeps the right-aligned title 1 mm inside the
            // margin; TCPDF 7 starts headers with none) (2026-12-15).
            $this->SetTextColor(0, 0, 0);
            $p = $this->defaultCellPaddings;
            $this->setCellPaddings($p['L'], $p['T'], $p['R'], $p['B']);
        }

        // getOriginalMargins(): TCPDF 7 maps $this->original_lMargin to the
        // current margin, which a body indent at the page break would move.
        $orig = $this->getOriginalMargins();
        $leftMargin = (float) $orig['left'];
        $rightMargin = (float) $orig['right'];
        $pageWidth = $this->getPageWidth();
        $topY = $this->getHeaderMargin();

        // The header band height (logo + title area before the separator line)
        $headerHeight = self::HEADER_HEIGHT;

        // Document title — right-aligned, vertically centered in header band
        $docTitle = SDSDocumentStrings::resolve($this->documentStrings, 'title');
        $this->SetFont('helvetica', 'B', 14);
        $titleCellH = 6; // approximate text height at 14pt
        $titleY = $topY + ($headerHeight - $titleCellH) / 2;
        $this->SetY($titleY);
        $this->SetX($leftMargin);
        $this->Cell($pageWidth - $leftMargin - $rightMargin, $titleCellH, $docTitle, 0, 1, 'R');

        // Logo — inside the header band, at the left margin
        if ($this->absoluteLogoPath !== '' && file_exists($this->absoluteLogoPath)) {
            $imgType = strtolower(pathinfo($this->absoluteLogoPath, PATHINFO_EXTENSION));

            if ($imgType === 'svg') {
                $this->ImageSVG($this->absoluteLogoPath, $leftMargin, $topY + 1, self::LOGO_WIDTH, 0);
            } else {
                [$logoWidth, $logoHeight, $logoDown] = self::logoBox($this->absoluteLogoPath);
                $this->Image($this->absoluteLogoPath, $leftMargin, $topY + $logoDown, $logoWidth, $logoHeight);
            }
        }

        // Separator line below header band
        $this->SetLineWidth(0.3);
        $this->SetDrawColor(0, 51, 102);
        $lineY = $topY + $headerHeight + 2;
        $this->Line($leftMargin, $lineY, $pageWidth - $rightMargin, $lineY);
    }

    /**
     * Width and height (mm) a logo file prints at, and how far below the top
     * of the header band: 51 mm wide when it then ends above the separator
     * line, as before; a taller one (square or upright: a private label manufacturer's, owner
     * 2026-12-28) as tall as the band and narrower, its shape kept, so it
     * never runs over the separator line and Section 1.
     *
     * @return array{0: float, 1: float, 2: float} height 0 = TCPDF works it out (size unreadable)
     */
    public static function logoBox(string $file): array
    {
        $size = @getimagesize($file);
        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            return [self::LOGO_WIDTH, 0.0, 1.0];
        }
        $height = self::LOGO_WIDTH * $size[1] / $size[0];
        // The line is 2 mm below the band, 0.3 mm thick.
        if (1.0 + $height <= self::HEADER_HEIGHT + 2 - 0.15) {
            return [self::LOGO_WIDTH, $height, 1.0];
        }
        return [self::HEADER_HEIGHT * $size[0] / $size[1], self::HEADER_HEIGHT, 0.0];
    }

    /**
     * Footer — every page: product code (left), page number (center), version / effective date (right).
     */
    public function Footer(): void // @phpcs:ignore
    {
        // TCPDF 6 starts every footer with no cell padding; TCPDF 7 would
        // keep the padding Header() restores on page 1 (2026-12-15).
        $this->setCellPadding(0);

        // Position 15 mm from the bottom
        $this->SetY(-15);

        $this->SetFont('helvetica', '', 8);
        $this->SetTextColor(0, 0, 0);

        // getOriginalMargins(): TCPDF 7 maps $this->original_lMargin to the
        // current margin, which a body indent at the page break would move.
        $orig = $this->getOriginalMargins();
        $leftMargin = (float) $orig['left'];
        $rightMargin = (float) $orig['right'];
        $pageWidth = $this->getPageWidth();
        $cellWidth = ($pageWidth - $leftMargin - $rightMargin) / 3;

        // Separator line above footer
        $this->SetLineWidth(0.2);
        $this->SetDrawColor(150, 150, 150);
        $this->Line($leftMargin, $this->GetY(), $pageWidth - $rightMargin, $this->GetY());
        $this->Ln(1);

        $y = $this->GetY();

        // Product code — left
        $this->SetX($leftMargin);
        $this->Cell($cellWidth, 5, $this->footerProductCode, 0, 0, 'L');

        // Page number — center (translated)
        $pageTxt = SDSDocumentStrings::resolve($this->documentStrings, 'page') . ' '
                 . $this->getAliasNumPage() . ' '
                 . SDSDocumentStrings::resolve($this->documentStrings, 'page_of') . ' '
                 . $this->getAliasNbPages();
        $this->Cell($cellWidth, 5, $pageTxt, 0, 0, 'C');

        // Version / effective date — right. PDFService::footerRevision() composes
        // the whole text (prefix included) so a draft prints without "Rev.".
        $this->Cell($cellWidth, 5, $this->footerRevisionDate, 0, 0, 'R');
    }
}
