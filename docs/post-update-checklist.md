# Post-update checklist — SDS content audit release (2026-10)

Runbook for deploying the SDS content audit release (all 42 items, batches
A–D, migrations 052–055) to `/var/www/sds-system`. Work top to bottom:
pre-flight (1), deploy (2), the one-time steps in the order given (3), then
the functional checks (4, A–F). Every check is a concrete observable; tick it
only when you have seen it. Finish section 3 before the next bulk publish:
most one-time steps bump raw materials, and one bulk publish should pick all
of them up together.

**SQL helper.** `www-data` has no MySQL socket auth, so ad-hoc SQL goes
through PHP and `config.php` (pattern in `docs/operations.md`). Define this
once per shell session; `sdsq '<SQL>'` then prints one tab-separated line per
row. Inside the single quotes use double quotes for SQL strings and
backticks for `key` / `value`:

```bash
sdsq() { sudo -u www-data php -r '
$c = require "/var/www/sds-system/config/config.php"; $d = $c["db"];
$pdo = new PDO("mysql:host=".$d["host"].";dbname=".$d["name"].";charset=utf8mb4", $d["user"], $d["password"]);
foreach ($pdo->query($argv[1], PDO::FETCH_ASSOC) as $r) { echo implode("\t", $r), "\n"; }
' -- "$1"; }
```

## 0. Fast path back to publishing

The shortest route from "update installed" to "SDSs publishing again". Each
step is expanded in sections 1–4 below; the section number is in brackets.

