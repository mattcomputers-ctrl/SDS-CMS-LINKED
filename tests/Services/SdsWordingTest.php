#!/usr/bin/env php
<?php
/**
 * SDS Wording (owner, 2026-12-28; migration 080), the rules without a
 * database. Owner: "a tool in the website that allows me to change any
 * hardcoded language like that".
 *
 *   - the list (templates/wording/catalogue.php) knows every built-in text:
 *     a text added to templates/translations/ must be added to it (or to
 *     NOT_ON_PAGE below, when nothing prints it);
 *   - every built-in text passes the page's own checks and is never changed by
 *     them; official texts are locked;
 *   - a typed text: cleaned, period or colon at the end, fill-in spots kept,
 *     characters the PDF cannot print refused, hints;
 *   - a changed text prints on the sheet in its language only, and the
 *     original again once the change is gone;
 *   - "which published SDS prints an old wording": right field, whole words,
 *     fill-in spots, never a sheet that is up to date;
 *   - templates/wording/former-texts.php was rebuilt after the last change to
 *     the translation files;
 *   - the bulk publish report lines.
 *
 * Run:
 *   php tests/Services/SdsWordingTest.php
 *
 * Exit code: 0 = passed, 1 = failed.
 */

declare(strict_types=1);

$basePath = dirname(__DIR__, 2);
require_once $basePath . '/vendor/autoload.php';

use SDS\Controllers\BulkPublishController as BP;
use SDS\Services\SdsWording as W;
use SDS\Services\SdsWordingRepublish as R;
use SDS\Services\SdsWordingStore as Store;
use SDS\Services\TranslationService;

/** Texts of the translation files that nothing prints today: not offered on the page. */
const NOT_ON_PAGE = [
    'document.preview_banner', 'section7.storage_temp_max', 'section7.storage_temp_min',
    'section11.acute_toxicity', 'section11.acute_route_line', 'section11.acute_route_line_no_category', 'section11.acute_unit_inhalation',
    'section11.chronic_effects', 'section11.carcinogenicity_listed_line', 'section11.carcinogenicity_listing',
    'section11.carcinogen_class_iarc_group_3', 'section11.carcinogen_desc_iarc_group_3',
    'section12.pbt_component_item', 'section16.draft',
    'labels.product_family', 'labels.m_factor', 'labels.sara_313_threshold', 'labels.sara_313_pbt', 'labels.revision_date',
    'labels.company_logo_alt', 'labels.prop65_pictogram_alt',
];

$failures = 0;
$checks   = 0;

