#!/bin/bash
# Read-only performance snapshot of the SDS server (2026-12-14). Changes nothing.
#   sudo bash /var/www/sds-system/scripts/perf-check.sh 2>&1 | tee /tmp/sds-perf.txt
# What to look for: vmstat "wa" (CPU waiting on disk), the dsync write time,
# the buffer pool size against the database size, buffer pool misses, the
# page timings, and anything stuck in the MariaDB process list.
APP=/var/www/sds-system
sdsq() { sudo -u www-data php -r '
$c = require "/var/www/sds-system/config/config.php"; $d = $c["db"];
$pdo = new PDO("mysql:host=".$d["host"].";dbname=".$d["name"].";charset=utf8mb4", $d["user"], $d["password"]);
foreach ($pdo->query($argv[1], PDO::FETCH_ASSOC) as $r) { echo implode("\t", array_map(fn($v) => (string) $v, $r)), "\n"; }
' -- "$1"; }
h() { echo; echo "===== $*"; }

h "uptime / load / memory"; uptime; free -m; nproc
h "vmstat 1 6 (wa = % of time waiting on disk; si/so = swapping)"; vmstat 1 6
h "disk: 200 synced 4k writes (each waits for the storage, like a database commit)"
dd if=/dev/zero of=/var/tmp/sds-perf-dd bs=4k count=200 oflag=dsync 2>&1 | tail -1; rm -f /var/tmp/sds-perf-dd
h "disk: 64 MB uncached read"
dd if=/dev/zero of=/var/tmp/sds-perf-rd bs=1M count=64 oflag=direct 2>/dev/null
dd if=/var/tmp/sds-perf-rd of=/dev/null bs=1M iflag=direct 2>&1 | tail -1; rm -f /var/tmp/sds-perf-rd
h "filesystems"; df -h / /var/lib/mysql "$APP" 2>/dev/null
h "DNS (should be well under 0.1 s)"; cat /etc/resolv.conf | grep -v '^#'
for n in localhost "$(hostname)" google.com; do /usr/bin/time -f "$n %e s" getent hosts "$n" >/dev/null; done
h "Apache workers"; ps -C apache2 --no-headers | wc -l; grep -h -E "MaxRequestWorkers|ServerLimit" /etc/apache2/mods-enabled/mpm_*.conf 2>/dev/null
h "PHP sessions"; php -r 'echo "save_path=", ini_get("session.save_path"), " gc_probability=", ini_get("session.gc_probability"), "\n";'
for d in /var/lib/php/sessions "$APP/storage/sessions"; do [ -d "$d" ] && echo "$d: $(ls -1 "$d" 2>/dev/null | wc -l) files"; done
php -r 'echo "opcache.enable=", ini_get("opcache.enable"), "\n";'; php -i 2>/dev/null | grep -m1 -i "opcache.enable =>"
h "MariaDB settings"
sdsq "SELECT @@innodb_buffer_pool_size/1048576 AS buffer_pool_mb, @@innodb_flush_log_at_trx_commit AS flush_log, @@skip_name_resolve AS skip_name_resolve, @@max_connections AS max_conn, @@version AS version"
h "MariaDB buffer pool: reads from disk vs from memory (since start)"
sdsq "SELECT VARIABLE_NAME, VARIABLE_VALUE FROM information_schema.GLOBAL_STATUS WHERE VARIABLE_NAME IN ('INNODB_BUFFER_POOL_READ_REQUESTS','INNODB_BUFFER_POOL_READS','INNODB_BUFFER_POOL_WAIT_FREE','THREADS_CONNECTED','THREADS_RUNNING','SLOW_QUERIES','CREATED_TMP_DISK_TABLES','INNODB_ROW_LOCK_WAITS','INNODB_ROW_LOCK_TIME_AVG','UPTIME')"
h "MariaDB: database size and largest tables"
sdsq "SELECT ROUND(SUM(data_length+index_length)/1048576) AS total_mb FROM information_schema.TABLES WHERE table_schema = DATABASE()"
sdsq "SELECT table_name, table_rows, ROUND(data_length/1048576) AS data_mb, ROUND(index_length/1048576) AS index_mb FROM information_schema.TABLES WHERE table_schema = DATABASE() ORDER BY data_length+index_length DESC LIMIT 12"
h "sds_versions rows by status"; sdsq "SELECT status, is_deleted, COUNT(*) FROM sds_versions GROUP BY status, is_deleted"
h "MariaDB: what is running right now"
sdsq "SELECT id, user, command, time, state, LEFT(info, 120) FROM information_schema.PROCESSLIST WHERE command <> 'Sleep' ORDER BY time DESC"
h "Running cron / publish jobs"; ps -eo pid,etime,pcpu,cmd | grep -E "cms-sync|bulk-publish|publish-worker|daily-notif|housekeeping" | grep -v grep
h "Page timings from the server itself (login page and a static file)"
for u in /login /css/app.css; do curl -sk -o /dev/null -w "$u %{http_code} %{time_total}s\n" "http://localhost$u"; done
h "Generated PDFs on disk"; find "$APP/public/generated-pdfs" -type f 2>/dev/null | wc -l; du -sh "$APP/public/generated-pdfs" 2>/dev/null
h "Last cms-sync runs (durations)"; grep -E "^\[.*\] (CMS sync|Bulk|SDS customer)|completed in" "$APP/storage/logs/cms-sync.log" 2>/dev/null | tail -12
echo; echo "Done."
