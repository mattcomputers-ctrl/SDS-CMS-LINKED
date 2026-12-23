<?php

declare(strict_types=1);

namespace SDS\Services;

use SDS\Controllers\BulkPublishController;
use SDS\Core\App;
use SDS\Core\Database;

/**
 * Global hazard rules (owner, 2026-12-22; migration 078), part 3: what a
 * rule does to every finished good, before it changes any document.
 *
 * build() is the preview page (Regulatory Data > Global Hazard Rules >
 * Preview): for one rule (saved, or the unsaved edits of the form) and every
 * active finished good with a current formula, this rule's result (gets it,
 * an upgrade that replaces a milder code (owner decision D4), already has a
 * code, exempt, outside "Only apply to", Replace override, not published
 * yet, could not be checked) and the change the next bulk publish makes
 * (the published outcome against the outcome with the change: every active
 * rule, with the draft in its place). Products whose change waits for a
 * review or a component (the planner's blocked set) or was held after a
 * failed republish are told apart, as are products whose text overrides
 * keep their old text, the alias and private label SDSs republished with
 * them and frozen private label items that keep their sheets. Each row
 * lists the codes its alias SDSs print (2026-12-22, withAliases()).
 *
 * Modes: MODE_ACTIVATE (a saved draft: what activating it does),
 * MODE_DEACTIVATE (a saved active rule: what it does now and what
 * deactivating it does), MODE_SAVE (unsaved edits or a new rule, as if
 * active).
 *
 * Codes come from each product's current published SDS
 * (global_hazard_rule_state, read back from snapshots when missing). A
 * product never published is decided when it is first published.
 *
 * compute() / withStatuses() / rowsFor() / exportRows() are pure (tested
 * DB-free); overview() is the list page's status line and per-rule counts,
 * forFinishedGood() the finished-good page's panel.
 */
final class GlobalHazardRulePreview
{
    public const MODE_ACTIVATE   = 'activate';
    public const MODE_DEACTIVATE = 'deactivate';
    public const MODE_SAVE       = 'save';

    /** Table rows shown on the page (the Excel download has every row). */
    public const ROW_LIMIT = 500;

    /** Snapshots a preview or list page reads for products not recorded yet (then the 20 s budget). */
    public const REFRESH_LIMIT = 2000;

    /** ?show= filters (bucket => label). */
    public const FILTERS = [
        'all'       => 'Every product',
        'gets'      => 'Gets it',
        'new'       => 'New on the SDS',
        'upgrade'   => 'Upgrades',
        'replaced'  => 'Replaced by a later rule',
        'has'       => 'Already has a code',
        'exempt'    => 'Exempt',
        'outside'   => "Outside 'Only apply to'",
        'replace'   => 'Replace override',
        'pending'   => 'Not published yet',
        'unknown'   => 'Could not be checked',
        'change'    => 'Change at the next bulk publish',
        'now'       => 'Not republished yet',
        'waiting'   => 'Waiting for a review or a component',
        'held'      => 'Held after a failed republish',
        'overrides' => 'Check text overrides',
    ];

    /** Plain names of the text-override fields a rule's hazards drive (GlobalHazardRules::DRIVEN_OVERRIDE_FIELDS). */
    public const FIELD_LABELS = [
        4  => ['symptoms' => 'symptoms', 'inhalation' => 'inhalation first aid', 'skin' => 'skin first aid', 'eyes' => 'eye first aid'],
        7  => ['handling' => 'handling', 'storage' => 'storage'],
        8  => ['respiratory' => 'respiratory protection', 'hand_protection' => 'hand protection', 'eye_protection' => 'eye protection',
               'skin_protection' => 'skin protection', 'engineering' => 'engineering controls'],
        11 => ['acute_toxicity' => 'acute toxicity', 'chronic_effects' => 'chronic effects'],
    ];

    /** Note of a changing product the planner blocks (Rule 1 / Rule 3). */
    public const WAITING_NOTE = 'Waiting: a raw material is not reviewed or a component is not published (SDS Creation Readiness Check). Republished once that is done.';

    /* ==================================================================
     *  The preview page
     * ================================================================*/

