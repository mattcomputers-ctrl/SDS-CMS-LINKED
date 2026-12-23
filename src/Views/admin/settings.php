<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<form id="settingsForm" method="POST" action="/admin/settings" enctype="multipart/form-data">
    <?= csrf_field() ?>
    <div class="settings-layout">
        <nav class="settings-nav" aria-label="Settings sections">
            <a href="#set-company" class="active">Manufacturer</a>
            <a href="#set-logos">Logos</a>
            <a href="#set-sds">SDS Configuration</a>
            <a href="#set-lists">Dropdown Lists</a>
            <a href="#set-legal">Legal and Report Text</a>
            <a href="#set-content">SDS Content Options</a>
            <a href="#set-email">Email (SMTP)</a>
            <a href="#set-cms">CMS Sync</a>
            <a href="#set-publish">Bulk Publish</a>
            <a href="#set-time">Time Zone and Blackouts</a>
            <a href="#set-reg">Regulatory Thresholds</a>
            <a href="#set-system">Logout and Maintenance</a>
        </nav>
        <div class="settings-sections">

        <section class="card settings-section" id="set-company">
        <h2 class="card-title">Manufacturer Information</h2>
        <p class="text-muted mb-1">This information appears in Section 1 of every standard SDS, in the PDF header and as the PDF author. Private label SDSs use the manufacturer record instead. Country is printed at the end of the address when set.</p>

        <div class="form-grid-2col">
            <div class="form-group full-width"><label>Company Name</label><input type="text" name="company__name" value="<?= e($settings['company.name'] ?? '') ?>"></div>
            <div class="form-group full-width"><label>Street Address</label><input type="text" name="company__address" value="<?= e($settings['company.address'] ?? '') ?>"></div>
            <div class="form-group"><label>City</label><input type="text" name="company__city" value="<?= e($settings['company.city'] ?? '') ?>"></div>
            <div class="form-group"><label>State / Province</label><input type="text" name="company__state" value="<?= e($settings['company.state'] ?? '') ?>"></div>
            <div class="form-group"><label>ZIP / Postal Code</label><input type="text" name="company__zip" value="<?= e($settings['company.zip'] ?? '') ?>"></div>
            <div class="form-group"><label>Country</label><input type="text" name="company__country" value="<?= e($settings['company.country'] ?? '') ?>"></div>
            <div class="form-group"><label>Phone</label><input type="text" name="company__phone" value="<?= e($settings['company.phone'] ?? '') ?>"></div>
            <div class="form-group"><label>Email</label><input type="email" name="company__email" value="<?= e($settings['company.email'] ?? '') ?>"></div>
            <div class="form-group"><label>Website</label><input type="url" name="company__website" value="<?= e($settings['company.website'] ?? '') ?>" placeholder="https://"></div>
            <div class="form-group full-width"><label>Emergency Phone (e.g. CHEMTREC) <span class="text-danger">*</span></label><input type="text" name="company__emergency_phone" required value="<?= e($settings['company.emergency_phone'] ?? '') ?>" placeholder="e.g. CHEMTREC: (800) 424-9300"><small class="text-muted">Required. Printed as the 24-hour emergency phone number in Section 1 of every standard SDS (29 CFR 1910.1200 Appendix D). Publishing is blocked while this is blank.</small></div>
        </div>
        </section>

        <section class="card settings-section" id="set-logos">
        <h2 class="card-title">Logos</h2>
        <div class="grid-2col">
        <div>
        <h3>Company Logo</h3>
        <p class="text-muted mb-1">Upload your company logo to appear on SDS documents. Accepted formats: PNG, JPG, GIF. Max 2 MB.</p>

        <?php if (!empty($settings['company.logo_path'])): ?>
            <div class="logo-preview" style="margin-bottom: 1rem;">
                <img src="<?= e($settings['company.logo_path']) ?>" alt="Company Logo" style="max-height: 80px; max-width: 300px; border: 1px solid #e0e0e0; padding: 4px; border-radius: 4px; background: #fff;">
                <div style="margin-top: 0.25rem;">
                    <label style="font-weight: normal; font-size: 0.85rem; color: #888;">
                        <input type="checkbox" name="remove_logo" value="1"> Remove current logo
                    </label>
                </div>
            </div>
        <?php endif; ?>

        <div class="form-group" style="max-width: 400px;">
            <input type="file" name="company_logo" accept="image/png,image/jpeg,image/gif">
        </div>
        </div>
        <div>
        <h3>Login Page Logo</h3>
        <p class="text-muted mb-1">Upload a logo to display on the login page. Accepted formats: PNG, JPG, GIF. Max 2 MB.</p>

        <?php if (!empty($settings['login.logo_path'])): ?>
            <div class="logo-preview" style="margin-bottom: 1rem;">
                <img src="<?= e($settings['login.logo_path']) ?>" alt="Login Logo" style="max-height: 100px; max-width: 300px; border: 1px solid #e0e0e0; padding: 4px; border-radius: 4px; background: #fff;">
                <div style="margin-top: 0.25rem;">
                    <label style="font-weight: normal; font-size: 0.85rem; color: #888;">
                        <input type="checkbox" name="remove_login_logo" value="1"> Remove login logo
                    </label>
                </div>
            </div>
        <?php endif; ?>

        <div class="form-group" style="max-width: 400px;">
            <input type="file" name="login_logo" accept="image/png,image/jpeg,image/gif">
        </div>
        </div>
        </div>
        </section>

        <section class="card settings-section" id="set-sds">
        <h2 class="card-title">SDS Configuration</h2>
        <div class="form-grid-2col">
            <div class="form-group">
                <label>Missing Hazard Data Gate</label>
                <input type="hidden" name="sds__block_publish_missing" value="0">
                <label style="font-weight: normal;">
                    <input type="checkbox" name="sds__block_publish_missing" value="1"
                        <?= ((string) ($settings['sds.block_publish_missing'] ?? '1')) !== '0' ? 'checked' : '' ?>>
                    Block publishing when a constituent at or above the threshold has no federal hazard data and no Competent Person Determination
                </label>
                <small class="text-muted">Applies to every publish path: manual, resale, SDS Updates republish, private label and bulk publish (including the scheduled run). Automatic sending only emails SDSs that are already published. Default on.</small>
            </div>
            <div class="form-group">
                <label>Missing Data Threshold (%)</label>
                <input type="number" class="input-sm" name="sds__missing_threshold_pct" min="0.01" max="100" step="0.01" required value="<?= e($settings['sds.missing_threshold_pct'] ?? '1.0') ?>">
                <small class="text-muted">Constituent concentration (0.01–100) at or above which missing federal hazard data blocks publishing (when the gate above is on).</small>
            </div>
            <div class="form-group">
                <label>Water-Based Threshold (%)</label>
                <input type="number" class="input-sm" name="sds__water_based_threshold_pct" min="1" max="100" step="0.1" required value="<?= e($settings['sds.water_based_threshold_pct'] ?? '20') ?>">
                <small class="text-muted">A product counts as water-based when water (CAS 7732-18-5, including inside intermediates) is at or above this share of the formula, unless its product family says Yes or No. Used for "Protect from freezing" (Sections 7 and 10). Default 20.</small>
            </div>
            <div class="form-group">
                <label>Publishing CPU Workers</label>
                <input type="number" class="input-sm" name="sds__publish_workers" min="0" step="1" value="<?= e($settings['sds.publish_workers'] ?? '0') ?>">
                <small class="text-muted">0 = auto (minimum 8 workers). Set a specific number to override.</small>
            </div>
        </div>

        <h3>Product Families</h3>
        <p class="text-muted mb-1">Families, their UV/LED flag, membership rules and the per-language Section 1 defaults are managed on <a href="/admin/product-families">Settings &rarr; Product Families</a>. The former one-per-line list was migrated there (migration 053).</p>
        </section>

        <section class="card settings-section" id="set-lists">
        <h2 class="card-title">Dropdown Lists</h2>
        <h3>Physical State Options</h3>
        <p class="text-muted mb-1">Enter one physical state per line. These appear as dropdown options on the finished good form and populate SDS Section 9.</p>
        <div class="form-group">
            <textarea name="sds__physical_states" rows="5" style="font-size: 0.9rem;" placeholder="Liquid&#10;Paste&#10;Solid&#10;Powder&#10;Gel"><?= e($settings['sds.physical_states'] ?? '') ?></textarea>
        </div>

        <h3>Color Options</h3>
        <p class="text-muted mb-1">Enter one color per line. These appear as dropdown options on the finished good form and populate SDS Section 9.</p>
        <div class="form-group">
            <textarea name="sds__color_options" rows="5" style="font-size: 0.9rem;" placeholder="Black&#10;White&#10;Yellow&#10;Cyan&#10;Magenta&#10;Transparent&#10;Various"><?= e($settings['sds.color_options'] ?? '') ?></textarea>
        </div>

        <h3>Net Weight Units</h3>
        <p class="text-muted mb-1">Enter one unit per line. These appear as dropdown options for the net weight field on GHS labels.</p>
        <div class="form-group">
            <textarea name="label__net_weight_units" rows="5" style="font-size: 0.9rem;" placeholder="LBS&#10;OZ&#10;KG&#10;G&#10;GAL&#10;L&#10;ML&#10;FL OZ&#10;QT&#10;PT"><?= e($settings['label.net_weight_units'] ?? '') ?></textarea>
        </div>

        <h3>Trade Secret Descriptions</h3>
        <p class="text-muted mb-1">Enter one trade secret description per line. These appear as dropdown options when marking a CAS constituent as a trade secret.</p>
        <div class="form-group">
            <textarea name="sds__trade_secret_descriptions" rows="5" style="font-size: 0.9rem;" placeholder="Proprietary Resin Blend&#10;Proprietary Pigment Dispersion&#10;Proprietary Additive"><?= e($settings['sds.trade_secret_descriptions'] ?? '') ?></textarea>
        </div>

        </section>

        <section class="card settings-section" id="set-legal">
        <h2 class="card-title">Legal and Report Text</h2>
        <h3>Legal / Disclaimer Statement</h3>
        <p class="text-muted mb-1">Printed after Section 16 on every SDS, in the language of the sheet. Use this for legal disclaimers, liability limitations, or any language required by your legal counsel. Leave a language blank to print the built-in default shown as the placeholder. Private label manufacturers can override this per language on their own form.</p>
        <?php
        $disclaimerLangs    = $disclaimerLangs    ?? ['en'];
        $disclaimerDefaults = $disclaimerDefaults ?? [];
        $disclaimerNames    = ['en' => 'English', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German'];
        ?>
        <?php foreach ($disclaimerLangs as $lang): ?>
        <div class="form-group">
            <label><?= e($disclaimerNames[$lang] ?? strtoupper($lang)) ?> (<?= e(strtoupper($lang)) ?>)</label>
            <textarea name="sds__legal_disclaimer__<?= e($lang) ?>" rows="5" style="font-size: 0.9rem;" placeholder="<?= e($disclaimerDefaults[$lang] ?? '') ?>"><?= e($settings['sds.legal_disclaimer.' . $lang] ?? '') ?></textarea>
        </div>
        <?php endforeach; ?>

        <h3>Report Disclaimer</h3>
        <p class="text-muted mb-1">This statement will appear at the bottom of HAP/VOC shipping report PDFs. Leave blank to omit the disclaimer from reports.</p>

        <div class="form-group">
            <textarea name="sds__report_disclaimer" rows="4" style="font-size: 0.9rem;"><?= e($settings['sds.report_disclaimer'] ?? '') ?></textarea>
        </div>
        </section>

        <section class="card settings-section" id="set-content">
        <h2 class="card-title">SDS Content Options</h2>
        <h3>Sections 12–15 Footnote</h3>
        <p class="text-muted mb-1">When enabled, a one-line footnote is printed once, at the end of Section 15 of every SDS, stating that the Section 12–15 headings are required by 29 CFR 1910.1200(g)(2) but that their content is regulated by other agencies (EPA, DOT) and is not enforced by OSHA. The wording is translated per SDS language. Most commercial SDSs omit this note; uncheck to drop it from newly generated documents (previously published versions are not changed).</p>
        <div class="form-group">
            <input type="hidden" name="sds__show_ghs_section_note" value="0">
            <label style="font-weight: normal;">
                <input type="checkbox" name="sds__show_ghs_section_note" value="1"
                    <?= ((string) ($settings['sds.show_ghs_section_note'] ?? '1')) !== '0' ? 'checked' : '' ?>>
                Print the Sections 12–15 footnote
            </label>
        </div>

        <h3>UV Acrylate Rule Pack</h3>
        <p class="text-muted mb-1">When enabled, products whose resolved product family is flagged UV/LED (Settings → Product Families) get UV-curable safe-handling sentences inside Sections 4 (skin contact; acrylates at 0.1&nbsp;% or more recognised by CAS or name are named), 5, 6 and 7 (handling), a separate note in Section 11, and UV PPE sentences in Section 8 on the PPE lines the hazard data drives (all four lines when the product is a skin sensitizer, H317), in the language of the sheet. A per-product override of a field replaces its UV sentence too. Hazard classifications are not affected. The Section 7 "store away from UV light" sentence and the Section 10 "protect from UV light" condition print for every UV/LED family product regardless of this switch. Changing it affects newly generated documents only (republish affected products).</p>
        <div class="form-group">
            <input type="hidden" name="uv_acrylate_rule_pack" value="disabled">
            <label style="font-weight: normal;">
                <input type="checkbox" name="uv_acrylate_rule_pack" value="enabled"
                    <?= ((string) ($settings['uv_acrylate_rule_pack'] ?? 'enabled')) === 'enabled' ? 'checked' : '' ?>>
                Apply the UV acrylate rule pack
            </label>
        </div>
        </section>

        <section class="card settings-section" id="set-email">
        <h2 class="card-title">SMTP Email Configuration</h2>
        <p class="text-muted mb-1">Configure SMTP for automated SDS email delivery to customer regulatory contacts.</p>
        <div class="form-grid-2col">
            <div class="form-group"><label>SMTP Host</label><input type="text" name="mail__smtp_host" value="<?= e($settings['mail.smtp_host'] ?? '') ?>" placeholder="smtp.company.com"></div>
            <div class="form-group"><label>SMTP Port</label><input type="number" class="input-sm" name="mail__smtp_port" value="<?= e($settings['mail.smtp_port'] ?? '587') ?>"></div>
            <div class="form-group"><label>SMTP Username</label><input type="text" name="mail__smtp_user" value="<?= e($settings['mail.smtp_user'] ?? '') ?>"></div>
            <div class="form-group"><label>SMTP Password</label><input type="password" name="mail__smtp_password" value="<?= e($settings['mail.smtp_password'] ?? '') ?>"></div>
            <div class="form-group">
                <label>Encryption</label>
                <select name="mail__smtp_secure">
                    <option value="tls" <?= ($settings['mail.smtp_secure'] ?? 'tls') === 'tls' ? 'selected' : '' ?>>TLS (port 587)</option>
                    <option value="ssl" <?= ($settings['mail.smtp_secure'] ?? '') === 'ssl' ? 'selected' : '' ?>>SSL (port 465)</option>
                    <option value="" <?= ($settings['mail.smtp_secure'] ?? 'tls') === '' ? 'selected' : '' ?>>None</option>
                </select>
            </div>
            <div class="form-group"><label>From Address</label><input type="email" name="mail__from_address" value="<?= e($settings['mail.from_address'] ?? '') ?>" placeholder="sds@company.com"></div>
            <div class="form-group"><label>From Name</label><input type="text" name="mail__from_name" value="<?= e($settings['mail.from_name'] ?? 'SDS System') ?>"></div>
            <div class="form-group full-width">
                <label>Email Subject</label>
                <input type="text" name="mail__sds_subject" value="<?= e($settings['mail.sds_subject'] ?? 'Safety Data Sheets') ?>">
            </div>
            <div class="form-group full-width">
                <label>Email Body</label>
                <textarea name="mail__sds_body" rows="5" style="font-family: monospace;"><?= e($settings['mail.sds_body'] ?? "Hello,\nPlease see attached for Safety Data Sheets from \"{company_name}\".\n\nBest regards,\nRegulatory Team\n\"{company_name}\"") ?></textarea>
                <small class="text-muted">Use <code>{company_name}</code> to insert the manufacturer name. Line breaks are preserved.</small>
            </div>
        </div>
        </section>

        <section class="card settings-section" id="set-cms">
        <h2 class="card-title">CMS Sync Schedule</h2>
        <?php if (!empty($settings['cms_sync.last_run_at'])): ?>
        <div class="alert alert-muted" style="font-size: 0.85rem;">
            Last sync ran at <strong><?= e($settings['cms_sync.last_run_at']) ?></strong>
        </div>
        <?php endif; ?>
        <p class="text-muted mb-1">Controls when and how often the CMS sync runs. The system crontab triggers the script every hour; these settings control whether it actually executes.</p>

        <div class="form-group">
            <input type="hidden" name="cms_sync__enabled" value="0">
            <label style="font-weight: normal;">
                <input type="checkbox" name="cms_sync__enabled" value="1"
                    <?= ((string) ($settings['cms_sync.enabled'] ?? '1')) !== '0' ? 'checked' : '' ?>>
                Enable CMS sync
            </label>
            <small class="text-muted">Uncheck to stop the cron from doing anything. Leave checked in normal operation.</small>
        </div>

        <?php $syncFreq = $settings['cms_sync.frequency'] ?? 'hourly'; ?>
        <div class="form-grid-2col">
            <div class="form-group">
                <label>Frequency</label>
                <select name="cms_sync__frequency" id="cmsSyncFrequency">
                    <option value="hourly" <?= $syncFreq === 'hourly' ? 'selected' : '' ?>>Hourly</option>
                    <option value="daily" <?= $syncFreq === 'daily' ? 'selected' : '' ?>>Daily</option>
                    <option value="weekly" <?= $syncFreq === 'weekly' ? 'selected' : '' ?>>Weekly</option>
                </select>
            </div>
            <div class="form-group" id="cmsSyncMinuteGroup">
                <label>Minute Past the Hour</label>
                <input type="number" class="input-sm" name="cms_sync__run_minute" min="0" max="59" value="<?= e($settings['cms_sync.run_minute'] ?? '7') ?>">
                <small class="text-muted">0–59. Saving updates the system crontab so the hourly sync fires at this minute.</small>
            </div>
            <div class="form-group" id="cmsSyncTimeGroup" style="display: none;">
                <label>Time of Day</label>
                <input type="time" name="cms_sync__run_time" value="<?= e($settings['cms_sync.run_time'] ?? '06:00') ?>">
                <small class="text-muted">24-hour time. The sync will run within a 30-minute window of this time.</small>
            </div>
            <div class="form-group" id="cmsSyncDayGroup" style="display: none;">
                <label>Day of Week</label>
                <select name="cms_sync__run_day">
                    <?php
                    $days = ['0' => 'Sunday', '1' => 'Monday', '2' => 'Tuesday', '3' => 'Wednesday', '4' => 'Thursday', '5' => 'Friday', '6' => 'Saturday'];
                    $currentDay = $settings['cms_sync.run_day'] ?? '1';
                    foreach ($days as $val => $label): ?>
                        <option value="<?= $val ?>" <?= $currentDay === $val ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group"><label>Shipment History (days)</label><input type="number" class="input-sm" name="cms_sync__shipment_days" min="1" step="1" value="<?= e($settings['cms_sync.shipment_days'] ?? '1095') ?>"><small class="text-muted">How many days of shipment history to import from CMS</small></div>
        </div>

        <div class="form-group">
            <label>Active Hours</label>
            <p class="text-muted" style="margin: 0 0 0.5rem; font-size: 0.85rem;">
                Select which hours the sync is allowed to run. Uncheck hours when backups or other heavy I/O operations are scheduled.
                Only applies to Hourly frequency.
            </p>
            <?php
            $activeHoursRaw = $settings['cms_sync.active_hours'] ?? '';
            $activeHours = $activeHoursRaw !== '' ? array_map('intval', explode(',', $activeHoursRaw)) : range(0, 23);
            ?>
            <div class="hour-grid">
                <?php for ($h = 0; $h < 24; $h++):
                    $checked = in_array($h, $activeHours) ? 'checked' : '';
                    $label = sprintf('%02d:00', $h);
                ?>
                    <label class="hour-toggle <?= $checked ? 'active' : '' ?>">
                        <input type="checkbox" name="cms_sync__active_hours[]" value="<?= $h ?>" <?= $checked ?>>
                        <?= $label ?>
                    </label>
                <?php endfor; ?>
            </div>
            <div style="margin-top: 0.5rem;">
                <button type="button" class="btn btn-sm btn-outline" onclick="toggleAllHours(true)">Select All</button>
                <button type="button" class="btn btn-sm btn-outline" onclick="toggleAllHours(false)">Deselect All</button>
            </div>
        </div>
        </section>

        <section class="card settings-section" id="set-publish">
        <h2 class="card-title">Bulk Publish and Pack Extensions</h2>
        <div class="form-group">
            <input type="hidden" name="cms_sync__auto_bulk_publish" value="0">
            <label style="font-weight: normal;">
                <input type="checkbox" name="cms_sync__auto_bulk_publish" value="1"
                    <?= ((string) ($settings['cms_sync.auto_bulk_publish'] ?? '1')) !== '0' ? 'checked' : '' ?>>
                Auto-run Bulk SDS Publish after every CMS sync
            </label>
            <small class="text-muted">Uses the same eligibility rules as the <a href="/bulk-publish">Bulk SDS Publish</a> page.</small>
        </div>

        <div class="form-group">
            <label>Republish SDSs older than (months)</label>
            <input type="number" name="sds__max_sheet_age_months" min="0" max="1200" step="1" required style="max-width: 120px;"
                value="<?= e($settings['sds.max_sheet_age_months'] ?? (string) \SDS\Controllers\BulkPublishController::parseSheetAgeMonths(\SDS\Core\App::config('sds.max_sheet_age_months', \SDS\Controllers\BulkPublishController::MAX_SHEET_AGE_MONTHS))) ?>">
            <small class="text-muted" style="display: block;">The 2-year republish. Bulk SDS Publish gives a finished good or resale item a new SDS version when its current version was first published this many months ago or more, if it can be published and it shipped in the last 3 years. Its aliases and private label documents get one too. Customers who get SDSs when they change receive it with their next shipment. 0 = off. Default 24.</small>
        </div>

        <div class="form-group">
            <label>Global hazard rule republishes per bulk run</label>
            <input type="number" name="sds__max_rule_republish_per_run" min="0" max="999999" step="1" required style="max-width: 120px;"
                value="<?= e($settings['sds.max_rule_republish_per_run'] ?? (string) \SDS\Controllers\BulkPublishController::parseRuleRepublishCap(\SDS\Core\App::config('sds.max_rule_republish_per_run', \SDS\Controllers\BulkPublishController::MAX_RULE_REPUBLISH_PER_RUN))) ?>">
            <small class="text-muted" style="display: block;">When a global hazard rule changes the hazards of many products, bulk publish republishes at most this many finished goods per run (with their aliases and private labels), after the other products. The rest follow in the next runs. 0 = no limit. Default 500.</small>
        </div>

        <div class="form-group">
            <label for="sds__pack_extensions">Pack extensions</label>
            <?php $packListShown = isset($packPending['text']) ? (string) $packPending['text'] : \SDS\Services\PackExtensions::toText($packList ?? \SDS\Services\PackExtensions::list()); ?>
            <textarea id="sds__pack_extensions" name="sds__pack_extensions" rows="6" style="max-width: 420px; font-family: monospace;"><?= e($packListShown) ?></textarea>
            <?php if (isset($packPending['changed'])): ?>
                <label style="display: block; margin-top: 0.3rem;">
                    <input type="checkbox" name="pack_extensions_confirm" value="<?= (int) $packPending['changed'] ?>">
                    Yes, save this list: <?= (int) $packPending['changed'] ?> <?= (int) $packPending['changed'] === 1 ? 'alias prints' : 'aliases print' ?> a different product code, and each of their SDSs gets a new version.
                </label>
            <?php endif; ?>
            <small class="text-muted" style="display: block;">
                A product code or alias that ends in one of these has it left off the SDS and the SDS file names, and the pack sizes of one product share one SDS: UV49-9800-50 and UV49-9800-84 both get the UV49-9800 SDS.
                GHS labels never show an alias code. A resale item's GHS label shows the code its SDS shows.
                Each different alias code is its own product with its own SDS (UV49-8500 and UV49-9800).
                List only pack sizes, never a part of a product code: for UV49-9800-50 list -50, not -9800.
                One per line, or separated by commas or spaces. The hyphen in front is optional. Letters and digits only, up to 10. An empty list leaves every code whole.
                If a change would make more than <?= (int) \SDS\Controllers\AdminController::PACK_CONFIRM_ALIASES ?> aliases print a different code, or empties the list, the page asks you to confirm before it saves.
            </small>
            <?php if (!empty($packUnlisted)): ?>
                <div class="alert alert-muted" style="margin-top: 0.5rem; font-size: 0.85rem;">
                    <strong>Code endings in use that are not on the list.</strong>
                    These print as part of the code. If one of them is a pack size, add it to the list.
                    <table class="table" style="margin-top: 0.4rem; max-width: 640px;">
                        <thead><tr><th>Ending</th><th>Codes</th><th>For example</th></tr></thead>
                        <tbody>
                        <?php foreach ($packUnlisted as $u): ?>
                            <tr>
                                <td><code><?= e($u['suffix']) ?></code></td>
                                <td><?= (int) $u['count'] ?></td>
                                <td><?= e(implode(', ', $u['examples'])) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        </section>

        <section class="card settings-section" id="set-time">
        <h2 class="card-title">Time Zone and Blackout Windows</h2>
        <h3>Timezone</h3>
        <p class="text-muted mb-1">All timestamps, schedules, and cron windows use this timezone.</p>
        <div class="form-grid-2col">
            <div class="form-group">
                <label>Timezone</label>
                <select name="app__timezone" class="searchable-select">
                    <?php
                    $currentTz = $settings['app.timezone'] ?? date_default_timezone_get();
                    foreach (DateTimeZone::listIdentifiers() as $tz): ?>
                        <option value="<?= e($tz) ?>" <?= $tz === $currentTz ? 'selected' : '' ?>><?= e($tz) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>

        <h3>Blackout Windows</h3>
        <p class="text-muted mb-1">
            All cron jobs (CMS sync, bulk publish, housekeeping, scheduled backups) will skip execution if they start during a blackout window.
            Use this to avoid conflicts with PVE/Proxmox backups or other heavy I/O operations.
            Timezone: <strong><?= e(date_default_timezone_get()) ?></strong>
        </p>
        <?php
        $blackoutWindows = json_decode($settings['cron.blackout_windows'] ?? '[]', true);
        if (!is_array($blackoutWindows)) $blackoutWindows = [];
        while (count($blackoutWindows) < 3) $blackoutWindows[] = ['start' => '', 'end' => ''];
        ?>
        <?php foreach ($blackoutWindows as $i => $win): ?>
        <div class="form-grid-2col" style="max-width: 500px; margin-bottom: 0.25rem;">
            <div class="form-group">
                <label>Window <?= $i + 1 ?> Start</label>
                <input type="time" name="blackout_start[]" value="<?= e($win['start'] ?? '') ?>">
            </div>
            <div class="form-group">
                <label>Window <?= $i + 1 ?> End</label>
                <input type="time" name="blackout_end[]" value="<?= e($win['end'] ?? '') ?>">
            </div>
        </div>
        <?php endforeach; ?>
        <small class="text-muted">Leave both fields blank to disable a window. Wraps around midnight (e.g. 23:00–01:00 covers 23:00–23:59 and 00:00–00:59).</small>
        <input type="hidden" name="cron__blackout_windows" id="blackout-windows-json" value="<?= e($settings['cron.blackout_windows'] ?? '[]') ?>">
        </section>

        <section class="card settings-section" id="set-reg">
        <h2 class="card-title">Regulatory Thresholds</h2>
        <h3>Raw Material SDS Staleness</h3>
        <p class="text-muted mb-1">Controls the threshold used by the <a href="/stale-rm-sds">Stale RM SDS</a> page. Raw materials whose supplier SDS hasn't been confirmed current within this window are surfaced for vendor follow-up.</p>
        <div class="form-grid-2col">
            <div class="form-group"><label>Stale Threshold (days)</label><input type="number" class="input-sm" name="sds__rm_stale_days" min="1" step="1" value="<?= e($settings['sds.rm_stale_days'] ?? '1095') ?>"><small class="text-muted">Default 1095 (3 years). RMs exceeding this are flagged as stale.</small></div>
        </div>

        <h3>California Proposition 65</h3>
        <p class="text-muted mb-1">Threshold below which a CAS-matched Prop 65 chemical is treated as trace and gets the "(trace)" suffix in the generated warning text. Applies to chemicals pulled automatically from <code>prop65_list</code> via composition CAS numbers. Manual entries on the raw-material page still have their own Trace checkbox.</p>
        <div class="form-grid-2col">
            <div class="form-group"><label>Auto-Trace Threshold (%)</label><input type="number" class="input-sm" name="prop65__auto_trace_threshold_pct" min="0" step="0.01" value="<?= e($settings['prop65.auto_trace_threshold_pct'] ?? '0.1') ?>"><small class="text-muted">Default 0.1 % — matches the OSHA HazCom Section 3 disclosure threshold for CMR chemicals.</small></div>
        </div>

        <h3>Airborne/Unbound Particles Override (Inhalation-Only Hazards)</h3>
        <p class="text-muted mb-1">
            CAS numbers listed here are treated as inhalation-only hazards. When the finished product
            contains any non-solid/non-powder ingredient (liquid, paste, gel, or a blank physical state),
            the particulate is bound and no longer airborne, so these CAS are left out of the hazard
            classification entirely (no H351, signal word, pictogram or P-statements from them) and their
            Section 8 exposure limits and Prop 65 warnings (on SDSs, labels, and the Prop 65 report) are
            <strong>suppressed</strong>. Section 11 still lists their IARC/NTP/OSHA carcinogen listing
            with a note that it applies to inhalable dust only. All-powder/solid products keep everything
            (Carcinogenicity Category 2, H351, at 0.1 % or more). List only substances whose hazards are
            inhalation-only: every hazard of a listed CAS is ignored in a bound product.
            Enter one CAS number per line. Chemical names are resolved automatically from the Prop 65 list.
        </p>
        <div class="form-group">
            <textarea name="sds__inhalation_only_cas" id="inhalationOnlyCas" rows="6" style="font-family: monospace; font-size: 0.9rem;"
                      placeholder="1333-86-4&#10;13463-67-7"><?= e($settings['sds.inhalation_only_cas'] ?? "1333-86-4\n13463-67-7") ?></textarea>
        </div>
        <?php if (!empty($inhalationCasNames)): ?>
        <table class="table" style="max-width: 500px; margin-bottom: 1rem;">
            <thead><tr><th>CAS Number</th><th>Chemical Name</th></tr></thead>
            <tbody>
            <?php foreach ($inhalationCasNames as $cas => $name): ?>
                <tr>
                    <td style="font-family: monospace;"><?= e($cas) ?></td>
                    <td><?= e($name) ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        <?php endif; ?>
        <div class="settings-actions-box">
            <div class="settings-actions-title">Runs immediately, not part of Save</div>
            <div class="d-flex align-center">
                <button type="button" class="btn btn-secondary" id="bumpInhalationSds">
                    Bump Affected SDSs
                </button>
                <div id="bumpResult"></div>
            </div>
            <small class="text-muted" style="display: block; margin-top: 0.35rem;">
                Marks all SDSs containing these CAS numbers as stale so they get regenerated on next bulk publish.
            </small>
        </div>
        </section>

        <section class="card settings-section" id="set-system">
        <h2 class="card-title">Logout and Maintenance</h2>
        <h3>Automatic Logout</h3>
        <div class="form-grid-2col">
            <div class="form-group">
                <label>Log out after (minutes of inactivity)</label>
                <input type="number" class="input-sm" name="auth__session_timeout_minutes" min="2" max="720" step="1"
                       value="<?= e($settings['auth.session_timeout_minutes'] ?? '30') ?>">
                <small class="text-muted">
                    Users are signed out after this many minutes without activity. A warning appears
                    1 minute before sign-out; any click or keypress keeps the session alive.
                    Range 2&ndash;720 minutes (values outside are clamped). Default 30.
                </small>
            </div>
        </div>

        <h3>Maintenance</h3>
        <div class="form-grid-2col">
            <div class="form-group"><label>Audit Log Retention (days)</label><input type="number" class="input-sm" name="cron__log_retention_days" value="<?= e($settings['cron.log_retention_days'] ?? '365') ?>"></div>
        </div>

        <div class="settings-actions-box">
            <div class="settings-actions-title">Runs immediately, not part of Save</div>
            <p class="mb-1"><strong>Regenerate every SDS</strong></p>
            <div class="alert alert-warning alert-static" style="font-size: 0.85rem;">
                <strong>&#9888; Warning:</strong> This marks every <em>unblocked</em> finished good (all raw
                materials reviewed) as needing regeneration. The next <strong>Bulk SDS Publish</strong> will then
                regenerate all of them, and <strong>will take a long time to complete &mdash; likely several
                hours</strong>. Blocked products (with an unreviewed raw material) are not affected.
            </div>
            <div class="d-flex align-center">
                <button type="button" class="btn btn-warning" id="bumpAllSds">
                    Bump ALL unblocked SDSs
                </button>
                <div id="bumpAllResult"></div>
            </div>
        </div>
        </section>

        <div class="form-actions form-actions-sticky is-standalone<?= isset($packPending['changed']) ? ' is-dirty' : '' ?>">
            <button type="submit" class="btn btn-primary">Save Settings</button>
            <span class="savebar-status" id="saveStatus" role="status"><?= isset($packPending['changed']) ? 'Unsaved changes' : '' ?></span>
        </div>
        </div>
    </div>
