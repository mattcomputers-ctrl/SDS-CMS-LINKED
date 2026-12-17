<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\App;

/**
 * ReportPDFService — Generates professional HAP/VOC shipping report PDFs.
 *
 * Uses TCPDF to produce a clean, branded report with shipping detail,
 * totals, HAPs breakdown, and SARA 313 breakdown sections.
 */
class ReportPDFService
{
    private const MARGIN_LEFT   = 15;
    private const MARGIN_TOP    = 20;
    private const MARGIN_RIGHT  = 15;
    private const MARGIN_BOTTOM = 20;

    /** Navy blue used for headers and accents. */
    private const COLOR_NAVY = [0, 51, 102];

    /** Light grey for table header backgrounds. */
    private const COLOR_LIGHT_GREY = [235, 235, 235];

    /** Alternate row shading. */
    private const COLOR_ZEBRA = [245, 247, 250];

    /** @var string Configurable disclaimer text. */
    private string $disclaimer = '';

    /**
     * Generate the PDF and return its content as a string.
     *
     * @param  array  $reportData  Output from ReportController::buildReportData()
     * @param  string $disclaimer  Optional disclaimer text (from admin settings)
     * @return string              Raw PDF bytes
     */
    public function generate(array $reportData, string $disclaimer = ''): string
    {
        $reportData = self::utf8($reportData);
        $this->disclaimer = self::utf8($disclaimer);

        $pdf = new \TCPDF('L', 'mm', 'LETTER', true, 'UTF-8');
        $this->plainPageNumbers($pdf);

        $pdf->SetCreator('SDS System');
        $pdf->SetAuthor(App::config('company.name', 'SDS System'));
        $pdf->SetTitle('Regulatory Report');
        $pdf->SetSubject('Regulatory Report — ' . $reportData['customer_value']);

        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->setFooterFont(['helvetica', '', 8]);
        $pdf->SetMargins(self::MARGIN_LEFT, self::MARGIN_TOP, self::MARGIN_RIGHT);
        $pdf->SetAutoPageBreak(true, self::MARGIN_BOTTOM);

        // Custom footer
        $pdf->setFooterData(self::COLOR_NAVY, [150, 150, 150]);

        $pdf->AddPage();

        $this->renderTitleBlock($pdf, $reportData);
        $this->renderShippingTable($pdf, $reportData);
        $this->renderHAPBreakdown($pdf, $reportData['hap_breakdown']);
        $this->renderSARABreakdown($pdf, $reportData['sara_breakdown']);
        $this->renderFooterNote($pdf);
        $this->renderGeneratedTimestamp($pdf);

        return $pdf->Output('', 'S');
    }

