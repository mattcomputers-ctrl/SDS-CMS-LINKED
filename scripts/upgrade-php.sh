#!/bin/bash
# ============================================================
# Move the server's PHP to 8.4 (2026-12-14).
#
#   sudo bash scripts/upgrade-php.sh              check only: prints what it would do, changes nothing
#   sudo bash scripts/upgrade-php.sh --apply      install PHP 8.4 and switch Apache and the php command to it
#   sudo bash scripts/upgrade-php.sh --rollback   switch Apache and the php command back to the previous PHP
#
# Why: php.net ended PHP 8.1 on 31 Dec 2025, and the PHP libraries the app
# needs to get past their security advisories need PHP 8.2 or newer. PHP 8.4
# gets security fixes until 31 Dec 2028 (php.net). Owner decision: 8.4.
#
# What --apply does (Ubuntu 22.04 or 24.04 with Apache mod_php, as
# install-ubuntu.sh sets it up):
# 1. Adds the PHP packages repository of the Debian/Ubuntu PHP maintainer
#    (packages.sury.org/php, the successor of the frozen ppa:ondrej/php),
#    unless PHP 8.4 packages are already available. Ubuntu itself ships 8.1
#    (22.04) or 8.3 (24.04).
# 2. Installs php8.4 with the same extensions as the PHP it replaces: one
#    php8.4-X for every installed php8.1-X (including php8.4-sybase, the SQL
#    Server driver of the CMS sync), plus the ones the app needs.
# 3. Copies the php.ini settings that were changed by hand (upload limits,
#    memory_limit, ...) and any extra conf.d files to PHP 8.4.
# 4. Switches Apache to libapache2-mod-php8.4 and the php command (cron jobs,
#    bulk publish workers) to php8.4, then restarts Apache once.
# 5. Lets unattended-upgrades install PHP updates from that repository, as it
#    did for Ubuntu's own PHP (/etc/apt/apt.conf.d/51sds-php-updates).
# The old PHP stays installed, so --rollback is quick. --rollback also writes
# /etc/php/.sds-php-held, so update.sh keeps the old PHP without asking until
# --apply is run again.
#
# Apache restarts kill a bulk publish started from the website, so --apply
# and --rollback refuse while a bulk publish runs (--force overrides).
# ============================================================

set -u
TARGET="8.4"
MODE="check"
FORCE=0
for a in "$@"; do
    case "$a" in
        --apply) MODE="apply" ;;
        --rollback) MODE="rollback" ;;
        --force) FORCE=1 ;;
        --target=*) TARGET="${a#--target=}" ;;
        -h|--help) sed -n '2,30p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
        *) echo "Unknown option: $a (see --help)"; exit 2 ;;
    esac
done

say()  { echo "  $*"; }
ok()   { echo "  [OK] $*"; }
warn() { echo "  [!] $*"; }
die()  { echo "  [X] $*"; exit 1; }

[ "$(id -u)" -eq 0 ] || die "Run as root: sudo bash $0 $*"
INSTALL_DIR="$(cd "$(dirname "$0")/.." && pwd)"

# The extensions the app needs (CLI and Apache), by PHP module name.
REQUIRED_MODULES="pdo_mysql mbstring xml curl zip gd intl bcmath fileinfo pdo_dblib openssl"
# Packages that provide them, besides the ones mirrored from the old PHP.
REQUIRED_PKGS="cli common mysql mbstring xml curl zip gd intl bcmath sybase opcache readline"

. /etc/os-release 2>/dev/null || die "Cannot read /etc/os-release."
[ "${ID:-}" = "ubuntu" ] || die "This script supports Ubuntu only (found ${ID:-unknown})."
CODENAME="${VERSION_CODENAME:-}"
case "$CODENAME" in
    jammy|noble) ;;
    *) die "Ubuntu ${VERSION_ID:-?} ($CODENAME) is not supported here; the PHP repository covers 22.04 (jammy) and 24.04 (noble)." ;;
esac

CLI_VER=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || echo "")
APACHE_PHP=""
for m in /etc/apache2/mods-enabled/php*.load; do
    [ -e "$m" ] || continue
    APACHE_PHP=$(basename "$m" .load | sed 's/^php//')
done
if [ -z "$APACHE_PHP" ] && ls /etc/apache2/conf-enabled/php*-fpm.conf >/dev/null 2>&1; then
    die "Apache runs PHP through PHP-FPM, not mod_php. This script only handles mod_php (install-ubuntu.sh's setup)."
