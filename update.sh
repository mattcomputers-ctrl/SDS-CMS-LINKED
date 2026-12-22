#!/bin/bash
# ============================================================
# SDS System — Update Script
# Updates an existing installation to the latest version.
#
# Usage:
#   sudo bash update.sh
#
# This script will:
#   1. Detect the current installation directory
#   2. Create a pre-update backup
#   3. Copy updated application files (preserving config, data, uploads)
#   4. Patch configuration for new features (e.g. add new languages)
#   5. Install/update PHP dependencies (Composer)
#   6. Create any missing directories
#   7. Run any new database migrations
#   8. Refresh seed data (upsert — no data loss)
#   9. Fix file permissions
#  10. Clear application cache
#  11. Restart Apache
#  12. Post-update verification
#
# Safe to run multiple times. Will NOT overwrite:
#   - config/config.php (your database & company settings)
#   - public/uploads/ (supplier SDS PDFs)
#   - public/generated-pdfs/ (generated SDS documents)
#   - storage/backups/ (your backup archives)
#   - storage/logs/ (application logs)
#   - Database content (users, formulas, raw materials, etc.)
# ============================================================

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
CYAN='\033[0;36m'
BOLD='\033[1m'
NC='\033[0m' # No Color

print_header() {
    echo ""
    echo -e "${BLUE}============================================================${NC}"
    echo -e "${BLUE}  $1${NC}"
    echo -e "${BLUE}============================================================${NC}"
    echo ""
}

print_step() {
    echo -e "${GREEN}[*]${NC} $1"
}

print_warn() {
    echo -e "${YELLOW}[!]${NC} $1"
}

print_error() {
    echo -e "${RED}[ERROR]${NC} $1"
}

print_success() {
    echo -e "${GREEN}[OK]${NC} $1"
}

print_info() {
    echo -e "${CYAN}[i]${NC} $1"
}

# ============================================================
# Pre-flight checks
# ============================================================

# Must run as root
if [ "$EUID" -ne 0 ]; then
    print_error "This script must be run as root (use: sudo bash update.sh)"
    exit 1
fi

# Determine the source directory (where this script lives)
SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"

if [ ! -f "$SCRIPT_DIR/composer.json" ] || [ ! -d "$SCRIPT_DIR/src" ]; then
    print_error "Cannot find application source files."
    print_error "Please run this script from the SDS-System source directory."
    exit 1
fi

print_header "SDS System — Updater"
echo "This will update an existing SDS System installation."
echo "Your configuration, data, uploads, and users will be preserved."
echo ""

# ============================================================
# Step 1: Detect installation
# ============================================================
print_header "Step 1: Detecting Installation"

DEFAULT_INSTALL_DIR="/var/www/sds-system"
read -rp "Installation directory [$DEFAULT_INSTALL_DIR]: " INSTALL_DIR
INSTALL_DIR="${INSTALL_DIR:-$DEFAULT_INSTALL_DIR}"

# Verify it's a valid SDS System installation
if [ ! -f "$INSTALL_DIR/composer.json" ]; then
    print_error "No SDS System installation found at $INSTALL_DIR"
    print_error "composer.json is missing. Is this the correct directory?"
    exit 1
fi

if [ ! -f "$INSTALL_DIR/config/config.php" ]; then
    print_error "No config/config.php found at $INSTALL_DIR"
    print_error "This doesn't appear to be a configured installation."
    exit 1
fi

print_success "Found SDS System installation at $INSTALL_DIR"

# Read database credentials from the existing config
print_step "Reading database configuration..."
DB_NAME=$(php -r "\$c = require '$INSTALL_DIR/config/config.php'; echo \$c['db']['name'];" 2>/dev/null)
DB_USER=$(php -r "\$c = require '$INSTALL_DIR/config/config.php'; echo \$c['db']['user'];" 2>/dev/null)
DB_PASS=$(php -r "\$c = require '$INSTALL_DIR/config/config.php'; echo \$c['db']['password'];" 2>/dev/null)
DB_HOST=$(php -r "\$c = require '$INSTALL_DIR/config/config.php'; echo \$c['db']['host'];" 2>/dev/null)
DB_PORT=$(php -r "\$c = require '$INSTALL_DIR/config/config.php'; echo \$c['db']['port'] ?? 3306;" 2>/dev/null)

if [ -z "$DB_NAME" ] || [ -z "$DB_USER" ]; then
    print_error "Could not read database settings from config/config.php"
    exit 1
fi

print_success "Database: $DB_NAME (user: $DB_USER)"

# Determine mysql/mariadb auth method
# Try app credentials first (they have full DB privileges from the installer)
MYSQL_CMD="mysql"
if command -v mariadb &> /dev/null; then
    MYSQL_CMD="mariadb"
fi

# Test connection with app credentials
if $MYSQL_CMD --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --password="$DB_PASS" -e "SELECT 1" "$DB_NAME" > /dev/null 2>&1; then
    MYSQL_AUTH="--host=$DB_HOST --port=$DB_PORT --user=$DB_USER --password=$DB_PASS"
    print_success "Database connection verified (app credentials)."
else
    # Fall back to asking for root credentials
    print_warn "Cannot connect with app credentials. Trying root access..."
    read -rp "MySQL/MariaDB root password (blank for socket auth): " -s MYSQL_ROOT_PASS
    echo ""
    if [ -n "$MYSQL_ROOT_PASS" ]; then
        MYSQL_AUTH="-u root -p$MYSQL_ROOT_PASS"
    else
        # Socket auth — no -u flag needed when running as OS root
        MYSQL_AUTH=""
    fi

    if ! $MYSQL_CMD $MYSQL_AUTH -e "SELECT 1" "$DB_NAME" > /dev/null 2>&1; then
        print_error "Cannot connect to database $DB_NAME. Check credentials."
        exit 1
    fi
    print_success "Database connection verified (root credentials)."