    /**
     * Generate the IL EPA Ross Calculation report PDF (portrait).
     *
     * @param array $data Output from ReportController::buildRossData()
     */
    public function generateRoss(array $data, string $disclaimer = ''): string
    {
        $data = self::utf8($data);
        $this->disclaimer = self::utf8($disclaimer);

        $pdf = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8');
        $this->plainPageNumbers($pdf);
        $pdf->SetCreator('SDS System');
        $pdf->SetAuthor(App::config('company.name', 'SDS System'));
        $pdf->SetTitle('IL EPA Ross Calculation Report');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->setFooterFont(['helvetica', '', 8]);
        $pdf->SetMargins(self::MARGIN_LEFT, self::MARGIN_TOP, self::MARGIN_RIGHT);
        $pdf->SetAutoPageBreak(true, self::MARGIN_BOTTOM);
        $pdf->setFooterData(self::COLOR_NAVY, [150, 150, 150]);
        $pdf->AddPage();

        $logoPath = $this->resolveLogoPath();
        if ($logoPath !== '') {
            $imgType = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
            if ($imgType === 'svg') {
                $pdf->ImageSVG($logoPath, self::MARGIN_LEFT, $pdf->GetY(), 45, 0);
            } else {
                $pdf->Image($logoPath, self::MARGIN_LEFT, $pdf->GetY(), 45);
            }
            $pdf->Ln(16);
        }

        $pdf->SetFont('helvetica', 'B', 16);
        $pdf->SetFillColor(...self::COLOR_NAVY);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell(0, 10, 'IL EPA Ross Calculation Report', 0, 1, 'C', true);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Ln(4);

        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell(35, 6, 'Date Range:', 0, 0);
        $pdf->SetFont('helvetica', '', 10);
        $pdf->Cell(0, 6, $data['date_from'] . '  to  ' . $data['date_to'] . '  (all customers)', 0, 1);
        $pdf->Ln(4);

        $this->sectionHeading($pdf, 'Totals');
        $pdf->SetFont('helvetica', '', 10);
        $summaryRows = [
            ['Total lbs Produced', number_format($data['total_lbs'], 2)],
            ['Total lbs VOC', number_format($data['voc_lbs'], 2)],
            ['Total lbs HAP', number_format($data['hap_lbs'], 2)],
        ];
        foreach ($summaryRows as $r) {
            $pdf->Cell(90, 7, $r[0], 1, 0, 'L');
            $pdf->Cell(60, 7, $r[1], 1, 1, 'R');
        }
        $pdf->Ln(4);

        $this->sectionHeading($pdf, 'Emission Factors');
        $pdf->SetFont('helvetica', '', 9);
        $pdf->MultiCell(0, 5,
            'Emission factors developed from source testing data published by the National Association of '
            . 'Printing Ink Manufacturers (NAPIM). Calculation uses ' . $data['mixing_ops'] . ' mixing operation(s) at '
            . number_format($data['mixing_factor'], 4) . ' lb/lb and ' . $data['milling_ops'] . ' milling operation(s) at '
            . number_format($data['milling_factor'], 4) . ' lb/lb, for a combined factor of '
            . number_format($data['factor'], 4) . ' lb/lb.',
            0, 'L');
        $pdf->Ln(4);

        $this->sectionHeading($pdf, 'Calculated Emissions');
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->SetFillColor(...self::COLOR_NAVY);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell(90, 8, 'Calculated VOC Emissions (lbs)', 1, 0, 'L', true);
        $pdf->Cell(60, 8, number_format($data['voc_emissions'], 2), 1, 1, 'R', true);
        $pdf->Cell(90, 8, 'Calculated HAP Emissions (lbs)', 1, 0, 'L', true);
        $pdf->Cell(60, 8, number_format($data['hap_emissions'], 2), 1, 1, 'R', true);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Ln(6);

        if (!empty($data['detail'])) {
            $this->sectionHeading($pdf, 'Consumption Detail');
            $dw = [30, 58, 24, 17, 17, 17, 17]; // = 180 usable portrait width
            $dHeaders = ['Item Code', 'Description', 'Qty (lbs)', 'VOC %wt', 'HAP %wt', 'lbs VOC', 'lbs HAP'];
            $renderDetailHeader = function () use ($pdf, $dw, $dHeaders): void {
                $pdf->SetFont('helvetica', 'B', 7);
                $pdf->SetFillColor(...self::COLOR_LIGHT_GREY);
                $pdf->SetDrawColor(180, 180, 180);
                foreach ($dHeaders as $i => $h) {
                    $pdf->Cell($dw[$i], 6, $h, 1, 0, 'C', true);
                }
                $pdf->Ln();
                $pdf->SetFont('helvetica', '', 7);
            };
            $renderDetailHeader();
            $rowIdx = 0;
            foreach ($data['detail'] as $dl) {
                $fill = ($rowIdx % 2 === 1);
                if ($fill) {
                    $pdf->SetFillColor(...self::COLOR_ZEBRA);
                }

                // Wrap long descriptions/codes — row height grows to fit.
                // PdfTextMetrics: TCPDF 7's getStringHeight() only estimates
                // and under-counts wrapped lines, so a wrapped description
                // printed over the next row (2026-12-15); TCPDF 6 unchanged.
                // An all-digit internal code ("5545") arrives as an int (PHP
                // array key in ReportController::buildRossData()).
                $code = (string) $dl['code'];
                $desc = (string) $dl['desc'];
                $rowH = max(
                    5,
                    PdfTextMetrics::stringHeight($pdf, $dw[0], $code, 1),
                    PdfTextMetrics::stringHeight($pdf, $dw[1], $desc, 1)
                );

                if ($pdf->GetY() + $rowH > $pdf->getPageHeight() - self::MARGIN_BOTTOM) {
                    $pdf->AddPage();
                    $renderDetailHeader();
                }

                $this->detailCell($pdf, $dw[0], $rowH, $code, $fill);
                $this->detailCell($pdf, $dw[1], $rowH, $desc, $fill);
                $pdf->MultiCell($dw[2], $rowH, number_format($dl['lbs'], 2), 1, 'R', $fill, 0);
                $pdf->MultiCell($dw[3], $rowH, number_format($dl['voc_pct'], 2), 1, 'R', $fill, 0);
                $pdf->MultiCell($dw[4], $rowH, number_format($dl['hap_pct'], 2), 1, 'R', $fill, 0);
                $pdf->MultiCell($dw[5], $rowH, number_format($dl['voc_lbs'], 2), 1, 'R', $fill, 0);
                $pdf->MultiCell($dw[6], $rowH, number_format($dl['hap_lbs'], 2), 1, 'R', $fill, 1);
                $rowIdx++;
            }
            $pdf->Ln(6);
        }

        if (!empty($data['missing'])) {
            $this->sectionHeading($pdf, 'Items Missing Raw Material Data');
            $pdf->SetFont('helvetica', '', 8);
            $pdf->MultiCell(0, 5, 'The following items were consumed in the period but could not be included in the VOC/HAP totals because raw material data is missing:', 0, 'L');
            foreach ($data['missing'] as $code => $desc) {
                $pdf->Cell(0, 5, $code . ($desc !== '' ? ' — ' . $desc : ''), 0, 1);
            }
            $pdf->Ln(4);
        }

        $this->renderFooterNote($pdf);
        $this->renderGeneratedTimestamp($pdf);

        return $pdf->Output('', 'S');
    }