    /**
     * The preview of $draft (a normalised rule: GlobalHazardRules::
     * validateRule()['rule'] or the stored rule, with 'id' (0 = new) and
     * 'is_active'), in $mode. 'available' false before migration 078 (or
     * while suspended for tests); 'halted' set when an active rule cannot
     * run (nothing is computed then).
     */
    public static function build(Database $db, array $draft, string $mode): array
    {
        if (GlobalHazardRuleStore::suspendedForTests() || !GlobalHazardRuleStore::available($db)) {
            return ['available' => false];
        }
        $languages = self::languages();
        $versions  = GlobalHazardRuleState::currentBaseVersions($db, $languages);
        $ctx = GlobalHazardRuleStaleness::context($db, $versions, self::REFRESH_LIMIT, GlobalHazardRuleStaleness::refreshDeadline(), true);
        if ($ctx === null) {
            return ['available' => false];
        }
        $fixing = null;
        if (isset($ctx['halted'])) {
            // Corrected edits of the one active rule that cannot run: previewed with the
            // other active rules and the edits in its place, so they can be saved here
            // (with the preview's fingerprint) instead of deactivating the rule first.
            $others = self::rulesWhileFixing($db, $draft, $mode);
            $fixed  = $others === null ? null
                : GlobalHazardRuleStaleness::context($db, $versions, self::REFRESH_LIMIT, GlobalHazardRuleStaleness::refreshDeadline(), true, $others);
            if ($fixed === null || isset($fixed['halted'])) {
                return ['available' => true, 'halted' => (string) $ctx['halted']];
            }
            $fixing = (string) $ctx['halted'];
            $ctx    = $fixed;
        }

        $preview = self::compute(self::finishedGoods($db), $versions, $ctx['state'], $ctx['rules'], $draft, $mode, self::textOverrides($db));
        $preview['available'] = true;
        $preview['halted']    = null;
        $preview['fixing']    = $fixing;
        $preview['unchecked_refresh'] = (int) ($ctx['unchecked'] ?? 0);

        $changing = array_values(array_filter($preview['rows'], static fn (array $r): bool => $r['change'] !== ''));
        $waiting  = [];
        if ($changing !== []) {
            // The planner's blocked set (upstream mode: no rule or age decision, as the send holds use it).
            try {
                foreach (BulkPublishController::computeEligibleFinishedGoods($db, true)['blocked'] ?? [] as $b) {
                    $waiting[(int) $b['id']] = true;
                }
            } catch (\Throwable $e) {
                error_log('GlobalHazardRulePreview: blocked set not read: ' . $e->getMessage());
            }
        }
        $failures = $changing === [] ? [] : BulkPublishController::recentPublishFailures(
            $db, PublishClock::nowUtc(time() - BulkPublishController::AGE_RETRY_HOURS * 3600)
        );
        $preview = self::withStatuses($preview, $waiting, $failures, BulkPublishController::maxRuleRepublishPerRun($db));
        // Each product's alias SDSs (2026-12-22): every alias row in one query.
        $preview = self::withAliases($preview, self::aliasCodesByProduct($db->fetchAll(
            'SELECT id, customer_code, internal_code_base FROM aliases ORDER BY internal_code_base, customer_code'
        )));
        $preview['also'] = self::alsoRepublished($db, $preview['rows'], count($languages));
        return $preview;
    }

