# SDS System — Operations Cheat Sheet

Run from anywhere as user `matt`; the commands handle the `sudo -u www-data`
switching internally where needed.

---

## Deploy

```bash
# Standard deploy — code changes only (no migrations or composer)
sudo -u www-data git -C /var/www/sds-system fetch && \
sudo -u www-data git -C /var/www/sds-system reset --hard origin/main

# Full deploy — when migrations or composer.lock changed
sudo -u www-data git -C /var/www/sds-system fetch && \
sudo -u www-data git -C /var/www/sds-system reset --hard origin/main && \
sudo bash /var/www/sds-system/update.sh
```

- PHP 8.4 (2026-12-14, owner decision): `update.sh` checks the server's PHP
  first (Step 1b). On an older PHP it shows what `scripts/upgrade-php.sh` will
  do and asks to run it: PHP 8.4 is installed next to the old PHP, with the same
  extensions and php.ini settings, then Apache and the `php` command switch to
  it (one Apache restart, refused while a bulk publish runs). Answer **n** on
  PHP 8.1 and the update stops there (the libraries need 8.2+; the site keeps
  running on the libraries already installed). See "PHP and libraries" below.
- `update.sh` installs the PHP libraries at the versions in the committed
  `composer.lock` (`composer install`). Until 2026-12-14 it ran `composer
  update`, which Composer now refuses when every allowed version has a security
  advisory, and that stopped the update half done. To upgrade a library, run
  `composer update` on a test copy, test the PDFs and email, and commit the lock.
- `update.sh` applies every new `migrations/*.sql` through the `mysql`
  client and records it in `schema_migrations`. Do not also run
  `php migrations/migrate.php`. Answer **Y** to its backup prompt whenever
  a migration rewrites data (054 did). A failed migration prints "Failed to
  apply" and the script carries on, so read the output.
- Opcache: `update.sh` restarts Apache, which empties opcache (mod_php). After
  a code-only deploy, changed files are revalidated within
  `opcache.revalidate_freq`. If pages still run old code,
  `sudo systemctl restart apache2`. CLI scripts and cron jobs always load
  fresh code, but a bulk publish that is already running keeps the old code
  until it finishes, so deploy between runs.
- The SDS content audit release (migrations 052–055, 2026-10) has its own
  runbook with one-time steps: `docs/post-update-checklist.md`.
- Migration 064 (2026-10-13) adds `raw_materials.sds_not_required`. Deploy
  that release with the Full deploy (`update.sh`): the raw-material edit
  page and the SDS Creation Readiness resale search read the column
  directly and fail with "Unknown column" until 064 is applied. The cron
  paths (CMS sync, bulk publish, auto-send) check for the column first.
- Migration 066 (2026-10-21) adds the per-raw-material TSCA override
  (`raw_materials.tsca_status`). Deploy with `update.sh`; until it runs the
  raw-material override is ignored. The same release makes Section 15 check
  only provided CAS numbers (components without a CAS are assumed listed): press
  Bump ALL once after deploying so published sheets pick it up.
- Migration 067 (2026-10-22) adds the STOT "Not specified" marks
  (`cas_master.stot_se_not_specified`, `stot_re_not_specified`). Deploy with
  `update.sh`; until it runs the STOT tab hides the Not specified boxes and
  everything works as before. No bump is needed: a mark changes no printed text.
- No migration (2026-12-14, after 072): the hourly CMS sync no longer republishes
  products when CMS changes a raw material's vendor, description or Their Code
  (only a resale item's own sheet, which prints the description). SDS history
  pruning: see "SDS history pruning" below.
- Migration 072 (2026-12-14) adds `sds_versions` indexes for "latest published
  sheet" lookups (online build; run the update outside a bulk publish if you
  can). Bulk publish's automatic worker count is now one per core, 4-16.
- Migration 071 (2026-12-14) marks CMS Resale GL items (`raw_materials.is_resale`,
  set by the CMS sync) so bulk publish creates their first resale SDS, and adds
  the SDSs Not Sent page's check columns. The same release's `update.sh` sizes
  MariaDB's buffer pool to 40% of the RAM, live (`scripts/tune-mariadb.sh`).
  Performance snapshot (read-only): `sudo bash /var/www/sds-system/scripts/perf-check.sh`.
- Migration 070 (2026-12-14) lets the SDS send log record resale items
  (`sds_send_log.raw_material_id`, `finished_good_id` optional): auto-send,
  the send queue and the Shipped SDS ZIP send resale items' SDSs. Deploy with
  `update.sh`; until it runs, resale sends are logged with finished_good_id 0
  and the customer's send history shows no product code for them.
- Migration 069 (2026-12-14) adds the notification ticks on Admin → Users,
  `sds_send_queue.notified_reason` and `sds_publish_failures`. Deploy with
  `update.sh` (it also adds the hourly `cron/daily-notifications.php` line);
  until it runs, the Users pages, the emails and the 2am job behave as before.
  See "Notification emails" below.
- Migration 065 (2026-10-19) adds `bulk_publish_jobs.language_progress` for
  the queue page's "English done". Deploy with `update.sh`; nothing fails
  before it runs (the runner checks for the column, the page shows "—").
- Migration 075 (2026-12-17) adds the "No SDS required items" list
  (`no_sds_items`). Deploy with `update.sh`. Until it runs, the list is
  empty, its page says to run `update.sh`, and only raw materials can be
  marked. See "No SDS required items".
- Migration 076 (2026-12-18) adds the importer and product type lists of
  the Mexico / South America label (`label_importers`,
  `label_product_types`). Deploy with `update.sh`. Until it runs, the box
  on GHS Labels says to run `update.sh` and English labels print as before.
  See "Mexico / South America labels (Spanish)".
- Migration 079 (2026-12-24) adds `label_templates.archived_at` and gives
  the OL835 template a Private Label Item field in its empty bottom strip
  (not when a field of a changed layout reaches into it). It archives no
  template. Deploy with `update.sh`. Until it runs, Label Templates has no
  Archive button (OL835 prints private labels without the field, from
  v1.32).
  See "GHS labels: private label, manufacturer, colours, archived
  templates".

---

## Bulk publish — status & control

```bash
# Is bulk publish running right now? How many workers?
pgrep -af 'publish-worker\.php' | wc -l        # 0 = idle, otherwise the number of workers

# More detail — elapsed time per worker + recent log lines
ps -eo pid,etime,cmd | grep -E 'publish-worker|bulk-publish' | grep -v grep | sort -k2 -r
tail -n 30 /var/www/sds-system/storage/logs/cms-sync.log

# Stop all workers (SIGTERM ends each worker at once, mid-item; sheets already
# written stay, and the next run publishes any languages a product is missing)
sudo pkill -SIGTERM -f 'scripts/publish-worker.php'

# Which language pass is the run on? ("English pass complete after 1h 05m ...")
grep -E 'Publish order|pass complete|Missing languages' /var/www/sds-system/storage/logs/cms-sync.log | tail -n 8

# Check the job queue (last 10 jobs)
sudo -u www-data php -r '
$c = require "/var/www/sds-system/config/config.php"; $d=$c["db"];
$pdo = new PDO("mysql:host=".$d["host"].";dbname=".$d["name"].";charset=utf8mb4",$d["user"],$d["password"]);
foreach ($pdo->query("SELECT id, status, triggered_by, queued_at, started_at, completed_at,
                             eligible_fg_count, published_count, failed_count, error_message
                      FROM bulk_publish_jobs ORDER BY id DESC LIMIT 10") as $r) {
    printf("#%-4d %-10s by %-8s q=%s s=%s c=%s elig=%s pub=%s fail=%s%s\n",
        $r["id"], $r["status"], $r["triggered_by"],
        $r["queued_at"], $r["started_at"]??"—", $r["completed_at"]??"—",
        $r["eligible_fg_count"]??"—", $r["published_count"]??"—", $r["failed_count"]??"—",
        $r["error_message"] ? " err=".substr($r["error_message"],0,60) : "");
}
'
```

Admin UI for the queue: <https://sds-live/bulk-publish/queue> — Dismiss for
pending rows, Force fail for stuck running rows.

**Language order (2026-10-19).** Every bulk publish (Start button, the run
after Bump ALL, the hourly CMS-sync run) publishes English first, then
Spanish, German and French (`BulkPublishController::PUBLISH_LANGUAGE_ORDER`;
any other configured language after those). Each product stays on one worker,
and every worker does all its English sheets before its Spanish ones, so the
English sheets are out well before the run ends. Private-label documents are
published with their product's English sheets. The Bulk Publish Queue's
**Languages** column shows "✓ English done" with the time as soon as every
worker has finished its English sheets (migration 065,
`bulk_publish_jobs.language_progress`), and the Bulk SDS Publish page's
progress line says "English done.". The log prints
`Publish order: EN, ES, DE, FR` and one `… pass complete after …` line per
language. If a run is stopped, stalls or is killed (Apache restart), products
that already got some languages of their new version keep them, and the next
run publishes the missing languages, with their alias and private-label
sheets, at the SAME version (`Missing languages to complete: …` in the log,
"Products missing languages" on the Bulk SDS Publish page, where Publish All
starts such a run). A sheet deleted on Admin → SDS Versions counts as missing
too (owner, 2026-12-15: "We should not be able to retire a language for a
product"): the next run publishes that language again at the current version.
Deleting every language of a version makes the version below it current
again. A product counts as up to date only from its current version's FIRST
sheet, so a change made while the run was writing its other languages still
gets a full new version next time. The customer auto-send holds a shipment
line while its product's sheet in one of the customer's languages is older
than the English sheet it would send (`Waiting for languages: N` in the log),
at most 24 hours, so customers do not get a new English sheet with an old one
in their language; the line is sent once the languages are complete. The work
list is built once per job; a sheet (or private-label document) that a manual
publish replaced during the run is skipped, never overwritten from the older
version.

**Alias SDSs left behind (2026-12-22).** Owner: "It should also apply to all
aliases of the items that are impacted." Every new version of a product
publishes all its alias groups with it. An alias group can still get no
sheet at all from that version: all its languages failed in a bulk run, or
a publish on the SDS page or SDS Update Required failed or stopped in its
alias loop. Its older sheet was then sent, zipped and downloaded for ever.
Now bulk publish catches such a group up, whatever the new version was for
(a rule, a raw material change, the 2-year republish, a hand publish):
- **Which:** an alias group (one alias code, its pack sizes together) with
  published, not deleted sheets made from the product it points at now, but
  none published since the product's current version was first published
  (`BulkPublishController::aliasesBehind()`). It is published again in every
  language at its next number, with the product's current data and the
  version's change summary (a rule version: "Bulk publish (global hazard
  rule)"). The product's base SDS keeps its version.
- **Not:** a group with no sheet at all (published when it is first sent, as
  before), a group re-pointed to another product (its own 'source' plan, see
  "An alias that CMS points at another product"), a product bulk publish
  may not complete (blocked, inactive, No SDS required, the resale rules, a
  blank company phone), a product held after its new version failed (rule or
  2-year retry: its next new version publishes every alias group), and a
  rule product waiting for the per-run cap. Only the left-behind groups are
  published: the product's other alias groups and private label documents
  are left as they are.
- **Failing again:** a group whose publish failed in bulk publish in the
  last 24 hours waits ("held after a failed publish"), so a group that keeps
  failing is tried once a day, and never makes a new version every hour
  (nothing is written when it fails).
- **Where to see it:** the Bulk SDS Publish page counts them ("Alias SDSs
  behind their product's current version") and lists them (alias code,
  product, held or not). The run log says
  `Alias SDSs behind their product's current version: N (published again at
  their next number, every language)` with the first 20 as
  `CODE (product PCODE)` and `... and N more`, and a second list of held ones
  with the failure. `grep -A21 "Alias SDSs behind" /var/www/sds-system/storage/logs/cms-sync.log | tail -n 25`.
