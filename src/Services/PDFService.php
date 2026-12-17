<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\App;

/**
 * PDFService — Generates SDS PDF documents using TCPDF.
 *
 * Takes the structured SDS data array from SDSGenerator and renders
 * a multi-page PDF following the standard 16-section GHS format.
 */
class PDFService
{
    /** Standard page margins in mm. */
    private const MARGIN_LEFT   = 15;
    private const MARGIN_TOP    = 30;  // page 1 only: accommodates the header band (~2" logo + title + rule)
    /** Pages 2+: no header (the product code is in the footer), so the body starts at the normal margin (audit #41). */
    private const MARGIN_TOP_CONTINUATION = 15;
    private const MARGIN_RIGHT  = 15;
    /** Smallest size a title bar is set at before it wraps (titleBar()). */
    private const BAR_MIN_FONT_SIZE = 8.0;
    /** Section 8 exposure-limit table column widths (mm). */
    private const S8_WIDTHS = [22, 42, 22, 20, 17, 15, 37];
    /** labelValue(): value column (mm from the label's x), tab-stop step and minimum value width (2026-10-19). */
    private const VALUE_COLUMN    = 50;
    private const VALUE_TAB       = 25;
    private const VALUE_MIN_WIDTH = 45;
    /**
     * Extra height (mm) for every table cell (2026-10-19). TCPDF's MultiCell
     * drops the LAST line of a cell whose max height equals the measured
     * getStringHeight() (float rounding): at 7 pt any wrapped cell lost its
     * last line, at 8 pt from three lines on. 0.1 mm is invisible.
     */
    private const CELL_SLACK = 0.1;
    /** renderGridTable(): extra height (mm) for a row or header that wraps. */
    private const TABLE_ROW_PAD = 1.2;
    private const MARGIN_BOTTOM = 20;

    /**
     * Map data-array field keys to label keys for the generic section renderer.
     * Keys not listed here fall back to ucwords(str_replace('_', ' ', $key)).
     */
    private const FIELD_LABEL_MAP = [
        // Section 4
        'inhalation'           => 'inhalation',
        'skin'                 => 'skin_contact',
        'eyes'                 => 'eye_contact',
        'ingestion'            => 'ingestion',
        'symptoms'             => 'symptoms_effects',
        'notes'                => 'notes_to_physician',
        // Section 5
        'suitable_media'       => 'suitable_media',
        'unsuitable_media'     => 'unsuitable_media',
        'specific_hazards'     => 'specific_hazards',
        'firefighter_advice'   => 'firefighter_advice',
        // Section 6
        'personal_precautions' => 'personal_precautions',
        'environmental'        => 'environmental_precautions',
        'containment'          => 'containment_cleanup',
        // Section 7
        'handling'             => 'handling',
        'storage'              => 'storage',
        // Sections 4-7 UV acrylate note: pre-#65 snapshots only (new sheets fold it into the fields); Section 11 prints it in renderSection11()
        'uv_acrylate_note'     => 'uv_acrylate_note',
        // Section 10
        'reactivity'           => 'reactivity',
        'stability'            => 'chemical_stability',
        'conditions_avoid'     => 'conditions_avoid',
        'incompatible'         => 'incompatible_materials',
        'decomposition'        => 'decomposition_products',
        // Section 12
        'ecotoxicity'          => 'ecotoxicity',
        'persistence'          => 'persistence',
        'bioaccumulation'      => 'bioaccumulation',
        'note'                 => 'note',
        // Section 13
        'methods'              => 'disposal_methods',
        'packaging'            => 'contaminated_packaging',   // A5
        'rcra_classification'  => 'rcra_classification',   // audit #26: computed RCRA code line
        // Section 16
        'version'              => 'version',
        'effective_date'       => 'effective_date',
        'revision_date'        => 'revision_date',   // legacy snapshots only
        'revision_note'        => 'revision_note',   // legacy snapshots only (section16() stopped emitting it in #32)
        'abbreviations'        => 'abbreviations',
        'disclaimer'           => 'disclaimer',
    ];

    /** @var array Translated labels for PDF field names */
    private array $labels = [];

    /** @var array Translated document-level strings */
    private array $document = [];

    /** @var string Language code for GHS translations */
    private string $language = 'en';

    /**
     * TCPDF 7: [page, y] where the furthest cell so far of a table row
     * taller than a page ended (tallRowCell()); null between rows.
     *
     * @var array{0: int, 1: float}|null
     */
    private ?array $tallRowEnd = null;

    /**
     * Generate a PDF from SDS data and return the file path.
     *
     * @param  array  $sdsData     Full SDS data from SDSGenerator::generate()
     * @param  string $outputDir   Directory to save PDF (defaults to config)
     * @return string              Absolute path to generated PDF file
     */
    public function generate(array $sdsData, ?string $outputDir = null): string
    {
        $outputDir = $outputDir ?? App::config('paths.generated_pdfs', App::basePath() . '/public/generated-pdfs');

        if (!is_dir($outputDir)) {
            mkdir($outputDir, 0755, true);
        }

        $pdf = $this->buildPdf($sdsData);
        $meta = $sdsData['meta'];

        // On-disk name. The stem is the product / alias / private-label code exactly as printed,
        // plus the optional meta.filename_tag that distinguishes documents
        // sharing a code (private label variants carry "PL_<manufacturer>").
        // Three forms ([_{lang}]: nothing for English, else _ESP / _FRA / _DEU):
        //   versioned publish   {code}_v{n}[_{lang}].pdf               (meta.sds_version > 0)
        //   private label       {code}_PL_{Manufacturer}_v{n}[_{lang}].pdf (tag + sds_version)
        //   preview / ad hoc    {code}[_{tag}]_SDS_{lang}_{Ymd_His}.pdf  (no sds_version)
        // Publishers stamp meta.sds_version (SDSGenerator::stampPublishedVersion)
        // before rendering so the version number is part of the name. reserveUniquePath() is the safety net:
        // an exact-name clash (a re-render of the same version, or two
        // previews in the same second) gets _2, _3, ... instead of
        // overwriting the earlier file. No random suffixes.
        $stem = sanitize_filename((string) $meta['product_code']); // Q9/#60: callers pass the printed code (pack size cut by the pack extension list, sds_pack_code; PL custom code verbatim, never cut). AliasPublisher::fileStem() reads it back.
        $tag  = trim((string) ($meta['filename_tag'] ?? ''));
        if ($tag !== '') {
            $stem .= '_' . sanitize_filename($tag);
        }
        $version = (int) ($meta['sds_version'] ?? 0);
        if ($version > 0) {
            $base = self::versionedBaseName($stem, $version, (string) $meta['language']);
        } else {
            $base = $stem . '_SDS_' . $meta['language'] . '_' . date('Ymd_His');
        }
        $filepath = self::reserveUniquePath($outputDir, $base, '.pdf');

        // Render to memory and write with PHP (same bytes as Output('F')) so a
        // failed or short write is a catchable exception and never leaves the
        // reserved 0-byte placeholder behind.
        $bytes   = $pdf->Output('', 'S');
        $written = @file_put_contents($filepath, $bytes);
        if ($bytes === '' || $written === false || $written !== strlen($bytes)) {
            @unlink($filepath);
            throw new \RuntimeException("Unable to write PDF file: {$filepath}");
        }

        return $filepath;
    }

    /**
     * Public wrapper around reserveUniquePath() for callers that name their
     * own files (SDSAutoSendService + generateToFile()). Returns a reserved,
     * empty "{dir}/{base}{ext}" (or "{base}_2{ext}", ...) that the caller
     * must write over or unlink.
     *
     * @throws \RuntimeException if no path could be reserved
     */
    public static function uniquePath(string $dir, string $base, string $ext): string
    {
        return self::reserveUniquePath($dir, $base, $ext);
    }

    /**
     * Base name (no extension) of a published document: "{stem}_v{n}" for
     * English and "{stem}_v{n}_{TAG}" for every other language
     * (sds_language_suffix(): ESP, FRA, DEU), so UVNG009_v1.pdf is the
     * English sheet and UVNG009_v1_ESP.pdf the Spanish one. Files stored
     * before 2026-10-22 keep their lower-case "_es" names; downloads, ZIPs
     * and emails name them from the version row. $stem is the
     * already-sanitised code (plus any filename tag).
     */
    public static function versionedBaseName(string $stem, int $version, string $lang): string
    {
        return $stem . '_v' . $version . sds_language_suffix($lang);
    }

    /**
     * Atomically reserve an unused path in $dir: "{base}{ext}", then
     * "{base}_2{ext}", "{base}_3{ext}", ... The reservation uses fopen('x'),
     * which fails if the file already exists, so two processes can never be
     * handed the same path. The caller then writes over the empty file.
     *
     * @throws \RuntimeException if no path could be reserved
     */
    private static function reserveUniquePath(string $dir, string $base, string $ext): string
    {
        for ($n = 1; $n <= 1000; $n++) {
            $candidate = $dir . '/' . $base . ($n > 1 ? '_' . $n : '') . $ext;
            $fh = @fopen($candidate, 'x');
            if ($fh !== false) {
                fclose($fh);
                return $candidate;
            }
            if (!file_exists($candidate)) {
                // Failed for a reason other than "already exists" (permissions, bad dir)
                throw new \RuntimeException("Unable to create PDF file in {$dir}");
            }
        }
        throw new \RuntimeException("Unable to reserve a unique PDF filename for {$base}{$ext} in {$dir}");
    }

    /**
     * Generate PDF and return as string (for streaming download).
     */
    public function generateString(array $sdsData): string
    {
        $pdf = $this->buildPdf($sdsData);

        return $pdf->Output('', 'S');
    }

    /**
     * Generate a PDF and write it to an exact file path chosen by the caller.
     *
     * Unlike generate(), no filename is derived — the caller owns the name.
     * The parent directory is created if it does not exist.
     *
     * @param  array  $sdsData   Full SDS data from SDSGenerator::generate()
     * @param  string $filePath  Absolute path of the PDF file to write
     * @return string            The same $filePath, for chaining convenience
     * @throws \RuntimeException If the parent directory cannot be created
     *                           or the file cannot be (fully) written
     */
    public function generateToFile(array $sdsData, string $filePath): string
    {
        $dir = dirname($filePath);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException("Unable to create PDF output directory: {$dir}");
        }

        // Render to memory and write with PHP rather than TCPDF Output('F').
        // The bytes are identical (same buffer), but TCPDF reports an
        // unopenable path through Error(), which die()s under the bundled
        // config (K_TCPDF_THROW_EXCEPTION_ERROR=false) and so bypasses the
        // callers' try/catch blocks, and it never checks fwrite()'s return.
        $bytes = $this->buildPdf($sdsData)->Output('', 'S');
        $written = @file_put_contents($filePath, $bytes);
        if ($written === false || $written !== strlen($bytes)) {
            throw new \RuntimeException("Unable to write PDF file: {$filePath}");
        }