</form>

<script>
(function() {
    var freq = document.getElementById('cmsSyncFrequency');
    var minuteGroup = document.getElementById('cmsSyncMinuteGroup');
    var timeGroup = document.getElementById('cmsSyncTimeGroup');
    var dayGroup = document.getElementById('cmsSyncDayGroup');
    var hourGrid = document.querySelector('.hour-grid');
    var hourGridParent = hourGrid ? hourGrid.closest('.form-group') : null;

    function updateFrequencyUI() {
        var v = freq.value;
        minuteGroup.style.display = v === 'hourly' ? '' : 'none';
        timeGroup.style.display = v !== 'hourly' ? '' : 'none';
        dayGroup.style.display = v === 'weekly' ? '' : 'none';
        if (hourGridParent) hourGridParent.style.display = v === 'hourly' ? '' : 'none';
    }

    freq.addEventListener('change', updateFrequencyUI);
    updateFrequencyUI();

    // Hour toggle visual state
    document.querySelectorAll('.hour-toggle input').forEach(function(cb) {
        cb.addEventListener('change', function() {
            this.closest('.hour-toggle').classList.toggle('active', this.checked);
        });
    });

    // Save bar: say "Unsaved changes" once a setting is edited (the
    // searchable timezone box's own search field has no name: ignored)
    var settingsForm = document.getElementById('settingsForm');
    var saveBar = settingsForm.querySelector('.form-actions-sticky');
    var saveStatus = document.getElementById('saveStatus');
    function markDirty(e) {
        if (!e.target || !e.target.name) return;
        saveBar.classList.add('is-dirty');
        saveStatus.textContent = 'Unsaved changes';
    }
    settingsForm.addEventListener('input', markDirty);
    settingsForm.addEventListener('change', markDirty);

    // Section menu: highlight the section being read. At the bottom of the
    // page the last (short) section can never reach the top, so it is
    // chosen there. A click highlights its own link straight away.
    var navLinks = Array.prototype.slice.call(document.querySelectorAll('.settings-nav a'));
    var sections = navLinks.map(function(a) { return document.getElementById(a.getAttribute('href').slice(1)); }).filter(Boolean);
    var holdUntil = 0, ticking = false;
    function setActive(id) {
        navLinks.forEach(function(a) { a.classList.toggle('active', a.getAttribute('href') === '#' + id); });
    }
    function updateActive() {
        ticking = false;
        if (Date.now() < holdUntil || !sections.length) return;
        var current = sections[0];
        var doc = document.documentElement;
        if (window.scrollY > 0 && window.innerHeight + window.scrollY >= doc.scrollHeight - 2) {
            current = sections[sections.length - 1];
        } else {
            sections.forEach(function(s) { if (s.getBoundingClientRect().top <= 140) current = s; });
        }
        setActive(current.id);
    }
    navLinks.forEach(function(a) {
        a.addEventListener('click', function() {
            setActive(a.getAttribute('href').slice(1));
            holdUntil = Date.now() + 400;
        });
    });
    window.addEventListener('scroll', function() {
        if (!ticking) { ticking = true; requestAnimationFrame(updateActive); }
    }, {passive: true});
    updateActive();

    // Serialize blackout windows into hidden field on submit
    settingsForm.addEventListener('submit', function() {
        var starts = document.querySelectorAll('input[name="blackout_start[]"]');
        var ends = document.querySelectorAll('input[name="blackout_end[]"]');
        var windows = [];
        for (var i = 0; i < starts.length; i++) {
            if (starts[i].value && ends[i].value) {
                windows.push({start: starts[i].value, end: ends[i].value});
            }
        }
        document.getElementById('blackout-windows-json').value = JSON.stringify(windows);
    });
})();

