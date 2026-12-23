<?php include dirname(__DIR__) . '/layouts/main.php'; ?>

<?php
$isEdit = $mode === 'edit';
$action = $isEdit ? '/manufacturers/' . (int) $item['id'] : '/manufacturers';
?>

<div class="card">
    <form method="POST" action="<?= $action ?>" enctype="multipart/form-data">
        <?= csrf_field() ?>

        <h3 class="form-section-title" style="margin-top: 0; padding-top: 0; border-top: 0;">Manufacturer Information</h3>
        <div class="form-grid-2col">
            <div class="form-group full-width">
                <label for="name">Company Name <span class="text-danger">*</span></label>
                <input type="text" id="name" name="name" required pattern=".*\S.*" title="Name is required"
                       value="<?= e(old('name', $item['name'] ?? '')) ?>"
                       placeholder="e.g. Acme Ink Corporation">
            </div>

            <div class="form-group full-width">
                <label for="address">Street Address</label>
                <input type="text" id="address" name="address"
                       value="<?= e(old('address', $item['address'] ?? '')) ?>"
                       placeholder="e.g. 123 Industrial Blvd, Suite 100">
            </div>

            <div class="form-group">
                <label for="city">City</label>
                <input type="text" id="city" name="city"
                       value="<?= e(old('city', $item['city'] ?? '')) ?>">
            </div>

            <div class="form-group">
                <label for="state">State / Province</label>
                <input type="text" id="state" name="state"
                       value="<?= e(old('state', $item['state'] ?? '')) ?>">
            </div>

            <div class="form-group">
                <label for="zip">ZIP / Postal Code</label>
                <input type="text" id="zip" name="zip"
                       value="<?= e(old('zip', $item['zip'] ?? '')) ?>">
            </div>

            <div class="form-group">
                <label for="country">Country</label>
                <input type="text" id="country" name="country"
                       value="<?= e(old('country', $item['country'] ?? '')) ?>"
                       placeholder="e.g. United States">
            </div>
        </div>

        <h3 class="form-section-title">Contact Information</h3>
        <div class="form-grid-2col">
            <div class="form-group">
                <label for="phone">Phone Number</label>
                <input type="text" id="phone" name="phone"
                       value="<?= e(old('phone', $item['phone'] ?? '')) ?>"
                       placeholder="e.g. (555) 123-4567">
            </div>

            <div class="form-group">
                <label for="emergency_phone">Emergency Phone <span class="text-danger">*</span></label>
                <input type="text" id="emergency_phone" name="emergency_phone" required
                       value="<?= e(old('emergency_phone', $item['emergency_phone'] ?? '')) ?>"
                       placeholder="e.g. CHEMTREC: (800) 424-9300">
                <small class="text-muted">Required. Printed as the 24-hour emergency phone number in Section 1 of every SDS issued under this manufacturer's name (29 CFR 1910.1200 Appendix D). It must be a number whose emergency-response contract covers this manufacturer's products; nothing falls back to the company number.</small>
            </div>

            <div class="form-group">
                <label for="email">Email</label>
                <input type="email" id="email" name="email"
                       value="<?= e(old('email', $item['email'] ?? '')) ?>">
            </div>

            <div class="form-group">
                <label for="website">Website</label>
                <input type="text" id="website" name="website"
                       value="<?= e(old('website', $item['website'] ?? '')) ?>"
                       placeholder="e.g. https://www.example.com">
            </div>
        </div>

        <h3 class="form-section-title">Logo &amp; Settings</h3>
        <div class="form-grid-2col">
            <div class="form-group">
                <label for="logo">Company Logo</label>
                <?php if ($isEdit && !empty($item['logo_path'])): ?>
                    <div style="margin-bottom: 0.5rem;">
                        <img src="<?= e($item['logo_path']) ?>" alt="Current Logo" style="max-height: 60px; max-width: 200px; border: 1px solid #e0e0e0; padding: 4px; border-radius: 4px; background: #fff;">
                        <label style="display: inline-flex; align-items: center; gap: 0.3rem; margin-left: 0.5rem; cursor: pointer;">
                            <input type="checkbox" name="remove_logo" value="1">
                            <span class="text-muted">Remove logo</span>
                        </label>
                    </div>
                <?php endif; ?>
                <input type="file" name="logo" id="logo" accept="image/png,image/jpeg,image/gif">
                <small class="text-muted">PNG, JPG, or GIF. Max 2 MB.</small>
            </div>

            <?php if ($isEdit): ?>
                <?php
                // Counts from ManufacturerController::edit()
                $plItemCount   = (int) ($plItemCount ?? 0);
                $plActiveCount = (int) ($plActiveCount ?? 0);
                $plUrl         = '/private-label/manufacturer/' . (int) $item['id'];
                ?>
                <div class="form-group">
                    <label>Private Label Items</label>
                    <div style="border: 1px solid #e0e0e0; border-radius: 4px; padding: 0.6rem 0.8rem; background: #fafafa;">
                        <strong><?= $plItemCount ?></strong> item(s)
                        <?php if ($plItemCount > 0): ?>
                            <span class="text-muted">(<?= $plActiveCount ?> active)</span>
                        <?php endif; ?>
                        <?php if (can_read('private_label')): ?>
                            &mdash; <a href="<?= $plUrl ?>">Manage</a>
                        <?php endif; ?>
                    </div>
                    <small class="text-muted">Products sold under this manufacturer's label. Changing the address or logo marks every item stale until it is republished.</small>
                </div>
            <?php endif; ?>

        </div>

        <h3 class="form-section-title">Legal / Disclaimer Statement</h3>
        <p class="text-muted mb-1">Printed after Section 16 on every private label SDS issued under this manufacturer. Leave a language blank to inherit the system default for that language (Admin &rarr; Settings &rarr; Legal / Disclaimer Statement).</p>
        <?php
        $languages   = $languages   ?? ['en'];
        $disclaimers = $disclaimers ?? [];
        $langNames   = ['en' => 'English', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German'];
        ?>
        <div class="form-grid-2col">
        <?php foreach ($languages as $lang): ?>
            <div class="form-group">
                <label for="disclaimer_<?= e($lang) ?>"><?= e($langNames[$lang] ?? strtoupper($lang)) ?> (<?= e(strtoupper($lang)) ?>)</label>
                <textarea id="disclaimer_<?= e($lang) ?>" name="disclaimer_<?= e($lang) ?>" rows="4" placeholder="Blank = inherit system default"><?= e(old('disclaimer_' . $lang, $disclaimers[$lang] ?? '')) ?></textarea>
            </div>
        <?php endforeach; ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= $isEdit ? 'Update' : 'Create' ?> Manufacturer</button>
            <a href="/manufacturers" class="btn btn-outline">Cancel</a>
        </div>
    </form>
</div>

<?php include dirname(__DIR__) . '/layouts/footer.php'; ?>
