<?php

declare(strict_types=1);

namespace SDS\Models;

use SDS\Core\Database;

class LabelTemplate
{
    /**
     * How wide (mm) a signal word can print, centred on its field: "WARNING"
     * at the 6 pt floor is 10.3 mm wide in Helvetica Bold. A signal word
     * field narrower than that prints past its sides.
     */
    public const SIGNAL_WORD_REACH_MM = 12.0;

    /**
     * How tall (mm) a lot, net weight or signal word line is at the 6 pt
     * floor (LabelPDFService::fitFontSize(): 6 pt x 0.36 / 0.85 = 2.54 mm):
     * in a shorter field it prints below the field.
     */
    public const LINE_FLOOR_MM = 2.6;

    /** Every template, archived ones too (isArchived()). */
    public static function all(): array
    {
        $db = Database::getInstance();
        return $db->fetchAll('SELECT * FROM label_templates ORDER BY is_default DESC, name ASC');
    }

    /* ------------------------------------------------------------------
     *  Archived templates (migration 079; owner, 2026-12-23: "archive the
     *  other templates so they don't appear as options to general users.
     *  I'd like the ability to bring these templates back to life")
     * ----------------------------------------------------------------*/

    /** Whether a label_templates row is archived. Before migration 079 (no archived_at) no template is. */
    public static function isArchived(array $template): bool
    {
        return !empty($template['archived_at']);
    }

    /** The templates GHS Labels offers: all() without the archived ones. */
    public static function active(): array
    {
        return array_values(array_filter(self::all(), static fn(array $t): bool => !self::isArchived($t)));
    }

    /** Whether label_templates.archived_at exists (update.sh copies the code before it runs migration 079). */
    public static function canArchive(): bool
    {
        return Database::getInstance()->fetch(
            "SELECT 1 AS x FROM INFORMATION_SCHEMA.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'label_templates' AND COLUMN_NAME = 'archived_at'"
        ) !== null;
    }

    /**
     * Archive a template: GHS Labels no longer offers it; its layout stays
     * for restore(). It stops being the default; ensureDefaultExists() then
     * promotes another.
     */
    public static function archive(int $id): void
    {
        Database::getInstance()->query('UPDATE label_templates SET archived_at = NOW(), is_default = 0 WHERE id = ?', [$id]);
        self::ensureDefaultExists();
    }

    /** Bring an archived template back, as it was (not as the default, unless there is none). */
    public static function restore(int $id): void
    {
        Database::getInstance()->query('UPDATE label_templates SET archived_at = NULL WHERE id = ?', [$id]);
        self::ensureDefaultExists();
    }

    public static function findById(int $id): ?array
    {
        $db = Database::getInstance();
        return $db->fetch('SELECT * FROM label_templates WHERE id = ?', [$id]);
    }

    public static function create(array $data): int
    {
        $db = Database::getInstance();
        return (int) $db->insert('label_templates', $data);
    }

    public static function update(int $id, array $data): void
    {
        $db = Database::getInstance();
        $db->update('label_templates', $data, 'id = ?', [$id]);
    }

    public static function delete(int $id): void
    {
        $db = Database::getInstance();
        $db->delete('label_templates', 'id = ?', [$id]);
    }

    /** The default template (never an archived one). */
    public static function getDefault(): ?array
    {
        foreach (self::active() as $t) {
            if (!empty($t['is_default'])) {
                return $t;
            }
        }
        return null;
    }

    /**
     * Mark one template as the default, clearing the flag on all others so
     * exactly one template is ever the default.
     */
    public static function setDefault(int $id): void
    {
        $db = Database::getInstance();
        $db->query('UPDATE label_templates SET is_default = 0 WHERE is_default = 1');
        $db->update('label_templates', ['is_default' => 1], 'id = ?', [$id]);
    }

    /**
     * Guarantee a default exists: if none is currently flagged (e.g. the
     * default template was just deleted or archived) but templates remain,
     * promote the first one by name that is not archived. No-op when a
     * default already exists or there are no such templates.
     */
    public static function ensureDefaultExists(): void
    {
        if (self::getDefault() !== null) {
            return;
        }
        $first = self::active()[0] ?? null;   // no default: ordered by name
        if ($first !== null) {
            self::setDefault((int) $first['id']);
        }
    }

