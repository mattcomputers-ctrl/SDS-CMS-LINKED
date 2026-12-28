<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Core\App;
use SDS\Core\Database;
use SDS\Models\LabelTemplate;

/**
 * LabelPDFService — Generates GHS-compliant product labels as PDF.
 *
 * Supports two modes:
 *   1. Legacy hardcoded templates ("big"/"small") via generate()
 *   2. User-configurable templates via generateFromTemplate()
 *
 * Each label contains the six GHS-required elements:
 *   1. Product identifier
 *   2. Signal word
 *   3. Hazard statements (H-statements)
 *   4. Pictogram(s)
 *   5. Precautionary statements (P-statements)
 *   6. Supplier identification (name, address, phone)
 *
 * Plus: lot number, item code, optional net weight.
 *
 * Template labels print no manufacturer unless one is picked, and can print
 * as a private label: the customer's item code and description in their own
 * 'private_label_item' field (owner, 2026-12-23; generateFromTemplate()).
 * The lot number is always followed by our own product code.
 *
 * Hazard and precautionary statements print as words only, without their
 * H / P codes, in one combined statement area per label: one paragraph,
 * "Hazard Statements:" and then "Precautionary Statements:" inline, as many
 * statements as fit at 6 pt or more (owner, 2026-12-15; see
 * statementLayout()).
 *
 * A label with nothing to show there says so (owner, 2026-12-17: "It will
 * give customers confidence that the label is complete and not blank in
 * error"): no pictograms, "No GHS pictograms required." in the pictogram
 * field (pictogramNoteLayout()); no statements, "Hazard Statements: None
 * required. Precautionary Statements: None required." and, for a product
 * that is not classified, "Not classified as hazardous under OSHA 29 CFR
 * 1910.1200." (noStatementsLayout(); owner, 2026-12-18: no "HazCom 2024").
 * Never where the product's classification carries label elements (lead
 * decision, 2026-12-17; pictogramNoteApplies(), noStatementsTail()).
 */
class LabelPDFService
{
    /**
     * Minimum font size (pt) for hazard and precautionary statements and
     * their headings per OSHA requirements: the statement area shrinks from
     * the label's normal size to fit, never below this (owner, 2026-12-15).
     */
    private const MIN_STATEMENT_FONT_SIZE = 6.0;

    /** Steps (pt) the statement area shrinks in. */
    private const STATEMENT_SIZE_STEP = 0.25;

    /**
     * Smallest size (pt) of the net weight when "NET WT: ..." does not fit
     * between the lot text and the colour block at 6 pt (review 2026-12-15:
     * smaller rather than printed over the lot number).
     */
    private const NET_WEIGHT_MIN_FONT_SIZE = 4.0;

    /**
     * Private label item field (owner, 2026-12-23): the word before the code,
     * and the smallest size (pt) of a code too long for its field at 6 pt.
     */
    private const PRIVATE_LABEL_PREFIX = 'ITEM:';
    private const PRIVATE_LABEL_CODE_MIN_FONT_SIZE = 4.0;

    /**
     * A private label on OL835 (owner, 2026-12-28: "I need this to fit on
     * OL835"; "remove the color block and rearrange if needed to make more
     * space"), % of the label inside its padding: the item code and
     * description, the lot number with our code and the net weight on the top line, and
     * everything below it for the hazard information, as on our own labels.
     * 'private_label_item' is here the space at the bottom the statements
     * and the Prop 65 warning grow into (fillLabelHeight()); the item itself
     * goes to PRIVATE_LABEL_ITEM_FIELD. A manufacturer, when one is picked,
     * takes one line at the bottom (PRIVATE_LABEL_SUPPLIER_FIELD).
     */
    private const PRIVATE_LABEL_FIELDS = [
        'lot_item_code'      => ['x' => 54, 'y' => 0, 'width' => 25, 'height' => 16, 'font_size' => 7],
        'net_weight'         => ['x' => 79, 'y' => 0, 'width' => 21, 'height' => 16, 'font_size' => 7],
        'signal_word'        => ['x' => 0, 'y' => 17, 'width' => 22, 'height' => 8],
        'pictograms'         => ['x' => 0, 'y' => 25, 'width' => 22, 'height' => 35],
        'statements'         => ['x' => 23, 'y' => 17, 'width' => 77, 'height' => 43],
        'prop65_warning'     => ['x' => 0, 'y' => 61, 'width' => 100, 'height' => 19],
        'private_label_item' => ['x' => 0, 'y' => 80, 'width' => 100, 'height' => 20],
    ];
    private const PRIVATE_LABEL_ITEM_FIELD = ['x' => 0, 'y' => 0, 'width' => 54, 'height' => 15, 'font_size' => 10];
    /**
     * The top line of it (owner, 2026-12-28): nothing under 7 pt. A long item
     * code and description goes on up to 4 lines at 7 pt, everything below
     * lower ("shrink font size and then if that's not enough wrap text and
     * drop everything down to make room for another line"). A long lot
     * number with code, or net weight, takes width from it, up to where it
     * has a quarter of the label ("should have a 7 pt floor also").
     */
    private const PRIVATE_LABEL_MIN_SIZE = 7.0;
    private const PRIVATE_LABEL_MAX_LINES = 4;
    private const PRIVATE_LABEL_ITEM_MIN_WIDTH = 25.0;
    private const PRIVATE_LABEL_SUPPLIER_FIELD = ['x' => 0, 'y' => 91, 'width' => 100, 'height' => 9, 'font_size' => 6, 'align' => 'C'];

    /** Prop 65 warning: padding inside its field, and the gap between pictogram and text (mm). */
    private const PROP65_PAD = 0.8;
    private const PROP65_GAP = 0.5;

    /**
     * Smallest size (pt) of the "See SDS" note printed alone when not even
     * "Hazard Statements: <note>" fits at 6 pt (owner: the note is not a
     * statement, so it may shrink below 6 pt to fit).
     */
    private const NOTE_MIN_FONT_SIZE = 1.0;

    /** Height tolerance (mm) for the lines of the statement area to fit its frames. */
    private const FIT_EPSILON = 0.05;

    /** Ascent and descent (1/1000 em) of the core Helvetica font files of both engines. */
    private const HELVETICA_ASCENT = 931;
    private const HELVETICA_DESCENT = 225;

    /** Bold headings of the statement area, at the size of the statements. */
    private const H_HEADING = 'Hazard Statements:';
    private const P_HEADING = 'Precautionary Statements:';

    /**
     * Notes printed with the statements when they do not all fit (owner,
     * 2026-12-15). H_NOTE_MORE follows the most severe hazard statements
     * that fit; H_NOTE_NONE replaces them when not even one fits at 6 pt.
     * P_NOTE_MORE follows the precautionary statements that fit;
     * P_NOTE_NONE replaces them when not even one does.
     */
    private const H_NOTE_MORE = 'See SDS for more hazard statements, precautionary statements, and more information.';
    private const H_NOTE_NONE = 'See SDS for hazard statements, precautionary statements, and more information.';
    private const P_NOTE_MORE = 'See SDS for more precautionary statements.';
    private const P_NOTE_NONE = 'See SDS for precautionary statements and more information.';

    /**
     * A label with no hazard and no precautionary statements, and no signal
     * word or pictogram (owner, 2026-12-17; noStatementsLayout()):
     * "Hazard Statements: None required. Precautionary Statements: None
     * required.", the headings bold, then NOT_CLASSIFIED for a product that
     * is not classified (the SDS prints its OSHA not-classified sentence).
     * NONE_SHORT is the whole area where those do not fit at 6 pt.
     */
    private const NONE_REQUIRED = 'None required.';
    private const NONE_SHORT = 'No hazard or precautionary statements required.';
    private const NOT_CLASSIFIED = 'Not classified as hazardous under OSHA 29 CFR 1910.1200.';

    /** The pictogram field of a label with no pictograms; legacy sheets: where the pictograms go (owner, 2026-12-17). */
    private const NO_PICTOGRAMS = 'No GHS pictograms required.';

    /**
     * The fixed words of the statement area and the pictogram note in the
     * language the label prints in: these English constants, except on the
     * Mexico / South America label (generateSpanishFromTemplate():
     * SpanishLabel::texts(), templates/translations/es.php). 'lang' is the
     * language of the statement texts' fallback words (statementWords()).
     *
     * @var array<string,string>
     */
    private array $texts = [
        'lang'           => 'en',
        'h_heading'      => self::H_HEADING,
        'p_heading'      => self::P_HEADING,
        'h_note_more'    => self::H_NOTE_MORE,
        'h_note_none'    => self::H_NOTE_NONE,
        'p_note_more'    => self::P_NOTE_MORE,
        'p_note_none'    => self::P_NOTE_NONE,
        'none_required'  => self::NONE_REQUIRED,
        'none_short'     => self::NONE_SHORT,
        'not_classified' => self::NOT_CLASSIFIED,
        'no_pictograms'  => self::NO_PICTOGRAMS,
    ];

    /**
     * Fields of the Mexico / South America label (owner, 2026-12-17/18;
     * generateSpanishFromTemplate()), in percent of the label inside its
     * 1 mm padding, as template fields are. Designed for the OL835 label
     * (6" x 1.5": 150.4 x 36.1 mm inside): the header (PRODUCTO, IMPORTADOR,
     * HECHO EN, CLAVE DEL PRODUCTO, LOTE, FECHA DE FABRICACIÓN, CONTENIDO EN
     * KGS) on the left, full height; the signal word and the pictograms in a
     * column in the middle, the pictograms down to the foot of the label;
     * the statements on the right, full height (the room the Prop 65
     * warning and the supplier block take on the English label). A thin
     * rule in each gap. No colour block (owner, 2026-12-18: "Leave out the
     * color box on the spanish label"; its room, 86-100% of the middle
     * column, went to the pictograms). Its own layout, not a template row:
     * the OL835 template row and every other template are left as they are.
     */
    private const SPANISH_LAYOUT = [
        'header'      => ['x' => 0,  'y' => 0,  'width' => 36, 'height' => 100],
        'signal_word' => ['x' => 37, 'y' => 0,  'width' => 15, 'height' => 12],
        'pictograms'  => ['x' => 37, 'y' => 13, 'width' => 15, 'height' => 87],
        'statements'  => ['x' => 53, 'y' => 0,  'width' => 47, 'height' => 100],
    ];

    /** x (percent) of the thin vertical rules between the Spanish label's columns. */
    private const SPANISH_RULES = [36.5, 52.5];

    /**
     * Largest pictogram (mm) on the Spanish label: 10 mm as on template
     * labels (renderPictogramsField()) until the colour block left the
     * label (2026-12-18); 11 mm since, two of which still fit side by side
     * in the middle column of OL835 (22.6 mm).
     */
    private const SPANISH_PICTOGRAM_MAX = 11.0;

    /**
     * Advance widths (1/1000 em) of Helvetica and Helvetica-Bold for the
     * WinAnsi codes 32-255: the Adobe core font metrics, which is what a PDF
     * viewer prints the core fonts with. The statement area is measured with
     * these, not with GetStringWidth(): TCPDF 6.11.3 measures a few of the
     * characters differently from TCPDF 7 and from what prints ('°' 606
     * instead of 400, ']' 277, '’' 221, '€' 655), and "50°C/122°F" is in the
     * statements, so the two engines would wrap some lines differently.
     * TCPDF 7's GetStringWidth() gives these widths. A character outside
     * WinAnsi is laid out and printed as '?' (winAnsiText()), as both
     * engines print it, or dropped when it prints nothing (tidyText()).
     */
    private const HELVETICA_WIDTHS = [
        278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556,
        1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556,
        333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556,
        556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584, 278,
        556, 278, 222, 556, 333, 1000, 556, 556, 333, 1000, 667, 333, 1000, 278, 611, 278,
        278, 222, 222, 333, 333, 350, 556, 1000, 333, 1000, 500, 333, 944, 278, 500, 667,
        278, 333, 556, 556, 556, 556, 260, 556, 333, 737, 370, 556, 584, 333, 737, 333,
        400, 584, 333, 333, 333, 556, 537, 278, 333, 333, 365, 556, 834, 834, 834, 611,
        667, 667, 667, 667, 667, 667, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
        722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
        556, 556, 556, 556, 556, 556, 889, 500, 556, 556, 556, 556, 278, 278, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 584, 611, 556, 556, 556, 556, 500, 556, 500,
    ];
    private const HELVETICA_BOLD_WIDTHS = [
        278, 333, 474, 556, 556, 889, 722, 238, 333, 333, 389, 584, 278, 333, 278, 278,
        556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 333, 333, 584, 584, 584, 611,
        975, 722, 722, 722, 722, 667, 611, 778, 722, 278, 556, 722, 611, 833, 722, 778,
        667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 333, 278, 333, 584, 556,
        333, 556, 611, 556, 611, 556, 333, 611, 611, 278, 278, 556, 278, 889, 611, 611,
        611, 611, 389, 556, 333, 611, 556, 778, 556, 556, 500, 389, 280, 389, 584, 278,
        556, 278, 278, 556, 500, 1000, 556, 556, 333, 1000, 667, 333, 1000, 278, 611, 278,
        278, 278, 278, 500, 500, 350, 556, 1000, 333, 1000, 556, 333, 944, 278, 500, 667,
        278, 333, 556, 556, 556, 556, 280, 556, 333, 737, 370, 556, 584, 333, 737, 333,
        400, 584, 333, 333, 333, 611, 556, 278, 333, 333, 365, 556, 834, 834, 834, 611,
        722, 722, 722, 722, 722, 722, 1000, 722, 667, 667, 667, 667, 278, 278, 278, 278,
        722, 722, 778, 778, 778, 778, 778, 584, 778, 722, 722, 722, 722, 667, 667, 611,
        556, 556, 556, 556, 556, 556, 889, 556, 556, 556, 556, 556, 278, 278, 278, 278,
        611, 611, 611, 611, 611, 611, 611, 584, 611, 611, 611, 611, 611, 556, 611, 556,
    ];

    /** WinAnsi codes 0x80-0x9F: Unicode code point => code. */
    private const WIN_ANSI_HIGH = [
        0x20AC => 0x80, 0x201A => 0x82, 0x0192 => 0x83, 0x201E => 0x84, 0x2026 => 0x85, 0x2020 => 0x86,
        0x2021 => 0x87, 0x02C6 => 0x88, 0x2030 => 0x89, 0x0160 => 0x8A, 0x2039 => 0x8B, 0x0152 => 0x8C,
        0x017D => 0x8E, 0x2018 => 0x91, 0x2019 => 0x92, 0x201C => 0x93, 0x201D => 0x94, 0x2022 => 0x95,
        0x2013 => 0x96, 0x2014 => 0x97, 0x02DC => 0x98, 0x2122 => 0x99, 0x0161 => 0x9A, 0x203A => 0x9B,
        0x0153 => 0x9C, 0x017E => 0x9E, 0x0178 => 0x9F,
    ];

    /**
     * Statement areas already laid out (statementLayout()), by statements,
     * frame sizes and base size: every label on a sheet prints the same.
     *
     * @var array<string,array{size:float,lines:list<array>,rule:string,text:string}>
     */
    private array $statementLayouts = [];

    /**
     * "No GHS pictograms required." already laid out (pictogramNoteLayout()),
     * by box size and base size.
     *
     * @var array<string,array{size:float,lines:list<array>}|null>
     */
    private array $pictogramNotes = [];

    /**
     * Widths (1/1000 em) of words in the statement area, by style and text.
     *
     * @var array<string,float>
     */
    private array $statementWidths = [];

    /** Print resolution (dpi) pictograms are embedded at (the Image() $dpi argument). */
    private const IMAGE_DPI = 300;

    /** TCPDF 7 (the tc-lib-pdf facade) installed instead of TCPDF 6; resolved once. */
    private static ?bool $tcpdf7 = null;

    /**
     * Where a line may break inside a word: after a hyphen that joins two
     * letters ("Self-|heating"). The hyphens are tc-lib-pdf's
     * Text::HYPHEN_BREAK_ORD (HYPHEN-MINUS, ARMENIAN HYPHEN, HYPHEN, FIGURE
     * DASH, EN DASH); TCPDF 6 breaks after HYPHEN-MINUS the same way. The
     * statement area (statementLines()) breaks words there too.
     */
    private const HYPHEN_BREAK_RE = '/(?<=\p{L}[\x{002D}\x{058A}\x{2010}\x{2012}\x{2013}])(?=\p{L})/u';

    /** ZERO WIDTH SPACE: a line break opportunity the PDF engine does not print. */
    private const ZWSP = "\u{200B}";

    /**
     * TCPDF 7 only: Image() source of each pictogram already resampled, keyed
     * by path and pixel size (see imageSource()).
     *
     * @var array<string,string>
     */
    private array $resampledImages = [];

    /**
     * TCPDF 7 only: font sizes legacyFitFontSize() found, by text, box and
     * starting size (every label on a sheet prints the same blocks).
     *
     * @var array<string,float>
     */
    private array $fittedSizes = [];

    /**
     * Each word split where a line may break inside it (see wordPieces()):
     * the statement area on both engines, the supplier line on TCPDF 7.
     *
     * @var array<string,list<string>>
     */
    private array $wordPieces = [];

    /**
     * RGB fill values for the product-identification color block.
     * Keyed by the value submitted from the labels form. The 'none' option
     * has no entry: no block prints. White prints as a white box in the thin
     * black border every block has. Silver and gold are the flat colors that
     * read as such on a color laser printer (no metallic ink); gold is dark
     * enough to tell from yellow and light enough to tell from brown.
     */
    private const COLOR_BLOCK_RGB = [
        'yellow'  => [255, 221, 0],
        'red'     => [218, 37, 29],
        'blue'    => [0, 84, 166],
        'black'   => [0, 0, 0],
        'green'   => [0, 146, 69],
        'orange'  => [244, 121, 32],
        'brown'   => [123, 63, 0],
        'purple'  => [102, 45, 145],
        'white'   => [255, 255, 255],
        'silver'  => [168, 172, 178],
        'gold'    => [193, 147, 35],
    ];

    /**
     * Ordered color choices for the labels form dropdown: value => label.
     * Single source of truth shared by the view (options), the controller
     * (validation), and this service (rendering). 'none' prints no block
     * (2026-12-24: with White in the list, the empty box it printed before
     * would read as White).
     */
    public static function colorOptions(): array
    {
        // "No Color" stays first so it remains the default selection; the
        // colors follow in the owner's order (2026-12-24).
        return [
            'none'    => 'No Color',
            'yellow'  => 'Yellow',
            'red'     => 'Red',
            'blue'    => 'Blue',
            'black'   => 'Black',
            'green'   => 'Green',
            'orange'  => 'Orange',
            'brown'   => 'Brown',
            'purple'  => 'Purple/Violet',
            'white'   => 'White',
            'silver'  => 'Silver',
            'gold'    => 'Gold',
        ];
    }

    /**
     * The colors as CSS hex values ('yellow' => '#FFDD00'), for the swatch
     * on the labels form: what the label prints.
     *
     * @return array<string,string>
     */
    public static function colorHex(): array
    {
        return array_map(static fn(array $rgb): string => sprintf('#%02X%02X%02X', ...$rgb), self::COLOR_BLOCK_RGB);
    }

    // Legacy label specs (kept for backward compatibility)
    private const LABELS = [
        'big' => [
            'name'        => 'OL575WR',
            'width'       => 95.25,
            'height'      => 61.9125,
            'cols'        => 2,
            'rows'        => 4,
            'margin_left' => 11.1125,
            'margin_top'  => 11.1125,
            'h_spacing'   => 3.175,
            'v_spacing'   => 3.175,
        ],
        'small' => [
            'name'        => 'OL800WX',
            'width'       => 63.5,
            'height'      => 39.6875,
            'cols'        => 3,
            'rows'        => 6,
            'margin_left' => 9.525,
            'margin_top'  => 12.7,
            'h_spacing'   => 3.175,
            'v_spacing'   => 3.175,
        ],
    ];

    /**
     * Generate labels using a user-configurable template from the database.
     *
     * $privateLabelItem (owner, 2026-12-23) makes them private label labels:
     * the customer's item code and description print in the template's
     * 'private_label_item' field, "Have a separate space on the private label
     * for their product code and description". The lot number is followed by
     * our own base product code ($fg), as on our own labels, never the alias
     * (owner, 2026-12-28: "that just doesn't work for our current workflow"
     * without it); the PDF's title has the customer's code. They have no
     * colour block (owner, 2026-12-28). A template of OL835's size without
     * that field prints them in their own arrangement (PRIVATE_LABEL_FIELDS).
     * Null (our own labels): the field prints nothing.
     *
     * @param bool $hideManufacturer no manufacturer on the label (Section 1's otherwise)
     * @param array{code:string,description?:string}|null $privateLabelItem
     * @throws \RuntimeException when a private label item cannot be printed on this template (no field, too small for the code, or no room beside the Prop 65 warning)
     */
    public function generateFromTemplate(
        array $sdsData,
        array $fg,
        string $lotNumber,
        array $template,
        int $quantity,
        string $netWeight = '',
        bool $hideManufacturer = false,
        string $colorCode = 'none',
        ?array $privateLabelItem = null
    ): string {
        $labelW = (float) $template['label_width'];
        $labelH = (float) $template['label_height'];
        $cols   = (int) $template['cols'];
        $rows   = (int) $template['rows'];
        $mLeft  = (float) $template['margin_left'];
        $mTop   = (float) $template['margin_top'];
        $hSpace = (float) $template['h_spacing'];
        $vSpace = (float) $template['v_spacing'];
        $defaultFont = (float) $template['default_font_size'];
        // One statements field in place of the old hazard and precautionary
        // fields (owner, 2026-12-15), also for a template not yet converted
        // in the database.
        $layout = LabelTemplate::mergeStatementFields($template) ?? LabelTemplate::decodeLayout($template);

        $labelsPerSheet = $cols * $rows;

        // Extract GHS data
        $section1 = $sdsData['sections'][1] ?? [];
        $section2 = $sdsData['sections'][2] ?? [];
        $hazard   = $sdsData['hazard_result'] ?? [];

        // Our own code, printed after the lot number, on a private label too.
        $itemCode     = $fg['product_code'];
        $signalWord   = $section2['signal_word'] ?? $hazard['signal_word'] ?? null;
        $pictograms   = $section2['pictograms'] ?? $hazard['pictograms'] ?? [];
        $hStatements  = self::labelHazardStatements($section2, $hazard);
        $pStatements  = $section2['p_statements'] ?? $hazard['p_statements'] ?? [];
        // What the statement area prints when there are no statements, and
        // whether the pictogram field says none are required (owner and
        // lead decision, 2026-12-17).
        $noStatements = self::noStatementsTail($section2, $hazard, $signalWord, $pictograms);
        $pictogramNote = self::pictogramNoteApplies($section2, $hazard, $pictograms);

        $supplierName    = $section1['manufacturer_name'] ?? '';
        $supplierAddress = $section1['manufacturer_address'] ?? '';
        $supplierPhone   = $section1['manufacturer_phone'] ?? '';

        // Prop 65 warning — labels use the amended short-form warning (built
        // from the current cancer/repro chemical lists), while the SDS keeps
        // the full safe-harbor warning in $sdsData['prop65_result']['warning_text'].
        $prop65Result = $sdsData['prop65_result'] ?? [];
        $prop65Text = '';
        if (!empty($prop65Result['requires_warning'])) {
            $prop65Text = Prop65Service::shortFormWarning(
                $prop65Result['cancer_chemicals'] ?? [],
                $prop65Result['repro_chemicals'] ?? []
            );
        }

        // Create TCPDF instance
        $pdf = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
        $pdf->SetCreator('SDS System');
        $pdf->SetTitle('GHS Label - ' . ($privateLabelItem === null ? $itemCode : trim((string) $privateLabelItem['code'])));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);