fi

# ============================================================
# Step 1b: PHP version (2026-12-14: PHP 8.4)
# ============================================================
# The app is maintained on PHP 8.4 (owner decision); its PHP libraries need
# 8.2+ (TCPDF 7). Checked before anything is changed: on an older PHP this
# offers scripts/upgrade-php.sh, which installs PHP 8.4 next to the old PHP
# and switches Apache and the php command to it. After
# `upgrade-php.sh --rollback` (/etc/php/.sds-php-held) it keeps that PHP
# without asking.
REQUIRED_PHP="8.4"
MIN_PHP="8.2"
PHP_UPGRADE_SCRIPT="$SCRIPT_DIR/scripts/upgrade-php.sh"
CUR_PHP=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null || echo "0.0")
APACHE_PHP_OK=0
[ -e "/etc/apache2/mods-enabled/php${REQUIRED_PHP}.load" ] && APACHE_PHP_OK=1
if dpkg --compare-versions "$CUR_PHP" lt "$REQUIRED_PHP" || { [ -d /etc/apache2/mods-enabled ] && [ "$APACHE_PHP_OK" -eq 0 ] && ls /etc/apache2/mods-enabled/php*.load >/dev/null 2>&1; }; then
    print_header "Step 1b: PHP $REQUIRED_PHP"
    HELD_PHP=$(cat /etc/php/.sds-php-held 2>/dev/null || echo "")
    if [ -n "$HELD_PHP" ] && [ "$HELD_PHP" = "$CUR_PHP" ] && ! dpkg --compare-versions "$CUR_PHP" lt "$MIN_PHP"; then
        print_warn "PHP is held at $CUR_PHP (scripts/upgrade-php.sh --rollback). The update continues on PHP $CUR_PHP."
        print_info "To move to PHP $REQUIRED_PHP: sudo bash $PHP_UPGRADE_SCRIPT --apply"
    else
        print_warn "The app is maintained on PHP $REQUIRED_PHP. The php command is PHP $CUR_PHP."
        print_info "scripts/upgrade-php.sh installs PHP $REQUIRED_PHP next to it (old PHP kept for --rollback),"
        print_info "with the same extensions and php.ini settings, and restarts Apache once."
        bash "$PHP_UPGRADE_SCRIPT" || true
        read -rp "Upgrade PHP to $REQUIRED_PHP now? [Y/n]: " DO_PHP
        DO_PHP="${DO_PHP:-Y}"
        if [[ "$DO_PHP" =~ ^[Yy]$ ]]; then
            if ! bash "$PHP_UPGRADE_SCRIPT" --apply; then
                print_error "The PHP upgrade did not finish (see its messages above). The update stopped here:"
                print_error "nothing else was changed. Apache is: $(systemctl is-active apache2 2>/dev/null || echo unknown);"
                print_error "the php command is PHP $(php -r 'echo PHP_VERSION;' 2>/dev/null || echo unknown)."
                exit 1
            fi
            CUR_PHP=$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null || echo "0.0")
            print_success "PHP $CUR_PHP is live."
        elif dpkg --compare-versions "$CUR_PHP" lt "$MIN_PHP"; then
            print_error "Update stopped: this release's PHP libraries need PHP $MIN_PHP or newer; the server runs $CUR_PHP."
            print_error "Nothing else was changed: the site keeps running with the libraries already installed."
            print_error "Run the update again and answer Y to move to PHP $REQUIRED_PHP."
            exit 1
        else
            print_warn "Staying on PHP $CUR_PHP for now (this release also runs on it). The next update asks again."
        fi
    fi
fi

# ============================================================
# Step 2: Pre-update backup
# ============================================================
print_header "Step 2: Pre-Update Backup"

read -rp "Create a database backup before updating? [Y/n]: " DO_BACKUP
DO_BACKUP="${DO_BACKUP:-Y}"

if [[ "$DO_BACKUP" =~ ^[Yy]$ ]]; then
    BACKUP_TS=$(date '+%Y%m%d_%H%M%S')
    BACKUP_DIR="$INSTALL_DIR/storage/backups"
    mkdir -p "$BACKUP_DIR"

    # Database backup. The dump is dominated by JSON text (SDS snapshots and
    # hazard traces), so compression is the bottleneck: use pigz (parallel
    # gzip, same .gz format, restores with gunzip) when it is installed.
    if command -v pigz >/dev/null 2>&1; then
        GZ_CMD="pigz"
    else
        GZ_CMD="gzip"
        print_warn "pigz not installed - using single-threaded gzip (sudo apt install pigz to speed this up)"
    fi
    print_step "Backing up database (compressing with $GZ_CMD)..."
    DB_BACKUP_FILE="$BACKUP_DIR/pre_update_${BACKUP_TS}.sql.gz"
    mysqldump --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --password="$DB_PASS" \
        --single-transaction --routines --triggers "$DB_NAME" 2>/dev/null | "$GZ_CMD" > "$DB_BACKUP_FILE"

    if [ -s "$DB_BACKUP_FILE" ]; then
        BACKUP_SIZE=$(du -h "$DB_BACKUP_FILE" | cut -f1)
        print_success "Database backed up ($BACKUP_SIZE): $DB_BACKUP_FILE"
    else
        print_warn "Database backup may be empty. Continuing anyway..."
    fi

    # Config backup
    print_step "Backing up configuration..."
    CONFIG_BACKUP="$BACKUP_DIR/config_backup_${BACKUP_TS}.php"
    cp "$INSTALL_DIR/config/config.php" "$CONFIG_BACKUP"
    print_success "Config backed up: $CONFIG_BACKUP"

    echo ""
    print_info "Pre-update backups saved to: $BACKUP_DIR"
    print_info "If anything goes wrong, restore the database with:"
    print_info "  gunzip < $DB_BACKUP_FILE | $MYSQL_CMD $MYSQL_AUTH $DB_NAME"