    /**
     * Generate the Prop 65 shipping report PDF and return raw bytes.
     *
     * @param array  $data  Output from ReportController::buildProp65Data()
     * @param string $disclaimer
     */
    public function generateProp65(array $data, string $disclaimer = ''): string
    {
        $data = self::utf8($data);
        $this->disclaimer = self::utf8($disclaimer);

        $pdf = new \TCPDF('L', 'mm', 'LETTER', true, 'UTF-8');
        $this->plainPageNumbers($pdf);
        $pdf->SetCreator('SDS System');
        $pdf->SetAuthor(App::config('company.name', 'SDS System'));
        $pdf->SetTitle('California Prop 65 Shipping Report');
        $pdf->SetSubject('Prop 65 Report — ' . $data['customer_value']);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->setFooterFont(['helvetica', '', 8]);
        $pdf->SetMargins(self::MARGIN_LEFT, self::MARGIN_TOP, self::MARGIN_RIGHT);
        $pdf->SetAutoPageBreak(true, self::MARGIN_BOTTOM);
        $pdf->setFooterData(self::COLOR_NAVY, [150, 150, 150]);
        $pdf->AddPage();

        // Title block (same layout as the regulatory report)
        $logoPath = $this->resolveLogoPath();
        if ($logoPath !== '') {
            $imgType = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
            if ($imgType === 'svg') {
                $pdf->ImageSVG($logoPath, self::MARGIN_LEFT, $pdf->GetY(), 45, 0);
            } else {
                $pdf->Image($logoPath, self::MARGIN_LEFT, $pdf->GetY(), 45);
            }
            $pdf->Ln(16);
        }

        $pdf->SetFont('helvetica', 'B', 16);
        $pdf->SetFillColor(...self::COLOR_NAVY);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell(0, 10, 'California Prop 65 Shipping Report', 0, 1, 'C', true);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Ln(4);

        $labelW = 35;
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell($labelW, 6, 'Customer:', 0, 0);
        $pdf->SetFont('helvetica', '', 10);
        $pdf->Cell(0, 6, $data['customer_value'], 0, 1);
        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell($labelW, 6, 'Date Range:', 0, 0);
        $pdf->SetFont('helvetica', '', 10);
        $pdf->Cell(0, 6, $data['date_from'] . '  to  ' . $data['date_to'], 0, 1);
        $pdf->Ln(4);

        $pdf->SetDrawColor(...self::COLOR_NAVY);
        $pdf->SetLineWidth(0.4);
        $pdf->Line(self::MARGIN_LEFT, $pdf->GetY(), $pdf->getPageWidth() - self::MARGIN_RIGHT, $pdf->GetY());
        $pdf->Ln(4);

        if (empty($data['rows'])) {
            $pdf->SetFont('helvetica', '', 10);
            $pdf->Cell(0, 8, 'No shipped item has a raw material that lists a Prop 65 chemical for this period.', 0, 1);
        } else {
            // Main table — one row per shipped item per Prop 65 chemical its
            // raw materials list (owner, 2026-12-16: auto-detected from the
            // composition or a manual entry), with the SDS column.
            $this->sectionHeading($pdf, 'Shipped Items Whose Raw Materials List a Prop 65 Chemical');
            $pdf->SetFont('helvetica', '', 7);
            $pdf->MultiCell(0, 4, 'SDS Prop 65 Warning: "Yes" when the item\'s SDS names the chemical in its Prop 65 warning, otherwise why not '
                . '(for example below 0.01% in the product, or carbon black / titanium dioxide bound in a liquid).', 0, 'L');
            // The CSV's "Concentration:" line.
            $pdf->MultiCell(0, 4, 'Conc.: ' . Prop65TraceService::reportConcentrationNote(isset($data['trace_threshold']) ? (float) $data['trace_threshold'] : null), 0, 'L');
            $pdf->Ln(1);

            // Owner, 2026-12-17: no Raw Material(s) Listing It column; its 34 mm went to the
            // text columns, so no column is narrower than before (= 249 usable landscape width):
            // "at least 12.3456%" fits Conc., "cancer, developmental" fits Toxicity on one line.
            $w = [26, 50, 18, 46, 19, 28, 22, 40];
            // The CSV's column names (docs/operations.md); long ones wrap onto two lines.
            $headers = ['Item', 'Description', 'Total Qty (lbs)', 'Prop 65 Chemical', 'CAS Number', 'Toxicity', 'Conc.', 'SDS Prop 65 Warning'];

            $renderHeader = function () use ($pdf, $w, $headers): void {
                $pdf->SetFont('helvetica', 'B', 7);
                $pdf->SetFillColor(...self::COLOR_LIGHT_GREY);
                $pdf->SetDrawColor(180, 180, 180);
                $headH = 6;
                foreach ($headers as $i => $h) {
                    $headH = max($headH, PdfTextMetrics::stringHeight($pdf, $w[$i], $h, 1));
                }
                foreach ($headers as $i => $h) {
                    $pdf->MultiCell($w[$i], $headH, $h, 1, 'C', true, $i === count($headers) - 1 ? 1 : 0);
                }
                $pdf->SetFont('helvetica', '', 7);
            };
            $renderHeader();

            $rowIdx = 0;
            foreach ($data['rows'] as $r) {
                $fill = ($rowIdx % 2 === 1);
                if ($fill) {
                    $pdf->SetFillColor(...self::COLOR_ZEBRA);
                }
                // Wrapped text cells; the row grows to the tallest (PdfTextMetrics,
                // as in the Ross detail table). An all-digit item code can be an int.
                $cells = [
                    (string) $r['item_code'],
                    (string) $r['description'],
                    number_format((float) $r['qty_shipped'], 1),
                    (string) $r['chem_name'],
                    (string) $r['cas'],
                    (string) $r['toxicity'],
                    (string) $r['pct_display'],   // Conc.: as in the CSV (Prop65TraceService::reportConcentration())
                    (string) ($r['sds'] ?? ''),
                ];
                $rowH = 5;
                foreach ([0, 1, 3, 5, 6, 7] as $i) {
                    $rowH = max($rowH, PdfTextMetrics::stringHeight($pdf, $w[$i], $cells[$i], 1));
                }
                // 1 mm spare: TCPDF 6 draws a wrapped cell a little taller than
                // the height it is given, which must not trip its own page break
                // in the middle of the row.
                if ($pdf->GetY() + $rowH + 1 > $pdf->getPageHeight() - self::MARGIN_BOTTOM) {
                    $pdf->AddPage();
                    $renderHeader();
                    if ($fill) {
                        $pdf->SetFillColor(...self::COLOR_ZEBRA);
                    }
                }
                foreach ($cells as $i => $text) {
                    $last = $i === count($cells) - 1;
                    if ($i === 2) {
                        $pdf->MultiCell($w[$i], $rowH, $text, 1, 'R', $fill, $last ? 1 : 0);
                    } elseif ($i === 4) {
                        $pdf->MultiCell($w[$i], $rowH, $text !== '' ? $text : '-', 1, 'C', $fill, $last ? 1 : 0);
                    } elseif ($last) {
                        $this->detailCell($pdf, $w[$i], $rowH, $text, $fill);
                        $pdf->Ln($rowH);
                    } else {
                        $this->detailCell($pdf, $w[$i], $rowH, $text, $fill);
                    }
                }
                $rowIdx++;
            }
            $pdf->Ln(6);

            // Chemical summary
            $this->sectionHeading($pdf, 'Prop 65 Chemical Summary');
            $sw = [85, 35, 55, 37, 37];
            $pdf->SetFont('helvetica', 'B', 7);
            $pdf->SetFillColor(...self::COLOR_LIGHT_GREY);
            foreach (['Chemical', 'CAS Number', 'Toxicity', 'Distinct Items Shipped', 'Items Whose SDS Warns'] as $i => $h) {
                $pdf->Cell($sw[$i], 6, $h, 1, 0, 'C', true);
            }
            $pdf->Ln();
            $pdf->SetFont('helvetica', '', 7);
            $rowIdx = 0;
            foreach ($data['chem_summary'] as $cas => $s) {
                $fill = ($rowIdx % 2 === 1);
                if ($fill) {
                    $pdf->SetFillColor(...self::COLOR_ZEBRA);
                }
                $pdf->Cell($sw[0], 5, $this->truncate($s['name'], 58), 1, 0, 'L', $fill);
                $pdf->Cell($sw[1], 5, (string) ($s['cas'] ?? $cas), 1, 0, 'C', $fill);
                $pdf->Cell($sw[2], 5, $this->truncate($s['toxicity'], 38), 1, 0, 'L', $fill);
                $pdf->Cell($sw[3], 5, (string) count($s['items']), 1, 0, 'C', $fill);
                $pdf->Cell($sw[4], 5, isset($s['sds_items']) ? (string) count($s['sds_items']) : '-', 1, 0, 'C', $fill);
                $pdf->Ln();
                $rowIdx++;
            }
            $pdf->Ln(6);
        }

        if (!empty($data['unevaluated'])) {
            $this->sectionHeading($pdf, 'Items That Could Not Be Evaluated');
            $pdf->SetFont('helvetica', '', 8);
            foreach ($data['unevaluated'] as $code => $desc) {
                $pdf->Cell(0, 5, $code . ($desc !== '' ? ' — ' . $desc : '') . ' (no product/formula data)', 0, 1);
            }
            $pdf->Ln(4);
        }

        $this->renderFooterNote($pdf);
        $this->renderGeneratedTimestamp($pdf);

        return $pdf->Output('', 'S');
    }