        // Laid out before any label: a private label never prints without its code.
        $privateLabelLines = null;
        $arranged = false;
        if ($privateLabelItem !== null) {
            $colorCode = 'none';
            $arranged = $labelW >= 150 && $labelH >= 36 && $labelW >= 3 * $labelH   // as large as OL835 (152.4 x 38.1 mm)
                && !LabelTemplate::hasPrivateLabelField(['label_width' => $labelW, 'label_height' => $labelH, 'field_layout' => $layout]);
        }
        if ($arranged) {
            $name = (string) ($template['name'] ?? '');
            $top = $this->privateLabelTopLine($pdf, $layout, $labelW, $labelH, $defaultFont, $lotNumber . $itemCode, $netWeight);
            // Fewer lines for the item when a very long Prop 65 warning needs the room.
            $fitted = null;
            for ($maxLines = self::PRIVATE_LABEL_MAX_LINES; $fitted === null && $maxLines >= 1; $maxLines--) {
                $itemField = $this->privateLabelItemField($pdf, $top['private_label_item'], $labelW, $labelH, $defaultFont, $privateLabelItem, $name, $maxLines);
                $fitted = $this->privateLabelArrangement($layout, $top, !$hideManufacturer, $labelW, $labelH, $prop65Text, $itemField['height'] - self::PRIVATE_LABEL_ITEM_FIELD['height']);
                if ($fitted !== null) {
                    [$fitted] = $this->fitLabelHeight($pdf, $fitted, $labelW, $labelH, $defaultFont, $prop65Text, false, $hStatements, $pStatements);
                    if ($prop65Text !== '' && $this->leavesOutPrecautions($pdf, $fitted, $labelW, $labelH, $defaultFont, $hStatements, $pStatements)) {
                        $fitted = null;
                    }
                }
            }
            if ($fitted === null) {
                throw new \RuntimeException('The Prop 65 warning of this product is too long for a private label on label template "' . $name . '", so nothing was printed.');
            }
            [$layout, $moved] = [['private_label_item' => $itemField] + $fitted, false];
        } else {
            [$layout, $moved] = $this->fitLabelHeight($pdf, $layout, $labelW, $labelH, $defaultFont, $prop65Text, $privateLabelItem !== null, $hStatements, $pStatements);
        }
        if ($privateLabelItem !== null) {
            $name = (string) ($template['name'] ?? '');
            try {
                $privateLabelLines = $this->privateLabelLayout($pdf, $layout, $labelW, $labelH, $defaultFont, $privateLabelItem, $name);
            } catch (\RuntimeException $e) {
                if (!$moved) {
                    throw $e;
                }
                throw new \RuntimeException('The Prop 65 warning of this product is so long that it leaves no room for the private label item on label template "' . $name
                    . '". On Label Templates, make the Hazard & Precautionary Statements field shorter and move the Prop 65 Warning field up.', 0, $e);
            }
        }

        $labelIndex = 0;

        for ($i = 0; $i < $quantity; $i++) {
            $posOnSheet = $labelIndex % $labelsPerSheet;

            if ($posOnSheet === 0) {
                $pdf->AddPage();
            }

            $col = $posOnSheet % $cols;
            $row = intdiv($posOnSheet, $cols);

            $x = $mLeft + $col * ($labelW + $hSpace);
            $y = $mTop + $row * ($labelH + $vSpace);

            $this->renderTemplateLabel(
                $pdf, $x, $y, $labelW, $labelH, $layout, $defaultFont,
                $itemCode, $lotNumber, $signalWord,
                $pictograms, $hStatements, $pStatements,
                $supplierName, $supplierAddress, $supplierPhone,
                $netWeight, $hideManufacturer, $prop65Text, $colorCode, $noStatements, $pictogramNote,
                $privateLabelLines
            );

            $labelIndex++;
        }