- **The publish pages say it too:** the SDS page (finished good and resale)
  and SDS Update Required's "Republish Selected" publish each alias group on
  its own: one group that fails no longer stops the others, and the page
  warns "These alias SDSs were not published and the next bulk publish will
  publish them: ACME-CY1 (Spanish, French), BETA-4410 (all languages)." A
  group never published from that product is named under "will be published
  when they are first sent". The base SDS is published as before (the
  success message is unchanged), and SDS Update Required still completes the
  product's row ("Their products were still marked done here: their base SDS
  is published."). The next bulk publish catches them up only when it may
  complete the product (its raw materials reviewed, its components
  published). These pages have no review gate, so they check that first
  (`BulkPublishController::aliasCatchUpBlock()`, the same lists the send
  holds use). For a product bulk publish cannot complete yet, they say
  "These alias SDSs were not published and bulk publish cannot publish them
  yet (a raw material in its formula is not reviewed, or a finished good in
  its formula has no published SDS): ACME-CY1 (all languages). Publish the
  product again once that is fixed." SDS Update Required then lists the
  product again with that reason ("Listed here again until their alias SDSs
  are published: E6391"), also when its aliases could not be read at all.
  "Republish Selected" completes that row like any other; if the aliases
  fail again, the product is listed again.

---

## 2-year republish

Owner, 2026-12-15: "I want to be sure we never have stale sheets that are
eligible to be published. So, once a sheet that is eligible to be published
hits 2yrs old since the last republish, it should be republished."

**The rule.** Bulk publish gives a finished good or resale item a new SDS
version when all of these hold:
- bulk publish can publish it (its raw materials are reviewed, its
  components can be published, a resale item has its composition or a sheet
  published by hand; not marked No SDS required, not inactive);
- its current version was first published 24 months ago or more. The time is
  the current version's FIRST sheet (UTC `published_at`), the same time the
  "up to date" rule uses. Any new version resets it (bulk, manual, SDS Update
  Required). Completing missing languages and deleting a sheet do not. Months
  are calendar months. When the month back does not have today's day, all of
  that month counts (on 31 August, 18 months back is the end of 28 February);
- it shipped in the last 3 years (see Scope).

It is published like any update: every configured language, its aliases, and
its active private label documents with "Automatically republish with the base
product" ticked. Everything due goes in the next run, all at once (owner).
A private label document made from a raw material (migration 077) has no base
sheet: it is due by its own current version's age, when its raw material
shipped (its code, a pack size, an alias, or the custom code of a private
label item made from it), and it is not held by a blank company phone. See
"Private label SDS (registry)", "Items made from a raw material".

**Setting.** Admin Settings → CMS Sync Schedule → **Republish SDSs older than
(months)**. Default 24. 0 = off. Until the page is saved once, the config key
`sds.max_sheet_age_months` is used (default 24).

**Scope.** Only products shipped in the last 3 years, read from the shipments
the CMS sync has imported (`shipment_detail`). Each sync imports the last
**Shipment History (days)** (default 1095 = 3 years) and never deletes older
rows, so a lower value does not shorten the scope. The history is shorter
only when the first import used a lower value (raising the setting fills the
gap at the next sync). A shipment line counts for a product by its item code,
a pack size of it (the code before the first "-"), an alias customer code
(with or without a pack extension), or a private label custom code (with or
without a pack extension) for the finished good it is made from. A product
that did not ship is left as it is, including components that never ship
themselves (a parent's new version does not need a new component sheet).

**A product that ships again.** The hourly sync imports the shipment first,
then runs bulk publish (which now counts the product as shipped and
republishes it), then emails the shipment. So the customer gets the new sheet.
This needs "Auto-run Bulk SDS Publish after every CMS sync" ticked. With it
off, the current sheet goes out as before, and the Bulk SDS Publish page says
so. If the republish fails (below), the current sheet goes out too.

**When it is not republished.** Listed on the Bulk SDS Publish page (card
**2-year republish**) and, for users with "Missing information notification"
ticked, in the 2am email ("SDSs over 2 years old not republished"), with why:
- Blocked: a raw material not reviewed, a component that cannot be
  published, a resale item without its composition. A raw material not
  reviewed or a resale item without its composition holds its SDS emails in
  SDSs Not Sent until it can be published (as for any product bulk publish
  cannot publish). A component that cannot be published holds them only when
  the product's sheet is out of date anyway; when only its age is due,
  customers are still sent the current SDS.
- Failed: a publish check stopped its new version (missing hazard data,
  Section 14 "Not determined", a trade-secret Prop 65 chemical, a PDF error).
  It is tried again 24 hours after the failure (`sds_publish_failures`), not
  every hour. Only a failed new version counts: a language missing from the
  current version (a stopped run, a deleted sheet) is still completed every
  hour as before, and its failures never hold the 2-year republish. A check
  that fails in one language (such as an incomplete Section 14 override on the
  German tab) stops every language of the new version. Until then customers
  are still sent the current SDS.
- Frozen private label documents (the tick box above is off). Never
  republished here; use the Republish button on the item. Private label
  documents are never emailed.
- Company emergency phone blank: nothing is published for a due product, not
  even its private label documents, until the phone is entered (otherwise its
  private labels would be republished every hour). Customers are still sent
  the current SDS.

The 2am email table has a **Customers** column that says this for each row
("Not sent: its SDS emails are held in SDSs Not Sent …", "Still sent the
current SDS." or "Not emailed: private label documents …"). On the Bulk SDS
Publish page a blocked row's Why ends with the same customer effect.

**What is written.** Change summary "Bulk publish (2-year republish)" on
finished-good and alias sheets, "Bulk publish (private label, 2-year
republish)" on private label documents. Resale sheets keep "Bulk publish
(resale)" (any other summary counts as published by hand). A 2-year
republish that is stopped part-way is completed with the same change
summaries (read from the version's first sheet). The audit actions
are the usual `bulk_publish*` ones (purged by housekeeping) with `age_due` in
the data. The run log adds `Due for 2-year republish: …`, `Over 2 years old
but blocked: …`, `2-year republish retried later …`, `Frozen private label
documents over 2 years old …` and `Over 2 years old, not shipped in the last
3 years …` lines, and the work-items line says `N for the 2-year republish`.

**What customers get.** A new version, as with any update. Customers on the
modes that send when the SDS changes get it with their next shipment of the
product; "every order" customers as before. Private label documents are never
emailed. The sheet is made with the current code, so its wording or layout can
differ from the old one even when no data changed, and a product can now fail
a publish check it passed two years ago.

**Volume and timing.** Measured on CMS (shipments, 2026-12-16): in the last
3 years CMS shipped 19,668 lines to 475 ship-to codes: 3,452 item codes
(3,105 products after removing pack extensions) and 3,594 alias codes (item
names that differ from the item code; 3,770 item names in all). CMS
has 6,089 product codes with a costing recipe, so about half the products are
in scope. Not measured: when the current sheets were first published. Probably
most date from October to December 2026 (Bump ALL and the engine updates), so
the first big wave would be due around October to December 2028, in one long
job (hours, like Bump ALL). Run the query below (checklist 3.8t step 0) for
the real dates. Sheets already older than 24 months are due in the first run
after the deploy. The hourly cron run is safe from the
06:00-07:00 UTC Apache restart; a **Publish All SDS** started from the website
is killed by it. To see when sheets fall due (finished goods; includes
products that are blocked or did not ship, so it is an upper bound):

```bash
sdsq 'SELECT DATE_FORMAT(t.first_at + INTERVAL 24 MONTH, "%Y-%m") AS due_month, COUNT(*) AS products
FROM (SELECT sv.finished_good_id, MIN(sv.published_at) AS first_at
      FROM sds_versions sv
      JOIN (SELECT finished_good_id, MAX(version) AS v FROM sds_versions
            WHERE status = "published" AND is_deleted = 0 AND alias_id IS NULL AND finished_good_id IS NOT NULL
            GROUP BY finished_good_id) cur ON cur.finished_good_id = sv.finished_good_id AND sv.version = cur.v
      JOIN finished_goods fg ON fg.id = sv.finished_good_id AND fg.is_active = 1
      WHERE sv.status = "published" AND sv.alias_id IS NULL
        AND EXISTS (SELECT 1 FROM formulas f WHERE f.finished_good_id = fg.id AND f.is_current = 1)
      GROUP BY sv.finished_good_id) t
GROUP BY due_month ORDER BY due_month'
```

For resale items use `raw_material_id` in place of `finished_good_id`, with
`finished_good_id IS NULL`, and leave out the two `fg`/`formulas` lines. The
Bulk SDS Publish page shows the exact numbers (due now, blocked, failed,
frozen, not shipped). Each product due gives one sheet per language, plus its
aliases and private label documents in every language.

**Deleted sheets come back.** Sheets deleted on Admin → SDS Versions that are
the newest in their language are published again by the first run after the
deploy (`Missing languages to complete: …` in the log). The sheet published
again keeps its version number but is a new row. When the deleted sheet is
the English one, a customer on a "send when the SDS changes" mode who already
had that version is emailed it again with their next shipment (sends compare
the English sheet). A Spanish, French or German sheet that bulk publish
publishes again is not sent again. An alias sheet still missing a language
when it ships is published again by the send itself
(`AliasPublisher::ensurePublished()`), as a new version in every language,
and is sent; with **Auto-run Bulk SDS Publish** ticked, bulk publish runs
first in the hourly cron and fills the language in at the same version, so
this happens only when it is off or the shipment arrives before the next
run. Count them first:

```bash
sdsq 'SELECT COUNT(*) FROM sds_versions d
WHERE d.status = "published" AND d.is_deleted = 1
  AND NOT EXISTS (SELECT 1 FROM sds_versions l
      WHERE l.status = "published" AND l.is_deleted = 0 AND l.language = d.language AND l.version >= d.version
        AND l.alias_id <=> d.alias_id AND l.finished_good_id <=> d.finished_good_id AND l.raw_material_id <=> d.raw_material_id)'
```

Only those at their product's current version come back, and only for
products bulk publish can publish, so the real number can be lower. Once a
deleted sheet has been published again, Admin → SDS Versions refuses to
Restore it ("Not restored: bulk publish has already published this sheet
again …"): two live sheets of one version would make the send path pick the
old one and send that version to customers again.

---

## CMS sync — status & settings

```bash
# Current sync settings (enabled, interval, last run, etc.)
sudo -u www-data php -r '
$c = require "/var/www/sds-system/config/config.php"; $d=$c["db"];
$pdo = new PDO("mysql:host=".$d["host"].";dbname=".$d["name"].";charset=utf8mb4",$d["user"],$d["password"]);
foreach ($pdo->query("SELECT `key`, `value` FROM settings WHERE `key` LIKE \"cms_sync.%\"") as $r) {
    echo str_pad($r["key"], 32) . " = " . $r["value"] . "\n";
}
'

# Live tail the sync log
sudo tail -f /var/www/sds-system/storage/logs/cms-sync.log

# Cron entry (confirm schedule)
sudo -u www-data crontab -l | grep cms-sync
```

The sync runs at `7 * * * *` (every hour at HH:07). The
`cms_sync.interval_hours` setting only enforces the gate when set to a value
greater than 1, so `1` means "fire every cron tick".

### Formula recipes and pack recipes (2026-12-16)

A CMS item with a costing recipe is one of two things:

- **A formula recipe.** The item is a product with a formula. The sync
  imports it as a finished good. Rule: the recipe number has a dot
  (`E6143.03`), or the item code has no pack extension (no `-`).
- **A pack recipe.** The item is a pack size: packaging plus a product,
  for example `E4846-50` (5 lb can) or `3UC47111-3G` (3.5 gallon pail).
  Its recipe number is the item code. It is never a raw material itself.

Why the second part of the rule: owner, 2026-12-16, "A dotless recipe is
in error. It was a data entry error by a human, but we cannot change a
recipe number once it has been created so it's stuck in the system
forever." That is E1325 (recipe number `E1325`). It is the only item with
a dotless recipe number and no pack extension. It is now a finished good
with its formula (E1020-53 95%, FLR0802 4.2%, 2AK0100 0.8%), and its pack
sizes E1325-50 and E1325-10 resolve to it.

One function holds the rule: `CMSImportService::isFormulaRecipe()` (SQL
form `formulaRecipeSql()`). The import, the preview and
`scripts/cms-check-item.php` all use it.

**A recipe line that is a pack size** resolves like this:

1. The pack size of a finished good (code or base before the `-` is a
   finished good) becomes that finished good. `3UC47111-3G` is the finished
   good `3UC47111`. This is unchanged.
2. Otherwise it becomes its contents: the pack recipe's lines that are not
   in the Packaging GL group. `E4846-50` is the Resale item `E4846-3G`;
   `E1062-1G` is the Resale item `E1062`. Each content line gets
   (recipe line %) x (its share). The pieces of one line add up to exactly
   that line (4 decimals; any rounding remainder goes on the largest piece).
3. Contents are raw materials (made or matched like any recipe raw
   material), finished goods, or pack sizes again (followed up to 5 deep).
   A Resale item uses its own raw material if there is one. If not, it
   uses the oldest raw material with the same code before the `-`. Before
   30 July 2026 the sync made pack items like `E4846-50` and `E1062-1G` into
   raw materials. Where those rows still exist, `E4846-3G` can map to
   `E4846-50` and `E1062` to `E1062-1G`, so the formula shows those codes.
4. The contents must total 100%. If they do not, or a line cannot be
   resolved, the sync shows one error for the recipe and does not create
   the formula. Made-up example: `Formula for X100: pack item 'X200-1G'
   (recipe X200-1G) contents total 60.0000%, not 100% (packaging left
   out). Formula not created.`
5. The next sync tries that formula again, and shows the error again until
   it works. This also holds for a new item: the preview lists it under
   Revised Formulas with old recipe "—" until its formula is made.

The same raw material can appear on two lines of a formula (992 CMS
recipes already do this, with 1,014 repeated items). Calculations add the
lines up, so pack contents are not merged into other lines.

Check one item: `sudo -u www-data php scripts/cms-check-item.php E4846-50`
shows whether it is a formula recipe or a pack size, and the pack recipe's
lines with the contents total.

### Which recipe the sync uses (2026-12-16)

Owner, 2026-12-16: "I want you to make sure that if we make an old recipe
active it should generate a new sds for what is now the active recipe
version."

When an old recipe is made active in CMS, CMS makes it active and the
product's other recipes inactive. It does not always move the product's
costing recipe. The sync used to follow only the costing recipe, so the SDS
stayed on a recipe that production no longer uses.

A recipe is **live** when it is active and published in CMS (Inactive 0,
IsPublished 1). A product's recipes are the recipes whose PK line is that
product. The sync uses:

1. the costing recipe, when it is live;
2. otherwise the product's live recipe. If there are several, the one
   published last (then the highest CMS recipe id);
3. otherwise the costing recipe (nothing is live: a discontinued product).

On 2026-12-16 that is the costing recipe for 6,059 of the 6,066 products
(6 of them discontinued). The other 7 use their live recipe: E1618
(costing E1618.02, uses E1618.01), E1902 (E1902.03, uses E1902.02), E4409
(E4409.02, uses E4409.03), E4877 (E4877.04, uses E4877.03), E6378
(E6379.01, uses E6378.01), 5UC0865 (5UC0865.04, uses 5UC0865.03) and
5UC0866 (5UC0866.02, uses 5UC0866.01).

When the recipe the sync uses changes, the product shows as revised. The
import makes a new formula from that recipe, with the note "Updated from
CMS recipe E1902.02 (was E1902.03)". The next bulk publish then publishes a
new SDS version, once every raw material in the formula is reviewed. This
works whether or not CMS also moves the costing recipe, and the same way
when the newer recipe is made active again.

- **Drafts.** A recipe that is active but was never published is not live.
  9 products have one: 2AK0100.03, 2UB02106.03, 5UC0856.03, E1620.01,
  E1832.01, E3995.02, E6117.02, E6993.01 and E8274.03. They were never
  used in production. The sync ignores them.
- **E6378.** Its costing recipe is E6379.01. That recipe has E6379's
  number, but its PK line is E6378 (it was published 2 minutes after
  E6378.01), and it is inactive. The sync uses E6378.01, E6378's live
  recipe.
- **Sub-components.** A product used inside another product's recipe is
  read through the recipe the sync uses for it too. The recipe scan looks
  for raw materials in the live recipe, not in the inactive costing recipe
  (the live 5UC0865.03 uses ODC0811; the inactive 5UC0865.04 uses ODC0817
  instead). This does not stop a raw material from being created: the
  GL-group import still imports the raw materials in the Raw Material and
  Resale GL groups, whichever recipe is used. ODC0817 is in the Raw Material
  GL group, so it is still imported.
- **On screen.** CMS Import lists the products whose recipe is not the
  costing recipe ("7 item(s) use their active recipe, not the CMS costing
  recipe"), for example "E1902: E1902.02 (active recipe; the CMS costing
  recipe E1902.03 is inactive)". **Preview Import** shows the same list,
  and its Revised Formulas table names the recipe used.
- **Check one product.** `sudo -u www-data php scripts/cms-check-item.php
  E1902` lists every recipe on the product's PK line (Inactive,
  IsPublished, DatePublished), marks the costing recipe and the recipe the
  sync uses, says why, and shows the recipe in the import log and the
  current formula. Its "Used as an ingredient in" list also shows a
  product's active recipe that is not its costing recipe, and marks a
  recipe the sync does not read, for example "5UC0865 ... recipe
  5UC0865.04 (not used by the sync: 5UC0865 uses 5UC0865.03, its active
  recipe)" for ODC0817.

The rule is one function, `CMSImportService::chooseActiveRecipe()`. The
sync, the preview and the check script all use it. The sync reads the
live recipes with one extra CMS query (`otherLiveRecipesSql()`).

### Messages on screen (2026-12-16)

Owner, 2026-12-16: "Errors should be shown until they are dismissed."

- A success message (green, at the top of the page) fades after 5 seconds.
- Other messages at the top of the page (errors, warnings, notes) stay
  until you close them with their **x** or leave the page. This includes
  the sign-in page.
- Error and warning boxes inside a page (for example the sync results
  error list) also have an **x** and stay until you close them. The error
  list text can be selected and copied.
- Other boxes inside a page (blue notes, green and grey boxes) have no
  **x**. They stay until you leave the page.
- On Bulk SDS Publish and Export, the **x** hides the error box. The next
  error shows in it again.
- The Bulk SDS Publish summary turns red when the run failed or some items
  failed. Then it has an **x** too. When it is green it has none.
- The **x** is drawn in the box's own text colour at full strength, so it
  is easy to see.
- The sync results page (CMS Import → Run Import) lists the errors. The
  cron sync and Run Full Sync show no errors on screen. They print them to
  `storage/logs/cms-sync.log`.

The layout loads `app.css` and `app.js` with `?v=<file time>`, so browsers
pick up a new version after a deploy without a hard refresh.

---

## Notification emails

Ticked per user on Admin → Users → Edit (migration 069, owner 2026-12-14):

- **SDS Not Sent Notification**: emailed by the hourly auto-send when a
  shipped item's SDS could not be sent, with the specific reason (which raw
  material, CAS or component). Each queue row once, again when its reason
  changes (`sds_send_queue.notified_reason`). Count in cms-sync.log:
  "Not-sent email: N shipment(s) reported".
- **Missing information notification**: daily at 2am America/Chicago,
  `cron/daily-notifications.php` (hourly line at :15; the script decides).
  Since 2026-12-17 it also has "SDSs over 2 years old not republished"
  (see "2-year republish").

```bash
# Preview the 2am email (prints every user's HTML, sends nothing)
cd /var/www/sds-system && sudo -u www-data php cron/daily-notifications.php --dry-run --force
# Send it now (records today's date, so 2am does not send again today)
cd /var/www/sds-system && sudo -u www-data php cron/daily-notifications.php --force
# Last date sent, and the log
sdsq "SELECT value FROM settings WHERE \`key\` = 'notifications.daily_last_sent'"
sudo tail -50 /var/www/sds-system/storage/logs/cron-notifications.log
# Who gets which email
sdsq 'SELECT username, email, notify_sds_not_sent, notify_missing_info FROM users WHERE is_active = 1'
```

The why for a product bulk publish may publish but that has no sheet comes
from `sds_publish_failures`: the latest bulk publish failure per sheet code and
language, kept when a run ends (finished, workers died or stalled).

---

## Prop 65 Lookup and the Prop 65 shipping report

Owner, 2026-12-16: "I also need a way to see what items trip prop 65 and
what raw material contains the CAS number that is tripping prop65. I should
be able to search by CAS number and see what items trip prop65 because of
that CAS number. I should also be able to search by internal code or alias
and see what CAS numbers trip prop65 and what raw materials are listing that
cas number."

**Prop 65 Lookup** (sidebar, under Reports; needs read access to Reports;
`/prop65-lookup`). One search box:

- **A CAS number** (`1333-86-4`, `CAS 1333-86-4`, `0001333-86-4` or
  `1333864`). It shows the Prop 65 list entry (or "not on the Prop 65
  list"), **Raw materials that list it**, and **Items**: every finished good,
  resale item and private label item with one of those raw materials, with
  its aliases, the raw material(s) and sub-components it comes through, the
  concentration in the item and the **SDS Prop 65 Warning** column.
- **An item code, alias or customer code**, with or without a pack
  extension (`R1005-50`, `E1043-5`). It says which item that is and lists
  every Prop 65 chemical in it with the same columns. A code resolves as the
  SDS send path resolves it: an alias to its finished good, or to the raw
  material its alias sheet comes from (the lowest id of the base). A
  private label custom code, which the send path does not handle, resolves
  to that private label item (`ACME-100` and `ACME-200` are two items,
  never merged). One more difference: the code of a resale raw material itself
  (`RSX-1`) always shows that raw material's own resale SDS. Today the send
  path takes a published sheet of the same base first (`RSX-5`'s); the
  page then says so. A pack variant with the same data as another raw
  material is named as typed ("RS500-5 (same data as RS500-1)"). A pack
  variant whose data differs is listed on its own and names the base's row
  ("differs from RSX-1 (the base's row)"). A private label item shows its
  manufacturer and the finished good it is made from. An inactive finished
  good, or a private label item made from one, is shown when searched for,
  marked inactive; it is left out of the lists. An alias of a base marked No
  SDS required, or of a base with no SDS source, says what it points at. A
  code that is an alias and also a finished good's own code, a custom
  code that two private label items share, or an alias or private label
  custom code that is also the code a resale item is shown under (`RS500`
  for `RS500-1`), gives a pick list of both. A code whose base is a resale base and that
  also reads as a private label custom code with a pack extension (`RS710-5`
  while a private label item has custom code `RS710`) gives a pick list too:
  the resale item first (the sheet the send path sends, and what the report
  and the shipped tick box count a shipment of it as), then the private
  label item.
- **A raw material code**: its Prop 65 listing and the items it is in. The
  **Conc. in Item** column shows what that raw material brings into the item
  (for a manual entry its % of the product, marked "raw material %"), with
  the item's total next to it when that differs. A resale raw material
  shows its own resale SDS. A raw material that gets no resale SDS of its
  own says so: the Prop 65 Report lists a shipment of it under "could not
  be evaluated".
- Several matches give a short pick list. A partial code or a description
  gives "Did you mean". Nothing found says so.
- **Shipped in the last 3 years** (off by default): only items shipped
  since then: a shipment of the item's code, a pack variant of it or one of
  its aliases, resolved as the Prop 65 Report resolves it. A private label
  item counts only for its own code (`ACME-100` shipped does not mark
  `ACME-300`). A custom code that several active private label items share
  (two manufacturers, one code) marks each of them: the shipment does not
  say which one it was. A private label item named after an alias counts
  when any pack size of that alias code shipped for its product
  (UV00-9500-2G or UV00-9500-84 for UV00-9500), not another alias code
  (UV00-9501-41), since 2026-12-17. It is listed under the code it prints
  (UV00-9500).
- **Download CSV**: the result as shown, one row per item and chemical.

The rules (one place, `Prop65TraceService`):

- A raw material lists a Prop 65 chemical when its edit page shows it:
  **Auto-detected (from composition)** (its CAS is on the Prop 65 list, any
  percentage) or a **Manual entry**. The edit page itself now reads its Prop
  65 section from the same code.
- A constituent CAS pasted with a hidden character (a no-break or
  zero-width space, a BOM, full-width digits) is not shown under
  Auto-detected on the edit page, but the SDS still matches it to the Prop
  65 list. The lookup and the report list it too, marked "CAS has hidden
  characters: not shown on its edit page, the SDS still matches it".
  Re-enter that CAS on the raw material. When the hidden character is in
  the Prop 65 list row instead, it says "Prop 65 list CAS has hidden
  characters": re-enter it on the Prop 65 List page. Such a CAS can also
  change what the SDS itself prints (carbon black pasted that way is not
  recognised as bound in a liquid), which the SDS column shows as it is. A
  **Manual entry** whose CAS has a hidden character is shown with the Prop
  65 list name and toxicity the SDS prints for it, marked "CAS has hidden
  characters: its edit page does not match it to the Prop 65 list, the SDS
  still does" and "Re-enter the CAS on the raw material." (its edit page
  shows the entry as before, with no name or toxicity filled in). An
  **Override** entry whose CAS has a hidden character keeps the name and
  toxicity typed on it (the SDS prints those) and is marked "CAS has hidden
  characters" with the same fix.
- One chemical typed two ways in one item (`110-54-3` in one raw material,
  `110-54-3` with a trailing or no-break space in another) is one row. Its
  concentration is the sum. The SDS tests each spelling on its own against
  0.01%, so the column says "below 0.01% in the product" when every one of
  them is below 0.01%, even if the sum is not.
- A name-only manual entry (no CAS) whose name is the name of exactly one
  Prop 65 list chemical (`Lead`; case and spaces ignored) is that chemical:
  one row per item, counted once in a CAS search and in the report's
  chemical summary (under the Prop 65 list name and toxicity). The SDS
  prints it once when the name is typed exactly as on the list; typed in
  other capitals (`LEAD`) the SDS prints that spelling as well.
- An item none of whose raw materials lists anything is left out of the
  lists. Its own page still runs the SDS before it says "its SDS prints no
  Prop 65 warning".
- The **SDS Prop 65 Warning** column is what the SDS says today, worked out
  with the SDS code from the current formula and raw material data, published
  or not. **Yes** means the warning names the chemical; **Yes (trace)** with
  the trace mark. Otherwise it says why: "below 0.01% in the product",
  "bound in liquid: no Prop 65 warning on the SDS" (carbon black, titanium
  dioxide and the other inhalation-only CAS in Admin Settings, in a product
  with a liquid raw material), "trade secret: SDS publishing is blocked",
  "not on the Prop 65 list and Override is not ticked", "CAS entered as
  0050-00-0 does not match the Prop 65 list entry 50-00-0 (re-enter it on
  the raw material)", "could not be evaluated: …" and a few others. An
  Override entry that gives carbon black another name is printed by the SDS
  even in a liquid, so it is "Yes".
- A chemical brought in only by an **Override** entry shows the name and
  toxicity typed on that entry, as the SDS prints them (with "Override
  entry; on the Prop 65 list as …" when its CAS is on the list).
- Concentration in the item: the SDS composition value. For a manual entry
  it is the raw material's percentage of the product (marked "raw material
  %"), as the SDS uses it.
- Items: active finished goods with a current formula, resale items and
  active private label items (same result as their finished good). A resale
  item is one per code before the `-`: the raw material its aliases get. A
  pack variant with the same Prop 65 data is folded into it ("Same Prop 65
  data"); one whose data differs gets a row of its own (its own resale SDS).
  Items whose base is marked No SDS required are left out.

**Prop 65 Report (CSV / PDF)** on the Reports page now uses the same rules.
Owner, 2026-12-16: "It should list anything that has prop65 listed on the
raw material edit page that is auto detected from composition or manually
entered." Every shipped item with such a raw material is listed, including
carbon black and titanium dioxide in a liquid (marked "bound in liquid: no
Prop 65 warning on the SDS"; owner: "List them, marked"). New column: **SDS
Prop 65 Warning**; the chemical summary adds **Items Whose SDS Warns**. (The
**Raw Material(s) Listing It** column of 2026-12-16 was removed on
2026-12-17; the Prop 65 Lookup page shows the raw materials.) Each shipped
code resolves as on the page:
as the SDS send path picks the sheet (aliases, finished good codes), except
that a shipped resale raw material is evaluated with its own resale SDS (its
own data), and a private label custom code (which the send path does not
handle) gets its private label item. A code whose base is a resale base
(`RS710-5`) is the resale item even when it also reads as a private label
custom code with a pack extension (`RS710`), because that is the sheet the
send path sends. Resale items and private label custom
codes are now evaluated instead of being listed as "could not be evaluated";
a plain raw material still is. A custom code that several active private
label items share counts as shipping each of them: the report lists each,
labelled with its manufacturer and the finished good it is made from
("DUPPL (Acme, made from E1043)"), each with the code's full quantity,
because the shipment does not say which one it was. Pack variants still
merge into one row, but a private label custom code keeps its own code, and
codes that resolve to different products are never merged. An alias line is
shown under the code its SDS prints, the alias code without its pack size
(2026-12-17): each alias code is its own row (UV49-8500 and UV49-9800, both
2UG0188), its pack sizes one row. A resale pack
variant shipped with the same data as another raw material is named as
shipped ("RS500-5 (same data as RS500-1)").

**Conc. column (2026-12-17).** Owner: "On the customer prop65 report, list
concentration of the cas number in the finished good in the Conc. column.
List trace if it's listed as a trace amount. Remove the raw materials
listing it column." The CSV (**Concentration**) and the PDF (**Conc.**) print
the same text (`Prop65TraceService::reportConcentration()`):

- **The concentration in the product**: the SDS composition value (a CAS
  typed two ways: the sum), up to 4 decimals with no trailing zeros
  (`0.25%`, `5%`).
- **trace** for a trace amount, by the SDS's own rule. The SDS's warning
  marks a name "(trace)" when every entry printed under that name is a trace
  amount: each composition row below the **Auto-Trace Threshold (%)** (Admin
  → Settings → California Proposition 65, default 0.1%), and each manual
  entry with **Trace** ticked. One entry that is not a trace amount is
  enough to drop the mark. A composition row adds up all raw materials: lead
  at 0.05% from each of two raw materials is one row of 0.1%, so `0.1%`, not
  `trace`. The SDS tests each row on its own, so a CAS typed two ways at
  0.06% each is two rows and `trace`, although the sum is 0.12%. The
  warning skips a composition row below 0.01%, so that row never drops the
  mark. This matters only when the threshold is set below 0.01%.
  - When the SDS names the chemical, the column follows its warning: `trace`
    exactly when the **SDS Prop 65 Warning** column says "Yes (trace)".
  - Carbon black and titanium dioxide bound in a liquid: the SDS works out
    the warning with them, then leaves them out. The column follows the mark
    they had there. Carbon black at 0.05% → `trace`. With a manual entry for
    carbon black without Trace that the SDS uses, on the same raw material
    or another one → `0.05%`. An Override entry that calls carbon black
    something else (for example "CI Pigment Black 7") stays in the warning,
    so its **Trace** tick decides the mark: carbon black at 5% plus such an
    entry with Trace ticked → `trace` (the SDS prints "CI Pigment Black 7
    (trace)", and the **SDS Prop 65 Warning** column says "Yes (trace)").
    With the threshold at 0.005%, carbon black at 0.008% plus a manual
    entry with Trace ticked → `trace` (the 0.008% row is below 0.01%, so
    only the entry counts).
  - When the SDS does not name it at all (below 0.01% in the product, trade
    secret, not on the list, no cancer or reproductive type, ...), the same
    rule on its entries: every composition row below the threshold (here a
    row below 0.01% counts too: with the threshold at 0.005%, lead at 0.008%
    and no manual entry → `0.008%`), and every manual entry the SDS uses
    with Trace ticked. That includes a
    manual entry on the raw material that lists the chemical under **CAS
    Constituents** (its edit page shows only the auto-detected row for that
    CAS; the SDS still reads the entry), so the column is the same whichever
    raw material the entry is on. A manual entry the SDS does not use (its
    raw material is not marked Prop 65, its CAS is not on the list as typed,
    an Override entry without a name, its CAS is a trade-secret CAS of the
    product's composition) does not count. The SDS skips that last one as a
    trade-secret conflict, so trade-secret DEHP at 0.06% plus a manual entry
    for DEHP without Trace → `trace`.
  - More examples: lead at 0.05% → `trace`; at exactly 0.1% → `0.1%`;
    carbon black at 5% bound in a liquid → `5%`; formaldehyde at 0.005% →
    `trace`; lead at 0.05% plus a manual entry for lead without Trace →
    `0.05%` (the SDS prints "Lead", not "Lead (trace)"); lead at 0.5% plus a
    manual entry with Trace → `0.5%`.
- **up to X%**: a chemical only manual entries bring in has no measured
  concentration. X is the share of the product of the raw materials with
  those entries, the figure the SDS uses for a manual entry. Each raw
  material counts once; two at 4% and 6% give `up to 10%` (the most there
  can be). `trace` when every entry the SDS uses has Trace ticked (when it
  uses none of them: every entry).
- A chemical in the composition shows its composition value, even when a
  manual entry also lists it. This includes a CAS that is not on the Prop 65
  list, listed by an Override entry on one raw material and in the
  composition of another: its composition value, not `up to X%` (the Prop 65
  Lookup page still shows the raw material %).
- **unknown** or **at least X%**: a raw material lists the chemical under
  **CAS Constituents** with **% Min**, **% Max** and **% Exact** all blank.
  One such row is enough, also when the raw material lists the CAS again on
  another row with a %. The SDS counts that row as 0%, so the amount in the
  product is not known (the Prop 65 Lookup page shows that raw material as
  "auto, — in raw material" when the blank row is its last row of that CAS).
  `unknown` when nothing else gives an amount; `at least X%` when the other
  rows or raw materials give X% (a pigment with 5% lead at 10% of the
  product, plus a pigment that lists lead with no %: `at least 0.5%`; a
  pigment at 5% of the product that lists lead twice, at 5% and blank, in
  either order: `at least 0.25%`). X is the least they give: a row with a
  range counts its % Min (lead 1-5% at 10% of the product: `at least
  0.1%`), and a row with only % Max counts 0 (with no other amount:
  `unknown`). This also holds for a CAS that is not on
  the Prop 65 list and is listed by an Override entry: a raw material of the
  product that lists it with no % makes it `unknown` or `at least X%` too.
  Still `trace` when the SDS warning marks
  the chemical "(trace)", as for every chemical it names. To show the real
  figure, enter the % on the raw material, or delete the blank row.
- **n/a**: unknown (not in the SDS composition, or the SDS could not be
  computed).

The CSV's header lines ("Concentration:") and a note under the PDF's table
heading ("Conc.:") say this, with the threshold in use: "trace" means the
SDS marks the chemical "(trace)" in its Prop 65 warning (carbon black /
titanium dioxide bound in a liquid: as marked there before the SDS leaves
them out); when the SDS does not name it at all, each of its composition
rows (all raw materials added up) is below the threshold and each manual
entry the SDS uses has Trace ticked. "unknown" or "at least X%" means a raw
material lists it without a percentage, X the least its other rows and raw
materials give. The PDF note takes three lines. A
report with no
rows has neither (no Concentration column). Excel shows a percentage cell such
as `0.125%` with two decimals (`0.13%`) unless the column is formatted with
more; the cell keeps the exact value (formula bar). The threshold is part
of every cache signature, so changing it makes the next report run the items
through the SDS rules again. The Prop 65 Lookup page and its CSV are
unchanged (their **Conc. in Item** and **Raw Material(s) Listing It**
columns stay). The deploy changes `Prop65TraceService.php`, which is part of
every cache signature: every cached result is stale until the post-deploy
warm-up has run (minutes).

**Speed.** Running a product through the SDS rules takes a fraction of a
second, so results are stored in `prop65_trace_cache` (migration 073) with a
fingerprint of everything they depend on. When anything changes (a formula, a
raw material, the Prop 65 list or settings, the SDS code or the English Prop
65 warning wording after a deploy), the next page load works it out again
before it shows it. Codes and names (raw material, sub-component) are never
taken from the cache, so a renamed code shows at once. If many items changed,
the page says "Working…" and reloads itself until it is done.
`cron/prop65-lookup-warm.php` does that work ahead of time (hourly at :40,
skipped inside a cron blackout window; `update.sh` also starts one run after
a deploy, as www-data, with `--ignore-blackout` so it runs inside a
blackout window too, and makes sure `storage/logs/prop65-lookup-warm.log`
belongs to www-data so the hourly run can write to it). `--stats` works
while a warm-up runs. `--ignore-blackout` skips only the blackout check;
`--force` also runs in a blackout window but empties the cache first.

```bash
# How many results are fresh / stale (computes nothing)
cd /var/www/sds-system && sudo -u www-data php cron/prop65-lookup-warm.php --stats
# Warm now (only stale items; --ignore-blackout runs it inside a cron blackout window too);
# --force empties the cache and recomputes everything
sudo -u www-data php cron/prop65-lookup-warm.php --ignore-blackout
tail -20 storage/logs/prop65-lookup-warm.log
# The cache is safe to empty at any time
sdsq 'SELECT COUNT(*), MAX(computed_at), SUM(compute_ms)/1000 AS seconds FROM prop65_trace_cache'
```

---

## SDS history pruning

Superseded SDS versions keep their stored snapshot (`sds_versions.snapshot_json`)
and hazard trace (`sds_generation_trace`): 83 of the 84 GB database in December
2026. `scripts/prune-sds-history.php` clears them for versions published more
than `--keep-days` ago (default 90) that are not among the newest
`--keep-versions` of their sheet (default 2). Every version row and every PDF is
kept, so the record of what was published and sent stays; drafts are never
touched. Batches are small and independent: the site stays usable, and an
interrupted run is safe to start again.

```bash
cd /var/www/sds-system
# 1. Dry run: what would go, and about how much space (changes nothing)
sudo -u www-data php scripts/prune-sds-history.php
# 2. Prune (long on a big history: run it in screen or tmux, or with nohup)
sudo -u www-data sh -c 'nohup php scripts/prune-sds-history.php --apply > storage/logs/prune-history.log 2>&1 &'
tail -f storage/logs/prune-history.log      # progress every 50 batches; Ctrl+C stops watching, not the prune
# 3. Give the space back to the disk: rebuilds both tables online. Outside a bulk publish;
#    it checks the free disk space first (it writes a compact copy of each table).
sudo -u www-data php scripts/prune-sds-history.php --optimize
```

Other retention: `--keep-days=365 --keep-versions=3`, or `--only=traces` /
`--only=snapshots`. Pruned data is no longer read even before `--optimize`; new
versions reuse its space. With MariaDB binary logging on, purge old binary logs
afterwards (the removed data is written there too).

---

## PHP and libraries

PHP 8.4 since 2026-12-14 (php.net security support until 31 Dec 2028; 8.1
ended 31 Dec 2025, 8.2 ends 31 Dec 2026). Libraries (`composer.lock`):
PHPMailer 7.5 and TCPDF 7 (with tc-lib-pdf), which need PHP 8.2 or newer.

```bash
cd /var/www/sds-system
# What would change (changes nothing)
sudo bash scripts/upgrade-php.sh
# Upgrade (update.sh offers this itself); refuses while a bulk publish runs
sudo bash scripts/upgrade-php.sh --apply
# Back to the previous PHP (Apache and the php command); PHP 8.4 stays installed
sudo bash scripts/upgrade-php.sh --rollback
# Check
php -v                                   # the php command (cron, bulk publish)
ls /etc/apache2/mods-enabled/ | grep php # Apache: expect php8.4.conf and php8.4.load only
php -m | grep -iE 'pdo_dblib|pdo_mysql|gd|intl|mbstring|zip'
# PHP updates (installed automatically; Apache runs them after its next restart)
apt list --upgradable 2>/dev/null | grep -i php
```

- `--apply` adds the PHP maintainer's repository (`/etc/apt/sources.list.d/php.sources`,
  packages.sury.org/php, the successor of the frozen ppa:ondrej/php; Ubuntu
  22.04 and 24.04), installs `php8.4-X` for every installed `php8.1-X`
  (including `php8.4-sybase`, the CMS sync's SQL Server driver), copies the
  php.ini settings changed by hand to `/etc/php/8.4/{apache2,cli}/conf.d/99-sds-carried-over.ini`,
  checks every required module loads, then switches mod_php and
  `update-alternatives` (cron and bulk publish workers use `/usr/bin/php`).
  If Apache does not come back on 8.4 it switches back to the old PHP by itself.
- That `99-sds-carried-over.ini` is read after php.ini, so its settings win:
  change those settings in that file, not in php.ini.
- Updates: Ubuntu's own PHP got security updates from unattended-upgrades.
  `--apply` adds the repository to them (`/etc/apt/apt.conf.d/51sds-php-updates`,
  origin deb.sury.org), so PHP 8.4 updates install the same way. mod_php runs a
  new version only after Apache restarts: `sudo systemctl restart apache2`,
  outside a bulk publish. The repository also carries newer builds of some
  libraries PHP uses (for example libgd); a manual `apt upgrade` takes them too.
- Rollback: the libraries need PHP 8.2+, so `--rollback` refuses to switch to
  PHP 8.1 (every page would stop); going back to 8.1 means redeploying the
  release before 2026-12-14 first. A rollback to 8.2/8.3 is held
  (`/etc/php/.sds-php-held`): `update.sh` carries on without asking until
  `--apply` is run again.
- The repository's 8.4 support on 22.04 ends June 2027 (deb.sury.org); moving
  the VM to Ubuntu 24.04 before then keeps PHP 8.4 updates until May 2029.
- TCPDF 7 (owner decision 2026-12-14, after seeing the layout differences):
  TCPDF 7 is the tc-lib-pdf engine behind the old TCPDF API, so the code was
  adapted (no open advisories; remote loading is off by default):
  - Fonts: tc-lib-pdf ships no fonts. The 14 core font metrics (Helvetica,
    Courier, ...; Adobe AFM licence) are in `resources/fonts/tcpdf/core`, found
    through `K_PATH_FONTS` (`src/Helpers/functions.php`), so no font build is
    needed at deploy.
  - Local files: TCPDF 7 reads only allowlisted folders; `K_ALLOWED_PATHS` adds
    public/ (logos, uploads, pictograms), resources/ and storage/, so cron and
    bulk publish workers (not run from public/) print images too.
  - `src/Services/PdfTextMetrics.php` measures wrapped text exactly as TCPDF 7
    draws it (its own getStringHeight() is an estimate that undercounts
    lines). It calls protected facade methods, so after any
    `tecnickcom/tcpdf` update re-run `tests/Services/Tcpdf7LayoutTest.php`
    and compare PDFs before deploying.
  - SDS (`PDFService`): text flows line by line across page breaks as in
    TCPDF 6 (`flowText`), empty table cells keep their borders (`tableCell`),
    section bars, table headers and sub-headings stay with what follows
    (`keepWithNext`, TCPDF 7 only: TCPDF 6 left some at the foot of a page).
  - GHS labels (`LabelPDFService`): the statement area lays out its own lines
    from the core font metrics (see "GHS label statements" below), so it
    prints the same on both engines; pictograms are downsampled to 300 dpi
    with GD as TCPDF 6 did (TCPDF 7 ignores the dpi setting and made label
    PDFs 10x larger).
  - Compared with TCPDF 6 on the same data (2026-12-15): GHS labels
    pixel-identical (before the owner's label changes below, which also print
    identically on both); SDS sheets keep their page breaks and line positions
    (within 0.1 mm) apart from headings that now move with their content;
    reports print "1 / N" and are no longer cut off at the page edge; an
    empty Ross report description cell keeps its border. TCPDF 6's hidden
    "Powered by TCPDF" text is gone.
  - The code still runs on TCPDF 6 with unchanged output, so if
    `composer install` fails during an update the old libraries keep working.
- Section 8: a value that wraps in a narrow column (Type, Value, Units, Conc%)
  used to lose its second line ("ACGIH TLV-STEL" printed "ACGIH TLV-"); every
  column is measured now.
- Section title bars (2026-12-15): a title wider than the bar is set smaller
  until it fits on the line (down to 8 pt; it wraps only beyond that), so it
  prints in full. Only German Section 8 needs it ("... PERSÖNLICHE
  SCHUTZAUSRÜSTUNG", 9.7 pt; it used to print "... PERSÖNLICHE SCHUTZAU").
- GHS label statements (owner, 2026-12-15; `LabelPDFService::statementLayout()`,
  every template and the legacy big/small labels):
  - One combined area in one field (owner: "Shouldn't it just be one
    field?"): templates have one "Hazard & Precautionary Statements" field
    (`statements`). A bold "Hazard Statements:" at the statement size, the
    hazard statements, then on the same line (no blank line) a bold
    "Precautionary Statements:" and the precautionary statements.
  - Older templates had a hazard field and a precautionary field.
    `LabelTemplate::mergeStatementFields()` puts one field over the
    rectangle around both, in the hazard field's place and at its font
    size, unless another field overlaps that rectangle. Stacked fields
    become one tall field (OL575WR, OL800WX: no line break where the text
    used to jump fields). Side-by-side fields become one wide block, lines
    the full width (OL2097WR, OL835). One old field alone is renamed.
    A hazard or precautionary field under 1 mm x 1 mm does not count (it
    never printed), and a Statements field that small is replaced; any
    other field in the way counts, printed or not.
  - The two fields also stay when a line that prints past its own field
    would end up under the merged field (review 2026-12-15: merged, the
    statements printed over a lot number that ran into the space beside
    the old fields). The lot number and the net weight print on one line
    that runs on past a field too narrow for it, and draw a line under
    their row across the label, so their row must not reach the part of
    the rectangle neither old field covered; nor may a signal word, which
    prints centred, up to 12 mm wide at 6 pt. Below the field they reach
    2.6 mm from its top when it is shorter (the 6 pt floor), the signal
    word also 1.2 x its height (it is sized to the height and prints a
    little low) (`LabelTemplate::printReach()`; measured, and checked by
    LabelStatementRulesTest). The stock templates are not affected.
  - The rule runs when a label prints (a template not yet converted still
    prints one field), when the template editor opens a template (saving
    stores it), and in `scripts/convert-label-statement-fields.php`.
    `update.sh` runs that with `--apply` (Step 8b), the installers after
    their migrations. Without `--apply` it writes nothing. It prints one
    line per template: "converted", "kept two fields: <field> in the way"
    or "nothing to do". Safe to re-run.
    `sudo -u www-data php scripts/convert-label-statement-fields.php [--apply]`
  - A template that keeps its two old fields (another field in the way)
    shows them in the editor as "Hazard Statements (old)" and
    "Precautionary Statements (old)". They print as linked frames: the text
    fills the hazard field and continues in the precautionary field (top to
    bottom; where they overlap, the later one keeps only its largest part
    clear of the other: below, beside or above it). The editor no longer
    offers the old fields. Next to a Statements field they print nothing.
  - Words only, no H or P codes; each text once (case, spaces and closing
    punctuation ignored), one full stop after each. A code with no text
    prints its GHS words (sub-codes such as H350i and H360FD included); a
    code with no words is logged and counts as missing.
  - Hazard statements in H-code order. All hazard statements first, then as
    many precautionary statements as fit (P2xx/P3xx before P4xx/P5xx) with
    "See SDS for more precautionary statements.", or "See SDS for
    precautionary statements and more information." when none fit. If not
    every hazard statement fits: most to least hazardous (signal word, then
    category, then H code) as many as fit, then "See SDS for more hazard
    statements, precautionary statements, and more information." (none fit:
    "See SDS for hazard statements, precautionary statements, and more
    information."). A hazard statement is never dropped to make room for a
    precautionary note.
  - Size: the label's size (the field's `font_size` or the template default)
    down in 0.25 pt steps to 6 pt, the largest that fits; only a "See SDS"
    note printed alone, on a field too small for its heading at 6 pt, goes
    below 6 pt (`NOTE_MIN_FONT_SIZE`, 1 pt). A field narrower than the
    widest character at a size is left out at that size (with two old
    fields, the text goes on in the other one; review 2026-12-15).
  - Tests: `tests/Services/LabelStatementRulesTest.php` (an oracle written
    from these rules, every stock and odd user layout, both engines, no
    text over other text),
    `tests/Services/LabelTemplateStatementsFieldTest.php` (the one-field
    rule, the editor, the script and `update.sh`) and
    `tests/Services/LabelCombustibleDustStatementTest.php`.
- GHS labels for products with no hazards (owner, 2026-12-17: "the majority
  of the label is blank ... It will give customers confidence that the
  label is complete and not blank in error"; `LabelPDFService`, every
  template, the legacy big/small labels and private label labels):
  - No pictograms: "No GHS pictograms required." in the pictogram field,
    centred across it and in the middle of its height. Legacy labels: on
    one line where the pictograms go, and the statements start below it.
    Regular text, never larger than the statements and never below 6 pt:
    the largest size at which it fits on one line (not classified: 7 pt on
    OL575WR, OL800WX and OL2097WR, 6.5 pt in OL835's narrow pictogram
    column, 6 pt on the legacy labels), else wrapped at spaces; nothing in
    a field too small for it at 6 pt. A pictogram code whose picture file
    is missing is not "none": nothing prints there, as before.
  - A classified product with no pictogram gets the note only when nothing
    in its classification calls for a pictogram (lead decision,
    2026-12-17): no Section 2 hazard class whose GHS default has one, and
    no hazard statement code that has one. For example, H227 alone or Eye
    Irritation 2B alone keeps the note. A class or code the system does
    not know counts as having one. A hazard override that lists "Skin
    Corrosion | Category 1B" and leaves Pictograms blank gets no note: the
    pictogram area stays blank, as before. No note either when there is no
    hazard class and no H-code (a hazard override with only a Signal Word).
  - No hazard statements and no precautionary statements (and no signal
    word or pictogram): the statement area prints "Hazard Statements: None
    required. Precautionary Statements: None required." (the two headings
    bold) and, when the product is not classified, "Not classified as
    hazardous under OSHA 29 CFR 1910.1200." Not classified is the SDS's own
    test: the SDS then prints "This product is not classified as hazardous
    under OSHA 29 CFR 1910.1200." in Section 15. A classified product gets
    the two "None required." only, and only when every hazard class has no
    label elements: no H-codes and none by default (Type G of Self-Reactive
    Substances or Organic Peroxides). Self-reactive is also read by its GHS
    and OSHA names, for example "Self-reactive chemicals". Same size rules
    as statements (the label size down to 6 pt, never below). Where it does
    not fit at 6 pt: without the OSHA sentence, then "No hazard or
    precautionary statements required.", then nothing (logged).
  - A label with a signal word or a pictogram but no statements (the hazard
    engine never makes one) prints nothing in the statement area, as
    before: "None required" would not be true there. Nor does any other
    classified product with no statements (lead decision, 2026-12-17): a
    hazard override that lists a hazard class other than Type G but leaves
    H-Codes, P-Codes, Pictograms and Signal Word blank, or a class whose
    H-code has no statement. The label never says nothing is required
    when the classification carries label elements.
  - SDS preview: a Hazard Classification Override in Replace mode that
    lists a Hazard Class without its H-Codes shows "Hazard override
    warning: ..." in the Warnings box, naming those classes. Not for a
    Flammable Liquids class: the system fills in its H-code, P-codes,
    pictogram and signal word. That needs its category (Category 1 to 4):
    Flammable Liquids with no category, or Category 5, gets no H-code and
    is named unless one of H224-H227 is among the hazard statements
    (entered in H-Codes, or filled in for another Flammable Liquids class
    with Category 1 to 4). Not for a Type G. A class the system does
    not know, or Combustible Dust (it has no H-code), is named only when
    Section 2 shows no H-code at all, so not next to a Flammable Liquids
    class with its category (1 to 4). The warning also shows when the
    override has a Signal Word or Pictograms but no Hazard Classes and no
    H-Codes. It never prints and never blocks publishing. Fix it on the
    finished good: enter the H-Codes, P-Codes, Pictograms and Signal Word.
  - The signal word stays blank when there is none. Labels print in
    English only (the label page always builds the English SDS), so the
    wording is not translated.
  - Labels with pictograms and statements print exactly as before.
  - Tests: `tests/Services/LabelNoHazardsTest.php` (the pictogram note,
    fall-backs, no overlaps on every stock template and legacy size; N6
    classifications that carry label elements; N7 the GHS default lookup,
    `GHSHazardData::labelElements()`, and the override warning) and
    `tests/Services/LabelStatementRulesTest.php` (S9: the statement area
    against its oracle on every layout).
- Label net weight (2026-12-15): "NET WT: ..." ends 1 mm inside its field's
  right edge (it printed 1 mm past it, under the colour box on OL835), and
  never under a colour box in its row (0.5 mm gap, the default top-right box
  too). On OL800WX the 11.7 mm field is narrower than the text even at 6 pt,
  so it runs on to the left into the free space. It never comes closer than
  1 mm to the lot text (lot numbers are 9 digits): when there is no room
  left of its field it runs on to the right into free space up to the
  colour box or the next field, and only then is set smaller, down to 4 pt
  (`renderNetWeight()`, `netWeightLimits()`).
- Label colour box (owner, 2026-12-15: "The bottom of the color box should
  align with the horizontal divider line"): no divider line under the lot /
  net weight row crosses the box. It keeps its larger part: normally the
  part above, so its bottom ends on the line; a box mostly below the line
  keeps the part below. x and width stay (`LabelPDFService::colorBlockSpan()`,
  every template including the default top-right box). OL800WX's and
  OL575WR's boxes hung 2-3 mm below the line; OL835's and OL2097WR's already
  ended on it. The template editor still shows the field as placed; the
  label clips it. `tests/Services/LabelTopRowTest.php` (net weight and
  colour box).
- Label signal word (owner, 2026-12-18): DANGER (PELIGRO) prints bold black
  like WARNING on every label; it was red. SDSs unchanged.
- To upgrade a library: run `composer update <package>` on a test copy with
  PHP 8.2 as the platform (the `composer:2` image works), run the test suite,
  compare rendered PDFs and a test email with the old version, then commit
  `composer.lock`. `update.sh` installs exactly the lock.

---

## Wipe / regenerate

```bash
# Wipe all published SDSs (DB rows + PDFs; raw data untouched)
sudo -u www-data php /var/www/sds-system/scripts/wipe-all-sds.php --confirm

# Re-run regulatory seed (idempotent — only inserts missing rows)
sudo -u www-data php /var/www/sds-system/seeds/seed_regulatory.php

# Import OEHHA Prop 65 CSV (dry-run by default; --confirm to apply)
sudo -u www-data php /var/www/sds-system/scripts/import-prop65-list.php /tmp/p65chemicalslist.csv
sudo -u www-data php /var/www/sds-system/scripts/import-prop65-list.php /tmp/p65chemicalslist.csv --confirm

# Re-save all RMs with manual Prop 65 data (applies prune + freshness)
sudo -u www-data php /var/www/sds-system/scripts/resave-prop65-raw-materials.php           # dry-run
sudo -u www-data php /var/www/sds-system/scripts/resave-prop65-raw-materials.php --confirm

# Smoke test for SDS-bump suppression (mutates one RM, restores cleanly)
sudo -u www-data php /var/www/sds-system/scripts/smoke-test-sds-bump.php [<rm_id>]

# Delete per-product SDS text overrides that merely repeat the automatic text (audit #36, one-off)
sudo -u www-data php /var/www/sds-system/scripts/cleanup-default-overrides.php            # dry-run, prints counts
sudo -u www-data php /var/www/sds-system/scripts/cleanup-default-overrides.php --apply    # delete them
sudo -u www-data php /var/www/sds-system/scripts/cleanup-default-overrides.php --fg=123 --verbose   # one product, row by row
# Second pass: blank rows, retired Section 15 OSHA/TSCA rows, old automatic text saved by the pre-#36 editor (audit #1, Q12)
sudo -u www-data php /var/www/sds-system/scripts/cleanup-legacy-overrides.php            # dry-run, lists kept Section 9/14/15 rows
sudo -u www-data php /var/www/sds-system/scripts/cleanup-legacy-overrides.php --apply    # delete + queue SDS Updates
```

---

## SDS content data — scripts, admin pages, migrations (audit 2026-10)

Every script is a dry run unless given `--confirm` (or `--apply` for the
override cleanup above). Every applied change that alters sheet content
bumps `raw_materials.updated_at` and queues SDS Updates rows, so run these
before a bulk publish, not during one.

```bash
# Section 10 element flags (nitrogen / sulfur / halogen) on cas_master (audit #19).
# Preferred: CAS Determinations -> CAS Descriptions -> "Seed element flags (preview)"
# (/determinations/element-flags) shows the same dry run in the browser with an Apply button.
sudo -u www-data php /var/www/sds-system/scripts/seed-cas-element-flags.php              # dry-run: per-CAS flags + basis
sudo -u www-data php /var/www/sds-system/scripts/seed-cas-element-flags.php --confirm    # --no-queue: bump RMs, no SDS Updates rows
                                                                                         # --force: also rewrite rows set by hand ('manual')

# EPA TSCA inventory (audit #29). The non-confidential CSV is inside the zip at
# https://www.epa.gov/tsca-inventory/how-access-tsca-inventory
sudo -u www-data php /var/www/sds-system/scripts/import-tsca-inventory.php /tmp/TSCAINV_022025.csv             # dry-run
sudo -u www-data php /var/www/sds-system/scripts/import-tsca-inventory.php /tmp/TSCAINV_022025.csv --confirm
# Refresh from a newer release and drop EPA rows no longer in the file (manual rows are never pruned)
sudo -u www-data php /var/www/sds-system/scripts/import-tsca-inventory.php /tmp/TSCAINV_MMYYYY.csv --confirm --prune --version=TSCAINV_MMYYYY

# Private-label registry check (read-only; exit 0 = no duplicate (item_id, language, version) groups)
sudo -u www-data php /var/www/sds-system/scripts/check-pl-duplicates.php
```

Per-product override cleanup (audit #36): `cleanup-default-overrides.php`
(pass 1) then `cleanup-legacy-overrides.php` (pass 2), under "Wipe /
regenerate" above. Its data file `scripts/data/legacy-override-texts.php` is
generated by `scripts/build-legacy-override-texts.php` from git history up to
7b7ba32^ (export recipe in the builder's docblock).

| Admin page | URL | Use |
|---|---|---|
| Product Families | `/admin/product-families` (Settings → Product Families) | Families, UV/LED flag, per-language Section 1 Recommended Use / Restrictions defaults, membership rules (code prefix / description contains / specific codes). "Recompute now" → preview → Apply (#3). |
| SDS Wording | `/admin/sds-wording` | Change what a fixed SDS sentence, heading or word says, per language; preview, reset, republish the SDSs that print the old one. See "SDS wording" (2026-12-28). |
| TSCA Inventory | `/tsca` | EPA rows (refreshed by the import) and manual rows (survive imports). The header shows the row count and the latest import (#29). |
| RCRA Waste Codes | `/rcra` | Per-CAS D004–D043 toxicity-characteristic and F/K/P/U listed-waste codes for Section 13. D001–D003 are derived, not rows (#26). |
| CAS Determinations | `/determinations` | Tabs: Needs Determination, Determinations Made, CAS Descriptions (with the N / S / halogen checkboxes and "Flags" save, #19), TSCA Review (per-CAS override + required note, #29). `?tab=descriptions` / `?tab=tsca` open a tab directly. |
| SDS text editor | `/sds/{fg}/edit?lang=xx` | Per-language overrides; the automatic text shows as a hint; "Reset to automatic" (#36). |
| Settings | `/admin/settings` | Missing Hazard Data Gate + threshold, Sections 12–15 Footnote (#25), UV Acrylate Rule Pack (#35), per-language legal disclaimer (#34), emergency phone (#2), Pack extensions (2026-12-17). |

| Migration | Adds / changes |
|---|---|
| `052_sds_audit_batch_a` | `manufacturers.disclaimer_json` and per-language `sds.legal_disclaimer.<lang>` settings (#34). |
| `053_product_families` | `product_families` and `product_family_rules`; `family_id` / `family_source` on `finished_goods` and `raw_materials`. Families are seeded from the old `sds.product_families` setting and the legacy family names; the UV/LED flag is set once from the name. Also adds `cas_master` element flags (#3, #19). |
| `054_physical_props_transport` | `substance_mixture` on finished goods and raw materials (#6); `raw_materials.boiling_point_c` (#16); `finished_goods.transport_product_type` (#27). Drops baked-in "Not determined" / "Not regulated" overrides. **One-time data change:** Soluble / Partially soluble raw materials → "Negligible solubility in water", bumped; the count is in `sds.migration.054.solubility_reset_count` (#18). |
| `055_regulatory_lists_overrides` | `tsca_inventory` and `cas_master.tsca_*` override columns (#29); `rcra_waste_codes`, seeded (#26); settings housekeeping: dead keys removed, gate/toggle rows seeded (#40). |
| `063_cms_rm_import_exclusions` | `cms_rm_import_exclusions`. Deleting a raw material records its code, and the CMS GL-group import (and its preview) no longer recreates it; for a Resale item every pack size of that product stays out. Creating the raw material again by hand removes the row. A code a recipe uses is still created. No seed rows. |
| `064_rm_sds_not_required` | `raw_materials.sds_not_required` TINYINT(1) NOT NULL DEFAULT 0 ("No SDS required", for non-chemicals). DDL only, guarded and re-runnable: nothing is flagged and nothing is bumped. See "Non-chemicals (No SDS required)" below. |
| `066_rm_tsca_override` | `raw_materials.tsca_status` ENUM('auto','listed','exempt') NOT NULL DEFAULT 'auto', plus `tsca_note`, `tsca_updated_by`, `tsca_updated_at`: per-raw-material TSCA override (supplier certifies every component), set on the raw material's edit page; covers that raw material's CAS numbers. DDL only, guarded and re-runnable; nothing is bumped. Before it runs the Section 15 check ignores it. |
| `065_bulk_publish_language_progress` | `bulk_publish_jobs.language_progress` TEXT NULL: JSON of each language pass (items, processed, done_at UTC), written by the bulk publish runner for the queue page's "English done". DDL only, guarded and re-runnable. Before it runs, the runner skips recording and the queue page shows "—". |
| `067_stot_not_specified` | `cas_master.stot_se_not_specified` and `stot_re_not_specified` TINYINT(1) NOT NULL DEFAULT 0: "target organs not specified on the vendor SDS" per exposure type, ticked on the STOT Target Organs tab. Kept only while that exposure type has no organs. The generic statement prints. The substance no longer counts as needing organs (tab filter, badge, dashboard), and a code whose other sources have organs prints generic without the preview warning. DDL only, guarded and re-runnable; nothing is bumped. Before it runs the marks are neither shown, written nor read. |
| `073_prop65_trace_cache` | `prop65_trace_cache`: the Prop 65 Lookup / Prop 65 report result per item (`fg:<id>`, `rm:<id>`) with a signature of every input; a different signature is recomputed before it is shown. Only a cache: emptying it is always safe. Additive, re-runnable; nothing is bumped. See "Prop 65 Lookup and the Prop 65 shipping report". |
| `074_alias_code_base` | Settings row `sds.pack_extensions` (the pack extension list, seeded with the default list when missing) and `aliases.customer_code_base` VARCHAR(100) NOT NULL DEFAULT '' with index `idx_alias_group` (`internal_code_base`, `customer_code_base`): each alias code without its pack size, the alias group key. The migration fills it in SQL with the default list; `update.sh` then runs `scripts/refresh-alias-code-bases.php`. Guarded and re-runnable; nothing is bumped. See "Pack extensions and alias groups". |
| `075_no_sds_items` | `no_sds_items`: shipped items that need no SDS and are not raw materials (packaging, services). One row per key (`item_key`, unique: the code before its first hyphen, upper case), with the code as entered, a description, a note, who and when (UTC). Additive, re-runnable; nothing is marked. Before it runs the list is empty and its page says so. See "No SDS required items". |
| `076_spanish_label_lists` | `label_importers` (name, address as printed, one line per line) and `label_product_types` (name, unique; seeded with TINTAS PARA LITOGRAFÍA): the lists the Mexico / South America label is printed from. Additive, re-runnable. Before it runs the box on GHS Labels says to run `update.sh`. See "Mexico / South America labels (Spanish)". |
| `080_sds_wording` | `sds_wording` (the admin's version of a built-in text, per language), `sds_wording_history`, `sds_wording_republish` (products sent for republishing). Additive, re-runnable; no SDS changes. See "SDS wording" below. |

---

## Non-chemicals (No SDS required)

Every raw material starts as needing an SDS: the column defaults to 0 and the
CMS sync never sets it, so the flag is only ever set by hand (owner decision
2026-10-13).

`raw_materials.sds_not_required` (migration 064) marks a raw material that is
not a chemical (pails, lids, colour guides, tools) so it can stay in the
system instead of being deleted. Delete only codes that should not exist at
all (the delete sticks, migration 063).

- **Ignored by:** resale SDS, alias SDS (every alias that resolves to it) and
  GHS labels: manual preview, text edit and publish refuse with one shared
  message (`RawMaterial::sdsNotRequiredMessage()`), and the label picker leaves
  it out. Bulk publish: not a candidate, so neither eligible nor listed as
  blocked; a worker skips one flagged mid-run. Auto-send and the SDS send
  queue: shipments are skipped, not queued, and pending rows are dismissed
  ("Dismissed: no SDS required. Was: …"). Shipped-SDS ZIP: no PDF and no
  `_MISSING_ITEMS.csv` row. HAP/VOC and Prop 65 reports and the Ross report's
  direct consumption. Worklists: Needs Details, In Inventory, Trade Secret,
  Stale RM SDS, CAS Determinations, TSCA Review. Lookup and Product Aliases
  show a "No SDS required" badge.
- **Base rule:** aliases, labels, sends, reports and lookups go by the
  pack-stripped base and follow that base's first raw material (lowest id,
  the row `AliasResolver` resolves to). A base that is a finished good with a
  current formula is never affected. Bulk candidates, worklists and the
  manual resale actions use the row's own flag.
- **Formulas unchanged:** a flagged item in a current formula still feeds
  that finished good's SDS (and the Ross formula expansion), stays on the
  formula-related worklists with a badge, and is listed on CMS Import →
  Incomplete ("used in a current formula"); the CMS sync log prints
  "No-SDS in recipes: …". Flagging is not a data review: such an item still
  blocks its finished goods until someone saves its data normally.
- **Toggling never republishes:** `RawMaterial::setSdsNotRequired()` writes
  with `updated_at = updated_at`, so no SDS becomes stale. Resale and alias
  sheets published before the flag stay on file as history and are never
  sent. Clearing the flag makes it an ordinary resale item again (bulk
  publish picks it up once it is reviewed and has its composition).
  Shipments examined while it was flagged are not re-queued; use the
  customer's catch-up or the shipped-SDS export.
- **Who may set it:** admins, plus any group given "Mark items "No SDS
  required" (non-chemicals, packaging, services)" (`rm_sds_not_required`) =
  Full Access on Admin → Groups → Edit. Set it on the Raw Materials list (filter, tick,
  "Mark No SDS required"), on the SDS requirement card at the top of Raw
  Materials → Edit, on the create form, with the "Not a chemical" buttons
  on Bulk SDS Publish, CMS Import → Incomplete and Stale RM SDS, or with the
  "No SDS required" button on SDSs Not Sent (see "No SDS required items"). Each change
  is audited as `sds_not_required_set` / `sds_not_required_cleared` with the
  note and the current-formula products.

```bash
# Items marked No SDS required
sdsq 'SELECT id, internal_code, supplier_product_name FROM raw_materials WHERE sds_not_required = 1 ORDER BY internal_code'

# Marked items still used in a current formula (their data still feeds these SDSs)
sdsq 'SELECT rm.internal_code, GROUP_CONCAT(DISTINCT fg.product_code ORDER BY fg.product_code SEPARATOR ", ") FROM raw_materials rm JOIN formula_lines fl ON fl.raw_material_id = rm.id JOIN formulas f ON f.id = fl.formula_id AND f.is_current = 1 JOIN finished_goods fg ON fg.id = f.finished_good_id WHERE rm.sds_not_required = 1 GROUP BY rm.id, rm.internal_code ORDER BY rm.internal_code'
```

`php scripts/cms-check-item.php <ItemCode>` shows an item's flag, whether
its base is ignored, whether it is on the No SDS required items list, and
any 063 import exclusion.

---

## No SDS required items

Owner, 2026-12-17: "Packaging items like 5LBPT and 3.5GP do not have/need
SDSs. So, have a way to mark items as SDS not needed items. They should then
be ignored in the SDS not sent page and on reports."

Pails, lids, drums, fees and shipping charges ship on orders but are not raw
materials in the SDS system. They used to land on SDSs Not Sent as "Product
not found". Mark them "No SDS required".

- **Where:** the **No SDS required** button on a row of SDSs Not Sent, or the
  page SDSs Not Sent → **No SDS required items**
  (`/sds-send-queue/no-sds-items`). The page lists the items, adds codes (one
  per line, with an optional note) and removes them. Raw materials marked
  with their own flag are in the same table (kind "Raw material", linked to
  their edit page).
- **What a mark does:** a raw material's code sets the raw material's own
  flag (the edit page's save path and audit action, on the first raw
  material of the base). Any other code goes on the list
  (`no_sds_items`, migration 075). A product with a formula cannot be
  marked: the code, its code before the first hyphen, the product an alias
  points at, or a private label custom code of such a product. A code that
  is a product's code before its first hyphen is refused too: E6391 is
  refused because E6391-50 has a formula. One of our products without a
  formula is refused as well. Its shipments wait for bulk publish, so a
  mark would not stop them. A list entry for any of these is ignored. The
  custom code of an active private label item made from a raw material
  that needs an SDS (migration 077) is refused too: "X was not marked: it is
  a private label code made from raw material Y, which needs an SDS."
- **Raw materials:** the button is on raw material rows too, also for a
  resale chemical whose SDS is not published yet. It sets the raw
  material's flag, so no resale SDS or GHS label is made for it. Press it
  only for items that need no SDS. The confirm box says so.
- **What it covers:** the code before its first hyphen. 5LBPT covers
  5LBPT-50. 55GM-SS is marked as 55GM, so it also covers 55GM. A code with
  no hyphen, such as "3.5GP LID", is marked as it is. An alias code is
  marked under the product it points at. The page shows each key, the codes
  shipped under it and its aliases.
- **Ignored by:** auto-send (never queued or sent), SDSs Not Sent (its rows
  are cleared at once: "Dismissed: no SDS required. Was: ..."), the
  Re-check, the SDS Not Sent email and the 2am email, the shipped-SDS ZIP
  and its `_MISSING_ITEMS.csv`, the HAP/VOC report (CSV and PDF), the
  Prop 65 report and Prop 65 Lookup, and the Ross report. The same places
  as the raw-material flag. Product Aliases badges its aliases "No SDS
  required". The Order History report leaves them out while its box is
  ticked (the default). See "Order History report" below.
- **Not automatic:** nothing is marked by CMS GL group. Mark each item by
  hand.
- **Removing a mark:** admins press **Remove** on the row (owner,
  2026-12-17: "Make it so an admin can go and remove things from the no sds
  required list if we need to do that."). Every row has it: list entries
  and raw materials. A confirm box names the code and says what happens.
  New shipments are queued for an SDS again. Shipments already checked are
  not queued again.
- **Removing a resale raw material:** what happens depends on whether its
  resale SDS can be published (the same rule bulk publish uses). If it is
  reviewed and has a composition (or a resale SDS published by hand), its
  resale SDS is published and sent as normal. If not (no composition, or
  never reviewed, as for a CMS Resale GL item no one has entered data
  for), nothing is published. New shipments are held on SDSs Not Sent
  ("Held: bulk publish cannot publish ...") until you enter its
  composition and publish it from the SDS Creation Readiness Check. The
  confirm box and the message say which case it is. "Resale" means what
  bulk publish treats as resale: a CMS Resale GL item, one with a
  published resale SDS, or the first raw material of a code that has
  customer aliases.
- **Removing a raw material:** Remove clears the raw material's own flag
  the same way its edit page does: the same write and the same audit entry
  (`sds_not_required_cleared`, `RawMaterialController::clearNoSdsRequired()`).
  The edit page's messages apply ("Raw material not found.", "... already
  needs an SDS."). If another entry still marks the same code (the first
  raw material of the base, or a list entry), the message says so.
- **Who may mark and remove:** the same permission as the raw-material
  flag, `rm_sds_not_required` ("Mark items "No SDS required" (non-chemicals,
  packaging, services)"; admins always have it). Users without it see the
  list but no Add or Remove; a direct POST is refused. Each change is
  audited: `no_sds_item_added` / `no_sds_item_removed` (entity
  `no_sds_item`, id = the key); raw materials as before
  (`sds_not_required_set` / `sds_not_required_cleared`).
- **Code:** `NoSdsItems` (the list, `bases()` = the raw-material flag plus
  the list, `target()`), `NoSdsItemsController` (the page and `mark()`, also
  used by the SDSs Not Sent button).

```bash
# The list
sdsq 'SELECT item_key, item_code, note, created_at FROM no_sds_items ORDER BY item_key'

# Rows still waiting for a marked item (should be none)
sdsq 'SELECT q.id, q.item_code, q.item_name FROM sds_send_queue q JOIN no_sds_items n ON n.item_key = SUBSTRING_INDEX(TRIM(COALESCE(NULLIF(q.item_name, ""), q.item_code)), "-", 1) WHERE q.status = "pending"'
```

Live test (rolled back, safe on the live database):
`sudo -u www-data php /var/www/sds-system/tests/Services/NoSdsItemsLiveTest.php`.

---

## Global hazard rules

Owner, 2026-12-22: "Give me a way to set up global hazards - add this H code
(and associated P codes) if none of these H codes are listed. Allow for
multiple lines of global logic like this. Then allow for an exemption list
for each global H code rule. ... Making it robust and able to be automated.
Make it easy to use too." and "Also allow for the ability to only apply a
Hazard rule to certain things. So 'Only apply to items with a description
containing Ink'." and, for labels, "Make sure this applies to the labels
too."

- **Where:** Regulatory Data → **Global Hazard Rules** (`/global-hazard-rules`,
  migration 078). Permission "Global Hazard Rules (competent person)"
  (Admin → Groups): admins always have it; read access shows the rules, the
  previews and the Excel download; full access adds, edits, activates,
  deactivates, reorders and deletes. Before migration 078 the page says
  "Global hazard rules need migration 078: run update.sh." and nothing is
  applied.
- **What a rule does:** it adds one GHS classification, with its H
  statement, its P statements, its pictogram and its signal word, to every
  finished good it reaches. Only 12 health classifications can be added
  (owner decision D1): Skin Irritation 2, Serious Eye Damage 1, Eye
  Irritation 2A and 2B, Skin Sensitization 1 / 1A / 1B, Respiratory
  Sensitization 1 / 1A / 1B and STOT Single Exposure 3 (respiratory
  irritation, narcotic effects). Their SDS text comes from the H code alone.
  Everything else (flammability, acute toxicity, corrosion, carcinogens,
  aquatic, STOT with target organs) changes transport, flash point, ATE or
  ingredient listings, so it stays with the product's hazard override.
- **Conditions:** "Only apply to" (empty = every finished good), then
  "Exemptions" are taken out. Each is rows of conditions: field **Product
  code** or **Product description**; **contains / starts with / ends with /
  equals**; a value. All conditions in a row must hold (and); one row is
  enough (or). Upper and lower case never matter (É = é), runs of spaces
  count as one. A code condition matches the listed code or the code without
  its pack size: "equals E6391" matches E6391-50. Each row on the form shows
  how many finished goods it matches, with examples (the same matcher as
  publishing).
- **Skipped ("already has"):** a product that already has the rule's own H
  code, any code you list under "Also skip products that already have", or
  a classification of the same kind that is as severe or more severe (built
  in, shown as grey chips: eye H314 > H318 > H319 > H320, skin H314 > H315
  > H316). A product never gets two eye or two skin categories. Sub-codes
  count: H350 matches H350i. Sensitisation (H317, H334) and STOT SE 3 (H335,
  H336) have no ladder: only the same code skips; H335 and H336 are
  independent.
- **Upgrade (owner decision D4):** a product with a MILDER code of the same
  kind gets it replaced. An Eye Irritation 2A rule on an H320 product
  removes H320 and its class line, adds H319, and recomputes the P
  statements, the signal word and the pictograms from what is left, as if
  H320 had never been there (no P statement left over that only H320
  needed; Eye Damage 1 brings Danger and GHS05). It does not matter where
  the milder code came from: an ingredient, a CAS determination or an
  additive hazard override. Section 3 ingredient rows keep their own H
  codes (they are the ingredient's own classification). To keep such
  products as they are, list the milder code under "Also skip products that
  already have" (the form suggests it). The trace says "Global hazard rule
  'X' replaced H320 with H319"; the preview has an "Upgrades: removes H320,
  adds H319" count.
- **Order:** rules run in the list's order (the arrows; numbers 10, 20,
  ...). A later rule sees what earlier rules added or replaced: a second eye
  rule finds the first one's code ("Already has H320 (added by rule ...)"),
  and a stronger later rule replaces an earlier rule's milder code.
- **Which products and documents:** finished goods only, decided per
  finished good on its own code and description (owner, 2026-12-22: "It
  should also apply to all aliases of the items that are impacted."; the
  form says "Conditions check our product code and description only. Every
  alias (customer code) of a product gets the product's result."). The
  result is on its own SDS in every language, every alias SDS (one per alias
  code; an alias SDS a run could not write is caught up by the next bulk
  publish, see "Alias SDSs left behind" under Bulk publish) and its private
  label SDSs (copies of the base), and its GHS labels: the English labels (every template) and
  the Mexico / South America label (signal word, H and P statements in
  Spanish). Never on a resale raw material's SDS or label, or on a private
  label item made from a raw material. A product whose hazard override is in
  **Replace** mode is skipped (the override is the whole classification);
  an **Additive** override applies, and its codes count as "already has".
  The added class is the mixture's (cas MIXTURE, no ingredient), so
  Section 3 never lists an ingredient because of a rule, and a parent
  product that uses this product as a component does not inherit it (each
  finished good is decided on its own).
- **What changes on the SDS:** Section 2 (class line, H and P statements,
  signal word raised only, pictograms, the hazard-driven PPE line;
  "Not classified" goes for a product that was not classified), Section 3
  only its empty-list note, Section 4 symptoms (and first aid for skin,
  inhalation and Eye Damage 1 / Eye Irritation 2A; Eye Irritation 2B leaves
  eye first aid as it is, owner decision D2), Section 7 for sensitisers
  (handling sentence) and STOT SE 3 ("Store locked up"), Section 8 PPE,
  Section 11, Section 15 OSHA status and the Section 16 abbreviations. The
  form shows the list for the classification you pick. Sections 5, 6, 9,
  10, 12, 13 and 14 never change. A small label template that cannot fit the
  extra statements cuts the last ones, as for any product.
- **Text overrides:** a product-level SDS text override (SDS editor) on a
  field the rule's hazards drive (Section 4 symptoms and first aid, Section
  7, Section 8 PPE and engineering, Section 11) keeps its typed text. The
  preview counts them ("Check text overrides") and the finished good's page
  says which field to check.
- **Draft, preview, activate:** a new rule is saved as a **draft**, which is
  never applied. **Save and preview** (or **Preview without saving**) shows
  what it does to every active finished good with a current formula: Gets it
  (new on the SDS / already on it), Upgrades, Replaced by a later rule (a
  later active rule replaces its class, e.g. a 2B rule before a 2A rule:
  never counted as Gets it), Already has a listed or
  built-in code (by code), Exempt (by row), Outside "Only apply to", Replace
  override, Not published yet (decided when first published), Could not be
  checked, Change at the next bulk publish (by change; split into the next
  runs, waiting for a review or a component, held after a failed republish),
  Check text overrides, the alias and private label SDSs republished with
  them and the frozen private label items that keep their sheet (with
  links). An **Aliases** column lists the codes each product's alias SDSs
  print (one per alias group, 6 on the page then "and N more"; every code in
  the Excel file). "Republished with them: N alias SDSs" counts the alias
  groups bulk publish publishes with the products republished at the next
  runs (not those waiting for a review or held after a failed republish);
  the finished good's page names its alias codes too (10, then "and N
  more"). 500 rows on the page, every row in **Download as Excel**.
  **Activate this rule** is on the preview only; its confirm repeats the
  count. An active rule's preview has **Deactivate this rule** (its count is
  what deactivating changes); its table and Excel file show two columns:
  "Change if you deactivate it" and "Change at the next bulk publish (rules
  as they are now)". Excel columns: Product code, Description, Aliases,
  Outcome, Reason, the change column(s), Note. Changing an active rule: **Preview changes**
  on the form, then **Save these changes** on the preview. Each button
  carries the rule's fingerprint: if someone changed the rule since the
  preview was shown, nothing is saved ("This rule was changed after its
  preview was shown..."). A change to the name or notes alone changes no
  document ("No product changes"). Only drafts can be deleted.
- **Republishing:** labels are made live, so they change at once. SDSs:
  bulk publish compares the rule outcome each product's current SDS was
  published with (`global_hazard_rule_state`) with what the rules give it
  now, and republishes only the finished goods whose outcome differs (never
  timestamps: renaming a rule, toggling it twice before a run or two rules
  adding the same class republish nothing). They go after the other
  products of a run, at most **Global hazard rule republishes per bulk run**
  (Admin Settings, default 500, 0 = no limit) per run; the rest follow in
  the next hourly runs. A product whose new version failed waits 24 hours
  (as the 2-year republish); with a blank company emergency phone nothing is
  published for them. Their change summary is "Bulk publish (global hazard
  rule)"; aliases and auto-republish private labels follow (an alias SDS the
  run could not write is published again by a later run, with the same
  change summary: "Alias SDSs left behind" under Bulk publish); frozen private
  label items keep their sheets (the preview lists them). A rule edited
  while a run is under way (deactivated, an exemption added) is honoured:
  a planned product whose rule outcome is again the one its current SDS
  carries is skipped quietly (base, alias and private label items alike),
  so no new version and no customer send. Customers get the
  new versions through the normal sends. An alias SDS published on demand at
  send time, and SDS Update Required's "Republish Private Labels Only", use
  the current rules before the base is republished, as for any other
  upstream change; the next bulk run brings the base into line.
- **SDS Update Required:** a scan lists a product a rule now changes
  ("Global hazard rule change: adds ...") when nothing else queued it; the
  row completes itself once the product is republished (or the rule is
  reverted), unless the product changed since its SDS in another way (the
  other checks add no row while one is pending): then the row stays, with
  that reason ("Product data or SDS text edited on ...", "Raw material X
  updated on ...").
- **Finished good page:** a read-only "Global hazard rules" card: one line
  per active rule (Applied / Applied: replaced H320 with H319 / Exempt: row
  1 (...) / Outside 'Only apply to' / Already has H319 (built in ...) /
  Skipped: hazard override in Replace mode / Decided when first published),
  whether its current SDS still needs the change, and its text overrides to
  check. Hidden when no rule is active.
- **Trace:** the SDS trace has a `global_hazard_rules` step with every
  rule's result and reason; the snapshot keeps `meta.global_hazard_rules`
  (codes before the rules, outcome signature `add=<keys>;drop=<codes>`).
- **State and old sheets:** every base publish records the outcome. Sheets
  published before migration 078 are read back from their snapshots (update
  Step 8d runs `scripts/backfill-global-hazard-rule-state.php`; bulk
  publish reads 300 more per run, the preview up to 2000). A sheet with no
  stored Section 2 is "could not be checked" until its next republish. The
  table is only a cache: emptying it is safe.
- **Stopped (fail closed):** an active rule that cannot run (its
  classification is no longer allowed, or a column cannot be read) stops
  finished-good SDS generation, previews and labels with "Global hazard rule
  #N 'X' cannot run: ...". The rules page shows a red banner with
  **Fix it** (its form: correct it, **Preview changes**, then **Save these
  changes**; the preview of the corrected rule works while generation is
  stopped and saving starts it again) and **Deactivate it** (the one change
  allowed without a preview); bulk
  publish, its log and update Step 8d say so too. A rules table that
  exists but cannot be read stops generation the same way.
- **Audit:** every change is in Admin → Audit Log, entity
  `global_hazard_rule`: create, update (changed columns), activate,
  deactivate, reorder, delete (the whole definition). A save that changes
  nothing writes nothing.
- **Code:** `GlobalHazardRules` (matching, evaluation, upgrade,
  validation), `GlobalHazardRuleStore` (read, fail closed, and the writes
  with audit), `GlobalHazardRuleState` / `GlobalHazardRuleStaleness`
  (published outcome, planner check), `GlobalHazardRulePreview` (preview,
  list counts, finished-good card), `GlobalHazardRuleController`, views in
  `src/Views/global-hazard-rules/`, `public/js/global-hazard-rules.js`
  (condition builder), `SDSGenerator::applyGlobalHazardRulesStep()`.

```bash
# The rules, in order
sdsq 'SELECT id, name, classification_key, is_active, sort_order, revision, unless_codes, only_apply_json, exemptions_json FROM global_hazard_rules ORDER BY sort_order, id'

# Products whose current SDS carries a rule outcome
sdsq 'SELECT s.finished_good_id, fg.product_code, s.version, s.signature, s.mixed, s.source FROM global_hazard_rule_state s JOIN finished_goods fg ON fg.id = s.finished_good_id WHERE s.signature <> "" OR s.mixed = 1 ORDER BY fg.product_code'

# Rule changes in the audit log
sdsq 'SELECT created_at, user_id, entity_id, action, diff_json FROM audit_log WHERE entity_type = "global_hazard_rule" ORDER BY id DESC LIMIT 20'
```

Tests: `php tests/Services/GlobalHazardRulesTest.php`,
`GlobalHazardRuleStalenessTest.php` and `GlobalHazardRulesUiTest.php` (no
database), and the live test (rolled back, safe on the live database):
`sudo -u www-data php /var/www/sds-system/tests/Services/GlobalHazardRulesLiveTest.php`.
Live tests that are not about rules call
`GlobalHazardRuleStore::suspendForTests()`, so rules activated in
production never change their fixtures.

---

## GHS labels: private label, manufacturer, colours, archived templates

Owner, 2026-12-23: "I want by default there to be no manufacturer listed on
the label, but I want the option to add one from the dropdown. I also need
the ability to make private label GHS labels that contain Private label Item
Code and Description on the GHS label." English labels only: the Mexico /
South America label is unchanged. SDSs are unchanged.

- **Manufacturer on Label:** None (the default), our company, or a private
  label manufacturer. Picking a **Private Label Manufacturer** selects it
  here too (owner, 2026-12-28); it can be changed to None or our company.
  Setting the private label manufacturer back to None, or picking another
  product, takes that name off again. The one picked prints its name,
  address and phone.
  OSHA 29 CFR 1910.1200(f)(1) asks for the name, address and phone of the
  manufacturer, importer or other responsible party on containers that
  leave the workplace: pick one, or have it on another label of the
  container.
- **Private label** (order: owner, 2026-12-24): pick the product, then the
  **Private Label Manufacturer** if it is a private label (None is our own
  label), then the **Private Label Item**. The manufacturers are those with
  an active item of the product in the private label registry, the items
  that manufacturer's (`GET /labels/private-label-items`); an only item is
  picked at once. A raw material lists the items of every pack size of its
  code. A manufacturer without an item is refused, never printed as our own
  label. With an item picked:
  - "**code** — description" prints in the template's **Private Label
    Item** field, without the word "ITEM:" (owner, 2026-12-28). The text
    shrinks to 6 pt and wraps to fit; a longer description is cut after a
    whole word with "..." (logged). The code is never cut: a field too
    small for it is refused.
  - The lot number is followed by our own base product code, as on our own
    labels and never the alias (owner, 2026-12-28; from 2026-12-24 it was
    the lot number alone, which did not work for production). The PDF title
    and the file name (`{item code}_label_{lot}.pdf`) have the customer's.
  - The manufacturer can be None, our company or the item's own; another
    customer's is refused.
  - It is refused, with the reason, where the item's SDS is: its shared
    alias now belongs to another product, hazard data is missing for one of
    its CAS numbers (the "Missing Hazard Data Gate" setting), or, for an
    item made from a raw material, the raw material is not reviewed or has
    no composition. Our own labels have no missing-data gate, as before.
  - The Prop 65 warning prints when the product needs one, as on our own
    labels; on a template with the Private Label Item field at the bottom,
    above the item line. When it is too long even at 6 pt the item line
    moves down.
  - **OL835 without that field** (owner, 2026-12-28: "I need this to fit on
    OL835"; "remove the color block and rearrange if needed to make more
    space"; `LabelPDFService::PRIVATE_LABEL_FIELDS`): private labels print
    in their own arrangement, whatever the template's layout. Item code and
    description, lot number with our code, and net weight on the top line;
    the statements and the Prop 65 warning on all the rest; the manufacturer, when one is
    picked, on one line at the bottom. Text sizes come from the template.
    Migration 079 had added the field only to an OL835 with an empty bottom
    strip. Our own labels print as the template is laid out.
  - Nothing on its top line is under 7 pt (owner, 2026-12-28). A long item
    code and description gets smaller, from 10 to 7 pt; if it still does not
    fit it wraps, up to four lines at 7 pt, and everything below moves down
    (0.7, 3.8 and 6.9 mm). That is room for some 180 characters; longer
    ones get smaller to 6 pt, then are cut with "...". A long lot number
    with code, or net weight, stays at 7 pt and takes width from the item;
    only when the two would take over three quarters of the label do they
    get smaller. With a very long Prop 65 warning the item gets fewer lines.
  - To lay out private labels yourself, put **Private Label Item** on the
    template: they then print as it is laid out. Any template at least as
    large as OL835 and three times as wide as high (OL2097WR) prints the same
    arrangement without the field; others are refused without it.
  - A Prop 65 warning of more than about 900 characters (some 30 chemicals)
    leaves no room for the statements, or none for the precautionary ones or
    their "See SDS" note: the label is refused, saying so.
  - No colour block on any private label (owner, 2026-12-28): the page hides
    Color Block when a private label manufacturer is picked.
- **The whole label is used** (owner, 2026-12-24; `LabelPDFService::
  fitLabelHeight()`), on a template with a Private Label Item field below
  the statements and the Prop 65 warning (OL835 when migration 079 could
  add it). On our own labels
  that field's space goes to the statements and the warning; on private
  labels they end above it. The warning takes the height it needs at the
  bottom, set smaller (down to 6 pt) when it is long; the statements get
  the rest, and all of it when there is no warning. So the text is up to
  its full size (7 pt) more often and fewer precautionary statements are
  left to the SDS. When some still are, the Prop 65 symbol is printed one
  text line high if that lets more of them print. Our own labels on a
  template without the field print exactly as it is laid out.
- **Colours** (owner, 2026-12-24): Yellow, Red, Blue, Black, Green, Orange,
  Brown, Purple/Violet, White, Silver, Gold (`LabelPDFService::
  COLOR_BLOCK_RGB`). Magenta and Cyan are gone. **No Color** (the default)
  prints no block: the empty box it printed before would read as White.
- **Archived templates:** Label Templates → **Archive** (Full Access to
  Label Templates). GHS Labels no longer offers the template; it is listed
  under **Archived** with its layout, and **Restore** brings it back. The
  last template in use cannot be archived, or deleted while others are
  archived. Archiving the default makes the
  first other one, by name, the default. Archiving OL835 turns the Mexico /
  South America label off until it is restored.

Tests: `php tests/Services/PrivateLabelGhsLabelTest.php` (no database) and
the live test (rolled back, safe on the live database): `sudo -u www-data
php /var/www/sds-system/tests/Services/PrivateLabelGhsLabelLiveTest.php`.

---

## Mexico / South America labels (Spanish)

Owner, 2026-12-17: "I also need to make GHS compliant labels that will meet
the needs of our south american customers. There should be a check box for
Mexico/South America."

- **Where:** GHS Labels. Pick the **OL835** template: the box **Mexico /
  South America (Spanish)** shows under the template. Other templates do not
  have it. Unticked, the OL835 label prints in English as before. The box
  finds the template by its name: keep the name **OL835** on Label
  Templates. If it is renamed or archived, GHS Labels says so and the box
  is gone.
- **Resale items print too** (owner, 2026-12-18: "Allow them"): a raw
  material we buy in gets the Spanish label like our own products (HECHO
  EN: EUA, FECHA DE FABRICACIÓN from the lot number), from its resale SDS
  in Spanish. It prints when its English label would: reviewed, and its
  composition entered or a resale SDS published by hand; otherwise the same
  message as the English label.
- **Ticked:** three lists show. **Product code (CLAVE DEL PRODUCTO)**: our
  code and its aliases, without the pack size (R1055-84 prints R1055; a
  resale item: the code its SDS prints, then its aliases). It changes with
  the product at the top. **Product type (PRODUCTO)** and **Importer
  (IMPORTADOR)**. The unit list keeps the weight units. Private Label Item,
  Manufacturer and Color Block hide: the label has no company block and no
  colour box (owner, 2026-12-18: "Leave out the color box on the spanish
  label"). The colour is not sent while the box is ticked.
- **The label:** every word is in Spanish. On the left: PRODUCTO, IMPORTADOR
  (name and address), HECHO EN: EUA, CLAVE DEL PRODUCTO, LOTE, FECHA DE
  FABRICACIÓN, CONTENIDO EN KGS. In the middle: PELIGRO or ATENCIÓN and the
  pictograms, down to the foot of the label (up to 11 mm; six print at
  10.1 mm, 2 a row); no colour box. On the right: the hazard and
  precautionary statements as the Spanish SDS prints them. No Prop 65
  warning, no product name, no company block. A product that is not
  classified prints "No clasificado como peligroso según el SGA." (not the
  OSHA sentence: OSHA does not apply there). Sub-coded statements print
  their own Spanish text (H350i: "Puede provocar cáncer por inhalación").
- **Precautionary statements:** the Spanish SDS texts, with the GHS blanks
  filled in as the English texts print them (P501 "Eliminar el contenido/el
  recipiente conforme a la reglamentación
  local/regional/nacional/internacional"). See "GHS precautionary
  statements with a blank (Spanish, French, German)".
- **Manufacturing date:** read from the lot number. Lots are YYMMDD and a
  sequence number (CMS lots are 9 digits, 261218014; 10 digits are taken
  too). 261218014 prints 18/12/2026. A lot that is not 9 or 10 digits,
  does not start with a real date, or gives a date after today (a typo such
  as 621218014) is refused.
- **Net weight:** required, in LBS, OZ, G or KG. It prints in kg with up to
  2 decimals and a decimal point: 50 LBS prints 22.68. A volume (GAL, L, FL
  OZ), more than 10 characters, or more than 100000 kg is refused.
- **Lists:** GHS Labels → **Manage lists** (`/labels/es-lists`). Add or
  remove importers (name, then the address one line per printed line, up to
  5 lines, with a telephone line: GHS asks for it, and Manage lists warns
  when it finds none) and product types. Admins and
  users with Full Access to Label Templates can change them. Each change is
  in the audit log (`label_importer_added`, `label_importer_removed`,
  `label_product_type_added`, `label_product_type_removed`). Removing an
  entry does not change labels already printed.
- **Fit:** the header prints at 7 pt down to 6 pt, the statements too. When
  not all statements fit at 6 pt, the label says "Consulte la HDS ..." as
  the English label says "See SDS ...". An importer with up to 5 address
  lines of about 45 characters (or 4 of about 60) keeps 6 pt. A longer one
  prints smaller on its own, as the English company block does; the other
  header lines (PRODUCTO, CLAVE DEL PRODUCTO, LOTE, FECHA ...) keep 6 pt.
  Manage lists warns when an importer or a product type is added that
  makes an importer print below 6 pt.
- **Sheet:** the OL835 template's size, margins and spacing. A printer
  alignment change to OL835 carries over. The Spanish layout is in the
  code; the OL835 template row is not changed.
- **What it is not:** the label carries our US classification, worded in
  Spanish. It is not a Brazil label (Brazil needs Portuguese). It names no
  ingredients ("CONTIENE: ..."). Ask the importer whether their customers
  need either, or larger pictograms on drums and totes.

```bash
# The lists
sdsq 'SELECT id, name, REPLACE(address, "\n", " / ") AS address FROM label_importers ORDER BY name'
sdsq 'SELECT id, name FROM label_product_types ORDER BY name'
```

---

## GHS precautionary statements with a blank (Spanish, French, German)

Owner, 2026-12-18, asked where the filled-in wording should go: "All 3 SDSs
+ label".

- Some GHS precautionary statements have a blank for the supplier to fill
  in ("Eliminar el contenido/el recipiente en…", "Utiliser ... pour
  l'extinction."). The English texts the system prints have it filled in
  (P501 "Dispose of contents/container in accordance with
  local/regional/national/international regulations", P370+P378 "In case
  of fire: Use dry sand, dry chemical or alcohol-resistant foam to
  extinguish"). The Spanish, French and German texts now say the same, in
  the official GHS / CLP wording of the language for the fixed part, on the
  Spanish, French and German SDSs (Section 2) and on the Mexico / South
  America label.
- Spanish: P231, P231+P232, P250, P320, P321, P378, P370+P378, P401, P406,
  P411, P411+P235, P413, P501, P503. French: P231, P320, P321, P378,
  P370+P378, P411, P411+P235, P413, P503. German: P231, P250, P320, P321,
  P378, P370+P378, P411, P411+P235, P413, P503. P503 has no English text:
  it is worded as P502 words "manufacturer or supplier". P230 keeps its
  blank in every language, as the English "Keep wetted with..." does.
- Nothing is republished for it: an SDS changes when it is next published
  (published sheets keep their text, as published). Labels and previews use
  the new texts at once.
- The texts: `templates/translations/ghs_es.php`, `ghs_fr.php`,
  `ghs_de.php` (`p_statements`). Test: `tests/Services/GhsBlanksFilledTest.php`
  (no database).

---

## Uploaded pictograms (Admin → Pictograms)

Owner, 2026-12-18: "Make sure the labels are using the pictograms that I
upload when I have uploaded ones. Found on the /admin/pictograms page".

- **Where:** `/admin/pictograms`. One upload per code (GHS01 to GHS09, the
  four PPE pictograms, PROP65): PNG, JPG or GIF, up to 2 MB and 25
  megapixels (for example 5000 x 5000; the page refuses a larger picture).
  A new upload replaces the previous one. **Revert to Default** removes it.
- **Where it prints:** GHS labels (every template, the big and small
  labels, the Mexico / South America label, the Prop 65 warning on a
  label), and, as before, the SDS (Section 2 pictograms, the PPE row in
  Section 8, the Prop 65 symbol in Section 15), private label SDSs and the
  SDS preview. HTML pages show the uploaded file itself.
- **The SDS is unchanged** (owner, 2026-12-18: "The pictograms on the SDS
  were already using the uploaded ones"): it prints the uploaded file as it
  is (`PictogramHelper::getPngPath()`). A PNG, a JPEG and a GIF upload all
  print there (TCPDF 7 reads the type from the file); a non-square picture
  is stretched to the square, and a JPEG prints as stored, not turned by
  its EXIF orientation. A damaged upload stops the SDS PDF with an error
  ("Invalid PNG image ..."): upload it again or **Revert to Default**.
- **Labels: formats.** Any PNG (colour, palette, transparent, 16-bit,
  interlaced, with a colour profile), any JPEG (progressive, CMYK, a phone
  photo turned by its EXIF orientation) and GIF. For the labels each upload
  is converted with GD (`PictogramHelper::pdfImage()`): a JPEG stays a
  JPEG, anything else becomes a plain PNG; transparent areas print white,
  the colour profile is dropped, a picture that is not square is centred on
  a white square (not stretched), and a picture over 400 px is scaled down
  to 400 px (the labels resample it again, to 300 dpi at their size).
- **Published SDSs keep the pictograms they were published with** until
  they are next published, as before. An upload republishes nothing. Labels
  and SDS previews use the upload from the next one printed.
- **A damaged upload on a label:** the default pictogram prints and the PHP
  error log says, for example, "Pictogram upload GHS02.png is not an image
  the PHP GD extension can read: the default pictogram prints instead."
  Upload it again. The same happens, with the reason in the log, for a
  picture over 25 megapixels put there by hand, or one that needs more
  memory than the PHP memory limit leaves.
- **No uploads:** every label and SDS prints exactly as before.
- **Tests:** `tests/Services/PictogramUploadTest.php` (no database; its
  test uploads go to a temporary folder under `storage/temp`, never
  `public/uploads/pictograms`, so it is safe on the server).
  `tests/Services/Tcpdf7LayoutTest.php` checks that the uploads on the
  server print on the labels; its SDS checks use the default pictograms,
  whatever has been uploaded.

```bash
ls -l /var/www/sds-system/public/uploads/pictograms/   # the uploads, if any
```

---

## Order History report

Reports → **Order History (CSV)**: items shipped to a customer in a date
range, with PO number, unit price and UOM. It reads CMS live. Reversed
invoice lines net to zero and are left out.

Owner, 2026-12-17: a box next to the button, ticked by default, first
"Exclude packaging, services, and fees."; then "Change it so it also
removes everything marked no sds required."

- **The box:** "Exclude packaging, services, fees, and other items marked
  No SDS required." It is ticked each time the page opens.
- **Ticked, a line is left out when** its CMS inventory item is in the GL
  group Packaging or Services (pails, lids, drums, CC FEE, WIRE FEE,
  SHIPPING CHARGE), or the item is marked No SDS required (a raw
  material's flag or the No SDS required items list). The item is looked
  up as auto-send looks up a shipped line: the customer's alias code, then
  the code before its first hyphen. The inventory item code is checked
  too.
- **Resale items stay** unless they are marked: Pantone guides, GFI mixing
  pail cases, MISC, EXPORT DOC FEE are in the GL group Resale. Mark them
  No SDS required to leave them out.
- **Unticked:** every shipped line, as before.
- **The CSV** does not mention them: it has the same header lines as
  before, ticked or not (owner: "I don't want there to be reference to
  things being left off the list.").
- **Everything left out:** no file, and the usual red message "No records
  match the selected customer and date range."
- **No field at all** (an older form or another client): the lines are
  left out, as with the box ticked.
- **Code:** `OrderHistoryFilter` (DB-free), `ReportController::orderHistory()`.

---

## SDS translations (EN / ES / FR / DE)

SDSs are issued in EN, ES, FR and DE.

**Rule: every string that can reach a generated sheet (PDF or HTML preview)
lives in `templates/translations/{en,es,fr,de}.php` and is read through
`TranslationService`. Never use a PHP literal.** This covers labels,
banners, footers, table headers, "None", enum values and PDF metadata.

- Key families: `document.*` (title, banners, footer, PDF metadata), `labels.*`, `section1.*` … `section16.*`.
- GHS H/P statement text and pictogram names live in `ghs_{es,fr,de}.php`.
- Add new keys to all four files in the same change. Never rename an existing key: snapshots resolve labels by key, and the admin's own wording is stored by key.
- The admin can change most of these texts on Admin → SDS Wording (next section): a new or changed key also needs `templates/wording/catalogue.php` and `former-texts.php`.
- Stays in English on every sheet: regulatory citations and acronyms (OSHA, HazCom, 29 CFR 1910.1200, 49 CFR, 40 CFR 261, TSCA, SARA 313, RCRA codes), H/P codes, CAS and UN numbers, and DOT proper shipping names (49 CFR). A translated gloss in parentheses is optional.
- Chemical names and other data-entered text come from data and print as entered.
- Stored enum values (physical state, colour, carcinogen classification) stay English in the database and are translated only when printed.
- Numbers and dates are not localised (owner decision 2026-10-09, findings #62 / Q10): every language prints "." as the decimal point (concentration bands, flash and boiling points, SG, VOC, TCLP limits, SARA/HAP figures) and dates as m/d/Y (Section 16 effective date, footer). Do not add locale number or date formatting. A family default left blank for a language prints that language's translated default sentence, never the English family text (#62).

After touching a translation file, a renderer or any service that produces
sheet text, run these in Docker:

```bash
MSYS_NO_PATHCONV=1 docker run --rm -v "C:/Claude Sessions/SDS-System:/app" -w /app sds-php:8.4-gd php tests/Services/TranslationCompletenessTest.php
MSYS_NO_PATHCONV=1 docker run --rm -v "C:/Claude Sessions/SDS-System:/app" -w /app sds-php:8.4-gd php tests/Services/TranslationLiteralSweepTest.php
MSYS_NO_PATHCONV=1 docker run --rm -v "C:/Claude Sessions/SDS-System:/app" -w /app sds-php:8.4-gd php tests/Services/RendererTranslationParityTest.php
```

They check, respectively:

- **`TranslationCompletenessTest`**: identical key sets, placeholders and actually-translated sentences across the four files (plus GHS coverage).
- **`TranslationLiteralSweepTest`**: English display literals creeping back into the generator, services or views.
- **`RendererTranslationParityTest`**: the renderers' fallbacks.

On the server, the same suites run as
`sudo -u www-data php /var/www/sds-system/tests/Services/<Suite>.php`.

---

## Hazard limits (how much of an ingredient counts)

Owner, 2026-12-29, after asking what happens to a product that holds a small
amount of an ingredient that burns the skin: "build the fixes and the report",
"I'm mostly concerned with the items that will be stricter".

- **Where the numbers live:** `src/Services/HazardLimits.php`. Two complete
  sets, and `IN_USE` at the top says which one makes SDSs and labels:
  - `before` — every rule and number the engine had up to v1.13. **This is the
    set in use.** Deploying this release changes no SDS and no label: all 744
    sheets of the test copy came out byte-identical.
  - `osha` — 29 CFR 1910.1200 Appendix A.
- **What the OSHA set changes** (Appendix A references in the file):
  - Skin and eyes are worked out together, each ingredient counted once:
    ingredients that burn the skin classify the product as burning from **5 %**
    together, as irritating from **1 %**; irritants from **10 %**; an
    ingredient that burns the skin counts toward serious **eye** damage, which
    needs **3 %** (Tables A.2.3 and A.3.3). So 3 % of a corrosive ingredient
    now gives "irritates skin" + "damages eyes", where it used to give
    "burns skin" from 1 %.
  - Acids, bases, phenols, aldehydes and surfactants are not added up like
    that (Tables A.2.4 and A.3.4): they keep the 1 % limit. They are recognised
    from a built-in CAS list and from the name; when in doubt, strict. The
    owner can set any CAS either way in `HazardLimits::RULES`.
  - Allergies start at **0.1 %** (was 1 %), organ damage Category 2 at **1 %**
    (was 10 %), and a "Skin Corr. 1B" row is now counted (it used to be left
    out of the adding up entirely).
  - Poisoning (swallowed / on skin / breathed in) is worked out from the whole
    formula with the ATE formula (A.1.3.6), not from one ingredient's
    percentage. This makes some products **milder**: 15 % of a Category 4
    ingredient is too dilute to make the product harmful.
  - **Ingredients with nothing on file are ignored**, not counted as being of
    unknown toxicity, so A.1.3.6.2.4's correction is not applied and the plain
    formula of A.1.3.6.1 is used. Owner, 2026-12-30: "There are items that
    contain no hazards. If the items have cleared the requirements to be
    eligible for bulk publish, yet they have no hazards, then there are no
    hazards to speak of. It's not that the hazards are unknown." An ingredient
    that was reviewed and had nothing to declare is A.1.3.6.1(b)'s "presumed
    not acutely toxic", which the regulation says to ignore — and the engine
    cannot tell that apart from a genuine gap by looking at the rows, which is
    why the attempt to infer it was taken out again. Keeping the data complete
    is the job of the gates outside the engine: see "Ingredients with no hazard
    data" below, **including what those gates do not cover**.
  - Hazards **typed as free text** on a determination (a class name, not a
    ticked box) are read for the route and the class they name: "Acute Tox. 3
    (Inhalation)" goes into the breathing calculation (it used to go into the
    swallowing one, because the alias table maps every acute name to the oral
    class), and a skin corrosive typed that way is counted toward the eyes as
    Table A.3.3 requires, whatever its own percentage (it used to be counted
    only when it was below its own limit, so an ingredient that classified the
    product on its own disappeared from the eye total). A name that states no
    route follows the statements the determination declares (H302 swallowed,
    H312 on skin, H332 breathed in); one that states neither route nor
    statement is left out of the poisoning calculation and said so in the
    trace, rather than counted toward all three routes — A.1.3.2 asks for the
    routes there is evidence for.
  - **Irritated airways and drowsiness** (organ damage Category 3) are added
    up separately against the 20 %, as A.8.3.4.5 requires. An ingredient whose
    data names both counts toward both totals, and one effect being classified
    already does not stop the other being worked out.
  - One skin statement and one eye statement: H315 is not printed next to
    H314, nor H319 next to H318 — unless the product's own class line is the
    milder one (an H314 that came from an operator's override does not silence
    it).
  - An eye irritant that is only ever Category 2B keeps the milder wording
    (H320 "causes eye irritation"), per note b of Table A.3.3.
  - A harmful ingredient that no longer classifies the product is still named
    in Section 3 (App. D 3(b)): it is a hazardous chemical in the product, so
    the ingredient list does not lose it.
  - Each ingredient counts once per hazard. Two rows of one class, and old
    copies of a source, no longer add up (see the next section). Within a
    class, categories that are separate effects still all count: organ damage
    Category 3 is irritated airways, not a milder Category 1, and "effects on
    breast-fed children" has its own line. Every trade-secret raw material
    counts as its own ingredient, at its real share of the product, although
    they all share the CAS `TRADE_SECRET`.
- **Known, left as it is:** where an ingredient's data puts it in two
  categories of one class that is not skin or eye (a Category 1 row and a
  Category 2 row for organ damage), both statements print although Section 2
  shows one class line, at the most severe category. That is how the engine has
  always behaved and this release does not change it.
- **Known, left as it is (2):** a stored row whose class name the alias table
  does not recognise is read from its H-codes instead, and only the first row
  of a class survives that reading (`HazardRowNormalizer::expandRows()`), so an
  ingredient written as "Specific Target Organ Toxicity - Single Exposure" with
  both a respiratory-irritation and a narcotic row keeps one of them. Rows
  whose class name is recognised ("STOT SE") keep both. Changing this would
  change what today's sheets say, so it is left for the owner to decide.
- **Before switching** (`IN_USE = 'osha'`), run the report and republish what
  it lists. Nothing else notices a limits change: published sheets keep the
  classification they were made with.

```
php /var/www/sds-system/scripts/hazard-limits-report.php
php /var/www/sds-system/scripts/hazard-limits-report.php --only=stricter
```

  It classifies every product (finished goods and resold raw materials) twice
  and writes `storage/exports/hazard-limits-<date>.xlsx`: what gets stricter,
  what gets milder, the statements before and after, signal word, pictograms,
  the transport line, why, and how many alias numbers and private label items
  copy that product. Reading only — no SDS, label or setting is touched, so it
  is safe to run at any time. Rows with what gets stricter come first.
  Raising `HazardEngine::ENGINE_VERSION` belongs with the switch, so published
  sheets can be told apart; `$hazardResult['limits']` and the trace already
  record which set classified a sheet.

## Ingredient hazard data on file more than once

Until 2026-12-29 the PubChem refresh put the time of the lookup inside what it
compared, so **every refresh looked like a change**: it added another copy of
the ingredient's data and left the copy before it in use. The engine reads
every copy in use, so one ingredient counted again toward each percentage
limit and products came out **more** hazardous than they are (a 2 % corrosive
with three copies counted as 6 %).

`PubChemConnector` now compares without the time and, in one transaction, takes
the older copies out of use, carries the M-factors of the ECHA import onto the
rows that stay, and keeps the copy that actually holds the hazards: an answer
with no hazards changes nothing at all and is not even stored (PubChem answers
"no GHS section" and a failed request the same way, so an empty answer must
never take data away — and storing it every time was itself a source of new copies).
The same goes for a **half-answer**: a reply that produces a row but no hazard
class the engine can read (one EUH statement and no class, say) counts as
nothing, and the data on file is kept, with a line in the log saying so. Without
that, such an answer retired the record holding the cancer, allergy and
organ-damage rows and left the ingredient with no hazards at all. What is **on
file** is measured the same way the engine reads it, not from the stored
`class_name_canonical` column: a row whose class name the alias table does not
know ("Unclassified", as older PubChem answers were stored) is still read from
its own statements at classification time, so a record of those rows is not
empty and an empty answer must not retire it either.
A refresh also tidies up copies the old fault left behind, including the case
where the newest copy in use is an empty one a failed refresh left in front.

For the copies already on file:

```
php /var/www/sds-system/scripts/prune-duplicate-hazard-records.php
php /var/www/sds-system/scripts/prune-duplicate-hazard-records.php --apply
```

It keeps the newest copy that still carries something a sheet can use — a hazard
class the engine can read, or an exposure limit; a copy holding only a row that
could not be placed ("Unclassified") never wins over one that does — carries over any M-factor
only an older copy had (and says so when the copy being kept has no row to put
it on, so the ECHA import needs re-running), and sets `is_current = 0` on the
rest — nothing is deleted, so a copy can be put back. One record that holds rows
for several ingredients is left alone and reported: the ECHA import writes one
record per CSV run for all its ingredients, and retiring it would take every
one of their M-factors out of use. **It changes what new SDSs say** for the
products using those ingredients: a hazard that only the double counting
reached goes away. The hazard limits report marks every product that uses such
an ingredient, so run it first and republish those products afterwards.

## Ingredients with no hazard data

What the hazard engine does with an ingredient that has no hazard data: it
ignores it. That is right for an ingredient a person reviewed and found nothing
to declare on (A.1.3.6.1(b)). It is wrong for one whose data has simply not been
entered yet — and the engine cannot tell those apart, so the difference has to
be kept outside it, by refusing to publish while data is missing.

Two gates are meant to do that:

- **Raw-material review** (`SDSReadinessService::loadReviewedRmIds()`): a raw
  material counts as reviewed once a person has saved it (an `audit_log` row
  that is not the "No SDS required" flag) or a competent person determination
  exists for one of its CAS numbers. Rule 1 of bulk publish
  (`BulkPublishController::computeEligibleFinishedGoods()`) refuses a finished
  good while any upstream raw material is unreviewed.
- **Missing hazard data** (`SDSReadinessService::missingHazardDataError()`):
  refuses to publish while a CAS at or above `sds.missing_threshold_pct`
  (default 1 %) produced a `no_data` step and has no active determination.

### What the gates do not cover (checked 2026-12-30)

Found while reviewing the hazard limits work. All of it predates that work and
none of it is caused by it, but it decides how much the engine's "ignore it"
can be relied on.

1. **The missing-data block can be off.** `missingHazardDataError()` reads the
   `sds.block_publish_missing` setting before the config default, and a stored
   `'0'` wins over the default of `true`. In the test database it is `'0'`.
   Check the live one:
   `SELECT * FROM settings WHERE `key` LIKE 'sds.%missing%';`
2. **The block has no "presumed safe" list, so water trips it.** Water is 1 %
   or more of most of these products and has no hazard data, so with the block
   on it blocks the publish — which is the likely reason it is off. Giving the
   block the exemption the regulation names (A.1.3.6.1(b): "water, sugar")
   would let it be switched back on, and is the single change that would make
   the engine's "ignore it" safe to rely on.
3. **Rule 1 skips re-routed lines.** Where a formula line's raw material code
   matches a finished good's `product_code`, the walker re-routes it into that
   finished good and Rule 1 never checks it — the code says so:
   `$rerouted = [];   // RM lines sent into an FG (not checked by Rule 1)`
   (`BulkPublishController` ~line 2239). The SDS itself is still built from the
   raw material's own constituents, so an unreviewed raw material can pass.
   The SDS Review page counts the same line, so the two disagree.
4. **A constituent with a blank CAS never reaches the engine.**
   `Formula::getExpandedComposition()` drops it (`if ($cas === '') { continue; }`,
   ~line 345), as does `FormulaCalcService::buildResaleComposition()`. No
   `no_data` step is written, so the block cannot fire for it at any
   percentage. The same is true of a constituent with no percentage entered
   (it resolves to 0 % and falls under the engine's 0.01 % floor). TSCAService
   flags both on the readiness page, but neither blocks publishing.
5. **The review check is not on every publish path.** Nine places write a
   published row (`SDSController` x4, `SDSUpdateController` x2,
   `AliasPublisher`, `PrivateLabelPublisher`, `scripts/publish-worker.php`);
   `loadReviewedRmIds()` guards the resale publish and the private-label
   raw-material path. The others rely on the eligibility computed earlier, or
   on the missing-data block.

Consequence while 1-5 stand: a sheet can be published with part of its formula
contributing nothing to the classification and nothing saying so. That is a
data-completeness problem, not a classification one, and the fix belongs in the
gates. Items 2 and 4 are the ones worth doing first.

## SDS wording (Admin page)

Owner, 2026-12-28: "I'd like for there to be a tool in the website that allows
me to change any hardcoded language like that" and "make it as easy to use as
possible."

- **Where:** Admin → **SDS Wording** (`/admin/sds-wording`, migration
  080). Admins only. Search a few words in any language ("glove failure"), or
  pick a section; open the text; type the new wording. The four languages are
  side by side. Nothing is translated automatically: when only one language
  is changed, the page says which others still have the old wording.
- **What can be changed:** the sentences, headings and words of
  `templates/translations/{language}.php` that print on an SDS or on the
  Mexico / South America label. **What cannot** (locked, with the reason):
  H and P statements, signal words, hazard classes, regulatory names and
  sentences the law sets, the Prop 65 warning, and texts set on another page
  (the disclaimer). The page changes what a text says, not when it prints; a
  product's or raw material's own typed text still wins. The default
  Recommended Use and Restrictions on Use can be changed here too: they print
  when nothing is typed on the product or its product family.
- **Checks while typing and again when saving:** spaces and pasted characters
  are tidied, the period or colon at the end is put as the program needs it
  (and the page says so), a fill-in spot such as `:value` cannot be removed,
  characters the PDF font does not have are refused. A number of the original
  that is gone (15 minutes) is only pointed out.
- **Preview:** the text on a real product in all four languages, and the whole
  SDS as a PDF, before saving. Nothing is stored.
- **Storage:** `sds_wording` has only the changed texts (one row per text and
  language); `TranslationService` lays them over the built-in ones. An update
  never touches them. If an update changes a built-in text the admin changed
  too, the admin's keeps printing and the page says that the original changed.
  **Reset to original** deletes the row. `sds_wording_history` keeps every
  change (who, when, before, after); it is not trimmed. Audit Log: entity
  `sds_wording`. Both are in the settings backup; restoring one keeps the
  history made since and adds a row for each text the restore changed.
- **Published SDSs** keep the text they were made with. After saving, the page
  finds the current SDSs that print an older version of the text (the admin's
  own older ones, the built-in one and those of earlier releases,
  `templates/wording/former-texts.php`) and offers **Republish these
  products**. That writes `sds_wording_republish`; the next bulk publish gives
  each a new version in every language, with its alias and private label SDSs
  (change summary "Bulk publish (wording change)", after the other products of
  each language pass). A product republished for another reason in the
  meantime is done. A failed one is tried again after 24 hours, or at the next
  run when it is sent again. One that cannot be published now (a raw material not
  reviewed) waits; Bulk SDS Publish and the run log say why. **Cancel
  republish** on the page takes back what has not run, also during a run: the
  publish worker asks again before each product's first sheet, and leaves the
  product alone when it was cancelled or the old text was put back
  (`SdsWordingRepublish::gone()`). A product that also waits for another
  changed text stays on the list, and its new SDS has the saved wording of
  every text; the page says so. Private label items with republishing switched
  off are left alone; the page names them with their manufacturer.
- **Many products:** there is no limit per run. A heading on every SDS means
  every product, which can take several hours; the products of a run with
  other changes go first, but the next run, and SDS emails held for it, wait
  until it is done. The page says so above 500 products.
- **Not republished, but named by the page:** a product whose own typed text
  (SDS → Edit Text, or its product family) has the old sentence. A new version
  would print it again, so it is changed there.
- **Older stored sheets** are never re-worded: a published PDF or its preview
  prints what was stored with it.
- **For developers:** a new text in `templates/translations/` also needs an
  entry in `templates/wording/catalogue.php` (name, when it prints, section,
  fill-in spots, a lock with its reason). After changing or removing a
  built-in text run `scripts/build-former-wordings.php` (recipe in its
  header), so the old one is found on published SDSs. `SdsWordingTest.php`
  fails until both are done.
- **Code:** `SdsWordingController`, `SdsWording` (list and checks),
  `SdsWordingStore` (saved texts), `SdsWordingPreview`,
  `SdsWordingRepublish` (search and queue), planner part in
  `BulkPublishController::wordingDue()`. Tests: `SdsWordingTest.php`,
  `SdsWordingUiTest.php`, `SdsWordingLiveTest.php` (live database, rolled
  back).

---

## Download files past Incapsula (OEHHA / similar)

```bash
# OEHHA blocks default curl — pretend to be a browser
curl -A 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36' \
     -o /tmp/p65chemicalslist.csv \
     'https://oehha.ca.gov/sites/default/files/media/2025-01/p65chemicalslist.csv'
```

URL date slug (`2025-01/`) changes on each OEHHA release; grab the current
link from <https://oehha.ca.gov/proposition-65/proposition-65-list> if curl
404s in the future.

---

## Database query template

The SDS DB user has no socket auth, so you can't run `mysql` direct as
www-data. Wrap every ad-hoc query in this PHP-via-config.php pattern:

```bash
sudo -u www-data php -r '
$c = require "/var/www/sds-system/config/config.php"; $d=$c["db"];
$pdo = new PDO("mysql:host=".$d["host"].";dbname=".$d["name"].";charset=utf8mb4",$d["user"],$d["password"]);
foreach ($pdo->query("YOUR SQL HERE") as $r) { print_r($r); }
'
```

Shortcut for a shell session. `sdsq '<SQL>'` prints one tab-separated
line per row. Inside the single quotes use double quotes for SQL strings
and backticks for `key` / `value`:

```bash
sdsq() { sudo -u www-data php -r '
$c = require "/var/www/sds-system/config/config.php"; $d = $c["db"];
$pdo = new PDO("mysql:host=".$d["host"].";dbname=".$d["name"].";charset=utf8mb4", $d["user"], $d["password"]);
foreach ($pdo->query($argv[1], PDO::FETCH_ASSOC) as $r) { echo implode("\t", $r), "\n"; }
' -- "$1"; }

sdsq 'SELECT version, applied_at FROM schema_migrations ORDER BY version DESC LIMIT 5'
```

---

## System health

```bash
# RAM (look at "available", not "used" — Linux hoards cache)
free -h

# Top RAM consumers
ps aux --sort=-%mem | head -10

# Stuck / zombie processes related to the SDS pipeline
ps -eo pid,etime,cmd | grep -E 'cms-sync|publish-worker|bulk-publish' | grep -v grep

# Trace what a stuck process is waiting on (replace 12345)
sudo strace -p 12345 -s 100 -tt 2>&1 | head -40
sudo ls -l /proc/12345/fd/                # open file descriptors / sockets
```

---

## Common gotchas

- **`www-data` cannot run `mysql` directly** — always use the PHP-via-config
  pattern above.
- **Old crontab entries persist after package upgrades** — re-check
  `crontab -l` if scheduling looks off.
- **Workers killed mid-batch leave progress files saying `complete:false`**
  — the runner will detect this and abort within ~10s now (post-`ef6abf7`),
  but if you ever see a stuck runner from before that fix, kill the parent
  cms-sync.php process to release `GET_LOCK('bulk_publish_runner')`.
- **The "Auto bulk publish" admin toggle (`cms_sync.auto_bulk_publish`) only
  gates the cron-from-cms-sync path** — the admin Start button still works
  when it's off.

---

## Pack extensions and alias groups (2026-12-17)

Owner, 2026-12-17: "If a product was sent to a customer in multiple
different packs, they should only get one SDS because the package doesn't
change the SDS's content. If the same item was sent under multiple
different aliases, each alias should be treated as a different product.
Make sure that the pack extensions are not showing up on the SDSs." And:
"UV49-9800-50 contains the pack extension -50, so the list would contain
-50. The list would not contain -9800."

- **The list.** Admin > Settings > **Pack extensions** (under "Republish
  SDSs older than"). A product code or alias that ends in one of these has
  it left off the SDS and its file names (labels: see "Labels" below). Type
  them one per line, or separated by commas or spaces; the hyphen in front
  is optional; case does not matter; letters and digits only, up to 10. A
  bad entry refuses the whole save with a message naming it. The list is
  stored upper case with a hyphen, one per line, in the order typed. An
  empty list leaves every code whole. A change that would make more than
  100 aliases print a different code, or that empties the list, is not
  saved until you tick "Yes, save this list" (it shows the number) and save
  again: each of those aliases gets a new SDS version, and an emptied list
  puts pack sizes back on the SDSs. Migration 074 seeds the default (also in
  `PackExtensions::DEFAULT` and `config.example.php`): -50 -3G -84 -2G -10
  -54 -82 -41 -80 -1G -S52 -S82 -5G -5GNR -S21 -55M -S40 -12 -20 -1GT -23
  -53 -85 -55F -S20 -83 -40 -ST -5GWR -22 -SEM6 -21 -5GR -30F -11 -13 -55P
  -5GL -5GP -30GF -55GF -51 -81 -01QE. These are the endings CMS uses for
  pack sizes on 2026-12-17. Never list a part of a product code: -330,
  -2020, -500, -600, -PY, -6017, -9500, -9800 and the like are not pack
  sizes.
- **How a code is cut** (`PackExtensions::strip()`, also `sds_pack_code()`):
  every listed ending is cut, again and again, case ignored; the code is
  kept whole when nothing would be left. UV49-9800-50 → UV49-9800,
  E6391-50-10 → E6391, E7000-22-22 → E7000, 56-330-50 → 56-330, H-CS-500 →
  H-CS-500, UVBP-2020-22 → UVBP-2020, 00-600-1G → 00-600, B1876-80 → B1876,
  KT25-024U-01HA-5GR → KT25-024U-01HA, KP50-007U-01QE → KP50-007U, `-50`
  stays `-50`.
- **Endings not on the list.** Under the box, the settings page lists the
  final parts of alias codes, finished good codes, resale codes and the
  item codes we shipped under our own product codes (R1055-84, so a new can
  size that only our inventory items use shows up too) that are not on the
  list, with how many codes end in each and up to 3 examples
  (on 2026-12-17: -330 in 56-330 and 62-330, -2020 in UVBP-2020, -500 in
  H-CS-500). They print as part of the code. If one of them is a pack size,
  add it.
- **Alias groups.** Aliases that share one SDS are one product (the alias's
  internal item, `aliases.internal_code_base`) and one alias code without
  its pack size (`aliases.customer_code_base`, migration 074). So the pack
  sizes of an alias share one SDS, and each alias code is its own product:
  UV49-8500 and UV49-9800, both item 2UG0188, have two SDSs. Before
  2026-12-17 the group was the code before the first hyphen, so these 5
  groups shared one sheet each that printed the shorter code: UV49
  (UV49-8500 / UV49-9800, 2UG0188), UV58 (UV58-9501 / UV58-9800, 2UO0690),
  UV76 (UV76-9501 / UV76-9801, 2UR1684), UV76 (UV76-9502 / UV76-9802,
  2UR1685) and UV99 (UV99-9500 / UV99-9800, 2UK0189). Each alias code now
  gets its own SDS with its own code and description: UV49-8500 prints "UV
  PLASTECH MIXING GREEN", UV49-9800 prints "UV M/IQ / VINYLCURE LED MIXING
  GREEN". The same alias code on two items is two groups too (B1876-50 of
  E5847 and B1876-80 of E4216 both print B1876; an email with both attaches
  `B1876_SDS.pdf` and `B1876_2_SDS.pdf`). 56-330, 62-330, UVBP-2020 and
  H-CS-500 print in full (they printed 56, 62, UVBP and H or H-CS). The sheet of a
  group prints the description of its first alias by code.
- **Alias SDS version numbers** (2026-12-17). An alias group's SDS is
  numbered over the whole group: the next SDS is one above the highest
  version of any alias in the group. Every publisher does this: Bulk SDS
  Publish (new versions and completions), the SDS page, SDS Update
  Required and the publish before a send (`AliasPublisher::nextWrite()`).
  So a new pack size that sorts first (Y1711UV-3G next to Y1711UV-50, both
  E8997) continues the group's numbers. It does not start again at v1. A
  group can skip numbers it never published itself: two groups that a list
  change merges continue from the higher one (v5 and v2 give v6). The new
  SDS is stored under the alias that holds the group's newest SDS (the
  first alias by code when there is none). The SDS page and FG SDS Lookup
  show the description the SDS prints (that of the first alias by code).
  Before 2026-12-17 most publishers numbered each alias on its own, so some
  groups hold a newest v1 next to an older v3, or next to an older v1 of
  another pack size made from an older version of the product. A list change
  that merges two groups can do the same (the newer SDS is v2, the older
  v5). Customers would then get a lower number than before, and a language
  that is missing or deleted for the newest SDS (a run that stopped
  part-way, or Admin > SDS Versions) would send the other alias's older
  SDS. Bulk SDS Publish finds these groups ("number" in
  `scripts/alias-sheets-to-republish.php`; `aliasRepublishPlan()`: the
  newest SDS has a lower number than another SDS of the group, or another
  alias of the group has an SDS with the same number) and publishes them
  again in every language, at a number above both, when the product can be
  published. A send that comes first publishes the group again itself
  (`AliasPublisher::ensurePublished()`, `newestIsNumberedLower()`). After
  that the newest SDS has the highest number and only one alias holds it,
  so nothing is due again. The five split codes (UV49-9800,
  UV58-9800, UV76-9801, UV76-9802, UV99-9800) start at v1: they have no SDS
  of their own yet. Their customers had the shared SDS (UV49 v3, for
  example) and now get v1 of their own code. Bulk publish's worker skips an
  alias SDS when the group already has that number or a higher one in that
  language (`BulkPublishController::publishedVersionFor()`), and judges a
  stopped run by the group's newest SDS, whichever alias it is stored under.
- **An alias that CMS points at another product** (2026-12-17). The CMS
  sync updates an alias by its code, so when its item in CMS points at
  another product (ReplacedBy), the alias keeps its SDSs made from the old
  product. Those SDSs are never sent and do not count as the alias's SDS:
  only SDSs made from the product the alias points at now do
  (`AliasPublisher::fromSource()`, `publishedRows()`;
  `AliasResolver::sourceForBase()`: the finished good with a current
  formula, else the resale raw material). The next send publishes the alias
  from its product first; Bulk SDS Publish does it in its next run ("source"
  in `scripts/alias-sheets-to-republish.php`). The new SDS continues the
  group's numbers (an alias that had v3 of the old product gets v4), so
  customers never get a lower number. The old product's numbers also count
  when the alias joins a group that already has SDSs of the new product.
  Say ZZ-3G had v5 of the old product and ZZ-50 has v2 of the new one. Then
  the group is published again once, at v6, so ZZ-3G's customers do not
  get v2 after v5 ("number"). FG SDS Lookup shows only the new product's
  SDSs for it. An alias that points at nothing that can have an
  SDS has no SDS to send: its shipments go to SDSs Not Sent with the reason
  ("Alias SDS could not be published — Alias … does not resolve to a
  finished good with a current formula or to a resale raw material."), and
  the script does not list it.
- **Keeping `customer_code_base` right.** The CMS sync writes it for every
  alias it imports (the only place aliases are written). Saving another list
  on Admin > Settings works it out again for every alias and says how many
  now print a different code. `update.sh` (Step 8c) runs
  `scripts/refresh-alias-code-bases.php` after the migrations; run it by
  hand with `--dry-run` to see what would change:
  `sudo -u www-data php /var/www/sds-system/scripts/refresh-alias-code-bases.php --dry-run`.
  It prints the list, "Aliases checked: N, would change: 0" when all is
  right, and up to 20 changes. Alias groups are read from this column, not
  worked out again by each process, so a list saved while a cron run is
  going does not split a group in that run. Migration 074 fills only blank
  values: run again by hand, it never puts the default list back over a
  saved one (run the refresh script after it anyway). Until 074 is applied
  (`update.sh` copies the code first) the CMS sync imports aliases without
  the column and says so in its errors, and alias groups are worked out
  from the alias codes, so imports and sends keep working.
- **Sheets that print another code are published again.** An alias group
  whose newest sheet prints another code than the group prints now (UV49 on
  the old shared sheet of UV49-8500, a pack size on an old sheet, or after a
  list change), and a group that has no sheet yet while another alias code
  of the same product with the same part before the first hyphen has one
  (UV49-9800, which used to share UV49-8500's sheet), are published by the
  next Bulk SDS Publish run, when their product can be published
  (`BulkPublishController::aliasRepublishPlan()`: the product is completed
  at its current version, the alias at its next version; the old sheet is
  recognised by its stored file name, `{code}_v{n}.pdf`, without reading
  snapshots). The Bulk SDS Publish page counts such products under
  "Products missing languages or alias SDSs of their current version". A
  shipment that comes first publishes the sheet itself before it is sent
  (`AliasPublisher::ensurePublished()`). To see the list before a run:
  `sudo -u www-data php /var/www/sds-system/scripts/alias-sheets-to-republish.php`
  ("source": made from another product, see "An alias that CMS points at
  another product"; "new": no SDS of its own yet; "code": prints another
  code; "number": its newest SDS has a lower number than an older one, or
  the same number as another alias of the group or as an SDS of a product
  the group pointed at before, see "Alias SDS version numbers"; `--count`
  for the numbers only). Finished good and resale
  sheets show a changed code from their next version (no automatic
  republish).
- **Sends.** Pack sizes of one product send one SDS; each alias code is a
  different product. In one email a sheet is attached once
  (`SDSAutoSendService::sendOnceKey()`: the shipped code without its pack
  size and the sheet): R1055-50 and R1055-84 → one `R1055_SDS.pdf`;
  UV49-8500-2G and UV49-9800-2G → `UV49-8500_SDS.pdf` and
  `UV49-9800_SDS.pdf`; B1876-50 (E5847) and B1876-80 (E4216) →
  `B1876_SDS.pdf` and `B1876_2_SDS.pdf`. For customers in the OSHA modes
  ("when it changes", "when it changes or every 6 months"):
  - the send log is checked by the code shipped and by the sheet, so once
    R1055-50 brought the R1055 SDS, a later R1055-84 shipment does not send
    it again until the SDS changes (or 6 months pass, in that mode)
    (`shouldSend()`, `sendLogLookup()`);
  - when one run (the hourly auto-send, the hourly retry of the SDSs Not
    Sent rows, or the customer catch-up after the "active since" date is
    set or moved back) has several orders of one product, only the earliest
    order's email carries its SDS (`coveredByEarlierOrder()`); SDSs Not Sent
    → Send all does the same.
  For customers who get SDSs with every order, each order email carries
  the SDS, once, whatever pack sizes the order has; a later run does not
  send the same SDS again for the same shipment date, and Send all on SDSs
  Not Sent sends it once per shipment date. Customers → send for selected
  orders sends one email per order picked, as asked. The Shipped SDS ZIP
  holds one file per sheet. After a deploy, let the first bulk publish
  (post-update checklist 3.9) finish before any customer catch-up or send
  for selected orders: a catch-up could send a sheet that run is about to
  replace.
- **Labels.** GHS labels are the manufacturing labels, put on when the
  item is made (owner, 2026-12-17: "manufacturing labels (GHS labels)
  should not contain aliases"). GHS labels never show an alias. GHS Labels
  lists our own codes only: finished goods and resale raw materials. A
  finished good's label prints its own code (E6391-50), as before. A resale
  raw material shows the code its resale SDS shows, without its pack size
  (KT25-024U-01HA for KT25-024U-01HA-5GR; it showed KT25), in the list,
  after the lot number and in the file name. A customer code (alias) sent
  to the label page prints nothing. The page says, for example,
  "UV49-9800 is a customer code (alias) for 2UG0188. Manufacturing labels
  print our own code." and links "Print the 2UG0188 label."
  (`LabelController::resolveLabelTarget()`; `/labels?code=UV49-9800` shows
  the same). A typed code is looked up as our own finished good first,
  then as our own raw material, then as an alias. There are two exceptions: a
  private label item picked under Private Label Item (2026-12-23), where the
  customer's code and description print as the item, and our own code after
  the lot number as always (2026-12-28); and the Mexico /
  South America label, whose CLAVE DEL PRODUCTO can be one of the product's
  aliases. A shipping label (alias
  code with pack size, alias description) is a later, separate piece of
  work.
- **What to tell customers if asked.** "The SDS covers the product, not the
  pack size, so one SDS goes with all pack sizes of a product. If you buy a
  product under two of your product codes, you get an SDS for each code,
  showing that code." Customers of the 5 split groups above get their own
  code's SDS (a new version) with their next shipment, if their send mode
  sends changed SDSs.

---

## Private label SDS (registry)

- `private_label_items` is the registry: one row = "manufacturer M sells
  product P under identity I", edited from `/private-label/manufacturer/{id}`.
  P is a finished good (`finished_good_id`) or, from migration 077
  (2026-12-21), a raw material (`raw_material_id`): exactly one of the two
  (CHECK `chk_pli_one_base`; `identity_key` `rm:N` for a raw material's base
  item). See "Items made from a raw material" below.
- Identity resolves at publish time: `custom_code` (verbatim) → shared alias
  (`alias_id`, pack size cut by `sds_pack_code()`) → base FG code (also
  without a pack size, 2026-12-15), or the raw material's code without its
  pack size; description follows the same chain independently (a raw
  material's supplier product name; blank prints the code alone). The
  printed values are frozen into
  `private_label_sds.product_code` / `product_description`.
- Every base FG publish (manual, SDS Update Required, bulk + cron) cascades a
  new version to that FG's active `auto_republish = 1` items. The
  `/sds-updates` "Republish Private Labels Only" button is a re-brand only
  (manufacturer address/logo change) — it never bumps the base SDS.
- **Logo** (owner, 2026-12-28; `SDSTcpdf::logoBox()`): it prints in the page 1
  header, 51 mm wide when it then ends above the line; a taller one is made
  16 mm high and narrower, in its own shape. (Before, every logo was 51 mm wide, so a nearly
  square one ran over the line and Section 1.) A logo that already fitted
  prints as before, our own included. Published PDFs are stored files: they
  keep the old size until they are republished: upload the logo again on the
  manufacturer's page (this marks its items stale, also under the same file
  name), then **Republish stale** on its private label page. (**Republish
  Private Labels Only** on SDS Update Required lists only products that are
  waiting there, which a logo change does not cause.)
- Manufacturer page downloads (active items only; retired ones left out):
  **Download all SDSs (.zip)** (`PrivateLabelZip`: the latest PDF of every
  item in every language) and **Summary Spreadsheet** (2026-12-21,
  `PrivateLabelSummary` + `XlsxWriter`, `{Manufacturer}_Summary_{date}.xlsx`):
  one row per item with its code, description, H codes and statements (the
  lines Section 2 prints, OSHA combustible dust included), P codes and
  statements, Prop 65 warning (Yes/No), warning text and listed
  chemicals, and the SDS version. Each row is read from the item's latest
  published English document (its snapshot), so it matches what that SDS
  prints; an item with no published English document is listed as "Not
  published yet". The .xlsx is written without a library (ZipArchive, the
  `php8.4-zip` extension the .zip already needs); every cell is text, so
  nothing in it is read as a formula. Both downloads are audited on the
  manufacturer (`private_label_zip_download`, `private_label_summary_download`).
- **Items made from a raw material** (migration 077; owner, 2026-12-21:
  "I only want to have generated SDSs for raw materials possible for
  aliases or private label SDSs. I'd never sell it under the base raw
  material code."):
  - The **Product** box of the item form lists finished goods (active, with
    a current formula) and every raw material except those marked No SDS
    required and those whose code before the first hyphen is a finished
    good with a current formula (that finished good is the product: add the
    item on it). A shared or borrowed alias is offered only when the alias
    resolves to this raw material (`AliasResolver::sourceForBase()`).
  - Its documents are built from the raw material's own data
    (`SDSGenerator::computeBaseForResaleRawMaterial()` + `generateFromBase()`,
    what a resale SDS of it would print, Section 1 use text included:
    "Raw material for industrial formulation." unless edited on
    `/sds/resale/{rm}/edit`), then branded for the manufacturer. Rows carry
    `private_label_sds.raw_material_id`; `finished_good_id` and
    `source_fg_version` are NULL (no base sheet). **No SDS is ever created
    under the raw material's own code**: nothing here writes `sds_versions`,
    and such an item never makes its raw material a resale candidate.
  - Gates by hand (Publish SDS now, Publish, Republish stale): not No SDS
    required, not a finished good's code, reviewed (as **Publish Resale
    SDS**), then the render gates of every private label (trade-secret
    Prop 65, missing hazard data, Section 14) and the manufacturer's
    emergency phone and name. Bulk publish also needs a composition unless
    the item already had a document published by hand
    (`SDSReadinessService::resaleAutoPublishBlock()`; rows bulk publish
    wrote do not count). The company emergency phone is not a gate.
  - Stale when the raw material's data changed after its current version
    was first published: its row, its constituents, active CAS
    determinations on them, its resale SDS text edits (bulk publish's
    resale Rule 2 inputs, `BulkPublishController::rawMaterialUpstreamTimes()`),
    "CODE's data changed since this document was published"; identity,
    manufacturer and missing-language staleness as for finished goods.
    Raw materials are not on SDS Updates: Republish stale re-brands them.
    Such a document's `published_at` is one second before its raw
    material's data was read for it (a few seconds before the insert,
    longer in a big bulk run): a change saved while it rendered, or in the
    second of the read, leaves it stale instead of being taken as in it. Publishing several items of one raw material (bulk or
    Republish stale) reads the data again before the next item once it
    changed.
  - Bulk publish (`BulkPublishController::computeRawMaterialPrivateLabels()`,
    a planner of its own): an active item with "Automatically republish"
    on gets a new version (every language) when it was never published, is
    stale (data changed), misses a language, or is due for the 2-year
    republish (its current version first published 24 months ago or more,
    and the raw material shipped in the last 3 years under its code, a pack
    size, an alias or the custom code of an item made from it). One work
    item per item (`rm_id`), on the worker of its raw material's resale
    items. Items that cannot be published are listed on Bulk SDS Publish
    with the reason and are never tried. A due item whose bulk publish
    failed in the last 24 hours (a gate only the publish itself checks:
    trade-secret Prop 65, missing hazard data, Section 14; or a PDF) is
    listed there too, "Bulk publish failed at ... UTC: ...", and tried
    again after 24 hours, or at the next run once its raw material's data
    changed after the failing run started (Publish on the manufacturer
    page tries it at once); a 2-year one is under "retried later". Frozen and blocked ones
    over the age are in the 2-year lists and the 2am email. A blank company
    emergency phone does not hold them (they print the manufacturer's
    number).
  - Prop 65 Lookup: listed with the raw material's own chemistry (source
    `rm:N`, as a resale item of it; whether or not it is one), "made from
    raw material X"; left out while the raw material is No SDS required or
    a finished good's code. "Shipped in the last 3 years": one printing the
    raw material's code counts as shipped when a code of that raw material
    (any pack size) shipped; one with a custom code or alias as for finished
    goods. No SDS required items refuses its custom code.
    A raw material used by an item cannot be deleted (the message names the
    items; `fk_pli_rm` / `fk_plsds_rm` RESTRICT).
  - Deploy window: `update.sh` copies the code before migration 077, so SQL
    names `raw_material_id` (either table) only when
    `PrivateLabelItem::hasRawMaterialColumn()`, which needs the column on
    BOTH `private_label_sds` and `private_label_items`; 077 alters
    `private_label_sds` first (the slow online rebuild) and
    `private_label_items` last. Until both are done (also after a run that
    stopped part-way) every page runs its pre-077 queries, raw materials are
    not offered, and every item is a finished-good item, as before.
  - Item form: a finished good's **Publish SDS now** is set the moment it
    is picked, as before; a raw material's says "Checking this product…"
    until the server answers, and **Save item** pressed meanwhile (with
    the box wanted) waits for the answer, then saves and publishes, or says
    why it cannot publish (saving again saves without publishing).
- Migration 051 backfills one item per historical (manufacturer, FG, alias)
  combo, tagged in `notes` ("Backfilled ... migration 051"). Review them on
  `/private-label` and retire one-offs BEFORE the next bulk publish.
- **Stored PDF names** (on the server; also the SDS Archive) carry the
  version, then the language: nothing for English, `_ESP` Spanish, `_FRA`
  French, `_DEU` German (`sds_language_suffix()`, 2026-10-22). A published
  base/alias SDS is `UVNG009_v1.pdf` / `UVNG009_v1_ESP.pdf`; a private label
  render is `{code}_PL_{Manufacturer}_v{n}[_ESP].pdf`; only unversioned
  previews keep the `{code}_SDS_{lang}_{Ymd_His}.pdf` timestamp form. Files
  stored before 2026-10-22 keep `_es` on disk. SDS Archive entries are
  `{code}_v{n}[_ESP].pdf` (older `_es` and timestamped files renamed in the
  ZIP from the version row). An exact-name clash on disk gets `_2`, `_3`, …
  rather than overwriting. No random suffixes. The `{code}` is the code
  printed on the sheet, so for the codes that print differently since
  2026-12-15 (below) new files use the new code: the next publish of
  E6391-50 stores `E6391_v{n}.pdf` (was `E6391-50_v{n}.pdf`), the alias group
  UV00-9500 stores `UV00-9500_v{n}.pdf` (was `UV00_v{n}.pdf`), and the SDS
  Archive lists them under those names. Older files keep their names. Two
  different sheets that now print the same code (finished good E6391-50 and
  resale E6391) can meet on disk: the second gets `_2` (`E6391_v1_2.pdf`).
- **Names people see** (owner, 2026-12-15; replaces the 2026-12-14 email
  names `R1055_v3_ESP.pdf`): no version, the language before `SDS`. One
  helper, `sds_file_name()` in `src/Helpers/functions.php`, builds all of
  them: `[{Manufacturer}_]{code}[_{n}][_v{n} | _DRAFT][_{language}]_SDS.pdf`.
  - Current sheet: `R1234_SDS.pdf`, `R1234_ESP_SDS.pdf`, `R1234_FRA_SDS.pdf`,
    `R1234_DEU_SDS.pdf`.
  - An older (superseded) version downloaded from the SDS page or the
    private-label history keeps its version: `R1234_v2_SDS.pdf`. "Older" means
    the same sheet has a newer published version in that language
    (`SdsFileName`); each language is judged on its own. For an alias sheet
    "newer" means a later row of the alias group with a PDF (the row emails
    attach). Since 2026-12-17 that is also the highest number (alias SDS
    numbers continue over the group: "Pack extensions and alias groups").
    Sheets written before then were numbered per alias, so a group can hold
    a newest v1 next to an older v3. The v1 is the current one until Bulk SDS
    Publish (or a send) publishes the group again at a number above both.
  - A draft preview: `R1234_DRAFT_SDS.pdf`. A preview of a published
    private-label version uses its download name.
  - Private label: `Acme_R1234_SDS.pdf`. The manufacturer is the name printed
    on that document (its snapshot; the live name when none was stored),
    accents simplified (`é` → `e`, `ß` → `ss`), letters and digits kept, other
    characters `_`, at most 40 characters. A custom code is printed and named
    as typed (`Acme_ABC-123_SDS.pdf`).
  - The code is the code printed on the sheet, without its pack size. Since
    2026-12-17 the pack size is an ending on the pack extension list of
    Admin > Settings (`sds_pack_code()` = `PackExtensions::strip()`; see
    "Pack extensions and alias groups" below): R1055-84 → R1055,
    UV49-9800-50 → UV49-9800, E6391-50-10 → E6391, AB-12-5G → AB (both
    endings are pack sizes); 56-330, UVBP-2020, H-CS-500 and ABC-12345 stay
    whole, `-84` stays. From 2026-12-15 to 2026-12-17 "a hyphen within 4
    digits of the end" was the pack, which also cut product codes (UV49-9800
    → UV49, 56-330 → 56). The sheet itself prints that code: finished goods
    (E6391-50 prints E6391), alias sheets, resale sheets and private label
    items named after an alias. Each alias code is its own product with its
    own sheet: UV49-8500 and UV49-9800 (both item 2UG0188) print their own
    codes and descriptions. Matching the company's own codes (the CMS sync,
    shipment resolution, No SDS required) still cuts at the first hyphen
    (`strip_pack_extension()`). The Prop 65 Lookup's "Shipped in the last 3
    years" match for a private label item named after an alias counts any
    pack size of that alias code (UV00-9500-2G or -84), not another alias
    code.
  - Measured on CMS (2026-12-17, 7,812 alias codes): one finished good has
    a pack-size ending (E6391-50, printed E6391; CMS also has a Resale item
    E6391 with the same description). 171 alias codes print more than the
    code before the first hyphen (168 with two or more hyphens, plus 56-330,
    62-330 and UVBP-2020 with no pack size); they print 39 different codes,
    such as UV00-9500, UV49-8500, 56-330, 00-600, 009-PY, H-CS-500,
    UVBP-2020 and UVC-6017. Resale: KT25-024U-01HA-5GR prints KT25-024U-01HA
    and KP50-007U-01QE prints KP50-007U. Sheets already published keep what
    they print until they are published again (below), but their download,
    email and ZIP names use the new code at once. Private label documents
    are the exception: their names use the code frozen on the document, so
    name and print change together at the item's next publish.
  - A sheet that prints another code than its alias group prints now (UV49
    on the old shared UV49-8500 / UV49-9800 sheet, UV00 on a UV00-9500
    sheet published before 2026-12-15, a pack size on an old sheet, or a
    code the pack extension list no longer gives) is published again under
    the group's code by the next Bulk SDS Publish run (when its product can
    be published), or by the first email, send-queue send or Shipped SDS ZIP
    that needs it (`AliasPublisher::ensurePublished()` /
    `printsStaleCode()`, which reads the sheet's printed code, else its file
    name). That is a new version; its change summary names the path
    ("Auto-published for shipment SDS send", "Published for the SDS send
    queue" or "Published for the shipped-SDS export"; bulk publish writes
    its usual summary, "Bulk publish" or "Bulk publish (resale)"). Like any update, the group's customers on the modes that send
    when the SDS changes get it with their next shipment. The sheet prints
    the description of the group's first alias by code, as bulk publish
    does, whichever alias's shipment triggered it. If a publish gate refuses
    (for example no company emergency phone), the existing sheet is sent as
    before and the reason goes to the PHP error log. The FG SDS Lookup and
    SDS page downloads show the older sheet until it is published again.
  - Email attachments (shipment emails and the SDS send queue), Shipped SDS
    ZIP, SDS Book export and Bulk SDS Export entries use the code without its
    pack size: R1055-84 ships `R1055_SDS.pdf`. An alias item uses the code its
    alias sheet prints (`AliasPublisher::printedCode()`): UV00-9500-2G ships
    `UV00-9500_SDS.pdf`, UV49-8500-2G `UV49-8500_SDS.pdf` and UV49-9800-2G
    `UV49-9800_SDS.pdf` (two products, two sheets), the names the SDS page
    and FG SDS Lookup give the same sheets.
    Any other item uses the code its sheet prints, the finished good's or
    resale item's code without its pack size
    (`SDSAutoSendService::fileCode()`), so the name matches the attached
    sheet: a pack recipe shipped as E6391-50-50 whose sheet prints E6391 is
    `E6391_SDS.pdf`, not `E6391-50_SDS.pdf`. The same PDF goes in once. In a
    ZIP or an email, a different sheet that would get the same name gets
    `R1055_2_SDS.pdf` (a ZIP used to leave it out). Names are compared
    without regard to case.
  - Emails send each product once: lines of one product (pack sizes of one
    code or alias code) attach its sheet once, and every other product is
    attached too (`SDSAutoSendService::sendOnceKey()`: the shipped code
    without its pack size and the sheet the line resolves to, 2026-12-17;
    R1055-50 and R1055-84 send one SDS, UV49-8500-2G and UV49-9800-2G two).
    Before, an email kept one line per code before the first hyphen. The second of two products sharing that part was left out, and
    its SDSs Not Sent row was still marked sent. Measured on CMS (2026-12-17), resolving codes as the
    send path does (an alias through its current inventory item, any other
    line by its code before the first hyphen): since 2020, 2 invoices had
    such a pair, both to Supreme Graphics in 2021 (N00120014: alias
    B1876-50 of E5847 and B1876-80 of E4216; N00120393: the same, plus
    BK1289-50 of E5848 and BK1289-80 of E4217). The second of each pair now
    goes out as `B1876_2_SDS.pdf`. No customer had such a pair on two orders
    shipped at the same time. In the OSHA modes the retry and **Send all** /
    **Send all ready** on SDSs Not Sent also join a customer's rows across
    dates: 23 pairs of a customer and a code before the first hyphen
    covered two or more products since 2020 (for example UV14008-50 of
    3UC4779 and UV14008-54 of 3UC4791).
  - The FG SDS Lookup list (alias, resale and finished-good rows), the SDS
    Creation Readiness Check page of a resale item (its heading, the
    **Publish Resale SDS** note and confirm, and "Branded as") and the
    resale rows of the 2-year republish lists show the same code as the
    sheet and its file name (UV00-9500, KT25-024U-01HA, E6391 for
    E6391-50). The Lookup lists one alias row per alias group (one product
    and one alias code without its pack size: B1876-50 of E5847 and
    B1876-80 of E4216 are two rows), and searches finished goods by their
    full code. Each Lookup alias row links its alias group's newest sheet in
    each language, the one emails attach. Before, it linked the first member's highest
    version, an older sheet once a new pack variant had joined the group.
  - The SDS Book export and Bulk SDS Export hold each product's own sheet
    only (`alias_id IS NULL`); an alias sheet with a newer version than its
    product's was exported under the product's code before.
  - A blank code is left out: `SDS.pdf`, `ESP_SDS.pdf`.
  - Only ASCII letters, digits, `_` and `-` appear in these names.
  - Unchanged: supplier (raw material) SDS downloads (`SDS_{code}.pdf`,
    vendor documents), the SDS Archive, ZIP file names (`SDS_Export_EN_…`,
    `SDS_Export_ESP_…`; `EN` kept so an English-only ZIP is told apart),
    GHS labels and reports.
  - Customers get every new version under the same attachment name. The
    version is printed in the PDF (Section 16) and kept in
    `sds_send_log.sds_version_id`.
- Before adding the planned unique index `uq_plsds_item_lang_ver`
  (item_id, language, version) on `private_label_sds`, run
  `sudo -u www-data php /var/www/sds-system/scripts/check-pl-duplicates.php`
  and confirm it reports no duplicate rows. The index is drafted in the 051
  footer; the number 052 went to the content audit, so the index will ship
  in a later migration.
- `private_label_items.updated_at` and `manufacturers.updated_at` are
  staleness inputs: any metadata-only write to those tables must use
  `updated_at = updated_at` or every item will show as stale.

---

## Per-product SDS text overrides (audit #36)

- `text_overrides` (finished_good_id + language + section + field_key,
  `sds_version_id IS NULL`) holds **operator-typed text only**, keyed by
  finished_good_id, or by raw_material_id for resale SDSs
  (`/sds/resale/{rm}/edit`, migration 059). The editor at
  `/sds/{fg}/edit?lang=xx` shows the automatic text as the grey placeholder /
  "Automatic:" hint; a blank field, or text identical to the automatic value,
  is never stored and deletes any stored row ("Reset to automatic").
- Overrides are per language: an EN override does not reach ES/FR/DE.
- Section 15 OSHA Status and TSCA Status are not editable (Q12): they follow
  Section 2 and the TSCA inventory; stored rows are ignored and removed by
  pass 2. OSHA Status reads "This product is (not) classified as hazardous
  under OSHA 29 CFR 1910.1200." (es / fr / de the same in their words; owner,
  2026-12-18: no "HazCom 2024", on the labels either). The wording lives in
  the translation files, so it never makes an SDS stale: a sheet changes
  when it is next published for any other reason (published sheets keep
  the old wording, as published). `scripts/data/legacy-override-texts.php`
  (old automatic text from git history, for pass 2; never printed) keeps
  the old "HazCom 2024" sentences. Section 16 defines HazCom only while the
  sheet prints it: with the Sections 12–15 footnote off
  (`sds.show_ghs_section_note` = '0'), new sheets also drop "HazCom = ..."
  from the abbreviations (with it on, the default, Section 16 is unchanged).
- Blank rows are never applied (#56). Hints show each field with the
  product's other overrides applied (#57).
- Rows written before #36 may just repeat the generated default and freeze it.
  Run `scripts/cleanup-default-overrides.php` (dry-run, then `--apply`) once
  after deploying #36; it regenerates each product/language and deletes only
  rows equal to the automatic text, and compares the sheet before and after:
  a cross-feeding row (9.flash_point, 10.incompatible, 12.persistence) can
  change another field, and those products are queued on SDS Updates with
  --apply. Then run pass 2 (`cleanup-legacy-overrides.php`), which does change
  printed output and queues the products it touches. Rows with custom text,
  or products that fail to generate, are reported and kept.
- Resale raw-material SDSs are edited at `/sds/resale/{rm}/edit?lang=xx`
  (link "Edit SDS text" on the SDS Creation Readiness Check). The rows carry
  raw_material_id with finished_good_id NULL and apply to the resale sheet and
  its resale alias sheets only.

---

## SDS content policy

Fixed in code, not in admin settings (audit item #8). The constants and the
policy comment live in `src/Services/SDSGenerator.php` next to
`PRESCRIBED_RANGES` / `formatConcentration()`; change them, this section and
`docs/sds-content-audit.md` together.

- **Disclosure cut-off: 0.1 % w/w.** A constituent appears in Section 3 (and
  in the Section 11 component block) only at >= 0.1 % of the finished good,
  and only if it is classified as hazardous or has an occupational exposure
  limit on file (29 CFR 1910.1200 App. D, Section 3(c)). 0.1 % is the lowest
  ingredient cut-off in App. A, so nothing that can drive a classification
  is hidden. There is no per-ingredient "non-hazardous" switch (the
  raw-material checkbox was removed, audit #17); these rules alone decide
  the listing. Section 8 prints the exposure limits of every constituent the
  hazard engine loads (>= 0.01 %); rows between 0.01 % and 0.1 % print
  `<0.1%` there.
- **Exact percentages are never printed.** Section 3, the Section 8
  "Conc%" column, the Section 11 carcinogenicity line and component
  toxicology block, and the Section 12 component aquatic table show the
  widest prescribed band that fully contains the ingredient's min–max
  (every contribution's lower and upper bound summed through nested
  finished goods; exact percentages count as both; resale sheets the same);
  if no single band contains it, the band containing the maximum with the
  lowest lower end, so the printed upper end is never below the real
  maximum (audit #16). Sections 8, 11 and 12 reuse the
  Section 3 band for the same CAS, so the sections cannot disagree. Bands are the prescribed concentration ranges of
  29 CFR 1910.1200(i)(1) (May 2024 final rule, 89 FR 44144; same table as
  Canada HPR s. 5.7(1)): 0.1–1, 0.5–1.5, 1–5, 3–7, 5–10, 7–13, 10–30,
  15–40, 30–60, 45–70, 60–80, 65–85, 80–100 %.
- Because exact percentages are withheld on every row, the 29 CFR
  1910.1200(i)(1) withholding statement (`section3.trade_secret_note`)
  prints on every SDS that lists components, not only when a raw material
  is flagged as a trade secret.
- Section 15 SARA 313 reportable components and HAP components print the
  same prescribed-range band as Section 3 for that CAS, with the SARA de
  minimis threshold; the band's upper end is the upper-bound concentration
  40 CFR 372.45(f) requires when the specific percent is withheld, and the
  sheet says so under the SARA list. Total HAP content stays an exact
  figure (a mixture property, like VOC). Prop 65 prints the warning text
  plus each listed chemical with its OEHHA listing type; NSRL/MADL/listing
  dates are never printed. VOC calculation assumptions (SG = 1.0, VOC = 0
  defaults) are applied silently and never printed (audit #42).
- **Section 9 physical state and solubility (audit #18).** Physical state
  is the finished good's own value, else the physical state of the
  highest-wt% raw material in the expanded composition, else Liquid; the
  same resolved state drives Section 6 containment and Section 8
  engineering controls. Solubility is the formula's soluble-fraction band
  (soluble raws count fully, partially soluble half; raws without a value
  are ignored): >= 90 % Soluble, 5–90 % Partially soluble, 1–5 %
  Negligible solubility, < 1 % Not soluble in water, otherwise Not
  determined. VOC less water & exempts and solids vol% are not printed;
  missing SG (1.0) and VOC (0) defaults stay silent (audit #18/#42).
  Migration 054 one-time reset every "Soluble"/"Partially soluble" raw
  material to "Negligible solubility in water" and bumped its
  `updated_at`; the affected count is in `settings`
  (`sds.migration.054.solubility_reset_count`).
- SDS snapshots generated before Section 8/11/12 banding carry no band; a
  re-render from such a snapshot (send queue, private-label re-brand)
  shows an empty Conc% cell / no concentration after the CAS, never the
  exact value. Republish to refresh.
- **Substance vs mixture (audit #6).** Section 3 "Type:" defaults to Mixture.
  "Substance" prints only when the finished good is set to Substance, or is
  Auto with a single-line formula whose raw material is set to Substance, or
  (resale) the raw material is set to Substance. Set on the finished good /
  raw material edit pages; changing it republishes affected products on the
  next bulk publish.
- **Product families (audit #3).** Settings → Product Families holds each
  family's UV/LED flag, membership rules (code prefix / description
  contains / exact code; aliases are matched too) and per-language Section 1
  Recommended Use / Restrictions on Use defaults. Every raw material and
  product resolves to one family: manual pick on the item form > direct rule
  match > (products only) the family with the largest wt% share of the
  expanded formula; unresolved items print the translation-file text.
  Section 1 prints: per-FG text override > the product's own Recommended
  Use / Restrictions columns > family default for the SDS language (blank →
  en) > translation file (`section1.*_resale` for resale raw-material
  SDSs). Resolution reruns on CMS import, on every product / formula /
  raw-material save, and from "Recompute now" (preview, then Apply). A
  reassigned raw material is bumped (`updated_at`); a reassigned product
  with a published SDS gets one raw material of its formula bumped plus an
  SDS Updates entry; editing a family's default text does the same for
  every item resolved to it. The UV acrylate rule pack gates on the
  resolved family's UV flag (name heuristic only for items with no family).
  Migration 053 seeded the families from the old `sds.product_families`
  list and linked legacy `finished_goods.family` names as manual picks.
