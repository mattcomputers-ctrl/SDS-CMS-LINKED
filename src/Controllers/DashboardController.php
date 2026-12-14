<?php

declare(strict_types=1);

namespace SDS\Controllers;

use SDS\Core\Database;
use SDS\Services\ReviewCounts;

class DashboardController
{
    public function index(): void
    {
        session_release();   // 2026-12-14: read-only page (login lands here)
        view('dashboard/index', [
            'pageTitle'    => 'Dashboard',
            'reviewCounts' => can_read('cas_determinations') ? self::reviewCounts(isset($_GET['refresh'])) : null,
        ]);
    }

    /**
     * CAS Determinations counts (2026-10-22): the stored ones while fresh
     * (ReviewCounts::TTL; every visit to CAS Determinations stores them),
     * else computed from the same lists the page shows, and stored. A
     * failure never takes the dashboard down: ['unavailable' => true].
     *
     * @return array{needs:int, tsca:int, stot:int, at:string}|array{unavailable:true}
     */
    private static function reviewCounts(bool $refresh): array
    {
        // 2026-12-14: the counts run the bulk publish planner over the whole
        // SDS history. Every login lands here, so the stored counts are shown
        // whatever their age ("Counts as of ..."); the hourly notification
        // cron refreshes them. They are computed here only on Refresh or when
        // none are stored, one computation at a time.
        $cached = ReviewCounts::read(null, null, null);
        if ($cached !== null && !$refresh) {
            return $cached;
        }
        try {
            session_release();   // other tabs of this user need not wait for the planner
            return ReviewCounts::refresh(Database::getInstance()) ?? $cached ?? ['unavailable' => true];
        } catch (\Throwable $e) {
            error_log('Dashboard review counts failed: ' . $e->getMessage());
            return $cached ?? ['unavailable' => true];
        }
    }
}
