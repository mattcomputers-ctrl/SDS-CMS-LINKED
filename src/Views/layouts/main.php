<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(\SDS\Core\CSRF::token()) ?>">
    <title><?= e($pageTitle ?? 'SDS System') ?> — <?= e(\SDS\Core\App::config('app.name', 'SDS System')) ?></title>
    <link rel="stylesheet" href="/css/app.css?v=<?= (int) @filemtime(dirname(__DIR__, 3) . '/public/css/app.css') ?>">
</head>
<body>
    <!-- Sidebar overlay for mobile -->
    <div class="sidebar-overlay" id="sidebarOverlay"></div>

    <!-- Sidebar -->
    <aside class="sidebar" id="sidebar">
        <div class="sidebar-header">
            <a href="<?= is_sds_book_only() ? '/sds-book' : '/' ?>" class="sidebar-brand"><?= e(\SDS\Core\App::config('app.name', 'SDS System')) ?></a>
        </div>

        <?php if (isset($_SESSION['_user'])): ?>
        <nav class="sidebar-nav">
            <?php // Active item: the path itself or any sub-page of it, matched per path segment (query string ignored)
            $navPath = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
            $navOn = static fn (string $p): bool => $navPath === $p || str_starts_with($navPath, rtrim($p, '/') . '/'); ?>
            <ul class="sidebar-menu">
                <?php if (is_sds_book_only()): ?>
                    <li><a href="/sds-book" class="<?= $navOn('/sds-book') ? 'active' : '' ?>"><span class="menu-icon">&#128214;</span> Raw Material SDS Book</a></li>
                <?php else: ?>
                    <?php if (can_read('dashboard')): ?>
                    <li><a href="/" class="<?= $navPath === '/' ? 'active' : '' ?>"><span class="menu-icon">&#9632;</span> Dashboard</a></li>
                    <?php endif; ?>

                    <!-- Materials — products & ingredients -->
                    <li class="sidebar-section-label">Materials</li>
                    <?php if (can_read('raw_materials')): ?>
                    <li><a href="/raw-materials" class="<?= $navOn('/raw-materials') || $navOn('/sds/resale') ? 'active' : '' ?>"><span class="menu-icon">&#9830;</span> Raw Materials</a></li>
                    <li><a href="/cms-import/incomplete" class="<?= $navOn('/cms-import/incomplete') ? 'active' : '' ?>"><span class="menu-icon">&#128221;</span> Incomplete Raw Materials</a></li>
                    <?php endif; ?>
                    <?php if (can_read('finished_goods')): ?>
                    <li><a href="/finished-goods" class="<?= $navOn('/finished-goods') || ($navOn('/sds') && !$navOn('/sds/resale') && !$navOn('/sds/version')) || ($navOn('/formulas') && !$navOn('/formulas/mass-replace')) ? 'active' : '' ?>"><span class="menu-icon">&#9733;</span> Finished Goods</a></li>
                    <?php endif; ?>
                    <?php if (can_read('aliases')): ?>
                    <li><a href="/aliases" class="<?= $navOn('/aliases') ? 'active' : '' ?>"><span class="menu-icon">&#128279;</span> Aliases</a></li>
                    <?php endif; ?>

                    <!-- Customers & Distribution — outbound-facing parties -->
                    <li class="sidebar-section-label">Customers &amp; Distribution</li>
                    <?php if (can_read('customers')): ?>
                    <li><a href="/customers" class="<?= $navOn('/customers') ? 'active' : '' ?>"><span class="menu-icon">&#128101;</span> Customers</a></li>
                    <?php endif; ?>
                    <?php if (can_read('sds_send_queue')): ?>
                    <li><a href="/sds-send-queue" class="<?= $navOn('/sds-send-queue') ? 'active' : '' ?>"><span class="menu-icon">&#128233;</span> SDSs Not Sent</a></li>
                    <?php endif; ?>
                    <?php if (can_read('manufacturers')): ?>
                    <li><a href="/manufacturers" class="<?= $navOn('/manufacturers') ? 'active' : '' ?>"><span class="menu-icon">&#127981;</span> Manufacturers</a></li>
                    <?php endif; ?>
                    <?php if (can_read('private_label')): ?>
                    <li><a href="/private-label" class="<?= $navOn('/private-label') ? 'active' : '' ?>"><span class="menu-icon">&#128196;</span> Private Label SDS</a></li>
                    <?php endif; ?>
                    <?php if (can_read('reports')): ?>
                    <li><a href="/reports" class="<?= $navOn('/reports') ? 'active' : '' ?>"><span class="menu-icon">&#128202;</span> Reports</a></li>
                    <li><a href="/prop65-lookup" class="<?= $navOn('/prop65-lookup') ? 'active' : '' ?>"><span class="menu-icon">&#128270;</span> Prop 65 Lookup</a></li>
                    <?php endif; ?>

                    <!-- SDS — everything SDS-document-related -->
                    <li class="sidebar-section-label">SDS</li>
                    <?php if (can_read('fg_sds_lookup')): ?>
                    <li><a href="/lookup" class="<?= $navOn('/lookup') ? 'active' : '' ?>"><span class="menu-icon">&#128269;</span> FG SDS Lookup</a></li>
                    <?php endif; ?>
                    <?php if (can_read('sds_review')): ?>
                    <li><a href="/sds-review" class="<?= $navOn('/sds-review') ? 'active' : '' ?>"><span class="menu-icon">&#9989;</span> SDS Creation Readiness Check</a></li>
                    <?php endif; ?>
                    <?php if (can_read('rm_sds_book')): ?>
                    <li><a href="/sds-book" class="<?= $navOn('/sds-book') ? 'active' : '' ?>"><span class="menu-icon">&#128214;</span> RM SDS Book</a></li>
                    <?php endif; ?>
                    <?php if (can_read('bulk_publish')): ?>
                    <li><a href="/bulk-publish" class="<?= $navOn('/bulk-publish') ? 'active' : '' ?>"><span class="menu-icon">&#128196;</span> Bulk SDS Publish</a></li>
                    <?php endif; ?>
                    <?php if (can_read('bulk_export')): ?>
                    <li><a href="/bulk-export" class="<?= $navOn('/bulk-export') ? 'active' : '' ?>"><span class="menu-icon">&#128230;</span> Bulk SDS Export</a></li>
                    <?php endif; ?>
                    <?php if (can_read('sds_updates')): ?>
                    <li><a href="/sds-updates" class="<?= $navOn('/sds-updates') ? 'active' : '' ?>"><span class="menu-icon">&#9888;</span> SDS Update Required</a></li>
                    <?php endif; ?>
                    <?php if (can_read('stale_rm_sds')): ?>
                    <li><a href="/stale-rm-sds" class="<?= $navOn('/stale-rm-sds') ? 'active' : '' ?>"><span class="menu-icon">&#9201;</span> Stale RM SDS</a></li>
                    <?php endif; ?>

                    <!-- Labels — product-label workflow -->
                    <?php if (can_read('labels') || can_read('label_templates')): ?>
                    <li class="sidebar-section-label">Labels</li>
                    <?php if (can_read('labels')): ?>
                    <li><a href="/labels" class="<?= $navOn('/labels') ? 'active' : '' ?>"><span class="menu-icon">&#127991;</span> GHS Labels</a></li>
                    <?php endif; ?>
                    <?php if (can_read('label_templates')): ?>
                    <li><a href="/label-templates" class="<?= $navOn('/label-templates') ? 'active' : '' ?>"><span class="menu-icon">&#128196;</span> Label Templates</a></li>
                    <?php endif; ?>
                    <?php endif; ?>

                    <!-- Regulatory Data — chemistry & compliance reference tables -->
                    <?php if (can_read('cas_determinations') || can_read('global_hazard_rules') || can_read('exempt_vocs') || can_read('prop65_list') || can_read('hap_list') || can_read('tsca_list') || can_read('rcra_list') || can_read('sara313') || can_read('snur_list') || can_read('pictograms') || can_read('federal_data')): ?>
                    <li class="sidebar-section-label">Regulatory Data</li>
                    <?php endif; ?>
                    <?php if (can_read('cas_determinations')): ?>
                    <li><a href="/determinations" class="<?= $navOn('/determinations') ? 'active' : '' ?>"><span class="menu-icon">&#128300;</span> CAS Determinations</a></li>
                    <?php endif; ?>
                    <?php if (can_read('global_hazard_rules')): // 2026-12-22, migration 078 ?>
                    <li><a href="/global-hazard-rules" class="<?= $navOn('/global-hazard-rules') ? 'active' : '' ?>"><span class="menu-icon">&#128737;</span> Global Hazard Rules</a></li>
                    <?php endif; ?>
                    <?php if (can_read('exempt_vocs')): ?>
                    <li><a href="/exempt-vocs" class="<?= $navOn('/exempt-vocs') ? 'active' : '' ?>"><span class="menu-icon">&#127811;</span> Exempt VOC Library</a></li>
                    <?php endif; ?>
                    <?php if (can_read('prop65_list')): ?>
                    <li><a href="/prop65" class="<?= $navOn('/prop65') ? 'active' : '' ?>"><span class="menu-icon">&#128203;</span> Prop 65 List</a></li>
                    <?php endif; ?>
                    <?php if (can_read('hap_list')): ?>
                    <li><a href="/haps" class="<?= $navOn('/haps') ? 'active' : '' ?>"><span class="menu-icon">&#127981;</span> HAP List</a></li>
                    <?php endif; ?>
                    <?php if (can_read('tsca_list')): ?>
                    <li><a href="/tsca" class="<?= $navOn('/tsca') ? 'active' : '' ?>"><span class="menu-icon">&#128218;</span> TSCA Inventory</a></li>
                    <?php endif; ?>
                    <?php if (can_read('rcra_list')): // audit #26 (T3) ?>
                    <li><a href="/rcra" class="<?= $navOn('/rcra') ? 'active' : '' ?>"><span class="menu-icon">&#128465;</span> RCRA Waste Codes</a></li>
                    <?php endif; ?>
                    <?php if (can_read('sara313')): ?>
                    <li><a href="/admin/sara313" class="<?= $navOn('/admin/sara313') ? 'active' : '' ?>"><span class="menu-icon">&#128220;</span> SARA 313 List</a></li>
                    <?php endif; ?>
                    <?php if (can_read('snur_list')): ?>
                    <li><a href="/admin/snur-list" class="<?= $navOn('/admin/snur-list') ? 'active' : '' ?>"><span class="menu-icon">&#128220;</span> SNUR List</a></li>
                    <?php endif; ?>
                    <?php if (can_read('pictograms')): ?>
                    <li><a href="/admin/pictograms" class="<?= $navOn('/admin/pictograms') ? 'active' : '' ?>"><span class="menu-icon">&#9888;</span> Pictograms</a></li>
                    <?php endif; ?>
                    <?php if (can_read('federal_data')): ?>
                    <li><a href="/admin/federal-data" class="<?= $navOn('/admin/federal-data') || $navOn('/admin/echa-import') ? 'active' : '' ?>"><span class="menu-icon">&#127963;</span> Federal Data</a></li>
                    <?php endif; ?>

                    <!-- Integrations — external data pipelines -->
                    <?php if (can_read('cms_import')): ?>
                    <li class="sidebar-section-label">Integrations</li>
                    <li><a href="/cms-import" class="<?= $navOn('/cms-import') && !$navOn('/cms-import/incomplete') ? 'active' : '' ?>"><span class="menu-icon">&#128229;</span> CMS Import</a></li>
                    <?php endif; ?>

                    <!-- System — admin-only application-level management -->
                    <?php if (can_manage_users()): ?>
                    <li class="sidebar-section-label">System</li>
                    <li><a href="/formulas/mass-replace" class="<?= $navOn('/formulas/mass-replace') ? 'active' : '' ?>"><span class="menu-icon">&#128260;</span> Mass Replacement</a></li>
                    <li><a href="/admin/users" class="<?= $navOn('/admin/users') ? 'active' : '' ?>"><span class="menu-icon">&#128101;</span> Users</a></li>
                    <li><a href="/admin/groups" class="<?= $navOn('/admin/groups') ? 'active' : '' ?>"><span class="menu-icon">&#128274;</span> Permission Groups</a></li>
                    <li><a href="/admin/settings" class="<?= $navOn('/admin/settings') ? 'active' : '' ?>"><span class="menu-icon">&#9881;</span> Settings</a></li>
                    <li><a href="/admin/product-families" class="<?= $navOn('/admin/product-families') ? 'active' : '' ?>"><span class="menu-icon">&#127991;</span> Product Families</a></li>
                    <li><a href="/admin/sds-wording" class="<?= $navOn('/admin/sds-wording') ? 'active' : '' ?>"><span class="menu-icon">&#9998;</span> SDS Wording</a></li>
                    <li><a href="/admin/network-settings" class="<?= $navOn('/admin/network-settings') ? 'active' : '' ?>"><span class="menu-icon">&#127760;</span> Network Settings</a></li>
                    <li><a href="/admin/audit-log" class="<?= $navOn('/admin/audit-log') ? 'active' : '' ?>"><span class="menu-icon">&#128203;</span> Audit Log</a></li>
                    <li><a href="/admin/sds-versions" class="<?= $navOn('/admin/sds-versions') ? 'active' : '' ?>"><span class="menu-icon">&#128195;</span> SDS Versions</a></li>
                    <li><a href="/admin/backups" class="<?= $navOn('/admin/backups') ? 'active' : '' ?>"><span class="menu-icon">&#128190;</span> Backup &amp; Restore</a></li>
                    <li><a href="/admin/storage" class="<?= $navOn('/admin/storage') ? 'active' : '' ?>"><span class="menu-icon">&#128451;</span> Storage</a></li>
                    <li><a href="/admin/sds-archive" class="<?= $navOn('/admin/sds-archive') ? 'active' : '' ?>"><span class="menu-icon">&#128230;</span> SDS Archive</a></li>
                    <li><a href="/admin/training-data" class="<?= $navOn('/admin/training-data') ? 'active' : '' ?>"><span class="menu-icon">&#128218;</span> Training Data</a></li>
                    <li><a href="/admin/purge-data" class="sidebar-link-danger <?= $navOn('/admin/purge-data') ? 'active' : '' ?>"><span class="menu-icon">&#128465;</span> Purge Data</a></li>
                    <?php endif; ?>
                <?php endif; ?>
            </ul>
        </nav>

        <div class="sidebar-footer">
            <div class="sidebar-pref">
                <label class="toggle-switch">
                    <input type="checkbox" id="pdfModeToggle">
                    <span class="toggle-slider"></span>
                </label>
                <label for="pdfModeToggle" class="sidebar-pref-label" id="pdfModeLabel">Open PDFs in new tab</label>
            </div>
            <div class="sidebar-user">
                <div class="sidebar-user-info">
                    <span class="sidebar-user-name"><?= e($_SESSION['_user']['display_name'] ?: $_SESSION['_user']['username']) ?></span>
                    <?php
                    $navUserGroups = \SDS\Services\PermissionService::getUserGroups((int) $_SESSION['_user']['id']);
                    if (!empty($navUserGroups)):
                        $navGroup = $navUserGroups[0];
                    ?>
                    <span class="badge badge-<?= (int) $navGroup['is_admin'] ? 'admin' : 'editor' ?>"><?= e($navGroup['name']) ?></span>
                    <?php endif; ?>
                </div>
                <a href="/logout" class="btn btn-sm btn-logout">Logout</a>
            </div>
        </div>
        <?php endif; ?>
    </aside>

    <!-- Main content area -->
    <div class="main-wrapper" id="mainWrapper">
        <!-- Top bar (mobile) -->
        <header class="topbar" id="topbar">
            <button class="sidebar-toggle" id="sidebarToggle" aria-label="Toggle sidebar">
                <span></span><span></span><span></span>
            </button>
            <span class="topbar-title"><?= e($pageTitle ?? \SDS\Core\App::config('app.name', 'SDS System')) ?></span>
        </header>

        <main class="content">
            <?php if (isset($pageTitle)): ?>
                <h1 class="page-title"><?= e($pageTitle) ?></h1>
            <?php endif; ?>
            <?= flash_messages() ?>