        return $pdf->Output('', 'S');
    }

    /**
     * The Mexico / South America label (owner, 2026-12-17/18): all its words
     * in Spanish, on the sheet of $template (OL835: size, columns, rows,
     * margins and spacing read from the row, so a printer alignment change
     * to OL835 carries over), with its own field layout (SPANISH_LAYOUT; the
     * OL835 row's fields are not used and not changed). $quantity labels,
     * the sheet filled as generateFromTemplate() fills it.
     *
     * $sdsData is the product's SDS data in Spanish (SDSGenerator::generate()
     * / generateForResaleRawMaterial() with 'es'): the signal word, the
     * pictograms and the hazard and precautionary statements exactly as the
     * Spanish SDS's Section 2 prints them, laid out by the statement area
     * rules of the English labels (statementLayout(): words only, as many
     * as fit at 6 pt or more, "Consulte la HDS ..." for the rest; a code
     * without words takes its Spanish text, localStatementWords()), with
     * the Spanish headings and notes (SpanishLabel::texts()). No pictograms:
     * "No se requieren pictogramas SGA."; no statements: "Indicaciones de
     * Peligro: No se requieren. Consejos de Prudencia: No se requieren." and,
     * not classified, the not-classified sentence (as the English labels,
     * pictogramNoteApplies(), noStatementsTail()). No Prop 65 warning
     * (California only), no product name, no supplier block: the importer
     * is the company named on the label. No colour block either, whatever
     * colour the page has picked (owner, 2026-12-18); the page hides its
     * Color Block list while the Mexico / South America box is ticked.
     *
     * $header (all printed as given; the caller validated them):
     *   product_type      PRODUCTO
     *   importer_name     IMPORTADOR (first line)
     *   importer_address  the importer's address, one printed line per line
     *   product_code      CLAVE DEL PRODUCTO (without its pack size)
     *   lot               LOTE
     *   manufacture_date  FECHA DE FABRICACIÓN (DD/MM/AAAA)
     *   net_kg            CONTENIDO EN KGS
     * HECHO EN: EUA is fixed. The header fits its field from the template's
     * default size down to 6 pt; an importer too long for that prints
     * smaller on its own, the other header lines keeping 6 pt
     * (spanishHeaderLayout()).
     *
     * @param array<string,string> $header
     */
    public function generateSpanishFromTemplate(array $sdsData, array $template, int $quantity, array $header): string
    {
        // The Spanish words for this label only: the service's own (English)
        // words come back afterwards, also on an exception, so an English
        // label from the same service prints English (review 2026-12-18).
        $saved = $this->texts;
        $es = SpanishLabel::texts();
        foreach (array_keys($this->texts) as $k) {
            $this->texts[$k] = $es[$k];
        }
        try {
            return $this->renderSpanishSheets($sdsData, $template, $quantity, $header, $es);
        } finally {
            $this->texts = $saved;
        }
    }

    /**
     * generateSpanishFromTemplate() with the Spanish words in place: the
     * sheets of $quantity labels.
     *
     * @param array<string,string> $header
     * @param array<string,string> $es SpanishLabel::texts()
     */
    private function renderSpanishSheets(array $sdsData, array $template, int $quantity, array $header, array $es): string
    {
        $labelW = (float) $template['label_width'];
        $labelH = (float) $template['label_height'];
        $cols   = max(1, (int) $template['cols']);
        $rows   = max(1, (int) $template['rows']);
        $mLeft  = (float) $template['margin_left'];
        $mTop   = (float) $template['margin_top'];
        $hSpace = (float) $template['h_spacing'];
        $vSpace = (float) $template['v_spacing'];
        $defaultFont = (float) $template['default_font_size'];
        $labelsPerSheet = $cols * $rows;

        $section2 = $sdsData['sections'][2] ?? [];
        $hazard   = $sdsData['hazard_result'] ?? [];

        // The signal word as the Spanish SDS words it ("Peligro", "Atención");
        // an English one (a sheet not generated in Spanish) is translated
        // the same way (GHSStatements::signalWord()). Printed black, as on
        // the English labels (owner, 2026-12-18: "DANGER shouldn't be in red.
        // Let's just keep it in black so it's less scary.").
        $signalWord = $section2['signal_word'] ?? $hazard['signal_word'] ?? null;
        $signalWord = trim((string) GHSStatements::signalWord($signalWord === null ? null : (string) $signalWord, SpanishLabel::LANGUAGE));

        $pictograms    = $section2['pictograms'] ?? $hazard['pictograms'] ?? [];
        $hStatements   = self::labelHazardStatements($section2, $hazard);
        $pStatements   = $section2['p_statements'] ?? $hazard['p_statements'] ?? [];
        $noStatements  = self::noStatementsTail($section2, $hazard, $signalWord !== '' ? $signalWord : null, $pictograms);
        if ($noStatements === self::NOT_CLASSIFIED) {
            $noStatements = $this->texts['not_classified'];
        }
        $pictogramNote = self::pictogramNoteApplies($section2, $hazard, $pictograms);

        $pdf = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
        $pdf->SetCreator('SDS System');
        $pdf->SetTitle(str_replace(':code', (string) ($header['product_code'] ?? ''), $es['pdf_title']));
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);

        $paragraphs = self::spanishHeaderParagraphs($es, $header);
        for ($i = 0; $i < $quantity; $i++) {
            $posOnSheet = $i % $labelsPerSheet;
            if ($posOnSheet === 0) {
                $pdf->AddPage();
            }
            $x = $mLeft + ($posOnSheet % $cols) * ($labelW + $hSpace);
            $y = $mTop + intdiv($posOnSheet, $cols) * ($labelH + $vSpace);
            $this->renderSpanishLabel(
                $pdf, $x, $y, $labelW, $labelH, $defaultFont, $paragraphs,
                $signalWord, $pictograms, $hStatements, $pStatements,
                $noStatements, $pictogramNote
            );
        }

        return $pdf->Output('', 'S');
    }

    /**
     * Where each field of the Spanish label goes on a label at $labelX,
     * $labelY (mm): SPANISH_LAYOUT placed as template fields are placed
     * (renderTemplateLabel(): percent of the label inside its 1 mm padding).
     *
     * @return array<string,array{x:float,y:float,w:float,h:float}>
     */
    public static function spanishFieldRects(float $labelX, float $labelY, float $labelW, float $labelH): array
    {
        $pad = 1.0;
        $out = [];
        foreach (self::SPANISH_LAYOUT as $field => $pos) {
            $out[$field] = [
                'x' => $labelX + $pad + ($pos['x'] / 100) * ($labelW - 2 * $pad),
                'y' => $labelY + $pad + ($pos['y'] / 100) * ($labelH - 2 * $pad),
                'w' => ($pos['width'] / 100) * ($labelW - 2 * $pad),
                'h' => ($pos['height'] / 100) * ($labelH - 2 * $pad),
            ];
        }
        return $out;
    }

    /**
     * One Spanish label (generateSpanishFromTemplate()): the header, the
     * statement area, the signal word, the pictograms (or the note that none
     * are required) and the thin rules between the columns. No colour block
     * (owner, 2026-12-18).
     *
     * @param list<list<array{0:string,1:string}>> $paragraphs spanishHeaderParagraphs()
     */
    private function renderSpanishLabel(
        \TCPDF $pdf,
        float $labelX, float $labelY, float $labelW, float $labelH, float $defaultFont,
        array $paragraphs, string $signalWord, array $pictograms,
        array $hStatements, array $pStatements, ?string $noStatements, bool $pictogramNote
    ): void {
        $pad = 1.0;
        $f = self::spanishFieldRects($labelX, $labelY, $labelW, $labelH);

        $hf = $f['header'];
        $header = $this->spanishHeaderLayout($pdf, $paragraphs, $hf['w'], $hf['h'], $defaultFont);
        foreach ($header['blocks'] as $block) {
            if ($block['lines'] !== []) {
                $this->drawLines($pdf, [['x' => $hf['x'], 'y' => $hf['y'] + $block['top'], 'w' => $hf['w'], 'h' => $hf['h'] - $block['top']]],
                    ['size' => $block['size'], 'lines' => $block['lines']]);
            }
        }

        $statementFrames = [$f['statements']];
        $this->renderStatementArea($pdf, $statementFrames, $defaultFont, $hStatements, $pStatements, $noStatements);

        if ($signalWord !== '') {
            $sw = $f['signal_word'];
            $word = mb_strtoupper($signalWord, 'UTF-8');
            $size = $this->fitFontSize($pdf, $word, $sw['w'], $sw['h'], min($defaultFont + 2, 14), 'B');
            $pdf->SetFont('helvetica', 'B', $size);
            $pdf->SetTextColor(0, 0, 0);
            $pdf->SetXY($sw['x'], $sw['y']);
            $pdf->Cell($sw['w'], $sw['h'], $word, 0, 0, 'C', false, '', 0, false, 'T', 'C');
        }

        $pf = $f['pictograms'];
        if ($pictogramNote) {
            $noteSize = $this->pictogramNoteSize($pdf, $statementFrames, $defaultFont, $hStatements, $pStatements, $noStatements);
            $note = $this->pictogramNoteLayout($pdf, $pf['w'], $pf['h'], $noteSize);
            if ($note !== null) {
                $this->drawLines($pdf, [$pf], $note, true, true);
            }
        } else {
            $this->renderPictogramsFitted($pdf, $pf['x'], $pf['y'], $pf['w'], $pf['h'], $pictograms);
        }

        $pdf->SetLineWidth(0.2);
        $pdf->SetDrawColor(0, 0, 0);
        foreach (self::SPANISH_RULES as $xPct) {
            $rx = $labelX + $pad + ($xPct / 100) * ($labelW - 2 * $pad);
            $pdf->Line($rx, $labelY + $pad, $rx, $labelY + $labelH - $pad);
        }
    }

    /**
     * The header of the Spanish label as paragraphs of [style, text]
     * segments, each starting a new line: the bold label word with a colon
     * and its value; the importer's address lines each a paragraph of their
     * own after the IMPORTADOR line.
     *
     * @param array<string,string> $es SpanishLabel::texts()
     * @param array<string,string> $header see generateSpanishFromTemplate()
     * @return list<list<array{0:string,1:string}>>
     */
    private static function spanishHeaderParagraphs(array $es, array $header): array
    {
        $item = static fn(string $label, string $value): array => [['B', $label . ':'], ['', $value]];
        $paragraphs = [
            $item($es['product'], (string) ($header['product_type'] ?? '')),
            $item($es['importer'], (string) ($header['importer_name'] ?? '')),
        ];
        foreach (SpanishLabelLists::addressLines((string) ($header['importer_address'] ?? '')) as $line) {
            $paragraphs[] = [['', $line]];
        }
        $paragraphs[] = $item($es['made_in'], $es['country_of_origin']);
        $paragraphs[] = $item($es['product_code'], (string) ($header['product_code'] ?? ''));
        $paragraphs[] = $item($es['lot'], (string) ($header['lot'] ?? ''));
        $paragraphs[] = $item($es['manufacture_date'], (string) ($header['manufacture_date'] ?? ''));
        $paragraphs[] = $item($es['net_contents_kg'], (string) ($header['net_kg'] ?? ''));
        return $paragraphs;
    }

    /**
     * The header laid out in a field $w x $h mm (lines as statementLines()
     * makes them): every paragraph from a new line, a value that does not
     * fit on its line wrapped onto the next. The largest size from
     * $baseSize down to 6 pt (0.25 pt steps) at which it fits; when it does
     * not fit at 6 pt, the address lines are joined to the importer's name
     * with commas and the sizes tried again. When even that does not fit at
     * 6 pt, only the importer (IMPORTADOR, its name and address) prints
     * smaller, as the supplier block of the English labels does, and the
     * other lines (PRODUCTO, HECHO EN, CLAVE DEL PRODUCTO, LOTE, FECHA DE
     * FABRICACIÓN, CONTENIDO EN KGS) keep 6 pt (review 2026-12-18;
     * spanishImporterSmaller(), logged). Only when that cannot fit either
     * (a product type or code too long for the field) does all of it shrink
     * below 6 pt. Memoised.
     *
     * The layout is in blocks drawn one under the other: 'top' (mm from
     * the top of the field), 'size' (pt), 'lines' (numbered from 0 in the
     * block); one block when the header prints at one size. 'size' is the
     * smallest size printed.
     *
     * @param list<list<array{0:string,1:string}>> $paragraphs
     * @return array{size:float,rule:string,blocks:list<array{top:float,size:float,lines:list<array>}>}
     */
    private function spanishHeaderLayout(\TCPDF $pdf, array $paragraphs, float $w, float $h, float $baseSize): array
    {
        $key = md5(serialize(['es-header', $paragraphs, round($w, 6), round($h, 6), $baseSize]));
        if (isset($this->statementLayouts[$key])) {
            return $this->statementLayouts[$key];
        }
        // Address lines are the paragraphs with no bold label word.
        $joined = [];
        foreach ($paragraphs as $para) {
            if (count($para) === 1 && $para[0][0] === '' && $joined !== []) {
                $last = count($joined) - 1;
                $value = count($joined[$last]) - 1;
                $joined[$last][$value][1] = rtrim($joined[$last][$value][1], ', ') . ', ' . $para[0][1];
                continue;
            }
            $joined[] = $para;
        }
        $oneBlock = static fn(float $size, array $lines, string $rule): array => ['size' => $size, 'rule' => $rule, 'blocks' => [['top' => 0.0, 'size' => $size, 'lines' => $lines]]];
        $attempts = [['header', $paragraphs]];
        if ($joined !== $paragraphs) {
            $attempts[] = ['header, address joined', $joined];
        }
        foreach ($attempts as [$rule, $paras]) {
            foreach (self::statementSizes($baseSize, self::MIN_STATEMENT_FONT_SIZE) as $size) {
                $lines = $this->paragraphLines($pdf, $paras, $w, $h, $size);
                if ($lines !== null) {
                    return $this->statementLayouts[$key] = $oneBlock($size, $lines, $rule);
                }
            }
        }
        $smaller = $this->spanishImporterSmaller($pdf, $paragraphs, $joined, $w, $h);
        if ($smaller !== null) {
            error_log(sprintf('GHS label (es): the importer does not fit the header (%.1f x %.1f mm) at 6 pt; its name and address printed at %.2f pt, the other lines at 6 pt.', $w, $h, $smaller['size']));
            return $this->statementLayouts[$key] = $smaller;
        }
        foreach (self::statementSizes(self::MIN_STATEMENT_FONT_SIZE, self::NOTE_MIN_FONT_SIZE) as $size) {
            $lines = $this->paragraphLines($pdf, $joined, $w, $h, $size);
            if ($lines !== null) {
                error_log(sprintf('GHS label (es): the header does not fit its field (%.1f x %.1f mm) at 6 pt even with the importer smaller; printed at %.2f pt.', $w, $h, $size));
                return $this->statementLayouts[$key] = $oneBlock($size, $lines, 'header, address joined, below 6 pt');
            }
        }
        error_log(sprintf('GHS label (es): the header does not fit its field (%.1f x %.1f mm) even at %.1f pt; not printed.', $w, $h, self::NOTE_MIN_FONT_SIZE));
        return $this->statementLayouts[$key] = ['size' => self::NOTE_MIN_FONT_SIZE, 'rule' => 'header (does not fit)', 'blocks' => []];
    }

    /**
     * The header with the importer below 6 pt (spanishHeaderLayout()): the
     * paragraphs before IMPORTADOR (PRODUCTO) and after its address (HECHO
     * EN to CONTENIDO EN KGS) at 6 pt, the importer (its name and address,
     * as given or joined with commas) between them at the largest size
     * under 6 pt, down to NOTE_MIN_FONT_SIZE, at which it fits the height
     * left; the address as given before joined at the same size. Three
     * blocks; null when the other lines leave no room or the importer does
     * not fit even at the smallest size.
     *
     * @param list<list<array{0:string,1:string}>> $paragraphs spanishHeaderParagraphs()
     * @param list<list<array{0:string,1:string}>> $joined the same with the address joined to the name
     * @return array{size:float,rule:string,blocks:list<array{top:float,size:float,lines:list<array>}>}|null
     */
    private function spanishImporterSmaller(\TCPDF $pdf, array $paragraphs, array $joined, float $w, float $h): ?array
    {
        $min = self::MIN_STATEMENT_FONT_SIZE;
        $pad = self::cellPadding($pdf);
        $pitch = self::linePitch($pdf, $min);
        // The importer block: the second paragraph (IMPORTADOR) and the
        // address paragraphs after it (those with no bold word).
        $split = static function (array $paras): array {
            $end = 2;
            while ($end < count($paras) && count($paras[$end]) === 1 && $paras[$end][0][0] === '') {
                $end++;
            }
            return [array_slice($paras, 0, 1), array_slice($paras, 1, $end - 1), array_slice($paras, $end)];
        };
        [$before, $importer, $after] = $split($paragraphs);
        $forms = [['header, importer below 6 pt', $importer]];
        if ($joined !== $paragraphs) {
            $forms[] = ['header, importer below 6 pt, address joined', $split($joined)[1]];
        }
        $tall = 1000.0;   // room for any paragraph: only the number of lines is wanted
        $top = $this->paragraphLines($pdf, $before, $w, $tall, $min);
        $bottom = $this->paragraphLines($pdf, $after, $w, $tall, $min);
        if ($top === null || $bottom === null) {
            return null;
        }
        $room = $h - (count($top) + count($bottom)) * $pitch;   // the importer's height, the field's padding included
        if ($room <= $pad['T'] + $pad['B']) {
            return null;
        }
        foreach (self::statementSizes($min, self::NOTE_MIN_FONT_SIZE) as $size) {
            if ($size >= $min - 1e-9) {
                continue;   // at 6 pt the importer fits only if the whole header does
            }
            foreach ($forms as [$rule, $paras]) {
                $lines = $this->paragraphLines($pdf, $paras, $w, $room, $size);
                if ($lines !== null) {
                    $mid = count($top) * $pitch;
                    return ['size' => $size, 'rule' => $rule, 'blocks' => [
                        ['top' => 0.0, 'size' => $min, 'lines' => $top],
                        ['top' => $mid, 'size' => $size, 'lines' => $lines],
                        ['top' => $mid + count($lines) * self::linePitch($pdf, $size), 'size' => $min, 'lines' => $bottom],
                    ]];
                }
            }
        }
        return null;
    }

    /**
     * The smallest size (pt) the header of the Spanish label prints at for
     * $header (see generateSpanishFromTemplate()) on a label $labelW x
     * $labelH mm from $baseSize down (spanishHeaderLayout()): below 6 pt
     * when the importer does not fit at 6 pt (then it is the importer's
     * size), 0 when the header does not fit at all. Measures only (no label
     * is made). Used to warn when an importer or a product type is added
     * that makes the importer print below 6 pt.
     *
     * @param array<string,string> $header
     */
    public static function spanishHeaderSize(array $header, float $labelW, float $labelH, float $baseSize): float
    {
        $svc = new self();
        $pdf = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
        $f = self::spanishFieldRects(0.0, 0.0, $labelW, $labelH)['header'];
        $layout = $svc->spanishHeaderLayout($pdf, self::spanishHeaderParagraphs(SpanishLabel::texts(), $header), $f['w'], $f['h'], $baseSize);
        return $layout['blocks'] === [] ? 0.0 : (float) $layout['size'];
    }

    /**
     * Lines of $paragraphs at $size pt in one field $w x $h mm, each
     * paragraph from a new line (statementLines() for each), numbered down
     * the field; null when they do not all fit its height (less the cell
     * padding, FIT_EPSILON tolerated) or a character is wider than a line.
     *
     * @param list<list<array{0:string,1:string}>> $paragraphs
     * @return list<array{frame:int,line:int,runs:list<array>}>|null
     */
    private function paragraphLines(\TCPDF $pdf, array $paragraphs, float $w, float $h, float $size): ?array
    {
        $pad = self::cellPadding($pdf);
        $lineH = self::linePitch($pdf, $size);
        $room = (int) floor(($h - $pad['T'] - $pad['B'] + self::FIT_EPSILON) / $lineH);
        $out = [];
        foreach ($paragraphs as $segments) {
            // As tall as the lines left need: a paragraph that does not fit them is null.
            $left = $room - count($out);
            if ($left < 1) {
                return null;
            }
            $lines = $this->statementLines($pdf, $segments, [[$w, $pad['T'] + $pad['B'] + $left * $lineH]], $size);
            if ($lines === null) {
                return null;
            }
            foreach ($lines as $line) {
                $out[] = ['frame' => 0, 'line' => count($out), 'runs' => $line['runs']];
            }
        }
        return $out;
    }

    /**
     * The pictograms of the Spanish label in a field $w x $h mm: as large as
     * they fit (at most SPANISH_PICTOGRAM_MAX), the number per row that
     * gives the largest size (fewer rows when two give the same), each row
     * centred, the block centred in the field's height, 0.5 mm apart.
     */
    private function renderPictogramsFitted(\TCPDF $pdf, float $x, float $y, float $w, float $h, array $codes): void
    {
        $paths = $this->getAvailablePictograms($codes);
        $n = count($paths);
        if ($n === 0) {
            return;
        }
        $gap = 0.5;
        $best = 0.0;
        $bestPerRow = 1;
        $bestRows = $n;
        for ($perRow = 1; $perRow <= $n; $perRow++) {
            $rows = (int) ceil($n / $perRow);
            $s = min(self::SPANISH_PICTOGRAM_MAX, ($w - ($perRow - 1) * $gap) / $perRow, ($h - ($rows - 1) * $gap) / $rows);
            if ($s > $best + 1e-9 || (abs($s - $best) <= 1e-9 && $rows < $bestRows)) {
                [$best, $bestPerRow, $bestRows] = [$s, $perRow, $rows];
            }
        }
        if ($best < 1.0) {
            return;
        }
        $curY = $y + max(0.0, ($h - ($bestRows * $best + ($bestRows - 1) * $gap)) / 2);
        $idx = 0;
        for ($row = 0; $row < $bestRows; $row++) {
            $inRow = min($bestPerRow, $n - $idx);
            $curX = $x + max(0.0, ($w - ($inRow * $best + ($inRow - 1) * $gap)) / 2);
            for ($c = 0; $c < $inRow; $c++) {
                $path = $paths[$idx++];
                $pdf->Image($this->imageSource($path, $best, $best), $curX, $curY, $best, $best, '', '', '', true, self::IMAGE_DPI, '', false, false, 0);
                $curX += $best + $gap;
            }
            $curY += $best + $gap;
        }
    }

    /**
     * The characters of $text a label cannot print (each once, in order):
     * those outside the core font's WinAnsi encoding, which print as '?'
     * (winAnsiText()). Latin-1 letters (á é í ó ú ñ ü ç ...) and the
     * Windows-1252 punctuation (’ “ ” – — € ...) print.
     *
     * @return list<string>
     */
    public static function unprintableCharacters(string $text): array
    {
        if (!mb_check_encoding($text, 'UTF-8') || !preg_match_all('/[^\x{20}-\x{7E}\x{A0}-\x{FF}]/u', $text, $m)) {
            return [];
        }
        $out = [];
        foreach ($m[0] as $char) {
            if (!isset(self::WIN_ANSI_HIGH[mb_ord($char, 'UTF-8')])) {
                $out[$char] = true;
            }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * Render a single label using the template's field layout.
     *
     * Each field is positioned by percentage (x, y, width, height: 0-100)
     * of the label area. Content auto-shrinks font to fit the field.
     *
     * @param ?string $noStatements what the statement area prints when there
     *                              are no statements (noStatementsTail())
     * @param bool $pictogramNote "No GHS pictograms required." in the
     *                            pictogram field (pictogramNoteApplies())
     * @param ?array $privateLabelLines privateLabelLayout(); null on our own labels
     */
    private function renderTemplateLabel(
        \TCPDF $pdf,
        float $labelX, float $labelY, float $labelW, float $labelH,
        array $layout, float $defaultFont,
        string $itemCode, string $lotNumber, ?string $signalWord,
        array $pictograms, array $hStatements, array $pStatements,
        string $supplierName, string $supplierAddress, string $supplierPhone,
        string $netWeight, bool $hideManufacturer, string $prop65Text = '',
        string $colorCode = 'none', ?string $noStatements = null,
        bool $pictogramNote = false, ?array $privateLabelLines = null
    ): void {
        $pad = 1.0; // mm padding inside label

        // One statement area (owner, 2026-12-15): the 'statements' field,
        // drawn where it comes; without one, the old hazard and
        // precautionary statements fields, drawn where the first of them
        // comes.
        [$statementFrames, $statementSize, $oneField] = self::templateStatementFrames($layout, $labelX, $labelY, $labelW, $labelH, $pad, $defaultFont);
        $statementsDrawn = false;
        // y (mm) of the full-width divider lines drawn under the lot and net
        // weight fields; no colour block crosses one (colorBlockSpan()).
        $dividers = [];
        // The net weight's room between the lot text and a colour block.
        [$netLeft, $netRight, $netRightMost] = $netWeight !== ''
            ? $this->netWeightLimits($pdf, $layout, $labelX, $labelY, $labelW, $labelH, $pad, $defaultFont, $lotNumber, $itemCode, $colorCode)
            : [null, null, null];

        foreach ($layout as $fieldType => $pos) {
            // The color block is drawn last (below) so it's never covered by
            // another field and its z-order is deterministic.
            if ($fieldType === 'color_block') {
                continue;
            }
            if (!isset($pos['x'], $pos['y'], $pos['width'], $pos['height'])) {
                continue;
            }

            // Convert percentage to mm coordinates
            $fx = $labelX + $pad + ($pos['x'] / 100) * ($labelW - 2 * $pad);
            $fy = $labelY + $pad + ($pos['y'] / 100) * ($labelH - 2 * $pad);
            $fw = ($pos['width'] / 100) * ($labelW - 2 * $pad);
            $fh = ($pos['height'] / 100) * ($labelH - 2 * $pad);

            // Skip fields with no real space
            if ($fw < 1 || $fh < 1) continue;

            // Use per-field font size override if set, otherwise fall back to template default
            $fieldFont = isset($pos['font_size']) && (float) $pos['font_size'] > 0
                ? (float) $pos['font_size']
                : $defaultFont;

            switch ($fieldType) {
                case 'lot_item_code':
                    $fieldBold = !isset($pos['bold']) || !empty($pos['bold']);
                    $this->renderLotItemCode($pdf, $fx, $fy, $fw, $fh, $fieldFont, $lotNumber, $itemCode, $fieldBold, $labelX + $pad, $labelW - 2 * $pad);
                    $dividers[] = $fy + $fh;
                    break;

                case 'net_weight':
                    if ($netWeight !== '') {
                        $fieldBold = !isset($pos['bold']) || !empty($pos['bold']);
                        $this->renderNetWeight($pdf, $fx, $fy, $fw, $fh, $fieldFont, $netWeight, $fieldBold, $labelX + $pad, $labelW - 2 * $pad, $netLeft, $netRight, $netRightMost);
                        $dividers[] = $fy + $fh;
                    }
                    break;

                case 'pictograms':
                    if ($pictogramNote) {
                        // Owner, 2026-12-17: say so, centred in the field,
                        // never larger than the statements.
                        $noteSize = $this->pictogramNoteSize($pdf, $statementFrames, $statementSize, $hStatements, $pStatements, $noStatements);
                        $note = $this->pictogramNoteLayout($pdf, $fw, $fh, $noteSize);
                        if ($note !== null) {
                            $this->drawLines($pdf, [['x' => $fx, 'y' => $fy, 'w' => $fw, 'h' => $fh]], $note, true, true);
                        }
                    } else {
                        $this->renderPictogramsField($pdf, $fx, $fy, $fw, $fh, $pictograms);
                    }
                    break;

                case 'signal_word':
                    if ($signalWord) {
                        $this->renderSignalWord($pdf, $fx, $fy, $fw, $fh, $fieldFont, $signalWord);
                    }
                    break;

                case 'statements':
                case 'hazard_statements':
                case 'precautionary_statements':
                    // With a 'statements' field the old fields print nothing.
                    if (!$statementsDrawn && ($fieldType === 'statements') === $oneField) {
                        $this->renderStatementArea($pdf, $statementFrames, $statementSize, $hStatements, $pStatements, $noStatements);
                        $statementsDrawn = true;
                    }
                    break;

                case 'prop65_warning':
                    if ($prop65Text !== '') {
                        $this->renderProp65Warning($pdf, $fx, $fy, $fw, $fh, $fieldFont, $prop65Text, !empty($pos['small_symbol']));
                    }
                    break;

                case 'private_label_item':
                    if ($privateLabelLines !== null) {
                        // A line above it as above the supplier block, unless it is at the top of the label.
                        if ((float) $pos['y'] > 0) {
                            $pdf->SetLineWidth(0.3);
                            $pdf->Line($fx, $fy, $fx + $fw, $fy);
                            $pdf->SetLineWidth(0.2);
                        }
                        $this->drawLines($pdf, [['x' => $fx, 'y' => $fy, 'w' => $fw, 'h' => $fh]], $privateLabelLines, false, true);
                    }
                    break;

                case 'supplier_info':
                    if (!$hideManufacturer) {
                        $fieldAlign = isset($pos['align']) ? strtoupper((string) $pos['align']) : 'C';
                        $dividerTop = !isset($pos['divider_top']) || !empty($pos['divider_top']);
                        $this->renderSupplierInfo($pdf, $fx, $fy, $fw, $fh, $fieldFont, $supplierName, $supplierAddress, $supplierPhone, $fieldAlign, $dividerTop);
                    }
                    break;
            }
        }

        // ── Product-identification color block (drawn last, on top) ──────
        $this->renderColorBlockForLabel(
            $pdf, $labelX, $labelY, $labelW, $labelH, $pad, $layout, $colorCode, $dividers
        );
    }

    /**
     * Top and height of a colour block at $by, $bh high, so that no divider
     * line under the lot / net weight row crosses it (owner, 2026-12-15:
     * "The bottom of the color box should align with the horizontal divider
     * line"; OL800WX's and OL575WR's blocks ran 2-3 mm below it). A line
     * crossing the block keeps its larger part: the part above (the usual
     * case: the bottom moves up to the line) or, for a block mostly below
     * the line, the part below (the top moves down to it). x and width
     * stay. A block that ends at or above the line (OL835, OL2097WR), or lies
     * wholly below it, is unchanged.
     *
     * @param list<float> $dividers y (mm) of the divider lines drawn
     * @return array{0:float,1:float} [y, height]
     */
    private static function colorBlockSpan(float $by, float $bh, array $dividers): array
    {
        sort($dividers);
        foreach ($dividers as $lineY) {
            if ($lineY > $by + 1e-6 && $lineY < $by + $bh - 1e-6) {
                $above = $lineY - $by;
                $below = $by + $bh - $lineY;
                if ($above >= $below) {
                    $bh = $above;
                } else {
                    [$by, $bh] = [$lineY, $below];
                }
            }
        }
        return [$by, $bh];
    }

    /**
     * Where the colour block of a label goes before colorBlockSpan(): null
     * for no colour ('none' or an unknown code: no block), else a placed
     * 'color_block' field (null under 1 mm either way), else the default
     * top-right square.
     *
     * @return array{x:float,y:float,w:float,h:float}|null
     */
    private static function colorBlockRect(array $layout, float $labelX, float $labelY, float $labelW, float $labelH, float $pad, string $colorCode): ?array
    {
        if (!isset(self::COLOR_BLOCK_RGB[strtolower(trim($colorCode))])) {
            return null;
        }
        $pos = $layout['color_block'] ?? null;
        if (is_array($pos) && isset($pos['x'], $pos['y'], $pos['width'], $pos['height'])) {
            $r = [
                'x' => $labelX + $pad + ($pos['x'] / 100) * ($labelW - 2 * $pad),
                'y' => $labelY + $pad + ($pos['y'] / 100) * ($labelH - 2 * $pad),
                'w' => ($pos['width'] / 100) * ($labelW - 2 * $pad),
                'h' => ($pos['height'] / 100) * ($labelH - 2 * $pad),
            ];
            return $r['w'] < 1 || $r['h'] < 1 ? null : $r;
        }
        // No placed field: a default block.
        $size = min($labelW - 2 * $pad, $labelH - 2 * $pad) * 0.16;
        $size = max(3.0, min($size, 8.0)); // clamp to a sensible 3–8 mm square
        return ['x' => $labelX + $labelW - $pad - $size, 'y' => $labelY + $pad, 'w' => $size, 'h' => $size];
    }

    /**
     * Draw the product color block for a single label.
     *
     * Position priority:
     *   1. A 'color_block' field explicitly placed in the template layout.
     *   2. Otherwise a default square in the top-right corner.
     *
     * No color ('none', or an unknown code) draws nothing. A color fills the
     * block inside a thin black border (white: a white box). No divider line
     * crosses it (colorBlockSpan()).
     *
     * @param list<float> $dividers y (mm) of the lot / net weight divider lines drawn
     */
    private function renderColorBlockForLabel(
        \TCPDF $pdf,
        float $labelX, float $labelY, float $labelW, float $labelH,
        float $pad, array $layout, string $colorCode, array $dividers = []
    ): void {
        $block = self::colorBlockRect($layout, $labelX, $labelY, $labelW, $labelH, $pad, $colorCode);
        if ($block === null) {
            return;
        }
        [$by, $bh] = self::colorBlockSpan($block['y'], $block['h'], $dividers);
        $this->renderColorBlock($pdf, $block['x'], $by, $block['w'], $bh, $colorCode);
    }

    /**
     * Render the color block rectangle: the color inside a thin black
     * border. Restores TCPDF draw/fill/line defaults before returning.
     */
    private function renderColorBlock(\TCPDF $pdf, float $x, float $y, float $w, float $h, string $colorCode): void
    {
        $rgb = self::COLOR_BLOCK_RGB[strtolower(trim($colorCode))] ?? null;
        if ($rgb === null) {
            return;
        }

        $pdf->SetLineWidth(0.3);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->SetFillColor($rgb[0], $rgb[1], $rgb[2]);
        $pdf->Rect($x, $y, $w, $h, 'DF');

        // Restore defaults so later drawing (e.g. dividers) is unaffected.
        $pdf->SetLineWidth(0.2);
        $pdf->SetDrawColor(0, 0, 0);
        $pdf->SetFillColor(0, 0, 0);
    }

    // ── Template-based field renderers ────────────────────────────────────

    /**
     * The three fields of the top line, in the template's own text size and
     * weight: the lot number with our code ($lotText) and the net weight at
     * the largest size that fits their fields, PRIVATE_LABEL_MIN_SIZE or
     * more. One that does not fit at that size gets a wider field, from the
     * item's. Only when that would leave the item less than
     * PRIVATE_LABEL_ITEM_MIN_WIDTH do they get smaller, as on our own labels.
     *
     * @return array{private_label_item:array,lot_item_code:array,net_weight:array}
     */
    private function privateLabelTopLine(\TCPDF $pdf, array $template, float $labelW, float $labelH, float $defaultFont, string $lotText, string $netWeight): array
    {
        $texts = ['lot_item_code' => 'LOT: ' . $lotText, 'net_weight' => $netWeight === '' ? '' : 'NET WT: ' . $netWeight];
        $pad = self::cellPadding($pdf);
        $fields = [];
        foreach ($texts as $key => $text) {
            $field = self::PRIVATE_LABEL_FIELDS[$key];
            if (isset($template[$key]['bold'])) {
                $field['bold'] = $template[$key]['bold'];
            }
            $size = (float) ($template[$key]['font_size'] ?? 0) ?: (float) $field['font_size'];
            // The text (measured in one weight, as fitFontSize() does) and the cell's padding.
            $needs = static function (float $size) use ($pdf, $pad, $text, $field, $labelW): float {
                $pdf->SetFont('helvetica', !isset($field['bold']) || !empty($field['bold']) ? 'B' : '', $size);
                return ($pdf->GetStringWidth($text) + $pad['L'] + $pad['R'] + self::FIT_EPSILON) / ($labelW - 2) * 100;
            };
            while ($size > self::PRIVATE_LABEL_MIN_SIZE && $needs($size) > $field['width']) {
                $size -= 0.25;
            }
            $field['font_size'] = max($size, self::PRIVATE_LABEL_MIN_SIZE);
            if ($text !== '') {
                $field['width'] = max($field['width'], $needs($field['font_size']));
            }
            $fields[$key] = $field;
        }
        $over = $fields['lot_item_code']['width'] + $fields['net_weight']['width'] - (100 - self::PRIVATE_LABEL_ITEM_MIN_WIDTH);
        if ($over > 0) {
            $scale = 1 - $over / ($fields['lot_item_code']['width'] + $fields['net_weight']['width']);
            $fields['lot_item_code']['width'] *= $scale;
            $fields['net_weight']['width'] *= $scale;
        }
        $fields['net_weight']['x'] = 100 - $fields['net_weight']['width'];
        $fields['lot_item_code']['x'] = $fields['net_weight']['x'] - $fields['lot_item_code']['width'];
        return ['private_label_item' => ['width' => $fields['lot_item_code']['x']] + self::PRIVATE_LABEL_ITEM_FIELD] + $fields;
    }

    /**
     * The item's field $field, higher when its code and description need 2
     * to $maxLines lines at PRIVATE_LABEL_MIN_SIZE. What does not fit even
     * then (some 180 characters) goes smaller and is then cut
     * (privateLabelLayout()).
     */
    private function privateLabelItemField(\TCPDF $pdf, array $field, float $labelW, float $labelH, float $defaultFont, array $item, string $templateName, int $maxLines): array
    {
        $pad = self::cellPadding($pdf);
        for ($lines = 1; $lines <= $maxLines; $lines++) {
            $height = ($lines * self::linePitch($pdf, self::PRIVATE_LABEL_MIN_SIZE) + $pad['T'] + $pad['B']) / ($labelH - 2) * 100;
            $field['height'] = max($field['height'], $height);
            if ($this->privateLabelLayout($pdf, ['private_label_item' => $field], $labelW, $labelH, $defaultFont, $item, $templateName, self::PRIVATE_LABEL_MIN_SIZE) !== null) {
                break;
            }
        }
        return $field;
    }

    /**
     * PRIVATE_LABEL_FIELDS, the lot number and net weight as $top has them
     * (privateLabelTopLine()), with the manufacturer's line when there is one,
     * in the template's own text sizes. A Prop 65
     * warning too long for its space at 6 pt (about 20 chemicals) starts
     * higher, and the statements and pictograms end above it. $drop: how much
     * lower (%) everything under the top line goes for a longer item text.
     *
     * @return ?array null: the warning would leave the statements under a fifth of the label (over 900 characters)
     */
    private function privateLabelArrangement(array $template, array $top, bool $supplier, float $labelW, float $labelH, string $prop65Text, float $drop): ?array
    {
        $fields = ['lot_item_code' => $top['lot_item_code'], 'net_weight' => $top['net_weight']] + self::PRIVATE_LABEL_FIELDS;
        if ($drop > 0) {
            foreach (['signal_word', 'pictograms', 'statements', 'prop65_warning'] as $key) {
                $fields[$key]['y'] += $drop;
            }
            $fields['lot_item_code']['height'] += $drop;
            $fields['net_weight']['height'] += $drop;
            // Still 1 mm of it above the manufacturer's line.
            $fields['private_label_item']['y'] = min(86.0, $fields['private_label_item']['y'] + $drop);
            $fields['private_label_item']['height'] = 100 - $fields['private_label_item']['y'];
            $fields['prop65_warning']['height'] = $fields['private_label_item']['y'] - $fields['prop65_warning']['y'];
        }
        if ($supplier) {
            $fields['supplier_info'] = self::PRIVATE_LABEL_SUPPLIER_FIELD;
            $fields['private_label_item']['height'] = $fields['supplier_info']['y'] - 2 - $fields['private_label_item']['y'];   // 0.7 mm clear of its line
        }
        // Without a statements field: the old hazard statements field's size.
        $template['statements'] ??= $template['hazard_statements'] ?? $template['precautionary_statements'] ?? null;
        foreach ($fields as $key => $field) {
            foreach (['font_size', 'bold'] as $style) {
                if (!in_array($key, ['private_label_item', 'lot_item_code', 'net_weight'], true) && isset($template[$key][$style]) && ($style === 'bold' || (float) $template[$key][$style] > 0)) {
                    $fields[$key][$style] = $template[$key][$style];
                }
            }
        }
        if ($prop65Text !== '') {
            $end = $fields['private_label_item']['y'] + $fields['private_label_item']['height'];
            $y = $end - ($this->prop65Height($labelW - 2, 6.0, $prop65Text) + self::FIT_EPSILON) / ($labelH - 2) * 100;
            if ($y < $fields['statements']['y'] + 18) {
                return null;
            }
            if ($y < $fields['prop65_warning']['y']) {
                $fields['prop65_warning']['height'] += $fields['prop65_warning']['y'] - $y;
                $fields['prop65_warning']['y'] = $y;
                foreach (['statements', 'pictograms'] as $key) {
                    $fields[$key]['height'] = min($fields[$key]['height'], $y - $fields[$key]['y']);
                }
            }
        }
        return $fields;
    }

    /**
     * Whether the precautionary statements would be missing with no word of
     * the SDS: every hazard statement fits, and not even the "See SDS" note
     * after them (chooseStatementLayout()).
     */
    private function leavesOutPrecautions(\TCPDF $pdf, array $layout, float $labelW, float $labelH, float $defaultFont, array $hStatements, array $pStatements): bool
    {
        [$frames, $size] = self::templateStatementFrames($layout, 0.0, 0.0, $labelW, $labelH, 1.0, $defaultFont);
        $dims = array_map(static fn(array $f): array => [$f['w'], $f['h']], $frames);
        return $dims !== [] && $this->statementLayout($pdf, $hStatements, $pStatements, $dims, $size)['rule'] === 'a: all H, no room for P';
    }

    /**
     * The template's fields for one label: the Prop 65 warning at the size it
     * fits (fitProp65Warning()), then it and the statements over all the
     * height there is (fillLabelHeight()). When not every statement prints
     * and more do with the small Prop 65 symbol (as tall as a line of its
     * text instead of about two), the symbol is small.
     *
     * @return array{0:array,1:bool} the layout, and whether the private label field gave up room
     */
    private function fitLabelHeight(\TCPDF $pdf, array $layout, float $labelW, float $labelH, float $defaultFont, string $prop65Text, bool $privateLabel, array $hStatements, array $pStatements): array
    {
        $fit = function (array $layout) use ($labelW, $labelH, $defaultFont, $prop65Text, $privateLabel): array {
            $moved = false;
            if ($prop65Text !== '') {
                [$layout, $moved] = $this->fitProp65Warning($layout, $labelW, $labelH, $defaultFont, $prop65Text, $privateLabel);
            }
            return [$this->fillLabelHeight($layout, $labelW, $labelH, $defaultFont, $prop65Text, $privateLabel), $moved];
        };
        $fitted = $fit($layout);
        if ($prop65Text === '' || !isset($layout['prop65_warning'], $layout['private_label_item']) || ($hStatements === [] && $pStatements === [])) {
            return $fitted;
        }
        // The statements that print: whether all of them do, and how much text.
        $printed = function (array $layout) use ($pdf, $labelW, $labelH, $defaultFont, $hStatements, $pStatements): array {
            [$frames, $size] = self::templateStatementFrames($layout, 0.0, 0.0, $labelW, $labelH, 1.0, $defaultFont);
            if ($frames === []) {
                return [true, 0];
            }
            $s = $this->statementLayout($pdf, $hStatements, $pStatements, array_map(static fn(array $f): array => [$f['w'], $f['h']], $frames), $size);
            return [$s['rule'] === 'a: all H' || str_ends_with($s['rule'], 'all P'), strlen($s['text'])];
        };
        $normal = $printed($fitted[0]);
        if ($normal[0]) {
            return $fitted;
        }
        $layout['prop65_warning']['small_symbol'] = true;
        $small = $fit($layout);
        return $printed($small[0]) > $normal ? $small : $fitted;
    }

    /**
     * The size at which a long Prop 65 warning fits (owner, 2026-12-24: "If
     * prop65 warnings need to be listed the bottom needs to resize to fit the
     * prop65 warning too"), for a template with a 'private_label_item' field
     * below it (OL835). The warning runs on below its field when it is long;
     * it is set smaller, down to 6 pt, until it ends above the private label
     * field, or on our own label (which has no such field) above that
     * field's bottom, or above a field between them (nextFieldBelow()). When
     * it does not at 6 pt, the field of a private label starts where the
     * warning ends and keeps its bottom.
     *
     * @return array{0:array,1:bool} the layout, and whether the private label field gave up room
     */
    private function fitProp65Warning(array $layout, float $labelW, float $labelH, float $defaultFont, string $prop65Text, bool $privateLabel): array
    {
        $warning = $layout['prop65_warning'] ?? null;
        $item = $layout['private_label_item'] ?? null;
        foreach ([$warning, $item] as $pos) {
            if (!is_array($pos) || !isset($pos['x'], $pos['y'], $pos['width'], $pos['height'])) {
                return [$layout, false];
            }
        }
        $innerW = $labelW - 2;
        $innerH = $labelH - 2;
        $w = ($warning['width'] / 100) * $innerW;
        if ($w < 1 || ($warning['height'] / 100) * $innerH < 1   // not printed (renderTemplateLabel())
            || $item['y'] <= $warning['y']
            || $item['x'] >= $warning['x'] + $warning['width'] || $warning['x'] >= $item['x'] + $item['width']) {
            return [$layout, false];
        }
        $bottom = $privateLabel ? (float) $item['y'] : min(100.0, $item['y'] + $item['height']);
        $to = self::nextFieldBelow($layout, 'prop65_warning', $bottom, $innerW, $innerH) ?? $bottom;
        $room = (($to - $warning['y']) / 100) * $innerH;
        $base = max(6.0, isset($warning['font_size']) && (float) $warning['font_size'] > 0 ? (float) $warning['font_size'] : $defaultFont);
        $height = 0.0;
        foreach (self::statementSizes($base, 6.0) as $size) {
            $height = $this->prop65Height($w, $size, $prop65Text, !empty($warning['small_symbol']));
            $layout['prop65_warning']['font_size'] = $size;
            if ($height <= $room) {
                return [$layout, false];
            }
        }
        if (!$privateLabel || $to < $bottom) {
            error_log(sprintf('GHS label: the Prop 65 warning does not fit its space at 6 pt (%.1f mm needed, %.1f mm there).', $height, $room));
            return [$layout, false];
        }
        $down = ($height - $room) / $innerH * 100;
        $layout['private_label_item']['y'] = $item['y'] + $down;
        $layout['private_label_item']['height'] = max(0.0, $item['height'] - $down);
        return [$layout, true];
    }

    /**
     * How far down (% of the height) a field may reach: to the next field
     * under it, else to $bottom. The lot number and net weight rows count
     * wherever they are: their divider line crosses the whole label, and a
     * long lot number runs past its field. Null when one of these fields is
     * already over it (it then stays as laid out).
     */
    private static function nextFieldBelow(array $layout, string $field, float $bottom, float $innerW, float $innerH): ?float
    {
        // As renderTemplateLabel(): at least 1 mm x 1 mm prints; with a
        // 'statements' field the two old fields print nothing.
        $prints = static fn($pos): bool => is_array($pos) && isset($pos['x'], $pos['y'], $pos['width'], $pos['height'])
            && ($pos['width'] / 100) * $innerW >= 1 && ($pos['height'] / 100) * $innerH >= 1;
        $skip = [$field, 'private_label_item', ...($prints($layout['statements'] ?? null) ? ['hazard_statements', 'precautionary_statements'] : [])];
        $f = $layout[$field];
        $end = $f['y'] + $f['height'];
        foreach ($layout as $key => $pos) {
            if (in_array($key, $skip, true) || !$prints($pos) || $pos['y'] + $pos['height'] <= $f['y'] + 1e-6
                || (!in_array($key, ['lot_item_code', 'net_weight'], true)
                    && min($f['x'] + $f['width'], $pos['x'] + $pos['width']) - max($f['x'], $pos['x']) <= 1e-6)) {
                continue;
            }
            if ($pos['y'] < $end - 1e-6) {
                return null;
            }
            $bottom = min($bottom, (float) $pos['y']);
        }
        return $bottom;
    }

    /**
     * The statements and the Prop 65 warning use all the height the label
     * has (owner, 2026-12-24: "on the non private label versions of the
     * labels, the hazard and precautionary statement and prop65 utilizes
     * the whole label"; "I only want that vertical space taken up by the
     * private label code and description to be taken up on the private label
     * version").
     *
     * For a template with a 'private_label_item' field below them (OL835):
     *   - our own label: that field is not part of it, its space is theirs;
     *   - a private label: they end above it.
     * The Prop 65 warning takes the height of its text, at the bottom of
     * that space, and never starts above its field's own top (a long one
     * starts there, as before). The statements get the rest: down to the
     * warning, or all of it when the product has none. A field never gets
     * less room than the template gives it, and never grows over another
     * field or into a space that is not above the private label field. A
     * template without that field prints as it is laid out.
     */
    private function fillLabelHeight(array $layout, float $labelW, float $labelH, float $defaultFont, string $prop65Text, bool $privateLabel): array
    {
        $innerW = $labelW - 2;
        $innerH = $labelH - 2;
        // As renderTemplateLabel(): at least 1 mm x 1 mm prints.
        $prints = static fn($pos): bool => is_array($pos) && isset($pos['x'], $pos['y'], $pos['width'], $pos['height'])
            && ($pos['width'] / 100) * $innerW >= 1 && ($pos['height'] / 100) * $innerH >= 1;
        $item = $layout['private_label_item'] ?? null;
        if (!$privateLabel) {
            unset($layout['private_label_item']);
        }
        if (!$prints($item)) {
            return $layout;
        }

        $pad = self::PROP65_PAD / $innerH * 100;
        $bottom = $privateLabel ? (float) $item['y'] : min(100.0, $item['y'] + $item['height']);
        // How far down (%) a field may reach, or null when the space is not under it.
        $reach = static function (string $field, array $layout) use ($item, $bottom, $pad, $innerW, $innerH): ?float {
            $f = $layout[$field];
            if (min($f['x'] + $f['width'], $item['x'] + $item['width']) - max($f['x'], $item['x']) <= 1e-6 || $item['y'] < $f['y'] + $f['height'] - 1e-6) {
                return null;
            }
            $to = self::nextFieldBelow($layout, $field, $bottom, $innerW, $innerH);
            return $to === null ? null : $to - $pad;
        };

        $warning = $layout['prop65_warning'] ?? null;
        if ($prop65Text === '') {
            unset($layout['prop65_warning']);   // prints nothing: its space is free
        } elseif ($prints($warning) && ($to = $reach('prop65_warning', $layout)) !== null) {
            $size = max(6.0, isset($warning['font_size']) && (float) $warning['font_size'] > 0 ? (float) $warning['font_size'] : $defaultFont);
            $height = $this->prop65Height(($warning['width'] / 100) * $innerW, $size, $prop65Text, !empty($warning['small_symbol'])) / $innerH * 100;
            $y = max((float) $warning['y'], $to - $height);
            $layout['prop65_warning'] = ['y' => $y, 'height' => max($warning['y'] + $warning['height'], $to) - $y] + $warning;
        }

        // The lower of two stacked old fields first: the upper one ends at it.
        foreach ($prints($layout['statements'] ?? null) ? ['statements'] : ['precautionary_statements', 'hazard_statements'] as $field) {
            if ($prints($layout[$field] ?? null) && ($to = $reach($field, $layout)) !== null) {
                $layout[$field]['height'] = max((float) $layout[$field]['height'], $to - $layout[$field]['y']);
            }
        }
        return $layout;
    }

    /**
     * How far below the top of its field a Prop 65 warning ends (mm), text
     * and pictogram, printed by renderProp65Warning() $w mm wide at $size pt:
     * the same HTML written on a page of its own.
     */
    private function prop65Height(float $w, float $size, string $prop65Text, bool $smallSymbol = false): float
    {
        $pdf = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);
        $pdf->AddPage();
        $picto = PictogramHelper::pdfImage('PROP65') !== '' ? self::prop65PictogramSize($size, $smallSymbol) : 0.0;
        $textX = self::PROP65_PAD + ($picto > 0 ? $picto + self::PROP65_GAP : 0.0);
        $pdf->SetFont('helvetica', '', $size);
        $pdf->writeHTMLCell($w - self::PROP65_PAD - $textX, 0, $textX, self::PROP65_PAD, self::prop65Html($prop65Text, $size), 0, 1, false, true, 'L', true);
        return max($pdf->GetY(), self::PROP65_PAD + $picto);
    }

    /**
     * The private label item (owner, 2026-12-23) laid out for the template's
     * 'private_label_item' field: "ITEM: <code> — <description>", the code
     * bold, as Section 1 of their SDS writes the product; the code alone
     * when there is no description. The largest size from the field's
     * font_size (else the template default) down to 6 pt at which all of it
     * fits, on one line or more (statementLines()). When it does not fit at
     * 6 pt the description is cut after a whole word and ends in "..."; the
     * code never is: alone it may go down to PRIVATE_LABEL_CODE_MIN_FONT_SIZE,
     * and when it does not fit even then nothing is printed at all.
     *
     * @param array $layout the template's fields
     * @param array{code:string,description?:string} $item
     * @param ?float $whole only the whole text at this size or larger, else null
     * @return array{size:float,lines:list<array>}|null drawLines()
     * @throws \RuntimeException the template has no such field, or it is too small for the code
     */
    private function privateLabelLayout(\TCPDF $pdf, array $layout, float $labelW, float $labelH, float $defaultFont, array $item, string $templateName, ?float $whole = null): ?array
    {
        $code = trim((string) ($item['code'] ?? ''));
        $description = trim((string) preg_replace('/\s+/u', ' ', (string) ($item['description'] ?? '')));
        $on = $templateName !== '' ? 'Label template "' . $templateName . '"' : 'This label template';
        if ($code === '') {
            throw new \RuntimeException('The private label item has no item code.');
        }
        if (!LabelTemplate::hasPrivateLabelField(['label_width' => $labelW, 'label_height' => $labelH, 'field_layout' => $layout])) {
            throw new \RuntimeException($on . ' has no Private Label Item field. Add it on Label Templates.');
        }
        $pos = $layout['private_label_item'];
        $w = ($pos['width'] / 100) * ($labelW - 2);
        $h = ($pos['height'] / 100) * ($labelH - 2);
        $base = isset($pos['font_size']) && (float) $pos['font_size'] > 0 ? (float) $pos['font_size'] : $defaultFont;

        $head = [['', self::PRIVATE_LABEL_PREFIX], ['B', $code]];
        $fit = function (array $segments, float $from, float $floor) use ($pdf, $w, $h): ?array {
            foreach (self::statementSizes($from, $floor) as $size) {
                $lines = $this->statementLines($pdf, $segments, [[$w, $h]], $size);
                if ($lines !== null) {
                    return ['size' => $size, 'lines' => $lines];
                }
            }
            return null;
        };
        $min = self::MIN_STATEMENT_FONT_SIZE;
        $all = $fit($description === '' ? $head : [...$head, ['', "\u{2014} " . $description]], $base, $min);
        if ($whole !== null) {
            return ($all['size'] ?? 0) >= $whole ? $all : null;
        }
        if ($all !== null) {
            return $all;
        }
        // The most words of the description that fit at 6 pt.
        $words = $description === '' ? [] : explode(' ', $description);
        for ($n = count($words) - 1; $n > 0; $n--) {
            $cut = $fit([...$head, ['', "\u{2014} " . rtrim(implode(' ', array_slice($words, 0, $n)), ' ,;:-') . '...']], $min, $min);
            if ($cut !== null) {
                error_log(sprintf('GHS label: the description of private label item %s does not fit its space (%.1f x %.1f mm) at 6 pt; cut after %d of %d words.', $code, $w, $h, $n, count($words)));
                return $cut;
            }
        }
        $alone = $fit($head, $base, self::PRIVATE_LABEL_CODE_MIN_FONT_SIZE);
        if ($alone === null) {
            throw new \RuntimeException(sprintf('The Private Label Item field of %s is too small for the item code %s. Make it larger on Label Templates.', lcfirst($on), $code));
        }
        if ($description !== '') {
            error_log(sprintf('GHS label: the description of private label item %s does not fit its space (%.1f x %.1f mm); only the code printed.', $code, $w, $h));
        }
        return $alone;
    }

    private function renderLotItemCode(\TCPDF $pdf, float $x, float $y, float $w, float $h, float $baseFontSize, string $lotNumber, string $itemCode, bool $bold = true, ?float $labelX = null, ?float $labelW = null): void
    {
        // Lot number with trailing item code
        $lotText = $lotNumber . $itemCode;
        $labelPrefix = 'LOT: ';
        $fullText = $labelPrefix . $lotText;

        $valueStyle = $bold ? 'B' : '';
        $fontSize = $this->fitFontSize($pdf, $fullText, $w, $h * 0.85, $baseFontSize, $valueStyle);

        // Draw "LOT: " prefix in normal weight, then lot+item code
        $pdf->SetFont('helvetica', '', $fontSize);
        $prefixW = $pdf->GetStringWidth($labelPrefix);
        $pdf->SetXY($x, $y);
        $pdf->Cell($prefixW, $h, $labelPrefix, 0, 0, 'L', false, '', 0, false, 'T', 'C');

        $pdf->SetFont('helvetica', $valueStyle, $fontSize);
        $pdf->SetXY($x + $prefixW, $y);
        $pdf->Cell($w - $prefixW, $h, $lotText, 0, 0, 'L', false, '', 0, false, 'T', 'C');

        // Draw a divider line spanning the full label width
        $lineX = $labelX ?? $x;
        $lineW = $labelW ?? $w;
        $pdf->SetLineWidth(0.3);
        $pdf->Line($lineX, $y + $h, $lineX + $lineW, $y + $h);
        $pdf->SetLineWidth(0.2);
    }

    /**
     * Right end (mm) of the lot line's text, as renderLotItemCode() prints
     * it in a field at $x, $w wide and $h high: the cell padding, "LOT: "
     * and the lot number with its item code at the fitted size.
     */
    private function lotTextEnd(\TCPDF $pdf, float $x, float $w, float $h, float $baseFontSize, string $lotNumber, string $itemCode, bool $bold): float
    {
        $valueStyle = $bold ? 'B' : '';
        $fontSize = $this->fitFontSize($pdf, 'LOT: ' . $lotNumber . $itemCode, $w, $h * 0.85, $baseFontSize, $valueStyle);
        $pdf->SetFont('helvetica', '', $fontSize);
        $prefixW = $pdf->GetStringWidth('LOT: ');
        $pdf->SetFont('helvetica', $valueStyle, $fontSize);
        return $x + self::cellPadding($pdf)['L'] + $prefixW + $pdf->GetStringWidth($lotNumber . $itemCode);
    }

    /**
     * The room the net weight text has in its row (review 2026-12-15):
     * [left, right, rightMost]. left: 1 mm right of the lot text when the lot
     * field shares the row and starts left of the net weight field. right:
     * 0.5 mm before a colour block (placed or default) that shares the row
     * right of the net weight field's start. rightMost: how far the text may
     * run past its field into free space when it does not fit otherwise:
     * 0.5 mm before the colour block or the next field to the right in the
     * row, else the label's right content edge. Null where there is no such
     * neighbour (rightMost is never null when there is a net weight field).
     *
     * @return array{0:?float,1:?float,2:?float}
     */
    private function netWeightLimits(\TCPDF $pdf, array $layout, float $labelX, float $labelY, float $labelW, float $labelH, float $pad, float $defaultFont, string $lotNumber, string $itemCode, string $colorCode): array
    {
        $rect = static function ($pos) use ($labelX, $labelY, $labelW, $labelH, $pad): ?array {
            if (!is_array($pos) || !isset($pos['x'], $pos['y'], $pos['width'], $pos['height'])) {
                return null;
            }
            $r = [
                'x' => $labelX + $pad + ($pos['x'] / 100) * ($labelW - 2 * $pad),
                'y' => $labelY + $pad + ($pos['y'] / 100) * ($labelH - 2 * $pad),
                'w' => ($pos['width'] / 100) * ($labelW - 2 * $pad),
                'h' => ($pos['height'] / 100) * ($labelH - 2 * $pad),
            ];
            return $r['w'] < 1 || $r['h'] < 1 ? null : $r;
        };
        $sameRow = static fn(array $a, array $b): bool => $a['y'] < $b['y'] + $b['h'] - 1e-6 && $b['y'] < $a['y'] + $a['h'] - 1e-6;
        $nw = $rect($layout['net_weight'] ?? null);
        if ($nw === null) {
            return [null, null, null];
        }
        $left = null;
        $lotPos = $layout['lot_item_code'] ?? null;
        $lot = $rect($lotPos);
        if ($lot !== null && $sameRow($lot, $nw) && $lot['x'] <= $nw['x'] + 1e-6) {
            $lotFont = isset($lotPos['font_size']) && (float) $lotPos['font_size'] > 0 ? (float) $lotPos['font_size'] : $defaultFont;
            $lotBold = !isset($lotPos['bold']) || !empty($lotPos['bold']);
            $left = $this->lotTextEnd($pdf, $lot['x'], $lot['w'], $lot['h'], $lotFont, $lotNumber, $itemCode, $lotBold) + 1.0;
        }
        $right = null;
        $rightMost = $labelX + $labelW - $pad;
        $block = self::colorBlockRect($layout, $labelX, $labelY, $labelW, $labelH, $pad, $colorCode);
        if ($block !== null && $sameRow($block, $nw) && $block['x'] > $nw['x'] + 1e-6) {
            $right = $block['x'] - 0.5;
            $rightMost = min($rightMost, $right);
        }
        foreach ($layout as $field => $pos) {
            if (in_array($field, ['net_weight', 'lot_item_code', 'color_block'], true)) {
                continue;
            }
            $f = $rect($pos);
            if ($f !== null && $sameRow($f, $nw) && $f['x'] >= $nw['x'] + $nw['w'] - 1e-6) {
                $rightMost = min($rightMost, $f['x'] - 0.5);
            }
        }
        return [$left, $right, $rightMost];
    }

    private function renderNetWeight(\TCPDF $pdf, float $x, float $y, float $w, float $h, float $baseFontSize, string $netWeight, bool $bold = true, ?float $labelX = null, ?float $labelW = null, ?float $leftLimit = null, ?float $rightLimit = null, ?float $rightMost = null): void
    {
        // Net weight — right-aligned for at-a-glance reading. The text ends
        // one cell padding (1 mm) inside the field's right edge, as the lot
        // number starts one padding inside its field's left edge, and never
        // under a colour block in its row ($rightLimit) (2026-12-15: it
        // printed from the cells' left padding on, 1 mm past the field).
        $labelPrefix = 'NET WT: ';
        $fullText = $labelPrefix . $netWeight;
        $pad = self::cellPadding($pdf);
        $textEnd = $x + $w - $pad['R'];
        if ($rightLimit !== null) {
            $textEnd = min($textEnd, $rightLimit);
        }
        $left = max($labelX ?? $x, $leftLimit ?? -INF);

        $valueStyle = $bold ? 'B' : '';
        $fontSize = $this->fitFontSize($pdf, $fullText, $textEnd - $x, $h * 0.85, $baseFontSize, $valueStyle);

        // Measure widths for right-alignment
        $measure = static function (float $size) use ($pdf, $valueStyle, $netWeight, $labelPrefix): array {
            $pdf->SetFont('helvetica', $valueStyle, $size);
            $valueW = $pdf->GetStringWidth($netWeight);
            $pdf->SetFont('helvetica', '', $size);
            return [$pdf->GetStringWidth($labelPrefix), $valueW];
        };
        [$prefixW, $valueW] = $measure($fontSize);
        // Wider than the room between the lot text and the field's end even
        // at 6 pt (a narrow field right beside the lot field): it may run on
        // past the field into free space up to $rightMost (the colour block
        // or the next field), and only then gets smaller, down to
        // NET_WEIGHT_MIN_FONT_SIZE, rather than printing over the lot number.
        $roomEnd = $textEnd;
        if ($prefixW + $valueW > $textEnd - $left + 1e-9 && $rightMost !== null) {
            $roomEnd = max($textEnd, $rightMost);
            while ($prefixW + $valueW > $roomEnd - $left + 1e-9 && $fontSize > self::NET_WEIGHT_MIN_FONT_SIZE + 1e-9) {
                $fontSize = max(self::NET_WEIGHT_MIN_FONT_SIZE, $fontSize - self::STATEMENT_SIZE_STEP);
                [$prefixW, $valueW] = $measure($fontSize);
            }
        }
        $totalW = $prefixW + $valueW;

        // Right-align the whole block at the field's end. Text too wide for
        // the field even at the 6 pt floor (OL800WX's 11.7 mm field) runs on
        // to the left, into the free space before the field, never right
        // into the colour block; it stops 1 mm after the lot text (else at
        // the label's left content edge), and only then runs on to the right.
        $startX = max($left, $textEnd - $totalW);

        // Each cell starts one left padding before its text and is wide
        // enough for padding + text + padding, so the text lands exactly at
        // $startX on both TCPDF engines.
        $pdf->SetFont('helvetica', '', $fontSize);
        $pdf->SetXY($startX - $pad['L'], $y);
        $pdf->Cell($pad['L'] + $prefixW + $pad['R'], $h, $labelPrefix, 0, 0, 'L', false, '', 0, false, 'T', 'C');

        $pdf->SetFont('helvetica', $valueStyle, $fontSize);
        $pdf->SetXY($startX + $prefixW - $pad['L'], $y);
        $pdf->Cell($pad['L'] + $valueW + $pad['R'], $h, $netWeight, 0, 0, 'L', false, '', 0, false, 'T', 'C');

        // Draw divider line spanning the full label width
        $lineX = $labelX ?? $x;
        $lineW = $labelW ?? $w;
        $pdf->SetLineWidth(0.3);
        $pdf->Line($lineX, $y + $h, $lineX + $lineW, $y + $h);
        $pdf->SetLineWidth(0.2);
    }

    private function renderProp65Warning(\TCPDF $pdf, float $x, float $y, float $w, float $h, float $baseFontSize, string $prop65Text, bool $smallSymbol = false): void
    {
        $innerPad = self::PROP65_PAD;
        $ix = $x + $innerPad;
        $iy = $y + $innerPad;
        $iw = $w - 2 * $innerPad;
        $ih = $h - 2 * $innerPad;

        // Prop 65 warning pictogram + bold "WARNING:" header (minimum 6pt font per CA regulation)
        $fontSize = max(6.0, $baseFontSize);
        $pictoSize = self::prop65PictogramSize($fontSize, $smallSymbol);

        $prop65Png = PictogramHelper::pdfImage('PROP65');
        $textOffsetX = 0.0;
        if ($prop65Png !== '') {
            $pdf->Image($this->imageSource($prop65Png, $pictoSize, $pictoSize), $ix, $iy, $pictoSize, $pictoSize, '', '', '', true, self::IMAGE_DPI, '', false, false, 0);
            $textOffsetX = $pictoSize + self::PROP65_GAP;
        }

        // Render "WARNING:" bold + body text inline to the right of the pictogram
        $textX = $ix + $textOffsetX;
        $textW = $iw - $textOffsetX;
        $textH = $ih;

        // The HTML takes its font from the current one: set it here, not
        // left to whatever field was drawn before.
        $pdf->SetFont('helvetica', '', $fontSize);
        $pdf->SetXY($textX, $iy);
        $pdf->writeHTMLCell($textW, $textH, $textX, $iy, self::prop65Html($prop65Text, $fontSize), 0, 0, false, true, 'L', true);
    }

    /**
     * Side (mm) of the Prop 65 pictogram beside text of $size pt; the small
     * one is a line of that text high (California, 27 CCR 25603: no smaller
     * than the height of the word "WARNING").
     */
    private static function prop65PictogramSize(float $size, bool $small = false): float
    {
        return $small ? $size * 1.25 * 25.4 / 72 : $size * 0.5 * 1.8;
    }

    /** The warning as HTML, so "WARNING:" stays bold inline with the regular body text. */
    private static function prop65Html(string $prop65Text, float $size): string
    {
        // Strip the leading "WARNING: " prefix — it is rendered inline as bold
        $body = str_starts_with($prop65Text, 'WARNING: ') ? substr($prop65Text, 9) : $prop65Text;
        return '<span style="font-weight: bold; font-size: ' . $size . 'pt;">WARNING:</span> '
            . '<span style="font-size: ' . $size . 'pt;">' . htmlspecialchars($body) . '</span>';
    }

    /**
     * The signal word, bold, in black (Danger too; owner, 2026-12-18:
     * "DANGER shouldn't be in red. Let's just keep it in black so it's less
     * scary.").
     */
    private function renderSignalWord(\TCPDF $pdf, float $x, float $y, float $w, float $h, float $baseFontSize, string $signalWord): void
    {
        $sw = strtoupper($signalWord);
        $fontSize = $this->fitFontSize($pdf, $sw, $w, $h, min($baseFontSize + 2, 14), 'B');
        $pdf->SetFont('helvetica', 'B', $fontSize);
        $pdf->SetTextColor(0, 0, 0);
        $pdf->SetXY($x, $y);
        $pdf->Cell($w, $h, $sw, 0, 0, 'C', false, '', 0, false, 'T', 'C');
    }

    private function renderPictogramsField(\TCPDF $pdf, float $x, float $y, float $w, float $h, array $pictogramCodes): void
    {
        $paths = $this->getAvailablePictograms($pictogramCodes);
        if (empty($paths)) return;

        $n = count($paths);
        $gap = 0.5;

        // Size each pictogram to fit, supporting multiple rows if needed
        $maxPictoSize = min($h * 0.45, 10.0);
        $perRow = max(1, (int) floor(($w + $gap) / ($maxPictoSize + $gap)));
        $pictoSize = min($maxPictoSize, ($w - ($perRow - 1) * $gap) / $perRow);
        $pictoSize = max(3, $pictoSize);

        // Recalculate actual items per row now that size is known
        $perRow = max(1, (int) floor(($w + $gap) / ($pictoSize + $gap)));
        $rows = (int) ceil($n / $perRow);

        $curY = $y; // top-aligned
        $idx = 0;
        for ($row = 0; $row < $rows; $row++) {
            $itemsThisRow = min($perRow, $n - $idx);
            $rowW = $itemsThisRow * $pictoSize + ($itemsThisRow - 1) * $gap;
            $startX = $x + max(0, ($w - $rowW) / 2);

            for ($col = 0; $col < $itemsThisRow; $col++) {
                $path = $paths[$idx++];
                if ($path !== '') {
                    $pdf->Image($this->imageSource($path, $pictoSize, $pictoSize), $startX, $curY, $pictoSize, $pictoSize, '', '', '', true, self::IMAGE_DPI, '', false, false, 0);
                }
                $startX += $pictoSize + $gap;
            }
            $curY += $pictoSize + $gap;
        }
    }

    /**
     * The frames of a template's statement area (owner, 2026-12-15, S1), its
     * normal statement size, and whether it is the 'statements' field. Each
     * field is placed as renderTemplateLabel() places every field (a field
     * under 1 mm either way is left out).
     *
     * The 'statements' field is the whole area (one frame; size: its
     * font_size, else the template default); the old hazard and
     * precautionary fields are then ignored. Without it (a template whose
     * two old fields have another field between them, see
     * LabelTemplate::mergeStatementFields()), the two old fields are linked
     * frames: the text fills the hazard field first and continues in the
     * precautionary field; a template with one of the two has that one.
     * When the fields overlap, or the precautionary field is above the
     * hazard field, the frames are taken top to bottom, then left to right,
     * and a later frame that overlaps an earlier one keeps only its largest
     * part clear of it (none when no part of 1 mm x 1 mm is left), so no two
     * lines are ever drawn over each other. The size is the first field's
     * font_size, else the template default.
     *
     * @return array{0:list<array{x:float,y:float,w:float,h:float}>,1:float,2:bool}
     */
    private static function templateStatementFrames(array $layout, float $labelX, float $labelY, float $labelW, float $labelH, float $pad, float $defaultFont): array
    {
        $pos = $layout['statements'] ?? null;
        if (is_array($pos) && isset($pos['x'], $pos['y'], $pos['width'], $pos['height'])) {
            $frame = [
                'x' => $labelX + $pad + ($pos['x'] / 100) * ($labelW - 2 * $pad),
                'y' => $labelY + $pad + ($pos['y'] / 100) * ($labelH - 2 * $pad),
                'w' => ($pos['width'] / 100) * ($labelW - 2 * $pad),
                'h' => ($pos['height'] / 100) * ($labelH - 2 * $pad),
            ];
            if ($frame['w'] >= 1 && $frame['h'] >= 1) {
                $size = isset($pos['font_size']) && (float) $pos['font_size'] > 0 ? (float) $pos['font_size'] : $defaultFont;
                return [[$frame], $size, true];
            }
        }

        $frames = [];
        $size = null;
        foreach (['hazard_statements', 'precautionary_statements'] as $field) {
            $pos = $layout[$field] ?? null;
            if (!is_array($pos) || !isset($pos['x'], $pos['y'], $pos['width'], $pos['height'])) {
                continue;
            }
            $frame = [
                'x' => $labelX + $pad + ($pos['x'] / 100) * ($labelW - 2 * $pad),
                'y' => $labelY + $pad + ($pos['y'] / 100) * ($labelH - 2 * $pad),
                'w' => ($pos['width'] / 100) * ($labelW - 2 * $pad),
                'h' => ($pos['height'] / 100) * ($labelH - 2 * $pad),
            ];
            if ($frame['w'] < 1 || $frame['h'] < 1) {
                continue;
            }
            $frames[] = $frame;
            $size ??= isset($pos['font_size']) && (float) $pos['font_size'] > 0 ? (float) $pos['font_size'] : $defaultFont;
        }
        if (count($frames) === 2 && (self::framesOverlap($frames[0], $frames[1]) || $frames[1]['y'] < $frames[0]['y'] - 1e-9)) {
            usort($frames, static fn(array $a, array $b): int => [round($a['y'], 6), round($a['x'], 6)] <=> [round($b['y'], 6), round($b['x'], 6)]);
            if (self::framesOverlap($frames[0], $frames[1])) {
                $clear = self::clearPart($frames[1], $frames[0]);
                $frames = $clear === null ? [$frames[0]] : [$frames[0], $clear];
            }
        }
        return [$frames, $size ?? $defaultFont, false];
    }

    /** Whether two frames share an area (touching edges do not). */
    private static function framesOverlap(array $a, array $b): bool
    {
        return min($a['x'] + $a['w'], $b['x'] + $b['w']) - max($a['x'], $b['x']) > 1e-9
            && min($a['y'] + $a['h'], $b['y'] + $b['h']) - max($a['y'], $b['y']) > 1e-9;
    }

    /**
     * The largest part of frame $f clear of frame $taken: its part below,
     * right of, left of or above $taken; null when none is 1 mm x 1 mm.
     */
    private static function clearPart(array $f, array $taken): ?array
    {
        $right = $f['x'] + $f['w'];
        $bottom = $f['y'] + $f['h'];
        $tRight = $taken['x'] + $taken['w'];
        $tBottom = $taken['y'] + $taken['h'];
        $parts = [
            ['x' => $f['x'], 'y' => max($f['y'], $tBottom), 'w' => $f['w'], 'h' => $bottom - max($f['y'], $tBottom)],
            ['x' => max($f['x'], $tRight), 'y' => $f['y'], 'w' => $right - max($f['x'], $tRight), 'h' => $f['h']],
            ['x' => $f['x'], 'y' => $f['y'], 'w' => min($right, $taken['x']) - $f['x'], 'h' => $f['h']],
            ['x' => $f['x'], 'y' => $f['y'], 'w' => $f['w'], 'h' => min($bottom, $taken['y']) - $f['y']],
        ];
        $best = null;
        foreach ($parts as $p) {
            if ($p['w'] >= 1 && $p['h'] >= 1 && ($best === null || $p['w'] * $p['h'] > $best['w'] * $best['h'] + 1e-9)) {
                $best = $p;
            }
        }
        return $best;
    }

    /**
     * Draw the statement area of a label in $frames (absolute, mm):
     * statementLayout() for the statements, each line run by run at the
     * left of its frame (inside the cell padding), with Cell() at an
     * explicit position: no MultiCell() wrapping or fitting, so TCPDF 6 and
     * TCPDF 7 print the same lines at the same places.
     *
     * @param list<array{x:float,y:float,w:float,h:float}> $frames
     * @param ?string $noStatements what prints when there are no statements (noStatementsTail())
     */
    private function renderStatementArea(\TCPDF $pdf, array $frames, float $baseSize, array $hStatements, array $pStatements, ?string $noStatements = null): void
    {
        if ($frames === []) {
            return;
        }
        $dims = array_map(static fn(array $f): array => [$f['w'], $f['h']], $frames);
        $layout = $this->statementLayout($pdf, $hStatements, $pStatements, $dims, $baseSize, $noStatements);
        if ($layout['lines'] === []) {
            return;
        }
        $this->drawLines($pdf, $frames, $layout);
    }

    /**
     * Draw laid-out lines (statementLines()) in $frames (absolute, mm), run
     * by run with Cell() at an explicit position. Each line starts at the
     * left of its frame (inside the cell padding), the first at its top;
     * $centre: each line centred across its frame's width inside the
     * padding; $middle: the lines of each frame together in the middle of
     * its height.
     *
     * @param list<array{x:float,y:float,w:float,h:float}> $frames
     * @param array{size:float,lines:list<array{frame:int,line:int,runs:list<array{style:string,text:string,x:float,w:float}>}>} $layout
     */
    private function drawLines(\TCPDF $pdf, array $frames, array $layout, bool $centre = false, bool $middle = false): void
    {
        $pad = self::cellPadding($pdf);
        $lineH = self::linePitch($pdf, $layout['size']);
        // Baseline in the line where a Cell() of the line's height centres
        // regular Helvetica (ascent 931, descent 225 / 1000 em): 0.978 em
        // below the top at a cell height ratio of 1.25. Every run is drawn
        // on it (calign 'L'), so bold and regular words share the baseline.
        $baseline = ($lineH + (self::HELVETICA_ASCENT - self::HELVETICA_DESCENT) / 1000 * $layout['size'] / self::scaleFactor($pdf)) / 2;
        $shift = [];
        if ($middle) {
            foreach (array_count_values(array_column($layout['lines'], 'frame')) as $i => $n) {
                $shift[$i] = max(0.0, ($frames[$i]['h'] - $pad['T'] - $pad['B'] - $n * $lineH) / 2);
            }
        }
        foreach ($layout['lines'] as $line) {
            $frame = $frames[$line['frame']];
            $y = $frame['y'] + $pad['T'] + $line['line'] * $lineH + $baseline;
            if ($middle) {
                $y += $shift[$line['frame']];
            }
            $x = $frame['x'];
            if ($centre && $line['runs'] !== []) {
                $last = $line['runs'][count($line['runs']) - 1];
                $x += max(0.0, ($frame['w'] - $pad['L'] - $pad['R'] - ($last['x'] + $last['w'])) / 2);
            }
            foreach ($line['runs'] as $run) {
                $pdf->SetFont('helvetica', $run['style'], $layout['size']);
                // Cell() prints its text inside the left padding; the cell
                // is wider than the text, so neither engine squeezes it. A
                // no-break space (kept in the layout so the line does not
                // break there) is written as a space, the same width:
                // TCPDF 6 Cell() does that itself, TCPDF 7 would write
                // U+00A0.
                $pdf->SetXY($x + $run['x'], $y);
                $pdf->Cell($run['w'] / 0.9 + $pad['L'] + $pad['R'] + 1.0, $lineH, str_replace("\u{00A0}", ' ', $run['text']), 0, 0, 'L', false, '', 0, false, 'L', 'T');
            }
        }
    }

    /**
     * "No GHS pictograms required." (owner, 2026-12-17) laid out for a box
     * $w x $h mm: regular, from $baseSize down to 6 pt in 0.25 pt steps, the
     * largest size at which it fits on one line, else the largest at which
     * it fits on more (broken at spaces as the statement area breaks lines,
     * statementLines(); never inside a word). Null when it does not fit at
     * 6 pt (nothing prints). Memoised: every label on a sheet prints the
     * same.
     *
     * @return array{size:float,lines:list<array>}|null
     */
    private function pictogramNoteLayout(\TCPDF $pdf, float $w, float $h, float $baseSize): ?array
    {
        $key = sprintf('%.6f|%.6f|%.6f', $w, $h, $baseSize) . ($this->texts['lang'] === 'en' ? '' : '|' . $this->texts['lang']);
        if (array_key_exists($key, $this->pictogramNotes)) {
            return $this->pictogramNotes[$key];
        }
        $pad = self::cellPadding($pdf);
        $note = $this->texts['no_pictograms'];
        $widest = max(array_map(fn(string $word): float => $this->statementTextWidth($word, ''), explode(' ', $note)));
        $fitting = [];
        foreach (self::statementSizes($baseSize, self::MIN_STATEMENT_FONT_SIZE) as $size) {
            if ($widest * $size / 1000 / self::scaleFactor($pdf) > $w - $pad['L'] - $pad['R'] + 1e-9) {
                continue;
            }
            $lines = $this->statementLines($pdf, [['', $note]], [[$w, $h]], $size);
            if ($lines !== null && $lines !== []) {
                $fitting[] = ['size' => $size, 'lines' => $lines];
            }
        }
        $oneLine = array_values(array_filter($fitting, static fn(array $n): bool => count($n['lines']) === 1));
        return $this->pictogramNotes[$key] = $oneLine[0] ?? $fitting[0] ?? null;
    }

    /**
     * The largest size the pictogram note of a template label may print at
     * (owner, 2026-12-17: within the statement size range, never larger
     * than the statements): the label's statement size, or the size its
     * statement area prints at when that is smaller (statements shrunk to
     * fit). pictogramNoteLayout() never goes below 6 pt.
     *
     * @param list<array{x:float,y:float,w:float,h:float}> $frames the statement area's frames
     */
    private function pictogramNoteSize(\TCPDF $pdf, array $frames, float $baseSize, array $hStatements, array $pStatements, ?string $noStatements): float
    {
        if ($frames === []) {
            return $baseSize;
        }
        $dims = array_map(static fn(array $f): array => [$f['w'], $f['h']], $frames);
        $area = $this->statementLayout($pdf, $hStatements, $pStatements, $dims, $baseSize, $noStatements);
        return $area['lines'] === [] ? $baseSize : min($baseSize, $area['size']);
    }

    /**
     * Whether the label has a pictogram: a code that is not blank. A code
     * whose picture is missing still counts (nothing prints for it, as
     * before): "No GHS pictograms required." would not be true there.
     */
    private static function hasPictograms(array $codes): bool
    {
        foreach ($codes as $code) {
            if (is_string($code) && trim($code) !== '') {
                return true;
            }
        }
        return false;
    }

    /**
     * What the statement area prints when the label has no statements
     * (owner, 2026-12-17; noStatementsLayout()): null, nothing, as before,
     * when the label has a signal word or a pictogram ("None required" next
     * to them would not be true; the hazard engine never gives either
     * without hazard statements); else the sentence that follows "Hazard
     * Statements: None required. Precautionary Statements: None required.":
     * NOT_CLASSIFIED when the product is not classified
     * (classificationValues()), '' when it is classified and every Section 2 hazard class, and there
     * is one, has no label elements (Type G, classHasLabelElements()).
     * Any other classified product (lead decision, 2026-12-17: a hazard
     * override that lists "Skin Corrosion | Category 1B" and leaves the
     * codes blank; a class with H-codes whose statements are missing):
     * null, nothing, as before. The label never says nothing is required
     * when the classification carries label elements.
     */
    private static function noStatementsTail(array $section2, array $hazard, ?string $signalWord, array $pictograms): ?string
    {
        if (trim((string) $signalWord) !== '' || self::hasPictograms($pictograms)) {
            return null;
        }
        $s2 = self::classificationValues($section2, $hazard);
        if (!SDSGenerator::section2IsClassified($s2)) {
            return self::NOT_CLASSIFIED;
        }
        $classes = array_values(array_filter((array) ($s2['hazard_classes'] ?? []), 'is_array'));
        if ($classes === []) {
            return null;
        }
        foreach ($classes as $hc) {
            if (self::classHasLabelElements($hc)) {
                return null;
            }
        }
        return '';
    }

    /**
     * Whether the pictogram field prints "No GHS pictograms required."
     * (owner, 2026-12-17; lead decision, 2026-12-17): the label has no
     * pictogram code, and the product is not classified
     * (classificationValues()) or nothing in its classification carries a pictogram: no Section 2
     * hazard class whose GHSHazardData default has one, and no hazard
     * statement code that has one by default (GHSHazardData::
     * hCodeHasPictogram()). A class or code the table does not know counts
     * as carrying one (no note). A classified product with no hazard class
     * and no hazard statement code (a hazard override with only a signal
     * word) is unknown: no note. For example, H227 alone (Flammable Liquids
     * Category 4) or Eye Irritation 2B alone keeps the note; a hazard
     * override that lists "Skin Corrosion | Category 1B" and no pictogram
     * does not get it.
     */
    private static function pictogramNoteApplies(array $section2, array $hazard, array $pictograms): bool
    {
        if (self::hasPictograms($pictograms)) {
            return false;
        }
        $s2 = self::classificationValues($section2, $hazard);
        if (!SDSGenerator::section2IsClassified($s2)) {
            return true;
        }
        $known = false;
        foreach ((array) ($s2['hazard_classes'] ?? []) as $hc) {
            if (is_array($hc) && self::classMayHavePictogram($hc)) {
                return false;
            }
            $known = $known || (is_array($hc) && trim((string) ($hc['class'] ?? '')) !== '');
        }
        foreach ((array) ($s2['h_statements'] ?? []) as $stmt) {
            $code = is_array($stmt) ? trim((string) ($stmt['code'] ?? '')) : '';
            if ($code !== '' && GHSHazardData::hCodeHasPictogram($code) !== false) {
                return false;
            }
            $known = $known || $code !== '';
        }
        return $known;
    }

    /**
     * Section 2 as the classification test reads it: each value the label
     * reads falling back to the hazard result as the label does. Not
     * classified is the SDS's own test (SDSGenerator::section2IsClassified():
     * the stored is_classified, else a signal word, pictogram, hazard class
     * or hazard statement), the one its Section 2 and its Section 15 OSHA
     * sentence follow.
     */
    private static function classificationValues(array $section2, array $hazard): array
    {
        $s2 = $section2;
        foreach (['signal_word', 'pictograms', 'hazard_classes', 'h_statements'] as $k) {
            $s2[$k] = $section2[$k] ?? $hazard[$k] ?? null;
        }
        return $s2;
    }

    /** The codes of a list that are not blank. */
    private static function codeList(mixed $codes): array
    {
        return array_values(array_filter(array_map(static fn($c): string => is_scalar($c) ? trim((string) $c) : '', (array) $codes), static fn(string $c): bool => $c !== ''));
    }

    /**
     * Whether a Section 2 hazard class carries label elements: H-codes of
     * its own, or a pictogram, signal word or H-code in its GHSHazardData
     * default (GHSHazardData::labelElements()). A class whose default the
     * table cannot tell counts as carrying some. Only Type G (Self-Reactive
     * Substances, Organic Peroxides) carries none.
     */
    private static function classHasLabelElements(array $hc): bool
    {
        if (self::codeList($hc['h_codes'] ?? []) !== []) {
            return true;
        }
        $d = GHSHazardData::labelElements((string) ($hc['class'] ?? ''), (string) ($hc['category'] ?? ''), isset($hc['canonical']) ? (string) $hc['canonical'] : null);
        return $d === null || $d['h_codes'] !== [] || $d['pictograms'] !== [] || trim((string) $d['signal_word']) !== '';
    }

    /**
     * Whether a Section 2 hazard class may carry a pictogram: its
     * GHSHazardData default has one, or one of its own H-codes has one by
     * default (GHSHazardData::hCodeHasPictogram()); a class whose default
     * the table cannot tell, and whose H-codes (if any) it cannot vouch
     * for, counts as carrying one.
     */
    private static function classMayHavePictogram(array $hc): bool
    {
        $codes = self::codeList($hc['h_codes'] ?? []);
        foreach ($codes as $code) {
            if (GHSHazardData::hCodeHasPictogram($code) !== false) {
                return true;
            }
        }
        $d = GHSHazardData::labelElements((string) ($hc['class'] ?? ''), (string) ($hc['category'] ?? ''), isset($hc['canonical']) ? (string) $hc['canonical'] : null);
        if ($d !== null) {
            return $d['pictograms'] !== [];
        }
        return $codes === [];
    }

    private function renderSupplierInfo(\TCPDF $pdf, float $x, float $y, float $w, float $h, float $baseFontSize, string $name, string $address, string $phone, string $align = 'C', bool $dividerTop = true): void
    {
        // Draw divider at top (skip when supplier info is placed at top of label)
        if ($dividerTop) {
            // Its own width: TCPDF 6's Cell() leaves the line width at 0
            // (review 2026-12-15: a hairline on labels 2+ on TCPDF 6).
            $pdf->SetLineWidth(0.2);
            $pdf->Line($x, $y, $x + $w, $y);
        }

        $line = $name;
        if ($address !== '' && $address !== ', ,  ') {
            $line .= ' | ' . $address;
        }
        if ($phone !== '') {
            $line .= ' | ' . $phone;
        }

        $fontSize = $this->fitMultilineFontSize($pdf, $line, $w, $h, max(6.0, $baseFontSize));
        $pdf->SetFont('helvetica', '', $fontSize);
        $lineH = $fontSize * 0.42;
        $pdf->SetXY($x, $y + 0.3);
        $this->fitTextInBox($pdf, $x, $y + 0.3, $w, $lineH, $h - 0.3, $line, $align);
    }

    // ── Auto-fit helpers ─────────────────────────────────────────────────

    /**
     * Print wrapped text in a box of max($lineH, $maxH) at ($x, $y), shrinking
     * the font only if the text would not fit (MultiCell fitcell).
     *
     * The box is passed as both MultiCell $h and $maxh, as TCPDF documents for
     * fitcell. TCPDF 6 fits into max($h, $maxh) either way, so its output is
     * unchanged; TCPDF 7 (the tc-lib-pdf facade) fits into $h alone, and with a
     * line height as $h it shrank whole statement blocks to its 4 pt floor
     * (below the 6 pt label minimum). The line pitch is the font's own in both.
     *
     * TCPDF 7 also shrinks by its own measure and stops at 4 pt, past which the
     * text runs out of the box onto the next block (TCPDF 6 keeps shrinking and
     * never prints below the box), so there the size TCPDF 6 would pick is set
     * first and the facade's fit is only a safety net. While fitting, TCPDF 7
     * does not break a word wider than the line (TCPDF 6 does, between
     * characters) but shrinks the whole block until it fits, so those words
     * get break opportunities first (breakLongWords()).
     *
     * Used for the supplier line; the statement area is laid out by
     * statementLayout() and drawn line by line (renderStatementArea()).
     */
    private function fitTextInBox(\TCPDF $pdf, float $x, float $y, float $w, float $lineH, float $maxH, string $text, string $align): void
    {
        $boxH = max($lineH, $maxH);
        $size = (float) $pdf->getFontSizePt();
        $fitted = self::usesTcpdf7() ? $this->legacyFitFontSize($pdf, $text, $w, $boxH) : $size;
        if ($fitted !== $size) {
            $pdf->setFontSize($fitted);
        }
        if (self::usesTcpdf7()) {
            $text = $this->breakLongWords($pdf, $text, $w);
        }
        $pdf->MultiCell($w, $boxH, $text, 0, $align, false, 1, $x, $y, true, 0, false, true, $boxH, 'T', true);
        if ($fitted !== $size) {
            // TCPDF 6 restores the size after a fitcell MultiCell too.
            $pdf->setFontSize($size);
        }
    }

    /**
     * TCPDF 7: the font size TCPDF 6's MultiCell fitcell prints $text at in a
     * box $boxH high and $w wide: the current size when the wrapped text fits
     * (lines x font size x cell height ratio), else the result of its binary
     * search between 1 pt and the current size to one point of height
     * (tcpdf.php 6.11.3, MultiCell()). The current font size is left as found.
     */
    private function legacyFitFontSize(\TCPDF $pdf, string $text, float $w, float $boxH): float
    {
        $start = (float) $pdf->getFontSizePt();
        $key = $pdf->getFontFamily() . '|' . $pdf->getFontStyle() . '|' . $start . '|' . $w . '|' . $boxH . '|' . $text;
        if (isset($this->fittedSizes[$key])) {
            return $this->fittedSizes[$key];
        }
        $k = (float) $pdf->getScaleFactor();
        $ratio = (float) $pdf->getCellHeightRatio();
        $padding = $pdf->getCellPaddings();
        $height = function (float $pt) use ($pdf, $text, $w, $k, $ratio, $padding): float {
            $pdf->setFontSize($pt, false);
            return $this->countWrappedLines($pdf, $text, $w) * ($pt / $k) * $ratio
                + (float) $padding['T'] + (float) $padding['B'];
        };

        $fitted = $start;
        if ($start > 1 && $height($start) > $boxH) {
            $fmin = 1.0;
            $fmax = $start;
            $fmid = $start;
            $epsilon = 1 / $k;
            $maxit = 2 * min(100, max(10, (int) $start));
            while ($maxit >= 0) {
                $fmid = ($fmax + $fmin) / 2;
                $diff = $boxH - $height($fmid);
                if ($diff >= 0) {
                    if ($diff <= $epsilon) {
                        break;
                    }
                    $fmin = $fmid;
                } else {
                    $fmax = $fmid;
                }
                --$maxit;
            }
            // No break: the largest size tried that fits.
            $fitted = $maxit < 0 ? $fmin : $fmid;
        }
        $pdf->setFontSize($start, false);

        return $this->fittedSizes[$key] = $fitted;
    }

    /**
     * Render single-line text auto-fitted to a box.
     */
    private function renderTextFit(\TCPDF $pdf, float $x, float $y, float $w, float $h, float $baseFontSize, string $text, string $style = '', string $align = 'C'): void
    {
        $fontSize = $this->fitFontSize($pdf, $text, $w, $h, $baseFontSize, $style);
        $pdf->SetFont('helvetica', $style, $fontSize);
        $pdf->SetXY($x, $y);
        $pdf->Cell($w, $h, $text, 0, 0, $align, false, '', 0, false, 'T', 'C');
    }

    /**
     * Find the largest font size (down from $maxSize) that makes single-line text fit in w x h.
     */
    private function fitFontSize(\TCPDF $pdf, string $text, float $w, float $h, float $maxSize, string $style = ''): float
    {
        $minSize = self::MIN_STATEMENT_FONT_SIZE;
        $size = max($maxSize, $minSize);

        while ($size > $minSize) {
            $pdf->SetFont('helvetica', $style, $size);
            $textW = $pdf->GetStringWidth($text);
            $textH = $size * 0.36; // approx line height in mm
            if ($textW <= $w && $textH <= $h) {
                return $size;
            }
            $size -= 0.5;
        }

        return $minSize;
    }

    /**
     * Find the largest font size that makes multi-line text fit in w x h.
     */
    private function fitMultilineFontSize(\TCPDF $pdf, string $text, float $w, float $h, float $maxSize): float
    {
        $minSize = self::MIN_STATEMENT_FONT_SIZE;
        $size = max($maxSize, $minSize);

        while ($size > $minSize) {
            $needed = $this->getTextHeight($pdf, $text, $w, $size);
            if ($needed <= $h) {
                return $size;
            }
            $size -= 0.25;
        }

        // Check if text fits at minimum size; return below threshold to trigger truncation
        $needed = $this->getTextHeight($pdf, $text, $w, $minSize);
        if ($needed > $h) {
            return $minSize - 0.25;
        }

        return $minSize;
    }

    // ── Legacy generate method (backward compatible) ─────────────────────

    /**
     * Generate a label sheet PDF using legacy hardcoded templates.
     */
    public function generate(array $sdsData, array $fg, string $lotNumber, string $size, int $quantity, string $netWeight = '', bool $privateLabel = false): string
    {
        $spec = self::LABELS[$size] ?? self::LABELS['big'];
        $labelsPerSheet = $spec['cols'] * $spec['rows'];

        $section1 = $sdsData['sections'][1] ?? [];
        $section2 = $sdsData['sections'][2] ?? [];
        $hazard   = $sdsData['hazard_result'] ?? [];

        $productName  = $fg['product_code'];
        $itemCode     = $fg['product_code'];
        $signalWord   = $section2['signal_word'] ?? $hazard['signal_word'] ?? null;
        $pictograms   = $section2['pictograms'] ?? $hazard['pictograms'] ?? [];
        $hStatements  = self::labelHazardStatements($section2, $hazard);
        $pStatements  = $section2['p_statements'] ?? $hazard['p_statements'] ?? [];
        $noStatements = self::noStatementsTail($section2, $hazard, $signalWord, $pictograms);
        $pictogramNote = self::pictogramNoteApplies($section2, $hazard, $pictograms);

        $supplierName    = $section1['manufacturer_name'] ?? '';
        $supplierAddress = $section1['manufacturer_address'] ?? '';
        $supplierPhone   = $section1['manufacturer_phone'] ?? '';

        $pdf = new \TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false);
        $pdf->SetCreator('SDS System');
        $pdf->SetTitle('GHS Label - ' . $itemCode);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->SetMargins(0, 0, 0);
        $pdf->SetAutoPageBreak(false, 0);

        $isBig = ($size === 'big');
        $labelIndex = 0;

        for ($i = 0; $i < $quantity; $i++) {
            $posOnSheet = $labelIndex % $labelsPerSheet;

            if ($posOnSheet === 0) {
                $pdf->AddPage();
            }

            $col = $posOnSheet % $spec['cols'];
            $row = intdiv($posOnSheet, $spec['cols']);

            $x = $spec['margin_left'] + $col * ($spec['width'] + $spec['h_spacing']);
            $y = $spec['margin_top'] + $row * ($spec['height'] + $spec['v_spacing']);

            $this->renderLabel(
                $pdf, $x, $y, $spec['width'], $spec['height'],
                $productName, $itemCode, $lotNumber, $signalWord,
                $pictograms, $hStatements, $pStatements,
                $supplierName, $supplierAddress, $supplierPhone,
                $isBig, $netWeight, $privateLabel, $noStatements, $pictogramNote
            );

            $labelIndex++;
        }

        return $pdf->Output('', 'S');
    }

    /**
     * @param ?string $noStatements what the statement area prints when there
     *                              are no statements (noStatementsTail())
     * @param bool $pictogramNote "No GHS pictograms required." where the
     *                            pictograms go (pictogramNoteApplies())
     */
    private function renderLabel(
        \TCPDF $pdf,
        float $x, float $y, float $w, float $h,
        string $productName, string $itemCode, string $lotNumber,
        ?string $signalWord, array $pictograms,
        array $hStatements, array $pStatements,
        string $supplierName, string $supplierAddress, string $supplierPhone,
        bool $isBig, string $netWeight = '', bool $privateLabel = false,
        ?string $noStatements = null, bool $pictogramNote = false
    ): void {
        $pad = $isBig ? 1.5 : 1.0;
        $innerW = $w - 2 * $pad;
        $innerX = $x + $pad;

        $curY = $y + $pad;

        $nameSize    = $isBig ? 9 : 7;
        $signalSize  = $isBig ? 8 : 6;
        $bodySize    = $isBig ? 6 : 6;
        $tinySize    = max(self::MIN_STATEMENT_FONT_SIZE, $isBig ? 6 : 6);
        $pictoSize   = $isBig ? 7 : 5;

        // ── Lot Number & Item Code ──
        $lineH = $isBig ? 4 : 3;
        $pdf->SetFont('helvetica', 'B', $nameSize);
        $lotLine = 'LOT: ' . $lotNumber . $itemCode;
        if ($netWeight !== '') {
            $pdf->SetXY($innerX, $curY);
            $pdf->Cell($innerW, $lineH, $lotLine, 0, 0, 'L');
            $pdf->SetXY($innerX, $curY);
            $pdf->Cell($innerW, $lineH, $netWeight, 0, 0, 'R');
        } else {
            $pdf->SetXY($innerX, $curY);
            $displayName = $this->truncateText($pdf, $lotLine, $innerW, $nameSize);
            $pdf->Cell($innerW, $lineH, $displayName, 0, 0, 'C');
        }
        $curY += $lineH;

        $pdf->Line($innerX, $curY, $innerX + $innerW, $curY);
        $curY += 0.5;

        // ── Signal Word ──
        $availPictos = $this->getAvailablePictograms($pictograms);
        $numPictos = count($availPictos);

        if ($signalWord) {
            $signalH = $isBig ? 5 : 3.5;
            $pdf->SetFont('helvetica', 'B', $signalSize);
            $pdf->SetTextColor(0, 0, 0);   // black, Danger too (owner, 2026-12-18)
            $pdf->SetXY($innerX, $curY);
            $pdf->Cell($innerW, $signalH, strtoupper($signalWord), 0, 0, 'C');
            $curY += $signalH;
        }

        // ── Pictograms (below signal word) ──
        if ($numPictos > 0) {
            $gap = $isBig ? 1 : 0.5;
            $perRow = max(1, (int) floor(($innerW + $gap) / ($pictoSize + $gap)));
            $rows = (int) ceil($numPictos / $perRow);

            $idx = 0;
            for ($r = 0; $r < $rows; $r++) {
                $itemsThisRow = min($perRow, $numPictos - $idx);
                $rowW = $itemsThisRow * $pictoSize + ($itemsThisRow - 1) * $gap;
                $pictoX = $innerX + max(0, ($innerW - $rowW) / 2);

                for ($c = 0; $c < $itemsThisRow; $c++) {
                    $pictoPath = $availPictos[$idx++];
                    if ($pictoPath !== '') {
                        $pdf->Image($this->imageSource($pictoPath, $pictoSize, $pictoSize), $pictoX, $curY, $pictoSize, $pictoSize, '', '', '', true, self::IMAGE_DPI, '', false, false, 0);
                    }
                    $pictoX += $pictoSize + $gap;
                }
                $curY += $pictoSize + $gap;
            }
        }

        $maxBottom = $y + $h - $pad;
        $supplierH = $privateLabel ? 0 : ($isBig ? 6 : 5);

        // ── No pictograms (owner, 2026-12-17; pictogramNoteApplies()) ──
        // "No GHS pictograms required." where the pictograms go: centred
        // across the inner width at the statement size (6 pt), as many
        // lines as it needs (one), then the pictograms' gap.
        if ($pictogramNote) {
            $noteFrame = ['x' => $innerX, 'y' => $curY, 'w' => $innerW, 'h' => $maxBottom - $curY - $supplierH - 1];
            $note = $noteFrame['h'] >= 1 && $innerW >= 1 ? $this->pictogramNoteLayout($pdf, $innerW, $noteFrame['h'], $tinySize) : null;
            if ($note !== null) {
                $this->drawLines($pdf, [$noteFrame], $note, true);
                $curY += count($note['lines']) * self::linePitch($pdf, $note['size']) + ($isBig ? 1 : 0.5);
            }
        }

        // ── Hazard and precautionary statements ──
        // One statement area (owner, 2026-12-15): from below the pictograms
        // to 1 mm above the supplier line (the foot of the label when it
        // is a private label), the full inner width; see statementLayout().
        $availH = $maxBottom - $curY - $supplierH - 1;
        if ($availH >= 1 && $innerW >= 1) {
            $this->renderStatementArea($pdf, [['x' => $innerX, 'y' => $curY, 'w' => $innerW, 'h' => $availH]], $tinySize, $hStatements, $pStatements, $noStatements);
        }

        // ── Supplier info ──
        if (!$privateLabel) {
            $supplierY = $maxBottom - $supplierH;
            $pdf->Line($innerX, $supplierY - 0.3, $innerX + $innerW, $supplierY - 0.3);

            $pdf->SetFont('helvetica', '', $tinySize);
            $supplierLine = $supplierName;
            if ($supplierAddress !== '' && $supplierAddress !== ', ,  ') {
                $supplierLine .= ' | ' . $supplierAddress;
            }
            if ($supplierPhone !== '') {
                $supplierLine .= ' | ' . $supplierPhone;
            }

            $pdf->SetXY($innerX, $supplierY);
            $this->fitTextInBox($pdf, $innerX, $supplierY, $innerW, $isBig ? 2 : 1.6, $supplierH, $supplierLine, 'C');
        }
    }

    // ── Shared helpers ───────────────────────────────────────────────────

    /**
     * Hazard statements printed on a label: the Section 2 H-statements plus, first, the
     * statement of every Section 2 hazard class that has no H-code but carries a
     * translated 'statement' (A12(c) OSHA Combustible Dust, set by
     * SDSGenerator::localizeCombustibleDustClass()). Without it a dust product's label
     * would print the signal word Warning with no hazard statement (29 CFR
     * 1910.1200(f)(1)). Code-less entries go first and stay first in both orders
     * statementLayout() prints in (HazardStatementRank), so the statements that do not
     * fit are cut after them (one is dropped only when not all of them fit, last first).
     * The trailing period is trimmed (sentences() ends
     * every statement with one). Exact duplicate texts skipped.
     *
     * @return array<int,array{code:string,text:string}>
     */
    public static function labelHazardStatements(array $section2, array $hazard): array
    {
        $hStatements = $section2['h_statements'] ?? $hazard['h_statements'] ?? [];
        if (!is_array($hStatements)) {
            $hStatements = [];
        }
        $seen = [];
        foreach ($hStatements as $stmt) {
            if (is_array($stmt)) {
                $seen[mb_strtolower(rtrim(trim((string) ($stmt['text'] ?? '')), '.'))] = true;
            }
        }
        $classStatements = [];
        foreach ((array) ($section2['hazard_classes'] ?? []) as $hc) {
            if (!is_array($hc) || !empty($hc['h_codes'])) {
                continue;
            }
            $text = rtrim(trim((string) ($hc['statement'] ?? '')), '.');
            if ($text === '') {
                continue;
            }
            $key = mb_strtolower($text);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $classStatements[] = ['code' => '', 'text' => $text];
        }
        return array_merge($classStatements, array_values($hStatements));
    }

    // ── Statement area (owner, 2026-12-15) ───────────────────────────────

    /**
     * What the statement area of a label prints, owner's rules (2026-12-15),
     * laid out for frames $dims ([width, height] mm, in the order the text
     * fills them) as ['size' (pt), 'lines', 'rule', 'text']:
     *
     * One paragraph (S2): bold "Hazard Statements:", a space, the hazard
     * statements, then straight after the last of them, on the same line
     * when it fits, bold "Precautionary Statements:" and the precautionary
     * statements. The headings are at the size of the statements. Words
     * only, each text once, as sentences (sentences()), a full stop before
     * every "See SDS" note.
     *
     * Content (S4), chosen at the 6 pt minimum:
     *  a. Every hazard statement fits with its heading: all of them in H code
     *     order (HazardStatementRank::byCode(), code-less statements first).
     *     Then the precautionary statements in the space left: all, in their
     *     given order; else the longest run of them, P2xx / P3xx first
     *     (precautionaryPriority()), that fits with "See SDS for more
     *     precautionary statements."; else "Precautionary Statements: See
     *     SDS for precautionary statements and more information."; else
     *     that note without its heading; else the hazard statements alone.
     *  b. Not all fit: most to least hazardous (HazardStatementRank::
     *     bySeverity(), code-less statements first, so no coded statement
     *     prints in place of one), the longest run that fits with "See SDS
     *     for more hazard statements, precautionary statements, and more
     *     information." (down to one statement), and no precautionary
     *     statements.
     *  c. Not even one fits: "Hazard Statements: See SDS for hazard
     *     statements, precautionary statements, and more information.";
     *     when that does not fit at 6 pt either, the note alone, shrunk below
     *     6 pt as far as needed (down to NOTE_MIN_FONT_SIZE; it is not a
     *     statement).
     *  d. No hazard statements: the precautionary statements as in a., from
     *     the start of the paragraph; when not even the note without its
     *     heading fits at 6 pt, the note alone shrinks as in c.
     *  e. No statements at all (owner, 2026-12-17): $noStatements null
     *     (the label has a signal word or a pictogram, or its classification
     *     carries label elements: noStatementsTail()), nothing; else
     *     noStatementsLayout().
     * A statement with a code but no words (statementTexts()) counts as not
     * printed: its list does not all fit, so the "more" note follows (and,
     * for a hazard statement, no precautionary statements print); it is
     * logged.
     *
     * Size (S3): the largest from $baseSize down to 6 pt, in 0.25 pt steps,
     * at which the chosen content fits.
     *
     * Lines (S6): statementLines(). Memoised by statements, frame sizes and
     * size: every label on a sheet prints the same.
     *
     * @param list<array{0:float,1:float}> $dims
     * @param ?string $noStatements rule e. (noStatementsTail())
     * @return array{size:float,lines:list<array{frame:int,line:int,runs:list<array{style:string,text:string,x:float,w:float}>}>,rule:string,text:string}
     */
    private function statementLayout(\TCPDF $pdf, array $hStatements, array $pStatements, array $dims, float $baseSize, ?string $noStatements = null): array
    {
        $key = md5(serialize([$hStatements, $pStatements, array_map(static fn(array $d): array => [round($d[0], 6), round($d[1], 6)], $dims), $baseSize, $noStatements, $this->texts]));
        if (isset($this->statementLayouts[$key])) {
            return $this->statementLayouts[$key];
        }
        [$h, $hMissing] = self::statementTexts($hStatements, 'H', $this->texts['lang']);
        [$p, $pMissing] = self::statementTexts($pStatements, 'P', $this->texts['lang']);
        if ($hMissing !== [] || $pMissing !== []) {
            error_log('GHS label: no words for statement code(s) ' . implode(', ', array_merge($hMissing, $pMissing))
                . '; counted as not printed, the label refers to the SDS.');
        }
        $layout = $this->chooseStatementLayout($pdf, $h, $hMissing !== [], $p, $pMissing !== [], $dims, $baseSize, $noStatements);
        if ($layout['lines'] === [] && ($h !== [] || $p !== [] || $hMissing !== [] || $pMissing !== [])) {
            error_log('GHS label: the statement area (' . implode(', ', array_map(static fn(array $d): string => sprintf('%.1f x %.1f mm', $d[0], $d[1]), $dims))
                . ') is too small for even the "See SDS" note; no statements printed.');
        }
        return $this->statementLayouts[$key] = $layout;
    }

    /**
     * statementLayout()'s content rules (a. to e.) for statements already
     * resolved (statementTexts()).
     *
     * @param list<array{code:string,text:string}> $h
     * @param list<array{code:string,text:string}> $p
     * @param list<array{0:float,1:float}> $dims
     */
    private function chooseStatementLayout(\TCPDF $pdf, array $h, bool $hMissing, array $p, bool $pMissing, array $dims, float $baseSize, ?string $noStatements = null): array
    {
        $fits = fn(array $segments): bool => $this->statementLines($pdf, $segments, $dims, self::MIN_STATEMENT_FONT_SIZE) !== null;
        $hHead = ['B', $this->texts['h_heading']];

        if ($h !== [] || $hMissing) {
            // a. Every hazard statement, by H code.
            $allH = [$hHead, ['', self::sentences(self::uniqueTexts(HazardStatementRank::byCode($h)))]];
            if (!$hMissing && $fits($allH)) {
                if ($p !== [] || $pMissing) {
                    foreach ($this->precautionaryOptions($p, $pMissing, $allH) as [$rule, $segments]) {
                        if ($fits($segments)) {
                            return $this->sizedStatementLayout($pdf, 'a: all H, ' . $rule, $segments, $dims, $baseSize);
                        }
                    }
                }
                return $this->sizedStatementLayout($pdf, 'a: all H' . ($p !== [] || $pMissing ? ', no room for P' : ''), $allH, $dims, $baseSize);
            }
            // b. The most severe that fit, then the note; no precautionary
            // statements. Code-less statements come first in this order, so
            // every coded statement is cut before any of them.
            $bySeverity = self::uniqueTexts(HazardStatementRank::bySeverity($h));
            for ($n = $hMissing ? count($bySeverity) : count($bySeverity) - 1; $n >= 1; $n--) {
                $segments = [$hHead, ['', self::sentences(array_slice($bySeverity, 0, $n)) . ' ' . $this->texts['h_note_more']]];
                if ($fits($segments)) {
                    return $this->sizedStatementLayout($pdf, "b: {$n} H by severity + note", $segments, $dims, $baseSize);
                }
            }
            // c. Not even one.
            $segments = [$hHead, ['', $this->texts['h_note_none']]];
            if ($fits($segments)) {
                return $this->sizedStatementLayout($pdf, 'c: H heading + note', $segments, $dims, $baseSize);
            }
            return $this->noteLayout($pdf, 'c: H note alone', $this->texts['h_note_none'], $dims, $baseSize);
        }

        // e. No statements at all.
        if ($p === [] && !$pMissing) {
            return $noStatements === null
                ? ['size' => max(self::MIN_STATEMENT_FONT_SIZE, $baseSize), 'lines' => [], 'rule' => 'no statements', 'text' => '']
                : $this->noStatementsLayout($pdf, $noStatements, $dims, $baseSize);
        }
        // d. No hazard statements: the precautionary statements start the paragraph.
        foreach ($this->precautionaryOptions($p, $pMissing, []) as [$rule, $segments]) {
            if ($fits($segments)) {
                return $this->sizedStatementLayout($pdf, 'd: ' . $rule, $segments, $dims, $baseSize);
            }
        }
        return $this->noteLayout($pdf, 'd: P note alone', $this->texts['p_note_none'], $dims, $baseSize);
    }

    /**
     * The precautionary contents rule a. tries after $lead (the hazard
     * statements, or nothing), most first: all of them; the longest runs in
     * priority order with P_NOTE_MORE, longest first; the heading with
     * P_NOTE_NONE; after hazard statements, P_NOTE_NONE without the heading.
     *
     * @param list<array{code:string,text:string}> $p
     * @param list<array{0:string,1:string}> $lead
     * @return \Generator<int, array{0:string,1:list<array{0:string,1:string}>}>
     */
    private function precautionaryOptions(array $p, bool $pMissing, array $lead): \Generator
    {
        $pHead = ['B', $this->texts['p_heading']];
        $given = self::uniqueTexts($p);
        if (!$pMissing && $given !== []) {
            yield ['all P', [...$lead, $pHead, ['', self::sentences($given)]]];
        }
        $priority = self::precautionaryPriority($given);
        for ($n = $pMissing ? count($priority) : count($priority) - 1; $n >= 1; $n--) {
            yield ["{$n} P + note", [...$lead, $pHead, ['', self::sentences(array_slice($priority, 0, $n)) . ' ' . $this->texts['p_note_more']]]];
        }
        yield ['P heading + note', [...$lead, $pHead, ['', $this->texts['p_note_none']]]];
        if ($lead !== []) {
            $last = array_pop($lead);
            yield ['P note without heading', [...$lead, [$last[0], $last[1] . ' ' . $this->texts['p_note_none']]]];
        }
    }

    /**
     * $segments (known to fit at 6 pt) at the largest size that fits
     * (statementSizes()).
     *
     * @param list<array{0:string,1:string}> $segments
     */
    private function sizedStatementLayout(\TCPDF $pdf, string $rule, array $segments, array $dims, float $baseSize): array
    {
        $lines = null;
        $size = self::MIN_STATEMENT_FONT_SIZE;
        foreach (self::statementSizes($baseSize, self::MIN_STATEMENT_FONT_SIZE) as $size) {
            $lines = $this->statementLines($pdf, $segments, $dims, $size);
            if ($lines !== null) {
                break;
            }
        }
        return ['size' => $size, 'lines' => $lines ?? [], 'rule' => $rule, 'text' => self::segmentsText($segments)];
    }

    /**
     * A "See SDS" note alone, no heading, at the largest size from
     * $baseSize down that fits, below 6 pt too (down to NOTE_MIN_FONT_SIZE);
     * no lines when it does not fit even there.
     */
    private function noteLayout(\TCPDF $pdf, string $rule, string $note, array $dims, float $baseSize): array
    {
        $segments = [['', $note]];
        foreach (self::statementSizes($baseSize, self::NOTE_MIN_FONT_SIZE) as $size) {
            $lines = $this->statementLines($pdf, $segments, $dims, $size);
            if ($lines !== null) {
                return ['size' => $size, 'lines' => $lines, 'rule' => $rule, 'text' => $note];
            }
        }
        return ['size' => self::NOTE_MIN_FONT_SIZE, 'lines' => [], 'rule' => $rule . ' (does not fit)', 'text' => ''];
    }

    /**
     * Rule e. (owner, 2026-12-17): the statement area of a label with no
     * statements, no signal word and no pictogram, so that it does not look
     * blank in error. Content chosen at 6 pt as for statements (the first
     * that fits), then the largest size from $baseSize down to 6 pt that
     * fits it (sizedStatementLayout()); never below 6 pt:
     *   1. bold "Hazard Statements:" "None required." bold "Precautionary
     *      Statements:" "None required." and $tail (NOT_CLASSIFIED for a
     *      product that is not classified) when it is not '';
     *   2. the same without $tail;
     *   3. "No hazard or precautionary statements required." alone;
     *   4. nothing (logged).
     */
    private function noStatementsLayout(\TCPDF $pdf, string $tail, array $dims, float $baseSize): array
    {
        $none = $this->texts['none_required'];
        $heads = [['B', $this->texts['h_heading']], ['', $none], ['B', $this->texts['p_heading']]];
        $options = [];
        if ($tail !== '') {
            $options['e: none required, not classified'] = [...$heads, ['', $none . ' ' . $tail]];
        }
        $options['e: none required'] = [...$heads, ['', $none]];
        $options['e: none required, short'] = [['', $this->texts['none_short']]];
        foreach ($options as $rule => $segments) {
            if ($this->statementLines($pdf, $segments, $dims, self::MIN_STATEMENT_FONT_SIZE) !== null) {
                return $this->sizedStatementLayout($pdf, $rule, $segments, $dims, $baseSize);
            }
        }
        error_log('GHS label: the statement area (' . implode(', ', array_map(static fn(array $d): string => sprintf('%.1f x %.1f mm', $d[0], $d[1]), $dims))
            . ') is too small for "' . $this->texts['none_short'] . '" at 6 pt; nothing printed.');
        return ['size' => self::MIN_STATEMENT_FONT_SIZE, 'lines' => [], 'rule' => 'e: none required (does not fit)', 'text' => ''];
    }

    /**
     * Font sizes to try, largest first: from max($baseSize, 6 pt) down in
     * 0.25 pt steps to 6 pt, then on down to $floor.
     *
     * @return list<float>
     */
    private static function statementSizes(float $baseSize, float $floor): array
    {
        $min = self::MIN_STATEMENT_FONT_SIZE;
        $sizes = [];
        for ($s = max($baseSize, $min); $s > $min + 1e-9; $s -= self::STATEMENT_SIZE_STEP) {
            $sizes[] = round($s, 4);
        }
        for ($s = $min; $s >= $floor - 1e-9; $s -= self::STATEMENT_SIZE_STEP) {
            $sizes[] = round($s, 4);
        }
        return $sizes;
    }

    /**
     * The lines of the paragraph $segments ([style, text]: '' regular, 'B'
     * bold) at $size pt in frames $dims, or null when it does not fit them
     * (S6). Greedy: each line takes the most words that fit the frame's
     * width less the cell padding, measured with statementTextWidth(); a
     * word may break after a hyphen between letters (wordPieces()), and a
     * word wider than a line breaks between characters. A frame holds as
     * many lines as fit its height less the cell padding at the engine's
     * line pitch (linePitch()), FIT_EPSILON tolerated; the text fills the
     * frames in order. Each line is ['frame' (index in $dims), 'line' (in
     * that frame), 'runs': ['style', 'text', 'x' (mm from the start of the
     * line), 'w' (mm)]], words of one style on a line making one run.
     *
     * @param list<array{0:string,1:string}> $segments
     * @param list<array{0:float,1:float}> $dims
     * @return list<array{frame:int,line:int,runs:list<array{style:string,text:string,x:float,w:float}>}>|null
     */
    private function statementLines(\TCPDF $pdf, array $segments, array $dims, float $size): ?array
    {
        $pad = self::cellPadding($pdf);
        $lineH = self::linePitch($pdf, $size);
        $mm = $size / 1000 / self::scaleFactor($pdf);   // mm per 1/1000 em
        $tokens = $this->statementTokens($segments);
        if ($tokens === []) {
            return [];
        }
        // A frame narrower than the widest character of the text at this
        // size is skipped, as a frame with no width is: the text goes to the
        // other frame instead of nothing printing (review 2026-12-15: a
        // 2.2 mm hazard field beside a 58 mm one blanked the whole area).
        $widest = 0.0;
        foreach ($tokens as [$style, $text]) {
            foreach (self::graphemes($text) as $char) {
                $widest = max($widest, $this->statementTextWidth($char, $style) * $mm);
            }
        }
        $frames = [];
        foreach ($dims as $i => [$w, $h]) {
            $maxW = $w - $pad['L'] - $pad['R'];
            $n = (int) floor(($h - $pad['T'] - $pad['B'] + self::FIT_EPSILON) / $lineH);
            if ($maxW > 0 && $maxW + 1e-9 >= $widest && $n > 0) {
                $frames[] = ['frame' => $i, 'maxW' => $maxW, 'n' => $n];
            }
        }
        if ($frames === []) {
            return null;
        }

        $tol = 1e-9;
        $spaceW = $this->statementTextWidth(' ', '') * $mm;
        $lines = [];
        $runs = [];
        $lineW = 0.0;
        $f = 0;
        $li = 0;
        $maxW = $frames[0]['maxW'];
        // Ends the current line; false when no line is left in the frames.
        $newLine = static function () use (&$lines, &$runs, &$lineW, &$f, &$li, &$maxW, $frames): bool {
            $lines[] = ['frame' => $frames[$f]['frame'], 'line' => $li, 'runs' => $runs];
            $runs = [];
            $lineW = 0.0;
            if (++$li >= $frames[$f]['n']) {
                if (++$f >= count($frames)) {
                    return false;
                }
                $li = 0;
                $maxW = $frames[$f]['maxW'];
            }
            return true;
        };
        foreach ($tokens as [$style, $text, $space]) {
            $w = $this->statementTextWidth($text, $style) * $mm;
            $sep = $space && $runs !== [] ? $spaceW : 0.0;
            if ($runs !== [] && $lineW + $sep + $w <= $maxW + $tol) {
                self::addRun($runs, $style, $text, $lineW + $sep, $w, $sep > 0);
                $lineW += $sep + $w;
                continue;
            }
            if ($runs !== [] && !$newLine()) {
                return null;
            }
            if ($w <= $maxW + $tol) {
                self::addRun($runs, $style, $text, 0.0, $w, false);
                $lineW = $w;
                continue;
            }
            // A word wider than a line: as many characters on each line as fit.
            foreach (self::graphemes($text) as $char) {
                $cw = $this->statementTextWidth($char, $style) * $mm;
                if ($runs !== [] && $lineW + $cw > $maxW + $tol && !$newLine()) {
                    return null;
                }
                // A character wider than a whole line does not fit at this
                // size (a very narrow field): try a smaller one.
                if ($cw > $maxW + $tol) {
                    return null;
                }
                self::addRun($runs, $style, $char, $lineW, $cw, false);
                $lineW += $cw;
            }
        }
        if ($runs !== []) {
            $lines[] = ['frame' => $frames[$f]['frame'], 'line' => $li, 'runs' => $runs];
        }
        return $lines;
    }

    /**
     * Add a word (piece) at $x on a line: to the line's last run when it has
     * the same style (after a space when $space), else as a new run.
     *
     * @param list<array{style:string,text:string,x:float,w:float}> $runs
     */
    private static function addRun(array &$runs, string $style, string $text, float $x, float $w, bool $space): void
    {
        $last = count($runs) - 1;
        if ($last >= 0 && $runs[$last]['style'] === $style) {
            $runs[$last]['text'] .= ($space ? ' ' : '') . $text;
            $runs[$last]['w'] = $x + $w - $runs[$last]['x'];
            return;
        }
        $runs[] = ['style' => $style, 'text' => $text, 'x' => $x, 'w' => $w];
    }

    /**
     * The words of $segments as [style, piece, space before], as they print
     * (winAnsiText()): split at spaces, and after a hyphen between letters
     * (wordPieces(); no space before such a piece).
     *
     * @param list<array{0:string,1:string}> $segments
     * @return list<array{0:string,1:string,2:bool}>
     */
    private function statementTokens(array $segments): array
    {
        $tokens = [];
        foreach ($segments as [$style, $text]) {
            foreach (explode(' ', self::winAnsiText($text)) as $word) {
                if ($word === '') {
                    continue;
                }
                foreach ($this->wordPieces($word) as $k => $piece) {
                    if ($piece !== '') {
                        $tokens[] = [$style, $piece, $k === 0 && $tokens !== []];
                    }
                }
            }
        }
        return $tokens;
    }

    /**
     * $text with every character outside WinAnsi, the core Helvetica's
     * encoding, as '?': what TCPDF 6 and TCPDF 7 both print for it ('≥',
     * '→', 'CO₂' -> 'CO?'). The statement area lays out and prints this
     * text, so the width it measures (statementTextWidth()) is the width
     * that prints on both engines; their GetStringWidth() differ for such
     * characters (TCPDF 7 278 for '₂', 549 for '≥'; TCPDF 6 556) and
     * neither is the '?' that prints.
     */
    private static function winAnsiText(string $text): string
    {
        return (string) preg_replace_callback('/[^\x{20}-\x{7E}\x{A0}-\x{FF}]/u',
            static fn(array $m): string => isset(self::WIN_ANSI_HIGH[mb_ord($m[0], 'UTF-8')]) ? $m[0] : '?', $text);
    }

    /**
     * Width of $text in Helvetica ($style 'B': Helvetica-Bold), in 1/1000
     * em: HELVETICA_WIDTHS / HELVETICA_BOLD_WIDTHS, identical on both
     * engines and what prints. The statement area measures only WinAnsi
     * characters (winAnsiText()); any other one is measured as the '?' it
     * prints as, never with GetStringWidth().
     */
    private function statementTextWidth(string $text, string $style): float
    {
        $key = $style . '|' . $text;
        if (isset($this->statementWidths[$key])) {
            return $this->statementWidths[$key];
        }
        $table = $style === 'B' ? self::HELVETICA_BOLD_WIDTHS : self::HELVETICA_WIDTHS;
        $em = 0.0;
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            $cp = mb_ord($char, 'UTF-8');
            $code = ($cp >= 32 && $cp <= 126) || ($cp >= 160 && $cp <= 255) ? $cp : (self::WIN_ANSI_HIGH[$cp] ?? ord('?'));
            $em += $table[$code - 32];
        }
        return $this->statementWidths[$key] = $em;
    }

    /** The document's scale factor (points per mm), to 9 decimals (the engines differ in the 15th). */
    private static function scaleFactor(\TCPDF $pdf): float
    {
        return round((float) $pdf->getScaleFactor(), 9);
    }

    /** Line pitch (mm) of text at $size pt: the font size times the cell height ratio, as the engines draw a line. */
    private static function linePitch(\TCPDF $pdf, float $size): float
    {
        return $size / self::scaleFactor($pdf) * round((float) $pdf->getCellHeightRatio(), 6);
    }

    /**
     * The cell padding (mm), to 6 decimals.
     *
     * @return array{L:float,T:float,R:float,B:float}
     */
    private static function cellPadding(\TCPDF $pdf): array
    {
        $p = $pdf->getCellPaddings();
        return ['L' => round((float) $p['L'], 6), 'T' => round((float) $p['T'], 6), 'R' => round((float) $p['R'], 6), 'B' => round((float) $p['B'], 6)];
    }

    /**
     * The statements of a label as it prints them, words only (no H / P
     * codes on labels; the code is kept to order them), and the codes that
     * have no words: each text with its spaces tidied (tidyText()); a
     * statement without words (no text, or a text of only punctuation such
     * as '.' or ':', hasWords()) takes the text of its code in the label's
     * language (statementWords(); English, or Spanish on the Mexico / South
     * America label), and with none counts as having no words. A
     * statement with neither a code nor words is left out.
     *
     * @param string $kind 'H' or 'P'
     * @param string $lang 'en', or 'es' (SpanishLabel::LANGUAGE)
     * @return array{0:list<array{code:string,text:string}>,1:list<string>}
     */
    private static function statementTexts(array $statements, string $kind, string $lang = 'en'): array
    {
        $out = [];
        $missing = [];
        foreach ($statements as $stmt) {
            if (!is_array($stmt)) {
                continue;
            }
            $code = trim((string) ($stmt['code'] ?? ''));
            $text = self::tidyText((string) ($stmt['text'] ?? ''));
            if (!self::hasWords($text)) {
                $text = $code === '' ? '' : self::tidyText($lang === 'en' ? self::statementWords($code, $kind) : self::localStatementWords($code, $kind, $lang));
                $text = self::hasWords($text) ? $text : '';
            }
            if ($text !== '') {
                $out[] = ['code' => $code, 'text' => $text];
            } elseif ($code !== '') {
                $missing[] = $code;
            }
        }
        return [$out, $missing];
    }

    /**
     * English words of statement code $code: GHSStatements, the GHS
     * sub-codes (H350i, H360FD, H360Fd ...) included; a combined code
     * GHSStatements does not have (P280+P264), the words of its parts as
     * sentences; any other sub-code (H373xyz), the words of its base code.
     * '' when there are none.
     *
     * @param string $kind 'H' or 'P'
     */
    private static function statementWords(string $code, string $kind): string
    {
        $text = trim($kind === 'P' ? GHSStatements::pText($code) : GHSStatements::hText($code));
        if ($text === '' && $kind === 'H') {
            $text = trim(GHSStatements::subCodeHText($code));
        }
        if ($text !== '') {
            return $text;
        }
        if (str_contains($code, '+')) {
            $parts = [];
            foreach (explode('+', $code) as $part) {
                $words = trim($part) === '' ? '' : self::statementWords(trim($part), $kind);
                if ($words === '') {
                    return '';
                }
                $parts[] = rtrim($words, '.');
            }
            return implode('. ', $parts);
        }
        if (preg_match('/^([HP]\d{3})(?!\d)./i', $code, $m)) {
            return self::statementWords(strtoupper($m[1]), $kind);
        }
        return '';
    }

    /**
     * statementWords() in language $lang (the Mexico / South America
     * label: 'es'): the text the sheet in that language gives the code
     * (GHSStatements::hText() / pText() with templates/translations/
     * ghs_{lang}.php, which fall back to the English text as the SDS in
     * that language does); a GHS sub-code (H350i, H360FD, H361fd ...) its
     * text in that language (GHSStatements::subCodeHText(), ghs_{lang}.php
     * h_sub_statements: H350i 'Puede provocar cáncer por inhalación', as
     * the English label prints the English sub-code text; review
     * 2026-12-18); a combined code that has none, the words of its parts as
     * sentences; any other sub-code (H373xyz), the words of its base code.
     * '' when there are none.
     *
     * @param string $kind 'H' or 'P'
     */
    private static function localStatementWords(string $code, string $kind, string $lang): string
    {
        $text = trim($kind === 'P' ? GHSStatements::pText($code, $lang) : GHSStatements::hText($code, $lang));
        if ($text === '' && $kind === 'H') {
            $text = trim(GHSStatements::subCodeHText($code, $lang));
        }
        if ($text !== '') {
            return $text;
        }
        if (str_contains($code, '+')) {
            $parts = [];
            foreach (explode('+', $code) as $part) {
                $words = trim($part) === '' ? '' : self::localStatementWords(trim($part), $kind, $lang);
                if ($words === '') {
                    return '';
                }
                $parts[] = rtrim($words, '.');
            }
            return implode('. ', $parts);
        }
        if (preg_match('/^([HP]\d{3})(?!\d)./i', $code, $m)) {
            return self::localStatementWords(strtoupper($m[1]), $kind, $lang);
        }
        return '';
    }

    /**
     * $text as valid UTF-8 with its white space (Unicode spaces and line
     * separators too) as single spaces, and without the characters that
     * print nothing: control and format characters (soft hyphen, zero-width
     * space, BOM ...) and U+FFFD, which TCPDF 6 prints partly as '?' and
     * TCPDF 7 not at all. The no-break spaces U+2007 / U+202F become U+00A0
     * (keeping their words on one line); a run of spaces and no-break
     * spaces is one (a no-break space only when all of it is), and there is
     * none at either end, so no gap prints twice as wide and a text ending
     * in one is the text without it. Other characters outside WinAnsi stay
     * (the text is compared and punctuated as written) and print as '?'
     * (winAnsiText()).
     */
    private static function tidyText(string $text): string
    {
        if (!mb_check_encoding($text, 'UTF-8')) {
            $text = (string) mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        $text = (string) preg_replace('/[\t\n\v\f\r\x{85}\x{1680}\x{2000}-\x{2006}\x{2008}-\x{200A}\x{2028}\x{2029}\x{205F}\x{3000}]/u', ' ', $text);
        $text = (string) preg_replace('/[\x{2007}\x{202F}]/u', "\u{00A0}", $text);
        $text = (string) preg_replace('/[\p{Cc}\p{Cf}\x{FFFD}]/u', '', $text);
        $text = (string) preg_replace_callback('/[ \x{00A0}]{2,}/u', static fn(array $m): string => str_contains($m[0], ' ') ? ' ' : "\u{00A0}", $text);
        return (string) preg_replace('/^[ \x{00A0}]+|[ \x{00A0}]+$/u', '', $text);
    }

    /** Whether $text has words: a letter or a digit (not only punctuation such as '.' or ':'). */
    private static function hasWords(string $text): bool
    {
        return preg_match('/[\p{L}\p{N}]/u', $text) === 1;
    }

    /**
     * $statements with each text once: texts that print as the same sentence
     * (sentence()), ignoring case, white space before the closing
     * punctuation, a no-break space for a space and the trailing full stop,
     * are one statement ("Wear eye protection", "Wear eye protection.",
     * "Wear eye protection ." and "Wear eye protection:" all print "Wear eye
     * protection."), printed where it first comes in this order.
     *
     * @param list<array{code:string,text:string}> $statements
     * @return list<array{code:string,text:string}>
     */
    private static function uniqueTexts(array $statements): array
    {
        $out = [];
        $seen = [];
        foreach ($statements as $stmt) {
            $key = mb_strtolower((string) preg_replace('/[\s\x{00A0}.]+$/u', '', str_replace("\u{00A0}", ' ', self::sentence($stmt['text']))));
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $out[] = $stmt;
            }
        }
        return $out;
    }

    /**
     * Statements as sentences (sentence()), one space between them ("Causes
     * skin irritation. Causes serious eye irritation.").
     *
     * @param list<array{code:string,text:string}> $statements
     */
    private static function sentences(array $statements): string
    {
        return implode(' ', array_map(static fn(array $stmt): string => self::sentence($stmt['text']), $statements));
    }

    /**
     * A statement as a sentence ending with exactly one full stop, unless it
     * ends with '!', '?' or an ellipsis. The punctuation and white space
     * (no-break spaces too) at its end are taken together, without the
     * white space ("Keep cool ." -> "Keep cool."): up to a last '!', '?' or
     * '…' they are kept ("Danger!." -> "Danger!"); exactly "..." is kept;
     * any other run of '.', ':', ';' and ',' is one full stop ("Wash
     * hands:", "Wash hands..", "Wash hands.:" -> "Wash hands.").
     */
    private static function sentence(string $text): string
    {
        if (!preg_match('/[\s\x{00A0}.:;,!?…]+$/u', $text, $m)) {
            return $text . '.';
        }
        $body = substr($text, 0, -strlen($m[0]));
        $end = (string) preg_replace('/[\s\x{00A0}]+/u', '', $m[0]);
        if ($end === '...') {
            return $body . $end;
        }
        return $body . (preg_match('/^.*[!?…]/u', $end, $k) ? $k[0] : '.');
    }

    /**
     * Precautionary statements in the order they are cut from when they do
     * not all fit: P2xx / P3xx (prevention, response; a combined code by its
     * first) first, then the others, each group in the given order.
     *
     * @param list<array{code:string,text:string}> $statements
     * @return list<array{code:string,text:string}>
     */
    private static function precautionaryPriority(array $statements): array
    {
        $priority = [];
        $secondary = [];
        foreach ($statements as $stmt) {
            $num = preg_match('/^P(\d{3})/i', $stmt['code'], $m) ? (int) $m[1] : 0;
            if ($num >= 200 && $num < 400) {
                $priority[] = $stmt;
            } else {
                $secondary[] = $stmt;
            }
        }
        return array_merge($priority, $secondary);
    }

    /**
     * The paragraph of $segments as plain text.
     *
     * @param list<array{0:string,1:string}> $segments
     */
    private static function segmentsText(array $segments): string
    {
        return implode(' ', array_column($segments, 1));
    }

    /**
     * The images of $pictogramCodes as Image() takes them, in order, codes
     * without one left out: PictogramHelper::pdfImage(), the admin's upload
     * when there is one (owner, 2026-12-18), else the default file.
     *
     * @return list<string>
     */
    private function getAvailablePictograms(array $pictogramCodes): array
    {
        $paths = [];
        foreach ($pictogramCodes as $code) {
            $path = PictogramHelper::pdfImage($code);
            if ($path !== '') {
                $paths[] = $path;
            }
        }
        return $paths;
    }

    /**
     * The image to pass to Image() for a picture printed $w x $h mm. $path
     * is a file, or '@' and PNG or JPEG data (an uploaded pictogram,
     * PictogramHelper::pdfImage()).
     *
     * Image() is called with $resize = true at IMAGE_DPI: TCPDF 6 then embeds
     * each pictogram resampled to 300 dpi at its printed size (83 x 83 px for
     * a 7 mm pictogram, a few KB). TCPDF 7 ignores $resize and $dpi and embeds
     * the 800 x 800 px source with a separate alpha mask, so a label sheet
     * with six pictograms grew from 26 KB to 270 KB (each image is still
     * embedded once per document, not once per label). On TCPDF 7 the same
     * resampling is done here with GD, as TCPDF 6 does it (only ever reducing,
     * onto a white background, which is the label stock), and the PNG is
     * passed as '@' data: one resampled copy per file and size, so every label
     * on the sheet shares one image object. Without GD, or for a picture that
     * is not larger than that, the path (or data) is passed as before. TCPDF
     * 6 always gets it unchanged.
     */
    private function imageSource(string $path, float $w, float $h): string
    {
        if (!self::usesTcpdf7() || !function_exists('imagecreatefromstring')) {
            return $path;
        }
        // Pixel size as TCPDF 6 computes it: user units (mm) at IMAGE_DPI.
        $pixW = (int) round($w * self::IMAGE_DPI / 25.4);
        $pixH = (int) round($h * self::IMAGE_DPI / 25.4);
        $isData = str_starts_with($path, '@');
        $key = ($isData ? '@' . md5($path) : $path) . '|' . $pixW . 'x' . $pixH;
        if (isset($this->resampledImages[$key])) {
            return $this->resampledImages[$key];
        }

        $source = $path;
        $data = $isData ? substr($path, 1) : (is_file($path) ? file_get_contents($path) : false);
        $src = (is_string($data) && $data !== '' && getimagesizefromstring($data) !== false)
            ? imagecreatefromstring($data)
            : false;
        if ($src !== false && $pixW > 0 && $pixH > 0 && $pixW * $pixH < imagesx($src) * imagesy($src)) {
            $dst = imagecreatetruecolor($pixW, $pixH);
            imagefill($dst, 0, 0, (int) imagecolorallocate($dst, 255, 255, 255));
            imagecopyresampled($dst, $src, 0, 0, 0, 0, $pixW, $pixH, imagesx($src), imagesy($src));
            ob_start();
            imagepng($dst);
            $png = (string) ob_get_clean();
            if ($png !== '') {
                $source = '@' . $png;
            }
        }

        return $this->resampledImages[$key] = $source;
    }

    private function truncateText(\TCPDF $pdf, string $text, float $maxWidth, float $fontSize): string
    {
        $pdf->SetFont('helvetica', 'B', $fontSize);
        $textWidth = $pdf->GetStringWidth($text);
        if ($textWidth <= $maxWidth) {
            return $text;
        }
        while ($textWidth > $maxWidth && strlen($text) > 3) {
            $text = substr($text, 0, -4) . '...';
            $textWidth = $pdf->GetStringWidth($text);
        }
        return $text;
    }

    private function getTextHeight(\TCPDF $pdf, string $text, float $width, float $fontSize): float
    {
        $pdf->SetFont('helvetica', '', $fontSize);
        // TCPDF 7's getNumLines() is an estimate (total text width / line
        // width, MAPPING.md "greedy-wrap approximation") that can be a line
        // or more short for wrapped statements, so boxes sized from it would
        // be too small and the text would shrink or crowd the next block.
        // Count the wrapped lines there; TCPDF 6 keeps its own exact count.
        $lines = self::usesTcpdf7()
            ? $this->countWrappedLines($pdf, $text, $width)
            : $pdf->getNumLines($text, $width);
        return $lines * $fontSize * 0.45;
    }

    /**
     * TCPDF 7: number of lines MultiCell($width, ...) wraps $text into in the
     * current font, counted as TCPDF 6's getNumLines() counts them. Lines break
     * at spaces, line feeds and after a hyphen that joins two letters (as in
     * the engine, tc-lib-pdf Text::splitLines()); a line takes the most pieces
     * whose width (a space between words, nothing after a hyphen) fits the cell
     * width less its left and right padding. A piece wider than that starts a
     * line of its own and breaks between characters, each line taking as many
     * as fit. fitTextInBox() gives the engine those character breaks
     * (breakLongWords()), where it prints such a word in this many lines or
     * fewer, as TCPDF 6 does. When only the hyphen of a piece overflows,
     * TCPDF 6 lets it hang past the line and counts a line less; the engine
     * moves the piece on, and this counts what the engine prints.
     */
    private function countWrappedLines(\TCPDF $pdf, string $text, float $width): int
    {
        $padding = $pdf->getCellPaddings();
        $maxW = $width - (float) $padding['L'] - (float) $padding['R'];
        $spaceW = (float) $pdf->GetStringWidth(' ');
        $lines = 0;
        foreach (explode("\n", str_replace(["\r\n", "\r"], "\n", $text)) as $paragraph) {
            $lines++;
            $lineW = null; // width of the text on the current line, null while empty
            foreach (explode(' ', $paragraph) as $word) {
                foreach ($this->wordPieces($word) as $i => $piece) {
                    $pieceW = $piece === '' ? 0.0 : (float) $pdf->GetStringWidth($piece);
                    $sepW = $i === 0 ? $spaceW : 0.0;
                    if ($pieceW > $maxW + 1e-6) {
                        if ($lineW !== null) {
                            $lines++;
                        }
                        $lineW = 0.0;
                        foreach (self::graphemes($piece) as $char) {
                            $charW = (float) $pdf->GetStringWidth($char);
                            if ($lineW > 0 && $lineW + $charW > $maxW + 1e-6) {
                                $lines++;
                                $lineW = $charW;
                            } else {
                                $lineW += $charW;
                            }
                        }
                    } elseif ($lineW === null) {
                        $lineW = $pieceW;
                    } elseif ($lineW + $sepW + $pieceW > $maxW + 1e-6) {
                        $lines++;
                        $lineW = $pieceW;
                    } else {
                        $lineW += $sepW + $pieceW;
                    }
                }
            }
        }
        return max(1, $lines);
    }

    /**
     * TCPDF 7: $text with a ZERO WIDTH SPACE wherever TCPDF 6's MultiCell
     * breaks a word between characters in a cell $w wide at the current font,
     * so the engine, which does not break words while fitting text to a cell,
     * prints those lines as TCPDF 6 does instead of shrinking the whole block
     * and running the word out of the cell. TCPDF 6 (Write()) fills the rest of
     * the current line with the characters of a word piece (see wordPieces())
     * when the text from the break before it to the end of the word is wider
     * than the cell; otherwise a piece wider than the line starts a new line
     * and breaks there. Other words are left as they are.
     */
    private function breakLongWords(\TCPDF $pdf, string $text, float $w): string
    {
        $padding = $pdf->getCellPaddings();
        $maxW = $w - (float) $padding['L'] - (float) $padding['R'];
        $changed = false;
        $paragraphs = explode("\n", $text);
        foreach ($paragraphs as $p => $paragraph) {
            $words = explode(' ', $paragraph);
            foreach ($words as $i => $word) {
                if ($word === '' || (float) $pdf->GetStringWidth($word) <= $maxW + 1e-6) {
                    continue;
                }
                $pieces = $original = $this->wordPieces($word);
                $broken = false;
                foreach ($original as $k => $piece) {
                    // TCPDF 6 measures from its last break: the space before the
                    // word, or the hyphen that ends the previous piece.
                    $rest = $k === 0 ? $word : mb_substr($original[$k - 1], -1) . implode('', array_slice($original, $k));
                    $chars = self::graphemes($piece);
                    if ((float) $pdf->GetStringWidth($rest) > $w) {
                        $pieces[$k] = implode(self::ZWSP, $chars);
                        $broken = true;
                    } elseif ((float) $pdf->GetStringWidth($piece) > $maxW + 1e-6) {
                        $lineW = 0.0;
                        $n = 0;
                        foreach ($chars as $char) {
                            $charW = (float) $pdf->GetStringWidth($char);
                            if ($n > 0 && $lineW + $charW > $maxW + 1e-6) {
                                break;
                            }
                            $lineW += $charW;
                            $n++;
                        }
                        $pieces[$k] = implode('', array_slice($chars, 0, $n)) . self::ZWSP . implode(self::ZWSP, array_slice($chars, $n));
                        $broken = true;
                    }
                }
                if ($broken) {
                    // A ZWSP after each hyphen break too: with a ZWSP before
                    // the hyphen the engine would not find the letter there.
                    $words[$i] = implode(self::ZWSP, $pieces);
                    $changed = true;
                }
            }
            $paragraphs[$p] = implode(' ', $words);
        }
        return $changed ? implode("\n", $paragraphs) : $text;
    }

    /**
     * TCPDF 7: $word split after each hyphen that joins two letters, the
     * hyphen kept at the end of the piece before it (HYPHEN_BREAK_RE).
     *
     * @return list<string>
     */
    private function wordPieces(string $word): array
    {
        if (isset($this->wordPieces[$word])) {
            return $this->wordPieces[$word];
        }
        $pieces = preg_split(self::HYPHEN_BREAK_RE, $word);
        return $this->wordPieces[$word] = is_array($pieces) ? $pieces : [$word];
    }

    /**
     * The characters (grapheme clusters, so a combining mark stays with its
     * letter) of $text.
     *
     * @return list<string>
     */
    private static function graphemes(string $text): array
    {
        return preg_match_all('/\X/u', $text, $m) ? $m[0] : mb_str_split($text);
    }

    /**
     * Whether TCPDF 7 (the tc-lib-pdf facade) is installed instead of TCPDF 6.
     */
    private static function usesTcpdf7(): bool
    {
        return self::$tcpdf7 ??= class_exists(\Composer\InstalledVersions::class)
            && \Composer\InstalledVersions::isInstalled('tecnickcom/tc-lib-pdf');
    }
}
