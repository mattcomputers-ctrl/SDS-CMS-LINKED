<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<div class="grid-2col" style="margin-bottom: 1rem;">
    <!-- Data Status -->
    <div class="card">
        <h2 class="card-title">Data Status</h2>
        <?php if ($aliasCount > 0): ?>
            <div class="alert alert-success"><?= (int) $aliasCount ?> alias(es) synced from CMS.</div>
        <?php else: ?>
            <div class="alert alert-warning alert-static">No aliases synced yet. Run a <a href="/cms-import">CMS Import</a> to sync aliases.</div>
        <?php endif; ?>
        <?php if ($hasShippingData): ?>
            <div class="alert alert-success"><?= number_format($shippingCount) ?> shipment record(s) in the system.</div>
        <?php else: ?>
            <div class="alert alert-warning alert-static">No shipment data yet. Run a <a href="/cms-import">CMS Import</a> to sync shipments.</div>
        <?php endif; ?>
        <?php if ($lastSync): ?>
            <p class="text-muted">Last sync: <?= e($lastSync) ?></p>
        <?php endif; ?>
    </div>

    <!-- Spacer or info -->
    <div class="card">
        <h2 class="card-title">About</h2>
        <p class="text-muted">Aliases and shipment data are automatically synced from the CMS database. Use <a href="/cms-import">CMS Import</a> to sync manually, or wait for the next scheduled sync.</p>
    </div>
</div>

<?php if ($hasShippingData): ?>
<!-- Generate Report -->
<div class="card" style="margin-bottom: 1rem;">
    <h2 class="card-title">Generate HAP / VOC Report</h2>
    <p class="text-muted" style="margin-bottom: 0.75rem;">SDS exports will use aliases to match item names. A list of missing items (not yet in the SDS system) will be included when applicable. Items marked No SDS required (not chemicals; packaging and services on the <a href="/sds-send-queue/no-sds-items">No SDS required items</a> list) are left out of the shipped-SDS export and the HAP/VOC, Prop 65 and Ross reports.<?php if (can_read('order_history_report')): ?> The Order History report leaves out packaging, services, fees and other items marked No SDS required while the box next to its button is ticked (the default). Untick the box to list every shipped line.<?php endif; ?></p>
    <form id="reportForm">
        <input type="hidden" name="_csrf_token" value="<?= e(\SDS\Core\CSRF::token()) ?>">
        <div class="grid-2col">
            <div class="form-group">
                <label for="customer_field">Customer Identifier</label>
                <select name="customer_field" id="customer_field" class="form-control">
                    <option value="ship_to_name">Ship To Name</option>
                    <option value="bill_to">Bill To</option>
                    <option value="ship_to">Ship To</option>
                </select>
            </div>
            <div class="form-group">
                <label for="customer_value">Customer</label>
                <select name="customer_value" id="customer_value" class="form-control">
                    <option value="">-- Select Customer --</option>
                    <?php foreach ($customers as $c): ?>
                        <option value="<?= e($c) ?>"><?= e($c) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
        </div>
        <div class="grid-2col">
            <div class="form-group">
                <label for="date_from">Date From</label>
                <input type="date" name="date_from" id="date_from" class="form-control" required>
            </div>
            <div class="form-group">
                <label for="date_to">Date To</label>
                <input type="date" name="date_to" id="date_to" class="form-control" required>
            </div>
        </div>
        <input type="hidden" name="export_language" id="export_language" value="all">
        <div style="margin-top: 0.5rem;">
            <div class="report-row">
                <span class="report-label">HAP / VOC report</span>
                <button type="submit" class="btn btn-primary" formaction="/reports/generate" formmethod="POST">Download CSV</button>
                <button type="submit" class="btn btn-primary" formaction="/reports/generate-pdf" formmethod="POST">Download PDF</button>
            </div>
            <div class="report-row">
                <span class="report-label">Prop 65 report</span>
                <button type="submit" class="btn btn-outline" formaction="/reports/prop65" formmethod="POST"
                        title="Items shipped in the date range whose raw materials list a Prop 65 chemical (auto-detected or manual entry), with each chemical's concentration in the item (or trace) and whether the SDS prints the Prop 65 warning">Download CSV</button>
                <button type="submit" class="btn btn-outline" formaction="/reports/prop65-pdf" formmethod="POST"
                        title="Printable PDF version of the Prop 65 report">Download PDF</button>
            </div>
            <?php if (can_read('order_history_report')): ?>
            <span class="report-row">
                <span class="report-label">Order history</span>
                <button type="submit" class="btn btn-outline" formaction="/reports/order-history" formmethod="POST"
                        title="Items shipped in the date range with PO number, unit price, and UOM. Reversed invoice lines are excluded. While the box next to it is ticked, packaging, services, fees and other items marked No SDS required are left out.">Download CSV</button>
                <!-- Hidden 0 first: an unticked box sends 0; no field at all means exclude (OrderHistoryFilter). -->
                <input type="hidden" name="exclude_no_sds" value="0">
                <label for="exclude_no_sds" class="inline-check" style="white-space: normal;"
                       title="Ticked: the Order History report leaves out CMS Packaging and Services items (pails, lids, drums, fees, shipping charges) and every item marked No SDS required. Untick it to list every shipped line.">
                    <input type="checkbox" name="exclude_no_sds" id="exclude_no_sds" value="1" checked>
                    Exclude packaging, services, fees, and other items marked No SDS required.
                </label>
            </span>
            <?php endif; ?>
            <div class="report-row">
                <span class="report-label">SDS files</span>
                <div style="position: relative; display: inline-block;">
                    <button type="button" class="btn btn-outline" id="exportSdsBtn" aria-haspopup="true">Export SDS (ZIP) &#9662;</button>
                    <div id="exportSdsMenu" class="menu-up" style="display: none;">
                        <a href="#" class="export-sds-option" data-lang="en">English Only</a>
                        <a href="#" class="export-sds-option" data-lang="es">Spanish Only</a>
                        <a href="#" class="export-sds-option" data-lang="fr">French Only</a>
                        <a href="#" class="export-sds-option" data-lang="de">German Only</a>
                        <div style="border-top: 1px solid var(--border);"></div>
                        <a href="#" class="export-sds-option" data-lang="all" style="font-weight: 600;">All Languages</a>
                    </div>
                </div>
            </div>
        </div>
    </form>