1. **Install pigz** so the pre-update backup is not single-threaded: `sudo apt install pigz` [1].
2. **Pause automatic bulk publish** (Settings → CMS Sync Schedule) and record the solubility pre-flight count [1].
3. **Deploy**: fetch, reset, `update.sh`, answer **Y** to the backup; confirm migrations 052–055 applied, plus 056–059 for the findings batch [2, 3.8c].
4. **Emergency phone numbers** — publishing is blocked without them: Settings → Company, and every private-label manufacturer (Manufacturers → Edit) [4.A].
5. **Solubility re-check** — set the genuinely water-soluble raws (water, glycols, lower alcohols, amines) back to "Soluble in water" [3.1].
6. **Flash points** — the product flash point is now the wt%-weighted average of the raw materials that carry one; raws left blank are left out. Enter a high flash point (e.g. 100 °C) on water and the other non-flammable liquid raws so they count, and a flash point on every solvent. A product with no flash point data prints "Not determined" in Section 9 and is treated as not flammable (Section 14 "Not regulated" unless another class applies; no publish block) [4.C].
7. **Product families** — review the seeded families and UV/LED flags, fill the per-language default text, add the rules (e.g. prefix `VEC47` → UV), Recompute and Apply [3.5].
8. **Element flags** for Section 10: CAS Determinations → CAS Descriptions → "Seed element flags (preview)", review the table, then Apply (CLI fallback: seed script dry run, then `--confirm`) [3.2]. Then the same for **RCRA metal flags** (Section 13): "Seed RCRA metal flags (preview)" → review → Apply [3.2b].
9. **TSCA inventory** — download the EPA CSV or ZIP and upload it on Regulatory Data → TSCA Inventory → "Import EPA TSCA inventory" (preview, then Apply); without it every sheet prints "TSCA status has not been verified" (a warning, not a block) [3.3].
10. **Override cleanup**: pass 1 (`cleanup-default-overrides.php`) and pass 2 (`cleanup-legacy-overrides.php`), each a dry run then `--apply`; review pass 2's kept Section 9/14/15 rows with the owner [3.4].
11. **Private label** — retire or freeze unwanted backfilled items; run `check-pl-duplicates.php` [3.6, 3.7].
12. **Findings batch (migrations 056–059)** — migrations applied, override cleanup pass 2 done (step 10), carcinogen correction check, non-hazardous flag count, per-language legal disclaimers, full-republish bump [3.8c].
12b. **Batch F (migrations 060–062)** — acrylate flag seed, family SDS profiles, STOT target organs, combustible-dust determinations on powder raws, Section 9 flash point edit review, then Bump ALL [3.8d, 3.2c].
12c. **Resale import (migrations 063–064)** — deploy with `update.sh` (064 adds a column); the first CMS sync creates a raw material for every Resale item; mark the non-chemicals **No SDS required** (Raw Materials list, admins only until a group is given the permission) instead of deleting them, then enter composition for the resale items you sell [3.8e].
12d. **Tables and label layout (code only, 2026-10-19)** — Section 11 carcinogenicity and component toxicological data, and Section 15 SARA 313, print as tables; long labels keep their value on the same line; Section 2 prints "Signal Word: Danger" in plain black text like every other field (2026-10-20); table cells no longer drop their last wrapped line or overprint across a page break. Press **Bump ALL** so every sheet republishes, then spot-check [3.8f].
12e. **Housekeeping and scheduled backups (code only, 2026-10-19)** — neither cron script had ever run (both used the database before starting the app). Check for SDS Archive ZIPs you still need, run housekeeping once with `--dry-run`, confirm the cron lines, and check the log the next morning [3.8g].
12f. **Bulk publish language order (migration 065, 2026-10-19)** — deploy with `update.sh` (065 adds a column). Every bulk publish now does English first, then Spanish, German, French; the Bulk Publish Queue shows "English done" with the time; an interrupted run's missing languages are completed by the next run at the same version. Check the first run [3.8h].
12g. **TSCA overrides (migration 066, 2026-10-21)** — deploy with `update.sh`. Section 15 now checks only the CAS numbers that are provided: a component without a CAS (a trade secret, a raw material with no constituents, constituents adding up to less than 100%) is assumed listed, so CAS Determinations > TSCA Review lists only provided CAS numbers not on the inventory. A raw-material override (Listed / Exempt, with the supplier's certification as the note) is set on the raw material's edit page (card "TSCA inventory status") and covers that raw material's CAS numbers. The rule changes the TSCA sentence of sheets already published without any data change, so nothing queues them: after deploying, press Settings → Maintenance → **Bump ALL unblocked SDSs** once (one bump also covers 12d if its run has not happened yet), then run Bulk SDS Publish. A CAS is now compared the same way everywhere, whatever way it was typed (hidden characters, typographic dashes, internal spaces, zero padding), so a CAS override reaches every raw material carrying it and queues its products for republish [3.8i].
12h. **STOT Target Organs tab (code only, 2026-10-21)** — CAS Determinations > STOT Target Organs: each substance shows its organs as text; **Edit** opens tick boxes for every organ (single and repeated exposure) and the route. Unticking every organ now clears it (it used to be refused while a route was set, and the old list needed Ctrl-click). Save one substance, or edit several and use **Save all changes** in the bar at the bottom. "Only substances still without organs" narrows the list. Spot-check: untick an organ, save, and the summary shows the change.
12i. **Dashboard review counts (code only, 2026-10-22)** — the Published SDSs tile is gone. Users who can open CAS Determinations see three tiles instead, each linking to its tab: CAS determinations pending (the Needs Determination count), TSCA review items (on sheets Bulk SDS Publish is cleared to publish) and STOT target organs needed (classified H370-H373, no organs). The counts are kept for 10 minutes in `storage/cache/dashboard-review-counts.json` (every visit to CAS Determinations refreshes them; **Refresh** under the tiles recomputes). Spot-check: the three numbers match the tab badges on CAS Determinations, and a user without CAS Determinations access sees no tiles.
12j. **STOT "Not specified" (migration 067, 2026-10-22)** — run `update.sh` so 067 adds `cas_master.stot_se_not_specified` / `stot_re_not_specified`; until it runs the boxes are hidden and the tab works as before. On CAS Determinations > STOT Target Organs, **Edit** now has a **Not specified on the vendor SDS** box for each exposure type. Ticking it unticks and locks that exposure type's organs and route. The sheet prints the generic statement (as with no organs). The substance stops counting in "Only substances still without organs", the tab badge and the dashboard tile. Where another CAS behind the same code has organs, the generic statement prints with no preview warning. Ticking an organ later clears the mark. A mark alone changes no printed text, so it is saved and audited but bumps nothing and queues no SDS Updates. Nothing to press after deploying. Spot-check: tick Not specified on one substance, save, and the summary reads "Not specified on the vendor SDS (generic statement)" and the STOT badge drops by one.
12k. **Language in SDS file names (code only, 2026-10-22)** — every SDS PDF a user gets is named with the language after the version: nothing for English, `_ESP` Spanish, `_FRA` French, `_DEU` German (e.g. `SDS_UVNG009_v3.pdf`, `SDS_UVNG009_v3_ESP.pdf`). That covers downloads from the SDS page, Lookup (which used to leave the language out) and private label, previews, the Bulk SDS Export and SDS Book export ZIP entries, the shipped-SDS report ZIP, auto-send email attachments and SDS Archive entries. English downloads no longer end `_en`. Files stored before the deploy keep `_es` on disk; nothing needs renaming. ZIP names keep `EN` for English (`SDS_Export_EN_…`, `SDS_Export_ESP_…`). Vendor-supplied SDS uploads keep their own names. Spot-check: download a Spanish sheet from Lookup and the file is `SDS_{code}_v{n}_ESP.pdf`.
12l. **Incomplete Raw Materials: supplier columns (code only, 2026-10-26)** — on CMS Import → Incomplete Raw Materials every tab (Needs Details, Single-RM Unblock, Trade Secret, In Inventory) shows **Supplier** and **Supplier Code**, the supplier's own code for the item (CMS "Their Code" for the preferred vendor, also on Raw Materials → Edit as Supplier Product Code). Needs Details gained the Supplier column. On Trade Secret the code moved out from under the product name into its own column. Click **Supplier** to sort a tab A to Z, again for Z to A, and a third time to return to the tab's own order (impact, leverage, trade-secret % or quantity). Items from one supplier keep that order, and items with no supplier go last. The sort is on the page only and resets on reload. Spot-check: on Needs Details click Supplier and the rows group by supplier.
12m. **CAS determination signal word stays on Auto (engine v1.9, code only, 2026-10-28) — then Bump ALL** — saving a determination with **Signal Word Override** on Auto used to store the word the selections gave where the form reads the override. Reopened, the list showed Danger or Warning as an override, and the next save froze that word even when the hazards changed. Now:
   - The save records the manual choice separately (`signal_word_override` in the determination JSON; `signal_word` is still saved).
   - Every determination saved before this has no recorded choice and is Auto (the owner confirmed none was a manual override), so the form opens on Auto.
   - The hazard engine (v1.9-cpd-auto-signal-word) no longer uses a stored word for a determination on Auto. On every SDS it works the word out from the determination's selected hazard classes that trigger at the component's concentration, so a word can never stick when the hazards change. The same goes for raw-material trade-secret hazards, which have no override. A manual override, if one is ever set, still applies. The word also covers every H-code that still prints: a code ticked by hand, or left from an earlier category, sets a floor (H350, H314, H318, H301, H300+H310 and H200 need Danger; H231, EUH066 and codes GHS data does not know set none). Very old determinations with free-text classes only (no ticked hazards) keep their stored word, because a free-text class cannot always be worked out. Opening one ticks the hazards whose class and category match exactly. Any other class is named in a warning, because saving without ticking it clears it (as before) and that CAS would then print no hazards.
   - On the form, an older hand-added P281 now ticks (and saves as) P280 instead of being dropped, and a new determination sent back with an error no longer fails to open when codes were ticked.
   - The form used to re-tick every saved H- and P-code as a hand-added code, so a hazard's codes stayed after the hazard was deselected. Now only codes the selected hazards do not give are ticked, so changing a hazard changes its codes too. A hand-ticked H-code that GHS gives only to a class you have selected (another category, e.g. H350 next to Carcinogenicity Category 2) is named in a note above Additional H-Codes. It is probably left from an earlier category: untick it if it no longer applies.
   - Printed SDSs can change where a stuck word was wrong, or where the stored Danger came only from a class that does not trigger at that concentration (now Warning or none). Press **Bump ALL** once after deploying so bulk publish re-issues them. Saving a determination again unchanged does not mark products stale.
   - Spot-check: open a determination and the list says Auto. For a product with a CAS determination, the preview's signal word matches the hazard classes in Section 2.
12n. **Hand-ticked P280 on a CAS determination prints (engine v1.10, code only, 2026-10-28) — then Bump ALL** — since the flash-point change (Q3), a determination's Flammable Liquids P-codes were dropped unless another of its triggered hazards carried them, even on a determination with no Flammable Liquids hazard. That dropped P280 ticked by hand next to Acute Toxicity Oral 3 or Inhalation 4, and the P281 that 12m now saves as P280, as well as a hand-ticked P501 or P303+P361+P353. Now:
   - P280, P501 and P303+P361+P353, which health hazards carry too, are dropped only when the determination has a Flammable Liquids hazard (ignored, as the product flash point decides) and no other triggered hazard carries them, since they may have come from it. A stored H224-H227 with no Flammable Liquids hazard ticked (left after the hazard was deselected) counts as one. There an old P281 is treated as P280 too, as after a resave.
   - Without a Flammable Liquids hazard, these three also print when they come with a hazard of the same determination that is below its cut-off at that concentration, as that hazard's other P-codes already did (P-codes are not filtered by cut-off).
   - Very old determinations with free-text classes only: a Flammable Liquids class spelt in a way the class list does not recognise ("Flam. Liq. 2", "Flammable Liquids - Category 2") used to count as a hazard of its own. It is now ignored like the usual spelling: its P-codes are dropped as above. When no other class of the determination applies at that concentration, the determination now contributes nothing; before, the misspelt class counted as a hazard that applies, so the stored signal word and the P-codes printed on their own. As with the usual spelling, Section 3 then lists the ingredient for it only when the product itself is flammable, and the preview warns when the raw material that holds it has no flash point. With other classes, the stored signal word prints as before.
   - Flammability-only P-codes (P210, P233, P240-P243, P370+P378, P403+P235) are still dropped unless a triggered hazard carries them (e.g. Flammable Solids), as before. The product flash point brings its own when the product is flammable.
   - The same applies to raw-material trade-secret hazards. One press of **Bump ALL** covers 12m, 12n and 12o together.
   - Spot-check: a product with a determination that has Acute Toxicity Oral 3 and a hand-ticked P280 shows P280 in Section 2.
12o. **Signal word of very old free-text determinations with a Flammable Liquids class (engine v1.11, code only, 2026-10-28) — then Bump ALL** — this concerns only very old determinations with free-text classes (no ticked hazards; the text box was replaced by tick boxes in February 2026) that include a Flammable Liquids class written the usual way: exactly "Flammable Liquids", "Flammable Liquid", "Flam. Liq." (both dots) or "Flam Liq" (no dots), or the plural French, Spanish or German name ("Liquides inflammables"), optionally followed by a space and "Cat" or "Category" with a number ("Flammable Liquids Cat 2", "Flam Liq Category 3"), which may in turn be followed by a bracket ("Flammable Liquids Category 2 (H225)"). Any other English form (a dash or bracket straight after the name, a bare number, other dots: "Flam. Liq. 2", "Flammable Liquids - Category 2", "Flammable Liquids (Category 2)", "Flam. Liq") is one of the unusual ones of 12n and does not change. A translated name with its category in its own language or in brackets ("Liquides inflammables (Catégorie 2)") is not recognised as Flammable Liquids at all; it counts as a class of its own, as before. The signal word of these determinations is worked out from their other classes, because the stored word may be the Flammable Liquids class's, which is ignored (the product flash point decides). A class that cannot be worked out from the stored H-codes, because the class list does not recognise its name (CLP short names such as "Acute Tox. 3", "Carc. 1B", "STOT SE 1") or because none of its codes is stored, used to lose the stored word as soon as another class could be worked out. So "Flammable Liquids, Eye Irritation, Acute Tox. 3" stored as Danger printed Warning. Now:
   - Such a class keeps the stored word when its name shows it needs that word at the concentration, at its own cut-off. "Acute Tox. 3", "Carc. 1B", "Skin Corr. 1B", "STOT SE 1" and "Serious Eye Damage" need Danger; "Eye Irrit. 2", "STOT SE 3", "Skin Sensitization" and "Carcinogenicity" (which may be Category 2) need Warning; "Aquatic Chronic 2" and "Lactation" need none. "Asp. Tox. 1" needs Danger only from 10 %.
   - A short name such as "Carc. 1B" also counts from its own cut-off (0.1 % for Carc. 1B) up to 1 %, where it was missed before. This changes the signal word only, and only when another class of the same determination applies at that concentration. On its own below 1 % the determination still contributes nothing.
   - "Acute Toxicity" with no route keeps the stored Danger when one of its stored dermal or inhalation codes needs Danger: H311 or H331 next to an H302 used to give Warning.
   - The word only ever goes up to the stored word, never above it and never down. Every other result is as before, including a stored Danger that prints because no class can be worked out ("Flammable Liquids, Skin Sensitization" without H317 still prints Danger, which may be the Flammable Liquids class's). A name in which no hazard class can be recognised, such as "Toxic", a "Category 2" split off from the class before it by a comma, or "Serious Eye Damage (H319)", is handled as before.
   - Only the signal word changes. The H-codes and pictograms of a short name the class list does not recognise (H301 and GHS06 of "Acute Tox. 3", H350 and GHS08 of "Carc. 1B") still do not print, at any concentration, as before; 12p fixes that. So a sheet can show Danger next to only the other classes' codes (H319 and GHS07 for the example above).
   - Nothing else changes. Determinations with ticked hazards, free-text ones without a Flammable Liquids class, and ones with an unusual spelling print as before. P-codes do not change. Raw-material trade-secret hazards always have ticked hazards, so they are not affected.
   - To list the very old free-text determinations: `sdsq 'SELECT id, cas_number, JSON_UNQUOTE(JSON_EXTRACT(determination_json, "$.hazard_classes")) AS classes, JSON_UNQUOTE(JSON_EXTRACT(determination_json, "$.signal_word")) AS word FROM competent_person_determinations WHERE is_active = 1 AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(determination_json, "$.selected_hazards")), "") IN ("", "[]", "null") AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(determination_json, "$.hazard_classes")), "") <> ""'`. Only those with a Flammable Liquids class written the usual way (above) and a stored word of Danger or Warning can change. If there are none, no sheet changes.
   - One press of **Bump ALL** covers 12m, 12n and 12o together. If you already pressed it for 12m / 12n, press it once more.
   - Spot-check (only if the query lists one that can change): pick a product that holds that CAS above its cut-off, is not flammable itself (no flash point, or one above 93 °C) and has no other ingredient with a more severe word, and compare its preview signal word with the rules above. On a flammable product the word is at least that of its own flash-point category (Danger for Category 1 or 2), so a Danger kept by the determination cannot be seen there.
12p. **H-codes of very old free-text determinations with a short class name (engine v1.12, code only, 2026-10-29) — then Bump ALL** — again only very old determinations with free-text classes (no ticked hazards; see 12o). The class list did not recognise a class written as a CLP short name with its category ("Acute Tox. 3", "Carc. 1B", "STOT SE 3", "Skin Irrit. 2", "Eye Irrit. 2", "Aquatic Chronic 2") or with its category in brackets ("Carcinogenicity (Category 2)"). Such a class counted from 1 % whatever its category, and its own H-codes and pictograms were dropped: "Eye Irritation, Acute Tox. 3" with H301 and H319 printed only H319 and GHS07. "Acute Toxicity" or "Acute Tox." with no route counted as oral only, so its stored dermal and inhalation codes (H311, H312, H331, H332) were dropped. Now:
   - Such a class counts from its own category's cut-off: 0.1 % for Acute Tox. 1-3, Carc., Muta. 1, Repr. and Lact.; 1 % for Acute Tox. 4, Skin Corr. 1, Eye Dam. 1, Skin Sens. 1 and Resp. Sens. 1 (0.1 % for 1A), STOT SE 1, STOT RE 1, Muta. 2 and Aquatic; 10 % for Skin Irrit. 2, Eye Irrit. 2, STOT SE 2, STOT RE 2 and Asp. Tox. 1; 20 % for STOT SE 3. So "Carc. 1B" at 0.5 % now prints H350 and GHS08, and "STOT SE 3" at 15 % on its own no longer prints anything (it used to print the class and the stored word with no H-code).
   - It keeps its class's stored H-codes and pictograms (H301 and GHS06 for "Acute Tox. 3"). As for any class, every stored code of the same class is kept (a stored H350 next to "Carc. 2" prints); another class's code is not.
   - "Acute Toxicity" or "Acute Tox." with no route keeps the stored codes of every route. One that names its route ("Acute Tox. 4 Inhalation", "Acute Toxicity Cat 4 (Inhalation)") keeps that route's.
   - Below its cut-off it adds to the product's summation as a ticked hazard of that category does: two ingredients with "STOT SE 3" at 12 % each make the product STOT SE Category 3.
   - Signal word: the stored word as before, except that a code that prints only now needs at least its own word, so "Eye Irritation, Acute Tox. 3" stored as Warning now prints Danger with H301. With a Flammable Liquids class the rules of 12o apply as before, and every printed code sets its floor there.
   - Section 2 lists the class as written ("Carc. 1B"), as before. A name the class list already recognised ("Carcinogenicity Category 2", "STOT SE Category 3") is unchanged here; its cut-off changes in 12q. Flammable Liquids written any way is still ignored (12n, 12o). Determinations with ticked hazards and raw-material trade-secret hazards do not change.
   - The query in 12o lists the free-text determinations. Only those with a short name like the ones above, a category in brackets, or "Acute Toxicity" / "Acute Tox." can change.
   - One press of **Bump ALL** covers 12m to 12p together. If you already pressed it for 12m to 12o, press it once more.
   - Spot-check (only if the query lists one): a product that holds that CAS above the class's cut-off shows the class's code and pictogram in Section 2 (H350 and GHS08 for "Carc. 1B", H301 and GHS06 for "Acute Tox. 3").
12q. **Cut-off of very old free-text classes written with "Cat" or "Category" (engine v1.13, code only, 2026-10-29) — then Bump ALL** — again only very old determinations with free-text classes (see 12o). A class the class list recognises, written with its category after it ("Eye Irritation Cat 2A" as in the old form's example, "Skin Sensitization Cat 1", "STOT SE Category 3", "Acute Toxicity Cat 4"), counted from the lowest cut-off of its class, whatever category it named. Now it counts from its own category's cut-off, like the short names of 12p. This lowers what some sheets print, by design:
   - Eye Irritation Cat 2A, Category 2 or Cat 2B from 10 % (was 1 %); Skin Corrosion/Irritation Cat 2 or 3, STOT SE Cat 2 and STOT RE Cat 2 from 10 % (was 1 %); STOT SE Category 3 from 20 % (was 1 %); Skin Sensitization Cat 1 and Respiratory Sensitization Cat 1 from 1 % (was 0.1 %; Cat 1A stays 0.1 %); Acute Toxicity Cat 4 or 5 and Germ Cell Mutagenicity Category 2 from 1 % (was 0.1 %). Carcinogenicity, Reproductive Toxicity, Acute Toxicity Cat 1 to 3, Category 1 of Skin Corrosion, Serious Eye Damage, Mutagenicity and STOT, Aspiration Hazard and the aquatic classes keep the same cut-off.
   - Below its cut-off the class adds to the product's summation, as a ticked hazard of that category does: two ingredients with "Eye Irritation Cat 2A" at 6 % each still make the product Eye Irritation Category 2A (now by summation, with H319).
   - When the class no longer applies, its codes and pictograms go with it unless another class of the same determination carries them, and a determination with nothing left that applies contributes nothing, signal word included. "Flammable Liquids, Eye Irritation Cat 2A" at 5 % now gives nothing from that ingredient (was H319 and Warning).
   - Unchanged: a class name with no category ("Eye Irritation", "Skin Sensitization") keeps its class's lowest cut-off; a category the class does not have ("Eye Irritation Cat 3") is ignored; Section 2 lists the class as written; determinations with ticked hazards and raw-material trade-secret hazards.
   - The query in 12o lists the free-text determinations. Only those with "Cat" or "Category" after a class name can change.
   - One press of **Bump ALL** covers 12m to 12q together. If you already pressed it for 12m to 12p, press it once more.
   - Spot-check (only if the query lists one): a product that holds a CAS with "Eye Irritation Cat 2A" at under 10 %, and no other ingredient with an eye hazard, no longer shows H319.
13. **Live-DB test suites** on the server [3.8].
14. **Spot-check three sheets** (solvent ink, water-based, UV with acrylates) in EN and ES against the Section checklist [4.B].
15. **Resume**: tick "Auto bulk publish" again and run one bulk publish; work through the failures it reports (each one is a publish gate from step 4 or 6) [3.9].

## 1. Pre-flight (before deploying)

- [ ] `pigz` installed for a multi-core pre-update backup: `sudo apt install pigz` (`update.sh` falls back to gzip and warns if it is missing; the admin Backups page uses it too).
- [ ] No bulk publish is running: `pgrep -af 'publish-worker\.php' | wc -l` prints `0` (a running worker keeps executing the old code).
- [ ] Settings → CMS Sync Schedule: "Auto bulk publish" unticked and saved, so the hourly CMS sync (HH:07) cannot start a bulk publish halfway through section 3. It is turned back on in step 3.9.
- [ ] Count recorded of the raw materials migration 054 will reset (#18), and their list saved for step 3.1:

  ```bash
  sdsq 'SELECT COUNT(*) FROM raw_materials WHERE solubility IN ("Soluble in water", "Partially soluble in water")'
  sdsq 'SELECT id, internal_code, supplier_product_name, solubility FROM raw_materials WHERE solubility IN ("Soluble in water", "Partially soluble in water") ORDER BY internal_code' > ~/solubility-before-054.tsv
  ```

  Count: ________

## 2. Deploy

```bash
sudo -u www-data git -C /var/www/sds-system fetch && \
sudo -u www-data git -C /var/www/sds-system reset --hard origin/main && \
sudo bash /var/www/sds-system/update.sh
```

`update.sh` asks for the installation directory (Enter =
`/var/www/sds-system`), asks for the MySQL root password only if the
`config.php` credentials fail, and offers a database backup: answer **Y**.
Migration 054 rewrites raw-material data, and the pre-update dump in
`storage/backups/` is the only way back. `update.sh` applies 052–055 itself
through the `mysql` client and records them in `schema_migrations`; do
**not** also run `php migrations/migrate.php`.

Opcache: `update.sh` restarts Apache (its step 11), which empties opcache for
the web app (mod_php). CLI scripts and cron jobs start a fresh PHP process
each run and need nothing. If a page still behaves like the old code, run
`sudo systemctl restart apache2`.

- [ ] The `update.sh` migration step shows "Applying …" for each of `052_sds_audit_batch_a`, `053_product_families`, `054_physical_props_transport` and `055_regulatory_lists_overrides` that was not already applied, and no "Failed to apply" line. The loop carries on past a failed migration, so read the output.
- [ ] `sdsq 'SELECT version, applied_at FROM schema_migrations WHERE version >= "052" ORDER BY version'` lists all four.
- [ ] `update.sh` reports Apache restarted, and its post-update verification block shows no errors.

## 3. One-time steps (in this order)

### 3.1 Solubility re-check (#18, migration 054)

By decision, migration 054 set every "Soluble in water" / "Partially soluble
in water" raw material to "Negligible solubility in water" and bumped it.
Materials that really are water-soluble must be set back by hand, otherwise
water-based products print the wrong Section 9 solubility.

- [ ] `` sdsq 'SELECT `value` FROM settings WHERE `key` = "sds.migration.054.solubility_reset_count"' `` equals the pre-flight count.
- [ ] `sdsq 'SELECT COUNT(*) FROM raw_materials WHERE solubility IN ("Soluble in water", "Partially soluble in water")'` prints `0`.
- [ ] Shortlist printed by name. It only matches names, so also walk `~/solubility-before-054.tsv`:

  ```bash
  sdsq 'SELECT id, internal_code, supplier_product_name FROM raw_materials WHERE solubility = "Negligible solubility in water" AND CONCAT(internal_code, " ", supplier_product_name) REGEXP "WATER|GLYCOL|GLYCERIN|ALCOHOL|ETHANOL|METHANOL|PROPANOL|AMINE|AMMONI" ORDER BY internal_code'
  ```

- [ ] Every material that genuinely is soluble, confirmed against the supplier SDS Section 9, set back to "Soluble in water" (Raw Materials → Edit → Solubility → Save). Typical cases are water itself, glycols and water-miscible glycol ethers, lower alcohols, and neutralising amines / ammonia. The save bumps the material, so its products republish with the corrected solubility.

### 3.2 Element flags for Section 10 (#19)

**Preferred: the preview page.** CAS Determinations (`/determinations`) →
CAS Descriptions tab → **Seed element flags (preview)**
(`/determinations/element-flags`). The page runs the seed as a dry run
and lists every CAS whose flags would change: current → proposed N / S /
Hal, the basis (`formula …` or `names: {…}` = the keyword stems that
fired) and the number of raw materials carrying the CAS. Use the filter
box to review the keyword-based rows for false positives. Nothing is
written until you click **Apply seed**; the confirm dialog repeats the
counts. Afterwards the page reloads and shows "Changed: 0".

- Tick **Do not queue SDS-update rows** if the SDS Updates page would be
  flooded: the raw materials are still bumped, so bulk publish still picks
  the products up.
- Manually set rows (`element_flags_source = manual`, saved with the
  *Flags* button) are skipped and counted; "preview with them included"
  shows what **Also overwrite manually set flags (`--force`)** would do.

**Fallback: the command line** (same code, same rows and counts):

```bash
sudo -u www-data php /var/www/sds-system/scripts/seed-cas-element-flags.php > ~/element-flags-dryrun.txt   # dry run
sudo -u www-data php /var/www/sds-system/scripts/seed-cas-element-flags.php --confirm                      # apply
```

  The script itself writes no file: the `> ~/element-flags-dryrun.txt` redirect is done by your login shell (not www-data), so the file lands in the home directory of the account you SSH'd in as. In a dry run "RMs bumped" / "SDSs queued" are always 0; only "Changed" is meaningful.

- [ ] The preview page (or `tail -12 ~/element-flags-dryrun.txt`, which shows the "=== Summary ===" block and "DRY-RUN: no DB writes") has been reviewed: rows whose basis is a name keyword rather than a molecular formula have been checked for false positives.
- [ ] The Apply (or `--confirm`) run reports the same "Changed" count, plus non-zero "raw materials bumped" / "SDSs queued" (unless *Do not queue* / `--no-queue` was used).
- [ ] Reloading the preview page (or a second dry run) reports "Changed: 0".
- [ ] False positives corrected with the "Flags" button on CAS Determinations → CAS Descriptions. Those rows become `manual`, and later seed runs skip them unless *Also overwrite manually set flags* / `--force` is given.

### 3.2b RCRA metal flags for Section 13 (#12, migration 057)

CAS Determinations → CAS Descriptions tab → **Seed RCRA metal flags (preview)** (`/determinations/tc-metals`). Same workflow as 3.2.

The dry run lists every CAS whose RCRA metals (As, Ba, Cd, Cr, Pb, Hg, Se, Ag) would change. For each one it shows the basis: `formula …`, or `names: {…}` for the name patterns that fired, including Colour Index names such as "Pigment Yellow 34".

A flagged metal compound gets the D004–D011 code and TCLP limit of the element row in Section 13. Examples are lead chromate, cadmium pigments, chromium oxide, barium sulfate and barium lakes.

Expect barium sulfate and barium-lake pigments to add a conditional D005 line to every product that contains them. Review the name-based rows for false positives, for example "silver" used for an aluminium pigment. Then click **Apply seed**.

```bash
sudo -u www-data php /var/www/sds-system/scripts/seed-cas-tc-metals.php > ~/tc-metals-dryrun.txt   # dry run
sudo -u www-data php /var/www/sds-system/scripts/seed-cas-tc-metals.php --confirm                  # apply
```

- [ ] Preview reviewed; name-based rows checked for false positives.
- [ ] Apply reports the same "Changed" count; reloading the preview reports "Changed: 0".
- [ ] Wrong or missing metals corrected in the **RCRA metals** box on CAS Descriptions (those rows become `manual`; later seed runs skip them unless forced).
- [ ] Spot check: a sheet with a lead/chromium/barium pigment lists it in Section 13 with its D codes; a sheet with no metals ends "…no component has been identified as a toxicity characteristic constituent or a listed hazardous waste."

### 3.2c Acrylate flags for UV sheets (A12a, migration 060)

CAS Determinations → CAS Descriptions tab → **Seed acrylate flags (preview)** (`/determinations/acrylate-flags`). Same workflow as 3.2.

The dry run lists every CAS whose acrylate flag would be written: CAS on the old 14-entry list, and CAS with any name that looks like a reactive acrylate or methacrylate ("…acrylate", "(meth)acrylic acid"; acrylic polymers and resins never count). Rows with "Sheet text: yes" change the Section 4 acrylate names on UV sheets and bump their raw materials. Rows with "no" only record what the sheets already detect, and bump nothing.

```bash
sudo -u www-data php /var/www/sds-system/scripts/seed-cas-acrylate-flags.php > ~/acrylate-flags-dryrun.txt   # dry run
sudo -u www-data php /var/www/sds-system/scripts/seed-cas-acrylate-flags.php --confirm                      # apply
```

- [ ] Preview reviewed. Rows marked "check name" (on the old list, but no name looks like an acrylate) have their CAS description corrected on CAS Descriptions. Check 2223-82-7, 28961-43-5, 52408-84-1 and 55818-57-0 in particular: the old hard-coded labels for these four were wrong, and sheets print the registry description.
- [ ] Apply reports the same "Changed" count; reloading the preview reports "Changed: 0".
- [ ] "Legacy CAS not in registry" is empty, or those CAS have been added to the registry (the old list detects them for one more release only).
- [ ] False positives unticked in the **Acrylate** column on CAS Descriptions. Those rows become `manual`, and later seed runs skip them unless forced.
- [ ] Spot check: a UV sheet containing HDDA prints "…containing acrylate monomers/oligomers (1,6-Hexanediol Diacrylate (HDDA)): remove uncured product…" in Section 4 Skin.

### 3.3 TSCA inventory import (#29)

Download the non-confidential TSCA Inventory zip from
<https://www.epa.gov/tsca-inventory/how-access-tsca-inventory>.

**Preferred: the upload page.** Regulatory Data → TSCA Inventory (`/tsca`) →
"Import EPA TSCA inventory": choose the ZIP (or the extracted CSV), keep the
version label it fills in from the filename, click Upload. The preview shows
the detected columns, rows parsed, unique CAS, insert/update/prune counts and
the CAS in use whose status would change; nothing is written until you click
**Apply import**. Discard throws the upload away. The checks below apply to
the preview and the success message exactly as they do to the CLI output.

**Fallback: the command line.** Extract the CSV (e.g. `TSCAINV_022025.csv`)
and copy it to `/tmp` on the server, then:

```bash
sudo -u www-data php /var/www/sds-system/scripts/import-tsca-inventory.php /tmp/TSCAINV_022025.csv             # dry run
sudo -u www-data php /var/www/sds-system/scripts/import-tsca-inventory.php /tmp/TSCAINV_022025.csv --confirm   # apply
```

- [ ] Dry run prints the detected columns ("Columns: cas=…, name=…") and "Parsed n data rows → m unique CAS". Exit code 2 means the header row was not recognised; the script prints the headers it found.
- [ ] `--confirm` summary: "Inserted" ≈ unique CAS. On a first import "CAS in use changed", "RMs bumped" and "SDSs queued" are non-zero, because every listed component changes its Section 15 sentence.
- [ ] TSCA Inventory page (`/tsca`) shows the row count and the latest import.
- [ ] CAS Determinations → TSCA Review lists the components still unresolved (confidential-inventory substances, polymers, crossover CAS). Each one has an override ("Listed — on TSCA (crossover / confidential CAS)", "Exempt from the TSCA inventory" or "Not listed (verified absent)") with the required note.

### 3.4 Override cleanup (#36, #1, Q12)

Pass 1 deletes rows equal to today's automatic text. Pass 2 deletes blank rows, the retired Section 15 OSHA Status / TSCA Status rows (no longer editable) and rows holding OLD automatic text the pre-#36 editor saved. Migration 059 must be applied first.

```bash
sudo -u www-data php /var/www/sds-system/scripts/cleanup-default-overrides.php            # pass 1 dry run
sudo -u www-data php /var/www/sds-system/scripts/cleanup-default-overrides.php --apply    # pass 1 delete
sudo -u www-data php /var/www/sds-system/scripts/cleanup-legacy-overrides.php             # pass 2 dry run
sudo -u www-data php /var/www/sds-system/scripts/cleanup-legacy-overrides.php --apply     # pass 2 delete + queue republish
```

- [ ] Pass 1 dry run prints "Equal to automatic (delete): n". Any "Generation failed (kept)" groups are products that do not generate today; they have been noted.
- [ ] Pass 1 `--apply` prints "Deleted n row(s)." with the same n, and a second dry run reports "Equal to automatic (delete): 0". "Printed SDS changes" is normally 0; any products it reports are queued on SDS Updates or listed for resale republish.
- [ ] Pass 2 dry run prints counts per reason (blank, retired_field, legacy_flash_point, legacy_dot, legacy_text, legacy_composite) and "Saved after cutoff (kept)". The kept Section 9, 14 and 15 rows it lists have been reviewed with the owner. If #36 was deployed later than 2026-10-08 23:31, re-run with `--before="YYYY-MM-DD HH:MM:SS"` (the deploy time).
- [ ] Pass 2 `--apply` prints "Deleted n row(s). Queued m finished good(s)". The listed resale raw materials have been republished from the SDS Creation Readiness Check, and a second dry run reports 0 to delete.
- [ ] No retired rows remain: `sdsq 'SELECT COUNT(*) FROM text_overrides WHERE sds_version_id IS NULL AND section_number = 15 AND field_key IN ("osha_status", "tsca_status")'` prints 0.
- [ ] The remaining rows have been reviewed. The same stock sentence repeated across many products is the tell:

  ```bash
  sdsq 'SELECT section_number, field_key, language, COUNT(*) AS n, LEFT(override_text, 80) FROM text_overrides WHERE sds_version_id IS NULL GROUP BY section_number, field_key, language, override_text HAVING n >= 5 ORDER BY n DESC'
  ```

  Clear them in the SDS editor (`/sds/{fg}/edit?lang=xx`, or `/sds/resale/{rm}/edit?lang=xx` for resale items) with "Reset to automatic".

### 3.5 Product families (#3)

- [ ] Settings → Product Families (`/admin/product-families`) lists the families migration 053 seeded: the old `sds.product_families` list plus every family name already on a finished good, with those finished goods linked as manual picks.
- [ ] UV/LED flags reviewed. 053 ticked every family whose name contains "UV" or "LED" as a word. The flag gates the UV acrylate rule pack and the Section 10 UV condition.
- [ ] Per-language Recommended Use / Restrictions defaults filled in for each family. A blank ES/FR/DE value prints that language's standard translated sentence, never the EN family text (#62), so fill all four languages when the family needs specific wording.
- [ ] Membership rules added (code prefix, e.g. `VEC47` for UV raw materials; description contains; specific codes). Rules on raw materials propagate: a product inherits the family with the largest wt% share of its expanded formula.
- [ ] "Recompute now" shows the preview with a count of items that would change family. After Apply, the reassigned products with a published SDS appear on SDS Updates.
- [ ] Legacy manual picks (#61): Settings → Product Families shows "N product(s) still carry the manual family pick migration 053 copied…". Press **Reset legacy manual picks to Auto**. Afterwards this prints `0`:

  ```bash
  sdsq 'SELECT COUNT(*) FROM finished_goods fg JOIN fg_legacy_family_picks lp ON lp.finished_good_id = fg.id AND lp.family_id = fg.family_id WHERE fg.family_source = "manual"'
  ```
- [ ] UV share and inactive families (#61): run "Recompute now" once after this update. UV/LED families are now pooled (20 % + 20 % UV beats 30 % Solvent), and manual picks of an inactive family are released. Apply. The reassigned products appear on SDS Updates.
- [ ] Legacy Default Product Use (#48): Settings no longer shows "Default Product Use", and migration 059 cleared the copied values. This prints `0`:

  ```bash
  sdsq 'SELECT COUNT(*) FROM settings WHERE `key` IN ("sds.default_recommended_use", "sds.default_restrictions_on_use")'
  ```
  Products whose Section 1 text changed are on SDS Updates with the reason "legacy default product use cleared (audit #48)". Republish them there.

### 3.5b Regulatory lists: categories, PBT, TSCA, Prop 65 legacy entries (#26, #27, #46, #47, migration 058)

Migration 058 adds the SARA 313 / HAP compound categories (metal compounds by element, glycol ethers by member list), flags the 40 CFR 372.28 PBT chemicals, turns legacy name-only Prop 65 entries into explicit entries, and bumps every raw material whose Section 15 can change. The next bulk publish picks those raw materials up.

- [ ] `sdsq 'SELECT list_code, COUNT(*) FROM regulatory_categories GROUP BY list_code'` prints `hap 12` and `sara313 17`.
- [ ] `sdsq 'SELECT list_code, member_type, COUNT(*) FROM regulatory_category_members GROUP BY list_code, member_type'` prints `hap include 20`, `sara313 exclude 5`, `sara313 include 21`.
- [ ] `sdsq 'SELECT COUNT(*) FROM sara313_list WHERE is_pbt = 1'` returns about 63 when the list was loaded from the shipped seed (it was 33 before).
- [ ] `sdsq 'SELECT COUNT(*) FROM raw_materials WHERE is_prop65 = 1 AND TRIM(COALESCE(prop65_chemical_name, "")) <> "" AND (prop65_data IS NULL OR TRIM(prop65_data) IN ("", "[]", "null"))'` returns `0`.
- [ ] A product containing zinc oxide (or any metal-compound pigment except copper phthalocyanine blue/green and barium sulfate) has a row "Zinc compounds | 1314-13-2 | <band> | 1%" in the SARA 313 table (Chemical Name | CAS Number | Concentration | De Minimis Threshold) in the preview (?html=1) and the PDF.
- [ ] A product with a PBT chemical below 0.1 % (e.g. lead impurity) shows "PBT chemical; no de minimis exemption" in its De Minimis Threshold cell. Section 12 names the same PBT on its persistence line.
- [ ] TRI PFAS (2023 TRI rule: chemicals of special concern, no de minimis): `sdsq 'SELECT COUNT(*) FROM sara313_list WHERE is_special_concern = 1 AND is_pbt = 0'` returns about 202 on the shipped seed. Raw-material constituents that are TRI PFAS (each prints in the Section 15 SARA table at any concentration, with "Chemical of special concern (40 CFR 372.28); no de minimis exemption" in its De Minimis Threshold cell):

  ```bash
  sdsq 'SELECT rm.internal_code, c.cas_number, c.chemical_name FROM raw_material_constituents c JOIN raw_materials rm ON rm.id = c.raw_material_id JOIN sara313_list s ON s.cas_number = c.cas_number WHERE s.is_special_concern = 1 AND s.is_pbt = 0 ORDER BY rm.internal_code'
  ```
- [ ] Copper phthalocyanines substituted only with H / Cl / Br (PB 15, 15:1, 15:2, 15:3, PG 7, PG 36) never print as SARA 313 "Copper compounds"; a sulfonated copper phthalocyanine dye still does.
- [ ] The HAP table total reads as a band (e.g. "1 - 5%"), never as a two-decimal number.
- [ ] SDS Creation Readiness for a product that uses a raw material with no constituents shows "Constituent data incomplete (warning only)" naming that raw material, and its preview Warnings box carries the "Composition warning".
- [ ] A newly published version's snapshot holds no exact percentages: `sdsq 'SELECT id, (snapshot_json LIKE "%concentration_pct%") + (snapshot_json LIKE "%hazard_result%") + (snapshot_json LIKE "%total_hap_pct%") FROM sds_versions ORDER BY id DESC LIMIT 5'` prints 0 in the second column for every row published after the update.
- [ ] Categories and exclusions are data, not code. To carve a CAS out of a metal category: `INSERT INTO regulatory_category_members (list_code, category_code, cas_number, member_type, chemical_name, source_ref) VALUES ("sara313", "N740", "<cas>", "exclude", "<name>", "manual")`. Confirm the seeded glycol-ether members and category de minimis values with regulatory staff.

### 3.6 Private-label backfill review

- [ ] `/private-label` → each manufacturer: items whose notes read "Backfilled … migration 051" reviewed. One-off combinations are retired, and items that must not follow the base SDS are frozen (auto-republish off). Every base publish cascades a new version to the active, auto-republish items.

### 3.7 Private-label duplicate check

```bash
sudo -u www-data php /var/www/sds-system/scripts/check-pl-duplicates.php; echo "exit=$?"
```

- [ ] `exit=0` (no duplicate (item_id, language, version) groups) and zero rows with `item_id IS NULL`. The listed code mismatches (informational) have been reviewed and either republished individually or re-pointed on the item.

### 3.7b Hazard data clean-up (batch E #19-#22, #39)

Migration 056 normalised bare PubChem categories, corrected two carcinogen rows and bumped every raw material whose ingredient hazard text changes (PubChem-sourced CAS, IARC Group 3 listings, acetaldehyde / Disperse Blue 1, P281 in a determination or trade-secret entry), so the 3.9 bulk publish picks them up.

- [ ] Canonical columns refreshed: `sudo -u www-data php /var/www/sds-system/scripts/backfill-canonical-class-names.php --force; echo "exit=$?"` → `exit=0`, or `exit=2` with the unmapped class names listed (the engine still reads those rows at run time; add the aliases later).
- [ ] `sdsq 'SELECT COUNT(*) FROM hazard_classifications WHERE category REGEXP "^[0-9]+[A-Ca-c]?$"'` prints `0`.
- [ ] `sdsq 'SELECT cas_number, classification FROM carcinogen_list WHERE agency = "IARC" AND cas_number IN ("75-07-0", "2475-45-8")'` prints `Group 2B` for both.
- [ ] `` sdsq 'SELECT `value` FROM settings WHERE `key` = "sds.migration.056.t2a_bump_count"' `` recorded: ________
- [ ] Finished-good hazard overrides that still carry the withdrawn P281 (printed as P280 from now on, but not bumped): `sdsq 'SELECT id, product_code FROM finished_goods WHERE hazard_override_json LIKE "%P281%"'` — republish each listed product by hand, or re-save its override (it is stored as P280).

### 3.8 Live-DB test suites (server)

```bash
for t in HazardEngineGoldenTest HazardClassAliasesTest CarbonBlackProp65Test SubFgProp65PropagationTest BulkPublishCompletionLiveTest TscaOverrideLiveTest StotTargetOrgansLiveTest ReviewCountsLiveTest; do
  sudo -u www-data php /var/www/sds-system/tests/Services/$t.php > /tmp/$t.log 2>&1 \
    && echo "PASS $t" || echo "FAIL $t (see /tmp/$t.log)"
done
```

- [ ] All eight print PASS. HazardEngineGoldenTest creates and removes its own fixtures; BulkPublishCompletionLiveTest, TscaOverrideLiveTest, StotTargetOrgansLiveTest and ReviewCountsLiveTest work inside one transaction that they always roll back (TscaOverrideLiveTest prints SKIP until migration 066 has run). The two Prop 65 suites exit 0 with a SKIP line when the data they need is absent.
- [ ] Optional, on the server's PHP build: `tests/smoke_pdf.php` and every DB-free suite (including `TranslationCompletenessTest`) pass too:
  `for f in /var/www/sds-system/tests/smoke_pdf.php /var/www/sds-system/tests/Services/*Test.php; do sudo -u www-data php "$f" > /dev/null 2>&1 && echo "PASS $(basename $f)" || echo "FAIL $(basename $f)"; done`

### 3.8b Batch E — publish paths, clock and gates (#28, #54, #55, #58, #59, #68, #69)

- [ ] One clock (#59). Publish one FG by hand, then `sdsq 'SELECT published_at, effective_date FROM sds_versions ORDER BY id DESC LIMIT 1'`: published_at is UTC (≈ `date -u`) and effective_date is today's LOCAL date. The SDS page shows the local time. Rows written before this release were stored in local time and now display a few hours early; nothing to fix.
- [ ] Run "Bump ALL unblocked SDSs" once (Settings → Maintenance). Batch E changes most sheets anyway, and this clears any staleness the old mixed clocks hid.
- [ ] Private-label unique index (#54): `sdsq 'SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = "private_label_sds" AND INDEX_NAME = "uq_plsds_item_lang_ver"'` prints ≥ 1. If it prints 0, migration 059 found duplicate groups. Run 3.7, resolve them, then `sdsq 'ALTER TABLE private_label_sds ADD UNIQUE INDEX uq_plsds_item_lang_ver (item_id, language, version)'`.
- [ ] Missing-data threshold (#69): `` sdsq 'SELECT `value` FROM settings WHERE `key` = "sds.missing_threshold_pct"' `` is a number from 0.01 to 100. A stored blank or 0 is now read as the config default (1.0); re-save Settings to store a real value.
- [ ] Disclaimers (#69, migration 052): `` sdsq 'SELECT `key`, LEFT(`value`, 60) FROM settings WHERE `key` LIKE "sds.legal_disclaimer%"' ``. Since 052, ES/FR/DE sheets print the translation-file default unless `sds.legal_disclaimer.<lang>` is set. If the company's old single disclaimer was custom text, enter its ES/FR/DE translations in Settings. EN is a frozen copy of the old text (or of the default); blank it if it should follow future translation updates. A disclaimer or company change saved while a bulk job is running applies from the next job (workers cache settings).
- [ ] Manufacturer names (#55): `sdsq 'SELECT id FROM manufacturers WHERE TRIM(name) = ""'` prints nothing; give each listed id a name.
- [ ] Dead auto-send code gone (#69): `grep -c "function autoPublishReady\|function canAutoPublish\|function publishSds" /var/www/sds-system/src/Services/SDSAutoSendService.php` prints 0.

### 3.8c Findings batch (migrations 056–059)

Only for the release that fixes `docs/sds-data-sources-findings.md`. Several of its steps live in the sections above; this list ties them together so nothing is missed. Do it after 3.1–3.8b and before 3.9. The last step makes every product stale, so the single bulk publish in 3.9 picks everything up.

1. **Migrations.**
   - [ ] The `update.sh` migration step shows "Applying …" for each of the 056–059 files (`ls /var/www/sds-system/migrations/05[6-9]_*.sql`) that was not already applied, and no "Failed to apply" line.
   - [ ] `sdsq 'SELECT version, applied_at FROM schema_migrations WHERE version >= "056" ORDER BY version'` lists all four.
2. **Override cleanup, pass 2 (#36 follow-up, Q12).** Done in step 3.4 (`cleanup-legacy-overrides.php`, dry run then `--apply`). Pass 2 deletions change printed text, so it must run before the bump in item 6.
   - [ ] 3.4 pass 2 applied, and a second pass 2 dry run reports 0 to delete.
   - [ ] The 3.4 stock-sentence query (`... HAVING n >= 5`) no longer lists pre-update default wording.
3. **Carcinogen list correction (#21, #22).** In addition to the 3.7b IARC check:

   ```bash
   sdsq 'SELECT cas_number, agency, classification FROM carcinogen_list WHERE cas_number IN ("75-07-0", "2475-45-8") ORDER BY cas_number, agency'
   ```

   - [ ] Acetaldehyde (75-07-0) and Disperse Blue 1 (2475-45-8) show IARC "Group 2B" (and NTP "RAHC"); neither has an IARC "Group 1" row. If Group 1 still shows, the live table was loaded from the old seed and was not corrected. Report it before publishing.
   - [ ] A product with an IARC Group 3 ingredient (e.g. isopropanol 67-63-0 or methanol 67-56-1) prints no carcinogen line for it in Section 11.
4. **Non-hazardous constituent flag (removed, Q5).** The "Non-hazardous" checkbox is gone from the raw-material form and `raw_material_constituents.is_non_hazardous` is no longer read: Section 3 lists a constituent only by the hazard-class / OEL rules. The column stays in the database, unused.
   - [ ] Count of rows still carrying the old flag recorded (query in 4.E, "Raw material form: the constituent table has no Non-Haz column").
   - [ ] One product that used a flagged constituent spot-checked: Section 3 lists it only if it is hazardous or has an OEL.
5. **Legal disclaimer per language (migration 052, #34).** 052 copied the old single disclaimer, or the stock English text, into `sds.legal_disclaimer.en` only. ES / FR / DE were deliberately not seeded and print the translation-file disclaimer. A custom English disclaimer is therefore NOT what the other three languages say, and the seeded EN row no longer follows later changes to the stock EN text. The settings check is in 3.8b ("Disclaimers").
   - [ ] If `sds.legal_disclaimer.en` is custom text, Settings → legal disclaimer ES / FR / DE are filled with its translation (blank = the stock translated text).
   - [ ] Private-label manufacturers with their own disclaimer (Manufacturers → Edit) checked the same way.
6. **Expect a full republish.** This release changes derived text on nearly every sheet (weighted flash point and the Sections 2/5/7/10/13/14 that follow it, the Section 9 Appendix D lines, the Section 11 and 14 additions, the override cleanup) without editing every raw material. Bulk publish only picks up products whose raw materials changed since their last publish (`raw_materials.updated_at`).

   ```bash
   sdsq 'SELECT COUNT(*) AS total, SUM(updated_at >= "<deploy start, UTC, YYYY-MM-DD HH:MM:SS>") AS bumped FROM raw_materials'
   ```

   - [ ] `bumped` equals `total`. If it does not (the 3.8b "Bump ALL unblocked SDSs" was skipped, or ran before pass 2), press Settings → Maintenance → **Bump ALL unblocked SDSs** once now, after items 2–5 (it runs `UPDATE raw_materials SET updated_at = UTC_TIMESTAMP()`).
   - [ ] Bulk SDS Publish → "Total PDFs to Generate" ≈ (eligible products + aliases + private-label documents) × 4. Plan for a long 3.9 job; products stopped by a publish gate count as failed (section C).
7. **Gates that are new in this batch** — find the products they will stop before the 3.9 run.
   - [ ] Partial Section 14 overrides (#7): a UN-number or hazard-class override now needs UN number, shipping name, class and packing group in that language, otherwise the sheet is `override_incomplete` and publishing is blocked. This lists them (complete each in the SDS editor, or "Reset to automatic"):

     ```bash
     sdsq 'SELECT finished_goods.product_code, text_overrides.raw_material_id, text_overrides.language, GROUP_CONCAT(text_overrides.field_key ORDER BY text_overrides.field_key) FROM text_overrides LEFT JOIN finished_goods ON finished_goods.id = text_overrides.finished_good_id WHERE text_overrides.sds_version_id IS NULL AND text_overrides.section_number = 14 AND text_overrides.field_key IN ("un_number", "proper_shipping_name", "hazard_class", "packing_group") AND TRIM(text_overrides.override_text) <> "" GROUP BY text_overrides.finished_good_id, text_overrides.raw_material_id, text_overrides.language, finished_goods.product_code HAVING SUM(text_overrides.field_key IN ("un_number", "hazard_class")) > 0 AND COUNT(DISTINCT text_overrides.field_key) < 4'
     ```
   - [ ] Trade-secret Prop 65 conflicts (Q4): SDS Creation Readiness shows no red "trade-secret constituent is on the California Prop 65 list" alert. Each one names the raw material; correct its constituent data with the vendor (policy: vendor trade secrets are never Prop 65 chemicals). Those products cannot publish until it is fixed.
   - [ ] Transport "Not determined" (Q2/Q3): only the 3 + 8 + 6.1 precedence case and unsupported classes (gases, aerosols, flammable solids, pyrophoric / self-heating / water-reactive, oxidizers, organic peroxides, explosives) block now. A product that used to block for "no flash point" publishes as "Not regulated" unless another class applies.

### 3.8d Batch F — fixed-text review (owner approval 2026-10-12, migrations 060–062)

Items A1–A12 of the fixed-text review. Do this after 3.8c and before 3.9. Most of this batch is wording that lives in code (Sections 2, 4, 5, 6, 8, 9, 10, 13, 14, 15, 16), and code changes do not bump `raw_materials.updated_at`, so item 8 is required.

1. **Migrations.**
   - [ ] `update.sh` shows "Applying …" for `060_fixed_text_track2`, `061_sds_text_batch_t3` and `062_sds_fixed_text_t4`, with no "Failed to apply" line. 062 prints `powder_solid_raws_not_assessed` and a count. Count: ________
   - [ ] `sdsq 'SELECT version FROM schema_migrations WHERE version >= "060" ORDER BY version'` lists all three.
   - [ ] `` sdsq 'SELECT `value` FROM settings WHERE `key` = "sds.water_based_threshold_pct"' `` prints `20` (Settings → Water-Based Threshold (%); 1–100).
   - All three are DDL plus one settings seed. Nothing is bumped and sheets print as before until the steps below.
2. **Acrylate flags (A12a).** Run 3.2c: preview, then Apply (or the CLI dry run, then `--confirm`).
   - [ ] Done, and the four CAS with wrong old labels (2223-82-7, 28961-43-5, 52408-84-1, 55818-57-0) have correct registry descriptions.
   - [ ] 42978-66-5: the registry description is checked by hand. The fresh-install seed CSV may label it DPGDA, and because the name still looks like an acrylate, the preview will not flag it.
3. **Product-family SDS profiles (A11).** Product Families → Edit → **SDS profile** for each active family: storage temperature min/max (°C, both or neither), Water-based (auto / yes / no), Default physical state (e.g. offset and UV paste inks = Paste), typical pH min/max (water-based families only).
   - [ ] Every active family reviewed: `sdsq 'SELECT name, storage_temp_min_c, storage_temp_max_c, water_based, default_physical_state, ph_min, ph_max FROM product_families WHERE is_active = 1 ORDER BY name'`.
   - [ ] Each save that changes the profile reports raw materials bumped / SDSs queued (same as a default-text edit).
   - [ ] Water-based families: leave "auto" unless the water rule (water CAS 7732-18-5 ≥ the threshold % of the formula) gets a family wrong. Only the "Protect from freezing" sentences (Section 7, Section 10) depend on it.
   - [ ] Preview one member per family: a family default state that differs from the largest raw shows the preview note "Physical state: this product has no Physical State of its own, so the sheet uses its product family default …". Set Physical State on the product where the family default is wrong for it.
4. **STOT target organs (A12b).** CAS Determinations → **STOT Target Organs** tab lists every CAS behind H370–H373. Fill organs and route from the vendor SDS or the EU CLP Annex VI entry (e.g. crystalline silica 14808-60-7: lungs, inhalation). When the vendor SDS names no organs and none can be found, tick **Not specified** for that exposure type (migration 067): the generic statement prints and the substance no longer counts as needing organs.
   - [ ] Every listed CAS reviewed. A blank row keeps today's generic statement. When only some of the CAS behind a product's code have organs, the sheet stays generic and the preview shows a warning.
   - [ ] Spot check: a product with H372 from that CAS prints "Causes damage to organs (lungs) through prolonged or repeated exposure by inhalation." in Section 2, and Section 11 names the organs.
5. **Combustible dust (A12c).** Raw Materials → Edit → **Combustible Dust** (Not assessed / Yes / No) from the vendor SDS Section 2, for every Powder/Solid raw:
   `sdsq 'SELECT internal_code, supplier_product_name, physical_state FROM raw_materials WHERE combustible_dust = "not_assessed" AND LOWER(TRIM(COALESCE(physical_state, ""))) IN ("powder", "solid") ORDER BY internal_code'`
   - [ ] List worked through. Yes bumps the raw material. Not assessed ↔ No does not.
   - [ ] A Powder/Solid product containing a Yes raw prints the "Combustible Dust: May form combustible dust concentrations in air." line in Section 2 (signal word at least Warning), plus the dust fragments in Sections 5 and 7. Products with unassessed powder raws only get a preview / SDS Creation Readiness warning; publishing is never blocked.
6. **Section 9 flash point edits (A10).** The automatic flash point now prints rounded with "(calculated)". A kept Section 9 Flash Point edit is treated as a measured value and prints exactly as typed, without the marker.
   `sdsq 'SELECT COALESCE(finished_goods.product_code, CONCAT("RM ", text_overrides.raw_material_id)), text_overrides.language, text_overrides.override_text FROM text_overrides LEFT JOIN finished_goods ON finished_goods.id = text_overrides.finished_good_id WHERE text_overrides.sds_version_id IS NULL AND text_overrides.section_number = 9 AND text_overrides.field_key = "flash_point" AND TRIM(text_overrides.override_text) <> ""'`
   - [ ] Each row is a genuinely measured value. Otherwise "Reset to automatic" in the SDS editor.
7. **Translation review (not a release blocker).** The new ES / FR / DE sentences are house translations unless they come from the GHS phrase source. Send them for native-speaker review: Section 5 combustion products, Section 6 / 2 French H410–H412 ("… entraîne des effets néfastes à long terme"), Section 8 skin notation and no-limits ventilation, Section 13 packaging and cure residue, the Section 14 special-precaution fragments, the Section 15 Prop 65 clauses, the UV polymerization sentences (Sections 2 and 10), the family-profile sentences (Sections 7, 9 and 10), STOT organ and route words, and the combustible-dust sentences.
8. **Bump ALL.** After items 2–7, press Settings → Maintenance → **Bump ALL unblocked SDSs** once, so the bulk publish in 3.9 regenerates every sheet with the Batch F wording.
   - [ ] Pressed after items 2–7. The 3.8c item 6 query shows `bumped` = `total` for a timestamp taken just before pressing it.
9. **Live-DB suites.** Re-run 3.8. `HazardEngineGoldenTest` may report the two new result keys (`stot_details`, `stot_incomplete`). If that is the only difference, refresh its expected output; anything else is a regression.
10. **Spot checks (EN + one other language, PDF and `?html=1` preview).**
    - [ ] UV ink: Section 2 Other hazards "Uncured product may polymerize …"; the Section 2 and Section 8 glove and eyewear lines are the UV sentences alone (no nitrile-vs-butyl or glasses-then-goggles pair); Section 4 Notes "If exposed or concerned: Get medical advice/attention." when H340–H373 apply; Section 7 lists "peroxides and free-radical initiators" and, with a family storage range, "Store between X and Y °C (A–B °F)."; Section 10 "Hazardous polymerization may occur …" plus the inhibitor sentence only when acrylates are present; Section 13 "Small amounts of non-hazardous residue may be cured before disposal where permitted." (clean RCRA, complete composition only); Section 14 "UV/EB-curable product: protect from heat and direct sunlight …".
    - [ ] Water-based ink: Section 7 "Protect from freezing."; Section 10 conditions include freezing and "temperatures above Y °C"; Section 9 pH "8.0 – 9.5 (typical)" when the family has one.
    - [ ] Solvent ink: Section 5 "Combustion may produce carbon monoxide, carbon dioxide, [nitrogen oxides / sulfur oxides / hydrogen halides,] and other toxic gases." names the same elements as Section 10; Section 5 and Section 9 print the identical "NN °C (NNN °F) (calculated)" flash point; Section 14 adds the Class 3 (and marine pollutant) fragments.
    - [ ] Every sheet: Section 13 "Contaminated Packaging" line; Section 6 aquatic sentence word-for-word equal to the Section 2 H400–H413 statement; Section 8 skin-notation line names the components whose limit Notes carry "Skin" (trade secrets by description); a product with no exposure-limit rows starts Engineering Controls with a sentence that does not mention exposure limits; Section 15 Prop 65 reads "… which is known …" / "… which are known …" by count, cancer clause first; Section 16 defines SDS/HDS/FDS, ASTM, ISEA and PBT where they appear.

### 3.8e Resale items imported from CMS (2026-10-13, migrations 063–064)

The CMS sync now creates a raw material for every item in the CMS **Resale** GL group, not only the ones a recipe uses, so product family rules can place them (e.g. every `CTA…` code in its family) and they can get a resale SDS. Pack sizes of one resale product share one raw material (the pack code CMS aliases point at), and a recipe that uses another pack size of it maps to that raw material too. Expect about 206 new raw materials on the first sync: 229 Resale codes, of which about 23 are extra pack sizes (the sync log reports them as "resale pack size(s) share an existing raw material"). Non-chemicals among them are marked **No SDS required** (migration 064) rather than deleted. Do this after 3.8d and before 3.9.

**Deploy note.** This release needs `update.sh` (section 2), not the code-only deploy in `docs/operations.md`: migration 064 adds `raw_materials.sds_not_required`, and the raw-material edit page and the SDS Creation Readiness resale search read that column directly, so they fail with "Unknown column" until 064 is applied. The hourly CMS sync, bulk publish and auto-send check for the column first, so a sync that runs between the code update and the migration step still completes.

1. **Migrations.**
   - [ ] `update.sh` shows "Applying …" for `063_cms_rm_import_exclusions` and `064_rm_sds_not_required`, with no "Failed to apply" line.
   - [ ] `sdsq 'SELECT version FROM schema_migrations WHERE version >= "063" ORDER BY version'` lists both.
   - [ ] `sdsq 'SELECT COUNT(*) FROM cms_rm_import_exclusions'` prints `0`.
   - [ ] `sdsq 'SELECT COUNT(*) FROM raw_materials WHERE sds_not_required = 1'` prints `0`. 064 only adds the column: it flags nothing and bumps nothing.
2. **First sync.** CMS Import → Preview lists them under "New Raw Materials (from the CMS Raw Material and Resale GL groups)". Run the import, or wait for the hourly sync; its log line reads "RM (GL group): N new from CMS GL groups (… Resale)".
   - [ ] New raw materials: ________
   - [ ] Families: `sdsq 'SELECT rm.internal_code, COALESCE(pf.name, "(no family)"), COALESCE(rm.family_source, "-") FROM raw_materials rm LEFT JOIN product_families pf ON pf.id = rm.family_id WHERE rm.internal_code LIKE "CTA%" ORDER BY rm.internal_code'` lists every CTA code in its family.
3. **Flag the non-chemicals.** The Resale group also holds items that never get an SDS: 5562 / 5563 (pails and lids), AL30005K, PINK PLASTIC INK KNIFE, GFI 4945, the Pantone guides (GG…, GP…, PAGPS207), IR DETECTOR, IR LASER PEN, WEDGEL and MISC. Mark them **No SDS required** instead of deleting them. Every imported item starts as needing an SDS; the sync never sets this flag, so it is only ever set by hand (owner decision 2026-10-13), and a non-chemical CMS adds later arrives unflagged until someone marks it. List the candidates that are not flagged yet:

   ```bash
   sdsq 'SELECT id, internal_code, supplier_product_name FROM raw_materials WHERE sds_not_required = 0 AND (SUBSTRING_INDEX(internal_code, "-", 1) IN ("5562", "5563", "AL30005K", "PINK PLASTIC INK KNIFE", "GFI 4945", "PAGPS207", "IR DETECTOR", "IR LASER PEN", "WEDGEL", "MISC") OR internal_code LIKE "GG%" OR internal_code LIKE "GP%") ORDER BY internal_code'
   ```

   Read each description first: `GG%` and `GP%` are prefixes, and a real chemical could share one. Then flag them on **Raw Materials**: filter "Needs an SDS", search for the code, tick the rows and press **Mark No SDS required**. One at a time, use the **SDS requirement** card at the top of Raw Materials → Edit (tick, optional note such as "5-gallon pail", **Save SDS requirement**). The bulk-publish blocked list, CMS Import → Incomplete (Needs Details, In Inventory) and Stale RM SDS also have a **Not a chemical** button for items found later.

   Permission: only admins can flag until a group is given **Raw Materials: mark "No SDS required" (non-chemicals)** = Full Access (Admin → Groups → Edit). Other users see the card read-only and no buttons.

   A flagged item stays in the system and is ignored by: resale SDS, alias SDS (for every alias that resolves to it) and GHS labels (manual preview, edit and publish refuse with one message; the label picker leaves it out); bulk publish (not a candidate, so neither eligible nor listed as blocked); auto-send and the SDS send queue (shipments are skipped, not queued, and pending queue rows are dismissed with "Dismissed: no SDS required. Was: …"); the shipped-SDS ZIP (no PDF and no `_MISSING_ITEMS.csv` row); the HAP/VOC and Prop 65 reports and the Ross report's direct consumption; and the Needs Details, In Inventory, Trade Secret, Stale RM SDS, CAS Determinations and TSCA Review worklists. Lookup and Product Aliases show a "No SDS required" badge. Flagging is a metadata write: it bumps nothing, and resale sheets published earlier stay on file as history but are not sent. Formulas are unchanged: if a current formula uses a flagged item, its data still feeds that finished good's SDS (and the Ross formula expansion), it stays on the formula-related worklists (badged where the list shows badges), it still needs a normal data review before it stops blocking that finished good (flagging is not a review), and CMS Import → Incomplete lists it under "used in a current formula". Aliases, labels and shipments of a base follow its first raw material (lowest id); the edit card says so when you open a later pack sibling.

   Deleting (admin, Danger Zone) stays for codes that should not exist at all. A delete sticks: the sync does not recreate the code (or, for a resale product, any of its other pack sizes) unless a formula uses it, and creating it again by hand lifts that. A non-chemical deleted before this release can be brought back as flagged: create it by hand with **No SDS required** ticked on the create form.
   - [ ] The candidate query above prints nothing, or only codes you checked are real chemicals.
   - [ ] `sdsq 'SELECT internal_code, supplier_product_name FROM raw_materials WHERE sds_not_required = 1 ORDER BY internal_code'` lists every non-chemical. Count: ________
   - [ ] `sdsq 'SELECT item_code, reason FROM cms_rm_import_exclusions ORDER BY item_code'` lists only codes that should not exist.
   - [ ] CMS Import → Incomplete shows no "marked No SDS required are used in a current formula" warning, or each item it lists really belongs in that formula.
   - [ ] `sudo -u www-data php /var/www/sds-system/scripts/test-resale-pipeline.php` passes. Its "Flagged non-chemical" section checks that a flagged item is refused by the resale gate and is neither eligible nor blocked in bulk publish.
4. **Enter data for the resale items you sell.** A new resale raw material is empty and unreviewed. Until it is reviewed AND has its composition (or a first resale SDS published by hand), the automatic paths refuse it: bulk publish counts it as blocked, the shipped-SDS ZIP lists its aliases in `_MISSING_ITEMS.csv` with the reason, and GHS Labels shows an error instead of printing a label with no hazards. Enter the constituents from the vendor SDS (Raw Materials → Edit), then publish from SDS Creation Readiness Check (`/sds-review?rm_id=…`). A reviewed item that really has no hazardous ingredients can be published there by hand once; after that, bulk publish keeps it current. Items flagged No SDS required in step 3 are left out of all of this.
   - [ ] Resale items shipped in the last year have data and a published sheet (items flagged No SDS required excepted).
5. **Existing resale raw materials.** The same rule now applies to resale raw materials that were already in the system. These reviewed-but-empty ones have never been published and are now blocked (flagged items are left out):
   `sdsq 'SELECT rm.internal_code FROM raw_materials rm WHERE rm.sds_not_required = 0 AND (rm.hazardous_no_cas IS NULL OR rm.hazardous_no_cas = 0) AND NOT EXISTS (SELECT 1 FROM raw_material_constituents c WHERE c.raw_material_id = rm.id) AND NOT EXISTS (SELECT 1 FROM sds_versions sv WHERE sv.raw_material_id = rm.id AND sv.alias_id IS NULL AND sv.finished_good_id IS NULL AND sv.status = "published" AND sv.is_deleted = 0) AND EXISTS (SELECT 1 FROM aliases a WHERE a.internal_code_base = SUBSTRING_INDEX(rm.internal_code, "-", 1)) ORDER BY rm.internal_code'`
   - [ ] Each one has constituents entered, or was published by hand as non-hazardous.

   Older bulk runs only checked "reviewed", so some empty resale raw materials may already carry an automatic "Not a hazardous substance or mixture" sheet. Only sheets published by hand now count, so these are blocked as well (flagged items are left out: their old sheets stay as history and are never sent):
   `sdsq 'SELECT rm.internal_code FROM raw_materials rm WHERE rm.sds_not_required = 0 AND (rm.hazardous_no_cas IS NULL OR rm.hazardous_no_cas = 0) AND NOT EXISTS (SELECT 1 FROM raw_material_constituents c WHERE c.raw_material_id = rm.id) AND EXISTS (SELECT 1 FROM sds_versions sv WHERE sv.raw_material_id = rm.id AND sv.alias_id IS NULL AND sv.finished_good_id IS NULL AND sv.status = "published" AND sv.is_deleted = 0) AND NOT EXISTS (SELECT 1 FROM sds_versions sv WHERE sv.raw_material_id = rm.id AND sv.alias_id IS NULL AND sv.finished_good_id IS NULL AND sv.status = "published" AND sv.is_deleted = 0 AND COALESCE(sv.change_summary, "") <> "Bulk publish (resale)") ORDER BY rm.internal_code'`
   - [ ] Each one has constituents entered, or was confirmed non-hazardous by publishing it by hand once. Its existing sheets stay published until then; retire wrong ones on Admin → SDS Versions, which now lists resale and resale-alias sheets.

### 3.8f Tables, label layout and the cell-height fix (2026-10-19, code only)

No migration. Code changes do not mark sheets out of date, so this needs a full republish.

1. **Bump ALL.** Settings → Maintenance → **Bump ALL unblocked SDSs**, once. Run the bulk publish early in the day so it ends before the 06:00–07:00 UTC Ubuntu update window (an Apache restart there kills a run started from the web page).
2. **Spot-check, PDF and `?html=1`, EN and one other language:**
   - [ ] Section 2: "Signal Word: Danger" (or Warning) in the same font, size and black as the other fields (2026-10-20: no longer large, red or orange).
   - [ ] Section 9: long labels ("Upper/Lower Flammability or Explosive Limits", "Initial Boiling Point and Boiling Range") keep the value on the same line; a long value wraps under itself, never back at the left margin.
   - [ ] Section 11: Carcinogenicity table (IARC / NTP / OSHA columns) for a product with a listed carcinogen; Component Toxicological Data table with every exposure limit line; "*" footnote for titanium dioxide / carbon black (inhalable dust); an operator Carcinogenicity edit still prints as text.
   - [ ] Section 15: SARA 313 table with the De Minimis Threshold column.
   - [ ] Sections 3, 8 and 12: a long chemical name prints in full (before this release the last wrapped line could be missing), and a table that crosses a page repeats its header with no overprinted row.

### 3.8g Housekeeping and scheduled backups (2026-10-19, code only)

`cron/housekeeping.php` and `cron/scheduled_backup.php` used the database without starting the app, so every run stopped with "Database has not been initialised". Housekeeping has never cleaned anything, and no scheduled backup has ever been made. From this release both work. What housekeeping now deletes each night:

- Routine audit rows older than the retention: bulk publish rows, SDS and private-label downloads, logins and logouts. The retention is the longer of "Audit Log Retention (days)" on Settings → Maintenance and `cron.log_retention_days` in `config/config.php` (365), so the page can only make it longer; the purge is skipped below 90 days. Review records (a raw material counts as reviewed only through its audit rows), determinations, hazard and regulatory-list edits, permissions and settings history are never purged. Nothing is old enough until about February 2027.
- Dataset refresh log rows beyond the newest 100.
- Files in `storage/temp` older than a day (e.g. `classify-diff` reports: copy any you want to keep). If `paths.temp` in `config/config.php` points anywhere else, the sweep is skipped and the log says so.
- Bulk SDS Export files older than 2 hours. Only the export's own files: SDS Archive ZIPs (`sds-archive-*.zip`) stay until deleted on Admin → SDS Archive, and a running bulk publish's files are never touched. Half-written ZIPs left by a killed export or archive build also go. Until this release, starting a bulk export deleted every file in `storage/exports` older than 2 hours, archive ZIPs included.
- Files left by killed bulk publish runs (such as job 2235) after 3 days; empty worker logs after 3 days, all worker logs after 30. Never while a bulk publish is running.

1. - [ ] **SDS Archive ZIPs** still on the server (any made more than 2 hours before a bulk export was started have already gone):
   `ls -la /var/www/sds-system/storage/exports/sds-archive-*.zip`
2. - [ ] **Dry run** — lists what each step would delete, deletes nothing; it should end with "Housekeeping complete.":
   `cd /var/www/sds-system && sudo -u www-data php cron/housekeeping.php --dry-run`
3. - [ ] **Cron line** — `sudo crontab -u www-data -l | grep housekeeping`. If nothing prints, the next `sudo bash update.sh` adds it (step 11c), or add it now (one `sudo`, so the existing lines are kept):
   `sudo sh -c '( crontab -u www-data -l 2>/dev/null; echo "0 4 * * * cd /var/www/sds-system && /usr/bin/php cron/housekeeping.php >> storage/logs/cron-housekeeping.log 2>&1" ) | crontab -u www-data -'`
   Then `sudo crontab -u www-data -l | grep -c 'cms-sync\|housekeeping'` should print 2 (and, from 3.8k, `grep -c daily-notifications` prints 1).
4. - [ ] **Next morning** — `sudo tail -n 20 /var/www/sds-system/storage/logs/cron-housekeeping.log` ends with "Housekeeping complete." ("finished with errors" names the failed step.)
5. - [ ] **Scheduled backups** — only if "Enable Scheduled Backups" is ticked on Admin → Backups. Check the hourly line exists: `sudo crontab -u www-data -l | grep scheduled_backup` (the page shows the line to add; neither the installers nor `update.sh` add it). The first scheduled backup is made in the hour after the scheduled time, so check free space for a full backup first: `df -h /tmp /var/www/sds-system`. A :30 schedule now runs once, not twice, schedules from 23:31 to 23:59 now run (just after midnight), the daylight-saving days make exactly one backup, and a second run never starts while a backup is still being made.

### 3.8h Bulk publish language order (2026-10-19, migration 065)

Deploy with `update.sh`: migration 065 adds `bulk_publish_jobs.language_progress`, where the runner records each language pass for the queue page (until it has run, the runner simply skips recording). No setting. Every bulk publish (Start button, the run after Bump ALL, the hourly CMS-sync run) publishes English first, then Spanish, German and French. Each worker keeps a product's items together and does all its English sheets before its Spanish ones, so English is out well before the run ends (the English pass is a bit longer than a quarter of the run: it also computes each product's data and publishes the private-label documents). If a run is stopped or killed part-way, the next run (the hourly CMS sync, or Publish All on the Bulk SDS Publish page) publishes just the languages each product is missing, at the same version. Until then the customer auto-send holds shipment lines for those products whose customers use one of the missing languages ("Waiting for languages" in the log), at most 24 hours. A product is up to date only from its current version's first sheet, so a raw material changed while a run was writing a product's other languages still gets that product a full new version.

1. - [ ] **Bulk SDS Publish page** — "Languages (publish order)" shows EN, ES, DE, FR. On the first visit after deploying, "Products missing languages of their current version" may show a one-time count: products an earlier run left with only some languages (for example job 2235, killed at 06:34 UTC). The next run completes them.
2. - [ ] **First run** — the Bulk Publish Queue's **Languages** column shows "✓ English done" with the time, well before the job ends, then Spanish, German and French (the Bulk SDS Publish page's progress line also says "English done."). The log has the same: `grep -E 'Publish order|pass complete|Missing languages' /var/www/sds-system/storage/logs/cms-sync.log | tail -n 8` shows `Publish order: EN, ES, DE, FR` and an "English pass complete after …" line.
3. - [ ] **Spot-check** — while a full run is on its Spanish pass, open a product it has already done: its English sheet is the new version, the other languages follow later in the run. After the run every language shows the same version.

### 3.8i TSCA overrides (2026-10-21, migration 066)

Deploy with `update.sh`: migration 066 adds `raw_materials.tsca_status`, `tsca_note`, `tsca_updated_by` and `tsca_updated_at`. Rule (2026-10-21): Section 15 checks only the CAS numbers that are provided. A component without a CAS is assumed listed: a raw material that is wholly a trade secret, a trade-secret constituent without a CAS, a constituent with a blank or non-CAS value ("Proprietary"), a raw material with no constituents, and whatever share the constituents leave undisclosed when they add up to less than 100%. So the sentence reads "not verified" only for a provided CAS that is not on the inventory and has no override, and "not listed" for one marked Not listed. CAS numbers are compared the same way everywhere, however they were typed (hidden characters, typographic dashes, internal spaces, zero padding).

1. - [ ] **CAS Determinations > TSCA Review** lists the provided constituent CAS numbers that are not on the inventory and have no override, on a sheet Bulk SDS Publish is cleared to publish: a product it does not skip (fresh ones included), with that product's alias and private-label sheets, or a resale item it does not block. CAS numbers only on other sheets wait: a collapsed line, "Not listed yet: N raw materials with a CAS not on the inventory, only on sheets Bulk SDS Publish is not cleared to publish", names their raw materials.
2. - [ ] For each CAS: set **Listed** (crossover / confidential-inventory CAS), **Exempt** (e.g. polymer exemption) or **Not listed** (verified absent) with a note. To save several at once, tick them (changing a row's status or note ticks it) and use **Save selected** in the bar at the bottom of the tab; the bar can also apply one status and note to every ticked row shown. Saving bumps the raw materials carrying the CAS and queues their products on SDS Updates.
3. - [ ] When the supplier's SDS certifies that every component of a raw material is listed on or exempt from TSCA, a raw-material override (raw material edit page, card "TSCA inventory status": Listed / Exempt with that basis as the note) covers its CAS numbers that are not on the inventory; a CAS marked Not listed still wins. The overrides in effect are listed at the bottom of the TSCA Review tab.
4. - [ ] **Bump ALL.** Press Settings → Maintenance → **Bump ALL unblocked SDSs** once and run Bulk SDS Publish (early in the day, see 3.8f): the rule change alone bumps nothing, so neither bulk publish nor SDS Updates would republish a sheet that said "not verified" only because of a component without a CAS.
5. - [ ] Open the **published** PDF (not only the preview, which always regenerates) of one product that showed "not verified": Section 15 reads "All components of this product are listed on or exempt from the TSCA inventory." If it still says not verified, the preview's Warnings box names the CAS numbers left (a value that is not a CAS number, such as "13463677", is listed on the TSCA Review to be corrected on the raw material).

### 3.8j Email attachment names and the send queue's languages (2026-12-14, migration 068)

Deploy with `update.sh`: migration 068 widens `sds_send_log.language` to 50 characters. It holds every language attached to the email as a comma list, and at 5 characters a customer with three or four SDS languages made the log write fail after the email had gone out, so the order was queued as failed and emailed again. Owner's naming (2026-12-14): email attachments and Shipped SDS ZIP entries carry no "SDS", but the sheet's own version and the language tag, like the stored file. Emails cut the pack extension: R1055-84 attaches `R1055_v3.pdf` and `R1055_v3_ESP.pdf` (`_FRA`, `_DEU`; nothing for English). The ZIP keeps each pack variant's code: `R1055-84_v3_ESP.pdf`. The SDS send queue now sends every one of the customer's languages, as shipment emails do (it used to send English only), and its message names any language that had no published sheet. Every SDS email now checks two things first (owner, 2026-12-14). This covers shipment emails, the cron's retry of queued items, the customer catch-up, Customers → send for selected orders, and the queue's Send and Send all.
- **A bulk publish is running:** nothing is sent. The queue and send for selected orders ask you to send after the run. The catch-up queues its lines with "Waiting: …" for the next auto-send. The hourly auto-send waits while another runner is active ("Auto-send deferred: …" in cms-sync.log), and only one auto-send runs at a time. A runner started from Bulk SDS Publish emails only after its last queued job, not between jobs.
- **Bulk publish cannot publish the product** (inactive, no current formula, a raw material not reviewed, or a finished-good component not published; a code with no formula that is a resale raw material is judged as resale): the send is held. When a send is due, the shipment line is queued with a Reason starting "Held:", or a queued row keeps that Reason, and users with "SDS Not Sent Notification" ticked get an email saying why (3.8k). It goes out on the hourly retry once bulk publish can publish the product. OSHA-mode customers get one email for all the held shipments of an item, from the hourly retry or the queue's Send all. Send for selected orders does not queue a held item: the message names it and the reason, so send it again later.

Versions are not compared, because a run cancelled earlier can leave one language on an older version. Downloads from the SDS page and Lookup are unchanged (`SDS_R1055_v3.pdf`).

1. - [ ] `sdsq 'SHOW COLUMNS FROM sds_send_log LIKE "language"'` shows `varchar(50)`.
2. - [ ] **Send queue**: send one queued item for a customer with English and Spanish. The email has `R1055_v3.pdf` and `R1055_v3_ESP.pdf` (the item's own code and versions), the success message lists `EN, ES`, and the customer's send history (Customers → Edit) shows `EN,ES`.
3. - [ ] **Shipment email**: the next auto-send (or Customers → Edit → send for selected orders) names its attachments the same way.
4. - [ ] **Reports → Shipped SDS ZIP**: the entries are `{item}_v{n}.pdf` / `{item}_v{n}_ESP.pdf`.
5. - [ ] **Holds**: while a bulk publish runs, Send on the queue and send for selected orders refuse with "A bulk publish is running…". A shipment of a product blocked on Bulk SDS Publish (an unreviewed raw material) is not emailed: it appears on the SDS Send Queue with a Reason starting "Held: bulk publish cannot publish …", and goes out on the hourly retry once the raw material is reviewed and the product published.

### 3.8k Notification emails (2026-12-14, migration 069)

Deploy with `update.sh`: migration 069 adds two ticks to Admin → Users → Edit, remembers which queue reasons have been emailed, and keeps the latest bulk publish failure per sheet (Section 14, missing hazard data, ...). `update.sh` also adds an hourly crontab line for `cron/daily-notifications.php` (at :15). The Users pages, the email and the 2am job check for the new columns, so nothing fails in the minutes before the migration runs.
- **SDS Not Sent Notification**: an email whenever a shipped item's SDS could not be sent automatically: the product cannot be published (bulk publish cannot publish it, it has no published SDS, or an alias sheet failed a publish rule), the item matches no product, the customer email failed, or the PDF is missing on the server. A table of the shipments, the customers and why, in specific terms: "RM1234 (Resin A) is missing information: no one has reviewed it…", "A CAS determination is pending for CAS# 123-45-6 (2.5% of the product), which is contained in RM1234…", "Component R3000 has no published SDS and cannot be published: it is inactive." Sent by the hourly auto-send, after the retry, one email per user (a dead mailbox does not make it repeat). Each shipment is reported once, and again only when its reason changes: the queue reason, or the email would name a new raw material, CAS, component or rule (one being fixed is not news). Rows already on the queue at deploy count as reported. A shipment whose customer is inactive, has no regulatory email or a later "send from" date is reported as skipped by the retry. A resale item is reported with its resale block, or, when bulk publish never publishes it (no alias points at it and it has no resale SDS yet), with "publish its first resale SDS" (3.8l). It replaces the old "N shipment(s) need SDS attention" count email; users who had its hidden flag (`users.is_regulatory`) get this tick.
- **Missing information notification**: a daily email at 2am America/Chicago (the first hourly run at or after 2am, whatever the server's time zone, DST included; caught up until 8am after a blackout window or an outage). Raw materials in current formulas missing information (what stops a product from being published, with the products held), products held by a component, resale items blocked, and, for users who can open CAS Determinations (as on the dashboard), the pending CAS determinations, TSCA items and STOT target organs, the same lists the dashboard counts. Users with SDS Not Sent Notification ticked also get every shipment still unsent in the same 2am email. One email per user; none on a day with nothing to report. A user whose send failed is retried at each hourly run until 8am. A blackout window covering 2am is logged ("…waits"); one covering the whole 2am-8am span still sends at the last run before 8am.
- A shipment line with nothing to attach is now queued and reported instead of vanishing from the email: "SDS PDF missing — …" (the file is gone from the server) or "SDS not published — …" (no sheet in the customer's language; the email gives the bulk publish failure when there is one). Customers → send for selected orders names such items in its message.

1. - [ ] `sdsq 'SHOW COLUMNS FROM users LIKE "notify%"'` lists `notify_sds_not_sent` and `notify_missing_info`; `sdsq 'SHOW TABLES LIKE "sds_publish_failures"'` lists the table.
2. - [ ] `sudo crontab -u www-data -l | grep daily-notifications` shows the `15 * * * *` line.
3. - [ ] Admin → Users → Edit: tick both for yourself (the user needs an email address; the form refuses a tick without one). The Users list shows them under Notifications.
4. - [ ] Preview the 2am email without sending: `cd /var/www/sds-system && sudo -u www-data php cron/daily-notifications.php --dry-run --force` prints each user's email (HTML). `--force` alone sends it now.
5. - [ ] SDS Not Sent: the next shipment of a product blocked on Bulk SDS Publish brings an email naming the raw material. `grep 'Not-sent email' storage/logs/cms-sync.log` shows the hourly count.

### 3.8l Resale items in auto-send (2026-12-14, migration 070)

Deploy with `update.sh`: migration 070 makes `sds_send_log.finished_good_id` optional and adds `raw_material_id`. Owner, 2026-12-14: shipment emails, the hourly retry, the catch-up, send for selected orders, the SDS send queue and the Shipped SDS ZIP now send resale items' SDSs. Before, none was ever sent: a resale item shipped under its own code was queued "Product not found", a resale alias with no finished-good record "Finished good … not found", and a code with a formula-less finished-good record looked for a finished-good sheet that never exists. A shipped code now resolves as aliases and bulk publish resolve it: a finished good with a current formula, else the raw material with that base code (its resale SDS, or for an alias the alias sheet of it), else a formula-less finished good (held). The same holds apply: a resale item bulk publish cannot publish (not reviewed, no composition) is held, and one marked No SDS required is skipped. Bulk publish keeps a resale SDS current only when an alias points at the item or it already has one, so a resale item shipped under its own code that has neither needs its first resale SDS published by hand (SDS Creation Readiness Check); the SDS Not Sent email says so. Before 070 runs, a resale send is logged with finished_good_id 0 (the "already sent" check is keyed on the item code, so nothing is resent).

0. - [ ] **Before deploying**, look at the SDS Send Queue: resale shipments already pending there (reasons "Product not found…", "Finished good … not found", "SDS not available…" or "Held: … (resale: …)") are emailed to their customers by the first hourly run after the deploy (held ones once unblocked), following each customer's send mode (OSHA modes: one email per item). That includes rows the SDS Not Sent email of migration 069 said to "send to the customer by hand": dismiss the ones already sent by hand, and any others that should not go. To list the candidates (every pending "not found" row; the resale ones among them will go): `sdsq "SELECT q.id, q.shipment_date, q.item_code, q.item_name, c.ship_to_name, LEFT(q.reason, 60) FROM sds_send_queue q JOIN customers c ON c.id = q.customer_id WHERE q.status = 'pending' AND (q.reason LIKE 'Product not found%' OR q.reason LIKE 'Finished good %' OR q.reason LIKE 'SDS not available%' OR q.reason LIKE 'Held:%(resale%') ORDER BY q.shipment_date"`.
1. - [ ] `sdsq 'SHOW COLUMNS FROM sds_send_log LIKE "raw_material_id"'` lists the column; `sdsq 'SHOW COLUMNS FROM sds_send_log LIKE "finished_good_id"'` shows `Null: YES`.
2. - [ ] The next hourly run after deploy: resale items on the SDS Send Queue (the rows step 0 lists) go out, or move to "Held: … (resale: …)" with the reason in the SDS Not Sent email. `sdsq 'SELECT item_identifier, raw_material_id, sent_at FROM sds_send_log WHERE raw_material_id IS NOT NULL ORDER BY id DESC LIMIT 10'` lists the resale sends.
3. - [ ] Customers → Edit → send history shows the resale code in the Product column.
4. - [ ] Reports → Shipped SDS ZIP for a customer that bought a resale item under its own code: its resale PDFs are in the ZIP (`RS600-1G_v1.pdf`), not in `_MISSING_ITEMS.csv`.

### 3.8m Resale first sheets, SDSs Not Sent page, speed (2026-12-14, migrations 071-072)

Deploy with `update.sh`, ideally outside a bulk publish: migration 072 builds three indexes on `sds_versions` online (the table stays usable; a few minutes on a large history). Four changes (owner, 2026-12-14):
- **Speed.** Measured on the server: everything waited on the database (CPU idle) because MariaDB had 128 MB of cache for an 84 GB database, mostly SDS history. Besides the buffer pool (next point): `sds_versions` gets indexes for "latest published sheet" lookups (072), so the planner, FG SDS Lookup and SDS Update Required no longer walk the whole history. The dashboard, where login lands, shows its stored CAS Determinations counts ("Counts as of …", refreshed hourly by `cron/daily-notifications.php`) instead of running the bulk publish planner on the page; Refresh still recomputes. Slow read-only pages (dashboard, FG SDS Lookup and downloads, SDS history, Bulk SDS Publish, CAS Determinations, SDSs Not Sent) release the session early, so they no longer freeze the same user's other tabs. The SDS history pages and downloads no longer read every version's stored snapshot. Bulk publish starts one worker per CPU core (4 to 16) instead of 4 per core (80 on a 20-core VM); `sds.publish_workers` in Admin Settings still overrides.
- **MariaDB memory.** `update.sh` now sizes MariaDB's InnoDB buffer pool to 40% of the server's RAM (`scripts/tune-mariadb.sh`, file `/etc/mysql/mariadb.conf.d/60-sds-tuning.cnf`) and raises it live, without a restart. It had been MariaDB's default 128 MB against an 84 GB database, so most page loads read from disk: login, the dashboard and finished-good SDS search were slow with the CPU idle. An `innodb_buffer_pool_size` you set yourself in another MariaDB config file is left alone. `scripts/perf-check.sh` prints a read-only performance snapshot.
- **Resale items' first SDS.** The hourly CMS sync marks the raw materials that are CMS Resale GL items (`raw_materials.is_resale`). Bulk publish now creates the first resale SDS of every marked item as soon as the resale rules let it publish (reviewed, with a composition), not only for items an alias points at or that already have one. Expect the Bulk SDS Publish page's blocked resale list (and the 2am "Resale items that cannot be published" section) to grow by the Resale GL items nobody has reviewed yet, and the first runs after their review to publish their resale SDSs in every language.
- **SDSs Not Sent page** (Customers & Distribution → SDSs Not Sent, the former SDS Send Queue, same address). Each customer shows who the SDSs go to (regulatory email, languages, send mode). Each shipment shows Ready to send / Held / Not ready / Customer with the reasons. **Re-check** (all, or one customer) looks again without sending anything; **Send all ready** re-checks, then emails the ready ones. The hourly auto-send also refreshes the statuses.

1. - [ ] `sdsq 'SELECT @@innodb_buffer_pool_size/1073741824 AS pool_gb'` prints about 40% of the RAM (12.5 on a 32 GB server; more if you set 16 GB by hand earlier, until MariaDB restarts). If `update.sh` said it applies at the next restart: `sudo systemctl restart mariadb` between cron runs.
2. - [ ] After the next hourly sync: `grep "Resale items:" storage/logs/cms-sync.log | tail -1` shows the number marked; `sdsq 'SELECT COUNT(*) FROM raw_materials WHERE is_resale = 1'` matches.
3. - [ ] Bulk SDS Publish: reviewed Resale GL items with a composition are eligible; unreviewed ones are under blocked resale items with the reason.
4. - [ ] SDSs Not Sent: press Re-check all; every row gets a status and "checked just now". Send one ready row (Send) and confirm the customer email.
5. - [ ] `sdsq 'SHOW INDEX FROM sds_versions'` lists `idx_sv_alias_cur`, `idx_sv_fg_cur` and `idx_sv_rm_cur`.
6. - [ ] Log in: the dashboard appears at once with "Counts as of …". FG SDS Lookup and a product's SDS history page load in a second or two. Open a slow page and, while it loads, another page in a second tab: the second one is not held up.
7. - [ ] `sudo bash scripts/perf-check.sh` again: the buffer pool reads line ("INNODB_BUFFER_POOL_READS") grows slowly against the read requests once the cache has filled (an hour or so of use).

### 3.8n CMS supplier changes stop republishing; SDS history pruning (2026-12-14, no migration)

Two changes (owner, 2026-12-14):
- **CMS supplier changes no longer republish.** The hourly CMS sync still stores each raw material's vendor, CMS description and Their Code, but no longer marks it changed for bulk publish: no finished-good SDS prints those fields, and each change used to republish every product containing the raw material (the main source of the history growth). A description change on a resale item still republishes that item's own sheet, which prints it.
- **SDS history pruning.** `scripts/prune-sds-history.php` clears the stored snapshots and traces of superseded versions (default: published over 90 days ago and not one of the newest 2 of their sheet). Every version and PDF is kept. See docs/operations.md, "SDS history pruning".

1. - [ ] After the next hourly sync: `grep "RM metadata:" storage/logs/cms-sync.log | tail -3` shows "… refreshed (N resale descriptions that republish …)", and the following bulk publish's work items no longer jump after a sync that refreshed raw materials.
2. - [ ] Dry run: `sudo -u www-data php scripts/prune-sds-history.php` prints the snapshots and traces it would remove and about how much space. Nothing changes.
3. - [ ] When you are happy with the retention: run it with `--apply` (in screen, tmux or nohup; long on a big history), then `--optimize` outside a bulk publish. `sudo bash scripts/perf-check.sh` shows the smaller `sds_versions` and `sds_generation_trace`.
4. - [ ] A product's SDS history still lists every version with its PDF; an old version's Trace link says the trace was removed by pruning.

### 3.8o PHP 8.4, PHPMailer 7.5, TCPDF 7, GHS label statements (2026-12-14/15, no migration)

Owner, 2026-12-14: "Upgrade PHPMailer and TCPDF past advisories", then PHP 8.4 (8.2's security support ends 31 Dec 2026), then "Also move to TCPDF 7" after seeing what TCPDF 7 did to the layout. `update.sh` now upgrades the server's PHP first (Step 1b, `scripts/upgrade-php.sh`), then installs PHPMailer 7.5 (emails byte-identical apart from the version header) and TCPDF 7 (the tc-lib-pdf engine; the SDS, label and report code was adapted, see docs/operations.md, "PHP and libraries"). Emails are now sent as UTF-8: em dashes and accents used to show as "â€”". Compared with TCPDF 6 on the same data: GHS labels are pixel-identical (apart from the owner's label changes below, which print the same on both); SDS sheets keep their page breaks and line positions, except that a section heading or table header TCPDF 6 left at the foot of a page now moves to the next page with its content; Section 8 values that wrap in a narrow column no longer lose their second line; the German Section 8 heading prints in full ("... PERSÖNLICHE SCHUTZAUSRÜSTUNG", slightly smaller; it was cut off at "SCHUTZAU"); reports print "1 / N" in a footer that is no longer cut off, and an empty Ross description cell keeps its border. Republishing is not needed (published PDFs stay as they are); new sheets use TCPDF 7.

Owner, 2026-12-15, GHS labels (every template and the legacy big/small labels): one combined statement area. A bold "Hazard Statements:" at the statement size, the hazard statements in H-code order, then on the same line a bold "Precautionary Statements:" and the precautionary statements. Words only (no H or P codes), each once, with a full stop after each. The text fills the statements field (see below) at the largest size from the label size down to 6 pt that fits. When not everything fits: all hazard statements, then as many precautionary statements as fit and "See SDS for more precautionary statements." (or "See SDS for precautionary statements and more information." when none fit). If not even the hazard statements fit, the most hazardous come first, then "See SDS for more hazard statements, precautionary statements, and more information." The net weight now ends 1 mm inside its field: it used to run under the colour box (OL835, OL800WX). On OL800WX it extends to the left instead. The colour box ends on the divider line under the lot / net weight row: on OL800WX and OL575WR it used to hang 2-3 mm below the line. Details: docs/operations.md, "PHP and libraries".

Owner, 2026-12-15, "Shouldn't it just be one field?": label templates now have one **Hazard & Precautionary Statements** field instead of a hazard field and a precautionary field. `update.sh` (Step 8b) converts every template: one field over the two old ones, at the hazard field's font size. OL575WR and OL800WX get one tall field, so the text no longer jumps a gap between the fields (the line break after "IF IN EYES:" on OL575WR is gone). OL2097WR and OL835 get one wide block across both old columns ("One wide block"): lines run the full width, so more fits. A template with another field between the two (one you made) keeps both; they still print as one area, hazard field first. Labels print one field even before the step runs.

0. - [ ] **Before**: take a Proxmox snapshot of VM 107, and deploy when no bulk publish is running (the PHP switch restarts Apache once, which would kill a run started from the website).
1. - [ ] Run the usual deploy command. `update.sh` prints "Step 1b: PHP 8.4" with the plan (repository, packages, the php.ini settings it carries over). Answer **Y**. Expect "[OK] PHP 8.4 is live", then later "PHP dependencies installed".
2. - [ ] `php -v` shows 8.4; `ls /etc/apache2/mods-enabled/ | grep php` shows only `php8.4.conf` and `php8.4.load`; `php -m | grep -iE 'pdo_dblib|pdo_mysql|gd|intl|mbstring|zip'` lists all six; `cat /var/www/sds-system/vendor/phpmailer/phpmailer/VERSION` reads 7.5.0.
3. - [ ] `cat /etc/php/8.4/apache2/conf.d/99-sds-carried-over.ini` lists the settings you had (upload limits, memory_limit and anything you changed by hand). It overrides php.ini, so change those settings there from now on. `cat /etc/apt/apt.conf.d/51sds-php-updates` exists (PHP 8.4 updates install automatically, as Ubuntu's PHP updates did).
4. - [ ] `sudo -u www-data php tests/Services/PhpLibraryUpgradeTest.php` and `sudo -u www-data php tests/Services/Tcpdf7LayoutTest.php` pass; `cat vendor/tecnickcom/tcpdf/VERSION` reads 7.0.33.
5. - [ ] Log in; open a product's SDS preview in English and Spanish and a report: they look as before (now TCPDF 7). Print a GHS label sheet on a small and a big template for a product with many statements (a Danger product): one combined statement area, no H or P codes, hazard statements in H-code order, the "See SDS ..." note where the text is cut, "NET WT: ..." clear of the colour box, and the colour box ending on the divider line. Publish one product by hand and open its PDF; after the next bulk publish open one of its sheets too (workers render outside public/, which checks the fonts and pictograms there).
6. - [ ] **One statements field.** The `update.sh` output shows "Step 8b: One statements field on label templates..." and one line per template: the four stock templates end in "converted (Statements field at x 0, y 25, width 100, height 61)" (Old Big Label — OL575WR), "x 0, y 28, width 100, height 57" (OL800WX), "x 31, y 13, width 69, height 40" (OL2097WR) and "x 23, y 15, width 77, height 43" (OL835). A template with another field in the way reads "kept two fields: Pictograms in the way" (or the field in the way: a field between the two, or a lot number, net weight or signal word whose line would run under the merged field; the stock templates have none). Then "[OK] Label templates checked." Label Templates → Edit: OL575WR has one "Hazard & Precautionary Statements" field from under the pictograms to above the supplier line; OL2097WR one wide field right of the pictograms; the field list offers "Hazard & Precautionary Statements" and no longer the two old fields. Print a sheet on OL575WR for a Danger product: no blank line in the statements (after "IF IN EYES:" for example). On OL2097WR or OL835 the lines run across the whole block. `sudo -u www-data php scripts/convert-label-statement-fields.php` now prints "nothing to do" for each converted template (it writes nothing without `--apply`).
7. - [ ] After the next hourly sync (:07): `tail -40 storage/logs/cms-sync.log` shows a normal run (no "could not find driver": the CMS connection uses pdo_dblib).
8. - [ ] Send one SDS email (SDSs Not Sent → Send, or Customers → send for selected orders) and check it arrives with its attachments. A notification email with "—" in it shows the dash, not "â€”".
9. - [ ] If anything is wrong: tell the developer what failed. PDFs: the code also runs on TCPDF 6, so restoring the previous release (git reset to the commit before this one, then `update.sh`) brings back the old libraries. PHP: `--rollback` refuses to go back to PHP 8.1 while the TCPDF 7 libraries are installed (they need 8.2+); restore the previous release first.

### 3.8p Pack sizes in recipes, E1325, messages that stay (2026-12-16, no migration)

Owner, 2026-12-16: the sync showed "Formula for E6143: raw material 'E4846-50' not found." and "Formula for E6288: raw material 'E1062-1G' not found.", each followed by "Formula lines must total 100%". E4846-50 and E1062-1G are pack sizes of the Resale items E4846-3G and E1062. A pack size of something that is not a finished good now counts as its contents (the pack recipe without its packaging). Owner: "A dotless recipe is in error. It was a data entry error by a human, but we cannot change a recipe number once it has been created so it's stuck in the system forever." So E1325 (recipe number E1325) is now imported as a finished good. Owner: "Errors should be shown until they are dismissed." Only success messages fade now. Details: docs/operations.md, "Formula recipes and pack recipes" and "Messages on screen".

1. - [ ] CMS Import → **Preview Import**: E1325 is under "New Finished Goods". E6143 and E6288 are under "Revised Formulas". If a sync has already run since the update (the :07 cron or Run Full Sync), they are done: the page says "All CMS items are up to date." and has no Preview Import button. Go to step 2. Otherwise, if E6143 or E6288 is not there, tell the developer: the sync only rebuilds a formula when the CMS recipe number changes.
2. - [ ] CMS Import → **Run Import** (when nothing is new or revised the same button is **Re-sync Aliases & Shipments**). The results page lists the errors (if any): none for E6143 or E6288. If the :07 cron or Run Full Sync ran instead, their errors are not on screen. Check the log: `grep -E 'CMS Sync complete|Formula for (E6143|E6288)' /var/www/sds-system/storage/logs/cms-sync.log | tail -n 6`. No "Formula for E6143" or "Formula for E6288" line comes after the last "CMS Sync complete" line (from a sync after the update).
3. - [ ] Finished Goods → E6143 → formula: 3UC47111 45.1%, 4UC0955 4%, 2UY0658 50%, and the E4846 Resale raw material 0.9%. That line may show E4846-3G or E4846-50: E4846-50 is an old raw material row (made by the sync before 30 July 2026), and the Resale item maps to it. Either is right. Total 100%.
4. - [ ] Finished Goods → E6288 → formula: the E1062 Resale raw material 39.1% (it may show E1062 or E1062-1G, the old row it maps to; either is right), and the other lines as in CMS (3AC3200 31%, CPC0104 4%, 2JW0100 20%, FLY1502 1.3%, 2AG0100 1%, 2AK0100 1.6%, 5AC0300 2%). Total 100%.
5. - [ ] Finished Goods → E1325 exists, with a formula: E1020-53 95%, FLR0802 4.2%, 2AK0100 0.8%.
6. - [ ] Finished Goods → E6098 has a formula: 3AC3500 47.5%, E1062 or E1062-1G 47.5%, VEC3600 3.5%, 5AC0300 1.5%. Its recipe has not changed, so the sync leaves it as it is; it most likely still shows E1062-1G. If it has no formula, tell the developer.
7. - [ ] An error message stays: Raw Materials → + Add Raw Material, enter a code that already exists, **Create Raw Material** (nothing is created). The red message is still there after a minute. Its **x** closes it. If a sync shows errors, the error list stays and can be selected and copied.
8. - [ ] Sign-in page: log out, then sign in with a wrong password. The red "Invalid username or password." message stays, and its **x** closes it. Then sign in properly: the green "Welcome back" message goes after about 5 seconds.
9. - [ ] The page source (Ctrl+U) shows `app.css?v=` and `app.js?v=` followed by a number.

### 3.8q An old recipe made active again gets a new SDS (2026-12-16, no migration)

Owner, 2026-12-16: "I want you to make sure that if we make an old recipe active it should generate a new sds for what is now the active recipe version." When the costing recipe in CMS is not active and published, the sync now uses the product's recipe that is. CMS does not always move the costing recipe when an old recipe is made active. Details: docs/operations.md, "Which recipe the sync uses".

On 16 December 7 products are like this. The first sync after the update shows them as revised and makes a new formula for each:

| Product | Costing recipe (inactive) | Recipe the sync uses |
|---|---|---|
| E1618 | E1618.02 | E1618.01 |
| E1902 | E1902.03 | E1902.02 |
| E4409 | E4409.02 | E4409.03 |
| E4877 | E4877.04 | E4877.03 |
| E6378 | E6379.01 | E6378.01 |
| 5UC0865 | 5UC0865.04 | 5UC0865.03 |
| 5UC0866 | 5UC0866.02 | 5UC0866.01 |

E4409.02 and E4409.03 have the same lines, so E4409's new formula is the same as its old one; its SDS is republished once. 5UC0865 and 5UC0866 are inside 19 products: E4776, E4777, E4778, E4779, E4839, E4840, E4841, E4842, E4988, E5590, E5636, E5692, E5700, E6136, E6149, E6150, E6154, E6424 and E7226. Those 19 are inside 67 more products, most of them by a pack size such as E4841-50 or E4839-84 (a pack size line counts as the product): E4760, E4922, E4972, E5019, E5083, E5112, E5113, E5127, E5132, E5138, E5178, E5212, E5213, E5215, E5316, E5347, E5357, E5372, E5373, E5374, E5375, E5481, E5537, E5582, E5755, E5777, E5778, E5791, E5796, E5830, E5909, E5929, E5951, E5972, E5974, E6018, E6137, E6138, E6139, E6141, E6165, E6180, E6212, E6234, E6238, E6239, E6244, E6252, E6260, E6261, E6291, E6311, E6312, E6316, E6358, E6359, E6528, E6570, E6585, E6586, E6601, E6607, E6608, E6609, E6697, E6700 and E6726. No product is inside those 67. The SDSs of all of them are republished too, once their raw materials are reviewed (step 4): about 93 products in all (the 7 above, the 19 and the 67).

Steps 1 and 2 need the state before the first sync after the update. 3.8p step 2 (**Run Import**) is that sync, so do 3.8q steps 1 and 2 together with 3.8p step 1, before 3.8p step 2. If the import has already run, skip to step 3. The other 5 of the 7 are not inside any other product. To see what one product is inside, run `sudo -u www-data php scripts/cms-check-item.php` with the product code and with a pack size code (for example E4841 and E4841-50): "Used as an ingredient in" lists the recipes.

1. - [ ] Before the first sync after the update: CMS Import. Under "CMS Sync Summary" a line reads "7 item(s) use their active recipe, not the CMS costing recipe". Open it: each of the 7 shows, for example, "E1902: E1902.02 (active recipe; the CMS costing recipe E1902.03 is inactive)". If someone has changed recipes in CMS since 16 December, the list can differ. Check a product with step 6.
2. - [ ] CMS Import → **Preview Import**. The 7 are under "Revised Formulas": Previous Recipe is the costing recipe, New Recipe is the recipe used with the same note. If a sync has already run since the update (3.8p step 2's **Run Import**, the :07 cron or Run Full Sync), there is nothing left to preview. Go to step 3.
3. - [ ] CMS Import → **Run Import** (when nothing is new or revised the button is **Re-sync Aliases & Shipments**: the sync has already run, for example in 3.8p step 2). Then Finished Goods → E1902 → Edit → **View formula history**: the newest version has the note "Updated from CMS recipe E1902.02 (was E1902.03)", and its carbazole violet line is FLP0201 (E1902.03 had FLP0200). If the cron or **Run Full Sync (Import + Publish + Auto-Send)** ran the first sync instead, check the log: `grep -E 'CMS Sync complete|Formulas:' /var/www/sds-system/storage/logs/cms-sync.log | grep -A1 '^\[2026-12-17'` (put the date of the update in place of 2026-12-17). The time stamp on the "CMS Sync complete" lines can be in UTC (6 hours ahead of Chicago) when PHP has no time zone set, so use the UTC date of the update, and the next day's date too if you deployed late in the day. It lists that day's syncs, each with its "Formulas:" line. The first sync after the update time shows at least 7 updated. The syncs after it show 0 updated; that is expected.
4. - [ ] After the bulk publish in 3.9 (automatic bulk publish is paused during section 3; tick this step then, or later after the sync runs it when "Auto-run Bulk SDS Publish after every CMS sync" is ticked in Settings, or after Bulk SDS Publish → **Publish All SDS**): each of the products above whose raw materials are all reviewed has a new SDS version. Finished Goods → **SDS** on the product's row: "Product SDS Versions" lists it, published after the new formula. A product with a raw material not reviewed yet is not published: it is counted under "Blocked FGs (at least one raw is unreviewed)" on the Bulk SDS Publish page, and its shipments wait on SDSs Not Sent. Review those raw materials; the next bulk publish then publishes it.
5. - [ ] The next sync after that changes nothing for these 7 (CMS Import: they count as "Up to date"; the list in step 1 is still there, because their costing recipe is still not the one used).
6. - [ ] Check one product: `sudo -u www-data php scripts/cms-check-item.php E1902`. It lists E1902.01, E1902.02 and E1902.03 with Inactive, IsPublished and DatePublished, marks E1902.03 as "costing recipe" and E1902.02 as "used by the sync", says why, and after the sync shows "import log: recipe E1902.02 (…), up to date" and the current formula.
7. - [ ] The next time someone makes an old recipe active in CMS (the owner's case), confirm it: run `sudo -u www-data php scripts/cms-check-item.php <product>`. "Recipe the sync uses" names the recipe just made active, and the import log line ends "the next sync makes a new formula from <recipe>". After the next sync the formula history has a new version "Updated from CMS recipe <new> (was <old>)". After the next bulk publish the product's SDS page has a new version (if its raw materials are reviewed). This is the same whether or not CMS also moved the costing recipe. If the script still names the old recipe, check in CMS that the recipe is both active and published.

### 3.8r Prop 65 Lookup and the Prop 65 shipping report (2026-12-16)

Owner, 2026-12-16: "I also need a way to see what items trip prop 65 and what raw material contains the CAS number that is tripping prop65." New page **Prop 65 Lookup** (sidebar, under Reports; anyone who can read Reports). Search a CAS number to see the raw materials that list it and every item they are in; search an item code, alias or raw material code to see its Prop 65 chemicals. The **SDS Prop 65 Warning** column says "Yes" when the item's SDS names the chemical, otherwise why not ("below 0.01% in the product", "bound in liquid: no Prop 65 warning on the SDS", "trade secret: SDS publishing is blocked", ...). The **Prop 65 Report (CSV)** and **(PDF)** now list every shipped item whose raw materials list a Prop 65 chemical (owner: "anything that has prop65 listed on the raw material edit page that is auto detected from composition or manually entered"), carbon black and titanium dioxide in liquids included but marked, with two new columns. Migration 073 adds the result cache `prop65_trace_cache`; `update.sh` adds the hourly warm-up cron (:40) and starts a warm-up in the background (with `--ignore-blackout`, so it runs inside a cron blackout window too). Details: docs/operations.md, "Prop 65 Lookup and the Prop 65 shipping report".

1. - [ ] `sdsq 'SHOW TABLES LIKE "prop65_trace_cache"'` lists the table. `sudo crontab -u www-data -l | grep prop65-lookup-warm` shows the :40 line.
2. - [ ] `ls -l storage/logs/prop65-lookup-warm.log` shows owner `www-data`. `tail -5 storage/logs/prop65-lookup-warm.log` shows "Prop 65 Lookup cache: N item(s) with a Prop 65 listing, ... computed" once the background warm-up is done (minutes on the full database), also when the deploy ran inside a cron blackout window. `ps aux | grep prop65-lookup-warm` shows `--ignore-blackout` while it runs. `sudo -u www-data php cron/prop65-lookup-warm.php --stats` shows the counts (also while the warm-up runs). The sync in 3.8p / 3.8q makes new formulas after the deploy's warm-up, so those products (about 100) are stale again: run `sudo -u www-data php cron/prop65-lookup-warm.php --ignore-blackout` once (a few minutes), or wait for the next :40 run outside a cron blackout window (inside one the hourly run does nothing). Then `--stats` shows "stale or missing: 0". After the next :40 the log has no "Permission denied" and no "Cannot open the lock file".
3. - [ ] The sidebar shows **Prop 65 Lookup** under **Reports**. Search `1333-86-4`: the page shows "Prop 65 list: Carbon black ...", **Raw materials that list it** and **Items**. A liquid ink with carbon black says "bound in liquid: no Prop 65 warning on the SDS"; a powder (all raw materials Powder or Solid) says "Yes". Once step 2 shows "stale or missing: 0", each search answers in a few seconds (before that, a search may show "Working…" and reload itself while it runs the changed items through the SDS rules).
4. - [ ] Search an alias with its pack extension (one from Aliases): the page says which item it resolves to and lists its chemicals with the raw materials. Click a raw material code: its edit page opens, and its **California Proposition 65** section looks as before (Auto-detected and Manual entries).
5. - [ ] Search a private label custom code (sidebar **Private Label SDS** → a manufacturer → the **Code** column of its items): the page shows "Private label item of <manufacturer>, made from finished good ..." and that finished good's chemicals. Search an inactive finished good code: its chemicals show, with "This finished good is inactive, so it is left out of the item lists". Search a resale alias: the item is the resale raw material the alias sheet comes from.
6. - [ ] Tick **Shipped in the last 3 years** and search the CAS again: fewer items (only shipped ones). **Download CSV** downloads the rows shown.
7. - [ ] Reports → a customer and dates → **Prop 65 Report (CSV)** and **(PDF)**: the new columns **Raw Material(s) Listing It** and **SDS Prop 65 Warning**; carbon black / titanium dioxide in liquid inks listed and marked. For a customer who received two private label codes such as `ACME-100` and `ACME-200`, the report has a row for each code with its own chemicals (not one "ACME" row). A custom code that two active private label items share is listed once per item, as "<code> (<manufacturer>, made from <finished good>)". Open the CSV in Excel: no "â€”" anywhere (an unknown concentration shows "n/a").
8. - [ ] A user without read access to Reports gets 403 on `/prop65-lookup` and does not see the menu entry.

### 3.9 Finish

- [ ] Settings → CMS Sync Schedule: "Auto bulk publish" ticked again.
- [ ] One bulk publish run (Bulk SDS Publish → Start, or the next cron tick). It picks up every product bumped in 3.1–3.5 and 3.8b–3.8c. After the findings batch that is every eligible product, alias and private-label document in four languages, so expect a long job. Products stopped by a publish gate (section C, e.g. transport "Not determined") count as failed in the job and are worked through by hand.

## 4. Functional verification

### A. Admin → Settings

- [ ] Page loads with no notice/warning.
- [ ] "Default VOC Calc Mode" is gone from SDS Configuration.
- [ ] "Missing Hazard Data Gate" checkbox shows the stored state; "Missing Data Threshold (%)" shows the stored value.
- [ ] "UV Acrylate Rule Pack" checkbox (its own heading, #35) shows the stored state.
- [ ] Save round-trips all of them: `settings` rows `sds.block_publish_missing` = `0`/`1`, `sds.missing_threshold_pct` = the number entered, `uv_acrylate_rule_pack` = `enabled`/`disabled`.
- [ ] Missing Data Threshold accepts 0.01–100 only: a blank or 0 is refused with "Settings not saved: Missing Data Threshold (%) must be …" (#69).
- [ ] `settings` table: no rows named `voc_calc_mode`, `sds.voc_calc_mode`, `source_priority`, `sara_deminimis_default`, `company_name`, `sds_block_publish_missing` (migration 055 deleted/moved them); `company.name` unchanged.
- [ ] Per-language legal disclaimer textareas (#34) show the translation default as placeholder; a saved text prints in Section 16 of that language only.
- [ ] Company block (#1): name, address incl. country, phone, email, website and logo editable; no fax field.
- [ ] Emergency phone (#2): clearing it and saving shows the required-field error (or the next publish is blocked, see C).
- [ ] Sections 12–15 footnote toggle (#25) present, default on.
- [ ] Settings → Product Families (#3) shows each family's UV/LED flag, its per-language default Recommended Use / Restrictions, and the three rule types (code prefix, description contains, specific codes). "Recompute now" shows a preview count before anything is applied.
- [ ] Regulatory list pages load and allow add/edit/delete: Prop 65, HAPs, SARA 313, TSCA Inventory (`/tsca`, #29; EPA rows refreshed by the import script, manual rows survive it) and RCRA Waste Codes (`/rcra`, #26).

### B. Generated SDS

Use at least one solvent-based FG, one UV/LED FG with acrylates, one resale
raw material and one private-label alias. Generate EN and ES for each, and FR
and DE for one of them. Check the PDF and the `?html=1` preview side by side.

- [ ] Header shows "SAFETY DATA SHEET" (EN) or the translated title (ES/FR/DE). Every section banner reads "SECTION n:" or the translated prefix. The footer shows the product code, "Page x of y" (translated) and "Rev. n — date" (translated). Document strings come via `SDSDocumentStrings` (#39/#40).
- [ ] Upper-cased banners and titles keep their accents (ES "SECCIÓN", FR "FICHE DE DONNÉES DE SÉCURITÉ"), and the FR footer reads "Page x sur y" (#37).
- [ ] Open a snapshot published BEFORE this update (`sds_versions`): same banners and footer render (fallback path for snapshots without `meta.document`); on an ES/FR/DE snapshot the banner, footer and PDF Title/Subject are in that language (#62). A classified product's old snapshot does not print "Not a hazardous substance or mixture." above its hazards, and no Section 13 or Section 15 "This section is not required by OSHA HazCom…" note prints (#63).
- [ ] PDF and `?html=1` preview agree on every section's content (#38: the preview renders the real PDF).
- [ ] No "Powered by TCPDF" link; PDF metadata Author = company name (or the private-label manufacturer); no blank band at the top of pages 2+; no repeating header (#41).
- [ ] No exact percentages anywhere — only bands; no assumption notes ("assumed", "not provided", "default used") anywhere (#42).
- [ ] Section 1: manufacturer block from company settings (standard) or from the private-label manufacturer (alias); emergency phone is the one that belongs to that block (#1, #2); Recommended Use / Restrictions fall back to the resolved product family default (#3); "Substance" prints only for a single-line formula whose raw is marked Substance or a resale raw marked Substance, otherwise "Mixture" (#6).
- [ ] Section 2: "Other hazards: None known." unless a per-product override exists (#4); UV/LED-family sheets print "Uncured product may polymerize when exposed to UV light, elevated temperatures or contaminants." instead (A9); PPE sentences match Section 8 (#15); carcinogen P-statements present, P281 absent (#5).
- [ ] Section 3: the three notes print (hazardous-only note reads "Hazardous ingredients and ingredients with an occupational exposure limit are listed."), 0.1% cut-off, prescribed-range bands (#7, #8); Section 8 Conc% column uses the same bands.
- [ ] Section 4: hazard fragments added, not substituted; 4(b) symptoms/effects line derived from the H-statements; notes to physician lead with H304 / H314 / H330-H331 fragments (#9, #10).
- [ ] Section 5: media keyed off Flam. Liq. category + Section 9 flash point; water-reactive products list no water spray (#11).
- [ ] Section 6: ignition-source / non-sparking wording only on flammables; containment wording matches the physical state (#12).
- [ ] Section 7: flammable + corrosive fragments both appear when both apply; storage names the Section 10 incompatible materials; H251 self-heating wording correct (#13).
- [ ] Section 8: engineering controls from fragments (powders → dust control; H224–226 → explosion-proof ventilation/bonding; H314/H318 → eyewash and safety shower) (#14); PPE unified with Section 2, "no special PPE" tier on unclassified products (#15); UV FG: the UV glove/eyewear sentence replaces the tier sentence (impervious gloves / goggles+face shield stand alone), the UV respiratory/clothing sentence is appended, only on lines its hazard data drives (all four when H317); an unclassified UV FG prints the plain "No special …" lines; Section 2 shows the same text (#29). Products with no exposure-limit rows print "No occupational exposure limits apply …"; the dust sentence prints for Powder only (#64). Skin-notation sentence under the limits table; no limit rows → ventilation sentence without exposure limits (A4).
- [ ] Section 9 (#16, #17, #18, #37):
  - Initial boiling point = the lowest raw-material boiling point.
  - Flash point = the wt%-weighted average of the raws that carry one ("> n" when any of them is ticked ">"); "Not determined" when none does. A Section 9 Flash Point or Initial Boiling Point edit must be a temperature with its unit (degree sign optional: "24 °C", "75 F"); other text is refused on save, and an older stored edit without one is ignored with a preview warning. The automatic value prints rounded to a whole degree with "(calculated)" (e.g. "74 °C (165 °F) (calculated)"), never up onto or across 23 / 60 / 93 °C and never down onto 60 / 93 °C (59.6 prints 59, 60.4 prints 61; 23.4 prints 23, as Category 3 starts at 23 °C); Section 5 prints the identical string; a kept Section 9 edit prints exactly as typed, without the marker (A10).
  - Odor comes from the dominant raw material; a product override wins.
  - Physical state comes from the highest-% raw material.
  - VOC lb/gal and VOC wt% print; "VOC less W&E" and solids vol% are gone.
  - The solubility sentence comes from the soluble fraction (Soluble / Partially / Negligible / Not soluble).
  - On ES/FR/DE sheets the standard physical-state and colour words are translated.
- [ ] Section 10: "unstable" wording for reactive H-classes; decomposition products from the nitrogen/sulfur/halogen flags on the CAS master; "protect from UV light" on every UV product regardless of the rule-pack toggle (#19). Section 7 Storage prints "Store away from UV light sources …" under the same family condition (#65). Oxidizer / explosive / self-heating / unstable-gas fixtures get their own Reactivity/Stability wording; H240-H242 reads "self-reactive substance or organic peroxide" (#34). UV/LED family (A9): Reactivity "Hazardous polymerization may occur ..."; incompatibles end with "peroxides and free-radical initiators" and Section 7 Storage repeats them; the inhibitor/oxygen Stability sentence prints only when acrylates are detected; all of this also with the rule-pack toggle off.
- [ ] Section 11: per-route acute toxicity with category statement + ATE value, "Not classified based on available data" otherwise (#20); chronic effects from H317/H334/H372-H373/CMR fragments with "none known" fallback (#21); one carcinogenicity block, 0.1% threshold (#22); UV rule-pack sentence present/absent per toggle (#35).
- [ ] Section 12: ecotoxicity echoes the aquatic H-statements + per-component aquatic table (#23); PBT line only from the SARA 313 PBT flag, otherwise "No data available" (#24).
- [ ] Section 13: every applicable RCRA characteristic listed; D codes from the admin table inside the "as sold" sentence (at any concentration); F/K/P/U listings in a separate "for reference (do not apply as sold)" sentence; D001 only with Flam. Liq. 1–3 (H224–H226) in Section 2; the reason comes from the engine's product flash point (the Q1 weighted average), never from a Section 9 edit (Section 9 edits are display-only and are dropped with a preview warning when they contradict the classification): below 60 °C prints "flash point below 60 °C", a "> n" value with n < 60 prints "flash point reported only as a minimum value below 60 °C (140 °F)", exactly 60 °C is Class 3 but not D001, no flash point means no D001; H224–H226 from a finished-good override prints the hazard-based reason (#26).
- [ ] Section 14: derived transport (Class 3 UN1210/UN1263/UN1993 + PG from flash point and boiling point — H224 = PG I when no IBP is known; Class 8 for Skin Corr. 1 (PG from the Skin Corr. sub-category) and for Met. Corr. 1 (H290) on a liquid (PG III, 49 CFR 173.137(c)(2); H226 + H290 = UN2924 3 (8)); 6.1 for acute tox 1–3; 49 CFR 173.2a precedence: UN2920 "Corrosive liquids, flammable" 8 (3) / UN2929 "Toxic liquids, flammable, organic" 6.1 (3) / UN2927-UN2928 6.1 (8) when 8 or 6.1 outranks 3 — 3+8+6.1 with 8 or 6.1 primary = Not determined; UN3082/UN3077 + marine pollutant for aquatic acute 1 / chronic 1–2; otherwise "Not regulated", with the ≥450 L combustible note on H227 liquids (not Solid / Powder / Paste) whose flash point is below 93 °C ("> n" counted as n, so "> 65 °C" gets it) or unknown (H227 from a finished-good override)); per-product override wins; viscous-liquid note printed on Class 3 PG II sheets (173.121(b)(1) reassignment candidates), not PG III; an n.o.s. entry with no derivable technical names raises a preview warning (#27).
- [ ] Section 15: OSHA status sentence follows the classification result (#28); TSCA sentence only when every ingredient is listed/exempt, otherwise "TSCA status has not been verified for all components" (#29); SARA 313 reportable components with their Section 3 band and de minimis, "none reportable" line when empty (#30, #42); HAP components with their band, total HAP as one figure; Prop 65 warning text plus chemical name + listing type only (#42); state-regulations note always prints, no Prop 65 fallback, admin override honoured (#31).
- [ ] Section 16: version + effective date only; no generation timestamp, change summary, formula version or "Revision Note" line on new documents (#32); abbreviations limited to terms used on the sheet (#33); legal disclaimer per language (#34).
- [ ] Sections 12–15 footnote appears once when the toggle is on and disappears after turning it off and regenerating (#25).
- [ ] ES / FR / DE sheets contain no English sheet text (scan every section, PDF and preview, #37). Allowed English (by design):
  - regulatory citations and acronyms (OSHA, HazCom, 29 CFR 1910.1200, 49 CFR, 40 CFR 261, TSCA, SARA 313, RCRA codes);
  - H/P codes, CAS and UN numbers, DOT proper shipping names (49 CFR);
  - chemical names and other data-entered text (see caveats).

  Pay particular attention to: "None" in Section 2, the "H-Codes" and "TRADE SECRET" cells, the Prop 65 warning and its "(trace)" suffix, carcinogen classifications, the Section 9 values, the UV rule-pack text and the PDF Title/Subject metadata.
  Findings batch (#62): Section 1 Recommended Use / Restrictions of a family with no text for that language print the translated default, never the English family text; ES Section 10 decomposition reads "La descomposición térmica puede liberar …"; FR/DE Section 12 component-table headers wrap inside their cells; numbers keep "." decimals and dates print m/d/Y in every language (owner decision).
- [ ] UV/LED-family FG, toggle on: UV sentences inside Section 4 Skin (acrylates ≥ 0.1 % named; none named when only trade names), Section 5 Specific Hazards, Section 6 Containment, Section 7 Handling, Section 8 PPE (hazard-driven lines / H317), plus the separate Section 11 note (editable in the SDS editor). Toggle off and regenerate: those disappear; the Section 7 UV storage sentence and Section 10 UV item remain. Hazard classification unchanged either way (#35, #50, #65).
- [ ] Section 7 "Store locked up." prints exactly when Section 2 lists P405 (e.g. carbon-black powder with H351) (#33). Section 4 Notes: an H318-only product prints the eye-damage note, never "treat corrosive burns"; an H304 + H301 product keeps "Immediately call a poison center or physician." after the aspiration paragraph (#30, #31).
- [ ] Override editor (#36): computed text shown as a hint, only operator-typed text stored, "Reset to automatic" clears the override; both cleanup dry runs report 0 to delete (step 3.4); Section 15 OSHA / TSCA status are shown read-only; each hint reflects the product's other saved edits (#57); resale items open the same editor from the Readiness page (#45).

### C. Publish gates

Pick one FG that contains a CAS ≥ 1% with no federal hazard data and no
Competent Person Determination.

- [ ] Gate ON, threshold 1.0: manual publish, resale publish, SDS Updates "Republish Selected", private-label publish and bulk publish (FG, alias, resale and private-label items; the scheduled run too) are all blocked with the same missing-data message (`SDSReadinessService::missingHazardDataError`). The bulk job lists the product once per work item.
- [ ] Gate OFF: the same FG publishes on every path. Auto-send never publishes: it only emails PDFs that are already published, so it has no missing-data gate of its own. The old `canAutoPublish()` gate was dead code and was removed in batch E (#69).
- [ ] Threshold raised above that CAS's % → publishes on every path; restore the threshold afterwards.
- [ ] Adding a CPD for that CAS → publishes with gate on and threshold 1.0.
- [ ] Blank emergency phone (company or private-label manufacturer) blocks publishing with a clear message (#2).
- [ ] Transport "Not determined" (#27) blocks manual publish, bulk publish, SDS Updates republish and private-label publish (auto-send only sends what is already published), with a message naming the product and the fix. It fires only when no single DOT entry fits (e.g. Class 3 + 8 + 6.1 with 8 or 6.1 outranking 3); a Section 14 override unblocks it. A product with no flash point data publishes with Section 14 "Not regulated" (or its other class) — Q2.
- [ ] A Not-determined Section 14 shows a reason-coded message (three-class 3/8/6.1, unsupported class) in every preview's Warnings box (finished good, resale, private-label live preview) and on publish; resale messages point to the resale editor (#45).
- [ ] Stored Section 9 temperature edits the new parser ignores (expected 0 after fixing them in SDS > Edit Text): `SELECT finished_good_id, language, field_key, override_text FROM text_overrides WHERE section_number = 9 AND field_key IN ('flash_point','boiling_point') AND sds_version_id IS NULL AND TRIM(COALESCE(override_text,'')) <> '' AND LOWER(override_text) NOT REGEXP '[0-9][[:space:]]*(°|º|deg(rees?)?[.]?)?[[:space:]]*(c|f|celsius|fahrenheit)([^a-z]|$)';`
- [ ] A component with unverified TSCA status (#29) raises the publish warning (a warning, not a block). Setting the CAS on CAS Determinations → TSCA Review to "Listed — on TSCA (crossover / confidential CAS)" or "Exempt from the TSCA inventory" clears it.
- [ ] Bulk publish picks up only products whose raw materials or families changed since the last publish (`raw_materials.updated_at`, plus `finished_goods.updated_at` for product-level edits — #58). The #18 solubility reset, the element-flag seed, the TSCA import and any family reassignment (#3) show up as stale; a metadata-only edit does not.
- [ ] Inactive FG (#69): set Status = Inactive, then Publish → "Publishing blocked: finished good … is inactive"; SDS Updates "Republish Selected" lists the same error.
- [ ] SDS text edit / hazard override (#58): saving a Section 7 edit lists the product on SDS Updates ("SDS text edited (EN): 7.handling") and the next bulk publish republishes that product only, not the products that share its raws.
- [ ] Settings bump offer (#58): changing Company → Phone and saving shows the "print on every SDS" warning naming `company.phone`.
- [ ] Blank company emergency phone (#68): the bulk job ends "failed" with "… Only private-label items were published in this job (n published …)". Private-label items still get new versions (source_fg_version = the latest published base version); SDS Updates "Republish Selected" points to "Republish Private Labels Only".
- [ ] Blank manufacturer name (#55): the manufacturer edit form refuses a whitespace-only name; a manufacturer blanked by SQL blocks private-label publishing with "has no name", and the preview Warnings box shows it.

### D. Auto-send / send queue

- [ ] One auto-send run completes without error; the generated PDF is written via `PDFService::generateToFile()` and attached; an `sds_send_log` row is created with the right customer/product/language.
- [ ] Send-queue manual send of the same document produces an identical attachment.
- [ ] A product blocked under C gets no new published SDS. If it never had one, auto-send queues the shipment for review (Send Queue, reason "SDS not available …") instead of sending. If an older version is published, auto-send sends that older PDF (known caveat).
- [ ] Alias sends (#53): send a queued item shipped under an alias pack code (e.g. BK1080-5G). The attachment is the alias's own sheet: Section 1 shows "BK1080 — <alias description>", the footer shows BK1080, and the version and date are those of the alias's sds_versions row. An alias with no published sheet is published first (it appears under the product's alias versions), then sent. If that publish is refused (e.g. a publish gate), the shipment is queued with the reason "Alias SDS could not be published — …" and no base sheet is sent.

### E. Data & imports

- [ ] CMS import (`cron/cms-sync.php`) runs clean; product families are recomputed after import (#3); affected products bumped.
- [ ] Raw material form: boiling point (°C), solubility (incl. "Negligible solubility in water"), Substance flag, family override fields present and save (#16, #18, #6, #3).
- [ ] Raw material form: the constituent table has no "Non-Haz" column (#17, decision Q5). `raw_material_constituents.is_non_hazardous` stays in the database unused (migration 058; a raw-material save clears it to 0). Rows still carrying the old flag: `sdsq 'SELECT COUNT(*) FROM raw_material_constituents WHERE is_non_hazardous = 1'` Count: ________
- [ ] Finished-good form: Substance/Mixture override (Auto / Substance / Mixture), family override, transport override present and save (#6, #3, #27).
- [ ] One-time #18 data change applied: the only raw materials reading "Soluble in water" are the ones re-set by hand in step 3.1, none reads "Partially soluble in water", and the products using the reset materials were republished.
- [ ] CAS Determinations: the CAS Descriptions tab has editable nitrogen / sulfur / halogen flags with a "Flags" save button (#19), and the TSCA Review tab lists unresolved components with the per-CAS override (#29).
- [ ] `scripts/import-tsca-inventory.php` dry run reports the inventory row count. Re-running with the same CSV and `--version` changes nothing ("Inserted: 0", "Updated: 0").

### F. Config file

- [ ] `config/config.php` (not in the repo) may still contain `'sds' => ['voc_calc_mode' => ...]`; harmless, optionally delete the line.
- [ ] `config/config.php` `sds.block_publish_missing` / `sds.missing_threshold_pct` are now only fallbacks for a missing settings row (055 seeds both rows); the settings page values are authoritative.

## 5. Known caveats

These ship as designed or are open follow-ups. They are not deploy failures.

- **Ingredient classes implied from PubChem H-codes (#19).** PubChem rows with no readable class are classified from their H-codes. Where one statement covers two categories (H300 = Acute Tox. 1 or 2, H350 = Carc. 1A or 1B), the more severe category is printed; a CAS determination overrides it.
- **Family inheritance has no minimum share (#3).** A product inherits the family with the largest wt% share among the raw materials that have a family. Raw materials with no family contribute nothing, so a product with a 3% UV raw material and nothing else classified inherits the UV family. That brings its UV flag, the UV rule-pack text, the Section 10 UV condition and the family's Section 1 defaults. Fix individual products with a manual family pick on the product form or a direct rule.
- **TSCA stays "not verified" until the inventory is imported (#29).** Before step 3.3, every product prints "TSCA status has not been verified for all components" and every publish shows the TSCA warning. After the import, components missing from the public inventory (confidential-inventory substances, polymers, crossover CAS) still need a per-CAS override on CAS Determinations → TSCA Review.
- **Transport "Not determined" blocks publishing only where no DOT entry fits (#27, Q2).** Class 3 + 8 + 6.1 products where 8 or 6.1 outranks 3 (and any unsupported class) need a Section 14 override before any publish path accepts them. A missing flash point no longer blocks: such a product is treated as not flammable, so a solvent raw without a flash point lowers the product's classification. The preview / publish warnings now name every raw material that carries a flammable-liquid constituent but has no flash point ("Flash point warning: raw material(s) …"); enter those flash points. A finished-good hazard override that sets a Flammable Liquids category the printed formula flash point does not support also raises a preview warning: enter the tested flash point as a Section 9 Flash Point edit.
- **Category 5 acute toxicity still shows in Section 2 on vendor data.** Category 5 (H303 / H313 / H333) is not adopted by HazCom. When it comes in on vendor or raw-material hazard data it still prints in Section 2; Section 11 already drops it. This is a hazard-engine follow-up, not fixed in this release.
- **Override cleanup recognises old automatic text heuristically (#36, #1).** Pass 1 removes exact matches of today's automatic text; pass 2 removes old translation / hard-coded strings (and joins of them), old lowest-raw flash points and old DOT table values saved before the #36 cutoff. Old wording it does not recognise stays "kept" and keeps masking the new derived text until it is reset in the editor (step 3.4).
- **Data-entered text is printed as entered, in every language (#37).** The translation files cover every fixed sheet string, but the following print as typed on ES/FR/DE sheets:
  - chemical names;
  - raw-material odor;
  - custom physical-state or colour options (anything outside the standard list);
  - trade-secret descriptions;
  - a product's own Recommended Use / Restrictions columns.

  A family default left blank for a language prints that language's translated default sentence, not the EN family text (#62).

  Per-language text overrides and per-language family defaults are the way to localise them.
- **Numbers and dates are not localised (owner decision, #62).** Every language prints "." decimals (bands, flash point, SG, VOC, TCLP limits, SARA/HAP figures) and m/d/Y dates. This is by design, not a translation gap.

- **Flammability now comes from the product flash point only (Q3, #9).** The hazard engine derives Flammable Liquids Category 1-4 (H224-H227) from the formula flash point and initial boiling point; ingredient H224-H227 no longer classify the mixture, and Sections 5, 7, 10, 13 (D001) and 14 (Class 3, PG) follow Section 2. Products whose solvent ingredient used to trigger H225/H226 at the 1 % cut-off change on republish (water-based inks typically become Category 4 / combustible or not flammable). Review with `php scripts/classify-diff.php --mode=live` before the bulk republish. A Section 9 Flash Point or Initial Boiling Point text edit that contradicts the classification is no longer printed (preview warning). Ingredients whose only hazard is flammability are no longer listed in Section 3 unless the product itself is flammable (App. D requires health-hazard ingredients).