    /* ------------------------------------------------------------------
     *  Title Block
     * ----------------------------------------------------------------*/

    private function renderTitleBlock(\TCPDF $pdf, array $data): void
    {
        // Company logo if available
        $logoPath = $this->resolveLogoPath();
        if ($logoPath !== '') {
            $imgType = strtolower(pathinfo($logoPath, PATHINFO_EXTENSION));
            if ($imgType === 'svg') {
                $pdf->ImageSVG($logoPath, self::MARGIN_LEFT, $pdf->GetY(), 45, 0);
            } else {
                $pdf->Image($logoPath, self::MARGIN_LEFT, $pdf->GetY(), 45);
            }
            $pdf->Ln(16);
        }

        // Title bar
        $pdf->SetFont('helvetica', 'B', 16);
        $pdf->SetFillColor(...self::COLOR_NAVY);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell(0, 10, 'Regulatory Report', 0, 1, 'C', true);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Ln(4);

        // Report metadata in a clean 2-column layout
        $pdf->SetFont('helvetica', '', 10);
        $labelW = 35;

        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell($labelW, 6, 'Customer:', 0, 0);
        $pdf->SetFont('helvetica', '', 10);
        $pdf->Cell(0, 6, $data['customer_value'], 0, 1);

        $pdf->SetFont('helvetica', 'B', 10);
        $pdf->Cell($labelW, 6, 'Date Range:', 0, 0);
        $pdf->SetFont('helvetica', '', 10);
        $pdf->Cell(0, 6, $data['date_from'] . '  to  ' . $data['date_to'], 0, 1);

        $pdf->Ln(4);

        // Thin accent line
        $pdf->SetDrawColor(...self::COLOR_NAVY);
        $pdf->SetLineWidth(0.4);
        $pageW = $pdf->getPageWidth();
        $pdf->Line(self::MARGIN_LEFT, $pdf->GetY(), $pageW - self::MARGIN_RIGHT, $pdf->GetY());
        $pdf->Ln(4);
    }