fi

bulk_running() {
    # The runner (cron/bulk-publish.php, started from the website or the
    # hourly sync) and its workers (scripts/publish-worker.php).
    pgrep -f 'bulk-publish\.php|publish-worker\.php' >/dev/null 2>&1
}

# A full stop and start: a graceful or in-process restart cannot swap one
# PHP module for another (systemctl restart is a full stop/start).
# Returns 0 when the configuration tests fine and Apache runs afterwards.
try_restart() {
    apache2ctl configtest >/dev/null 2>&1 || { apache2ctl configtest 2>&1 | sed 's/^/      /'; return 1; }
    if [ -d /run/systemd/system ]; then
        systemctl restart apache2 || return 1
    else
        apache2ctl -k stop >/dev/null 2>&1 || true
        for _ in 1 2 3 4 5 6 7 8 9 10; do pgrep -x apache2 >/dev/null || break; sleep 1; done
        apache2ctl -k start || return 1
    fi
    sleep 2
    pgrep -x apache2 >/dev/null
}

restart_apache() {
    try_restart || die "Apache did not restart; see above and /var/log/apache2/error.log."
    ok "Apache restarted."
}

APT_OPTS="-o DPkg::Lock::Timeout=300"

switch_cli() {
    local v="$1" alt
    for alt in php phar phar.phar php-config phpize phpdbg; do
        if [ -x "/usr/bin/${alt}${v}" ] && update-alternatives --list "$alt" >/dev/null 2>&1; then
            update-alternatives --set "$alt" "/usr/bin/${alt}${v}" >/dev/null 2>&1 && say "php command: $alt -> ${alt}${v}"
        fi
    done
}

echo ""
echo "PHP upgrade to $TARGET ($MODE)"
say "Ubuntu ${VERSION_ID:-?} ($CODENAME); php command: ${CLI_VER:-none}; Apache mod_php: ${APACHE_PHP:-none}"

