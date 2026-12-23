<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<div class="card card-danger-zone" style="max-width: 760px;">
    <div class="danger-band">&#9888; Danger zone &mdash; this permanently deletes data</div>

    <div class="grid-2col">
    <div class="alert alert-danger alert-static">
        <strong>WARNING:</strong> This action will <strong>permanently delete ALL data</strong> from the system, including:
        <ul style="margin: 0.5rem 0 0 1.25rem; padding: 0;">
            <li>All raw materials and their constituents</li>
            <li>All finished goods and formulas</li>
            <li>All SDS versions and generated PDFs</li>
            <li>All private label registry items and private label SDS documents</li>
            <li>All competent person determinations</li>
            <li>All uploaded supplier SDS files</li>
            <li>All backups, audit logs, and refresh logs</li>
        </ul>
    </div>

    <div class="alert alert-success">
        <strong>The following will be PRESERVED:</strong>
        <ul style="margin: 0.5rem 0 0 1.25rem; padding: 0;">
            <li>System settings (company info, logos, configuration)</li>
            <li>User accounts</li>
            <li>Manufacturers (private label company details and logos)</li>
            <li>Pictogram images</li>
            <li>Regulatory seed data (SARA 313, Exempt VOC, HAP, Prop 65, Carcinogen lists)</li>
            <li>Hazard data, exposure limits, CAS master, and DOT transport records</li>
        </ul>
    </div>
    </div>

    <div class="alert alert-danger alert-static">
        <strong>THIS ACTION CANNOT BE UNDONE.</strong> It is strongly recommended that you create a full backup before proceeding.
        <br><a href="/admin/backups" class="btn btn-sm" style="margin-top: 0.5rem;">Go to Backup &amp; Restore</a>
    </div>

    <form method="POST" action="/admin/purge-data" id="purge-form">
        <?= csrf_field() ?>

        <div class="form-group" style="margin-bottom: 1rem;">
            <label for="admin_username">Admin Username</label>
            <input type="text" name="admin_username" id="admin_username" autocomplete="off" required
                   placeholder="Enter your admin username" style="max-width: 400px;">
        </div>

        <div class="form-group" style="margin-bottom: 1rem;">
            <label for="admin_password">Admin Password</label>
            <input type="password" name="admin_password" id="admin_password" autocomplete="off" required
                   placeholder="Enter your admin password" style="max-width: 400px;">
        </div>

        <div class="form-group" style="margin-bottom: 1.5rem;">
            <label for="confirm_delete">Type DELETE to confirm</label>
            <input type="text" name="confirm_delete" id="confirm_delete" autocomplete="off" required
                   placeholder="Type DELETE here" style="max-width: 400px; font-family: monospace; font-size: 1.1rem; letter-spacing: 0.1em;">
            <p class="text-muted" style="margin-top: 0.25rem; font-size: 0.85rem;">
                You must type the word DELETE in all capital letters to enable the purge button.
            </p>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-danger" id="purge-btn" disabled style="font-weight: 600;">
                Purge All Data
            </button>
            <a href="/admin/settings" class="btn btn-outline">Cancel</a>
        </div>
    </form>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var confirmInput = document.getElementById('confirm_delete');
    var purgeBtn = document.getElementById('purge-btn');
    var purgeForm = document.getElementById('purge-form');

    // Enable button only when "DELETE" is typed
    confirmInput.addEventListener('input', function () {
        purgeBtn.disabled = (this.value !== 'DELETE');
    });

    // Final confirmation dialog
    purgeForm.addEventListener('submit', function (e) {
        if (confirmInput.value !== 'DELETE') {
            e.preventDefault();
            return;
        }

        var msg = 'FINAL WARNING\n\n'
            + 'You are about to permanently delete ALL data from the system.\n'
            + 'Settings, users, pictograms, and regulatory seed data will be preserved.\n\n'
            + 'This action CANNOT be undone.\n\n'
            + 'Are you absolutely sure you want to proceed?';

        if (!confirm(msg)) {
            e.preventDefault();
        }
    });
});
</script>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