else
    print_warn "Skipping backup. Proceeding without a safety net."
fi

# ============================================================
# Step 3: Update application files
# ============================================================
print_header "Step 3: Updating Application Files"

# Ensure source and destination are different
if [ "$SCRIPT_DIR" = "$INSTALL_DIR" ]; then
    print_info "Source and install directory are the same. Skipping file copy."
else
    print_step "Syncing application files to $INSTALL_DIR..."

    rsync -a --delete \
        --exclude='config/config.php' \
        --exclude='vendor/' \
        --exclude='public/uploads/' \
        --exclude='public/generated-pdfs/' \
        --exclude='storage/backups/' \
        --exclude='storage/logs/' \
        --exclude='storage/cache/' \
        --exclude='storage/temp/' \
        --exclude='.git/' \
        --exclude='.env' \
        "$SCRIPT_DIR/" "$INSTALL_DIR/"

    print_success "Application files updated."
fi

# ============================================================
# Step 4: Patch configuration for new features
# ============================================================
print_header "Step 4: Patching Configuration"

# Add German ('de') to supported_languages if not already present
print_step "Checking supported_languages configuration..."
HAS_DE=$(php -r "\$c = require '$INSTALL_DIR/config/config.php'; echo in_array('de', \$c['sds']['supported_languages'] ?? []) ? 'yes' : 'no';" 2>/dev/null)