# ---------------------------------------------------------------- rollback
if [ "$MODE" = "rollback" ]; then
    PREV=$(cat /etc/php/.sds-previous-php 2>/dev/null || echo "")
    [ -n "$PREV" ] || die "No previous PHP recorded (/etc/php/.sds-previous-php). Nothing to roll back to."
    [ -f "/usr/lib/apache2/modules/libphp${PREV}.so" ] && [ -x "/usr/bin/php${PREV}" ] && [ -f "/etc/apache2/mods-available/php${PREV}.load" ] \
        || die "PHP ${PREV} (libapache2-mod-php${PREV}, php${PREV}-cli) is no longer installed; nothing was changed."
    apache2ctl configtest >/dev/null 2>&1 || { apache2ctl configtest; die "Apache's configuration already fails its test (see above); nothing was changed."; }
    # The installed PHP libraries may need a newer PHP than $PREV (TCPDF 7 needs
    # 8.2): Composer's platform check would then stop every page.
    NEED_ID=$(grep -o 'PHP_VERSION_ID >= [0-9]*' "$INSTALL_DIR/vendor/composer/platform_check.php" 2>/dev/null | grep -o '[0-9]*$' | sort -n | tail -1)
    PREV_ID=$(( ${PREV%%.*} * 10000 + ${PREV#*.} * 100 ))
    if [ -n "$NEED_ID" ] && [ "$PREV_ID" -lt "$NEED_ID" ] && [ "$FORCE" -eq 0 ]; then
        die "The installed PHP libraries need PHP $((NEED_ID / 10000)).$(( (NEED_ID % 10000) / 100 ))+; switching to PHP $PREV would stop every page. Redeploy a release that runs on PHP $PREV first (or add --force). Nothing was changed."
    fi
    if bulk_running && [ "$FORCE" -eq 0 ]; then die "A bulk publish is running; restarting Apache would kill it. Run again when it finishes (or add --force)."; fi
    [ -n "$APACHE_PHP" ] && a2dismod -q "php${APACHE_PHP}" >/dev/null
    a2enmod -q "php${PREV}" >/dev/null
    switch_cli "$PREV"
    restart_apache
    echo "$PREV" > /etc/php/.sds-php-held
    ok "Rolled back to PHP $PREV (Apache and the php command). PHP $TARGET stays installed."
    say "update.sh keeps PHP $PREV without asking (/etc/php/.sds-php-held) as long as this release"
    say "runs on it, until you run: sudo bash $0 --apply"
    exit 0
fi

if [ "$CLI_VER" = "$TARGET" ] && [ "$APACHE_PHP" = "$TARGET" ]; then
    [ "$MODE" = "apply" ] && rm -f /etc/php/.sds-php-held
    ok "Already on PHP $TARGET (Apache and the php command). Nothing to do."
    exit 0
fi
SRC="${APACHE_PHP:-$CLI_VER}"
[ -n "$SRC" ] || say "No PHP installed yet: a fresh PHP $TARGET install (install-ubuntu.sh)."

if [ "$MODE" = "apply" ] && bulk_running && [ "$FORCE" -eq 0 ]; then
    die "A bulk publish is running; the upgrade restarts Apache, which would kill it. Run again when it finishes (or add --force)."
fi

# ---------------------------------------------------------------- 1. repository
need_repo=1
if apt-cache policy "php${TARGET}-cli" 2>/dev/null | grep -q 'Candidate: [0-9]'; then
    need_repo=0
fi
if [ "$need_repo" -eq 1 ]; then
    say "Step 1: add the PHP repository packages.sury.org/php (suite $CODENAME), which provides php${TARGET}."
else
    say "Step 1: php${TARGET} packages already available from: $(apt-cache policy "php${TARGET}-cli" | awk '/^ +[0-9]+ http/{print $2; exit}')"
fi
if [ "$MODE" = "apply" ] && [ "$need_repo" -eq 1 ]; then
    apt-get $APT_OPTS update -qq && apt-get $APT_OPTS install -y -qq ca-certificates curl >/dev/null || die "Could not install curl/ca-certificates."
    tmpdeb=$(mktemp /tmp/debsuryorg-archive-keyring.XXXXXX.deb)
    curl -fsSLo "$tmpdeb" https://packages.sury.org/debsuryorg-archive-keyring.deb || die "Could not download the repository key from packages.sury.org."
    dpkg -i "$tmpdeb" >/dev/null || die "Could not install the repository key."
    rm -f "$tmpdeb"
    cat > /etc/apt/sources.list.d/php.sources <<EOF
Types: deb
URIs: https://packages.sury.org/php/
Suites: $CODENAME
Components: main
Signed-By: /usr/share/keyrings/debsuryorg-archive-keyring.gpg
EOF
    apt-get $APT_OPTS update -qq || die "apt-get update failed after adding the PHP repository."
    apt-cache policy "php${TARGET}-cli" | grep -q 'Candidate: [0-9]' || die "php${TARGET}-cli is still not available after adding the repository."
    ok "PHP repository added (/etc/apt/sources.list.d/php.sources)."
fi

# ---------------------------------------------------------------- 2. packages
pkgs="libapache2-mod-php${TARGET}"
for p in $REQUIRED_PKGS; do pkgs="$pkgs php${TARGET}-$p"; done
mirrored=""
[ -n "$SRC" ] && for p in $(dpkg-query -W -f='${Package} ${db:Status-Abbrev}\n' "php${SRC}-*" 2>/dev/null | awk '$2 ~ /^ii/ {print $1}'); do
    ext="${p#php${SRC}-}"
    case " $pkgs " in *" php${TARGET}-${ext} "*) continue ;; esac
    mirrored="$mirrored php${TARGET}-${ext}"
done
missing=""
avail=""
for p in $pkgs $mirrored; do
    if [ "$need_repo" -eq 1 ] && [ "$MODE" = "check" ]; then
        avail="$avail $p"   # cannot check before the repository is added
    elif apt-cache policy "$p" 2>/dev/null | grep -q 'Candidate: [0-9]'; then
        avail="$avail $p"
    else
        missing="$missing $p"
    fi
done
say "Step 2: install:$avail"
[ -n "$mirrored" ] && say "        (mirrored from the installed php${SRC} packages:$mirrored)"
if [ -n "$missing" ]; then
    for p in $missing; do
        case " $(for r in $REQUIRED_PKGS; do printf ' php%s-%s' "$TARGET" "$r"; done) libapache2-mod-php${TARGET} " in
            *" $p "*) die "Required package $p is not available." ;;
        esac
    done
    warn "Not available for $TARGET, skipped:$missing"
fi
if [ "$MODE" = "apply" ]; then
    # Pin the php command to the current PHP first: php${TARGET}-cli registers
    # itself with a higher update-alternatives priority, which would move cron
    # and bulk publish to PHP $TARGET before anything is checked. --set puts
    # the group in manual mode, so the install cannot flip it.
    [ -n "$CLI_VER" ] && [ "$CLI_VER" != "$TARGET" ] && switch_cli "$CLI_VER" >/dev/null
    DEBIAN_FRONTEND=noninteractive apt-get $APT_OPTS install -y -qq -o Dpkg::Options::=--force-confold $avail >/dev/null \
        || die "Installing the PHP $TARGET packages failed (see above). Apache and the php command are unchanged."
    # The package enables its own Apache module; keep the old one until the switch.
    a2dismod -q "php${TARGET}" >/dev/null 2>&1 || true
    [ -n "$APACHE_PHP" ] && a2enmod -q "php${APACHE_PHP}" >/dev/null 2>&1 || true
    ok "PHP $TARGET packages installed."
fi

# ---------------------------------------------------------------- 3. settings
# Directives whose value differs from the packaged template (changed by hand,
# or by update.sh's upload limits) go into conf.d/99-sds-carried-over.ini of
# PHP $TARGET, which PHP reads after php.ini. php.ini itself is not edited.
CARRIED="99-sds-carried-over.ini"
port_ini() {  # $1 sapi (apache2|cli)
    [ -n "$SRC" ] || return 0
    local sapi="$1" old="/etc/php/${SRC}/$1/php.ini" tmpl changes
    tmpl="/usr/lib/php/${SRC}/php.ini-production"
    [ "$sapi" = "cli" ] && [ -f "/usr/lib/php/${SRC}/php.ini-production.cli" ] && tmpl="/usr/lib/php/${SRC}/php.ini-production.cli"
    [ -f "$old" ] || return 0
    [ -f "$tmpl" ] || { warn "$sapi: no packaged php.ini template for $SRC; php.ini settings not compared."; return 0; }
    changes=$(awk '
        function trim(s) { gsub(/^[ \t]+|[ \t]+$/, "", s); return s }
        function key(l) { return trim(substr(l, 1, index(l, "=") - 1)) }
        function val(l) { return trim(substr(l, index(l, "=") + 1)) }
        FNR == NR { if ($0 ~ /^[ \t]*[A-Za-z_.][A-Za-z0-9_.]*[ \t]*=/) t[key($0)] = val($0); next }
        $0 ~ /^[ \t]*[A-Za-z_.][A-Za-z0-9_.]*[ \t]*=/ { k = key($0); v = val($0); if (!(k in t) || t[k] != v) print k " = " v }
    ' "$tmpl" "$old")
    if [ -z "$changes" ]; then
        say "Step 3 ($sapi): php.ini has no settings changed by hand."
        return 0
    fi
    say "Step 3 ($sapi): settings changed by hand, carried over to PHP $TARGET (conf.d/$CARRIED):"
    printf '%s\n' "$changes" | sed 's/^/          /'
    [ "$MODE" = "apply" ] || return 0
    [ -d "/etc/php/${TARGET}/${sapi}/conf.d" ] || { warn "/etc/php/${TARGET}/${sapi}/conf.d not found; settings not carried over."; return 0; }
    { echo "; Carried over from /etc/php/${SRC}/${sapi}/php.ini by scripts/upgrade-php.sh on $(date -u '+%Y-%m-%d %H:%M UTC')."
      echo "; PHP reads this file after php.ini, so it overrides php.ini: change these settings here."
      printf '%s\n' "$changes"; } > "/etc/php/${TARGET}/${sapi}/conf.d/${CARRIED}"
}
port_ini apache2
port_ini cli
# Extra conf.d files written by hand (regular files, not the package links).
for sapi in apache2 cli; do
    [ -n "$SRC" ] || break
    for f in /etc/php/${SRC}/${sapi}/conf.d/*.ini; do
        [ -f "$f" ] && [ ! -L "$f" ] && [ "$(basename "$f")" != "$CARRIED" ] || continue
        say "Step 3 ($sapi): extra settings file $(basename "$f") copied to PHP $TARGET."
        [ "$MODE" = "apply" ] && [ -d "/etc/php/${TARGET}/${sapi}/conf.d" ] && cp -p "$f" "/etc/php/${TARGET}/${sapi}/conf.d/"
    done
done

# ---------------------------------------------------------------- 4. switch
say "Step 4: Apache mod_php ${APACHE_PHP:-none} -> ${TARGET}; php command ${CLI_VER:-none} -> ${TARGET}; restart Apache once."
if [ "$MODE" = "check" ]; then
    bulk_running && warn "A bulk publish is running now; --apply would refuse until it finishes."
    echo ""
    say "Nothing was changed. Run again with --apply to upgrade."
    exit 0
fi
# Every required module must load in the new CLI before anything is switched.
bad=""
for m in $REQUIRED_MODULES; do
    "/usr/bin/php${TARGET}" -m 2>/dev/null | grep -qix "$m" || bad="$bad $m"
done
[ -z "$bad" ] || die "PHP $TARGET is missing required modules:$bad. Nothing was switched (Apache and the php command still run PHP ${SRC:-none})."

# Checked again here: the install takes minutes, and a bulk publish started
# from the website meanwhile would be killed by the restart.
if bulk_running && [ "$FORCE" -eq 0 ]; then
    die "A bulk publish started during the install; nothing was switched. Run --apply again when it finishes (the packages are already installed)."
fi
apache2ctl configtest >/dev/null 2>&1 || { apache2ctl configtest; die "Apache's configuration already fails its test (see above); nothing was switched."; }

[ -n "$SRC" ] && [ "$SRC" != "$TARGET" ] && echo "$SRC" > /etc/php/.sds-previous-php
[ -n "$APACHE_PHP" ] && { a2dismod -q "php${APACHE_PHP}" >/dev/null || die "Could not disable mod_php ${APACHE_PHP}; nothing was switched."; }
if ! a2enmod -q "php${TARGET}" >/dev/null; then
    [ -n "$APACHE_PHP" ] && a2enmod -q "php${APACHE_PHP}" >/dev/null
    die "Could not enable mod_php ${TARGET}; mod_php ${APACHE_PHP:-none} is enabled again and nothing else was switched."
fi
switch_cli "$TARGET"
if ! try_restart; then
    # Put Apache and the php command back on the old PHP, so the site is up.
    warn "Apache did not come back on PHP $TARGET (see above and /var/log/apache2/error.log). Switching back to PHP ${SRC:-none}..."
    a2dismod -q "php${TARGET}" >/dev/null 2>&1 || true
    [ -n "$APACHE_PHP" ] && a2enmod -q "php${APACHE_PHP}" >/dev/null 2>&1
    [ -n "$CLI_VER" ] && [ "$CLI_VER" != "$TARGET" ] && switch_cli "$CLI_VER" >/dev/null
    if try_restart; then
        die "Switched back: Apache and the php command run PHP ${SRC} as before. PHP $TARGET stays installed; see /var/log/apache2/error.log for why it failed."
    fi
    die "Apache is NOT running. Check: sudo systemctl status apache2 and /var/log/apache2/error.log."
fi
ok "Apache restarted."
rm -f /etc/php/.sds-php-held

# PHP updates now come from packages.sury.org, which unattended-upgrades does
# not install by default (it did install Ubuntu's own PHP security updates).
if [ -d /etc/apt/apt.conf.d ] && [ -f /etc/apt/sources.list.d/php.sources ]; then
    cat > /etc/apt/apt.conf.d/51sds-php-updates <<'UUEOF'
// Written by the SDS System's scripts/upgrade-php.sh: install PHP updates from
// packages.sury.org automatically, as Ubuntu's own PHP security updates were.
// mod_php runs the new version after Apache's next restart.
Unattended-Upgrade::Origins-Pattern {
        "origin=deb.sury.org";
};
UUEOF
    ok "Automatic PHP updates: /etc/apt/apt.conf.d/51sds-php-updates (origin deb.sury.org)."
fi

# ---------------------------------------------------------------- verify
NOW=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null)
[ "$NOW" = "$TARGET" ] && ok "php command: PHP $(php -r 'echo PHP_VERSION;')" || warn "php command still reports $NOW."
[ -e "/etc/apache2/mods-enabled/php${TARGET}.load" ] && ok "Apache: mod_php ${TARGET} enabled." || warn "Apache mod_php ${TARGET} is not enabled."
echo ""
if [ -n "$SRC" ] && [ "$SRC" != "$TARGET" ]; then
    ok "PHP $TARGET is live. PHP $SRC stays installed: sudo bash $0 --rollback switches back."
else
    ok "PHP $TARGET is live."
fi
say "Next: run the update (sudo bash $INSTALL_DIR/update.sh) so the PHP libraries for $TARGET are installed."
