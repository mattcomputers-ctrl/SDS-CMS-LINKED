#!/bin/bash
# ============================================================
# SDS System — Automated Installer
# For TurnKey Linux LAMP Stack
#
# Usage:
#   wget -qO install.sh https://your-repo/install.sh && bash install.sh
#   -- or --
#   bash install.sh
#
# This script will:
#   1. Install PHP 8.x and required extensions
#   2. Install Composer
#   3. Create the MySQL database and user
#   4. Run all database migrations
#   5. Configure Apache virtual host
#   6. Set up the application with your settings
#   7. Create your admin account
#   8. Install cron jobs (data refresh, housekeeping)
# ============================================================

set -e

# Colors for output
RED='\033[0;31m'
GREEN='\033[0;32m'
YELLOW='\033[1;33m'
BLUE='\033[0;34m'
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
    echo -e "${BLUE}[i]${NC} $1"
}

# Check if running as root
if [ "$EUID" -ne 0 ]; then
    print_error "This script must be run as root (use: sudo bash install.sh)"
    exit 1
fi

print_header "SDS System Installer"
echo "This will install the SDS (Safety Data Sheet) Authoring System."
echo "It is designed for TurnKey Linux LAMP Stack."
echo ""

# ============================================================
# Step 1: Gather information from the user
# ============================================================
print_header "Step 1: Configuration"

# Application directory
DEFAULT_INSTALL_DIR="/var/www/sds-system"
read -rp "Install directory [$DEFAULT_INSTALL_DIR]: " INSTALL_DIR
INSTALL_DIR="${INSTALL_DIR:-$DEFAULT_INSTALL_DIR}"

# Database settings
read -rp "MySQL root password: " -s MYSQL_ROOT_PASS
echo ""

DEFAULT_DB_NAME="sds_system"
read -rp "Database name [$DEFAULT_DB_NAME]: " DB_NAME
DB_NAME="${DB_NAME:-$DEFAULT_DB_NAME}"

DEFAULT_DB_USER="sds_user"
read -rp "Database user [$DEFAULT_DB_USER]: " DB_USER
DB_USER="${DB_USER:-$DEFAULT_DB_USER}"

# Generate a random password for the DB user
DB_PASS_DEFAULT=$(openssl rand -base64 18 | tr -dc 'a-zA-Z0-9' | head -c 20)
read -rp "Database password [$DB_PASS_DEFAULT]: " DB_PASS
DB_PASS="${DB_PASS:-$DB_PASS_DEFAULT}"

# Company name
read -rp "Company name [SDS System]: " COMPANY_NAME
COMPANY_NAME="${COMPANY_NAME:-SDS System}"

# Server name
DEFAULT_SERVER_NAME=$(hostname -f 2>/dev/null || hostname)
read -rp "Server hostname or IP [$DEFAULT_SERVER_NAME]: " SERVER_NAME
SERVER_NAME="${SERVER_NAME:-$DEFAULT_SERVER_NAME}"

# Admin account
echo ""
echo "Create the initial administrator account:"
read -rp "Admin username [admin]: " ADMIN_USER
ADMIN_USER="${ADMIN_USER:-admin}"