    /* ------------------------------------------------------------------
     *  Shipping Detail Table
     * ----------------------------------------------------------------*/

    private function renderShippingTable(\TCPDF $pdf, array $data): void
    {
        $this->sectionHeading($pdf, 'Shipping Detail');

        // Column widths — must sum to usable page width (279 - 15 - 15 = 249 for landscape letter)
        $w = [24, 30, 95, 24, 18, 18, 20, 20];

        // Table header
        $pdf->SetFont('helvetica', 'B', 7);
        $pdf->SetFillColor(...self::COLOR_LIGHT_GREY);
        $pdf->SetDrawColor(180, 180, 180);

        $headers = ['Date Shipped', 'Item Name', 'Description', 'Qty (lbs)', 'VOC wt%', 'HAP wt%', 'lbs VOC', 'lbs HAP'];
        foreach ($headers as $i => $h) {
            $pdf->Cell($w[$i], 6, $h, 1, 0, 'C', true);
        }
        $pdf->Ln();

        // Data rows with zebra striping
        $pdf->SetFont('helvetica', '', 7);
        $rowIdx = 0;
        foreach ($data['lines'] as $line) {
            $fill = ($rowIdx % 2 === 1);
            if ($fill) {
                $pdf->SetFillColor(...self::COLOR_ZEBRA);
            }

            // Check if we need a page break
            if ($pdf->GetY() + 5 > $pdf->getPageHeight() - self::MARGIN_BOTTOM) {
                $pdf->AddPage();
                // Re-render table header
                $pdf->SetFont('helvetica', 'B', 7);
                $pdf->SetFillColor(...self::COLOR_LIGHT_GREY);
                foreach ($headers as $i => $h) {
                    $pdf->Cell($w[$i], 6, $h, 1, 0, 'C', true);
                }
                $pdf->Ln();
                $pdf->SetFont('helvetica', '', 7);
            }

            $pdf->Cell($w[0], 5, $line['date_shipped'], 1, 0, 'C', $fill);
            $pdf->Cell($w[1], 5, $this->truncate($line['item_code'], 20), 1, 0, 'L', $fill);
            $pdf->Cell($w[2], 5, $this->truncate($line['description'], 65), 1, 0, 'L', $fill);
            $pdf->Cell($w[3], 5, number_format($line['qty_shipped'], 2), 1, 0, 'R', $fill);
            $pdf->Cell($w[4], 5, $line['voc_wt_pct'] !== null ? round($line['voc_wt_pct'], 2) : 'N/A', 1, 0, 'C', $fill);
            $pdf->Cell($w[5], 5, $line['hap_wt_pct'] !== null ? round($line['hap_wt_pct'], 2) : 'N/A', 1, 0, 'C', $fill);
            $pdf->Cell($w[6], 5, $line['voc_lbs'] !== null ? number_format($line['voc_lbs'], 2) : 'N/A', 1, 0, 'R', $fill);
            $pdf->Cell($w[7], 5, $line['hap_lbs'] !== null ? number_format($line['hap_lbs'], 2) : 'N/A', 1, 0, 'R', $fill);
            $pdf->Ln();
            $rowIdx++;
        }

        // Totals row
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetFillColor(...self::COLOR_NAVY);
        $pdf->SetTextColor(255, 255, 255);
        $preW = $w[0] + $w[1] + $w[2];
        $pdf->Cell($preW, 6, 'TOTALS', 1, 0, 'R', true);
        $pdf->Cell($w[3], 6, number_format($data['total_shipped_lbs'] ?? 0, 2), 1, 0, 'R', true);
        $pdf->Cell($w[4] + $w[5], 6, '', 1, 0, 'C', true);
        $pdf->Cell($w[6], 6, number_format($data['total_voc_lbs'], 2), 1, 0, 'R', true);
        $pdf->Cell($w[7], 6, number_format($data['total_hap_lbs'], 2), 1, 0, 'R', true);
        $pdf->Ln();
        $pdf->SetTextColor(0, 0, 0);

        $pdf->Ln(6);
    }