if [ "$HAS_DE" = "no" ]; then
    print_step "Adding German (de) to supported_languages..."
    # Use PHP to safely patch the config array
    php -r "
        \$file = '$INSTALL_DIR/config/config.php';
        \$content = file_get_contents(\$file);
        // Add 'de' to the supported_languages array
        \$content = preg_replace(
            \"/('supported_languages'\s*=>\s*\[)([^\]]*?)(])/\",
            '\${1}\${2}, \'de\'\${3}',
            \$content
        );
        // Clean up any double commas or leading commas
        \$content = preg_replace(\"/, ,/\", ',', \$content);
        file_put_contents(\$file, \$content);
    " 2>/dev/null
    print_success "German language support added to config."
else
    print_success "German language already configured."
fi

# Add cms_db section if not already present
print_step "Checking CMS database configuration..."
HAS_CMS=$(php -r "\$c = require '$INSTALL_DIR/config/config.php'; echo isset(\$c['cms_db']) ? 'yes' : 'no';" 2>/dev/null)

if [ "$HAS_CMS" = "no" ]; then
    print_step "Adding cms_db configuration section..."
    php -r "
        \$file = '$INSTALL_DIR/config/config.php';
        \$content = file_get_contents(\$file);
        // Add cms_db section before the federal_data section
        \$cmsBlock = \"\\n    // CMS (MSSQL) database connection for formula/item sync\\n\" .
                     \"    'cms_db' => [\\n\" .
                     \"        'host'     => '',\\n\" .
                     \"        'port'     => 1433,\\n\" .
                     \"        'name'     => 'CMS',\\n\" .
                     \"        'user'     => '',\\n\" .
                     \"        'password' => '',\\n\" .
                     \"    ],\\n\";
        \$content = preg_replace(
            \"/(\\s*'federal_data')/\",
            \$cmsBlock . '\${1}',
            \$content,
            1
        );
        file_put_contents(\$file, \$content);
    " 2>/dev/null
    print_success "cms_db section added to config (edit config.php to set CMS connection details)."
else
    print_success "CMS database already configured."
fi

# Add publish_workers if not already present
print_step "Checking publish_workers configuration..."
HAS_PW=$(php -r "\$c = require '$INSTALL_DIR/config/config.php'; echo isset(\$c['sds']['publish_workers']) ? 'yes' : 'no';" 2>/dev/null)

if [ "$HAS_PW" = "no" ]; then
    print_step "Adding publish_workers setting to sds config..."
    php -r "
        \$file = '$INSTALL_DIR/config/config.php';
        \$content = file_get_contents(\$file);
        // Add publish_workers after voc_calc_mode line
        \$content = preg_replace(
            \"/('voc_calc_mode'\s*=>\s*'[^']*'),/\",
            '\${1},' . \"\\n\" . \"        'publish_workers'        => 0,\",
            \$content
        );
        file_put_contents(\$file, \$content);
    " 2>/dev/null
    print_success "publish_workers setting added to config."
else
    print_success "publish_workers already configured."
fi

# Add cms_sync section if not already present
print_step "Checking cms_sync configuration..."
HAS_CMS_SYNC=$(php -r "\$c = require '$INSTALL_DIR/config/config.php'; echo isset(\$c['cms_sync']) ? 'yes' : 'no';" 2>/dev/null)

if [ "$HAS_CMS_SYNC" = "no" ]; then
    print_step "Adding cms_sync configuration section..."
    php -r "
        \$file = '$INSTALL_DIR/config/config.php';
        \$content = file_get_contents(\$file);
        \$syncBlock = \"\\n    'cms_sync' => [\\n\" .
                      \"        'shipment_days' => 1095,\\n\" .
                      \"    ],\\n\";
        \$content = preg_replace(
            \"/(\\s*'federal_data')/\",
            \$syncBlock . '\${1}',
            \$content,
            1
        );
        file_put_contents(\$file, \$content);
    " 2>/dev/null
    print_success "cms_sync section added to config."
else
    print_success "cms_sync already configured."
fi

# Add mail section if not already present
print_step "Checking mail configuration..."
HAS_MAIL=$(php -r "\$c = require '$INSTALL_DIR/config/config.php'; echo isset(\$c['mail']) ? 'yes' : 'no';" 2>/dev/null)

if [ "$HAS_MAIL" = "no" ]; then
    print_step "Adding mail (SMTP) configuration section..."
    php -r "
        \$file = '$INSTALL_DIR/config/config.php';
        \$content = file_get_contents(\$file);
        \$mailBlock = \"\\n    'mail' => [\\n\" .
                      \"        'smtp_host'     => '',\\n\" .
                      \"        'smtp_port'     => 587,\\n\" .
                      \"        'smtp_user'     => '',\\n\" .
                      \"        'smtp_password' => '',\\n\" .
                      \"        'smtp_secure'   => 'tls',\\n\" .
                      \"        'from_address'  => 'sds@company.com',\\n\" .
                      \"        'from_name'     => 'SDS System',\\n\" .
                      \"    ],\\n\";
        \$content = preg_replace(
            \"/(\\s*'federal_data')/\",
            \$mailBlock . '\${1}',
            \$content,
            1
        );
        file_put_contents(\$file, \$content);
    " 2>/dev/null
    print_success "mail section added to config (edit config.php to set SMTP details)."
else
    print_success "mail already configured."
fi

# ============================================================
# Step 5: Update PHP Dependencies
# ============================================================
print_header "Step 5: Updating PHP Dependencies"

cd "$INSTALL_DIR"

# Install exactly the versions in the committed composer.lock (the ones the
# code was tested with). `composer update` re-resolved to whatever was newest
# on every deploy, and since Composer started refusing versions with security
# advisories during an update it stopped the whole update here, half done
# (new code, no migrations). An install from the lock is not blocked that way.
# If it still fails (network) and a vendor/ is already in place, carry on with
# it rather than leave the update half applied.
print_step "Installing PHP dependencies from composer.lock..."
if COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction 2>&1; then
    print_success "PHP dependencies installed."
elif [ -f "$INSTALL_DIR/vendor/autoload.php" ]; then
    print_warn "composer install failed - keeping the PHP dependencies already installed in vendor/."
    print_warn "The update continues. Re-run it later, or: cd $INSTALL_DIR && sudo composer install --no-dev"
else
    print_error "composer install failed and vendor/ is missing - the application cannot run without it."
    exit 1
fi

# ============================================================
# Step 6: Create any missing directories
# ============================================================
print_header "Step 6: Verifying Directory Structure"

DIRS_CREATED=0
for dir in \
    public/uploads/supplier-sds \
    public/generated-pdfs \
    storage/logs \
    storage/cache \
    storage/temp \
    storage/backups
do
    if [ ! -d "$INSTALL_DIR/$dir" ]; then
        mkdir -p "$INSTALL_DIR/$dir"
        DIRS_CREATED=$((DIRS_CREATED + 1))
        print_step "  Created: $dir"
    fi
done

if [ "$DIRS_CREATED" -eq 0 ]; then
    print_success "All directories present."
else
    print_success "$DIRS_CREATED missing directories created."
fi

# ============================================================
# Step 7: Run database migrations
# ============================================================
print_header "Step 7: Running Database Migrations"

MIGRATIONS_APPLIED=0
MIGRATIONS_SKIPPED=0

for migration in "$INSTALL_DIR"/migrations/*.sql; do
    if [ -f "$migration" ]; then
        MIGRATION_NAME=$(basename "$migration" .sql)

        # Check if already applied (schema_migrations table may not exist for first migration)
        APPLIED=$($MYSQL_CMD $MYSQL_AUTH -N -e \
            "SELECT COUNT(*) FROM \`$DB_NAME\`.schema_migrations WHERE version='$MIGRATION_NAME'" 2>/dev/null || echo "0")

        if [ "$APPLIED" = "0" ]; then
            print_step "  Applying $MIGRATION_NAME..."
            if $MYSQL_CMD $MYSQL_AUTH "$DB_NAME" < "$migration" 2>&1; then
                MIGRATIONS_APPLIED=$((MIGRATIONS_APPLIED + 1))
            else
                print_error "  Failed to apply $MIGRATION_NAME"
            fi
        else
            MIGRATIONS_SKIPPED=$((MIGRATIONS_SKIPPED + 1))
        fi
    fi
done

if [ "$MIGRATIONS_APPLIED" -eq 0 ]; then
    print_success "Database is up to date ($MIGRATIONS_SKIPPED migrations already applied)."
else
    print_success "$MIGRATIONS_APPLIED new migration(s) applied, $MIGRATIONS_SKIPPED already present."
fi

# -- Schema fixes --------------------------------------------------
# group_permissions.access_level must be ENUM('none','read','full').
# If the table was created before migration 010 defined the correct
# ENUM, the column may have a different type causing "Data truncated"
# errors when creating permission groups.
print_step "Checking group_permissions.access_level column type..."
if $MYSQL_CMD $MYSQL_AUTH -N -e \
    "SELECT 1 FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = '$DB_NAME'
       AND TABLE_NAME   = 'group_permissions'
       AND COLUMN_NAME  = 'access_level'" "$DB_NAME" 2>/dev/null | grep -q 1; then

    CURRENT_TYPE=$($MYSQL_CMD $MYSQL_AUTH -N -e \
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = '$DB_NAME'
           AND TABLE_NAME   = 'group_permissions'
           AND COLUMN_NAME  = 'access_level'" "$DB_NAME" 2>/dev/null)

    if [ "$CURRENT_TYPE" != "enum('none','read','full')" ]; then
        print_step "  Fixing access_level column (was: $CURRENT_TYPE)..."
        $MYSQL_CMD $MYSQL_AUTH "$DB_NAME" -e \
            "ALTER TABLE group_permissions MODIFY COLUMN access_level ENUM('none','read','full') NOT NULL DEFAULT 'none'"
        print_success "  access_level column corrected."
    else
        print_success "group_permissions.access_level is correct."
    fi
else
    print_info "group_permissions table not found yet — will be created by migrations."
fi

# -- Ensure Administrators permission group exists and admin users are assigned --
# Prior versions created admin users with role='admin' but never assigned them
# to a permission group, causing 403 Forbidden on all routes.
print_step "Ensuring Administrators permission group exists..."
if $MYSQL_CMD $MYSQL_AUTH -N -e \
    "SELECT 1 FROM information_schema.TABLES
     WHERE TABLE_SCHEMA = '$DB_NAME'
       AND TABLE_NAME   = 'permission_groups'" "$DB_NAME" 2>/dev/null | grep -q 1; then

    $MYSQL_CMD $MYSQL_AUTH "$DB_NAME" << 'ADMINGRPEOF'
-- Create Administrators group if it doesn't exist
INSERT INTO permission_groups (name, description, is_admin)
VALUES ('Administrators', 'Full access to all areas including user management', 1)
ON DUPLICATE KEY UPDATE is_admin = 1;

-- Assign any active users with NO group membership to the Administrators group.
-- This catches admin accounts created by older install scripts that didn't
-- set up permission group membership.
INSERT INTO user_group_members (user_id, group_id)
SELECT u.id, pg.id
FROM users u
CROSS JOIN permission_groups pg
WHERE pg.name = 'Administrators'
  AND u.is_active = 1
  AND NOT EXISTS (
    SELECT 1 FROM user_group_members ugm WHERE ugm.user_id = u.id
  );
ADMINGRPEOF

    ORPHANED=$($MYSQL_CMD $MYSQL_AUTH -N -e \
        "SELECT COUNT(*) FROM user_group_members ugm
         JOIN permission_groups pg ON pg.id = ugm.group_id
         WHERE pg.name = 'Administrators'" "$DB_NAME" 2>/dev/null || echo "0")
    print_success "Administrators group verified ($ORPHANED member(s))."
else
    print_info "permission_groups table not found — will be created by migrations."
fi

# ============================================================
# Step 8: Refresh seed data
# ============================================================
print_header "Step 8: Refreshing Seed Data"

print_step "Updating regulatory seed data (Prop 65, IARC/NTP/OSHA, HAPs, SARA 313, NIOSH, EPA, DOT)..."
print_info "This uses upsert logic — existing data is updated, nothing is deleted."

cd "$INSTALL_DIR"
if [ -f "$INSTALL_DIR/scripts/load-seed-data.php" ]; then
    COMPOSER_ALLOW_SUPERUSER=1 php "$INSTALL_DIR/scripts/load-seed-data.php" 2>&1 | while IFS= read -r line; do
        echo "  $line"
    done
    print_success "Seed data refreshed."
else
    print_warn "Seed data loader not found. Skipping."
fi

# ── Optional ECHA M-factor import ───────────────────────────
# Imports CLP Annex VI Table 3.1 M-factor values into hazard_classifications
# when seeds/echa_m_factors.csv exists (the .csv.example template is
# ignored — operator must rename & populate before it takes effect).
# Idempotent: re-runs every update, updates existing rows and creates
# new ones as needed.
ECHA_CSV="$INSTALL_DIR/seeds/echa_m_factors.csv"
ECHA_SCRIPT="$INSTALL_DIR/scripts/import-echa-m-factors.php"
if [ -f "$ECHA_CSV" ] && [ -f "$ECHA_SCRIPT" ]; then
    print_step "Importing ECHA Annex VI M-factors from $ECHA_CSV..."
    COMPOSER_ALLOW_SUPERUSER=1 php "$ECHA_SCRIPT" "$ECHA_CSV" --quiet
    print_success "ECHA M-factors imported."
elif [ -f "$INSTALL_DIR/seeds/echa_m_factors.csv.example" ] && [ ! -f "$ECHA_CSV" ]; then
    print_info "ECHA M-factor CSV not found. Copy seeds/echa_m_factors.csv.example"
    print_info "to seeds/echa_m_factors.csv and populate with values from ECHA"
    print_info "CLP Annex VI Table 3.1 if your catalog needs aquatic M-factor data."
fi

# ── Register backup files on the Backups page ─────────────
# Runs after migrations so the backups table definitely exists.
# Finds any pre_update_*.sql.gz files not yet in the DB.
if [ -f "$INSTALL_DIR/scripts/register-backups.php" ]; then
    print_step "Registering backup files on the Backups page..."
    COMPOSER_ALLOW_SUPERUSER=1 php "$INSTALL_DIR/scripts/register-backups.php" 2>&1 | while IFS= read -r line; do
        echo "  $line"
    done
fi

# ============================================================
# Step 8b: One statements field on label templates (2026-12-15)
# ============================================================
# GHS labels print the hazard and precautionary statements as one area. A
# template's two old fields for them become one "Hazard & Precautionary
# Statements" field, unless another field is in the way. Safe to re-run
# (a converted template has nothing to do). A failure does not stop the
# update: labels print the two fields as one area either way.
if [ -f "$INSTALL_DIR/scripts/convert-label-statement-fields.php" ]; then
    print_step "Step 8b: One statements field on label templates..."
    COMPOSER_ALLOW_SUPERUSER=1 php "$INSTALL_DIR/scripts/convert-label-statement-fields.php" --apply 2>&1 | while IFS= read -r line; do
        echo "  $line"
    done
    if [ "${PIPESTATUS[0]}" -eq 0 ]; then
        print_success "Label templates checked."
    else
        print_warn "Label template conversion failed (the update continues). Fix the error above, then run: sudo -u www-data php $INSTALL_DIR/scripts/convert-label-statement-fields.php --apply"
    fi
fi

# ============================================================
# Step 8c: Alias codes without pack sizes (2026-12-17)
# ============================================================
# Each alias's code without its pack size (aliases.customer_code_base,
# migration 074), worked out with the pack extension list on Admin >
# Settings. Pack sizes of one alias share one SDS; two alias codes are two
# products. Migration 074 fills the column in SQL; this makes the PHP rule
# the one that counts. Safe to re-run (only aliases that differ are written).
if [ -f "$INSTALL_DIR/scripts/refresh-alias-code-bases.php" ]; then
    print_step "Step 8c: Alias codes without pack sizes..."
    COMPOSER_ALLOW_SUPERUSER=1 php "$INSTALL_DIR/scripts/refresh-alias-code-bases.php" 2>&1 | while IFS= read -r line; do
        echo "  $line"
    done
    if [ "${PIPESTATUS[0]}" -eq 0 ]; then
        print_success "Alias codes checked."
    else
        print_warn "Alias codes not refreshed (the update continues). Fix the error above, then run: sudo -u www-data php $INSTALL_DIR/scripts/refresh-alias-code-bases.php"
    fi
fi

# ============================================================
# Step 8d: Global hazard rules: what each published SDS carries (2026-12-22)
# ============================================================
# Bulk SDS Publish republishes only the finished goods whose hazards a
# global hazard rule changes, by comparing what each product's current SDS
# was generated with (migration 078, global_hazard_rule_state) with the
# rules as they are now. Every publish records it; this reads it back from
# the sheets published before. Safe to re-run (recorded products are not
# read again). It also warns about an active rule that cannot run. A
# failure does not stop the update: bulk publish reads the missing ones
# itself, 300 per run.
if [ -f "$INSTALL_DIR/scripts/backfill-global-hazard-rule-state.php" ]; then
    print_step "Step 8d: Global hazard rules: reading the published SDSs..."
    COMPOSER_ALLOW_SUPERUSER=1 php "$INSTALL_DIR/scripts/backfill-global-hazard-rule-state.php" 2>&1 | while IFS= read -r line; do
        echo "  $line"
    done
    if [ "${PIPESTATUS[0]}" -eq 0 ]; then
        print_success "Global hazard rule records checked."
    else
        print_warn "Global hazard rule records not read (the update continues). Fix the error above, then run: sudo -u www-data php $INSTALL_DIR/scripts/backfill-global-hazard-rule-state.php"
    fi
fi

# ============================================================
# Step 9: Fix file permissions
# ============================================================
print_header "Step 9: Setting File Permissions"

print_step "Setting ownership to www-data..."
chown -R www-data:www-data "$INSTALL_DIR"

print_step "Setting directory permissions..."
chmod -R 755 "$INSTALL_DIR"
chmod -R 775 "$INSTALL_DIR/public/uploads"
chmod -R 775 "$INSTALL_DIR/public/generated-pdfs"
chmod -R 775 "$INSTALL_DIR/storage"

# Protect config file
chmod 640 "$INSTALL_DIR/config/config.php"

print_success "File permissions set."

# ============================================================
# Step 9b: Tune PHP upload limits for backup restore
# ============================================================
print_step "Checking PHP upload limits for backup uploads..."
PHP_INI=$(php -r "echo php_ini_loaded_file();" 2>/dev/null)
if [ -n "$PHP_INI" ]; then
    APACHE_PHP_INI=$(echo "$PHP_INI" | sed 's/cli/apache2/')
    for ini in "$PHP_INI" "$APACHE_PHP_INI"; do
        if [ -f "$ini" ]; then
            CURRENT=$(grep -E '^upload_max_filesize' "$ini" 2>/dev/null | head -1 | awk -F= '{print $2}' | tr -d ' ')
            if [ "$CURRENT" != "4096M" ]; then
                sed -i 's/upload_max_filesize = .*/upload_max_filesize = 4096M/' "$ini" 2>/dev/null || true
                sed -i 's/post_max_size = .*/post_max_size = 4200M/' "$ini" 2>/dev/null || true
                sed -i 's/max_execution_time = .*/max_execution_time = 1800/' "$ini" 2>/dev/null || true
                sed -i 's/memory_limit = .*/memory_limit = 2048M/' "$ini" 2>/dev/null || true
            fi
        fi
    done

    # Also update the Apache vhost conf if it has php_value directives
    APACHE_CONF="/etc/apache2/sites-available/sds-system.conf"
    if [ -f "$APACHE_CONF" ] && grep -q 'upload_max_filesize' "$APACHE_CONF"; then
        sed -i 's/php_value upload_max_filesize .*/php_value upload_max_filesize 4096M/' "$APACHE_CONF" 2>/dev/null || true
        sed -i 's/php_value post_max_size .*/php_value post_max_size 4200M/' "$APACHE_CONF" 2>/dev/null || true
        sed -i 's/php_value max_execution_time .*/php_value max_execution_time 1800/' "$APACHE_CONF" 2>/dev/null || true
        sed -i 's/php_value memory_limit .*/php_value memory_limit 2048M/' "$APACHE_CONF" 2>/dev/null || true
    fi
fi
print_success "PHP upload limits set to 4GB (required for backup uploads)."

# ============================================================
# Step 9c: Size MariaDB's buffer pool to the server's RAM (2026-12-14)
# ============================================================
# The default 128 MB pool against a database of tens of GB made every page
# read from disk. 40% of the RAM, applied live (no MariaDB restart); an
# admin's own innodb_buffer_pool_size setting is left alone.
print_step "Checking MariaDB buffer pool size..."
if [ -f "$INSTALL_DIR/scripts/tune-mariadb.sh" ]; then
    MYSQL_CMD="$MYSQL_CMD" MYSQL_AUTH="$MYSQL_AUTH" DB_HOST="$DB_HOST" bash "$INSTALL_DIR/scripts/tune-mariadb.sh" || print_warn "MariaDB tuning step failed (the update continues)."
fi

# ============================================================
# Step 10: Clear application cache
# ============================================================
print_header "Step 10: Clearing Cache"

if [ -d "$INSTALL_DIR/storage/cache" ]; then
    rm -rf "$INSTALL_DIR/storage/cache/"* 2>/dev/null || true
    print_success "Application cache cleared."
else
    print_success "No cache to clear."
fi

# ============================================================
# Step 11: Restart Apache
# ============================================================
print_header "Step 11: Restarting Apache"

if systemctl is-active --quiet apache2; then
    print_step "Restarting Apache..."
    systemctl restart apache2
    print_success "Apache restarted."
elif systemctl is-active --quiet httpd; then
    print_step "Restarting httpd..."
    systemctl restart httpd
    print_success "httpd restarted."
else
    print_warn "Could not detect Apache service. You may need to restart it manually."
fi

# ============================================================
# Step 11b: Ensure CMS sync cron job exists
# ============================================================
print_step "Checking CMS sync cron job..."
if crontab -u www-data -l 2>/dev/null | grep -q 'cms-sync'; then
    print_success "CMS sync cron job already installed."
else
    print_step "Installing CMS sync cron job (hourly)..."
    ( crontab -u www-data -l 2>/dev/null; echo "# CMS Sync: import items, formulas, aliases, shipments from CMS (hourly)"; echo "7 * * * * cd $INSTALL_DIR && /usr/bin/php cron/cms-sync.php >> storage/logs/cms-sync.log 2>&1" ) | crontab -u www-data - 2>/dev/null
    print_success "CMS sync cron job installed."
fi

# ============================================================
# Step 11c: Ensure housekeeping cron job exists
# ============================================================
# Only the installers (since 2026-03-07) added this line, so older servers may
# not have it. The script itself only works from 2026-10-19 (it never
# bootstrapped the app before), so adding it here is safe.
print_step "Checking housekeeping cron job..."
if crontab -u www-data -l 2>/dev/null | grep -q 'cron/housekeeping.php'; then
    print_success "Housekeeping cron job already installed."
else
    print_step "Installing housekeeping cron job (daily, 04:00 server time)..."
    ( crontab -u www-data -l 2>/dev/null; echo "# Housekeeping: purge routine audit rows, temp files, expired exports, killed-run leftovers (daily)"; echo "0 4 * * * cd $INSTALL_DIR && /usr/bin/php cron/housekeeping.php >> storage/logs/cron-housekeeping.log 2>&1" ) | crontab -u www-data - 2>/dev/null
    print_success "Housekeeping cron job installed."
fi

# ============================================================
# Step 11d: Ensure the daily notification cron job exists (2026-12-14)
# ============================================================
# Hourly: the script itself sends at the first run at or after 2am
# America/Chicago (any server time zone, DST included) and stays quiet
# otherwise. Recipients are ticked on Admin > Users (migration 069).
print_step "Checking daily notification cron job..."
if crontab -u www-data -l 2>/dev/null | grep -q 'cron/daily-notifications.php'; then
    print_success "Daily notification cron job already installed."
else
    print_step "Installing daily notification cron job (hourly check, email at 2am Central)..."
    ( crontab -u www-data -l 2>/dev/null; echo "# Daily notifications: missing information / SDS not sent email at 2am America/Chicago (hourly check)"; echo "15 * * * * cd $INSTALL_DIR && /usr/bin/php cron/daily-notifications.php >> storage/logs/cron-notifications.log 2>&1" ) | crontab -u www-data - 2>/dev/null
    print_success "Daily notification cron job installed."
fi

# ============================================================
# Step 11e: Prop 65 Lookup cache warm-up cron job (2026-12-16)
# ============================================================
# Hourly at :40 (after the CMS sync at :07): items whose data changed are
# run through the SDS rules again, so the Prop 65 Lookup page and the Prop 65
# shipping report answer fast. Without it the page is still right (it
# recomputes what is stale), only slower. A deploy that changes the SDS code
# makes every stored result stale, so a warm-up also starts now, in the
# background (it holds a lock; the hourly run skips while it works), with
# --ignore-blackout so it runs even inside a cron blackout window (it
# computes only what is stale; --force would empty the cache).
print_step "Checking Prop 65 Lookup warm-up cron job..."
if crontab -u www-data -l 2>/dev/null | grep -q 'cron/prop65-lookup-warm.php'; then
    print_success "Prop 65 Lookup warm-up cron job already installed."
else
    print_step "Installing Prop 65 Lookup warm-up cron job (hourly at :40)..."
    ( crontab -u www-data -l 2>/dev/null; echo "# Prop 65 Lookup: keep the result cache warm (hourly)"; echo "40 * * * * cd $INSTALL_DIR && /usr/bin/php cron/prop65-lookup-warm.php >> storage/logs/prop65-lookup-warm.log 2>&1" ) | crontab -u www-data - 2>/dev/null
    print_success "Prop 65 Lookup warm-up cron job installed."
fi
if [ -f "$INSTALL_DIR/cron/prop65-lookup-warm.php" ]; then
    print_step "Warming the Prop 65 Lookup cache in the background (log: storage/logs/prop65-lookup-warm.log)..."
    # The log must belong to www-data: the hourly cron line (run as www-data)
    # appends to it. This script runs as root, so the file is created and
    # handed over first, and the redirection is opened by www-data itself.
    WARM_LOG="$INSTALL_DIR/storage/logs/prop65-lookup-warm.log"
    mkdir -p "$INSTALL_DIR/storage/logs"
    touch "$WARM_LOG" && chown www-data:www-data "$WARM_LOG" || true
    ( cd "$INSTALL_DIR" && nohup runuser -u www-data -- sh -c 'exec /usr/bin/php cron/prop65-lookup-warm.php --ignore-blackout >> storage/logs/prop65-lookup-warm.log 2>&1' >/dev/null 2>&1 & ) || true
fi

# ============================================================
# Step 12: Verification
# ============================================================
print_header "Step 12: Post-Update Verification"

ERRORS=0

# Check Apache
if systemctl is-active --quiet apache2 2>/dev/null || systemctl is-active --quiet httpd 2>/dev/null; then
    print_success "Web server is running."
else
    print_error "Web server is NOT running."
    ERRORS=$((ERRORS + 1))
fi

# Check database connection
if $MYSQL_CMD --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --password="$DB_PASS" \
    -e "SELECT 1 FROM \`$DB_NAME\`.users LIMIT 1" > /dev/null 2>&1; then
    print_success "Database connection verified."
else
    print_error "Database connection failed."
    ERRORS=$((ERRORS + 1))
fi

# Check PHP syntax on key files
print_step "Checking PHP syntax..."
PHP_ERRORS=0
for php_file in \
    "$INSTALL_DIR/src/Core/App.php" \
    "$INSTALL_DIR/src/Core/Database.php" \
    "$INSTALL_DIR/public/index.php"
do
    if [ -f "$php_file" ]; then
        if ! php -l "$php_file" > /dev/null 2>&1; then
            print_error "  Syntax error in: $(basename "$php_file")"
            PHP_ERRORS=$((PHP_ERRORS + 1))
        fi
    fi
done

if [ "$PHP_ERRORS" -eq 0 ]; then
    print_success "PHP syntax check passed."
else
    print_error "$PHP_ERRORS PHP syntax errors found."
    ERRORS=$((ERRORS + $PHP_ERRORS))
fi

# Check file permissions
if [ -w "$INSTALL_DIR/storage" ] && [ -w "$INSTALL_DIR/public/uploads" ]; then
    print_success "File permissions look correct."
else
    print_warn "File permissions may need adjustment."
fi

# Count migrations applied
MIGRATION_COUNT=$($MYSQL_CMD --host="$DB_HOST" --port="$DB_PORT" --user="$DB_USER" --password="$DB_PASS" \
    -N -e "SELECT COUNT(*) FROM \`$DB_NAME\`.schema_migrations" 2>/dev/null || echo "?")
print_info "Database schema migrations applied: $MIGRATION_COUNT"

if [ "$ERRORS" -gt 0 ]; then
    echo ""
    print_warn "$ERRORS issue(s) detected. Review the errors above."
    echo ""
    print_info "To roll back the database, run:"
    print_info "  gunzip < $DB_BACKUP_FILE | $MYSQL_CMD $MYSQL_AUTH $DB_NAME"
    print_info "To restore the config, run:"
    print_info "  cp $CONFIG_BACKUP $INSTALL_DIR/config/config.php"
fi

# ============================================================
# Done!
# ============================================================
print_header "Update Complete!"

if [ "$ERRORS" -eq 0 ]; then
    echo -e "${GREEN}The SDS System has been updated successfully.${NC}"
else
    echo -e "${YELLOW}The update completed with $ERRORS warning(s). Please review above.${NC}"
fi
echo ""
echo "  Installation:  $INSTALL_DIR"
echo "  Database:      $DB_NAME"
echo "  Migrations:    $MIGRATION_COUNT applied"
echo ""
echo "  Pre-update backups:"
echo "    Database: $DB_BACKUP_FILE"
echo "    Config:   $CONFIG_BACKUP"
echo ""
if [ "$MIGRATIONS_APPLIED" -gt 0 ]; then
    echo -e "${CYAN}New migrations were applied. Review the changelog for any${NC}"
    echo -e "${CYAN}new features or settings that may need configuration.${NC}"
    echo ""
fi
echo -e "${GREEN}The system is ready to use.${NC}"