    /**
     * Return the field layout as an associative array.
     */
    public static function decodeLayout(array $template): array
    {
        $layout = $template['field_layout'] ?? '{}';
        if (is_string($layout)) {
            return json_decode($layout, true) ?: [];
        }
        return is_array($layout) ? $layout : [];
    }

    /**
     * Valid field types that can be placed on a label (the editor's
     * palette). The hazard and precautionary statements print as one area,
     * so they are one field, 'statements' (owner, 2026-12-15: "Shouldn't it
     * just be one field?").
     */
    public static function fieldTypes(): array
    {
        return [
            'lot_item_code'            => 'Lot # / Item Code',
            'pictograms'               => 'Pictograms',
            'signal_word'              => 'Signal Word',
            'statements'               => 'Hazard & Precautionary Statements',
            'net_weight'               => 'Net Weight',
            'prop65_warning'           => 'Prop 65 Warning',
            'supplier_info'            => 'Supplier Info',
            'private_label_item'       => 'Private Label Item',
            'color_block'              => 'Color Block',
        ];
    }

    /**
     * Whether private label labels can print on this template: it has a
     * 'private_label_item' field (the customer's item code and description,
     * owner 2026-12-23) of at least 1 mm by 1 mm, as LabelPDFService places
     * fields.
     *
     * @param array $template a label_templates row (label_width, label_height, field_layout)
     */
    public static function hasPrivateLabelField(array $template): bool
    {
        $pos = self::decodeLayout($template)['private_label_item'] ?? null;
        return self::hasRect($pos)
            && ($pos['width'] / 100) * ((float) ($template['label_width'] ?? 0) - 2) >= 1
            && ($pos['height'] / 100) * ((float) ($template['label_height'] ?? 0) - 2) >= 1;
    }

    /**
     * The two statement fields of templates made before 2026-12-15. They
     * are no longer offered in the editor, but a template that keeps them
     * (another field is in the way, see mergeStatementFields()) still
     * shows them, and prints them as one area, hazard field first.
     */
    public static function legacyFieldTypes(): array
    {
        return [
            'hazard_statements'        => 'Hazard Statements (old)',
            'precautionary_statements' => 'Precautionary Statements (old)',
        ];
    }

    /**
     * The template's layout with one 'statements' field in place of the old
     * hazard and precautionary statements fields, or null when nothing
     * changes (owner, 2026-12-15). Used when a label prints
     * (LabelPDFService), when the editor opens a template, and by
     * scripts/convert-label-statement-fields.php.
     *
     * A field counts when it has numeric x, y, width and height (percent of
     * the label inside its 1 mm padding) and is at least 1 mm by 1 mm on
     * this template's label (smaller fields do not print).
     *   - A 'statements' field already there: null (old fields left alone;
     *     they do not print).
     *   - Both old fields: one field over the rectangle around both, at the
     *     hazard field's place in the layout, with the hazard field's
     *     font_size if it has one. Null instead when any other field (one
     *     with numeric x, y, width, height, printed or not) overlaps that
     *     rectangle (edges touching do not count), or when a line that can
     *     print past its own field reaches into the part of the rectangle
     *     neither old field covered (printReach(): the lot number and net
     *     weight rows, a signal word up to SIGNAL_WORD_REACH_MM wide, and
     *     how far below their field they can print): the two fields stay,
     *     so no statement text lands on that line.
     *     A 'statements' field too small to print is replaced. Its x and y
     *     are the fields' own numbers (never rounded: a field touching them
     *     must stay clear); width and height lose only float noise.
     *   - One old field: renamed to 'statements' (same rectangle and
     *     font_size); the other, too small, is dropped.
     *   - Neither: null.
     *
     * @param array $template a label_templates row (label_width, label_height, field_layout)
     */
    public static function mergeStatementFields(array $template): ?array
    {
        return self::planStatementFields($template)['layout'];
    }