    /* ------------------------------------------------------------------
     *  HAPs Breakdown
     * ----------------------------------------------------------------*/

    private function renderHAPBreakdown(\TCPDF $pdf, array $hapBreakdown): void
    {
        $this->sectionHeading($pdf, 'HAPs Breakdown');

        if (empty($hapBreakdown)) {
            $pdf->SetFont('helvetica', 'I', 9);
            $pdf->MultiCell(0, 6, 'No Hazardous Air Pollutants (HAPs) were found in shipped products for this period.', 0, 'L');
            $pdf->Ln(4);
            return;
        }

        // Column widths for landscape
        $w = [40, 169, 40];

        // Table header
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetFillColor(...self::COLOR_LIGHT_GREY);
        $pdf->SetDrawColor(180, 180, 180);
        $pdf->Cell($w[0], 6, 'CAS Number', 1, 0, 'C', true);
        $pdf->Cell($w[1], 6, 'Chemical Name', 1, 0, 'C', true);
        $pdf->Cell($w[2], 6, 'Total lbs', 1, 0, 'C', true);
        $pdf->Ln();

        // Data rows
        $pdf->SetFont('helvetica', '', 8);
        $totalLbs = 0.0;
        $rowIdx = 0;
        foreach ($hapBreakdown as $cas => $entry) {
            $fill = ($rowIdx % 2 === 1);
            if ($fill) {
                $pdf->SetFillColor(...self::COLOR_ZEBRA);
            }

            if ($pdf->GetY() + 5 > $pdf->getPageHeight() - self::MARGIN_BOTTOM) {
                $pdf->AddPage();
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->SetFillColor(...self::COLOR_LIGHT_GREY);
                $pdf->Cell($w[0], 6, 'CAS Number', 1, 0, 'C', true);
                $pdf->Cell($w[1], 6, 'Chemical Name', 1, 0, 'C', true);
                $pdf->Cell($w[2], 6, 'Total lbs', 1, 0, 'C', true);
                $pdf->Ln();
                $pdf->SetFont('helvetica', '', 8);
            }

            $roundedLbs = round($entry['lbs'], 2);
            $pdf->Cell($w[0], 5, $cas, 1, 0, 'C', $fill);
            $pdf->Cell($w[1], 5, $this->truncate($entry['name'], 72), 1, 0, 'L', $fill);
            $pdf->Cell($w[2], 5, number_format($roundedLbs, 2), 1, 0, 'R', $fill);
            $pdf->Ln();
            $totalLbs += $roundedLbs;
            $rowIdx++;
        }

        // Total row
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetFillColor(...self::COLOR_NAVY);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell($w[0] + $w[1], 6, 'TOTAL HAPs', 1, 0, 'R', true);
        $pdf->Cell($w[2], 6, number_format($totalLbs, 2), 1, 0, 'R', true);
        $pdf->Ln();
        $pdf->SetTextColor(0, 0, 0);

        $pdf->Ln(6);
    }