function toggleAllHours(state) {
    document.querySelectorAll('.hour-toggle input').forEach(function(cb) {
        cb.checked = state;
        cb.closest('.hour-toggle').classList.toggle('active', state);
        cb.dispatchEvent(new Event('change', {bubbles: true}));   // the save bar notes the change
    });
}

document.getElementById('bumpInhalationSds').addEventListener('click', function() {
    var btn = this;
    var resultDiv = document.getElementById('bumpResult');
    var cas = document.getElementById('inhalationOnlyCas').value.trim();
    if (!cas) {
        resultDiv.innerHTML = '<span style="color:#c00;">No CAS numbers entered.</span>';
        return;
    }
    btn.disabled = true;
    btn.textContent = 'Bumping...';
    resultDiv.innerHTML = '';

    fetch('/admin/settings/bump-inhalation-cas', {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('input[name="_csrf_token"]').value},
        body: JSON.stringify({cas_list: cas})
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        btn.disabled = false;
        btn.textContent = 'Bump Affected SDSs';
        if (data.success) {
            resultDiv.innerHTML = '<span style="color:#080;">' + data.message + '</span>';
        } else {
            resultDiv.innerHTML = '<span style="color:#c00;">' + (data.message || 'Error') + '</span>';
        }
    })
    .catch(function() {
        btn.disabled = false;
        btn.textContent = 'Bump Affected SDSs';
        resultDiv.innerHTML = '<span style="color:#c00;">Request failed.</span>';
    });
});

document.getElementById('bumpAllSds').addEventListener('click', function() {
    if (!confirm('Bump ALL unblocked SDSs?\n\nThe next Bulk SDS Publish will regenerate every unblocked finished good and may take several hours to complete. Continue?')) {
        return;
    }
    var btn = this;
    var resultDiv = document.getElementById('bumpAllResult');
    btn.disabled = true;
    btn.textContent = 'Bumping...';
    resultDiv.innerHTML = '';

    fetch('/admin/settings/bump-all-sds', {
        method: 'POST',
        headers: {'Content-Type': 'application/json', 'X-CSRF-Token': document.querySelector('input[name="_csrf_token"]').value},
        body: JSON.stringify({})
    })
    .then(function(r) { return r.json(); })
    .then(function(data) {
        btn.disabled = false;
        btn.textContent = 'Bump ALL unblocked SDSs';
        resultDiv.innerHTML = '<span style="color:' + (data.success ? '#080' : '#c00') + ';">' + (data.message || 'Error') + '</span>';
    })
    .catch(function() {
        btn.disabled = false;
        btn.textContent = 'Bump ALL unblocked SDSs';
        resultDiv.innerHTML = '<span style="color:#c00;">Request failed.</span>';
    });
});
</script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
