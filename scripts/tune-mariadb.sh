#!/bin/bash
# ============================================================
# Size MariaDB's InnoDB buffer pool to the server's RAM (2026-12-14).
#
# Run by update.sh and the installers as root; safe to run again. The
# server shipped with MariaDB's default 128 MB buffer pool while the SDS
# database grew to tens of GB (sds_versions and sds_generation_trace keep
# every published version), so most page loads read from disk, which on
# the Ceph-backed VM made every page slow with the CPU idle.
#
# - Target: 40% of the RAM (a quarter below 4 GB), in whole 128 MB chunks:
#   the web server and bulk publish workers run on the same VM.
#   Override: SDS_INNODB_BUFFER_POOL_MB=<MB> bash scripts/tune-mariadb.sh
# - Written to /etc/mysql/mariadb.conf.d/60-sds-tuning.cnf (MySQL:
#   mysql.conf.d), so it holds after a restart.
# - Applied live with SET GLOBAL when larger than the running value (no
#   restart, no outage); never shrunk live.
# - Left alone when another MariaDB config file sets innodb_buffer_pool_size
#   (an admin's own choice wins), or when the database is on another host.
#
# Uses MYSQL_CMD / MYSQL_AUTH from the environment when update.sh exports
# them; otherwise the root socket (sudo).
# ============================================================

set -u
MYSQL_CMD="${MYSQL_CMD:-mysql}"
command -v mariadb >/dev/null 2>&1 && [ "$MYSQL_CMD" = "mysql" ] && MYSQL_CMD="mariadb"
DB_HOST="${DB_HOST:-localhost}"

say()  { echo "  $*"; }

case "$DB_HOST" in
    localhost|127.0.0.1|::1|"") ;;
    *) say "Database is on $DB_HOST, not this server: buffer pool not changed."; exit 0 ;;
esac

if [ -d /etc/mysql/mariadb.conf.d ]; then
    CNF_DIR=/etc/mysql/mariadb.conf.d
elif [ -d /etc/mysql/mysql.conf.d ]; then
    CNF_DIR=/etc/mysql/mysql.conf.d
elif [ -d /etc/mysql/conf.d ]; then
    CNF_DIR=/etc/mysql/conf.d
else
    say "No MariaDB/MySQL config directory found: buffer pool not changed."
    exit 0
fi
CNF="$CNF_DIR/60-sds-tuning.cnf"

# An admin's own setting elsewhere wins: this script's own file, read after
# 50-server.cnf, would otherwise override it at the next restart.
OTHER=$(grep -rlE '^\s*innodb[_-]buffer[_-]pool[_-]size' /etc/mysql 2>/dev/null | grep -v "$CNF" | head -1)
if [ -n "$OTHER" ]; then
    if [ -f "$CNF" ]; then
        rm -f "$CNF"
        say "innodb_buffer_pool_size is set in $OTHER: removed $CNF, so that setting applies at the next MariaDB restart."
    else
        say "innodb_buffer_pool_size is already set in $OTHER: left as it is."
    fi
    exit 0
fi

MEM_MB=$(awk '/^MemTotal:/ {print int($2/1024)}' /proc/meminfo)
if [ -n "${SDS_INNODB_BUFFER_POOL_MB:-}" ]; then
    TARGET_MB="$SDS_INNODB_BUFFER_POOL_MB"
elif [ "$MEM_MB" -ge 4096 ]; then
    TARGET_MB=$(( MEM_MB * 2 / 5 ))
else
    TARGET_MB=$(( MEM_MB / 4 ))
fi
TARGET_MB=$(( TARGET_MB / 128 * 128 ))
[ "$TARGET_MB" -lt 128 ] && TARGET_MB=128
TARGET_BYTES=$(( TARGET_MB * 1024 * 1024 ))

cat > "$CNF" <<EOF
# Written by the SDS System (scripts/tune-mariadb.sh, run by update.sh).
# Buffer pool sized to 40% of this server's RAM (${MEM_MB} MB). To choose
# another size, set innodb_buffer_pool_size in your own file in this
# directory (this one is then left alone) and remove this one.
[mysqld]
innodb_buffer_pool_size = ${TARGET_MB}M
EOF
chmod 644 "$CNF"
say "Wrote $CNF: innodb_buffer_pool_size = ${TARGET_MB}M (server RAM ${MEM_MB} MB)."

# Live: root socket first, then the credentials update.sh passed.
run_sql() {
    $MYSQL_CMD -N -B -e "$1" 2>/dev/null && return 0
    [ -n "${MYSQL_AUTH:-}" ] && $MYSQL_CMD ${MYSQL_AUTH} -N -B -e "$1" 2>/dev/null && return 0
    return 1
}
CURRENT=$(run_sql "SELECT @@innodb_buffer_pool_size") || CURRENT=""
if [ -z "$CURRENT" ]; then
    say "Could not read the running value: it applies when MariaDB next restarts (sudo systemctl restart mariadb)."
    exit 0
fi
if [ "$CURRENT" -ge "$TARGET_BYTES" ]; then
    say "Running buffer pool is already $(( CURRENT / 1048576 )) MB."
    exit 0
fi
if run_sql "SET GLOBAL innodb_buffer_pool_size = ${TARGET_BYTES}" >/dev/null; then
    say "Buffer pool raised live from $(( CURRENT / 1048576 )) MB to ${TARGET_MB} MB (no restart). It fills as pages are used."
else
    say "Could not change it live (needs the MariaDB root account): it applies when MariaDB next restarts (sudo systemctl restart mariadb)."
fi
exit 0