    /* ------------------------------------------------------------------
     *  SARA 313 Breakdown
     * ----------------------------------------------------------------*/

    private function renderSARABreakdown(\TCPDF $pdf, array $saraBreakdown): void
    {
        $this->sectionHeading($pdf, 'SARA 313 Breakdown');

        if (empty($saraBreakdown)) {
            $pdf->SetFont('helvetica', 'I', 9);
            $pdf->MultiCell(0, 6, 'No SARA 313 reportable chemicals were found in shipped products for this period.', 0, 'L');
            $pdf->Ln(4);
            return;
        }

        // Column widths for landscape
        $w = [40, 169, 40];

        // Table header
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetFillColor(...self::COLOR_LIGHT_GREY);
        $pdf->SetDrawColor(180, 180, 180);
        $pdf->Cell($w[0], 6, 'CAS Number', 1, 0, 'C', true);
        $pdf->Cell($w[1], 6, 'Chemical Name', 1, 0, 'C', true);
        $pdf->Cell($w[2], 6, 'Total lbs', 1, 0, 'C', true);
        $pdf->Ln();

        // Data rows
        $pdf->SetFont('helvetica', '', 8);
        $totalLbs = 0.0;
        $rowIdx = 0;
        foreach ($saraBreakdown as $cas => $entry) {
            $fill = ($rowIdx % 2 === 1);
            if ($fill) {
                $pdf->SetFillColor(...self::COLOR_ZEBRA);
            }

            if ($pdf->GetY() + 5 > $pdf->getPageHeight() - self::MARGIN_BOTTOM) {
                $pdf->AddPage();
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->SetFillColor(...self::COLOR_LIGHT_GREY);
                $pdf->Cell($w[0], 6, 'CAS Number', 1, 0, 'C', true);
                $pdf->Cell($w[1], 6, 'Chemical Name', 1, 0, 'C', true);
                $pdf->Cell($w[2], 6, 'Total lbs', 1, 0, 'C', true);
                $pdf->Ln();
                $pdf->SetFont('helvetica', '', 8);
            }

            $roundedLbs = round($entry['lbs'], 2);
            $pdf->Cell($w[0], 5, $cas, 1, 0, 'C', $fill);
            $pdf->Cell($w[1], 5, $this->truncate($entry['name'], 72), 1, 0, 'L', $fill);
            $pdf->Cell($w[2], 5, number_format($roundedLbs, 2), 1, 0, 'R', $fill);
            $pdf->Ln();
            $totalLbs += $roundedLbs;
            $rowIdx++;
        }

        // Total row
        $pdf->SetFont('helvetica', 'B', 8);
        $pdf->SetFillColor(...self::COLOR_NAVY);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell($w[0] + $w[1], 6, 'TOTAL SARA 313', 1, 0, 'R', true);
        $pdf->Cell($w[2], 6, number_format($totalLbs, 2), 1, 0, 'R', true);
        $pdf->Ln();
        $pdf->SetTextColor(0, 0, 0);

        $pdf->Ln(6);
    }

    /* ------------------------------------------------------------------
     *  Helpers
     * ----------------------------------------------------------------*/

