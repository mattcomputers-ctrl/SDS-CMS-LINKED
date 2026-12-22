<?php
/**
 * SDS System Configuration
 * Copy to config.php and edit values for your environment.
 */
return [
    'app' => [
        'name'      => 'SDS System',
        'url'       => 'http://localhost',
        'debug'     => false,
        'timezone'  => 'America/Chicago',
        'version'   => '1.0.0',
    ],

    'db' => [
        'host'     => '127.0.0.1',
        'port'     => 3306,
        'name'     => 'sds_system',
        'user'     => 'sds_user',
        'password' => 'CHANGE_ME',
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
        'lifetime' => 3600,   // 1 hour
        'name'     => 'SDS_SESSION',
    ],

    'upload' => [
        'max_size_mb'       => 20,
        'allowed_extensions' => ['pdf'],
        'allowed_mimetypes'  => ['application/pdf'],
    ],

    'company' => [
        'name'    => 'Your Ink Company, Inc.',
        'address' => '123 Industrial Blvd, Suite 100',
        'city'    => 'Anytown',
        'state'   => 'OH',
        'zip'     => '44000',
        'country' => 'US',
        'phone'   => '(555) 123-4567',
        'email'   => 'sds@yourinkcompany.com',
        'emergency_phone' => 'CHEMTREC: (800) 424-9300',
        'website' => 'https://www.yourinkcompany.com',
    ],

    // CMS (MSSQL) database connection for formula/item import
    'cms_db' => [
        'host'     => '192.168.1.100',
        'port'     => 1433,
        'name'     => 'CMS',
        'user'     => 'cms_reader',
        'password' => 'CHANGE_ME',
    ],

    // SMTP email settings (for auto-send SDS)
    'mail' => [
        'smtp_host'     => '',
        'smtp_port'     => 587,
        'smtp_user'     => '',
        'smtp_password' => '',
        'smtp_secure'   => 'tls',
        'from_address'  => 'sds@company.com',
        'from_name'     => 'SDS System',
    ],

    // CMS sync settings
    'cms_sync' => [
        'shipment_days' => 1095,  // 3 years  // how many days of shipment history to import
    ],

    'federal_data' => [
        'pubchem' => [
            'base_url'  => 'https://pubchem.ncbi.nlm.nih.gov/rest/pug',
            'view_url'  => 'https://pubchem.ncbi.nlm.nih.gov/rest/pug_view',
            'timeout'   => 30,
            'rate_limit_ms' => 200,  // PubChem asks for max 5 req/sec
        ],
        'niosh' => [
            'base_url' => 'https://www.cdc.gov/niosh/npg',
            'timeout'  => 30,
        ],
        'epa' => [
            'enabled' => true,
        ],
        'dot' => [
            'enabled' => true,
        ],
    ],

    'sds' => [
        'default_language'       => 'en',
        'supported_languages'    => ['en', 'es', 'fr', 'de'],
        'block_publish_missing'  => true,    // Block if federal hazard data missing
        'missing_threshold_pct'  => 1.0,     // Block if constituent >= this % lacks data
        'publish_workers'        => 0,       // 0 = auto (one per CPU core, 4 to 16); set >0 to override
        'max_sheet_age_months'   => 24,      // 2-year republish: months (0 = off); Admin Settings overrides
        'max_rule_republish_per_run' => 500, // global hazard rules: finished goods republished per bulk run (0 = no limit); Admin Settings overrides
        // Pack sizes a product code or alias can end in: left off the SDS, its
        // file names and a resale item's GHS label (UV49-9800-50 prints
        // UV49-9800). Admin Settings ("Pack extensions", seeded by migration
        // 074) overrides this list.
        'pack_extensions'        => [
            '-50', '-3G', '-84', '-2G', '-10', '-54', '-82', '-41', '-80', '-1G', '-S52', '-S82', '-5G', '-5GNR', '-S21',
            '-55M', '-S40', '-12', '-20', '-1GT', '-23', '-53', '-85', '-55F', '-S20', '-83', '-40', '-ST', '-5GWR', '-22',
            '-SEM6', '-21', '-5GR', '-30F', '-11', '-13', '-55P', '-5GL', '-5GP', '-30GF', '-55GF', '-51', '-81', '-01QE',
        ],
    ],

    'cron' => [
        'log_retention_days'    => 365,
    ],
];
