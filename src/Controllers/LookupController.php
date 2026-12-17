<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\Database;
use SDS\Models\FinishedGood;

class LookupController
{
    public function index(): void
    {
        session_release();   // 2026-12-14: read-only page; other tabs need not wait
        $search  = trim($_GET['q'] ?? '');
        $page    = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = 250;

        $result = FinishedGood::lookupAllAliases($search, $page, $perPage);

        $total = $result['total'];
        $pages = (int) ceil($total / $perPage);

        view('lookup/index', [
            'pageTitle' => 'Finished Goods SDS Lookup',
            'items'     => $result['rows'],
            'total'     => $total,
            'query'     => $search,
            'filters'   => [
                'page'     => $page,
                'per_page' => $perPage,
            ],
            'pages'     => $pages,
        ]);
    }

    public function search(): void
    {
        // Redirect search to the same page with query param
        $this->index();
    }

    public function download(string $id): void
    {
        $db = Database::getInstance();

        // LEFT JOIN finished_goods so resale-path SDSs (finished_good_id
        // IS NULL, raw_material_id set) are also downloadable. The
        // product code falls back to the RM's internal_code when there
        // is no FG row (SdsFileName::forSheet() reads an alias group itself).
        $version = $db->fetch(
            "SELECT " . \SDS\Services\SDSAutoSendService::sheetColumns('sv') . ",
                    fg.product_code AS fg_product_code,
                    rm.internal_code AS rm_internal_code
             FROM sds_versions sv
             LEFT JOIN finished_goods fg ON fg.id = sv.finished_good_id
             LEFT JOIN raw_materials  rm ON rm.id = sv.raw_material_id
             WHERE sv.id = ? AND sv.status = 'published' AND sv.is_deleted = 0",
            [(int) $id]
        );

        if ($version === null) {
            $_SESSION['_flash']['error'] = 'SDS not found or not published.';
            redirect('/lookup');
        }

        $pdfPath = \SDS\Core\App::basePath() . '/' . $version['pdf_path'];

        if (!file_exists($pdfPath)) {
            $_SESSION['_flash']['error'] = 'PDF file not found.';
            redirect('/lookup');
        }
        session_release();   // 2026-12-14: streaming a PDF need not block the user's other tabs

        // Audit the download
        $db->insert('audit_log', [
            'user_id'     => current_user_id(),
            'entity_type' => 'sds_version',
            'entity_id'   => (string) $id,
            'action'      => 'download',
            'ip_address'  => $_SERVER['REMOTE_ADDR'] ?? null,
        ]);

        // Same name as SDSController::download() (owner, 2026-12-15): the
        // code the sheet prints without the pack size, the language before
        // "_SDS", a version only on an older one: BK1080_ESP_SDS.pdf.
        $filename = \SDS\Services\SdsFileName::forSheet($db, $version);

        $disposition = !empty($_COOKIE['sds_pdf_download']) ? 'attachment' : 'inline';
        header('Content-Type: application/pdf');
        header('Content-Disposition: ' . $disposition . '; filename="' . $filename . '"');
        header('Content-Length: ' . filesize($pdfPath));
        readfile($pdfPath);
        exit;
    }
}