while true; do
    read -rp "Admin password (min 8 chars): " -s ADMIN_PASS
    echo ""
    if [ ${#ADMIN_PASS} -ge 8 ]; then
        break
    fi
    print_warn "Password must be at least 8 characters. Try again."
done

read -rp "Admin display name [$ADMIN_USER]: " ADMIN_DISPLAY
ADMIN_DISPLAY="${ADMIN_DISPLAY:-$ADMIN_USER}"

# Timezone
read -rp "Timezone [America/New_York]: " TIMEZONE
TIMEZONE="${TIMEZONE:-America/New_York}"

# CMS (MSSQL) Database — for formula/item sync
echo ""
echo "CMS Database Connection (SQL Server on your network):"
echo "This connects to your CMS system to sync finished goods and formulas."
echo "You can skip this now and configure it later in config/config.php."
echo ""
read -rp "CMS SQL Server hostname or IP [skip]: " CMS_DB_HOST
CMS_DB_HOST="${CMS_DB_HOST:-}"

if [ -n "$CMS_DB_HOST" ]; then
    read -rp "CMS SQL Server port [1433]: " CMS_DB_PORT
    CMS_DB_PORT="${CMS_DB_PORT:-1433}"

    read -rp "CMS database name [CMS]: " CMS_DB_NAME
    CMS_DB_NAME="${CMS_DB_NAME:-CMS}"

    read -rp "CMS database user: " CMS_DB_USER
    read -rp "CMS database password: " -s CMS_DB_PASS
    echo ""
fi

echo ""
print_step "Configuration complete. Starting installation..."
echo ""

# ============================================================
# Step 2: Install system dependencies
# ============================================================
print_header "Step 2: Installing System Dependencies"

print_step "Updating package lists..."
apt-get update -qq

print_step "Installing PHP extensions and utilities..."
apt-get install -y -qq \
    php-cli php-mysql php-mbstring php-xml php-curl php-zip \
    php-gd php-intl php-fileinfo php-bcmath \
    php-sybase \
    unzip curl git > /dev/null 2>&1

# php-sybase provides pdo_dblib for SQL Server (CMS sync)
# On systems where php-sybase is unavailable, install php-sqlsrv instead
if ! php -m 2>/dev/null | grep -qi 'pdo_dblib\|pdo_sqlsrv'; then
    print_warn "No SQL Server PDO driver found (pdo_dblib or pdo_sqlsrv)."
    print_warn "CMS sync will not work until one is installed."
    print_info "See: https://learn.microsoft.com/en-us/sql/connect/php/installation-tutorial-linux-mac"
fi

# Enable required Apache modules
print_step "Enabling Apache modules..."
a2enmod rewrite > /dev/null 2>&1 || true
a2enmod headers > /dev/null 2>&1 || true

print_success "System dependencies installed."

# ============================================================
# Step 3: Install Composer
# ============================================================
print_header "Step 3: Installing Composer"

if ! command -v composer &> /dev/null; then
    print_step "Downloading Composer..."
    EXPECTED_CHECKSUM="$(php -r 'copy("https://composer.github.io/installer.sig", "php://stdout");')"
    php -r "copy('https://getcomposer.org/installer', 'composer-setup.php');"
    ACTUAL_CHECKSUM="$(php -r "echo hash_file('sha384', 'composer-setup.php');")"

    if [ "$EXPECTED_CHECKSUM" != "$ACTUAL_CHECKSUM" ]; then
        print_warn "Composer installer checksum mismatch. Attempting install anyway..."
    fi

    php composer-setup.php --install-dir=/usr/local/bin --filename=composer --quiet
    rm -f composer-setup.php
    print_success "Composer installed."
else
    print_success "Composer already installed."
fi

# ============================================================
# Step 4: Set up the application files
# ============================================================
print_header "Step 4: Setting Up Application"

if [ -d "$INSTALL_DIR" ] && [ -f "$INSTALL_DIR/composer.json" ]; then
    print_step "Application directory already exists. Updating..."
else
    # If we are running from the source directory, copy files
    SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
    if [ -f "$SCRIPT_DIR/composer.json" ] && [ -d "$SCRIPT_DIR/src" ]; then
        print_step "Copying application files to $INSTALL_DIR..."
        mkdir -p "$INSTALL_DIR"
        rsync -a --exclude='vendor' --exclude='config/config.php' \
              --exclude='storage/logs/*' --exclude='storage/cache/*' \
              "$SCRIPT_DIR/" "$INSTALL_DIR/"
    else
        print_error "Cannot find application source files."
        print_error "Please run this script from the SDS-System directory."
        exit 1
    fi
fi

cd "$INSTALL_DIR"

# Install PHP dependencies
print_step "Installing PHP dependencies (Composer)..."
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --no-interaction 2>&1

# Create required directories
print_step "Creating required directories..."
mkdir -p public/uploads/supplier-sds
mkdir -p public/generated-pdfs
mkdir -p storage/logs
mkdir -p storage/cache
mkdir -p storage/temp
mkdir -p storage/backups

# Set permissions
print_step "Setting file permissions..."
chown -R www-data:www-data "$INSTALL_DIR"
chmod -R 755 "$INSTALL_DIR"
chmod -R 775 public/uploads
chmod -R 775 public/generated-pdfs
chmod -R 775 storage
# Protect config file (contains database passwords)
if [ -f "$INSTALL_DIR/config/config.php" ]; then
    chmod 640 "$INSTALL_DIR/config/config.php"
fi

print_success "Application files ready."

# ============================================================
# Step 5: Create configuration file
# ============================================================
print_header "Step 5: Creating Configuration"

CONFIG_FILE="$INSTALL_DIR/config/config.php"

if [ -f "$CONFIG_FILE" ]; then
    print_warn "Configuration file already exists. Skipping to preserve manual edits."
    print_info "Delete $CONFIG_FILE and re-run the installer to regenerate it."
else

cat > "$CONFIG_FILE" << CONFIGEOF
<?php
/**
 * SDS System Configuration
 * Generated by install.sh on $(date '+%Y-%m-%d %H:%M:%S')
 */
return [
    'app' => [
        'name'      => '$COMPANY_NAME',
        'url'       => 'http://$SERVER_NAME',
        'debug'     => false,
        'timezone'  => '$TIMEZONE',
        'version'   => '1.0.0',
    ],

    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'name'     => '$DB_NAME',
        'user'     => '$DB_USER',
        'password' => '$DB_PASS',
        'charset'  => 'utf8mb4',
    ],

    'paths' => [
        'uploads'       => __DIR__ . '/../public/uploads',
        'supplier_sds'  => __DIR__ . '/../public/uploads/supplier-sds',
        'generated_pdfs' => __DIR__ . '/../public/generated-pdfs',
        'storage'       => __DIR__ . '/../storage',
        'logs'          => __DIR__ . '/../storage/logs',
        'cache'         => __DIR__ . '/../storage/cache',
        'temp'          => __DIR__ . '/../storage/temp',
        'translations'  => __DIR__ . '/../templates/translations',
    ],

    'session' => [
        'lifetime' => 3600,
        'name'     => 'SDS_SESSION',
    ],

    'upload' => [
        'max_size_mb'       => 20,
        'allowed_extensions' => ['pdf'],
        'allowed_mimetypes'  => ['application/pdf'],
    ],

    'company' => [
        'name'    => '$COMPANY_NAME',
        'address' => '',
        'city'    => '',
        'state'   => '',
        'zip'     => '',
        'country' => 'US',
        'phone'   => '',
        'fax'     => '',
        'email'   => '',
        'emergency_phone' => 'CHEMTREC: (800) 424-9300',
        'website' => '',
    ],

    // CMS (MSSQL) database connection for formula/item sync
    'cms_db' => [
        'host'     => '${CMS_DB_HOST}',
        'port'     => ${CMS_DB_PORT:-1433},
        'name'     => '${CMS_DB_NAME:-CMS}',
        'user'     => '${CMS_DB_USER}',
        'password' => '${CMS_DB_PASS}',
    ],

    'cms_sync' => [
        'shipment_days' => 1095,
    ],

    'mail' => [
        'smtp_host'     => '',
        'smtp_port'     => 587,
        'smtp_user'     => '',
        'smtp_password' => '',
        'smtp_secure'   => 'tls',
        'from_address'  => 'sds@company.com',
        'from_name'     => 'SDS System',
    ],

    'federal_data' => [
        'pubchem' => [
            'base_url'  => 'https://pubchem.ncbi.nlm.nih.gov/rest/pug',
            'view_url'  => 'https://pubchem.ncbi.nlm.nih.gov/rest/pug_view',
            'timeout'   => 30,
            'rate_limit_ms' => 200,
        ],
        'niosh' => [
            'base_url' => 'https://www.cdc.gov/niosh/npg',
            'timeout'  => 30,
        ],
        'epa' => ['enabled' => true],
        'dot' => ['enabled' => true],
    ],

    'sds' => [
        'default_language'       => 'en',
        'supported_languages'    => ['en', 'es', 'fr', 'de'],
        'block_publish_missing'  => true,
        'missing_threshold_pct'  => 1.0,
        'voc_calc_mode'          => 'method24_standard',
        'publish_workers'        => 0,
    ],

    'cron' => [
        'log_retention_days'    => 365,
    ],
];
CONFIGEOF

chmod 640 "$CONFIG_FILE"
chown www-data:www-data "$CONFIG_FILE"

print_success "Configuration file created."

fi  # end config file creation

# ============================================================
# Step 6: Set up the database
# ============================================================
print_header "Step 6: Setting Up Database"

print_step "Creating database and user..."
mysql -u root -p"$MYSQL_ROOT_PASS" << SQLEOF
CREATE DATABASE IF NOT EXISTS \`$DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '$DB_USER'@'127.0.0.1' IDENTIFIED BY '$DB_PASS';
CREATE USER IF NOT EXISTS '$DB_USER'@'localhost' IDENTIFIED BY '$DB_PASS';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'127.0.0.1';
GRANT ALL PRIVILEGES ON \`$DB_NAME\`.* TO '$DB_USER'@'localhost';
FLUSH PRIVILEGES;
SQLEOF

print_success "Database and user created."

# Run migrations
print_step "Running database migrations..."
for migration in "$INSTALL_DIR"/migrations/*.sql; do
    if [ -f "$migration" ]; then
        MIGRATION_NAME=$(basename "$migration" .sql)
        # Check if already applied
        APPLIED=$(mysql -u root -p"$MYSQL_ROOT_PASS" -N -e \
            "SELECT COUNT(*) FROM \`$DB_NAME\`.schema_migrations WHERE version='$MIGRATION_NAME'" 2>/dev/null || echo "0")
        if [ "$APPLIED" = "0" ]; then
            print_step "  Applying $MIGRATION_NAME..."
            mysql -u root -p"$MYSQL_ROOT_PASS" "$DB_NAME" < "$migration"
        else
            print_step "  Skipping $MIGRATION_NAME (already applied)"
        fi
    fi
done

print_success "Database migrations complete."

# One "Hazard & Precautionary Statements" field on the label templates the
# migrations add (2026-12-15). Non-fatal: labels print either way.
if [ -f "$INSTALL_DIR/scripts/convert-label-statement-fields.php" ]; then
    print_step "One statements field on label templates..."
    COMPOSER_ALLOW_SUPERUSER=1 php "$INSTALL_DIR/scripts/convert-label-statement-fields.php" --apply 2>&1 | while IFS= read -r line; do
        echo "  $line"
    done
fi

# -- Schema fixes --------------------------------------------------
# group_permissions.access_level must be ENUM('none','read','full').
# If the table was created before migration 010 defined the correct
# ENUM, the column may have a different type causing "Data truncated"
# errors when creating permission groups.
print_step "Checking group_permissions.access_level column type..."
if mysql -u root -p"$MYSQL_ROOT_PASS" -N -e \
    "SELECT 1 FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA = '$DB_NAME'
       AND TABLE_NAME   = 'group_permissions'
       AND COLUMN_NAME  = 'access_level'" "$DB_NAME" 2>/dev/null | grep -q 1; then

    CURRENT_TYPE=$(mysql -u root -p"$MYSQL_ROOT_PASS" -N -e \
        "SELECT COLUMN_TYPE FROM information_schema.COLUMNS
         WHERE TABLE_SCHEMA = '$DB_NAME'
           AND TABLE_NAME   = 'group_permissions'
           AND COLUMN_NAME  = 'access_level'" "$DB_NAME" 2>/dev/null)

    if [ "$CURRENT_TYPE" != "enum('none','read','full')" ]; then
        print_step "  Fixing access_level column (was: $CURRENT_TYPE)..."
        mysql -u root -p"$MYSQL_ROOT_PASS" "$DB_NAME" -e \
            "ALTER TABLE group_permissions MODIFY COLUMN access_level ENUM('none','read','full') NOT NULL DEFAULT 'none'"
        print_success "  access_level column corrected."
    else
        print_success "group_permissions.access_level is correct."
    fi
else
    print_info "group_permissions table not found yet — will be created by migrations."
fi

# Create admin user
print_step "Creating admin user..."
ADMIN_HASH=$(php -r 'echo password_hash($argv[1], PASSWORD_ARGON2ID);' -- "$ADMIN_PASS")
mysql -u root -p"$MYSQL_ROOT_PASS" "$DB_NAME" << ADMINEOF
INSERT INTO users (username, email, password_hash, display_name, is_active)
VALUES ('$ADMIN_USER', NULL, '$ADMIN_HASH', '$ADMIN_DISPLAY', 1)
ON DUPLICATE KEY UPDATE password_hash='$ADMIN_HASH', is_active=1;
ADMINEOF

print_success "Admin user '$ADMIN_USER' created."

# Assign admin user to Administrators permission group
print_step "Assigning admin user to Administrators permission group..."
mysql -u root -p"$MYSQL_ROOT_PASS" "$DB_NAME" << GRPEOF
INSERT INTO permission_groups (name, description, is_admin)
VALUES ('Administrators', 'Full access to all areas including user management', 1)
ON DUPLICATE KEY UPDATE is_admin = 1;

SET @admin_uid = (SELECT id FROM users WHERE username = '$ADMIN_USER' LIMIT 1);
SET @admin_gid = (SELECT id FROM permission_groups WHERE name = 'Administrators' LIMIT 1);

INSERT INTO user_group_members (user_id, group_id)
SELECT @admin_uid, @admin_gid
FROM DUAL
WHERE @admin_uid IS NOT NULL AND @admin_gid IS NOT NULL
  AND NOT EXISTS (
    SELECT 1 FROM user_group_members WHERE user_id = @admin_uid AND group_id = @admin_gid
  );
GRPEOF

print_success "Admin user assigned to Administrators group."

# Seed the server URL setting into the database
print_step "Saving server URL to settings..."
mysql -u root -p"$MYSQL_ROOT_PASS" "$DB_NAME" << URLEOF
INSERT INTO settings (\`key\`, \`value\`) VALUES ('app.server_url', 'http://$SERVER_NAME')
ON DUPLICATE KEY UPDATE \`value\` = 'http://$SERVER_NAME';
URLEOF
print_success "Server URL saved (changeable later in Admin > Settings)."

# ============================================================
# Step 7: Load Federal Regulatory Seed Data
# ============================================================
print_header "Step 7: Loading Federal Regulatory Data"

print_step "Loading pre-packaged seed data (OSHA PEL, NIOSH REL, ACGIH TLV, Prop 65, SARA 313, HAPs, carcinogens, EPA, DOT)..."
print_info "This populates exposure limits and regulatory lists for 700+ chemicals."

cd "$INSTALL_DIR"
if [ -f "$INSTALL_DIR/scripts/load-seed-data.php" ]; then
    COMPOSER_ALLOW_SUPERUSER=1 php "$INSTALL_DIR/scripts/load-seed-data.php" 2>&1 | while IFS= read -r line; do
        echo "  $line"
    done
    print_success "Seed data loaded."
else
    print_warn "Seed data loader not found. Skipping."
fi

print_info "Federal data can be refreshed manually via Admin > Data Sources"
print_info "or by running: php scripts/refresh-federal-data.php"

# ============================================================
# Step 8: Configure Apache
# ============================================================
print_header "Step 8: Configuring Apache"

APACHE_CONF="/etc/apache2/sites-available/sds-system.conf"

cat > "$APACHE_CONF" << APACHEEOF
<VirtualHost *:80>
    ServerName $SERVER_NAME
    DocumentRoot $INSTALL_DIR/public

    <Directory $INSTALL_DIR/public>
        Options -Indexes +FollowSymLinks
        AllowOverride All
        Require all granted
    </Directory>

    # Protect sensitive directories
    <DirectoryMatch "^$INSTALL_DIR/(config|migrations|src|storage|tests|vendor)">
        Require all denied
    </DirectoryMatch>

    # PHP settings
    php_value upload_max_filesize 4096M
    php_value post_max_size 4200M
    php_value max_execution_time 1800
    php_value memory_limit 2048M

    ErrorLog \${APACHE_LOG_DIR}/sds-system-error.log
    CustomLog \${APACHE_LOG_DIR}/sds-system-access.log combined
</VirtualHost>
APACHEEOF

# Disable default site and enable SDS system
print_step "Enabling SDS System site..."
a2dissite 000-default.conf > /dev/null 2>&1 || true
a2ensite sds-system.conf > /dev/null 2>&1

# Update PHP settings
print_step "Updating PHP settings..."
PHP_INI=$(php -r "echo php_ini_loaded_file();" 2>/dev/null)
if [ -n "$PHP_INI" ]; then
    # Also update the Apache PHP ini
    APACHE_PHP_INI=$(echo "$PHP_INI" | sed 's/cli/apache2/')
    if [ -f "$APACHE_PHP_INI" ]; then
        sed -i 's/upload_max_filesize = .*/upload_max_filesize = 4096M/' "$APACHE_PHP_INI" 2>/dev/null || true
        sed -i 's/post_max_size = .*/post_max_size = 4200M/' "$APACHE_PHP_INI" 2>/dev/null || true
        sed -i 's/max_execution_time = .*/max_execution_time = 1800/' "$APACHE_PHP_INI" 2>/dev/null || true
        sed -i 's/memory_limit = .*/memory_limit = 2048M/' "$APACHE_PHP_INI" 2>/dev/null || true
    fi
fi

# Restart Apache
print_step "Restarting Apache..."
systemctl restart apache2

print_success "Apache configured and restarted."

# ============================================================
# Size MariaDB's buffer pool to the server's RAM (2026-12-14)
# ============================================================
if [ -f "$INSTALL_DIR/scripts/tune-mariadb.sh" ]; then
    print_step "Sizing the MariaDB buffer pool to this server's RAM..."
    MYSQL_CMD=mysql MYSQL_AUTH="-u root -p$MYSQL_ROOT_PASS" DB_HOST="${DB_HOST:-localhost}" bash "$INSTALL_DIR/scripts/tune-mariadb.sh" || true
fi

# ============================================================
# Step 9: Set up cron jobs
# ============================================================
print_header "Step 9: Setting Up Cron Jobs"

print_step "Installing crontab for www-data..."

# Build cron entries
CRON_ENTRIES="# SDS System — Automated maintenance tasks
# Housekeeping: purge old logs, temp files (daily, 4:00 AM)
0 4 * * * cd $INSTALL_DIR && /usr/bin/php cron/housekeeping.php >> storage/logs/cron-housekeeping.log 2>&1
# CMS Sync: import items, formulas, aliases, shipments from CMS (hourly)
7 * * * * cd $INSTALL_DIR && /usr/bin/php cron/cms-sync.php >> storage/logs/cms-sync.log 2>&1
# Daily notifications: missing information / SDS not sent email at 2am America/Chicago (hourly check)
15 * * * * cd $INSTALL_DIR && /usr/bin/php cron/daily-notifications.php >> storage/logs/cron-notifications.log 2>&1
# Prop 65 Lookup: keep the result cache warm (hourly)
40 * * * * cd $INSTALL_DIR && /usr/bin/php cron/prop65-lookup-warm.php >> storage/logs/prop65-lookup-warm.log 2>&1"

# Merge with any existing www-data crontab
( crontab -u www-data -l 2>/dev/null | grep -v 'SDS System' | grep -v 'refresh-federal' | grep -v 'refresh-sara' | grep -v 'housekeeping' | grep -v 'cms-sync' | grep -v 'daily-notifications' | grep -v 'Daily notifications' | grep -v 'prop65-lookup-warm' | grep -v 'Prop 65 Lookup'; echo "$CRON_ENTRIES" ) | crontab -u www-data - 2>/dev/null

print_success "Cron jobs installed for www-data."
print_info "  Hourly:  CMS Sync               (:07 past each hour)"
print_info "  Daily:   Housekeeping            (4:00 AM)"
print_info "  Daily:   Notifications           (2:00 AM America/Chicago; hourly check at :15)"
print_info "  Hourly:  Prop 65 Lookup warm-up  (:40 past each hour)"

# ============================================================
# Step 9b: Final permission fix
# ============================================================
print_step "Applying final file permissions..."
chown -R www-data:www-data "$INSTALL_DIR"
chmod -R 755 "$INSTALL_DIR"
chmod -R 775 "$INSTALL_DIR/public/uploads"
chmod -R 775 "$INSTALL_DIR/public/generated-pdfs"
chmod -R 775 "$INSTALL_DIR/storage"
if [ -f "$INSTALL_DIR/config/config.php" ]; then
    chmod 640 "$INSTALL_DIR/config/config.php"
fi
print_success "File permissions applied."

# ============================================================
# Step 10: Final Verification
# ============================================================
print_header "Step 10: Final Verification"

ERRORS=0

# Check Apache is running
if systemctl is-active --quiet apache2; then
    print_success "Apache is running."
else
    print_error "Apache is NOT running."
    ERRORS=$((ERRORS + 1))
fi

# Check MariaDB/MySQL is running
if systemctl is-active --quiet mariadb 2>/dev/null || systemctl is-active --quiet mysql 2>/dev/null; then
    print_success "Database server is running."
else
    print_error "Database server is NOT running."
    ERRORS=$((ERRORS + 1))
fi

# Check PHP works
if php -r "echo 'OK';" 2>/dev/null | grep -q "OK"; then
    print_success "PHP is working."
else
    print_error "PHP is NOT working correctly."
    ERRORS=$((ERRORS + 1))
fi

# Check database connection
if mysql -u root -p"$MYSQL_ROOT_PASS" -e "SELECT 1 FROM \`$DB_NAME\`.users LIMIT 1" > /dev/null 2>&1; then
    print_success "Database connection verified."
else
    print_error "Cannot connect to database."
    ERRORS=$((ERRORS + 1))
fi

# Check file permissions
if [ -w "$INSTALL_DIR/storage" ] && [ -w "$INSTALL_DIR/public/uploads" ]; then
    print_success "File permissions look correct."
else
    print_warn "File permissions may need adjustment."
fi

if [ "$ERRORS" -gt 0 ]; then
    echo ""
    print_warn "$ERRORS issue(s) detected. Please check the errors above."
fi

# ============================================================
# Done!
# ============================================================
print_header "Installation Complete!"

echo -e "${GREEN}The SDS System has been installed successfully.${NC}"
echo ""
echo "  URL:       http://$SERVER_NAME"
echo "  Username:  $ADMIN_USER"
echo "  Password:  (the password you entered)"
echo ""
echo "  Install directory:  $INSTALL_DIR"
echo "  Database:           $DB_NAME"
echo "  Database user:      $DB_USER"
echo "  Database password:  $DB_PASS"
echo ""
echo -e "${YELLOW}Important next steps:${NC}"
echo "  1. Log in at http://$SERVER_NAME and go to Admin > Settings"
echo "     to configure your company information."
echo "  2. Upload your company logo and login page logo."
echo "  3. Create user accounts for your team."
echo "  4. Go to CMS Import to sync finished goods and formulas"
echo "     from your CMS database."
echo "  5. Work through the incomplete raw materials checklist"
echo "     to add CAS constituents and supplier SDS PDFs."
echo ""
echo -e "${YELLOW}Security notes:${NC}"
echo "  - The database password has been saved to: $CONFIG_FILE"
echo "  - Consider setting up HTTPS with Let's Encrypt:"
echo "    apt-get install certbot python3-certbot-apache"
echo "    certbot --apache -d $SERVER_NAME"
echo ""
echo -e "${GREEN}Thank you for installing SDS System!${NC}"
