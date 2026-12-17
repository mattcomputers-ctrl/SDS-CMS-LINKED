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
starts such a run). A language retired on Admin → SDS Versions is not brought
back. A product counts as up to date only from its current version's FIRST
sheet, so a change made while the run was writing its other languages still
gets a full new version next time. The customer auto-send holds a shipment
line while its product's sheet in one of the customer's languages is older
than the English sheet it would send (`Waiting for languages: N` in the log),
at most 24 hours, so customers do not get a new English sheet with an old one
in their language; the line is sent once the languages are complete. The work
list is built once per job; a sheet (or private-label document) that a manual
publish replaced during the run is skipped, never overwritten from the older
version.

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
  say which one it was.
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
Prop 65 warning on the SDS"; owner: "List them, marked"). New columns: **Raw
Material(s) Listing It** and **SDS Prop 65 Warning**; the chemical summary
adds **Items Whose SDS Warns**. Each shipped code resolves as on the page:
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
codes that resolve to different products are never merged. A resale pack
variant shipped with the same data as another raw material is named as
shipped ("RS500-5 (same data as RS500-1)"). An unknown concentration shows
"n/a" in the CSV and PDF.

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
| TSCA Inventory | `/tsca` | EPA rows (refreshed by the import) and manual rows (survive imports). The header shows the row count and the latest import (#29). |
| RCRA Waste Codes | `/rcra` | Per-CAS D004–D043 toxicity-characteristic and F/K/P/U listed-waste codes for Section 13. D001–D003 are derived, not rows (#26). |
| CAS Determinations | `/determinations` | Tabs: Needs Determination, Determinations Made, CAS Descriptions (with the N / S / halogen checkboxes and "Flags" save, #19), TSCA Review (per-CAS override + required note, #29). `?tab=descriptions` / `?tab=tsca` open a tab directly. |
| SDS text editor | `/sds/{fg}/edit?lang=xx` | Per-language overrides; the automatic text shows as a hint; "Reset to automatic" (#36). |
| Settings | `/admin/settings` | Missing Hazard Data Gate + threshold, Sections 12–15 Footnote (#25), UV Acrylate Rule Pack (#35), per-language legal disclaimer (#34), emergency phone (#2). |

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
- **Who may set it:** admins, plus any group given "Raw Materials: mark "No
  SDS required" (non-chemicals)" (`rm_sds_not_required`) = Full Access on
  Admin → Groups → Edit. Set it on the Raw Materials list (filter, tick,
  "Mark No SDS required"), on the SDS requirement card at the top of Raw
  Materials → Edit, on the create form, or with the "Not a chemical" buttons
  on Bulk SDS Publish, CMS Import → Incomplete and Stale RM SDS. Each change
  is audited as `sds_not_required_set` / `sds_not_required_cleared` with the
  note and the current-formula products.

```bash
# Items marked No SDS required
sdsq 'SELECT id, internal_code, supplier_product_name FROM raw_materials WHERE sds_not_required = 1 ORDER BY internal_code'

# Marked items still used in a current formula (their data still feeds these SDSs)
sdsq 'SELECT rm.internal_code, GROUP_CONCAT(DISTINCT fg.product_code ORDER BY fg.product_code SEPARATOR ", ") FROM raw_materials rm JOIN formula_lines fl ON fl.raw_material_id = rm.id JOIN formulas f ON f.id = fl.formula_id AND f.is_current = 1 JOIN finished_goods fg ON fg.id = f.finished_good_id WHERE rm.sds_not_required = 1 GROUP BY rm.id, rm.internal_code ORDER BY rm.internal_code'
```

`php scripts/cms-check-item.php <ItemCode>` shows an item's flag, whether
its base is ignored, and any 063 import exclusion.

---

## SDS translations (EN / ES / FR / DE)

SDSs are issued in EN, ES, FR and DE.

**Rule: every string that can reach a generated sheet (PDF or HTML preview)
lives in `templates/translations/{en,es,fr,de}.php` and is read through
`TranslationService`. Never use a PHP literal.** This covers labels,
banners, footers, table headers, "None", enum values and PDF metadata.

- Key families: `document.*` (title, banners, footer, PDF metadata), `labels.*`, `section1.*` … `section16.*`.
- GHS H/P statement text and pictogram names live in `ghs_{es,fr,de}.php`.
- Add new keys to all four files in the same change. Never rename an existing key: snapshots resolve labels by key.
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

## Private label SDS (registry)

- `private_label_items` is the registry: one row = "manufacturer M sells
  finished good F under identity I", edited from `/private-label/manufacturer/{id}`.
- Identity resolves at publish time: `custom_code` (verbatim) → shared alias
  (`alias_id`, pack suffix stripped) → base FG code; description follows the
  same chain independently. The printed values are frozen into
  `private_label_sds.product_code` / `product_description`.
- Every base FG publish (manual, SDS Update Required, bulk + cron) cascades a
  new version to that FG's active `auto_republish = 1` items. The
  `/sds-updates` "Republish Private Labels Only" button is a re-brand only
  (manufacturer address/logo change) — it never bumps the base SDS.
- Migration 051 backfills one item per historical (manufacturer, FG, alias)
  combo, tagged in `notes` ("Backfilled ... migration 051"). Review them on
  `/private-label` and retire one-offs BEFORE the next bulk publish.
- SDS PDF names carry the version, then the language: nothing for English,
  `_ESP` Spanish, `_FRA` French, `_DEU` German (`sds_language_suffix()`,
  2026-10-22). On disk a published base/alias SDS is `UVNG009_v1.pdf` /
  `UVNG009_v1_ESP.pdf`; a private label render is
  `{code}_PL_{Manufacturer}_v{n}[_ESP].pdf`; only unversioned previews keep
  the `{code}_SDS_{lang}_{Ymd_His}.pdf` timestamp form. Files stored before
  2026-10-22 keep `_es` on disk, but every download, ZIP entry and email
  attachment is named from the version row, so users see the new names:
  downloads `SDS_{code}_v{n}[_ESP].pdf` (SDS page and Lookup) and
  `PL_SDS_{code}_{Manufacturer}_v{n}[_ESP].pdf`, previews
  `SDS_{code}_{v{n}|draft}[_ESP].pdf`, export ZIP entries
  `{code}-SDS{n}[_ESP].pdf`, shipped-SDS ZIP entries `{item}_v{n}[_ESP].pdf`
  (each pack variant keeps its own name), email attachments (shipment
  emails and the SDS send queue, owner 2026-12-14) `{code}_v{n}[_ESP].pdf`
  with the pack extension cut, so R1055-84 attaches `R1055_v3.pdf` and
  `R1055_v3_ESP.pdf` (a different sheet that would get the same name in
  one email gets `_2`), SDS Archive entries `{code}_v{n}[_ESP].pdf`
  (older `_es` and timestamped `_SDS_{lang}_…` files renamed in the ZIP from
  the version row). ZIP names keep `EN` for English
  (`SDS_Export_EN_…`, `SDS_Export_ESP_…`) so an English-only ZIP is told
  apart from an all-language one. An exact-name clash gets `_2`, `_3`, …
  rather than overwriting. No random suffixes.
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
  pass 2.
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