    private function sectionHeading(\TCPDF $pdf, string $title): void
    {
        // Ensure there's room for heading + at least a few rows
        if ($pdf->GetY() + 20 > $pdf->getPageHeight() - self::MARGIN_BOTTOM) {
            $pdf->AddPage();
        }

        $pdf->SetFont('helvetica', 'B', 11);
        $pdf->SetFillColor(...self::COLOR_NAVY);
        $pdf->SetTextColor(255, 255, 255);
        $pdf->Cell(0, 7, $title, 0, 1, 'L', true);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->Ln(2);
    }

    private function renderFooterNote(\TCPDF $pdf): void
    {
        if ($this->disclaimer === '') {
            return;
        }

        $pdf->Ln(4);
        $pdf->SetDrawColor(...self::COLOR_NAVY);
        $pdf->SetLineWidth(0.4);
        $pageW = $pdf->getPageWidth();
        $pdf->Line(self::MARGIN_LEFT, $pdf->GetY(), $pageW - self::MARGIN_RIGHT, $pdf->GetY());
        $pdf->Ln(3);

        $pdf->SetFont('helvetica', 'I', 7);
        $pdf->SetTextColor(100, 100, 100);
        $pdf->MultiCell(0, 4, $this->disclaimer, 0, 'L');
        $pdf->SetTextColor(0, 0, 0);
    }

    private function renderGeneratedTimestamp(\TCPDF $pdf): void
    {
        $pdf->Ln(6);
        $pdf->SetFont('helvetica', 'I', 8);
        $pdf->SetTextColor(100, 100, 100);
        $pdf->Cell(0, 5, 'Generated: ' . date('m/d/Y h:i A'), 0, 1, 'R');
        $pdf->SetTextColor(0, 0, 0);
    }

    /**
     * TCPDF's default footer prints "{w_page} 1 / 3". TCPDF 6 has no language
     * strings unless they are set, so the reports have always read "1 / 3";
     * TCPDF 7 ships English defaults with w_page = 'page' ("page 1 / 3").
     * Same defaults without w_page on TCPDF 7 (2026-12-15); nothing is set on
     * TCPDF 6, whose output stays as it is.
     */
    /**
     * A text cell of a Ross detail row. TCPDF 7's MultiCell() draws nothing
     * at all for an empty string (no border, no zebra fill), which left a
     * hole in the grid for an item with no description (2026-12-15); an
     * empty cell is drawn with Cell() there, as PDFService::tableCell() does.
     * TCPDF 6 keeps its MultiCell() call, so its output is unchanged.
     */
    private function detailCell(\TCPDF $pdf, float $w, float $h, string $text, bool $fill): void
    {
        if ($text === '' && PdfTextMetrics::isTcpdf7()) {
            $pdf->Cell($w, $h, '', 1, 0, 'L', $fill);
            return;
        }
        $pdf->MultiCell($w, $h, $text, 1, 'L', $fill, 0);
    }

    private function plainPageNumbers(\TCPDF $pdf): void
    {
        if (PdfTextMetrics::isTcpdf7()) {
            $pdf->setLanguageArray(['a_meta_charset' => 'UTF-8', 'a_meta_dir' => 'ltr', 'a_meta_language' => 'en']);
        }
    }

    private function truncate(string|int|float|null $text, int $maxLen): string
    {
        $text = (string) $text;   // an all-digit item code can be an int (array key)
        if (mb_strlen($text) <= $maxLen) {
            return $text;
        }
        return mb_substr($text, 0, $maxLen - 1) . "\xE2\x80\xA6"; // ellipsis
    }

    /**
     * Report text as UTF-8. Some report text comes straight from CMS (the
     * Ross "missing" item codes and descriptions): SQL Server read over
     * pdo_dblib without a client charset can return Windows-1252 bytes (°,
     * ®, é). TCPDF 6 rendered such text (with a PHP warning); TCPDF 7 throws
     * on any text that is not UTF-8 (2026-12-15). Strings, and string keys
     * (item codes, CAS numbers), that are not valid UTF-8 are converted from
     * Windows-1252, recursively; valid text is returned unchanged, so the
     * output for it is the same as before on both versions.
     *
     * @template T
     * @param T $value
     * @return T
     */
    private static function utf8(mixed $value): mixed
    {
        if (is_string($value)) {
            return mb_check_encoding($value, 'UTF-8') ? $value : mb_convert_encoding($value, 'UTF-8', 'Windows-1252');
        }
        if (!is_array($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $key => $item) {
            $out[is_string($key) ? self::utf8($key) : $key] = self::utf8($item);
        }
        return $out;
    }

    private function resolveLogoPath(): string
    {
        $webPath = App::config('company.logo', '');
        if ($webPath === '') {
            return '';
        }
        $absPath = App::basePath() . '/public' . $webPath;
        return file_exists($absPath) ? $absPath : '';
    }
}