        return $filePath;
    }

    /**
     * Build the fully rendered TCPDF document shared by every output mode.
     *
     * Sets metadata, margins, header/footer, renders all 16 sections and
     * the legal disclaimer. Callers decide how to emit the result
     * (file path, exact file, or string).
     */
    private function buildPdf(array $sdsData): SDSTcpdf
    {
        if (!class_exists('TCPDF')) {
            throw new \RuntimeException('TCPDF library not found. Run: composer require tecnickcom/tcpdf');
        }

        $meta = $sdsData['meta'];
        $sections = $sdsData['sections'];
        $this->labels = $meta['labels'] ?? [];
        $this->language = $meta['language'] ?? 'en';
        // #62: a snapshot generated before meta.document (or one of its keys)
        // existed gets the sheet language's document.* strings (banner,
        // section prefix, footer, PDF Title/Subject), not the English DEFAULTS.
        $this->document = SDSDocumentStrings::forLanguage($meta['document'] ?? [], $this->language);

        // Create PDF using custom subclass that handles absolute logo paths
        $pdf = new SDSTcpdf('P', 'mm', 'LETTER', true, 'UTF-8');

        // Document metadata
        $pdf->SetCreator('SDS System');
        // Author = the supplier named in Section 1 (admin settings for a
        // standard SDS, the manufacturer record for a private label SDS),
        // never config.php.
        $author = trim((string) ($sections[1]['manufacturer_name'] ?? ''));
        $pdf->SetAuthor($author !== '' ? $author : 'SDS System');
        $pdf->SetTitle(str_replace(':code', (string) $meta['product_code'], SDSDocumentStrings::resolve($this->document, 'pdf_title')));
        $pdf->SetSubject(SDSDocumentStrings::resolve($this->document, 'pdf_subject'));

        // Page settings
        $pdf->SetMargins(self::MARGIN_LEFT, self::MARGIN_TOP, self::MARGIN_RIGHT);
        $pdf->SetAutoPageBreak(true, self::MARGIN_BOTTOM);
        $pdf->setHeaderFont(['helvetica', '', 8]);
        $pdf->setFooterFont(['helvetica', '', 8]);

        // Header — logo + translated document title on first page only
        $logoFile = $this->resolveLogoPath($meta['company_logo_path'] ?? '');
        $pdf->setAbsoluteLogoPath($logoFile);
        $pdf->SetHeaderMargin(5);
        $pdf->setDocumentStrings($this->document);

        // Footer — product code, page number and the same version / effective
        // date Section 16 prints (SDSGenerator::stampPublishedVersion). The
        // full right-hand text, prefix included, is composed here.
        $pdf->setFooterInfo($meta['product_code'], $this->footerRevision($meta, $sections[16] ?? []));

        // Add first page
        $pdf->AddPage();
        // The header is page-1 only, so from here on every page break
        // (auto or explicit AddPage() in the section renderers) starts the
        // body at the normal top margin instead of under a blank 30 mm band.
        // Must be set BEFORE any content: TCPDF snapshots tMargin per page in
        // _beginpage()/setPage(), so a later switch (e.g. from Header()) is
        // one page late. Page 1's cursor is already at MARGIN_TOP and is not
        // moved (audit #41).
        $pdf->SetTopMargin(self::MARGIN_TOP_CONTINUATION);

        // Render each section
        foreach ($sections as $num => $section) {
            $this->renderSection($pdf, $num, $section);
        }

        // Render legal disclaimer after all sections
        $this->renderLegalDisclaimer($pdf, $sdsData['legal_disclaimer'] ?? '');

        return $pdf;
    }

    /**
     * Render a single SDS section to the PDF.
     */
    private function renderSection(\TCPDF $pdf, int $sectionNum, array $section): void
    {
        $title = $section['title'] ?? $this->text("section{$sectionNum}.title");
        $sectionPrefix = SDSDocumentStrings::resolve($this->document, 'section_prefix');

        // mb_strtoupper: strtoupper() leaves accented letters lower-case ("IDENTIFICACIóN") (#37)
        $barText = mb_strtoupper($sectionPrefix, 'UTF-8') . " {$sectionNum}: " . mb_strtoupper($title, 'UTF-8');

        // Section header, kept with what the section prints first.
        $this->keepWithNext($pdf, fn(): float => $this->titleBarHeight($pdf, $barText, 11) + 2 + $this->firstBlockHeight($pdf, $sectionNum, $section));
        $this->titleBar($pdf, $barText, 11);
        $pdf->Ln(2);

        $pdf->SetFont('helvetica', '', 9);

        switch ($sectionNum) {
            case 1:
                $this->renderSection1($pdf, $section);
                break;
            case 2:
                $this->renderSection2($pdf, $section);
                break;
            case 3:
                $this->renderSection3($pdf, $section);
                break;
            case 8:
                $this->renderSection8($pdf, $section);
                break;
            case 9:
                $this->renderSection9($pdf, $section);
                break;
            case 11:
                $this->renderSection11($pdf, $section);
                break;
            case 12:
                $this->renderSection12($pdf, $section);
                break;
            case 14:
                $this->renderSection14($pdf, $section);
                break;
            case 15:
                $this->renderSection15($pdf, $section);
                break;
            default:
                // #63: snapshots published before 9d8de70 carry the removed
                // Section 13 "not required by OSHA HazCom" note; section13()
                // no longer emits a 'note', so it is never printed.
                if ($sectionNum === 13) {
                    unset($section['note']);
                }
                $this->renderGenericSection($pdf, $section);
                break;
        }

        // Shared Sections 12-15 footnote (item #25); no-op when absent/empty.
        $this->renderGhsSectionNote($pdf, $section);

        $pdf->Ln(4);
    }

    private function renderSection1(\TCPDF $pdf, array $s): void
    {
        $this->labelValue($pdf, $this->label('product_identifier'), $s['product_identifier'] ?? '');
        // product_family is deliberately not printed (internal classification only).
        $this->labelValue($pdf, $this->label('recommended_use'), $s['recommended_use'] ?? '');
        $this->labelValue($pdf, $this->label('restrictions'), $s['restrictions'] ?? '');
        $pdf->Ln(2);
        $this->keepWithNext($pdf, 5 + 5);
        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->Cell(0, 5, $this->label('manufacturer_info'), 0, 1);
        $pdf->SetFont('helvetica', '', 9);
        // App. D 1(c): name, address, telephone; email/website are optional
        // supplier details; 1(d) emergency number closes the block.
        $this->labelValue($pdf, $this->label('company'), $s['manufacturer_name'] ?? '');
        $this->labelValue($pdf, $this->label('address'), $s['manufacturer_address'] ?? '');
        $this->labelValue($pdf, $this->label('phone'), $s['manufacturer_phone'] ?? '');
        // Pre-existing snapshots (meta.labels without these keys) resolve through label()'s translation fallback.
        $this->labelValue($pdf, $this->label('email'), $s['manufacturer_email'] ?? '');
        $this->labelValue($pdf, $this->label('website'), $s['manufacturer_website'] ?? '');
        $this->labelValue($pdf, $this->label('emergency'), $s['emergency_phone'] ?? '');
    }

    private function renderSection2(\TCPDF $pdf, array $s): void
    {
        // Section 2 can be very tall (signal word, pictograms, hazard
        // classes, H/P statements, PPE).  If less than ~30 mm remain on
        // the current page the content would split awkwardly — start a
        // fresh page instead.
        $pageH   = $pdf->getPageHeight();
        $bMargin = $pdf->getBreakMargin();
        if (($pageH - $bMargin - $pdf->GetY()) < 30) {
            $pdf->AddPage();
        }

        // Not classified statement. Snapshots published before 178cbd0 have no
        // is_classified key; the shared predicate then decides from the stored
        // signal word / pictograms / classes / H-statements (#63).
        if (!SDSGenerator::section2IsClassified($s)) {
            $pdf->SetFont('helvetica', '', 9);
            $this->flowText($pdf, 5, (string) ($s['not_classified_text'] ?? $this->text('section2.not_classified')));
        }

        // Signal word: reads "Signal Word: Danger" on one line, the word right
        // after the label (not in the value column), in the same font, size and
        // colour (black) as the rest of the sheet (2026-10-20, owner request:
        // the large red / orange word distracted from the content). No SDS rule
        // sets colour, size, bold or capitals for it (OSHA 1910.1200 App. D
        // Section 2, WHMIS HPR Sch. 1, NOM-018-STPS-2015, REACH Annex II 2.2,
        // GHS Annex 4); only the right single word must appear. Prominence
        // rules are for container labels.
        if (!empty($s['signal_word'])) {
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Write(5, $this->label('signal_word') . ': ');
            $pdf->SetFont('helvetica', '', 9);
            $pdf->Write(5, (string) $s['signal_word']);
            $pdf->Ln(5);
        }

        // Pictograms — render as images if available, else text codes with names
        if (!empty($s['pictograms'])) {
            $this->renderPictogramRow($pdf, $s['pictograms']);
            $pdf->Ln(2);
        }

        // Hazard classes summary — grouped by hazard type, with H-code +
        // hazard-statement text inlined so each hazard is shown once
        // instead of appearing both here and in a separate Hazard
        // Statements list. Entries within each group are sorted by the
        // first H-code number so severity reads top-down (H300 before
        // H400, H315 before H319, etc.).
        if (!empty($s['hazard_classes'])) {
            // Build an H-code → statement-text map from $s['h_statements']
            // so the classification line can append the phrase text.
            $statementsByCode = [];
            foreach ($s['h_statements'] ?? [] as $stmt) {
                $code = (string) ($stmt['code'] ?? '');
                if ($code !== '') {
                    $statementsByCode[$code] = (string) ($stmt['text'] ?? '');
                }
            }

            $lookupStatement = function (array $hCodes) use ($statementsByCode): string {
                // Try the code(s) as given first (handles combined codes
                // like "H300+H310+H330" that index as a single entry),
                // then fall back to splitting on '+' and looking up the
                // component codes.
                foreach ($hCodes as $code) {
                    if (!empty($statementsByCode[$code])) {
                        return $statementsByCode[$code];
                    }
                    foreach (explode('+', (string) $code) as $part) {
                        $part = trim($part);
                        if ($part !== '' && !empty($statementsByCode[$part])) {
                            return $statementsByCode[$part];
                        }
                    }
                }
                return '';
            };

            $firstHCodeNum = function (array $hCodes): int {
                if (empty($hCodes)) return 9999;
                if (preg_match('/H(\d+)/', (string) $hCodes[0], $m)) {
                    return (int) $m[1];
                }
                return 9999;
            };

            $this->keepWithNext($pdf, 5 + 5 + 4);
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('ghs_classification') . ':', 0, 1);

            $grouped = HazardEngine::groupByHazardType($s['hazard_classes']);
            $groupLabels = [
                'physical'      => $this->label('physical_hazards'),
                'health'        => $this->label('health_hazards'),
                'environmental' => $this->label('environmental_hazards'),
            ];

            // Indent rendered lines by bumping the left margin for the
            // duration of each category's list. Prefixing with "  " would
            // only indent the first visual line; MultiCell wraps long
            // lines and every wrap would fall back to the page left
            // margin, producing a jagged outdent on the second line.
            $origLeftMargin = ($pdf->getMargins()['left'] ?? 10);
            $indentedMargin = $origLeftMargin + 4; // ~4mm hanging indent

            foreach ($groupLabels as $groupKey => $groupLabel) {
                $this->keepWithNext($pdf, 5 + 4);
                $pdf->SetFont('helvetica', 'B', 9);
                $pdf->Cell(0, 5, $groupLabel . ':', 0, 1);
                $pdf->SetFont('helvetica', '', 9);

                $pdf->SetLeftMargin($indentedMargin);
                $pdf->SetX($indentedMargin);

                if (empty($grouped[$groupKey])) {
                    $this->flowText($pdf, 4, $this->label('none'));
                } else {
                    $sorted = $grouped[$groupKey];
                    usort($sorted, function ($a, $b) use ($firstHCodeNum) {
                        return $firstHCodeNum($a['h_codes'] ?? []) <=> $firstHCodeNum($b['h_codes'] ?? []);
                    });

                    $seen = [];
                    foreach ($sorted as $hc) {
                        $class = trim($hc['class_translated'] ?? $hc['class'] ?? '');
                        $category = trim($hc['category_translated'] ?? $hc['category'] ?? '');
                        $classLabel = ($class !== '' && $category !== '')
                            ? $class . ' (' . $category . ')'
                            : ($class !== '' ? $class : $category);
                        $hCodes   = is_array($hc['h_codes'] ?? null) ? $hc['h_codes'] : [];
                        $hcPrefix = !empty($hCodes) ? implode(', ', $hCodes) . ' — ' : '';
                        $stmtText = $lookupStatement($hCodes);
                        if ($stmtText === '' && trim((string) ($hc['statement'] ?? '')) !== '') {
                            $stmtText = trim((string) $hc['statement']); // A12(c): OSHA-defined hazard without an H-code (same as preview.php)
                        }

                        $line = $hcPrefix . $classLabel;
                        if ($stmtText !== '') {
                            $line .= ': ' . $stmtText;
                        }
                        if ($line !== '' && !isset($seen[$line])) {
                            $seen[$line] = true;
                            $this->flowText($pdf, 4, $line);
                        }
                    }
                }

                $pdf->SetLeftMargin($origLeftMargin);
            }
            $pdf->Ln(1);
        }

        // #40: H-statements no classification line above carries (FG-override
        // H-codes entered without a class, class lines with no code) print as
        // their own list, so every H-code that drives Sections 4-13 is shown.
        // Same helper as the HTML preview.
        $uncoveredH = GHSStatements::uncoveredHStatements($s['hazard_classes'] ?? [], $s['h_statements'] ?? []);
        if (!empty($uncoveredH)) {
            $this->keepWithNext($pdf, 5 + 4);
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('hazard_statements') . ':', 0, 1);
            $pdf->SetFont('helvetica', '', 9);

            $origLeftMargin = ($pdf->getMargins()['left'] ?? 10);
            $pdf->SetLeftMargin($origLeftMargin + 4);
            $pdf->SetX($origLeftMargin + 4);
            foreach ($uncoveredH as $stmt) {
                $code = (string) ($stmt['code'] ?? '');
                $text = (string) ($stmt['text'] ?? '');
                $this->flowText($pdf, 4, $text !== '' ? $code . ': ' . $text : $code);
            }
            $pdf->SetLeftMargin($origLeftMargin);
            $pdf->Ln(1);
        }

        // Precautionary statements — same 4mm hanging indent as the
        // hazard rows so long statements that wrap keep their indent on
        // every wrapped line.
        if (!empty($s['p_statements'])) {
            $this->keepWithNext($pdf, 5 + 4);
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('precautionary_statements') . ':', 0, 1);
            $pdf->SetFont('helvetica', '', 9);

            $origLeftMargin = ($pdf->getMargins()['left'] ?? 10);
            $pdf->SetLeftMargin($origLeftMargin + 4);
            $pdf->SetX($origLeftMargin + 4);

            foreach ($s['p_statements'] as $stmt) {
                $code = $stmt['code'] ?? '';
                $text = $stmt['text'] ?? '';
                $line = $code;
                if ($text !== '') {
                    $line .= ': ' . $text;
                }
                $this->flowText($pdf, 4, (string) $line);
            }

            $pdf->SetLeftMargin($origLeftMargin);
        }

        // PPE derived from the H-codes — pictograms plus the same sentences
        // Section 8 prints (SDSGenerator::resolvePPE), so PDF and preview match.
        $ppe = $s['ppe_recommendations'] ?? [];
        $hasPPE = !empty($ppe['respiratory']) || !empty($ppe['hand_protection'])
               || !empty($ppe['eye_protection']) || !empty($ppe['skin_protection']);
        if ($hasPPE) {
            $pdf->Ln(1);
            // With the pictogram row (renderPPEPictogramRow() needs 21 mm).
            $this->keepWithNext($pdf, 5 + 21);
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('ppe_recommendations') . ':', 0, 1);

            // Render PPE pictogram table (with descriptions under each pictogram)
            $this->renderPPEPictogramRow($pdf, $ppe);

            // Sentences, same order and labels as src/Views/sds/preview.php
            $ppeLines = [
                'respiratory'     => 'respiratory',
                'hand_protection' => 'hand_protection',
                'eye_protection'  => 'eye_protection',
                'skin_protection' => 'skin_body',
            ];
            foreach ($ppeLines as $field => $labelKey) {
                $this->labelValue($pdf, $this->label($labelKey), (string) ($ppe[$field] ?? ''));
            }
        }

        // Other hazards (29 CFR 1910.1200 App. D, Section 2(c)) — always
        // printed. SDSGenerator::section2() supplies the per-product override
        // when one exists, otherwise the translated default ("None known.").
        // Keyed on the text rather than has_other_hazards so stored snapshots
        // generated before the default was printed also show the line.
        $otherHazards = trim((string) ($s['other_hazards'] ?? ''));
        if ($otherHazards !== '') {
            $pdf->Ln(1);
            $this->labelValue($pdf, $this->label('other_hazards'), $otherHazards);
        }
    }

    /**
     * Render a row of GHS pictogram images in the PDF.
     * Uses PNG images generated by PictogramHelper for reliable TCPDF rendering.
     */
    private function renderPictogramRow(\TCPDF $pdf, array $pictogramCodes): void
    {
        $pictoSize = 14; // mm
        $colWidth  = 22; // mm per column
        $neededHeight = $pictoSize + 5 + 4; // image + label + padding

        // Ensure enough space on the current page for the pictogram row;
        // Image() with absolute coords bypasses auto page break, so images
        // placed near the bottom of a page would be clipped or land in the
        // footer area while subsequent text jumps to the next page.
        $pageH   = $pdf->getPageHeight();
        $bMargin = $pdf->getBreakMargin();
        $availableY = $pageH - $bMargin - $pdf->GetY();
        if ($availableY < $neededHeight) {
            $pdf->AddPage();
        }

        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->Cell(0, 5, $this->label('pictograms') . ':', 0, 1, 'L');

        $startX    = $pdf->GetX();
        $startY    = $pdf->GetY();

        // Filter to codes that have valid PNGs
        $validCodes = [];
        foreach ($pictogramCodes as $code) {
            if (PictogramHelper::getPngPath($code) !== '') {
                $validCodes[] = $code;
            }
        }

        if (empty($validCodes)) {
            $pdf->SetFont('helvetica', '', 9);
            $labels = [];
            foreach ($pictogramCodes as $code) {
                $labels[] = $code . ' (' . GHSStatements::pictogramName($code, $this->language) . ')';
            }
            $this->flowText($pdf, 5, implode(', ', $labels));
            return;
        }

        // Row 1: render pictogram images centered within each column
        $imgOffset = ($colWidth - $pictoSize) / 2;
        $x = $startX;
        foreach ($validCodes as $code) {
            $pngPath = PictogramHelper::getPngPath($code);
            $pdf->Image($pngPath, $x + $imgOffset, $startY, $pictoSize, $pictoSize, 'PNG');
            $x += $colWidth;
        }

        // Row 2: render descriptions centered under each pictogram
        $labelY = $startY + $pictoSize + 1;
        $pdf->SetFont('helvetica', '', 6);
        $x = $startX;
        foreach ($validCodes as $code) {
            $name = GHSStatements::pictogramName($code, $this->language);
            $pdf->SetXY($x, $labelY);
            $pdf->Cell($colWidth, 3, $name, 0, 0, 'C');
            $x += $colWidth;
        }

        $pdf->SetY($labelY + 4);
        $pdf->SetFont('helvetica', '', 9);
    }

    /**
     * Render PPE pictograms (blue circles) for the PPE types that are present.
     */
    private function renderPPEPictogramRow(\TCPDF $pdf, array $ppe): void
    {
        $ppeMap = [
            'eye_protection'  => ['code' => 'PPE-eye',         'labelKey' => 'ppe_wear_eye'],
            'hand_protection' => ['code' => 'PPE-hand',        'labelKey' => 'ppe_wear_gloves'],
            'respiratory'     => ['code' => 'PPE-respiratory',  'labelKey' => 'ppe_wear_respiratory'],
            'skin_protection' => ['code' => 'PPE-skin',        'labelKey' => 'ppe_wear_skin'],
        ];

        $pictoSize = 12; // mm
        $colWidth  = 28; // mm per column (wider for longer PPE labels)

        // Collect active PPE items
        $active = [];
        foreach ($ppeMap as $field => $info) {
            if (empty($ppe[$field])) {
                continue;
            }
            $pngPath = PictogramHelper::getPngPath($info['code']);
            if ($pngPath !== '') {
                $active[] = ['png' => $pngPath, 'label' => $this->label($info['labelKey'])];
            }
        }

        if (empty($active)) {
            return;
        }

        // Ensure enough space for PPE images + labels before rendering;
        // Image() with absolute coords bypasses auto page break.
        $neededHeight = $pictoSize + 5 + 4;
        $pageH   = $pdf->getPageHeight();
        $bMargin = $pdf->getBreakMargin();
        $availableY = $pageH - $bMargin - $pdf->GetY();
        if ($availableY < $neededHeight) {
            $pdf->AddPage();
        }

        $startX = $pdf->GetX();
        $startY = $pdf->GetY();

        // Row 1: render pictogram images centered within each column
        $imgOffset = ($colWidth - $pictoSize) / 2;
        $x = $startX;
        foreach ($active as $item) {
            $pdf->Image($item['png'], $x + $imgOffset, $startY, $pictoSize, $pictoSize, 'PNG');
            $x += $colWidth;
        }

        // Row 2: render descriptions centered under each pictogram
        $labelY = $startY + $pictoSize + 1;
        $pdf->SetFont('helvetica', '', 6);
        $x = $startX;
        foreach ($active as $item) {
            $pdf->SetXY($x, $labelY);
            $pdf->Cell($colWidth, 3, $item['label'], 0, 0, 'C');
            $x += $colWidth;
        }

        $pdf->SetY($labelY + 4);
        $pdf->SetFont('helvetica', '', 9);
    }

    private function renderSection3(\TCPDF $pdf, array $s): void
    {
        $this->labelValue($pdf, $this->label('type'), $s['substance_or_mixture'] ?? $this->label('mixture'));

        if (!empty($s['components'])) {
            $pdf->Ln(2);
            if ($s['mixture_notes'] ?? true) {   // #36(3): not on Substance sheets
                $pdf->SetFont('helvetica', 'I', 8);
                $this->flowText($pdf, 4, $this->label('hazardous_only_note'));
                $pdf->Ln(1);
            }

            // Table header — CAS + Chemical Name + Concentration + H-codes.
            // A closure, so a row that does not fit starts a new page with the
            // header repeated instead of splitting (2026-10-19 review).
            $w = [25, 75, 30, 40];
            $s3Header = function () use ($pdf, $w): void {
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->SetFillColor(230, 230, 230);
                $pdf->Cell($w[0], 5, $this->label('cas_number'), 1, 0, 'C', true);
                $pdf->Cell($w[1], 5, $this->label('chemical_name'), 1, 0, 'C', true);
                $pdf->Cell($w[2], 5, $this->label('concentration'), 1, 0, 'C', true);
                $pdf->Cell($w[3], 5, $this->label('h_codes'), 1, 1, 'C', true);
                $pdf->SetFont('helvetica', '', 8);
            };
            $cellsOf = static fn(array $comp): array => [
                (string) ($comp['cas_number'] ?? ''),
                (string) ($comp['chemical_name'] ?? ''),
                (string) ($comp['concentration_range'] ?? ''),
                (!empty($comp['h_codes']) && is_array($comp['h_codes'])) ? implode(', ', $comp['h_codes']) : '',
            ];
            // The header row stays with the first component row.
            $this->keepWithNext($pdf, function () use ($pdf, $w, $s, $cellsOf): float {
                $pdf->SetFont('helvetica', '', 8);
                return 5 + $this->firstRowNeed($pdf, $this->rowFitHeight($pdf, $w, $cellsOf((array) reset($s['components']))));
            });
            $s3Header();

            foreach ($s['components'] as $comp) {
                [$cas, $name, $conc, $hCodes] = $cellsOf((array) $comp);

                // Use the measured text height (fitHeight()) to compute the true rendered
                // height (accounts for cellHeightRatio × font size × actual
                // wrap behaviour). Previously used `getNumLines * 4mm`
                // which underestimated at 8pt — MultiCell with $maxh too
                // small would silently truncate and the overflow would
                // bleed into adjacent columns.
                // The CAS column is measured too: the masked trade-secret
                // label ('SECRETO COMERCIAL', 'GESCHÄFTSGEHEIMNIS') wraps
                // to two lines in the 25 mm cell (as in Sections 8 / 12).
                $rowH = max(
                    5,
                    $this->fitHeight($pdf, $w[0], $cas),
                    $this->fitHeight($pdf, $w[1], $name),
                    $this->fitHeight($pdf, $w[2], $conc),
                    $this->fitHeight($pdf, $w[3], $hCodes)
                );
                $this->breakBeforeRow($pdf, $rowH, $s3Header);

                $this->tableCell($pdf, $w[0], $rowH, $cas, 'C', 0);
                $this->tableCell($pdf, $w[1], $rowH, $name, 'L', 0, 'T');
                $this->tableCell($pdf, $w[2], $rowH, $conc, 'C', 0);
                $this->tableCell($pdf, $w[3], $rowH, $hCodes, 'C', 1);
            }
        } elseif ($s['mixture_notes'] ?? true) {
            // #37: generator-chosen note (classified products explain Section 2);
            // older snapshots without the key fall back to the label.
            $pdf->SetFont('helvetica', 'I', 8);
            $this->flowText($pdf, 4, (string) ($s['empty_note'] ?? $this->label('no_hazardous_note')));
        }

        // Trade secret / concentration withheld statement
        if (!empty($s['trade_secret_note'])) {
            $pdf->Ln(2);
            $pdf->SetFont('helvetica', 'I', 8);
            $this->flowText($pdf, 4, (string) $s['trade_secret_note']);
        }
    }

    private function renderSection8(\TCPDF $pdf, array $s): void
    {
        if (!empty($s['exposure_limits'])) {
            $w = self::S8_WIDTHS;
            $s8Header = function () use ($pdf, $w): void {
                $pdf->SetFont('helvetica', 'B', 7);
                $pdf->SetFillColor(230, 230, 230);
                $pdf->Cell($w[0], 5, $this->label('el_cas'), 1, 0, 'C', true);
                $pdf->Cell($w[1], 5, $this->label('el_chemical'), 1, 0, 'C', true);
                $pdf->Cell($w[2], 5, $this->label('el_type'), 1, 0, 'C', true);
                $pdf->Cell($w[3], 5, $this->label('el_value'), 1, 0, 'C', true);
                $pdf->Cell($w[4], 5, $this->label('el_units'), 1, 0, 'C', true);
                $pdf->Cell($w[5], 5, $this->label('el_conc_pct'), 1, 0, 'C', true);
                $pdf->Cell($w[6], 5, $this->label('el_notes'), 1, 1, 'C', true);
                $pdf->SetFont('helvetica', '', 7);
            };
            // The header row stays with the first limit row.
            $this->keepWithNext($pdf, fn(): float => $this->firstBlockHeight($pdf, 8, $s));
            $s8Header();

            foreach ($s['exposure_limits'] as $el) {
                [$cas, $name, $ltype, $value, $units, $concPct, $notes] = self::section8Cells((array) $el);

                // fitHeight() gives the actual rendered height — using
                // getNumLines * 4 underestimated at 7pt, causing MultiCell
                // to silently truncate long names/notes and overflow.
                // Every column is measured (2026-12-15): a type or unit that
                // wraps in its narrow column ("ACGIH TLV-STEL" at 22 mm) in a
                // row whose name fits one line lost its second line on
                // TCPDF 6 ("ACGIH TLV-") and printed over the borders on
                // TCPDF 7.
                $rowH = max(
                    5,
                    $this->fitHeight($pdf, $w[0], $cas),
                    $this->fitHeight($pdf, $w[1], $name),
                    $this->fitHeight($pdf, $w[2], $ltype),
                    $this->fitHeight($pdf, $w[3], $value),
                    $this->fitHeight($pdf, $w[4], $units),
                    $this->fitHeight($pdf, $w[5], $concPct),
                    $this->fitHeight($pdf, $w[6], $notes)
                );
                $this->breakBeforeRow($pdf, $rowH, $s8Header);

                $this->tableCell($pdf, $w[0], $rowH, $cas, 'C', 0);
                $this->tableCell($pdf, $w[1], $rowH, $name, 'L', 0);
                $this->tableCell($pdf, $w[2], $rowH, $ltype, 'C', 0);
                $this->tableCell($pdf, $w[3], $rowH, $value, 'C', 0);
                $this->tableCell($pdf, $w[4], $rowH, $units, 'C', 0);
                $this->tableCell($pdf, $w[5], $rowH, $concPct, 'C', 0);
                $this->tableCell($pdf, $w[6], $rowH, $notes, 'L', 1);
            }
            // A4(b): Skin-notation sentence under the table (pre-A4 snapshots carry no key).
            if (trim((string) ($s['skin_notation_note'] ?? '')) !== '') {
                $pdf->Ln(1);
                $pdf->SetFont('helvetica', 'I', 8);
                $this->flowText($pdf, 4, (string) $s['skin_notation_note']);
                $pdf->SetFont('helvetica', '', 9);
            }
            $pdf->Ln(2);
        } elseif (trim((string) ($s['exposure_limits_none'] ?? '')) !== '') {
            // #64: no exposure-limit rows -> one translated sentence (pre-#64 snapshots carry no key).
            $pdf->SetFont('helvetica', 'I', 8);
            $this->flowText($pdf, 4, (string) $s['exposure_limits_none']);
            $pdf->SetFont('helvetica', '', 9);
            $pdf->Ln(1);
        }

        $this->labelValue($pdf, $this->label('engineering_controls'), $s['engineering'] ?? '');
        $this->labelValue($pdf, $this->label('respiratory_protection'), $s['respiratory'] ?? '');
        $this->labelValue($pdf, $this->label('hand_protection'), $s['hand_protection'] ?? '');
        $this->labelValue($pdf, $this->label('eye_protection'), $s['eye_protection'] ?? '');
        $this->labelValue($pdf, $this->label('skin_protection'), $s['skin_protection'] ?? '');
    }

    private function renderSection9(\TCPDF $pdf, array $s): void
    {
        $props = [
            'physical_state'         => $s['physical_state'] ?? '',
            'color'                  => $s['color'] ?? '',
            'appearance'             => $s['appearance'] ?? '',
            'odor'                   => $s['odor'] ?? '',
            'odor_threshold'         => $s['odor_threshold'] ?? '',
            'ph'                     => $s['ph'] ?? '',
            'melting_point'          => $s['melting_point'] ?? '',
            'boiling_point'          => $s['boiling_point'] ?? '',
            'flash_point'            => $s['flash_point'] ?? '',
            'evaporation_rate'       => $s['evaporation_rate'] ?? '',
            'flammability_solid_gas' => $s['flammability_solid_gas'] ?? '',
            'flammability_limits'    => $s['flammability_limits'] ?? '',
            'vapor_pressure'         => $s['vapor_pressure'] ?? '',
            'vapor_density'          => $s['vapor_density'] ?? '',
            'specific_gravity'       => $s['specific_gravity'] ?? '',
            'solubility'             => $s['solubility'] ?? '',
            'partition_coefficient'  => $s['partition_coefficient'] ?? '',
            'auto_ignition_temp'     => $s['auto_ignition_temp'] ?? '',
            'decomposition_temp'     => $s['decomposition_temp'] ?? '',
            'viscosity'              => $s['viscosity'] ?? '',
            'voc_lb_gal'             => $s['voc_lb_per_gal'] ?? '',
            'voc_wt_pct'             => $s['voc_wt_pct'] ?? '',
            'solids_wt_pct'          => $s['solids_wt_pct'] ?? '',
            // #18(c): VOC less water & exempts and solids vol% are not printed.
            // #43/Q8: older snapshots lack the Appendix D keys; '' -> labelValue() skips them.
        ];

        foreach ($props as $labelKey => $value) {
            $this->labelValue($pdf, $this->label($labelKey), (string) $value);
        }
    }

    private function renderSection11(\TCPDF $pdf, array $s): void
    {
        // Q8 / HazCom App. D 11(a)-(c); absent on older snapshots (labelValue skips '').
        $this->labelValue($pdf, $this->label('routes_of_exposure'), (string) ($s['routes_of_exposure'] ?? ''));
        $this->labelValue($pdf, $this->label('symptoms_effects'), (string) ($s['symptoms'] ?? ''));
        $this->labelValue($pdf, $this->label('acute_toxicity'), $s['acute_toxicity'] ?? '');
        $this->labelValue($pdf, $this->label('chronic_effects'), $s['chronic_effects'] ?? '');

        // Carcinogenicity (2026-10-19): the automatic listing prints as a table
        // (intro sentence, one row per listed component, one column per agency,
        // inhalable-dust footnote). An operator override, the negative sentence
        // and snapshots published before the table print the text as before.
        $carcRows = $s['carcinogen_rows'] ?? [];
        if (is_array($carcRows) && $carcRows !== []) {
            // Heading + intro + table header + first row stay on one page.
            $pdf->SetFont('helvetica', '', 9);
            $introH = (string) ($s['carcinogen_intro'] ?? '') !== ''
                ? PdfTextMetrics::stringHeight($pdf, 0, (string) $s['carcinogen_intro']) + 1 : 0;
            $this->ensureSpace($pdf, 5 + $introH + 18);
        }
        $this->keepWithNext($pdf, 5 + 4);
        $pdf->SetFont('helvetica', 'B', 9);
        $pdf->Cell(0, 5, $this->label('carcinogenicity') . ':', 0, 1);
        $pdf->SetFont('helvetica', '', 9);
        if (is_array($carcRows) && $carcRows !== []) {
            $intro = (string) ($s['carcinogen_intro'] ?? '');
            if ($intro !== '') {
                $this->flowText($pdf, 4, $intro);
                $pdf->Ln(1);
            }
            $rows = [];
            foreach ($carcRows as $r) {
                $rows[] = [
                    (string) ($r['chemical_name'] ?? '') . (!empty($r['inhalable_dust_only']) ? ' *' : ''),
                    (string) ($r['cas_number'] ?? ''),
                    (string) ($r['concentration_range'] ?? ''),   // Section 3 band, never the exact %
                    (string) ($r['iarc'] ?? ''),
                    (string) ($r['ntp'] ?? ''),
                    (string) ($r['osha'] ?? ''),
                ];
            }
            $this->renderGridTable(
                $pdf,
                '',
                [$this->label('chemical_name'), $this->label('cas_number'), $this->label('el_conc_pct'),
                 $this->label('carc_iarc'), $this->label('carc_ntp'), $this->label('carc_osha')],
                [56, 24, 16, 30, 30, 30],
                $rows,
                ['L', 'C', 'C', 'C', 'C', 'C']
            );
            $this->renderTableFootnote($pdf, (string) ($s['carcinogen_dust_note'] ?? ''));
        } else {
            $carcinogenText = $s['carcinogenicity'] ?? '';
            if ($carcinogenText !== '') {
                $this->flowText($pdf, 4, (string) $carcinogenText);
            }
        }

        // Component toxicological data (2026-10-19): one table row per component
        // (Section 3 band, never the exact %); exposure limits and carcinogen
        // listings as lines inside their cells; inhalable-dust footnote.
        $componentTox = $s['component_toxicology'] ?? [];
        if (!empty($componentTox)) {
            $pdf->Ln(2);
            $rows  = [];
            $notes = [];
            foreach ($componentTox as $comp) {
                $limits = [];
                foreach ($comp['exposure_limits'] ?? [] as $el) {
                    $limitText = trim(($el['limit_type'] ?? '') . ': ' . ($el['value'] ?? '') . ' ' . ($el['units'] ?? ''));
                    if (!empty($el['notes'])) {
                        $limitText .= ' (' . $el['notes'] . ')';
                    }
                    $limits[] = $limitText;
                }
                $listings = [];
                foreach ($comp['carcinogen_listings'] ?? [] as $listing) {
                    $listingText = ($listing['agency'] ?? '') . ': ' . ($listing['classification'] ?? '');
                    if (!empty($listing['description'])) {
                        $listingText .= ' — ' . $listing['description'];
                    }
                    $listings[] = $listingText;
                }
                $mark = '';
                // Audit #41(2): inhalable-dust note, printed once under the table.
                if (!empty($comp['carcinogen_listings']) && !empty($comp['carcinogen_note'])) {
                    $mark = ' *';
                    $notes[(string) $comp['carcinogen_note']] = true;
                }
                $rows[] = [
                    (string) ($comp['chemical_name'] ?? '') . $mark,
                    (string) ($comp['cas_number'] ?? ''),
                    (string) ($comp['concentration_range'] ?? ''),
                    implode("\n", $limits),
                    implode("\n", $listings),
                ];
            }
            $this->renderGridTable(
                $pdf,
                $this->label('component_tox_data') . ':',
                [$this->label('chemical_name'), $this->label('cas_number'), $this->label('el_conc_pct'),
                 $this->label('tox_exposure_limits'), $this->label('tox_carcinogen_listings')],
                [46, 24, 16, 58, 42],
                $rows,
                ['L', 'C', 'C', 'L', 'L']
            );
            foreach (array_keys($notes) as $note) {
                $this->renderTableFootnote($pdf, (string) $note);
            }
            $pdf->SetFont('helvetica', '', 9);
        }

        // UV acrylate rule-pack note (audit #35), after the component table.
        $uvNote = (string) ($s['uv_acrylate_note'] ?? '');
        if ($uvNote !== '') {
            $pdf->Ln(1);
            $this->labelValue($pdf, $this->label('uv_acrylate_note'), $uvNote);
        }

        // Pictograms are intentionally NOT shown in Section 11;
        // they appear in Section 2 (Hazard Identification) only.
    }

    /**
     * Section 12 (audit item #23): ecotoxicity text + per-component aquatic
     * hazard table (category + M-factor per CAS). The shared Sections 12-15
     * footnote ('ghs_note', item #25) is printed by renderSection(), not here.
     */
    private function renderSection12(\TCPDF $pdf, array $s): void
    {
        $this->labelValue($pdf, $this->label('ecotoxicity'), (string) ($s['ecotoxicity'] ?? ''));

        // Same Cell/MultiCell pattern as the Section 8 exposure-limit table.
        $rows = $s['component_aquatic'] ?? [];
        if (!empty($rows) && is_array($rows)) {
            // #62: FR/DE headers ("Danger aigu pour le milieu aquatique",
            // "Chronisch gewässergefährdend") are wider than their column at
            // 7 pt. Every header is a MultiCell in one shared-height row (the
            // body-row pattern below) instead of a Cell() that runs past the border.
            $w = [68, 25, 17, 32, 33];
            $headers = [
                $this->label('chemical_name'),
                $this->label('cas_number'),
                $this->label('el_conc_pct'),
                $this->label('aquatic_acute'),
                $this->label('aquatic_chronic'),
            ];
            $pdf->SetFont('helvetica', 'B', 7);
            $headH = 5;
            foreach ($headers as $i => $text) {
                $headH = max($headH, $this->fitHeight($pdf, $w[$i], $text));
            }

            $pdf->Ln(1);
            // Keep the table title, the header row and the first body row on one page.
            if ($pdf->GetY() + 5 + $headH + 5 > $pdf->getPageHeight() - $pdf->getBreakMargin()) {
                $pdf->AddPage();
            }
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('component_ecotox_data') . ':', 0, 1);

            $lastHeader = count($headers) - 1;
            $s12Header = function () use ($pdf, $w, $headers, $headH, $lastHeader): void {
                $pdf->SetFont('helvetica', 'B', 7);
                $pdf->SetFillColor(230, 230, 230);
                foreach ($headers as $i => $text) {
                    $this->tableCell($pdf, $w[$i], $headH, $text, 'C', $i === $lastHeader ? 1 : 0, 'M', true);
                }
                $pdf->SetFont('helvetica', '', 7);
            };
            $s12Header();

            foreach ($rows as $row) {
                $name    = (string) ($row['chemical_name'] ?? '');
                $cas     = (string) ($row['cas_number'] ?? '');
                // Prescribed-range band only (SDS content policy); never the exact value.
                $concPct = (string) ($row['concentration_range'] ?? '');
                $acute   = (string) ($row['acute'] ?? '');
                $chronic = (string) ($row['chronic'] ?? '');
                if ($acute === '')   { $acute   = "\xE2\x80\x94"; }   // em dash: no classification on this route
                if ($chronic === '') { $chronic = "\xE2\x80\x94"; }

                $rowH = max(
                    5,
                    $this->fitHeight($pdf, $w[0], $name),
                    $this->fitHeight($pdf, $w[1], $cas),
                    $this->fitHeight($pdf, $w[2], $concPct),
                    $this->fitHeight($pdf, $w[3], $acute),
                    $this->fitHeight($pdf, $w[4], $chronic)
                );
                $this->breakBeforeRow($pdf, $rowH, $s12Header);

                $this->tableCell($pdf, $w[0], $rowH, $name, 'L', 0);
                $this->tableCell($pdf, $w[1], $rowH, $cas, 'C', 0);
                $this->tableCell($pdf, $w[2], $rowH, $concPct, 'C', 0);
                $this->tableCell($pdf, $w[3], $rowH, $acute, 'C', 0);
                $this->tableCell($pdf, $w[4], $rowH, $chronic, 'C', 1);
            }
            $pdf->SetFont('helvetica', '', 9);
            $pdf->Ln(2);
        }

        $this->labelValue($pdf, $this->label('persistence'), (string) ($s['persistence'] ?? ''));
        $this->labelValue($pdf, $this->label('bioaccumulation'), (string) ($s['bioaccumulation'] ?? ''));
        // Mobility in soil (item #24; 29 CFR 1910.1200 App. D, Section 12(d)).
        // English default keeps pre-existing snapshots (meta.labels without the key) readable;
        // labelValue() skips the line entirely when an old snapshot has no 'mobility' value.
        $this->labelValue($pdf, $this->label('mobility'), (string) ($s['mobility'] ?? ''));
    }

    private function renderSection14(\TCPDF $pdf, array $s): void
    {
        $this->labelValue($pdf, $this->label('un_number'), $s['un_number'] ?? '');
        $this->labelValue($pdf, $this->label('proper_shipping_name'), $s['proper_shipping_name'] ?? '');
        $this->labelValue($pdf, $this->label('transport_hazard_class'), $s['hazard_class'] ?? '');
        $this->labelValue($pdf, $this->label('packing_group'), $s['packing_group'] ?? '');
        // Audit #27: App. D 14(e) environmental hazards (marine pollutant). Old snapshots have no key → line skipped.
        $this->labelValue($pdf, $this->label('environmental_hazards'), (string) ($s['environmental_hazards'] ?? ''));
        // HazCom App. D 14(f) / 14(g) (finding #43). Old snapshots have no keys → lines skipped.
        $this->labelValue($pdf, $this->label('transport_in_bulk'), (string) ($s['transport_in_bulk'] ?? ''));
        $this->labelValue($pdf, $this->label('special_precautions'), (string) ($s['special_precautions'] ?? ''));
        // Carrier-verification note (was preview-only before item #25)
        $this->labelValue($pdf, $this->label('note'), $s['note'] ?? '');
    }

    private function renderSection15(\TCPDF $pdf, array $s): void
    {
        $this->labelValue($pdf, $this->label('osha_status'), $s['osha_status'] ?? '');
        $this->labelValue($pdf, $this->label('tsca_status'), $s['tsca_status'] ?? '');

        // SARA 313 / TRI supplier notification (40 CFR 372.45). SARA313Service::analyse()
        // emits 'reportable' (>= applicable de minimis) and 'below_threshold' (Section 12 PBT input)
        // with 'threshold_pct' / 'is_pbt' / 'sara_name' / 'concentration_range' (Section 3 band,
        // audit #42) per entry. Heading + sentence always
        // print (like HAP / Prop 65); only reportable entries are listed.
        // English defaults keep pre-existing snapshots (meta.labels without these keys) readable.
        $sara = $s['sara_313'] ?? [];
        if (isset($sara['reportable']) && is_array($sara['reportable'])) {
            if (!empty($sara['reportable'])) {
                // Title + statement + table header + first row stay on one page.
                $pdf->SetFont('helvetica', '', 8);
                $this->ensureSpace($pdf, 5 + PdfTextMetrics::stringHeight($pdf, 0, $this->label('sara_313_statement')) + 1 + 18);
            }
            $this->keepWithNext($pdf, 5 + 4);
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('sara_313_title') . ':', 0, 1);
            $pdf->SetFont('helvetica', '', 8);
            if (!empty($sara['reportable'])) {
                $this->flowText($pdf, 4, $this->label('sara_313_statement'));
                $pdf->Ln(1);
                // 2026-10-19: one table row per reportable chemical.
                $rows = [];
                foreach ($sara['reportable'] as $chem) {
                    $name      = (string) ((($chem['sara_name'] ?? '') !== '') ? $chem['sara_name'] : ($chem['chemical_name'] ?? ''));
                    $threshold = rtrim(rtrim(number_format((float) ($chem['threshold_pct'] ?? 1.0), 4), '0'), '.');
                    // Band only (audit #8/#42): exact percentages are never printed,
                    // so a legacy snapshot without a band shows a dash here.
                    $conc = (string) ($chem['concentration_range'] ?? '');
                    // #26: PBT and other chemicals of special concern (TRI PFAS, 40 CFR
                    // 372.28) have no de minimis since the 2023 TRI rule.
                    $deMinimis = !empty($chem['is_pbt'])
                        ? $this->label('sara_313_pbt_no_deminimis')
                        : (!empty($chem['is_special_concern'])
                            ? $this->label('sara_313_special_concern_no_deminimis')
                            : $threshold . '%');
                    $rows[] = [$name, (string) ($chem['cas_number'] ?? ''), $conc, $deMinimis];
                }
                $this->renderGridTable(
                    $pdf,
                    '',
                    [$this->label('chemical_name'), $this->label('cas_number'), $this->label('concentration'), $this->label('sara_313_de_minimis')],
                    [82, 26, 28, 50],
                    $rows,
                    ['L', 'C', 'C', 'C'],
                    8.0
                );
                $pdf->SetFont('helvetica', 'I', 7);
                $this->flowText($pdf, 3, $this->label('sara_313_range_note'));
                $pdf->SetFont('helvetica', '', 8);
            } else {
                $this->flowText($pdf, 4, $this->label('sara_313_none'));
            }
            $pdf->Ln(2);
        }

        // Hazardous Air Pollutants (HAPs)
        $hap = $s['hap'] ?? [];
        if (!empty($hap['has_haps'])) {
            $this->keepWithNext($pdf, 5 + 5 + 5);   // title, table header, first row
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('hap_title') . ':', 0, 1);
            $pdf->SetFont('helvetica', '', 8);

            // Table header
            $pdf->SetFont('helvetica', 'B', 7);
            $pdf->SetFillColor(230, 230, 230);
            $wHap = [100, 40];
            $pdf->Cell($wHap[0], 5, $this->label('hap_triggering'), 1, 0, 'C', true);
            $pdf->Cell($wHap[1], 5, $this->label('hap_wt_pct'), 1, 1, 'C', true);
            $pdf->SetFont('helvetica', '', 7);

            foreach ($hap['hap_chemicals'] as $chem) {
                $hapName = $chem['hap_name'] ?? $chem['chemical_name'] ?? '';
                // Band only (audit #8/#42): exact percentages are never printed.
                $concPct = (string) ($chem['concentration_range'] ?? '');
                $pdf->Cell($wHap[0], 5, mb_substr($hapName, 0, 65, 'UTF-8'), 1, 0, 'L');
                $pdf->Cell($wHap[1], 5, $concPct, 1, 1, 'C');
            }

            // Finding #70: band only; an old snapshot (exact total, no band) prints no total row.
            $totalBand = (string) ($hap['total_hap_range'] ?? '');
            if ($totalBand !== '') {
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->Cell($wHap[0], 5, $this->label('hap_total') . ':', 1, 0, 'R');
                $pdf->Cell($wHap[1], 5, $totalBand, 1, 1, 'C');
                $pdf->SetFont('helvetica', '', 8);
            }
            $pdf->Ln(2);
        } elseif (isset($hap['has_haps'])) {
            $this->keepWithNext($pdf, 5 + 4);
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('hap_title') . ':', 0, 1);
            $pdf->SetFont('helvetica', '', 8);
            $this->flowText($pdf, 4, $this->label('hap_none'));
            $pdf->Ln(2);
        }

        // SNUR (Significant New Use Rules)
        $snur = $s['snur'] ?? [];
        if (!empty($snur['has_snur'])) {
            $this->keepWithNext($pdf, 5 + 4);
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('snur_title') . ':', 0, 1);
            $pdf->SetFont('helvetica', '', 8);
            foreach ($snur['listed_chemicals'] as $chem) {
                $text = ($chem['chemical_name'] ?? '') . ' (CAS ' . ($chem['cas_number'] ?? '') . ')';
                if (!empty($chem['rule_citation'])) {
                    $text .= ' — ' . $chem['rule_citation'];
                }
                $this->flowText($pdf, 4, "\xE2\x80\xA2 " . $text);
                if (!empty($chem['description'])) {
                    $pdf->SetFont('helvetica', 'I', 7);
                    $pdf->Cell(5, 4, '', 0, 0);
                    $this->flowText($pdf, 3, (string) $chem['description']);
                    $pdf->SetFont('helvetica', '', 8);
                }
            }
            $pdf->Ln(2);
        }

        // California Prop 65
        $prop65 = $s['prop65'] ?? [];
        if (!empty($prop65['requires_warning'])) {
            $this->keepWithNext($pdf, 5 + 15);   // title + the pictogram / warning block below
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('prop65_title') . ':', 0, 1);
            $pdf->SetFont('helvetica', '', 8);

            // Warning pictogram + warning text
            $prop65Png = PictogramHelper::getPngPath('PROP65');
            // Ensure enough space for the pictogram + warning text
            $pageH   = $pdf->getPageHeight();
            $bMargin = $pdf->getBreakMargin();
            if (($pageH - $bMargin - $pdf->GetY()) < 15) {
                $pdf->AddPage();
            }
            $imgStartY = $pdf->GetY();
            if ($prop65Png !== '') {
                $pdf->Image($prop65Png, $pdf->GetX(), $imgStartY, 10, 10, 'PNG');
                $pdf->SetX($pdf->GetX() + 12);
            }

            $this->flowText($pdf, 4, (string) ($prop65['warning_text'] ?? ''));

            // Ensure cursor is below the pictogram image (10mm) + padding
            $minY = $imgStartY + 12;
            if ($pdf->GetY() < $minY) {
                $pdf->SetY($minY);
            }
            // Listed chemicals with their OEHHA listing type(s) (audit #42).
            // No NSRL / MADL / listing dates.
            if (!empty($prop65['listed_lines']) && is_array($prop65['listed_lines'])) {
                $this->keepWithNext($pdf, 4 + 4);
                $pdf->SetFont('helvetica', 'B', 8);
                $pdf->Cell(0, 4, $this->label('prop65_listed') . ':', 0, 1);
                $pdf->SetFont('helvetica', '', 8);
                foreach ($prop65['listed_lines'] as $line) {
                    $this->flowText($pdf, 4, "\xE2\x80\xA2 " . (string) $line);
                }
            }
            $pdf->Ln(1);
        } else {
            $this->keepWithNext($pdf, 5 + 4);
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $this->label('prop65_title') . ':', 0, 1);
            $pdf->SetFont('helvetica', '', 8);
            $this->flowText($pdf, 4, $this->label('prop65_none'));
            $pdf->Ln(1);
        }

        // State regulations (audit #31): the operator's per-product note prints
        // whenever present, with or without the Prop 65 block above. Snapshots
        // published before #31 carry the Prop 65 warning text in state_regs
        // (old generator fallback); never print that a second time.
        $stateRegs = trim((string) ($s['state_regs'] ?? ''));
        if ($stateRegs !== '' && $stateRegs !== trim((string) ($prop65['warning_text'] ?? ''))) {
            $this->labelValue($pdf, $this->label('state_regulations'), $stateRegs);
        }

        // Note. #63: a Section 15 without 'ghs_note' predates 9d8de70; its
        // 'note' is the removed "not required by OSHA HazCom" sentence that
        // the shared footnote replaced, so it is not printed.
        if (!empty($s['note']) && array_key_exists('ghs_note', $s)) {
            $pdf->SetFont('helvetica', 'I', 7);
            $this->flowText($pdf, 3, (string) $s['note']);
        }
    }

    private function renderGenericSection(\TCPDF $pdf, array $section): void
    {
        foreach ($section as $key => $value) {
            if ($key === 'title' || $key === 'has_other_hazards' || $key === 'ghs_note') {
                continue;
            }
            if (is_string($value) && $value !== '') {
                $labelKey = self::FIELD_LABEL_MAP[$key] ?? null;
                $fallback = ucwords(str_replace('_', ' ', $key));
                $label = $labelKey !== null
                    ? $this->label($labelKey, $fallback)
                    : $fallback;
                $this->labelValue($pdf, $label, $value);
            }
        }
    }

    /**
     * Shared Sections 12-15 footnote (audit item #25): 7pt italic grey, no
     * label, printed after the section body. The generator sets 'ghs_note'
     * to '' when the admin toggle is off, so this is a no-op in that case.
     */
    private function renderGhsSectionNote(\TCPDF $pdf, array $s): void
    {
        $note = (string) ($s['ghs_note'] ?? '');
        if ($note === '') {
            return;
        }
        $pdf->Ln(1);
        $pdf->SetFont('helvetica', 'I', 7);
        $pdf->SetTextColor(90, 90, 90);
        $this->flowText($pdf, 3, $note);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetFont('helvetica', '', 9);
    }

    /**
     * Right-hand footer text, prefix included:
     *   "Rev. 3 — 10/08/2026"          published version (Section 16 values)
     *   "Draft (not yet published)"     unstamped preview (translated via Section 16)
     *   "Rev. 10/01/2026"               snapshot published before versions were
     *                                   stamped (legacy generation-time revision_date)
     */
    private function footerRevision(array $meta, array $s16): string
    {
        $prefix  = SDSDocumentStrings::resolve($this->document, 'revision_prefix');
        $version = (int) ($meta['sds_version'] ?? 0);

        if ($version > 0) {
            $date = (string) ($s16['effective_date'] ?? '');
            if ($date === '' && !empty($meta['effective_date'])) {
                $date = format_date((string) $meta['effective_date'], 'm/d/Y');
            }
            if ($date === '' && !empty($s16['revision_date'])) {
                $date = (string) $s16['revision_date'];
            }
            return $prefix . ' ' . $version . ($date !== '' ? ' — ' . $date : '');
        }

        if (!empty($s16['revision_date'])) {
            return $prefix . ' ' . (string) $s16['revision_date'];
        }

        return (string) ($s16['version'] ?? $this->text('section16.draft'));
    }

    /**
     * Get a translated label: meta.labels first, then labels.<key> from the
     * sheet language's translation file (snapshots generated before the key
     * was added to SDSGenerator::getLabels(), audit #37), then $default, then
     * the key itself.
     */
    private function label(string $key, string $default = ''): string
    {
        return $this->labels[$key]
            ?? SDSDocumentStrings::translate($this->language, 'labels.' . $key)
            ?? ($default ?: $key);
    }

    /**
     * Translated text for a full dot-notation key in the sheet language
     * (legacy-snapshot fallbacks such as section2.not_classified), falling
     * back to the key itself.
     */
    private function text(string $key): string
    {
        return SDSDocumentStrings::translate($this->language, $key) ?? $key;
    }

    /**
     * Render a bold label + normal value line.
     */
    private function labelValue(\TCPDF $pdf, string $label, string $value): void
    {
        if ($value === '') {
            return;
        }
        $pdf->SetFont('helvetica', 'B', 9);
        $labelText = $label . ':';
        $startX    = $pdf->GetX();
        $lineW     = $pdf->getPageWidth() - self::MARGIN_RIGHT - $startX;

        // 2026-10-19 (owner request): the value stays on the label's line. It
        // starts at the value column (50 mm), or, for a longer label, at the
        // next tab stop (every 25 mm), and wraps under its own first line. Only
        // a label that leaves less than VALUE_MIN_WIDTH for the value puts the
        // value on the next line, indented to the value column (never back at
        // the left margin).
        $col = self::VALUE_COLUMN;
        while ($col < $pdf->GetStringWidth($labelText) + 2) {
            $col += self::VALUE_TAB;
        }
        if ($lineW - $col >= self::VALUE_MIN_WIDTH) {
            $pdf->Cell($col, 5, $labelText, 0, 0, 'L', false, '', 0, false, 'T', 'T');
            $pdf->SetFont('helvetica', '', 9);
            $this->flowText($pdf, 5, $value);
            return;
        }
        // TCPDF 7 (2026-12-15): a label on its own line is never left at the
        // foot of a page with its value overleaf. Not on TCPDF 6, which keeps
        // its output unchanged (the split is possible there within 10 mm of
        // the bottom margin).
        if (PdfTextMetrics::isTcpdf7()) {
            $this->ensureSpace($pdf, max(5.0, PdfTextMetrics::stringHeight($pdf, 0, $labelText)) + 5.0);
        }
        $this->flowText($pdf, 5, $labelText);
        $pdf->SetFont('helvetica', '', 9);
        $pdf->SetX($startX + self::VALUE_COLUMN);
        $this->flowText($pdf, 5, $value);
    }

    /**
     * Bordered table in the Section 3 / 8 / 12 style (2026-10-19): optional
     * bold title, grey header row, one shared height per body row
     * (fitHeight(), so no cell overflows into its neighbour), a page break
     * that keeps the title + header with the first row and repeats the header
     * on every new page. Empty cells print an em dash.
     *
     * @param string[]       $headers
     * @param float[]        $w      column widths in mm (sum = content width, 186 mm)
     * @param list<string[]> $rows   cell texts ("\n" = line break inside a cell)
     * @param string[]       $align  'L' / 'C' per column
     */
    private function renderGridTable(\TCPDF $pdf, string $title, array $headers, array $w, array $rows, array $align, float $fontSize = 7.0): void
    {
        $limit = static fn(): float => $pdf->getPageHeight() - $pdf->getBreakMargin();
        $last  = count($w) - 1;

        // A row that wraps gets TABLE_ROW_PAD of breathing room so its first
        // and last lines do not touch the borders; one-line rows stay 5 mm.
        $pad = static fn(float $h): float => $h > 5.0 ? $h + self::TABLE_ROW_PAD : 5.0;
        $pdf->SetFont('helvetica', 'B', $fontSize);
        $headH = 5.0;
        foreach ($headers as $i => $text) {
            $headH = max($headH, $this->fitHeight($pdf, $w[$i], (string) $text));
        }
        $headH = $pad($headH);
        $pdf->SetFont('helvetica', '', $fontSize);
        $heights = [];
        foreach ($rows as $r => $cells) {
            $h = 5.0;
            foreach ($w as $i => $cw) {
                $h = max($h, $this->fitHeight($pdf, $cw, (string) ($cells[$i] ?? '')));
            }
            $heights[$r] = $pad($h);
        }

        $drawHeader = function () use ($pdf, $headers, $w, $headH, $fontSize, $last): void {
            $pdf->SetFont('helvetica', 'B', $fontSize);
            $pdf->SetFillColor(230, 230, 230);
            foreach ($headers as $i => $text) {
                $this->tableCell($pdf, $w[$i], $headH, (string) $text, 'C', $i === $last ? 1 : 0, 'M', true);
            }
            $pdf->SetFont('helvetica', '', $fontSize);
        };

        // A row taller than a whole page under the header only needs a
        // 15 mm start; TCPDF then splits it (no page with a header alone).
        $bodyH  = $limit() - self::MARGIN_TOP_CONTINUATION - $headH;
        $need   = static fn(float $h): float => $h > $bodyH ? 15.0 : $h;
        $titleH = $title !== '' ? 5.0 : 0.0;
        $firstH = $rows !== [] ? $need($heights[array_key_first($heights)]) : 0.0;
        if ($pdf->GetY() + $titleH + $headH + $firstH > $limit()) {
            $pdf->AddPage();
        }
        if ($title !== '') {
            $pdf->SetFont('helvetica', 'B', 9);
            $pdf->Cell(0, 5, $title, 0, 1);
        }
        $drawHeader();
        foreach ($rows as $r => $cells) {
            $h = $heights[$r];
            if ($pdf->GetY() + $need($h) > $limit()) {
                $pdf->AddPage();
                $drawHeader();
            }
            foreach ($w as $i => $cw) {
                $text = (string) ($cells[$i] ?? '');
                if ($text === '') {
                    $text = "\xE2\x80\x94";   // em dash: nothing listed
                }
                $this->tableCell($pdf, $cw, $h, $text, $align[$i] ?? 'L', $i === $last ? 1 : 0);
            }
        }
    }

    /**
     * Height a table cell needs for $text at the current font, plus
     * CELL_SLACK. PdfTextMetrics: TCPDF 6's getStringHeight() as before; on
     * TCPDF 7 the height its MultiCell() lays the text out in (its
     * getStringHeight() only estimates and under-counts wrapped lines,
     * 2026-12-15). Measured without the border on both, so rows keep TCPDF
     * 6's heights; on TCPDF 7 CELL_SLACK is the half line width the border
     * takes inside the cell at the top and bottom.
     */
    private function fitHeight(\TCPDF $pdf, float $w, string $text): float
    {
        return PdfTextMetrics::stringHeight($pdf, $w, $text) + self::CELL_SLACK;
    }

    /**
     * One bordered table cell of a row: MultiCell() with the row height as
     * both height and max height, so every cell of the row shares its height
     * ($ln 0 = next cell to the right, 1 = next row).
     *
     * TCPDF 7 (2026-12-15), so rows match TCPDF 6 (which is unchanged):
     * - its MultiCell() draws nothing at all for an empty text, border and
     *   fill included, which left holes in the table grid (Section 3 H-Codes,
     *   Section 8 Notes). An empty cell is drawn with Cell(), which keeps the
     *   border and fill.
     * - TCPDF 6 pads a bordered MultiCell() by half the line width at the top
     *   and bottom (adjustCellPadding()) and grows the cell when its text
     *   then needs more than $h. Rows are measured with CELL_SLACK (0.1 mm),
     *   the padding takes 0.2 mm, so a row whose LAST cell has the row's most
     *   lines (5+ H-codes, Section 8 notes) ends 0.1 mm lower than $h on
     *   TCPDF 6. TCPDF 7 keeps the cell at $h, so its rows drifted 0.1 mm a
     *   row (Section 4 2 mm higher after 20 such rows, page breaks moved).
     *   The next row starts where TCPDF 6 starts it.
     * - a row taller than the room left on the page (breakBeforeRow() /
     *   renderGridTable() leave a row taller than a page to split) is passed
     *   to tallRowCell().
     */
    private function tableCell(\TCPDF $pdf, float $w, float $h, string $text, string $align, int $ln, string $valign = 'M', bool $fill = false): void
    {
        if (!PdfTextMetrics::isTcpdf7()) {
            $pdf->MultiCell($w, $h, $text, 1, $align, $fill, $ln, '', '', true, 0, false, true, $h, $valign);
            return;
        }
        if ($pdf->GetY() + $h > $pdf->getPageHeight() - $pdf->getBreakMargin() + 0.0001) {
            $this->tallRowCell($pdf, $w, $text, $align, $ln, $fill);
            return;
        }
        if ($text === '') {
            $pdf->Cell($w, $h, '', 1, $ln, $align, $fill);
            return;
        }
        $y0   = $pdf->GetY();
        $page = $pdf->getPage();
        $grow = $ln === 1 ? PdfTextMetrics::stringHeight($pdf, $w, $text) + $pdf->GetLineWidth() : 0.0;
        $pdf->MultiCell($w, $h, $text, 1, $align, $fill, $ln, '', '', true, 0, false, true, $h, $valign);
        if ($grow > $h + 0.0001 && $pdf->getPage() === $page) {
            $pdf->SetY($y0 + $grow);
        }
    }

    /**
     * TCPDF 7: a cell of a row that does not fit on the page, i.e. a row
     * taller than a page (2026-12-15). TCPDF 6 splits every cell of such a
     * row over the pages at the full row height. TCPDF 7 cannot: a
     * MultiCell() taller than the room left moves to a new page (and Cell()
     * of an empty cell draws its box down past the bottom edge of a new
     * page). Here each cell's text flows from the row top over as many pages
     * as it needs, its border around the text (an empty cell: one blank
     * line), and the row ends below the cell that went furthest, not below
     * its last cell, so the next row never prints over a long cell.
     */
    private function tallRowCell(\TCPDF $pdf, float $w, string $text, string $align, int $ln, bool $fill): void
    {
        $page = $pdf->getPage();
        $x0   = $pdf->GetX();
        $y0   = $pdf->GetY();
        // Height 0: the facade flows the text over the pages (its path for a
        // cell taller than a page) instead of moving it to the next one.
        $pdf->MultiCell($w, 0, $text === '' ? ' ' : $text, 1, $align, $fill, 1);
        $end = [$pdf->getPage(), $pdf->GetY()];
        if ($this->tallRowEnd === null || $end[0] > $this->tallRowEnd[0]
            || ($end[0] === $this->tallRowEnd[0] && $end[1] > $this->tallRowEnd[1])) {
            $this->tallRowEnd = $end;
        }
        if ($ln === 0) {
            $pdf->setPage($page);
            $pdf->SetXY($x0 + $w, $y0);
            return;
        }
        [$endPage, $endY] = $this->tallRowEnd;
        $this->tallRowEnd = null;
        $pdf->setPage($endPage);
        $pdf->SetY($endY);
    }

    /**
     * Free text from the current position to the right margin: MultiCell(0,
     * $h, $text, 0, 'L'). TCPDF 6 writes it line by line and carries the
     * lines that do not fit over to the next page.
     *
     * TCPDF 7 (2026-12-15) moves the WHOLE text to the next page when it does
     * not fit, which left a label at the foot of a page with its value
     * overleaf (Section 2 "Hand Protection:"), headings with nothing under
     * them and half-empty pages. Here the lines that fit are written on this
     * page and the rest continues at the same X on the next one, as TCPDF 6
     * does, so pages break in the same places on both versions.
     *
     * TCPDF 6 also keeps the minimum height $h: a text that fits above the
     * bottom margin while $h does not continues on the next page lower by
     * the part of $h that was left over (MultiCell()'s resth). $carryMinH =
     * false leaves that out on TCPDF 7, for the last text of the document
     * (renderLegalDisclaimer()), where it would only add a trailing page with
     * nothing on it but the footer.
     */
    private function flowText(\TCPDF $pdf, float $h, string $text, bool $carryMinH = true): void
    {
        if (!PdfTextMetrics::isTcpdf7() || $text === '') {
            $pdf->MultiCell(0, $h, $text, 0, 'L');
            return;
        }
        $x    = $pdf->GetX();
        $w    = $pdf->getPageWidth() - (float) $pdf->getMargins()['right'] - $x;
        $top  = (float) $pdf->getMargins()['top'];
        $minH = $h;
        $page = 0;
        while (true) {
            $room = $pdf->getPageHeight() - $pdf->getBreakMargin() - $pdf->GetY();
            [$head, $tail] = PdfTextMetrics::splitToFit($pdf, $w, $text, $room);
            if ($head === '' && $pdf->GetY() <= $top + 0.01) {
                // Not one line fits on an empty page: leave it to TCPDF.
                $pdf->MultiCell(0, $h, $text, 0, 'L');
                return;
            }
            if ($head !== '') {
                // TCPDF 6 writes a line that fits even where the minimum
                // height would not (TCPDF 7 would move the whole cell to the
                // next page): the minimum is capped at the room left.
                $pdf->MultiCell(0, max(0.01, min($minH, $room)), $head, 0, 'L');
            }
            if ($tail === '') {
                if ($carryMinH && $page === 0 && $minH > $room + 0.0001) {
                    // The text fitted, its minimum height did not: TCPDF 6
                    // goes on at the top of the next page plus the rest.
                    $pdf->AddPage();
                    $pdf->SetY($top + $minH - $room);
                }
                return;
            }
            if ($page++ === 0) {
                // TCPDF 6 ends a text continued on a later page where the
                // text ends, or lower by the part of the minimum height that
                // was left over on the first page (more when the cursor was
                // already past the bottom margin there).
                $minH = max(0.01, $h - $room);
            }
            $pdf->AddPage();
            $pdf->SetX($x);
            $text = $tail;
        }
    }

    /**
     * Sections 3 / 8 / 12 (2026-10-19 review): a row that does not fit above
     * the bottom margin starts a new page and the table header is repeated,
     * instead of TCPDF splitting every cell and the row's last line printing
     * over the next row. A row taller than a whole page is left to split.
     */
    private function breakBeforeRow(\TCPDF $pdf, float $rowH, callable $drawHeader): void
    {
        $limit = $pdf->getPageHeight() - $pdf->getBreakMargin();
        if ($pdf->GetY() + $rowH <= $limit || $rowH > $limit - self::MARGIN_TOP_CONTINUATION - 5) {
            return;
        }
        $pdf->AddPage();
        $drawHeader();
    }

    /** Start a new page unless $mm of space is left above the bottom margin. */
    private function ensureSpace(\TCPDF $pdf, float $mm): void
    {
        if ($pdf->GetY() + $mm > $pdf->getPageHeight() - $pdf->getBreakMargin()) {
            $pdf->AddPage();
        }
    }

    /**
     * TCPDF 7 only (2026-12-15): a heading, section bar or table header is
     * not left at the foot of a page with what it introduces overleaf. $mm
     * is the heading plus the first line or row below it (a closure is only
     * measured on TCPDF 7). TCPDF 6 has the same gap (the 2026-12-14
     * baseline: Section 15 "Listed chemicals:" and a Section 8 bar + table
     * header at the foot of a page), but its output stays as it is while
     * production still runs it.
     *
     * Nothing happens at the top of a page: a new page has no more room
     * (a block taller than a page left a section bar alone on a blank page).
     * A first table row taller than a page counts as 15 mm (firstRowNeed()).
     *
     * @param float|\Closure(): float $mm
     */
    private function keepWithNext(\TCPDF $pdf, float|\Closure $mm): void
    {
        if (!PdfTextMetrics::isTcpdf7()) {
            return;
        }
        if ($pdf->GetY() <= (float) $pdf->getMargins()['top'] + 0.01) {
            return;
        }
        $this->ensureSpace($pdf, $mm instanceof \Closure ? $mm() : $mm);
    }

    /**
     * What keepWithNext() keeps of a first table row below a 5 mm table
     * header: the row, or 15 mm of it when it is taller than a page under the
     * header (breakBeforeRow() then lets it split), as renderGridTable() does.
     * Without the cap the heading moved to a new page to wait for a row that
     * never fits (TCPDF 7 only, 2026-12-15).
     */
    private function firstRowNeed(\TCPDF $pdf, float $rowH): float
    {
        $limit = $pdf->getPageHeight() - $pdf->getBreakMargin();
        return $rowH > $limit - self::MARGIN_TOP_CONTINUATION - 5 ? 15.0 : $rowH;
    }

    /**
     * Dark title bar (section headings, disclaimer): bold white text on one
     * 7 mm line. A title wider than the bar is set smaller until it fits on
     * the line, down to BAR_MIN_FONT_SIZE, and wraps only beyond that, so it
     * always prints in full. Owner, 2026-12-15: German Section 8 ("ABSCHNITT
     * 8: BEGRENZUNG UND ÜBERWACHUNG DER EXPOSITION / PERSÖNLICHE
     * SCHUTZAUSRÜSTUNG", 207 mm at 11 pt in a 184 mm bar) ran off the page and
     * printed "...PERSÖNLICHE SCHUTZAU". A title that fits prints exactly as
     * before (same Cell call) on both TCPDF versions.
     */
    private function titleBar(\TCPDF $pdf, string $text, float $size): void
    {
        [$fontSize, $wraps] = $this->titleBarFit($pdf, $text, $size);
        $pdf->SetFont('helvetica', 'B', $fontSize);
        $pdf->SetFillColor(0, 51, 102);
        $pdf->SetTextColor(255, 255, 255);
        if ($wraps) {
            $pdf->MultiCell(0, 7, $text, 0, 'L', true, 1);
        } else {
            $pdf->Cell(0, 7, $text, 0, 1, 'L', true);
        }
        $pdf->SetTextColor(0, 0, 0);
    }

    /** Height titleBar() will take, for keepWithNext(). */
    private function titleBarHeight(\TCPDF $pdf, string $text, float $size): float
    {
        [$fontSize, $wraps] = $this->titleBarFit($pdf, $text, $size);
        if (!$wraps) {
            return 7.0;
        }
        $pdf->SetFont('helvetica', 'B', $fontSize, '', 'default', false);
        return max(7.0, PdfTextMetrics::stringHeight($pdf, $this->titleBarWidth($pdf), $text));
    }

    /**
     * Font size for a title bar text, and whether it still needs to wrap at
     * the smallest size. Core font widths scale linearly with the size, so
     * the first estimate is exact up to rounding; the loop makes sure. Fonts
     * are set without output ($out = false), so measuring writes nothing to
     * the page (TCPDF 6 would otherwise add a font operator).
     *
     * @return array{0: float, 1: bool}
     */
    private function titleBarFit(\TCPDF $pdf, string $text, float $size): array
    {
        $pad = $pdf->getCellPaddings();
        $avail = $this->titleBarWidth($pdf) - (float) $pad['L'] - (float) $pad['R'];
        $pdf->SetFont('helvetica', 'B', $size, '', 'default', false);
        $width = $pdf->GetStringWidth($text);
        if ($width <= $avail) {
            return [$size, false];
        }
        $fit = floor($size * $avail / $width * 10) / 10;
        while ($fit >= self::BAR_MIN_FONT_SIZE) {
            $pdf->SetFont('helvetica', 'B', $fit, '', 'default', false);
            if ($pdf->GetStringWidth($text) <= $avail) {
                return [$fit, false];
            }
            $fit = round($fit - 0.1, 1);
        }
        return [self::BAR_MIN_FONT_SIZE, true];
    }

    /** Width of a full-width bar: the page between the body margins. */
    private function titleBarWidth(\TCPDF $pdf): float
    {
        $m = $pdf->getMargins();
        return $pdf->getPageWidth() - (float) $m['left'] - (float) $m['right'];
    }

    /**
     * Height of what a section prints first, for keepWithNext() of its bar:
     * Section 2 asks for 30 mm (renderSection2()), Section 8 starts with its
     * table header and first row, every other section with a 5 mm line.
     */
    private function firstBlockHeight(\TCPDF $pdf, int $sectionNum, array $section): float
    {
        if ($sectionNum === 2) {
            return 30.0;
        }
        $limits = $section['exposure_limits'] ?? [];
        if ($sectionNum === 8 && is_array($limits) && $limits !== []) {
            $pdf->SetFont('helvetica', '', 7);
            return 5 + $this->firstRowNeed($pdf, $this->rowFitHeight($pdf, self::S8_WIDTHS, self::section8Cells((array) reset($limits))));
        }
        return 5.0;
    }

    /**
     * Cell texts of a Section 8 exposure-limit row. Concentration: the
     * prescribed-range band attached by SDSGenerator::section8() (same band
     * as the Section 3 row for this CAS). Never print the exact percentage
     * here; snapshots older than this change carry no band and render an
     * empty cell instead.
     *
     * @return string[] CAS, chemical, type, value, units, conc. band, notes
     */
    private static function section8Cells(array $el): array
    {
        return [
            (string) ($el['cas_number']   ?? ''),
            (string) ($el['chemical_name'] ?? ''),
            (string) ($el['limit_type']   ?? ''),
            (string) ($el['value']         ?? ''),
            (string) ($el['units']         ?? ''),
            (string) ($el['concentration_range'] ?? ''),
            (string) ($el['notes']         ?? ''),
        ];
    }

    /** Height of a table row: the tallest fitHeight() of its cells, at least 5 mm. */
    private function rowFitHeight(\TCPDF $pdf, array $w, array $cells): float
    {
        $h = 5.0;
        foreach (array_values($cells) as $i => $text) {
            $h = max($h, $this->fitHeight($pdf, (float) $w[$i], (string) $text));
        }
        return $h;
    }

    /** Italic footnote under a table ("* " + text); nothing for ''. */
    private function renderTableFootnote(\TCPDF $pdf, string $text): void
    {
        $text = self::footnoteText($text);
        if ($text === '') {
            return;
        }
        $pdf->SetFont('helvetica', 'I', 7);
        $this->flowText($pdf, 3.5, '* ' . $text);
    }

    /**
     * Footnote form of a sentence written to sit inline in parentheses (the
     * inhalable-dust note): "(The listing ... use.)" -> "The listing ... use.".
     * Public for the HTML preview.
     */
    public static function footnoteText(string $text): string
    {
        $text = trim($text);
        if (preg_match('/^\((.*)\)$/su', $text, $m) === 1) {
            $text = trim($m[1]);
        }
        return $text;
    }

    /**
     * Resolve a web-relative logo path to an absolute filesystem path.
     * Returns empty string if the file doesn't exist.
     */
    private function resolveLogoPath(string $webPath): string
    {
        if ($webPath === '') {
            return '';
        }
        $absPath = App::basePath() . '/public' . $webPath;
        return file_exists($absPath) ? $absPath : '';
    }

    /**
     * Render the legal disclaimer block after the last section.
     */
    private function renderLegalDisclaimer(\TCPDF $pdf, string $disclaimer): void
    {
        if ($disclaimer === '') {
            return;
        }

        $pdf->Ln(6);

        // Header bar, kept with the first line of the text
        $barText = $this->label('disclaimer');
        $this->keepWithNext($pdf, fn(): float => $this->titleBarHeight($pdf, $barText, 10) + 2 + 4);
        $this->titleBar($pdf, $barText, 10);
        $pdf->Ln(2);

        // Body text. The last text of the sheet: on TCPDF 7 its unused minimum
        // height never starts a page with nothing on it (TCPDF 6 does when a
        // one-line text starts less than 4 mm above the bottom margin).
        $pdf->SetFont('helvetica', '', 8);
        $this->flowText($pdf, 4, $disclaimer, false);
    }
}