    /**
     * Keys of the fields that keep a template's two old statement fields
     * apart (they overlap the rectangle around both, or their line reaches
     * into it where neither old field was), in layout order; empty when
     * mergeStatementFields() is not refused for that reason.
     *
     * @return list<string>
     */
    public static function statementFieldsBlockers(array $template): array
    {
        return self::planStatementFields($template)['blockers'];
    }

    /** @return array{layout: ?array, blockers: list<string>} */
    private static function planStatementFields(array $template): array
    {
        $layout = self::decodeLayout($template);
        $innerW = (float) ($template['label_width'] ?? 0) - 2;
        $innerH = (float) ($template['label_height'] ?? 0) - 2;
        // As LabelPDFService places a field: at least 1 mm x 1 mm prints.
        $counts = static fn($pos): bool => self::hasRect($pos)
            && ($pos['width'] / 100) * $innerW >= 1 && ($pos['height'] / 100) * $innerH >= 1;

        $nothing = ['layout' => null, 'blockers' => []];
        if ($counts($layout['statements'] ?? null)) {
            return $nothing;
        }
        $h = $layout['hazard_statements'] ?? null;
        $p = $layout['precautionary_statements'] ?? null;
        $hCounts = $counts($h);
        $pCounts = $counts($p);
        if (!$hCounts && !$pCounts) {
            return $nothing;
        }

        if ($hCounts && $pCounts) {
            $x1 = min((float) $h['x'], (float) $p['x']);
            $y1 = min((float) $h['y'], (float) $p['y']);
            $x2 = max((float) $h['x'] + (float) $h['width'], (float) $p['x'] + (float) $p['width']);
            $y2 = max((float) $h['y'] + (float) $h['height'], (float) $p['y'] + (float) $p['height']);
            $union = [$x1, $y1, $x2, $y2];
            $hr = self::corners($h);
            $pr = self::corners($p);
            $blockers = [];
            foreach ($layout as $key => $pos) {
                // A 'statements' field here is too small to print: it is replaced.
                if ($key === 'hazard_statements' || $key === 'precautionary_statements' || $key === 'statements' || !self::hasRect($pos)) {
                    continue;
                }
                $in = self::intersect($union, self::corners($pos));
                if ($in !== null && self::area($in) > 1e-9) {
                    $blockers[] = (string) $key;
                    continue;
                }
                // A line that prints past its own field must not end up under
                // statement text where the two old fields left the label
                // empty (review 2026-12-15: a too-narrow lot field's number ran
                // into the space beside it, and the merged field filled it).
                $reach = self::printReach((string) $key, $pos, $innerW, $innerH);
                $in = $reach === null ? null : self::intersect($union, $reach);
                if ($in !== null) {
                    // The part of $in the old fields did not cover.
                    $hIn = self::intersect($in, $hr);
                    $pIn = self::intersect($in, $pr);
                    $hpIn = $hIn === null ? null : self::intersect($hIn, $pr);
                    $open = self::area($in) - self::area($hIn) - self::area($pIn) + self::area($hpIn);
                    if ($open > 1e-9) {
                        $blockers[] = (string) $key;
                    }
                }
            }
            if ($blockers !== []) {
                return ['layout' => null, 'blockers' => $blockers];
            }
            // x and y are the fields' own values, so the field stays on their
            // edges (a field touching them must not end up overlapping it).
            $field = ['x' => self::pct($x1), 'y' => self::pct($y1), 'width' => self::pct(self::span($x2 - $x1)), 'height' => self::pct(self::span($y2 - $y1))];
            $source = $h;
            $at = 'hazard_statements';
        } else {
            $source = $hCounts ? $h : $p;
            $at = $hCounts ? 'hazard_statements' : 'precautionary_statements';
            $field = ['x' => $source['x'], 'y' => $source['y'], 'width' => $source['width'], 'height' => $source['height']];
        }
        if (isset($source['font_size']) && is_numeric($source['font_size']) && (float) $source['font_size'] > 0) {
            $field['font_size'] = $source['font_size'];
        }

        $out = [];
        foreach ($layout as $key => $pos) {
            if ($key === $at) {
                $out['statements'] = $field;
            } elseif ($key !== 'hazard_statements' && $key !== 'precautionary_statements' && $key !== 'statements') {
                $out[$key] = $pos;
            }
        }
        return ['layout' => $out, 'blockers' => []];
    }