function check(bool $ok, string $label, $actual = null): void
{
    global $failures, $checks;
    $checks++;
    if ($ok) {
        echo "  ok   {$label}\n";
        return;
    }
    $failures++;
    echo "  FAIL {$label}\n";
    if ($actual !== null) {
        echo '       actual: ' . json_encode($actual, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n";
    }
}

// The configured languages, without a config file.
foreach (['basePath' => $basePath, 'config' => ['sds' => ['supported_languages' => ['en', 'es', 'fr', 'de']]]] as $name => $value) {
    (new ReflectionProperty(\SDS\Core\App::class, $name))->setValue(null, $value);
}
Store::suspendForTests();
$languages = ['en', 'es', 'fr', 'de'];

$flatten = static function (array $node, string $prefix, array &$out) use (&$flatten): void {
    foreach ($node as $k => $v) {
        if (is_array($v)) {
            $flatten($v, $prefix . $k . '.', $out);
        } elseif (is_string($v)) {
            $out[$prefix . $k] = $v;
        }
    }
};
$files = [];
foreach ($languages as $l) {
    $files[$l] = [];
    $flatten(require "{$basePath}/templates/translations/{$l}.php", '', $files[$l]);
}

// ------------------------------------------------------------------
echo "The list of texts\n";
// ------------------------------------------------------------------
$catalogue = W::catalogue();
$all       = array_unique(array_merge(...array_map('array_keys', array_values($files))));
$hidden    = static fn (string $k): bool => in_array($k, NOT_ON_PAGE, true) || str_starts_with($k, 'section6.environmental_aquatic_');
$missing   = array_values(array_filter($all, static fn (string $k): bool => !isset($catalogue[$k]) && !$hidden($k)));
check($missing === [], 'every text of templates/translations is in templates/wording/catalogue.php (add new ones there)', $missing);
check(array_values(array_diff(array_keys($catalogue), $all)) === [], 'the list has no text that does not exist', array_values(array_diff(array_keys($catalogue), $all)));
check(array_values(array_filter(array_keys($catalogue), $hidden)) === [], 'texts nothing prints are not offered');
$groups = W::groups();
$poor   = [];
foreach ($catalogue as $key => $e) {
    if (trim((string) ($e['name'] ?? '')) === '' || trim((string) ($e['when'] ?? '')) === '' || !isset($groups[$e['group'] ?? ''])) {
        $poor[] = $key;
    }
    foreach (W::languages((string) $key) as $l) {
        foreach (W::holes((string) W::original((string) $key, $l)) as $hole) {
            if (!isset($e['lock']) && trim((string) ($e['holes'][ltrim($hole, ':')] ?? '')) === '') {
                $poor[] = "{$key} {$l} {$hole}";
            }
        }
    }
}
check($poor === [], 'every text has a name, says when it prints, is in a section, and its fill-in spots are explained', $poor);
foreach (['section8.uv_eye_protection', 'section8.uv_hand_protection', 'section4.eyes', 'section8.ppe.hand_protection.impervious', 'labels.supplier'] as $key) {
    check(!isset($files['en'][$key]) || W::lockReason($key) === null, "can be changed: {$key}", W::lockReason($key));
}
$locked = array_keys(array_filter($catalogue, static fn (array $e): bool => isset($e['lock'])));
check(count($locked) >= 90, 'official texts are locked', count($locked));
check(str_contains((string) W::lockReason('section16.disclaimer'), 'Settings'), 'a text the admin sets somewhere else says where');
check(W::lockReason('section1.does_not_exist') !== null, 'an unknown text cannot be changed');

// ------------------------------------------------------------------
echo "\nEvery built-in text passes the page's checks\n";
// ------------------------------------------------------------------
$bad = [];
$n   = 0;
foreach ($catalogue as $key => $e) {
    foreach (W::languages((string) $key) as $l) {
        $n++;
        $original = (string) W::original((string) $key, $l);
        if (W::tidy((string) $key, $l, $original)['text'] !== $original || W::problems((string) $key, $l, $original) !== [] || W::hints((string) $key, $l, $original) !== []) {
            $bad[] = "{$key} {$l}";
        }
        // a small change keeps the end of the text as it was
        if (!isset($e['lock']) && !str_starts_with((string) $key, 'section16.abbreviation_table.')) {
            $changed = W::tidy((string) $key, $l, 'Zzq ' . $original)['text'];
            if ($changed !== 'Zzq ' . $original) {
                $bad[] = "{$key} {$l} (changed: {$changed})";
            }
        }
    }
}
check($bad === [], "{$n} built-in texts: never changed or refused", array_slice($bad, 0, 10));

// ------------------------------------------------------------------
echo "\nTyped texts\n";
// ------------------------------------------------------------------
$one = static function (string $key, string $l, string $typed): array {
    $r = W::check($key, [$l => $typed]);
    return [$r['texts'][$l] ?? null, $r['errors'][$l] ?? [], $r['notes'][$l] ?? []];
};
[$t, $err, $notes] = $one('section4.eyes', 'en', "  Rinse  eyes for\r\n15 minutes ");
check($t === 'Rinse eyes for 15 minutes.' && $err === [] && $notes === ['A period is added at the end.'], 'spaces and line breaks tidied, period added, and said so', [$t, $err, $notes]);
[$t, $err, $notes] = $one('section4.eyes', 'en', 'Rinse eyes for 20 minutes.');
check($err === [] && count($notes) === 1 && str_contains($notes[0], '15'), 'a number of the original that is gone is pointed out, not refused', $notes);
[$t, $err] = $one('section4.eyes', 'en', '');
check(count($err) === 1 && str_contains($err[0], 'Reset to original'), 'an empty text is refused', $err);
[$t, $err] = $one('section4.eyes', 'en', "Rinse \u{2265} 15 minutes.");
check(count($err) === 1 && str_contains($err[0], 'at least'), 'a character the PDF cannot print is refused, with what to write', $err);
[$t, $err] = $one('section4.eyes', 'en', str_repeat('Rinse the eyes with water. ', 70));
check(count($err) === 1 && str_contains($err[0], 'too long'), 'too long is refused', $err);
[$t, $err] = $one('section4.eyes', 'en', 'Rinse: 15 minutes (see 4.1: eyes).');
check($err === [], 'a normal colon is fine', $err);
[$t, $err] = $one('section4.eyes', 'en', 'Rinse:now for 15 minutes.');
check(count($err) === 1 && str_contains($err[0], ':now'), 'a colon without a space is not taken for a fill-in spot in silence', $err);
$withHole = null;
foreach ($catalogue as $key => $e) {
    if (!isset($e['lock']) && !empty($e['holes']) && str_ends_with((string) W::original((string) $key, 'en'), '.')) {
        $withHole = (string) $key;
        break;
    }
}
check($withHole !== null, 'there is a text with a fill-in spot to try');
[$t, $err] = $one((string) $withHole, 'en', 'No spot here.');
check($err !== [] && str_starts_with($err[0], 'Put :'), "a deleted fill-in spot is refused ({$withHole})", $err);
[$t, $err, $notes] = $one('labels.hand_protection', 'en', 'Gloves:');
check($t === 'Gloves' && $err === [] && count($notes) >= 1, 'a colon typed after a heading is left out (the program adds it)', [$t, $err, $notes]);
[$t] = $one('section4.eyes', 'fr', "Rincer les yeux\u{202F}: 15 minutes, e\u{0301}clabousse.");
check($t === "Rincer les yeux\u{00A0}: 15 minutes, \u{00E9}clabousse.", 'French spaces and pasted accents become ones the PDF has', $t);
$r = W::check((string) $locked[0], ['en' => 'x']);
check($r['texts'] === [] && $r['errors'] !== [], 'a locked text is refused whatever is typed', $r);
[$t, $err] = $one('section4.eyes', 'fr', "Rincer les yeux jusque-l\u{00E0}");
check($t === "Rincer les yeux jusque-l\u{00E0}." && $err === [], 'a letter with an accent at the end stays whole', $t);
[$t, $err, $notes] = $one('section4.eyes', 'en', "\u{00A0}Rinse eyes and say \u{201C}stop.\u{201D}\u{00A0}");
check($t === "Rinse eyes and say \u{201C}stop.\u{201D}" && $err === [], 'a sentence that ends inside quotes needs no second period; blanks at the ends go', [$t, $notes]);
[$t, , $notes] = $one('labels.hand_protection', 'en', 'Gloves ;,');
check($t === 'Gloves' && count($notes) === 1, 'a comma or semicolon after a heading is left out too', [$t, $notes]);
[$t, , $notes] = $one('labels.hand_protection', 'en', 'Gloves etc.');
check($t === 'Gloves etc.' && $notes === [], 'the period of a shortened word at the end of a heading stays', [$t, $notes]);
[$t, , $notes] = $one('document.revision_prefix', 'en', 'Revision');
check($t === 'Revision' && $notes === [], '"Rev." can become "Revision" without a period', [$t, $notes]);
[$t, , $notes] = $one('document.page', 'es', 'Pág.');
check($t === 'Pág.' && $notes === [], 'the page number: "Pág." keeps its period', [$t, $notes]);
[$t] = $one('labels.concentration', 'en', 'Conc.');
check($t === 'Conc.', '... and "Conc." in a table heading', $t);
check(W::clean("10 \u{00C5} long\tand\nwide") === "10 \u{00C5} long and wide", 'a letter whose second byte looks like white space stays', W::clean("10 \u{00C5} long\tand\nwide"));
check(W::clean("Wear\u{200E} glo\x02ves\u{202C}.") === 'Wear gloves.', 'characters nobody can see are taken out', W::clean("Wear\u{200E} glo\x02ves\u{202C}."));
[, $err] = $one('section4.eyes', 'en', ' -- ');
check($err !== [] && str_contains($err[0], 'no words'), 'a text without words is refused', $err);
[, $err] = $one('section9.appearance_color_state', 'en', ':lc_color :state');
check($err === [], 'color and state: as written or in small letters, both are fine', $err);
[, $err] = $one('section9.appearance_color_state', 'en', ':lc_color');
check(count($err) === 1 && str_starts_with($err[0], 'Put :lc_state back'), '... but both have to be there', $err);
foreach (['section11.carcinogen_class_ntp_rahc', 'section15.prop65_listed_line_no_cas'] as $k) {
    check(W::lockReason($k) !== null, "locked: {$k}");
}
$wordless = array_values(array_filter(array_keys($catalogue), static fn (string $k): bool => W::lockReason($k) === null && !str_starts_with($k, 'section9.appearance_')
    && !preg_match('/\p{L}/u', (string) preg_replace(W::HOLE, '', (string) W::original($k, W::languages($k)[0] ?? 'en')))));
check($wordless === [], 'every text that can be changed has words (the search needs them), but the Appearance line, which has its own check', $wordless);
check(W::twins('section10.cond_air') === [], 'short words are never offered as "the same text elsewhere"');
[$uv, $goggles] = ['section8.uv_eye_protection', 'section8.ppe.eye_protection.goggles_faceshield'];
$alike = array_map(static fn (string $text): array => [$uv => $text], W::currentTexts($goggles));
Store::withDraft($alike, static function () use ($uv, $goggles): void {
    check(W::currentTexts($uv) == W::currentTexts($goggles) && W::twins($uv) === [], 'two texts the admin made alike are not changed together: Reset would give both one original', W::twins($uv));
});
$odd = array_keys(array_filter($catalogue, static fn (array $e): bool => preg_match('/,\s*,|\s\s|\.\./', $e['when'] . ' ' . ($e['note'] ?? '')) === 1));
check($odd === [], 'the descriptions have no doubled commas, spaces or periods', $odd);
$odd = array_keys(array_filter($catalogue, static fn (array $e): bool => !empty($e['own']) && ($e['kind'] ?? '') === 'heading'));
check($odd === [], 'no heading claims that a product\'s own text replaces it', $odd);
$names = \SDS\Services\GHSStatements::allNames($languages);
$all   = array_merge(...array_values($names));
check(in_array('Skin Corrosion/Irritation', array_column($all, 'en'), true) && in_array('Danger', array_column($all, 'en'), true) && in_array('Exclamation Mark', array_column($all, 'en'), true) && in_array('Category 1A', array_column($all, 'en'), true)
    && array_filter($all, static fn (array $t): bool => array_keys($t) !== $languages || in_array('', $t, true)) === [], 'the official names of Section 2 can be found in every language (locked)', count($all));

// ------------------------------------------------------------------
echo "\nA changed text prints\n";
// ------------------------------------------------------------------
$new = ['en' => ['section4.eyes' => 'ZZQ rinse.', 'section16.abbreviation_table.n.o.s.' => 'ZZQ not named']];
Store::withDraft($new, static function () use ($files): void {
    check((new TranslationService('en'))->get('section4.eyes') === 'ZZQ rinse.', 'the program gets the changed text');
    check(W::current('section16.abbreviation_table.n.o.s.', 'en') === 'ZZQ not named', 'also under a name with periods in it');
    check((new TranslationService('es'))->get('section4.eyes') === $files['es']['section4.eyes'], 'the other languages keep theirs');
    check(W::original('section4.eyes', 'en') === $files['en']['section4.eyes'], 'the original is still known');
    check(R::oldTexts('section4.eyes', 'en', []) !== [] && in_array($files['en']['section4.eyes'], R::oldTexts('section4.eyes', 'en', []), true), 'and counts as an old text');
});
check((new TranslationService('en'))->get('section4.eyes') === $files['en']['section4.eyes'], 'and the original again afterwards');
try {
    Store::withDraft($new, static function (): void { throw new RuntimeException('x'); });
} catch (RuntimeException) {
}
check((new TranslationService('en'))->get('section4.eyes') === $files['en']['section4.eyes'], 'also when something fails half way');
Store::withDraft(['en' => ['section4.does_not_exist' => 'x', 'section4' => 'x', 'section4.eyes' => ' ']], static function () use ($files): void {
    $now = (new TranslationService('en'))->all();
    check($now === require dirname(__DIR__, 2) . '/templates/translations/en.php', 'a text that no longer exists, a section name and a blank text change nothing');
});

// ------------------------------------------------------------------
echo "\nWhich published SDSs print an old wording\n";
// ------------------------------------------------------------------
check(R::hasOldText('Wear gloves. Wash hands.', ['Wear gloves.'], 'Use gloves.'), 'the old sentence among others is found');
check(!R::hasOldText('Wear gloves. Change them often.', ['Wear gloves.'], 'Wear gloves. Change them often.'), 'a new text that contains the old one is not old');
check(R::hasOldText('Wear gloves. Change them often. Wear gloves.', ['Wear gloves.'], 'Wear gloves. Change them often.'), '... unless the old one is there too');
check(R::hasOldText('Flash point 93 °C (calculated).', ['Flash point :value (calculated).'], 'Flash point :value.'), 'fill-in spots stand for any value');
check(!R::hasOldText('fair weather', ['air'], 'the air'), 'whole words only');
check(R::hasOldText('Avoid Air.', ['air.'], 'the air.'), 'a first letter the program capitalised');
check(!R::hasOldText('organic and other combustible materials', ['combustible materials'], 'things that burn', ['organic and other combustible materials']), 'a longer text of its own is not the old one');
check(!R::hasOldText('Liquid, blue', [':state, :lc_color'], ':state (:lc_color)'), 'an old text of only fill-in spots is no sign of anything');

$sheet = static fn (array $sections, array $meta = []): array => ['meta' => $meta, 'sections' => $sections];
$no    = $files['en']['section12.persistence'];
check(R::outdated('section12.persistence', $sheet([12 => ['persistence' => $no, 'mobility' => 'New.']]), [$no], 'New.'), 'the right field with the old text: found');
check(!R::outdated('section12.persistence', $sheet([12 => ['persistence' => 'New.', 'mobility' => $no]]), [$no], 'New.'), 'the same words in a neighbour field: not found');
check(!R::outdated('section4.eyes', $sheet([5 => ['x' => $files['en']['section4.eyes']]]), [$files['en']['section4.eyes']], 'New.'), 'only in the sections the text prints in');
check(R::outdated('section4.eyes', $sheet([4 => ['a' => ['b' => $files['en']['section4.eyes']]]]), [$files['en']['section4.eyes']], 'New.'), '... at any depth');
check(R::outdated('section1.title', $sheet([1 => ['title' => 'Old title']]), ['Old title'], 'New title') || W::lockReason('section1.title') !== null, 'a section title (or locked)');
check(R::outdated('labels.hand_protection', $sheet([8 => ['hand_protection' => 'x']], ['labels' => ['hand_protection' => 'Hand Protection']]), [], 'Gloves'), 'a heading: the word stored with the sheet is compared');
check(!R::outdated('labels.hand_protection', $sheet([], ['labels' => ['hand_protection' => 'Gloves']]), [], 'Gloves'), '... and is fine when it is the one in use');
check(!R::outdated('labels.hand_protection', $sheet([]), ['Hand Protection'], 'Gloves'), '... nothing stored: not claimed');
check(!R::outdated('section4.eyes', ['no' => 'sections'], ['x'], 'y'), 'a sheet without sections: not claimed');
$look9 = static fn (string $appearance, string $color = 'Blue'): bool => R::outdated('section9.appearance_color_state', $sheet([9 => ['color' => $color, 'physical_state' => 'Paste', 'appearance' => $appearance]]), [':color :lc_state'], ':state, :lc_color');
$text = $files['en']['section2.not_classified'];
$s2   = static fn (array $more): array => $sheet([2 => $more + ['not_classified_text' => $text]]);
check(R::outdated('section2.not_classified', $s2([]), [$text], 'New.') && !R::outdated('section2.not_classified', $s2(['signal_word' => 'Danger', 'is_classified' => true, 'hazard_classes' => [['name' => 'x']], 'h_statements' => [['code' => 'H317', 'text' => 'x']]]), [$text], 'New.'),
    '"Not classified" is stored with every sheet: only a product that is not classified prints it');
foreach (['es', 'fr', 'de'] as $l) {
    $word = $files[$l]['labels.trade_secret'];
    $s3   = static fn (string $name) => $sheet([3 => ['components' => [['name' => $name]], 'trade_secret_note' => $files[$l]['section3.trade_secret_note']]], ['labels' => ['trade_secret' => $word]]);
    $in   = R::containing('labels.trade_secret', $l, [$word]);
    check(!R::outdated('labels.trade_secret', $s3('Carbon black'), [$word], 'Neu', $in) && R::outdated('labels.trade_secret', $s3($word), [$word], 'Neu', $in), "{$l}: \"{$word}\" inside the note under the table is not the word itself");
}
$o1 = $files['en']['section12.mobility'];
$o2 = $o1 . ' Ask us for details.';
Store::withDraft(['en' => ['section12.mobility' => 'Not known.', 'section12.persistence' => $o2, 'section12.bioaccumulation' => $o2]], static function () use ($sheet, $o1, $o2): void {
    $in  = R::containing('section12.mobility', 'en', [$o1, $o2]);
    $is  = static fn (string $printed): bool => R::outdated('section12.mobility', $sheet([12 => ['mobility' => $printed, 'persistence' => $o2]]), [$o1, $o2], 'Not known.', $in);
    check($is($o1) && $is($o2) && !$is('Not known.'), 'changed together with its neighbours, then by itself: both old texts are found', $in);
});
$wet = static fn (string $name): string => $files['en']['section9.solubility_' . $name];
Store::withDraft(['en' => ['section9.solubility_soluble' => 'Mixes with water', 'section9.solubility_not_soluble' => 'Does not mix with water', 'section9.solubility_partially_soluble' => 'Mixes partly with water']], static function () use ($sheet, $wet): void {
    $in = R::containing('section9.solubility_soluble', 'en', [$wet('soluble')]);
    $is = static fn (string $printed): bool => R::outdated('section9.solubility_soluble', $sheet([9 => ['solubility' => $printed]]), [$wet('soluble')], 'Mixes with water', $in);
    check($is($wet('soluble')) && !$is($wet('not_soluble')) && !$is($wet('partially_soluble')), '"Not soluble in water" is not an old "Soluble in water", also when both were changed', $in);
});
$gel = static fn (string $state, string $appearance): bool => R::outdated('section9.state_gel', $sheet([9 => ['physical_state' => $state, 'appearance' => $appearance]]), ['Gel'], 'Gelatina');
check($gel('Gel', 'Gel') && !$gel('Gelatina', 'Gel') && !$gel('Gelatina', 'Clear Gel'), 'physical state: the word the program puts in, not an appearance typed for the raw material');
$around = R::aroundFlashPoint('Burns. ' . strtr($files['en']['section5.flash_point_line'], [':fp' => '30 °C (86 °F)']) . '  Keep cool.', 'en');
check(array_map('trim', $around) === ['Burns.', 'Keep cool.'] && R::aroundFlashPoint('Burns.', 'en') === ['Burns.'], 'a typed Section 5 text: the pieces around the flash point the program keeps current', $around);
check($look9('Blue paste') && !$look9('Paste, blue') && !$look9('Shiny blue gel') && !$look9('Paste', ''), 'Appearance: only the old way of putting color and state together, not a product\'s own text');
$own = 'Rinse with milk. ' . $files['en']['section4.eyes'];
check(!R::outdated('section4.eyes', $sheet([4 => ['eyes' => $own]]), [$files['en']['section4.eyes']], 'New.', [$own])
    && R::outdated('section4.eyes', $sheet([4 => ['eyes' => $own, 'x' => $files['en']['section4.eyes']]]), [$files['en']['section4.eyes']], 'New.', [$own]), 'the text typed for the product is left out, the rest of the sheet is not');
$label = static fn (string $name, array $sections): bool => \SDS\Services\AbbreviationService::labelPrints($name, $sections);
check($label('mixture', []) && !$label('substance', []) && $label('substance', [3 => ['substance_mixture' => 'substance']]), 'Section 3 prints one of Substance and Mixture');
check(!$label('ppe_wear_gloves', [2 => ['ppe_recommendations' => ['eye_protection' => 'x']]]) && $label('ppe_wear_eye', [2 => ['ppe_recommendations' => ['eye_protection' => 'x']]]), 'the picture captions: each with its own recommendation');
check(!$label('sara_313_pbt_no_deminimis', [15 => ['sara_313' => ['reportable' => [['is_pbt' => 0]]]]]) && $label('sara_313_pbt_no_deminimis', [15 => ['sara_313' => ['reportable' => [['is_pbt' => 1]]]]]), 'the SARA 313 notes: only with such a chemical');
check(!$label('cas_number', []) && $label('cas_number', [3 => ['components' => [['cas_number' => 'x']]]]) && $label('cas_number', [12 => ['component_aquatic' => [1]]]) && !$label('concentration', [12 => ['component_aquatic' => [1]]]), 'table headings: only with a table');
$classes = static fn (string ...$c): array => [2 => ['hazard_classes' => array_map(static fn (string $n): array => ['class' => $n, 'h_codes' => []], $c)]];
check(!$label('none', []) && $label('none', $classes('Flammable Liquids')) && !$label('none', $classes('Flammable Liquids', 'Skin Corrosion/Irritation', 'Hazardous to the Aquatic Environment (Chronic)')), '"None": only under a hazard group that is empty');
check($label('environmental_hazards', [14 => ['environmental_hazards' => 'No']]) && !$label('environmental_hazards', []), 'Environmental hazards: Section 14 too');
$needles = R::needles(['Use "clean" water/soap for :time minutes and rinse the skin well.']);
check(count($needles) === 1 && str_contains((string) json_encode('Use "clean" water/soap for 15 minutes and rinse the skin well.', JSON_UNESCAPED_UNICODE), $needles[0]), 'the quick search in the database uses the text as JSON stores it', $needles);
check(R::needles([':state, :lc_color']) === [''], 'nothing to search for: every sheet is read');
check(R::isLabelOnly('section4.eyes') === false, 'an SDS text is not a GHS label word');

// ------------------------------------------------------------------
echo "\nTexts of earlier releases (templates/wording/former-texts.php)\n";
// ------------------------------------------------------------------
$former = require $basePath . '/templates/wording/former-texts.php';
foreach ($languages as $l) {
    $now = $files[$l];
    ksort($now);
    check(($former['current'][$l] ?? null) === md5((string) json_encode($now)),
        "{$l}: rebuilt after the last change to the translation files (php scripts/build-former-wordings.php, see its header)");
}
check(count($former['texts']['en'] ?? []) > 20, 'it knows the older texts', count($former['texts']['en'] ?? []));
$gloves = R::formerBuiltIn('section8.uv_hand_protection', 'en');
check(R::formerBuiltIn('document.ghs_section_note', 'es') !== [] && R::formerBuiltIn('section16.abbreviation_table.Hxxx', 'es') !== [], 'also of the abbreviations and the Section 12-15 note');
$tiled = [];
foreach ($former['texts'] as $l => $byKey) {
    foreach ($byKey as $k => $texts) {
        foreach ($texts as $t) {
            $rest = $t;
            $mine = array_filter($files[$l], static fn (string $x, string $other): bool => explode('.', $other)[0] === explode('.', $k)[0] && mb_strlen($x) > 3, ARRAY_FILTER_USE_BOTH);
            foreach ($mine as $x) {
                $rest = str_starts_with($rest, $x . ' ') ? substr($rest, strlen($x) + 1) : $rest;
            }
            if (in_array($rest, $mine, true)) {
                $tiled[] = "{$l} {$k}";
            }
        }
    }
}
check($tiled === [], 'none is only texts of today one after another (it would be found for ever)', $tiled);
check($gloves !== [] && !in_array($files['en']['section8.uv_hand_protection'], $gloves, true), 'the glove wording before v1.35 is an old text, today\'s is not', $gloves);

// ------------------------------------------------------------------
echo "\nBulk publish report\n";
// ------------------------------------------------------------------
$plan = ['eligible' => [['product_code' => 'A1', 'wording' => ['reason' => 'Wording changed: X']], ['product_code' => 'B2']], 'wording_retry' => [['code' => 'C3', 'failed_at' => '2026-12-28 10:00:00', 'reason' => 'boom']],
         'wording_blocked' => [['code' => 'D4', 'reason' => 'not reviewed']]];
$pl   = ['eligible' => [['code' => 'P9', 'wording' => ['reason' => 'Wording changed: X']]]];
$rep  = BP::wordingReport($plan, [], $pl, 'no phone');
check(array_column($rep['due'], 'code') === ['A1', 'P9'] && $rep['phone_waiting'] === 1 && count($rep['retry']) === 1 && array_column($rep['blocked'], 'code') === ['D4'], 'due, held, blocked, and waiting for the company phone (private labels have their own)', $rep);
$lines = BP::wordingLogLines($rep);
check(count($lines) === 5 && str_starts_with($lines[0], 'SDS wording changes: 2 products') && str_contains($lines[2], 'C3: boom') && str_contains($lines[4], 'D4: not reviewed'), 'run log lines', $lines);
$done = BP::rawMaterialPrivateLabelWorkItems([]);
check($done === [], 'no private labels: no work items');
check(BP::wordingLogLines(BP::wordingReport([], [], [], null)) === [], 'nothing sent for republishing: no lines');

echo "\n{$checks} checks, {$failures} failures\n";
exit($failures === 0 ? 0 : 1);