</div>

<?php if (can_read('ross_report')): ?>
<!-- IL EPA Ross Calculation -->
<div class="card" style="margin-bottom: 1rem;">
    <h2 class="card-title">IL EPA Ross Calculation</h2>
    <p class="text-muted" style="margin-bottom: 0.75rem;">
        Totals lbs of VOC and HAP across <strong>all</strong> shipments in the period and applies
        NAPIM emission factors (mixing <?= number_format(0.0032, 4) ?> lb/lb, milling <?= number_format(0.0108, 4) ?> lb/lb)
        to calculate VOC and HAP emissions. Items missing raw material data are listed on the report.
    </p>
    <form method="POST">
        <?= csrf_field() ?>
        <div class="grid-2col">
            <div class="form-group">
                <label for="ross_date_from">Date From</label>
                <input type="date" name="date_from" id="ross_date_from" class="form-control" required>
            </div>
            <div class="form-group">
                <label for="ross_date_to">Date To</label>
                <input type="date" name="date_to" id="ross_date_to" class="form-control" required>
            </div>
        </div>
        <div class="grid-2col">
            <div class="form-group">
                <label for="mixing_ops">Mixing Operations</label>
                <input type="number" name="mixing_ops" id="mixing_ops" class="form-control" min="0" max="20" step="1" value="1">
            </div>
            <div class="form-group">
                <label for="milling_ops">Milling Operations</label>
                <input type="number" name="milling_ops" id="milling_ops" class="form-control" min="0" max="20" step="1" value="2">
            </div>
        </div>
        <div style="display: flex; gap: 0.5rem; margin-top: 0.5rem;">
            <button type="submit" class="btn btn-primary" formaction="/reports/ross" formmethod="POST">Download Excel (CSV)</button>
            <button type="submit" class="btn btn-primary" formaction="/reports/ross-pdf" formmethod="POST">Download PDF</button>
        </div>
    </form>
</div>
<?php endif; ?>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function() {
    var fieldSelect = document.getElementById('customer_field');
    var customerSelect = document.getElementById('customer_value');

    if (fieldSelect && customerSelect) {
        fieldSelect.addEventListener('change', function() {
            var field = this.value;
            fetch('/reports/customers?field=' + encodeURIComponent(field))
                .then(function(r) { return r.json(); })
                .then(function(customers) {
                    customerSelect.innerHTML = '<option value="">-- Select Customer --</option>';
                    customers.forEach(function(c) {
                        var opt = document.createElement('option');
                        opt.value = c;
                        opt.textContent = c;
                        customerSelect.appendChild(opt);
                    });
                });
        });
    }

    var exportBtn = document.getElementById('exportSdsBtn');
    var exportMenu = document.getElementById('exportSdsMenu');
    var exportForm = document.getElementById('reportForm');
    var exportLangInput = document.getElementById('export_language');

    if (exportBtn && exportMenu) {
        exportBtn.addEventListener('click', function(e) {
            e.preventDefault();
            exportMenu.style.display = exportMenu.style.display === 'none' ? 'block' : 'none';
        });

        document.addEventListener('click', function(e) {
            if (!exportBtn.contains(e.target) && !exportMenu.contains(e.target)) {
                exportMenu.style.display = 'none';
            }
        });

        var options = exportMenu.querySelectorAll('.export-sds-option');
        options.forEach(function(opt) {
            opt.addEventListener('click', function(e) {
                e.preventDefault();
                exportMenu.style.display = 'none';
                exportLangInput.value = this.getAttribute('data-lang');
                exportForm.action = '/reports/export-sds';
                exportForm.method = 'POST';
                exportForm.submit();
            });
        });
    }
});
</script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