    /**
     * Pure: the preview of $draft over $fgs.
     *
     * @param list<array> $fgs id, product_code, description, hazard_override_mode, hazard_override_json (printed_code optional)
     * @param array<int,int> $versions finished good id => current base version
     * @param array<int,array> $state GlobalHazardRuleState::loadAll() shape
     * @param list<array> $active the active rules in order (GlobalHazardRuleStore::activeRules())
     * @param array<int,list<array{0:int,1:string}>> $overrides finished good id => [section, field] text overrides on driven fields
     */
    public static function compute(array $fgs, array $versions, array $state, array $active, array $draft, string $mode, array $overrides = []): array
    {
        $draftId = (int) ($draft['id'] ?? 0);
        $draft['id'] = $draftId;
        $key       = (string) ($draft['classification_key'] ?? '');
        $rulesNow  = array_values($active);
        $rulesWith = self::withDraft($active, $draft);
        $rulesAfter = $mode === self::MODE_DEACTIVATE
            ? array_values(array_filter($rulesNow, static fn (array $r): bool => (int) $r['id'] !== $draftId))
            : $rulesWith;
        $afterIsWith = $mode !== self::MODE_DEACTIVATE;
        $nowIsWith   = $rulesNow == $rulesWith;
        $byId = [];
        foreach ($rulesNow as $r) {
            $byId[(int) $r['id']] = $r;
        }
        $byId[$draftId] = $draft;

        $counts = [
            'total' => 0, 'gets' => 0, 'new' => 0, 'already' => 0, 'upgrade' => 0, 'replaced' => 0, 'has' => 0, 'exempt' => 0, 'outside' => 0,
            'replace' => 0, 'pending' => 0, 'unknown' => 0, 'invalid' => 0, 'change' => 0, 'caused' => 0, 'now' => 0, 'overrides' => 0,
            'next' => 0, 'waiting' => 0, 'held' => 0, 'runs' => 0,
        ];
        $by = ['upgrades' => [], 'has' => [], 'exempt' => [], 'change' => []];
        $rows = [];
        $seen = [];
        foreach ($fgs as $fg) {
            $id = (int) ($fg['id'] ?? 0);
            if ($id <= 0 || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $counts['total']++;
            $code    = (string) ($fg['product_code'] ?? '');
            $subject = GlobalHazardRules::subject($code, (string) ($fg['printed_code'] ?? sds_pack_code($code)), (string) ($fg['description'] ?? ''));
            $ovMode  = SDSGenerator::effectiveOverrideMode($fg);
            $v       = (int) ($versions[$id] ?? 0);
            $s       = $state[$id] ?? null;
            $known   = $v > 0 && $s !== null && (int) $s['version'] === $v && $s['pre_codes'] !== null;
            $pre     = $known ? $s['pre_codes'] : null;

            $evalWith = GlobalHazardRules::evaluate($subject, $pre, $ovMode, $rulesWith);
            $res      = self::resultFor($evalWith, $draftId);
            $buckets  = ['all'];
            $outcome  = '';
            $result   = (string) ($res['result'] ?? '');
            $published = $known ? GlobalHazardRules::parseSignature((string) $s['signature'])['add'] : [];
            // Applied, then replaced by a later rule (an upgrade over its code):
            // its class never reaches the sheet, as overviewCounts() and panel() count it.
            $superseded = $result === GlobalHazardRules::RESULT_APPLIED && ($res['superseded_by'] ?? null) !== null;
            switch ($result) {
                case GlobalHazardRules::RESULT_APPLIED:
                    if ($superseded) {
                        $buckets[] = 'replaced';
                        $counts['replaced']++;
                        $later = (int) $res['superseded_by'];
                        $outcome = 'Replaced by rule ' . ((string) ($byId[$later]['name'] ?? '') !== '' ? "'" . $byId[$later]['name'] . "'" : '#' . $later);
                        break;
                    }
                    $buckets[] = 'gets';
                    $counts['gets']++;
                    $outcome = 'Gets it';
                    if (($res['removes'] ?? []) !== []) {
                        $buckets[] = 'upgrade';
                        $counts['upgrade']++;
                        $label = GlobalHazardRules::upgradeText($res);
                        $by['upgrades'][$label] = ($by['upgrades'][$label] ?? 0) + 1;
                        $outcome = 'Upgrade: ' . $label;
                    }
                    if (in_array($key, $published, true)) {
                        $counts['already']++;
                    } else {
                        $buckets[] = 'new';
                        $counts['new']++;
                    }
                    break;
                case GlobalHazardRules::RESULT_HAS_CODE:
                    $buckets[] = 'has';
                    $counts['has']++;
                    $label = self::hasLabel($res, $byId);
                    $by['has'][$label] = ($by['has'][$label] ?? 0) + 1;
                    $outcome = 'Already has ' . (string) ($res['code'] ?? '');
                    break;
                case GlobalHazardRules::RESULT_EXEMPT:
                    $buckets[] = 'exempt';
                    $counts['exempt']++;
                    $rowNo = (int) ($res['row'] ?? 0);
                    $by['exempt'][$rowNo] = ($by['exempt'][$rowNo] ?? 0) + 1;
                    $outcome = 'Exempt';
                    break;
                case GlobalHazardRules::RESULT_OUTSIDE:
                    $buckets[] = 'outside';
                    $counts['outside']++;
                    $outcome = "Outside 'Only apply to'";
                    break;
                case GlobalHazardRules::RESULT_REPLACE:
                    $buckets[] = 'replace';
                    $counts['replace']++;
                    $outcome = 'Replace override';
                    break;
                case GlobalHazardRules::RESULT_PENDING:
                    if ($v > 0) {
                        $buckets[] = 'unknown';
                        $counts['unknown']++;
                        $outcome = 'Could not be checked';
                    } else {
                        $buckets[] = 'pending';
                        $counts['pending']++;
                        $outcome = 'Not published yet';
                    }
                    break;
                default:
                    $counts['invalid']++;
                    $outcome = 'Rule cannot run';
            }
            $reason = $res === null ? '' : GlobalHazardRules::describeResult($res, $byId);
            if ($result === GlobalHazardRules::RESULT_PENDING && $v > 0) {
                $reason = 'Its current SDS could not be read yet; checked at the next bulk publish';
            }

            $change    = '';
            $changeNow = '';   // what the next bulk publish changes with the rules as they are now
            $caused    = false;
            if ($known) {
                $evalAfter = $afterIsWith ? $evalWith : GlobalHazardRules::evaluate($subject, $pre, $ovMode, $rulesAfter);
                $sigAfter  = GlobalHazardRules::signature($evalAfter);
                $sigNow    = GlobalHazardRules::signature($nowIsWith ? $evalWith : GlobalHazardRules::evaluate($subject, $pre, $ovMode, $rulesNow));
                if (!empty($s['mixed'])) {
                    $change = GlobalHazardRules::MIXED_CHANGE_TEXT;
                } elseif ($sigAfter !== (string) $s['signature']) {
                    $change = GlobalHazardRules::describeChange((string) $s['signature'], $sigAfter);
                }
                $caused = $sigAfter !== $sigNow;
                if (!empty($s['mixed']) || $sigNow !== (string) $s['signature']) {
                    // The rules as they are now already differ from the current SDS (not republished yet).
                    $buckets[] = 'now';
                    $counts['now']++;
                    $changeNow = !empty($s['mixed']) ? GlobalHazardRules::MIXED_CHANGE_TEXT : GlobalHazardRules::describeChange((string) $s['signature'], $sigNow);
                }
            }
            if ($change !== '') {
                $buckets[] = 'change';
                $counts['change']++;
                $by['change'][$change] = ($by['change'][$change] ?? 0) + 1;
                if ($caused) {
                    $counts['caused']++;
                }
            }

            $fields = [];
            if ($result === GlobalHazardRules::RESULT_APPLIED && !$superseded) {
                foreach ($overrides[$id] ?? [] as [$section, $field]) {
                    $fields[] = 'Section ' . (int) $section . ' ' . (self::FIELD_LABELS[(int) $section][(string) $field] ?? (string) $field);
                }
                $fields = array_values(array_unique($fields));
                if ($fields !== []) {
                    $buckets[] = 'overrides';
                    $counts['overrides']++;
                }
            }

            $rows[] = [
                'id'          => $id,
                'code'        => $code,
                'description' => (string) ($fg['description'] ?? ''),
                'version'     => $v,
                'result'      => $result,
                'outcome'     => $outcome,
                'reason'      => $reason,
                'change'      => $change,
                'change_now'  => $changeNow,
                'caused'      => $caused,
                'status'      => '',
                'overrides'   => $fields,
                'note'        => self::overridesNote($fields),
                'buckets'     => $buckets,
                'aliases'     => [],   // the codes its alias SDSs print (withAliases())
            ];
        }
        ksort($by['exempt']);
        arsort($by['has']);
        arsort($by['upgrades']);
        arsort($by['change']);

        return [
            'mode'    => $mode,
            'rule'    => $draft,
            'key'     => $key,
            'problem' => GlobalHazardRules::ruleProblem($draft),
            'counts'  => $counts,
            'by'      => $by,
            'rows'    => $rows,
            'cap'     => 0,
            'also'    => ['alias_groups' => 0, 'pl_items' => 0, 'languages' => 0, 'frozen' => []],
            'active_count' => count($rulesNow),
        ];
    }

    /**
     * Pure: mark each changing row 'waiting' (in $waiting: the planner blocks
     * it), 'held' (a failed republish in the last 24 hours) or 'next'
     * (republished at the next runs), with the counts and the number of runs
     * at $cap per run (0 = no limit).
     *
     * @param array<int,true> $waiting finished good id => true
     * @param array<string,array<string,array>> $failures BulkPublishController::recentPublishFailures() shape
     */
    public static function withStatuses(array $preview, array $waiting, array $failures, int $cap): array
    {
        $preview['counts']['next'] = $preview['counts']['waiting'] = $preview['counts']['held'] = 0;
        foreach ($preview['rows'] as $i => $row) {
            if ($row['change'] === '') {
                continue;
            }
            $notes = $row['overrides'] !== [] ? [self::overridesNote($row['overrides'])] : [];
            $failure = BulkPublishController::ageRetryFailure($failures[strtoupper(trim((string) $row['code']))] ?? [], []);
            if (isset($waiting[(int) $row['id']])) {
                $status = 'waiting';
                array_unshift($notes, self::WAITING_NOTE);
            } elseif ($failure !== null) {
                $status = 'held';
                array_unshift($notes, 'Held: its new version failed ' . PublishClock::display((string) ($failure['failed_at'] ?? ''), 'm/d/Y H:i')
                    . ' (' . (string) ($failure['message'] ?? '') . '); tried again ' . BulkPublishController::AGE_RETRY_HOURS . ' hours after the failure.');
            } else {
                $status = 'next';
            }
            $preview['rows'][$i]['status'] = $status;
            $preview['rows'][$i]['note'] = implode(' ', $notes);
            if ($status !== 'next') {
                $preview['rows'][$i]['buckets'][] = $status;
            }
            $preview['counts'][$status]++;
        }
        $next = (int) $preview['counts']['next'];
        $preview['counts']['runs'] = $next === 0 ? 0 : ($cap > 0 ? (int) ceil($next / $cap) : 1);
        $preview['cap'] = $cap;
        return $preview;
    }

    /** Pure: the rows of one filter (FILTERS key; unknown = every row). */
    public static function rowsFor(array $preview, string $show): array
    {
        if ($show === 'all' || !isset(self::FILTERS[$show])) {
            return $preview['rows'];
        }
        return array_values(array_filter($preview['rows'], static fn (array $r): bool => in_array($show, $r['buckets'], true)));
    }

    /** The filter a page opens with: products that get the rule when there are any, else every product. */
    public static function defaultFilter(array $preview): string
    {
        return (int) ($preview['counts']['gets'] ?? 0) > 0 ? 'gets' : 'all';
    }

    /**
     * Spreadsheet columns of the Excel download of a draft (exportHeaders(); exportRows()).
     * "Aliases" (2026-12-22): every code the product's alias SDSs print, comma-separated.
     */
    public const EXPORT_HEADERS = ['Product code', 'Description', 'Aliases', 'Outcome', 'Reason', 'Change at the next bulk publish', 'Note'];

    /** Column widths of the Excel download of a draft (exportWidths()). */
    public const EXPORT_WIDTHS = [18, 40, 30, 22, 60, 50, 60];

    /** Index of the change column in EXPORT_HEADERS (the deactivate mode's extra column follows it). */
    private const EXPORT_CHANGE_COLUMN = 5;

    /** Alias codes shown per product in the preview table (then "and N more"; the Excel download has all). */
    public const ALIAS_LIMIT = 6;

    /** The extra column of an active rule's preview: the change the next bulk publish makes with the rules as they are now. */
    public const NOW_HEADER = 'Change at the next bulk publish (rules as they are now)';

    /**
     * The 'change' column's heading (page and Excel): for an active rule's
     * preview it is what deactivating it changes, not the next bulk publish
     * (that is NOW_HEADER's column, 'change_now').
     */
    public static function changeHeader(string $mode): string
    {
        return $mode === self::MODE_DEACTIVATE ? 'Change if you deactivate it' : 'Change at the next bulk publish';
    }

    /** Spreadsheet columns of the Excel download in $mode (exportRows() order). @return string[] */
    public static function exportHeaders(string $mode): array
    {
        $h = self::EXPORT_HEADERS;
        $h[self::EXPORT_CHANGE_COLUMN] = self::changeHeader($mode);
        if ($mode === self::MODE_DEACTIVATE) {
            array_splice($h, self::EXPORT_CHANGE_COLUMN + 1, 0, [self::NOW_HEADER]);
        }
        return $h;
    }

    /** Column widths of the Excel download in $mode. @return int[] */
    public static function exportWidths(string $mode): array
    {
        $w = self::EXPORT_WIDTHS;
        if ($mode === self::MODE_DEACTIVATE) {
            array_splice($w, self::EXPORT_CHANGE_COLUMN + 1, 0, [50]);
        }
        return $w;
    }

    /** Pure: every row as text cells (exportHeaders($preview['mode']) order). @return list<list<string>> */
    public static function exportRows(array $preview): array
    {
        $now = ($preview['mode'] ?? '') === self::MODE_DEACTIVATE;
        $out = [];
        foreach ($preview['rows'] as $r) {
            $row = [
                (string) $r['code'],
                (string) $r['description'],
                implode(', ', array_map('strval', (array) ($r['aliases'] ?? []))),
                (string) $r['outcome'],
                (string) $r['reason'],
                (string) $r['change'],
            ];
            if ($now) {
                $row[] = (string) ($r['change_now'] ?? '');
            }
            $row[] = (string) $r['note'];
            $out[] = $row;
        }
        return $out;
    }

    /** File name of the Excel download of a saved rule's preview. */
    public static function exportFileName(int $ruleId, string $date): string
    {
        return 'global-hazard-rule-' . $ruleId . '-preview-' . $date . '.xlsx';
    }

    /* ==================================================================
     *  Aliases (owner, 2026-12-22: "It should also apply to all aliases
     *  of the items that are impacted.")
     *
     *  A rule is decided on the product's own code and description; every
     *  alias (customer code) of the product gets the product's result. Its
     *  alias SDSs are one per alias group (the alias code without its pack
     *  size), as bulk publish writes them (buildWorkItems(): the aliases
     *  whose internal base is the product code, AliasPublisher::dedupeRows()).
     * ================================================================*/

    /**
     * Pure: the codes each product's alias SDSs print, per product code
     * (upper case, trimmed: the aliases' internal_code_base), one per alias
     * group in the publishers' order. $rows: aliases (id, customer_code,
     * internal_code_base) ordered by internal_code_base, customer_code, as
     * one query reads them all.
     *
     * @param iterable<array{id?:int|string, customer_code:?string, internal_code_base:?string}> $rows
     * @return array<string, list<string>>
     */
    public static function aliasCodesByProduct(iterable $rows): array
    {
        $byBase = [];
        foreach ($rows as $r) {
            $base = mb_strtoupper(trim((string) ($r['internal_code_base'] ?? '')));
            if ($base === '' || trim((string) ($r['customer_code'] ?? '')) === '') {
                continue;
            }
            $byBase[$base][] = $r;
        }
        $out = [];
        foreach ($byBase as $base => $list) {
            foreach (AliasPublisher::dedupeRows($list) as $group) {
                $out[$base][] = (string) $group['customer_code'];   // the code its sheet prints (as bulk publish's alias_code)
            }
        }
        return $out;
    }

    /** Pure: every row's 'aliases' from aliasCodesByProduct(). */
    public static function withAliases(array $preview, array $byProduct): array
    {
        foreach ($preview['rows'] as $i => $r) {
            $preview['rows'][$i]['aliases'] = $byProduct[mb_strtoupper(trim((string) $r['code']))] ?? [];
        }
        return $preview;
    }

    /** Pure: "A, B, C" or, past $max codes, "A, B, C and 4 more"; '' for none. */
    public static function aliasText(array $codes, int $max): string
    {
        $codes = array_values(array_map('strval', $codes));
        if ($max <= 0 || count($codes) <= $max) {
            return implode(', ', $codes);
        }
        return implode(', ', array_slice($codes, 0, $max)) . ' and ' . (count($codes) - $max) . ' more';
    }

    /**
     * Pure: the alias SDSs (alias groups) the next runs publish with the
     * products this preview republishes: the rows bulk publish republishes
     * ('next': a change, not waiting for a review or a component, not held
     * after a failed republish). Each such product publishes every alias
     * group (buildWorkItems()).
     */
    public static function aliasGroupsRepublished(array $rows): int
    {
        $n = 0;
        foreach ($rows as $r) {
            if (($r['status'] ?? '') === 'next') {
                $n += count((array) ($r['aliases'] ?? []));
            }
        }
        return $n;
    }

    /* ==================================================================
     *  The list page and the finished-good page
     * ================================================================*/

    /**
     * The list page's status line and per-rule counts: 'changes' (published
     * products whose current SDS carries another rule outcome than the
     * active rules give them now), 'unchecked' / 'unreadable', and per active
     * rule id the products it applies to ('applies', published with known
     * codes) and the products never published it may apply to ('pending').
     * 'checked' false when there is nothing to check (no rule and no recorded
     * outcome), before 078, or halted ('halted' says why).
     */
    public static function overview(Database $db, int $refreshLimit = self::REFRESH_LIMIT): array
    {
        $out = ['available' => false, 'checked' => false, 'halted' => null, 'changes' => 0, 'unchecked' => 0, 'unreadable' => 0, 'applies' => [], 'pending' => []];
        if (GlobalHazardRuleStore::suspendedForTests() || !GlobalHazardRuleStore::available($db)) {
            return $out;
        }
        $out['available'] = true;
        $versions = GlobalHazardRuleState::currentBaseVersions($db, self::languages());
        $ctx = GlobalHazardRuleStaleness::context($db, $versions, $refreshLimit, GlobalHazardRuleStaleness::refreshDeadline());
        if ($ctx === null) {
            return $out;
        }
        if (isset($ctx['halted'])) {
            $out['halted'] = (string) $ctx['halted'];
            return $out;
        }
        return array_merge($out, self::overviewCounts(self::finishedGoods($db), $versions, $ctx));
    }

    /**
     * Pure: overview()'s counts from a staleness context.
     *
     * @return array{checked:bool, changes:int, unchecked:int, unreadable:int, applies:array<int,int>, pending:array<int,int>}
     */
    public static function overviewCounts(array $fgs, array $versions, array $ctx): array
    {
        $applies = [];
        $pending = [];
        $changes = 0;
        $rules   = array_values((array) ($ctx['rules'] ?? []));
        foreach ($rules as $r) {
            $applies[(int) $r['id']] = 0;
            $pending[(int) $r['id']] = 0;
        }
        foreach ($fgs as $fg) {
            $id   = (int) ($fg['id'] ?? 0);
            $code = (string) ($fg['product_code'] ?? '');
            $v    = (int) ($versions[$id] ?? 0);
            $printed = (string) ($fg['printed_code'] ?? sds_pack_code($code));
            if ($v > 0 && GlobalHazardRuleStaleness::decide($ctx, $fg + ['printed_code' => $printed], $v) !== null) {
                $changes++;
            }
            if ($rules === []) {
                continue;
            }
            $s     = $ctx['state'][$id] ?? null;
            $known = $v > 0 && $s !== null && (int) $s['version'] === $v && $s['pre_codes'] !== null;
            $eval  = GlobalHazardRules::evaluate(
                GlobalHazardRules::subject($code, $printed, (string) ($fg['description'] ?? '')),
                $known ? $s['pre_codes'] : null,
                SDSGenerator::effectiveOverrideMode($fg),
                $rules
            );
            foreach ($eval['rules'] as $res) {
                if ($res['result'] === GlobalHazardRules::RESULT_APPLIED && ($res['superseded_by'] ?? null) === null) {
                    $applies[(int) $res['id']]++;
                } elseif ($res['result'] === GlobalHazardRules::RESULT_PENDING && $v === 0) {
                    $pending[(int) $res['id']]++;
                }
            }
        }
        return [
            'checked'    => true,
            'changes'    => $changes,
            'unchecked'  => (int) ($ctx['unchecked'] ?? 0),
            'unreadable' => (int) ($ctx['unreadable'] ?? 0),
            'applies'    => $applies,
            'pending'    => $pending,
        ];
    }

    /**
     * The finished-good page's read-only panel: one line per active rule
     * (name, describeResult() against the product's published codes; for a
     * product never published only scope and exemptions are definite) and
     * the text overrides that keep their text where a rule applies. null
     * when there is nothing to show (before 078, no active rule); 'halted'
     * when an active rule cannot run. 'aliases' (2026-12-22): the codes its
     * alias SDSs print (aliasCodesByProduct()). Never throws.
     *
     * @return array{halted:?string, lines:list<array{rule:string, text:string, applied:bool}>, overrides:string[], published:bool, known:bool, change:string, aliases?:list<string>}|null
     */
    public static function forFinishedGood(Database $db, array $fg): ?array
    {
        try {
            if (GlobalHazardRuleStore::suspendedForTests() || !GlobalHazardRuleStore::available($db)) {
                return null;
            }
            try {
                $rules = GlobalHazardRuleStore::activeRules($db);
            } catch (GlobalHazardRuleException $e) {
                return ['halted' => $e->getMessage(), 'lines' => [], 'overrides' => [], 'published' => false, 'known' => false, 'change' => ''];
            }
            if ($rules === []) {
                return null;
            }
            $id = (int) ($fg['id'] ?? 0);
            $v  = GlobalHazardRuleState::currentBaseVersions($db, self::languages(), [$id])[$id] ?? 0;
            $s  = GlobalHazardRuleState::loadOne($db, $id);
            if ($v > 0 && ($s === null || $s['version'] !== $v)) {
                GlobalHazardRuleState::refreshFromSnapshots($db, [$id => $v], 1);
                $s = GlobalHazardRuleState::loadOne($db, $id);
            }
            $overrides = self::textOverrides($db, $id)[$id] ?? [];
            // The codes its alias SDSs print (2026-12-22): they get the product's result.
            $code    = (string) ($fg['product_code'] ?? '');
            $aliases = self::aliasCodesByProduct($db->fetchAll(
                'SELECT id, customer_code, internal_code_base FROM aliases WHERE internal_code_base = ? ORDER BY customer_code',
                [$code]
            ))[mb_strtoupper(trim($code))] ?? [];
            return self::panel($fg, $v, $s, $rules, $overrides) + ['aliases' => $aliases];
        } catch (\Throwable $e) {
            error_log('GlobalHazardRulePreview::forFinishedGood: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Pure: forFinishedGood()'s panel from the product, its current version,
     * its state row and the active rules.
     */
    public static function panel(array $fg, int $version, ?array $state, array $rules, array $overrides = []): array
    {
        $code  = (string) ($fg['product_code'] ?? '');
        $known = $version > 0 && $state !== null && (int) $state['version'] === $version && $state['pre_codes'] !== null;
        $eval  = GlobalHazardRules::evaluate(
            GlobalHazardRules::subject($code, (string) ($fg['printed_code'] ?? sds_pack_code($code)), (string) ($fg['description'] ?? '')),
            $known ? $state['pre_codes'] : null,
            SDSGenerator::effectiveOverrideMode($fg),
            $rules
        );
        $byId = [];
        foreach ($rules as $r) {
            $byId[(int) $r['id']] = $r;
        }
        $lines = [];
        $anyApplied = false;
        foreach ($eval['rules'] as $res) {
            $applied = $res['result'] === GlobalHazardRules::RESULT_APPLIED && ($res['superseded_by'] ?? null) === null;
            $anyApplied = $anyApplied || $applied;
            $text = GlobalHazardRules::describeResult($res, $byId);
            if ($res['result'] === GlobalHazardRules::RESULT_PENDING) {
                $text = $version > 0
                    ? 'Not checked yet: its current SDS has not been read (checked at the next bulk publish)'
                    : 'Decided when first published (it is not excluded by its code or description)';
            }
            $lines[] = [
                'rule'    => (string) $res['name'],
                'key'     => (string) $res['key'],
                'text'    => $text,
                'applied' => $applied,
            ];
        }
        $fields = [];
        if ($anyApplied) {
            foreach ($overrides as [$section, $field]) {
                $fields[] = 'Section ' . (int) $section . ' ' . (self::FIELD_LABELS[(int) $section][(string) $field] ?? (string) $field);
            }
        }
        $change = '';
        if ($known) {
            $sig = GlobalHazardRules::signature($eval);
            if (!empty($state['mixed'])) {
                $change = GlobalHazardRules::MIXED_CHANGE_TEXT;
            } elseif ($sig !== (string) $state['signature']) {
                $change = GlobalHazardRules::describeChange((string) $state['signature'], $sig);
            }
        }
        return [
            'halted'    => null,
            'lines'     => $lines,
            'overrides' => array_values(array_unique($fields)),
            'published' => $version > 0,
            'known'     => $known,
            'change'    => $change,
        ];
    }

    /* ==================================================================
     *  Helpers
     * ================================================================*/

    /**
     * The other active rules while $draft (MODE_SAVE: unsaved edits of a
     * saved rule) corrects an active rule that cannot run, or null: not such
     * edits, the edits cannot run either, the saved rule can run (the halt
     * is another rule's), or another active rule cannot run.
     */
    private static function rulesWhileFixing(Database $db, array $draft, string $mode): ?array
    {
        $id = (int) ($draft['id'] ?? 0);
        if ($mode !== self::MODE_SAVE || $id <= 0 || GlobalHazardRules::ruleProblem($draft) !== null) {
            return null;
        }
        try {
            $saved = GlobalHazardRuleStore::find($db, $id);
            if ($saved === null || empty($saved['is_active']) || $saved['problem'] === null) {
                return null;
            }
            return GlobalHazardRuleStore::activeRulesExcept($db, $id);
        } catch (\Throwable $e) {
            return null;
        }
    }

    /** Pure: the active rules with $draft in its place (replacing its saved version), in evaluation order. */
    public static function withDraft(array $active, array $draft): array
    {
        $id = (int) ($draft['id'] ?? 0);
        $list = [];
        foreach ($active as $r) {
            if ($id === 0 || (int) $r['id'] !== $id) {
                $list[] = $r;
            }
        }
        $draft['is_active'] = true;
        $list[] = $draft;
        $sortId = static fn (array $r): int => (int) ($r['id'] ?? 0) > 0 ? (int) $r['id'] : PHP_INT_MAX;
        usort($list, static fn (array $a, array $b): int =>
            ((int) ($a['sort_order'] ?? 0) <=> (int) ($b['sort_order'] ?? 0)) ?: ($sortId($a) <=> $sortId($b)));
        return $list;
    }

    /** "H319 (built in)", "H335 (listed)", "H320 (the rule's own code)", "H320 (added by rule 'X')". */
    public static function hasLabel(array $res, array $rulesById = []): string
    {
        $code = (string) ($res['code'] ?? '');
        if (($res['from_rule'] ?? null) !== null) {
            $n = (string) ($rulesById[(int) $res['from_rule']]['name'] ?? '');
            return $code . " (added by rule '" . ($n !== '' ? $n : '#' . (int) $res['from_rule']) . "')";
        }
        return $code . match ((string) ($res['via'] ?? '')) {
            'own'       => " (the rule's own code)",
            'unless'    => ' (listed)',
            'same_kind' => ' (built in)',
            default     => '',
        };
    }

    private static function resultFor(array $eval, int $ruleId): ?array
    {
        foreach ($eval['rules'] as $res) {
            if ((int) $res['id'] === $ruleId) {
                return $res;
            }
        }
        return null;
    }

    private static function overridesNote(array $fields): string
    {
        if ($fields === []) {
            return '';
        }
        return 'Check text overrides: ' . implode(', ', $fields) . (count($fields) === 1 ? ' is a text override and keeps its' : ' are text overrides and keep their')
            . ' typed text.';
    }

    /** @return string[] */
    private static function languages(): array
    {
        return array_values(array_map('strval', (array) App::config('sds.supported_languages', ['en', 'es', 'fr', 'de'])));
    }

    /** Every active finished good with a current formula (the planner's candidates), by code. */
    public static function finishedGoods(Database $db): array
    {
        return $db->fetchAll(
            'SELECT DISTINCT fg.id, fg.product_code, fg.description, fg.hazard_override_mode, fg.hazard_override_json
               FROM finished_goods fg
               INNER JOIN formulas f ON f.finished_good_id = fg.id AND f.is_current = 1
              WHERE fg.is_active = 1
              ORDER BY fg.product_code, fg.id'
        );
    }

    /**
     * Product-level text overrides (any language) on the fields a rule's
     * hazards drive: finished good id => list of [section, field].
     *
     * @return array<int, list<array{0:int,1:string}>>
     */
    public static function textOverrides(Database $db, ?int $fgId = null): array
    {
        $sql = 'SELECT DISTINCT finished_good_id, section_number, field_key FROM text_overrides
                 WHERE sds_version_id IS NULL AND finished_good_id IS NOT NULL AND section_number IN (4, 7, 8, 11)';
        $args = [];
        if ($fgId !== null) {
            $sql .= ' AND finished_good_id = ?';
            $args[] = $fgId;
        }
        $out = [];
        foreach ($db->fetchAll($sql . ' ORDER BY finished_good_id, section_number, field_key', $args) as $r) {
            $section = (int) $r['section_number'];
            $field   = (string) $r['field_key'];
            if (in_array($field, GlobalHazardRules::DRIVEN_OVERRIDE_FIELDS[$section] ?? [], true)) {
                $out[(int) $r['finished_good_id']][] = [$section, $field];
            }
        }
        return $out;
    }

    /**
     * What a republish of the changing products brings with it: alias groups
     * (one SDS per language each) and active private label items that follow
     * their product, of the products the next runs republish ('next' rows:
     * not waiting, not held; owner 2026-12-22: the alias groups as bulk
     * publish counts them, aliasGroupsRepublished()), and frozen ones (auto
     * republish off) of every changing product, which keep their current
     * sheet (listed with a link).
     *
     * @param list<array> $rows the preview's rows after withStatuses() and withAliases()
     */
    private static function alsoRepublished(Database $db, array $rows, int $languages): array
    {
        $out = ['alias_groups' => self::aliasGroupsRepublished($rows), 'pl_items' => 0, 'languages' => $languages, 'frozen' => []];
        $changing = array_values(array_filter($rows, static fn (array $r): bool => $r['change'] !== ''));
        if ($changing === []) {
            return $out;
        }
        foreach (array_chunk($changing, 500) as $chunk) {
            $ids   = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['id'], $chunk)));
            $next  = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['id'],
                array_filter($chunk, static fn (array $r): bool => ($r['status'] ?? '') === 'next'))));
            $in    = static fn (array $list): string => implode(',', array_fill(0, count($list), '?'));
            if ($next !== []) {
                $row = $db->fetch('SELECT COUNT(*) AS n FROM private_label_items WHERE is_active = 1 AND auto_republish = 1 AND finished_good_id IN (' . $in($next) . ')', $next);
                $out['pl_items'] += (int) ($row['n'] ?? 0);
            }
            foreach ($db->fetchAll(
                'SELECT i.id, i.custom_code, i.finished_good_id, m.id AS manufacturer_id, m.name AS manufacturer, fg.product_code
                   FROM private_label_items i
                   JOIN manufacturers m ON m.id = i.manufacturer_id
                   JOIN finished_goods fg ON fg.id = i.finished_good_id
                  WHERE i.is_active = 1 AND i.auto_republish = 0 AND i.finished_good_id IN (' . $in($ids) . ')
                  ORDER BY m.name, i.custom_code, i.id',
                $ids
            ) as $r) {
                $out['frozen'][] = [
                    'id'              => (int) $r['id'],
                    'manufacturer_id' => (int) $r['manufacturer_id'],
                    'manufacturer'    => (string) $r['manufacturer'],
                    'custom_code'     => (string) ($r['custom_code'] ?? ''),
                    'product_code'    => (string) $r['product_code'],
                ];
            }
        }
        return $out;
    }
}