    /**
     * Where a field's line can print outside its own rectangle, as [x1, y1,
     * x2, y2] (percent of the label's inner box), or null for a field that
     * prints inside it. The lot number and the net weight print on one line
     * that runs on past the field when it does not fit (the lot number from
     * its 6 pt floor to the right, the net weight to the left as far as the
     * label's edge, LabelPDFService::renderNetWeight()), and draw a line
     * under their field across the whole label: their whole row. The signal
     * word prints centred on its field, up to SIGNAL_WORD_REACH_MM wide.
     * None prints above its field, but each can print below it: a field
     * shorter than LINE_FLOOR_MM is too short for the 6 pt floor, and the
     * signal word, sized to its field's height, prints up to a fifth of it
     * lower. Measured 2026-12-15 (LabelStatementRulesTest checks it): the
     * ink ends 0.423 mm per point of the size below the field's top, at most
     * 2.54 mm at the floor; the lot number and net weight are at most
     * 0.85 x height / 0.36 pt (the ink ends inside the field), the signal
     * word at most height / 0.36 pt (1.175 x the height).
     */
    private static function printReach(string $key, array $pos, float $innerW, float $innerH): ?array
    {
        $y1 = (float) $pos['y'];
        $h = (float) $pos['height'];
        $floor = $innerH > 0 ? self::LINE_FLOOR_MM / $innerH * 100 : 0.0;
        if ($key === 'lot_item_code' || $key === 'net_weight') {
            return [0.0, $y1, 100.0, $y1 + max($h, $floor)];
        }
        if ($key === 'signal_word' && $innerW > 0) {
            $half = max((float) $pos['width'], self::SIGNAL_WORD_REACH_MM / $innerW * 100) / 2;
            $mid = (float) $pos['x'] + (float) $pos['width'] / 2;
            return [$mid - $half, $y1, $mid + $half, $y1 + max(1.2 * $h, $floor)];
        }
        return null;
    }

    /** A layout entry's rectangle as [x1, y1, x2, y2]. */
    private static function corners(array $pos): array
    {
        return [(float) $pos['x'], (float) $pos['y'], (float) $pos['x'] + (float) $pos['width'], (float) $pos['y'] + (float) $pos['height']];
    }

    /** Where two [x1, y1, x2, y2] rectangles overlap, or null when they only touch or are apart. */
    private static function intersect(array $a, array $b): ?array
    {
        $r = [max($a[0], $b[0]), max($a[1], $b[1]), min($a[2], $b[2]), min($a[3], $b[3])];
        return $r[2] > $r[0] && $r[3] > $r[1] ? $r : null;
    }

    private static function area(?array $r): float
    {
        return $r === null ? 0.0 : ($r[2] - $r[0]) * ($r[3] - $r[1]);
    }

    /** Whether a layout entry has numeric x, y, width and height. */
    private static function hasRect($pos): bool
    {
        return is_array($pos) && isset($pos['x'], $pos['y'], $pos['width'], $pos['height'])
            && is_numeric($pos['x']) && is_numeric($pos['y']) && is_numeric($pos['width']) && is_numeric($pos['height']);
    }

    /** A percentage as it is; a whole number as an integer (JSON 61, not 61.0). */
    private static function pct(float $v): int|float
    {
        return $v == floor($v) && abs($v) < 1e9 ? (int) $v : $v;
    }

    /**
     * A width or height worked out from two edges, without float noise
     * (0.6000000000000001 is 0.6): the shortest decimal of up to 9 places
     * within 1e-12 of it, else the value as worked out. The far edge moves
     * by 1e-12 at most, and PHP 8.1 and 8.4 give the same number (their
     * round() only differs halfway between two decimals, never this close
     * to one).
     */
    private static function span(float $v): float
    {
        for ($places = 0; $places <= 9; $places++) {
            $r = round($v, $places);
            if (abs($r - $v) <= 1e-12) {
                return $r;
            }
        }
        return $v;
    }
}
