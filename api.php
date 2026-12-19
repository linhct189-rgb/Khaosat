<?php
declare(strict_types=1);

/**
 * BCNC Z189 - Backend API cho Hosting PHP 8.3+ (Apache / LiteSpeed / Nginx)
 * Ho tro day du MySQL 8.0 / MariaDB 10.6+ (PDO + InnoDB Transaction)
 * va che do chay khong can MySQL (tu dong luu file data/bcnc-db.json co flock).
 * Ban quyen thuoc ve Nguyen Hai Linh - Nha may Z189.
 */

header_remove('X-Powered-By');
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: strict-origin-when-cross-origin');
header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
header('X-Permitted-Cross-Domain-Policies: none');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

const DATA_DIR = __DIR__ . '/data';
const DB_PATH = DATA_DIR . '/bcnc-db.json';
const DB_BAK_PATH = DATA_DIR . '/bcnc-db.bak.json';
const LOCK_PATH = DATA_DIR . '/bcnc-db.lock';
const SECRET_PATH = DATA_DIR . '/.secret';
const SNAPSHOT_REFRESH_SEC = 900;

const DEFAULT_DEPTS = ['XND T1', 'XND T2', 'XNSCDV', 'PXGCCK', 'PXDMÔ', 'PXTT'];
const DEFAULT_INDUSTRIES = [
    'Lắp ráp', 'Hàn', 'Điện', 'GCCT', 'Sơn', 'Nội thất',
    'Máy', 'Ống', 'MCC', 'Giàn giáo', 'Ngành khác',
];
const DEFAULT_PRODUCT_GROUPS = ['Quốc phòng', 'DAMEN', 'AKVA', 'SOS', 'Khác', 'Cầu Niệm'];

const ADMIN_PERMS = [
    'viewOverview' => true,
    'viewFactorySummary' => true,
    'viewSubcontractorSummary' => true,
    'viewDeptSummary' => true,
    'viewPeriodSummary' => true,
    'enterLabor' => true,
    'viewFactoryOvertime' => true,
    'viewDeptOvertime' => true,
    'enterOvertime' => true,
    'viewVehicle' => true,
    'enterVehicle' => true,
    'sendDirective' => true,
    'approveReports' => true,
    'signLaborPreparer' => true,
    'approveLaborReport' => true,
    'signOvertimePreparer' => true,
    'approveOvertimeReport' => true,
    'manageSystem' => true,
    'manageStorage' => true,
    'managePermissions' => true,
];

// Optional config.php overrides
$CONFIG = [];
if (is_file(__DIR__ . '/config.php')) {
    $loaded = require __DIR__ . '/config.php';
    if (is_array($loaded)) {
        $CONFIG = $loaded;
    }
}

$ENV_ADMIN_PASSWORD = trim((string)($CONFIG['ADMIN_PASSWORD'] ?? (getenv('ADMIN_PASSWORD') ?: '')));
$ENV_ADMIN_USERNAME = strtolower(trim((string)($CONFIG['ADMIN_USERNAME'] ?? (getenv('ADMIN_USERNAME') ?: 'admin'))));

$MYSQL_DB_NAME = trim((string)($CONFIG['DB_NAME'] ?? (getenv('DB_NAME') ?: '')));
$MYSQL_DRIVER = strtolower(trim((string)($CONFIG['DB_DRIVER'] ?? (getenv('DB_DRIVER') ?: ($MYSQL_DB_NAME !== '' ? 'mysql' : 'json')))));
$USE_MYSQL = ($MYSQL_DRIVER === 'mysql' && $MYSQL_DB_NAME !== '' && $MYSQL_DB_NAME !== 'ten_database_cua_ban');
$PDO_INSTANCE = null;

function commitActiveTransaction(): void
{
    global $PDO_INSTANCE;
    if ($PDO_INSTANCE instanceof PDO && $PDO_INSTANCE->inTransaction()) {
        try {
            $PDO_INSTANCE->commit();
        } catch (Throwable) {
            // ignore commit cleanup errors
        }
    }
}

function sendJson(mixed $payload, int $status = 200): never
{
    commitActiveTransaction();
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function ensureDataDir(): void
{
    if (!is_dir(DATA_DIR)) {
        if (!@mkdir(DATA_DIR, 0755, true) && !is_dir(DATA_DIR)) {
            sendJson(['error' => 'Khong the tao thu muc data/. Vui long cap quyen ghi (755) cho thu muc goc hosting.'], 500);
        }
    }
    $htaccessPath = DATA_DIR . '/.htaccess';
    if (!is_file($htaccessPath)) {
        @file_put_contents(
            $htaccessPath,
            "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
        );
    }
    $indexPath = DATA_DIR . '/index.php';
    if (!is_file($indexPath)) {
        @file_put_contents($indexPath, "<?php http_response_code(403); exit('Forbidden');\n");
    }
}

function getSessionSecret(array $config): string
{
    $configured = trim((string)($config['SESSION_SECRET'] ?? (getenv('SESSION_SECRET') ?: '')));
    if ($configured !== '') {
        return $configured;
    }
    ensureDataDir();
    if (is_file(SECRET_PATH)) {
        $stored = trim((string)@file_get_contents(SECRET_PATH));
        if (strlen($stored) >= 32) {
            return $stored;
        }
    }
    $generated = bin2hex(random_bytes(32));
    @file_put_contents(SECRET_PATH, $generated, LOCK_EX);
    @chmod(SECRET_PATH, 0600);
    return $generated;
}

$SESSION_SECRET = getSessionSecret($CONFIG);

function asObj(mixed $val): object
{
    if (is_object($val)) {
        return $val;
    }
    if (is_array($val)) {
        if ($val === []) {
            return new stdClass();
        }
        return (object)$val;
    }
    return new stdClass();
}

function normKey(mixed $v): string
{
    $s = (string)($v ?? '');
    static $map = [
        'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
        'À'=>'A','Á'=>'A','Ạ'=>'A','Ả'=>'A','Ã'=>'A','Â'=>'A','Ầ'=>'A','Ấ'=>'A','Ậ'=>'A','Ẩ'=>'A','Ẫ'=>'A','Ă'=>'A','Ằ'=>'A','Ắ'=>'A','Ặ'=>'A','Ẳ'=>'A','Ẵ'=>'A',
        'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
        'È'=>'E','É'=>'E','Ẹ'=>'E','Ẻ'=>'E','Ẽ'=>'E','Ê'=>'E','Ề'=>'E','Ế'=>'E','Ệ'=>'E','Ể'=>'E','Ễ'=>'E',
        'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i','Ì'=>'I','Í'=>'I','Ị'=>'I','Ỉ'=>'I','Ĩ'=>'I',
        'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
        'Ò'=>'O','Ó'=>'O','Ọ'=>'O','Ỏ'=>'O','Õ'=>'O','Ô'=>'O','Ồ'=>'O','Ố'=>'O','Ộ'=>'O','Ổ'=>'O','Ỗ'=>'O','Ơ'=>'O','Ờ'=>'O','Ớ'=>'O','Ợ'=>'O','Ở'=>'O','Ỡ'=>'O',
        'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
        'Ù'=>'U','Ú'=>'U','Ụ'=>'U','Ủ'=>'U','Ũ'=>'U','Ư'=>'U','Ừ'=>'U','Ứ'=>'U','Ự'=>'U','Ử'=>'U','Ữ'=>'U',
        'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','Ỳ'=>'Y','Ý'=>'Y','Ỵ'=>'Y','Ỷ'=>'Y','Ỹ'=>'Y',
        'đ'=>'d','Đ'=>'D',
    ];
    $s = strtr($s, $map);
    $s = strtoupper($s);
    return preg_replace('/[^A-Z0-9]/', '', $s) ?? '';
}

function canonicalTeamKeyPhp(mixed $v): string
{
    $s = (string)($v ?? '');
    static $map = [
        'à'=>'a','á'=>'a','ạ'=>'a','ả'=>'a','ã'=>'a','â'=>'a','ầ'=>'a','ấ'=>'a','ậ'=>'a','ẩ'=>'a','ẫ'=>'a','ă'=>'a','ằ'=>'a','ắ'=>'a','ặ'=>'a','ẳ'=>'a','ẵ'=>'a',
        'À'=>'a','Á'=>'a','Ạ'=>'a','Ả'=>'a','Ã'=>'a','Â'=>'a','Ầ'=>'a','Ấ'=>'a','Ậ'=>'a','Ẩ'=>'a','Ẫ'=>'a','Ă'=>'a','Ằ'=>'a','Ắ'=>'a','Ặ'=>'a','Ẳ'=>'a','Ẵ'=>'a',
        'è'=>'e','é'=>'e','ẹ'=>'e','ẻ'=>'e','ẽ'=>'e','ê'=>'e','ề'=>'e','ế'=>'e','ệ'=>'e','ể'=>'e','ễ'=>'e',
        'È'=>'e','É'=>'e','Ẹ'=>'e','Ẻ'=>'e','Ẽ'=>'e','Ê'=>'e','Ề'=>'e','Ế'=>'e','Ệ'=>'e','Ể'=>'e','Ễ'=>'e',
        'ì'=>'i','í'=>'i','ị'=>'i','ỉ'=>'i','ĩ'=>'i','Ì'=>'i','Í'=>'i','Ị'=>'i','Ỉ'=>'i','Ĩ'=>'i',
        'ò'=>'o','ó'=>'o','ọ'=>'o','ỏ'=>'o','õ'=>'o','ô'=>'o','ồ'=>'o','ố'=>'o','ộ'=>'o','ổ'=>'o','ỗ'=>'o','ơ'=>'o','ờ'=>'o','ớ'=>'o','ợ'=>'o','ở'=>'o','ỡ'=>'o',
        'Ò'=>'o','Ó'=>'o','Ọ'=>'o','Ỏ'=>'o','Õ'=>'o','Ô'=>'o','Ồ'=>'o','Ố'=>'o','Ộ'=>'o','Ổ'=>'o','Ỗ'=>'o','Ơ'=>'o','Ờ'=>'o','Ớ'=>'o','Ợ'=>'o','Ở'=>'o','Ỡ'=>'o',
        'ù'=>'u','ú'=>'u','ụ'=>'u','ủ'=>'u','ũ'=>'u','ư'=>'u','ừ'=>'u','ứ'=>'u','ự'=>'u','ử'=>'u','ữ'=>'u',
        'Ù'=>'u','Ú'=>'u','Ụ'=>'u','Ủ'=>'u','Ũ'=>'u','Ư'=>'u','Ừ'=>'u','Ứ'=>'u','Ự'=>'u','Ử'=>'u','Ữ'=>'u',
        'ỳ'=>'y','ý'=>'y','ỵ'=>'y','ỷ'=>'y','ỹ'=>'y','Ỳ'=>'y','Ý'=>'y','Ỵ'=>'y','Ỷ'=>'y','Ỹ'=>'y',
        'đ'=>'d','Đ'=>'d',
    ];
    $s = strtolower(strtr($s, $map));
    $s = trim((string)preg_replace('/[^a-z0-9]+/', ' ', $s));
    if ($s === '') {
        return '';
    }
    $s = (string)preg_replace('/^to\s+/', '', $s);
    $s = (string)preg_replace('/([a-z])(\d)/', '$1 $2', $s);
    $s = (string)preg_replace('/(\d)([a-z])/', '$1 $2', $s);
    $parts = preg_split('/\s+/', $s) ?: [];
    $expanded = [];
    foreach ($parts as $tok) {
        if ($tok === '') {
            continue;
        }
        $expanded[] = $tok === 'lr' ? 'laprap' : $tok;
    }
    return (string)preg_replace('/[^a-z0-9]/', '', implode('', $expanded));
}

function resolveOfficialTeamPhp(string $rawName, array $officialTeams): ?string
{
    $clean = trim($rawName);
    if ($clean === '' || count($officialTeams) === 0) {
        return null;
    }
    $nk = normKey($clean);
    foreach ($officialTeams as $t) {
        if (normKey($t) === $nk) {
            return (string)$t;
        }
    }
    $ck = canonicalTeamKeyPhp($clean);
    if ($ck === '') {
        return null;
    }
    foreach ($officialTeams as $t) {
        if (canonicalTeamKeyPhp($t) === $ck) {
            return (string)$t;
        }
    }
    return null;
}

function nowIso(): string
{
    return gmdate('Y-m-d\TH:i:s.000\Z');
}

function createInitialDb(): array
{
    return [
        'version' => 1,
        'users' => [],
        'store' => [
            'rows' => [],
            'departmentMeta' => [],
            'products' => [],
            'productGroups' => DEFAULT_PRODUCT_GROUPS,
            'subcontractorUnits' => [],
            'subcontractorManagers' => [],
            'subcontractorOrder' => [],
            'subcontractorVisibility' => [],
            'subcontractorIndustries' => [],
            'industries' => DEFAULT_INDUSTRIES,
            'depts' => DEFAULT_DEPTS,
            'industryVisibility' => [],
            'departmentReportVisibility' => [],
            'departmentOrder' => [],
            'departmentBlock' => [],
            'teamIndustryAliases' => [],
            'teamIndustries' => [],
            'deptTeams' => [],
            'deptTeamHeadcounts' => [],
            'teamPersonnel' => [],
            'productNorms' => [],
            'reportApprovals' => [],
            'reportSignatures' => [],
        ],
        'overtimePacks' => [],
        'overtimeCatalog' => null,
        'overtimeHourLevels' => [1, 2, 3, 4, 6],
        'overtimeAliases' => [],
        'overtimeSubUnits' => [],
        'overtimeHolidayConfig' => [
            'customHolidays' => [],
            'excludedFixed' => [],
            'hoursPerDay' => 8,
        ],
        'vehicleImports' => [],
        'vehicleManual' => [],
        'compareDecisions' => [],
        'auditLogs' => [],
        'chatMessages' => [],
        'uiConfig' => [],
        'userTokenVersions' => [],
    ];
}

function getPdo(): PDO
{
    global $CONFIG, $PDO_INSTANCE;
    if ($PDO_INSTANCE instanceof PDO) {
        return $PDO_INSTANCE;
    }
    $host = trim((string)($CONFIG['DB_HOST'] ?? (getenv('DB_HOST') ?: '127.0.0.1')));
    $port = (int)($CONFIG['DB_PORT'] ?? (getenv('DB_PORT') ?: 3306));
    $name = trim((string)($CONFIG['DB_NAME'] ?? (getenv('DB_NAME') ?: '')));
    $user = trim((string)($CONFIG['DB_USER'] ?? (getenv('DB_USER') ?: '')));
    $pass = (string)($CONFIG['DB_PASS'] ?? (getenv('DB_PASS') ?: ''));

    $dsn = "mysql:host={$host};port={$port};dbname={$name};charset=utf8mb4";
    try {
        $pdo = new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    } catch (PDOException) {
        sendJson(['error' => 'Không thể kết nối MySQL. Vui lòng kiểm tra DB_HOST, DB_NAME, DB_USER, DB_PASS trong config.php.'], 500);
    }

    initMysqlSchema($pdo);
    $PDO_INSTANCE = $pdo;
    return $pdo;
}

function initMysqlSchema(PDO $pdo): void
{
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `bcnc_state` (
            `state_key` VARCHAR(64) NOT NULL,
            `version` INT UNSIGNED NOT NULL DEFAULT 1,
            `payload_json` LONGTEXT NOT NULL,
            `updated_at` DATETIME NOT NULL,
            PRIMARY KEY (`state_key`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `bcnc_users` (
            `id` VARCHAR(64) NOT NULL,
            `username` VARCHAR(64) NOT NULL,
            `full_name` VARCHAR(191) NOT NULL,
            `title` VARCHAR(191) NOT NULL DEFAULT '',
            `role` VARCHAR(32) NOT NULL DEFAULT 'statistician',
            `assigned_depts_json` TEXT NOT NULL,
            `permissions_json` TEXT NOT NULL,
            `active` TINYINT(1) NOT NULL DEFAULT 1,
            `password_hash` VARCHAR(255) NOT NULL,
            `password_salt` VARCHAR(64) NOT NULL DEFAULT 'php_bcrypt',
            `created_at` VARCHAR(40) NOT NULL,
            `updated_at` VARCHAR(40) NOT NULL,
            PRIMARY KEY (`id`),
            UNIQUE KEY `uniq_bcnc_username` (`username`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `bcnc_audit_logs` (
            `id` VARCHAR(64) NOT NULL,
            `at` VARCHAR(40) NOT NULL,
            `user_id` VARCHAR(64) NOT NULL,
            `username` VARCHAR(64) NOT NULL,
            `full_name` VARCHAR(191) NOT NULL,
            `role` VARCHAR(32) NOT NULL,
            `action` VARCHAR(64) NOT NULL,
            `target_date` VARCHAR(16) DEFAULT NULL,
            `target_dept` VARCHAR(128) DEFAULT NULL,
            `summary` TEXT NOT NULL,
            PRIMARY KEY (`id`),
            KEY `idx_bcnc_audit_at` (`at`),
            KEY `idx_bcnc_audit_dept` (`target_dept`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS `bcnc_labor_daily_summary` (
            `report_date` VARCHAR(16) NOT NULL,
            `dept` VARCHAR(128) NOT NULL,
            `row_count` INT UNSIGNED NOT NULL DEFAULT 0,
            `approval_status` VARCHAR(24) NOT NULL DEFAULT 'draft',
            `updated_by` VARCHAR(191) NOT NULL DEFAULT '',
            `updated_at` VARCHAR(40) NOT NULL,
            PRIMARY KEY (`report_date`, `dept`),
            KEY `idx_bcnc_summary_date` (`report_date`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    // Seed singleton state row if missing (and auto-migrate data/bcnc-db.json if present)
    $check = $pdo->query("SELECT COUNT(*) FROM `bcnc_state` WHERE `state_key` = 'main'");
    if ((int)$check->fetchColumn() === 0) {
        $initial = loadJsonDbFile();
        $payload = $initial;
        unset($payload['users'], $payload['auditLogs']);
        $stmt = $pdo->prepare("INSERT IGNORE INTO `bcnc_state` (`state_key`, `version`, `payload_json`, `updated_at`) VALUES ('main', :ver, :payload, UTC_TIMESTAMP())");
        $stmt->execute([
            ':ver' => (int)($initial['version'] ?? 1),
            ':payload' => (string)json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        ]);
        if (count($initial['users'] ?? []) > 0 || count($initial['auditLogs'] ?? []) > 0) {
            syncMysqlTables($pdo, $initial);
        }
    }
}

function hydrateDbArrayPhp(array $parsed): array
{
    $base = createInitialDb();
    $merged = array_merge($base, $parsed);
    $rawStore = is_array($parsed['store'] ?? null) ? $parsed['store'] : [];
    $merged['store'] = array_merge($base['store'], $rawStore);
    foreach (['depts', 'industries', 'productGroups'] as $nonEmptyKey) {
        if (!is_array($merged['store'][$nonEmptyKey] ?? null) || count($merged['store'][$nonEmptyKey]) === 0) {
            $merged['store'][$nonEmptyKey] = $base['store'][$nonEmptyKey];
        }
    }
    $merged['overtimeHolidayConfig'] = array_merge(
        $base['overtimeHolidayConfig'],
        is_array($parsed['overtimeHolidayConfig'] ?? null) ? $parsed['overtimeHolidayConfig'] : []
    );
    return $merged;
}

function tryReadJsonDbFilePhp(string $path): ?array
{
    if (!is_file($path)) {
        return null;
    }
    $raw = @file_get_contents($path);
    if ($raw === false || trim($raw) === '') {
        return null;
    }
    $parsed = json_decode($raw, true);
    if (!is_array($parsed)) {
        return null;
    }
    return hydrateDbArrayPhp($parsed);
}

function loadJsonDbFile(): array
{
    $base = createInitialDb();
    if (!is_file(DB_PATH)) {
        $fromBak = tryReadJsonDbFilePhp(DB_BAK_PATH);
        if ($fromBak !== null) {
            error_log('[BCNC-Z189] Restored missing bcnc-db.json from bcnc-db.bak.json');
            return $fromBak;
        }
        return $base;
    }
    $primary = tryReadJsonDbFilePhp(DB_PATH);
    if ($primary !== null) {
        return $primary;
    }
    // Primary DB file exists but failed to read/parse: NEVER silently wipe with empty defaults!
    $quarantine = DATA_DIR . '/bcnc-db.corrupt.' . time() . '.json';
    @copy(DB_PATH, $quarantine);
    $fromBak = tryReadJsonDbFilePhp(DB_BAK_PATH);
    if ($fromBak !== null) {
        error_log('[BCNC-Z189] Auto-recovered database from bcnc-db.bak.json');
        return $fromBak;
    }
    $snapDir = DATA_DIR . '/snapshots';
    if (is_dir($snapDir)) {
        $snaps = glob($snapDir . '/snapshot-*.json') ?: [];
        rsort($snaps);
        foreach ($snaps as $snapPath) {
            $recovered = tryReadJsonDbFilePhp($snapPath);
            if ($recovered !== null) {
                error_log('[BCNC-Z189] Auto-recovered database from snapshot ' . basename($snapPath));
                return $recovered;
            }
        }
    }
    sendJson([
        'error' => 'Tệp dữ liệu hệ thống (data/bcnc-db.json) đang bị lỗi đọc hoặc hỏng định dạng. Hệ thống đã tạm dừng ghi để bảo vệ dữ liệu gốc.',
    ], 503);
}

function syncMysqlTables(PDO $pdo, array $db): void
{
    // 1. Update main state payload
    $payload = $db;
    unset($payload['users'], $payload['auditLogs']);
    $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        sendJson(['error' => 'Lỗi mã hóa dữ liệu JSON cho MySQL.'], 500);
    }
    $stmtState = $pdo->prepare("
        INSERT INTO `bcnc_state` (`state_key`, `version`, `payload_json`, `updated_at`)
        VALUES ('main', :ver, :payload, UTC_TIMESTAMP())
        ON DUPLICATE KEY UPDATE `version` = VALUES(`version`), `payload_json` = VALUES(`payload_json`), `updated_at` = UTC_TIMESTAMP()
    ");
    $stmtState->execute([
        ':ver' => (int)($db['version'] ?? 1),
        ':payload' => $json,
    ]);

    // 2. Sync bcnc_users table
    $pdo->exec("DELETE FROM `bcnc_users`");
    if (count($db['users'] ?? []) > 0) {
        $stmtUser = $pdo->prepare("
            INSERT INTO `bcnc_users`
            (`id`, `username`, `full_name`, `title`, `role`, `assigned_depts_json`, `permissions_json`, `active`, `password_hash`, `password_salt`, `created_at`, `updated_at`)
            VALUES (:id, :username, :full_name, :title, :role, :assigned_depts_json, :permissions_json, :active, :password_hash, :password_salt, :created_at, :updated_at)
        ");
        foreach ($db['users'] as $u) {
            $stmtUser->execute([
                ':id' => (string)($u['id'] ?? ''),
                ':username' => (string)($u['username'] ?? ''),
                ':full_name' => (string)($u['fullName'] ?? ''),
                ':title' => (string)($u['title'] ?? ''),
                ':role' => (string)($u['role'] ?? 'statistician'),
                ':assigned_depts_json' => (string)json_encode(array_values($u['assignedDepts'] ?? []), JSON_UNESCAPED_UNICODE),
                ':permissions_json' => (string)json_encode(asObj($u['permissions'] ?? []), JSON_UNESCAPED_UNICODE),
                ':active' => ($u['active'] ?? true) !== false ? 1 : 0,
                ':password_hash' => (string)($u['passwordHash'] ?? ''),
                ':password_salt' => (string)($u['passwordSalt'] ?? 'php_bcrypt'),
                ':created_at' => (string)($u['createdAt'] ?? nowIso()),
                ':updated_at' => (string)($u['updatedAt'] ?? nowIso()),
            ]);
        }
    }

    // 3. Sync recent bcnc_audit_logs (up to 1000 newest entries)
    $pdo->exec("DELETE FROM `bcnc_audit_logs`");
    $logs = array_slice(is_array($db['auditLogs'] ?? null) ? $db['auditLogs'] : [], 0, 1000);
    if (count($logs) > 0) {
        $stmtLog = $pdo->prepare("
            INSERT IGNORE INTO `bcnc_audit_logs`
            (`id`, `at`, `user_id`, `username`, `full_name`, `role`, `action`, `target_date`, `target_dept`, `summary`)
            VALUES (:id, :at, :user_id, :username, :full_name, :role, :action, :target_date, :target_dept, :summary)
        ");
        foreach ($logs as $log) {
            $stmtLog->execute([
                ':id' => (string)($log['id'] ?? ''),
                ':at' => (string)($log['at'] ?? nowIso()),
                ':user_id' => (string)($log['userId'] ?? ''),
                ':username' => (string)($log['username'] ?? ''),
                ':full_name' => (string)($log['fullName'] ?? ''),
                ':role' => (string)($log['role'] ?? ''),
                ':action' => (string)($log['action'] ?? ''),
                ':target_date' => isset($log['targetDate']) && $log['targetDate'] !== '' ? (string)$log['targetDate'] : null,
                ':target_dept' => isset($log['targetDept']) && $log['targetDept'] !== '' ? (string)$log['targetDept'] : null,
                ':summary' => (string)($log['summary'] ?? ''),
            ]);
        }
    }

    // 4. Sync bcnc_labor_daily_summary for convenient SQL / phpMyAdmin reporting
    $summaryMap = [];
    foreach (($db['store']['rows'] ?? []) as $r) {
        $d = (string)($r['date'] ?? '');
        $dept = (string)($r['dept'] ?? '');
        if ($d === '' || $dept === '') continue;
        $k = "{$d}|{$dept}";
        if (!isset($summaryMap[$k])) {
            $summaryMap[$k] = ['date' => $d, 'dept' => $dept, 'count' => 0];
        }
        $summaryMap[$k]['count']++;
    }
    foreach (($db['store']['reportApprovals'] ?? []) as $k => $ap) {
        $parts = explode('|', (string)$k, 2);
        if (count($parts) === 2 && !isset($summaryMap[$k])) {
            $summaryMap[$k] = ['date' => $parts[0], 'dept' => $parts[1], 'count' => 0];
        }
    }
    $pdo->exec("DELETE FROM `bcnc_labor_daily_summary`");
    if (count($summaryMap) > 0) {
        $stmtSum = $pdo->prepare("
            INSERT INTO `bcnc_labor_daily_summary`
            (`report_date`, `dept`, `row_count`, `approval_status`, `updated_by`, `updated_at`)
            VALUES (:report_date, :dept, :row_count, :approval_status, :updated_by, :updated_at)
        ");
        $approvals = is_array($db['store']['reportApprovals'] ?? null) ? $db['store']['reportApprovals'] : [];
        foreach ($summaryMap as $k => $item) {
            $ap = is_array($approvals[$k] ?? null) ? $approvals[$k] : [];
            $stmtSum->execute([
                ':report_date' => $item['date'],
                ':dept' => $item['dept'],
                ':row_count' => (int)$item['count'],
                ':approval_status' => (string)($ap['status'] ?? 'draft'),
                ':updated_by' => (string)($ap['updatedByName'] ?? ''),
                ':updated_at' => (string)($ap['updatedAt'] ?? nowIso()),
            ]);
        }
    }
}

function loadDb(): array
{
    global $USE_MYSQL;
    if (!$USE_MYSQL) {
        ensureDataDir();
        return loadJsonDbFile();
    }

    $pdo = getPdo();
    $base = createInitialDb();

    // Row-level FOR UPDATE lock inside active InnoDB transaction
    $stmt = $pdo->query("SELECT `version`, `payload_json` FROM `bcnc_state` WHERE `state_key` = 'main' FOR UPDATE");
    $row = $stmt ? $stmt->fetch() : false;
    $merged = $base;
    if (is_array($row) && isset($row['payload_json'])) {
        $rawPayload = trim((string)$row['payload_json']);
        if ($rawPayload !== '') {
            $parsed = json_decode($rawPayload, true);
            if (!is_array($parsed)) {
                sendJson([
                    'error' => 'Dữ liệu trạng thái trong MySQL (bcnc_state) bị lỗi định dạng JSON. Hệ thống đã tạm dừng để bảo vệ dữ liệu.',
                ], 503);
            }
            $merged = hydrateDbArrayPhp($parsed);
        }
        $merged['version'] = (int)($row['version'] ?? 1);
    }

    // Load users from bcnc_users
    $uStmt = $pdo->query("SELECT * FROM `bcnc_users` ORDER BY `created_at` ASC");
    $users = [];
    if ($uStmt) {
        foreach ($uStmt->fetchAll() as $u) {
            $users[] = [
                'id' => (string)$u['id'],
                'username' => (string)$u['username'],
                'fullName' => (string)$u['full_name'],
                'title' => (string)$u['title'],
                'role' => (string)$u['role'],
                'assignedDepts' => json_decode((string)$u['assigned_depts_json'], true) ?: [],
                'permissions' => json_decode((string)$u['permissions_json'], true) ?: [],
                'active' => ((int)$u['active']) === 1,
                'passwordHash' => (string)$u['password_hash'],
                'passwordSalt' => (string)$u['password_salt'],
                'createdAt' => (string)$u['created_at'],
                'updatedAt' => (string)$u['updated_at'],
            ];
        }
    }
    $merged['users'] = $users;

    // Load audit logs from bcnc_audit_logs
    $lStmt = $pdo->query("SELECT * FROM `bcnc_audit_logs` ORDER BY `at` DESC LIMIT 1000");
    $logs = [];
    if ($lStmt) {
        foreach ($lStmt->fetchAll() as $l) {
            $entry = [
                'id' => (string)$l['id'],
                'at' => (string)$l['at'],
                'userId' => (string)$l['user_id'],
                'username' => (string)$l['username'],
                'fullName' => (string)$l['full_name'],
                'role' => (string)$l['role'],
                'action' => (string)$l['action'],
                'summary' => (string)$l['summary'],
            ];
            if ($l['target_date'] !== null && $l['target_date'] !== '') {
                $entry['targetDate'] = (string)$l['target_date'];
            }
            if ($l['target_dept'] !== null && $l['target_dept'] !== '') {
                $entry['targetDept'] = (string)$l['target_dept'];
            }
            $logs[] = $entry;
        }
    }
    $merged['auditLogs'] = $logs;
    return $merged;
}

function ensureDailySnapshotPhp(array $db, bool $forceRefresh = false): void
{
    try {
        $snapDir = DATA_DIR . '/snapshots';
        if (!is_dir($snapDir)) {
            @mkdir($snapDir, 0755, true);
        }
        $vnDate = gmdate('Y-m-d', time() + 7 * 3600);
        $snapPath = $snapDir . '/snapshot-' . $vnDate . '.json';
        $needWrite = $forceRefresh
            || !is_file($snapPath)
            || (time() - (int)(@filemtime($snapPath) ?: 0)) >= SNAPSHOT_REFRESH_SEC;
        if ($needWrite) {
            $payload = [
                'format' => 'BCNC_SERVER_BACKUP_V4',
                'exportedAt' => nowIso(),
                'autoSnapshot' => true,
                'store' => $db['store'] ?? [],
                'overtimePacks' => $db['overtimePacks'] ?? [],
                'overtimeCatalog' => $db['overtimeCatalog'] ?? null,
                'overtimeHourLevels' => $db['overtimeHourLevels'] ?? [1, 2, 3, 4, 6],
                'overtimeAliases' => $db['overtimeAliases'] ?? [],
                'overtimeSubUnits' => $db['overtimeSubUnits'] ?? [],
                'overtimeHolidayConfig' => $db['overtimeHolidayConfig'] ?? ['customHolidays' => [], 'excludedFixed' => [], 'hoursPerDay' => 8],
                'vehicleImports' => $db['vehicleImports'] ?? [],
                'vehicleManual' => $db['vehicleManual'] ?? [],
                'compareDecisions' => $db['compareDecisions'] ?? [],
                'chatMessages' => $db['chatMessages'] ?? [],
                'auditLogs' => $db['auditLogs'] ?? [],
                'uiConfig' => $db['uiConfig'] ?? [],
            ];
            $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($json !== false) {
                $tmp = $snapPath . '.tmp.' . bin2hex(random_bytes(3));
                if (@file_put_contents($tmp, $json, LOCK_EX) !== false) {
                    @rename($tmp, $snapPath);
                }
            }
            $files = glob($snapDir . '/snapshot-*.json') ?: [];
            sort($files);
            while (count($files) > 20) {
                $oldest = array_shift($files);
                if (is_string($oldest) && is_file($oldest)) {
                    @unlink($oldest);
                }
            }
        }
    } catch (Throwable) {
        // Non-fatal
    }
}

function listAutoSnapshotsPhp(): array
{
    $snapDir = DATA_DIR . '/snapshots';
    if (!is_dir($snapDir)) {
        return [];
    }
    $files = glob($snapDir . '/snapshot-*.json') ?: [];
    rsort($files);
    $out = [];
    foreach ($files as $full) {
        $base = basename($full);
        if (!preg_match('/^snapshot-(\d{4}-\d{2}-\d{2})\.json$/', $base, $m)) {
            continue;
        }
        $out[] = [
            'filename' => $base,
            'date' => $m[1],
            'sizeBytes' => (int)(@filesize($full) ?: 0),
            'createdAt' => gmdate('Y-m-d\TH:i:s.000\Z', (int)(@filemtime($full) ?: time())),
        ];
    }
    return $out;
}

function resolveSnapshotPathPhp(string $filename): ?string
{
    if (!preg_match('/^snapshot-\d{4}-\d{2}-\d{2}\.json$/', $filename)) {
        return null;
    }
    $snapDir = realpath(DATA_DIR . '/snapshots');
    if ($snapDir === false) {
        return null;
    }
    $full = realpath($snapDir . DIRECTORY_SEPARATOR . $filename);
    if ($full === false || !str_starts_with($full, $snapDir . DIRECTORY_SEPARATOR) || !is_file($full)) {
        return null;
    }
    return $full;
}

function saveDb(array $db): void
{
    global $USE_MYSQL;
    if ($USE_MYSQL) {
        $pdo = getPdo();
        syncMysqlTables($pdo, $db);
        ensureDailySnapshotPhp($db);
        return;
    }

    ensureDataDir();
    // Keep rolling backup of the previous valid DB before replacing DB_PATH
    if (is_file(DB_PATH) && ((int)(@filesize(DB_PATH) ?: 0)) > 20) {
        $bakTmp = DB_BAK_PATH . '.tmp.' . bin2hex(random_bytes(3));
        if (@copy(DB_PATH, $bakTmp)) {
            @rename($bakTmp, DB_BAK_PATH);
        }
    }
    $tmp = DB_PATH . '.tmp.' . bin2hex(random_bytes(4));
    $json = json_encode($db, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        sendJson(['error' => 'Loi ma hoa du lieu JSON.'], 500);
    }
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) {
        sendJson(['error' => 'Khong the ghi du lieu vao thu muc data/. Vui long kiem tra quyen ghi tren hosting.'], 500);
    }
    if (!@rename($tmp, DB_PATH)) {
        @unlink($tmp);
        sendJson(['error' => 'Khong the cap nhat tep du lieu chinh. Vui long kiem tra quyen ghi tren hosting.'], 500);
    }
    ensureDailySnapshotPhp($db);
}

function withDbLock(callable $fn): mixed
{
    global $USE_MYSQL;
    if ($USE_MYSQL) {
        $pdo = getPdo();
        $pdo->beginTransaction();
        try {
            $result = $fn();
            commitActiveTransaction();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            error_log('[BCNC-Z189 MySQL Error] ' . $e->getMessage());
            http_response_code(500);
            echo json_encode(['error' => 'Lỗi thao tác cơ sở dữ liệu MySQL. Vui lòng kiểm tra cấu hình và quyền người dùng MySQL trong config.php.'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }

    ensureDataDir();
    $fp = @fopen(LOCK_PATH, 'c+');
    if ($fp === false) {
        return $fn();
    }
    flock($fp, LOCK_EX);
    try {
        return $fn();
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function base64UrlEncode(string $data): string
{
    return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
}

function base64UrlDecode(string $data): string|false
{
    $pad = strlen($data) % 4;
    if ($pad > 0) {
        $data .= str_repeat('=', 4 - $pad);
    }
    return base64_decode(strtr($data, '-_', '+/'), true);
}

function getUserTokenVersion(array $db, string $userId): int
{
    $map = is_array($db['userTokenVersions'] ?? null) ? $db['userTokenVersions'] : [];
    return max(1, (int)($map[$userId] ?? 1));
}

function bumpUserTokenVersion(array &$db, string $userId): int
{
    if (!is_array($db['userTokenVersions'] ?? null)) {
        $db['userTokenVersions'] = [];
    }
    $next = max(1, (int)($db['userTokenVersions'][$userId] ?? 1)) + 1;
    $db['userTokenVersions'][$userId] = $next;
    return $next;
}

function signToken(string $userId, string $secret, int $tv = 1): string
{
    $payload = base64UrlEncode((string)json_encode([
        'uid' => $userId,
        'tv' => max(1, $tv),
        'exp' => (int)(microtime(true) * 1000) + (1000 * 60 * 60 * 12),
    ], JSON_UNESCAPED_SLASHES));
    $sig = base64UrlEncode(hash_hmac('sha256', $payload, $secret, true));
    return $payload . '.' . $sig;
}

function verifyToken(string $token, string $secret): ?array
{
    $parts = explode('.', $token);
    if (count($parts) !== 2) {
        return null;
    }
    [$payload, $sig] = $parts;
    $expected = base64UrlEncode(hash_hmac('sha256', $payload, $secret, true));
    if (!hash_equals($expected, $sig)) {
        return null;
    }
    $decoded = base64UrlDecode($payload);
    if ($decoded === false) {
        return null;
    }
    $parsed = json_decode($decoded, true);
    if (!is_array($parsed) || !isset($parsed['uid'], $parsed['exp'])) {
        return null;
    }
    if ((int)(microtime(true) * 1000) > (int)$parsed['exp']) {
        return null;
    }
    return ['uid' => (string)$parsed['uid'], 'tv' => max(1, (int)($parsed['tv'] ?? 1))];
}

function setSessionCookiePhp(string $token): void
{
    header(
        'Set-Cookie: bcnc_session=' . rawurlencode($token) . '; HttpOnly; Secure; SameSite=None; Partitioned; Path=/; Max-Age=' . (60 * 60 * 12),
        false
    );
}

function clearSessionCookiePhp(): void
{
    header(
        'Set-Cookie: bcnc_session=; HttpOnly; Secure; SameSite=None; Partitioned; Path=/; Max-Age=0',
        false
    );
}

function checkLoginRateLimitPhp(string $rateKey): int
{
    $path = DATA_DIR . '/login-attempts.json';
    if (!is_file($path)) {
        return 0;
    }
    $raw = @file_get_contents($path);
    $map = is_string($raw) ? json_decode($raw, true) : null;
    if (!is_array($map) || !isset($map[$rateKey]) || !is_array($map[$rateKey])) {
        return 0;
    }
    $now = time();
    $b = $map[$rateKey];
    $lockedUntil = (int)($b['lockedUntil'] ?? 0);
    if ($lockedUntil > $now) {
        return $lockedUntil - $now;
    }
    return 0;
}

function recordLoginFailurePhp(string $rateKey): int
{
    ensureDataDir();
    $path = DATA_DIR . '/login-attempts.json';
    $raw = is_file($path) ? @file_get_contents($path) : '';
    $map = is_string($raw) ? json_decode($raw, true) : [];
    if (!is_array($map)) {
        $map = [];
    }
    $now = time();
    foreach ($map as $k => $v) {
        if (!is_array($v) || ($now - (int)($v['firstAt'] ?? 0) > 600 && (int)($v['lockedUntil'] ?? 0) <= $now)) {
            unset($map[$k]);
        }
    }
    $prev = is_array($map[$rateKey] ?? null) ? $map[$rateKey] : null;
    if ($prev === null || ($now - (int)($prev['firstAt'] ?? 0)) > 600) {
        $b = ['count' => 1, 'firstAt' => $now, 'lockedUntil' => 0];
    } else {
        $b = ['count' => (int)$prev['count'] + 1, 'firstAt' => (int)$prev['firstAt'], 'lockedUntil' => (int)($prev['lockedUntil'] ?? 0)];
    }
    if ($b['count'] >= 5) {
        $b['lockedUntil'] = $now + 300;
    }
    $map[$rateKey] = $b;
    if (count($map) > 500) {
        $map = array_slice($map, -500, null, true);
    }
    @file_put_contents($path, json_encode($map), LOCK_EX);
    return max(0, 5 - $b['count']);
}

function clearLoginFailuresPhp(string $rateKey): void
{
    $path = DATA_DIR . '/login-attempts.json';
    if (!is_file($path)) {
        return;
    }
    $raw = @file_get_contents($path);
    $map = is_string($raw) ? json_decode($raw, true) : null;
    if (is_array($map) && isset($map[$rateKey])) {
        unset($map[$rateKey]);
        @file_put_contents($path, json_encode($map), LOCK_EX);
    }
}

function hashUserPassword(string $password): array
{
    return [
        'hash' => password_hash($password, PASSWORD_DEFAULT),
        'salt' => 'php_bcrypt',
    ];
}

function verifyUserPassword(string $password, array $user): bool
{
    $storedHash = (string)($user['passwordHash'] ?? '');
    if ($storedHash === '') {
        return false;
    }
    if (str_starts_with($storedHash, '$')) {
        return password_verify($password, $storedHash);
    }
    return false;
}

function sanitizePermissions(mixed $raw, string $role): array
{
    if ($role === 'admin') {
        return ADMIN_PERMS;
    }
    $src = is_array($raw) ? $raw : [];
    $viewFactorySummary = !empty($src['viewFactorySummary']);
    $out = [];
    foreach (array_keys(ADMIN_PERMS) as $k) {
        if ($k === 'viewSubcontractorSummary' && !array_key_exists($k, $src)) {
            $out[$k] = $viewFactorySummary;
        } elseif ($k === 'viewPeriodSummary' && !array_key_exists($k, $src)) {
            $out[$k] = $viewFactorySummary;
        } elseif ($k === 'sendDirective' && !array_key_exists($k, $src)) {
            $out[$k] = ($role === 'leader' || $role === 'tcld_manager') || !empty($src['approveReports']);
        } elseif ($k === 'signLaborPreparer' && !array_key_exists($k, $src)) {
            $out[$k] = ($role === 'tcld_staff');
        } elseif ($k === 'approveLaborReport' && !array_key_exists($k, $src)) {
            $out[$k] = ($role === 'tcld_manager');
        } elseif ($k === 'signOvertimePreparer' && !array_key_exists($k, $src)) {
            $out[$k] = ($role === 'tcld_staff');
        } elseif ($k === 'approveOvertimeReport' && !array_key_exists($k, $src)) {
            $out[$k] = ($role === 'leader');
        } else {
            $out[$k] = !empty($src[$k]);
        }
    }
    return $out;
}

function toPublicUser(array $u): array
{
    return [
        'id' => (string)($u['id'] ?? ''),
        'username' => (string)($u['username'] ?? ''),
        'fullName' => (string)($u['fullName'] ?? ''),
        'title' => (string)($u['title'] ?? ''),
        'role' => (string)($u['role'] ?? 'statistician'),
        'assignedDepts' => array_values(is_array($u['assignedDepts'] ?? null) ? $u['assignedDepts'] : []),
        'permissions' => sanitizePermissions($u['permissions'] ?? [], (string)($u['role'] ?? 'statistician')),
        'active' => ($u['active'] ?? true) !== false,
        'createdAt' => (string)($u['createdAt'] ?? ''),
        'updatedAt' => (string)($u['updatedAt'] ?? ''),
    ];
}

function hasAdmin(array $u): bool
{
    $role = (string)($u['role'] ?? '');
    $perms = sanitizePermissions($u['permissions'] ?? [], $role);
    return $role === 'admin' || !empty($perms['managePermissions']);
}

function canAccessDept(array $u, string $dept): bool
{
    if (hasAdmin($u)) {
        return true;
    }
    if ($dept === '') {
        return false;
    }
    $k = normKey($dept);
    foreach (($u['assignedDepts'] ?? []) as $d) {
        if (normKey($d) === $k) {
            return true;
        }
    }
    return false;
}

function appendAudit(array &$db, array $user, string $action, string $summary, ?string $targetDate = null, ?string $targetDept = null): void
{
    $entry = [
        'id' => 'aud_' . (int)(microtime(true) * 1000) . '_' . bin2hex(random_bytes(3)),
        'at' => nowIso(),
        'userId' => (string)$user['id'],
        'username' => (string)$user['username'],
        'fullName' => (string)$user['fullName'],
        'role' => (string)$user['role'],
        'action' => $action,
        'summary' => $summary,
    ];
    if ($targetDate !== null && $targetDate !== '') {
        $entry['targetDate'] = $targetDate;
    }
    if ($targetDept !== null && $targetDept !== '') {
        $entry['targetDept'] = $targetDept;
    }
    array_unshift($db['auditLogs'], $entry);
    if (count($db['auditLogs']) > 1000) {
        $db['auditLogs'] = array_slice($db['auditLogs'], 0, 1000);
    }
}

function collectAvailableYearsPhp(array $db): array
{
    $years = [];
    $add = static function (mixed $d) use (&$years): void {
        $s = (string)$d;
        if (preg_match('/^(\d{4})-/', $s, $m)) {
            $years[$m[1]] = true;
        }
    };
    foreach (($db['store']['rows'] ?? []) as $r) {
        $add($r['date'] ?? '');
    }
    foreach (array_keys($db['store']['departmentMeta'] ?? []) as $k) {
        $add(explode('|', (string)$k)[0] ?? '');
    }
    foreach (($db['overtimePacks'] ?? []) as $p) {
        $add($p['date'] ?? '');
    }
    foreach (($db['vehicleImports'] ?? []) as $v) {
        $add($v['date'] ?? '');
    }
    foreach (array_keys($db['vehicleManual'] ?? []) as $dt) {
        $add($dt);
    }
    $years[gmdate('Y', time() + 7 * 3600)] = true;
    $list = array_keys($years);
    rsort($list);
    return $list;
}

function buildScopedState(array $db, array $user, string $yearFilter = ''): array
{
    $cleanYear = preg_match('/^\d{4}$/', $yearFilter) ? $yearFilter : '';
    $matchYear = static fn(mixed $dt): bool => $cleanYear === '' || str_starts_with((string)$dt, $cleanYear . '-');

    $role = (string)($user['role'] ?? 'statistician');
    $perms = sanitizePermissions($user['permissions'] ?? [], $role);
    $assigned = is_array($user['assignedDepts'] ?? null) ? $user['assignedDepts'] : [];
    $hasAssigned = count($assigned) > 0;
    $fullLabor = $role === 'admin'
        || !empty($perms['viewFactorySummary'])
        || (!$hasAssigned && (!empty($perms['viewDeptSummary']) || !empty($perms['viewPeriodSummary'])));
    $fullSub = $role === 'admin' || !empty($perms['viewSubcontractorSummary']);
    $fullOvertime = $role === 'admin'
        || !empty($perms['viewFactoryOvertime'])
        || (!$hasAssigned && !empty($perms['viewPeriodSummary']));
    $fullVehicle = $role === 'admin'
        || !empty($perms['viewFactorySummary'])
        || (!empty($perms['viewVehicle']) && !$hasAssigned);

    $allowedMap = [];
    foreach ($assigned as $d) {
        $allowedMap[normKey($d)] = true;
    }
    $deptAllowed = static function (?string $dept) use ($allowedMap): bool {
        if ($dept === null || $dept === '') {
            return false;
        }
        return isset($allowedMap[normKey($dept)]);
    };

    $allRows = is_array($db['store']['rows'] ?? null) ? $db['store']['rows'] : [];
    $rows = array_values(array_filter($allRows, static function ($r) use ($fullLabor, $fullSub, $deptAllowed, $matchYear): bool {
        if (!$matchYear($r['date'] ?? '')) {
            return false;
        }
        if ($fullLabor) {
            return true;
        }
        if ($fullSub && (($r['kind'] ?? '') === 'sub')) {
            return true;
        }
        return $deptAllowed((string)($r['dept'] ?? ''))
            || $deptAllowed((string)($r['managerDept'] ?? ''))
            || $deptAllowed((string)($r['sourceDept'] ?? ''));
    }));

    $departmentMeta = [];
    foreach (($db['store']['departmentMeta'] ?? []) as $k => $v) {
        $parts = explode('|', (string)$k);
        if ($matchYear($parts[0] ?? '') && ($fullLabor || (isset($parts[1]) && $deptAllowed($parts[1])))) {
            $departmentMeta[$k] = $v;
        }
    }

    $reportApprovals = [];
    foreach (($db['store']['reportApprovals'] ?? []) as $k => $v) {
        $parts = explode('|', (string)$k);
        if ($matchYear($parts[0] ?? '') && ($fullLabor || (isset($parts[1]) && $deptAllowed($parts[1])))) {
            $reportApprovals[$k] = $v;
        }
    }

    $allOt = is_array($db['overtimePacks'] ?? null) ? $db['overtimePacks'] : [];
    $overtimePacks = array_values(array_filter($allOt, static function ($p) use ($fullOvertime, $deptAllowed, $matchYear): bool {
        if (!$matchYear($p['date'] ?? '')) {
            return false;
        }
        return $fullOvertime || $deptAllowed((string)($p['department'] ?? $p['dept'] ?? ''));
    }));

    $allVeh = is_array($db['vehicleImports'] ?? null) ? $db['vehicleImports'] : [];
    $vehicleImports = array_values(array_filter($allVeh, static function ($v) use ($fullVehicle, $deptAllowed, $matchYear): bool {
        if (!$matchYear($v['date'] ?? '')) {
            return false;
        }
        return $fullVehicle || $deptAllowed((string)($v['department'] ?? ''));
    }));

    $rawVehManual = is_array($db['vehicleManual'] ?? null) ? $db['vehicleManual'] : [];
    $vehicleManual = [];
    foreach ($rawVehManual as $date => $dayVal) {
        if (!$matchYear($date) || !is_array($dayVal)) {
            continue;
        }
        if ($fullVehicle) {
            $dayVal['rows'] = asObj($dayVal['rows'] ?? []);
            $vehicleManual[$date] = $dayVal;
        } else {
            $filteredRows = [];
            foreach (($dayVal['rows'] ?? []) as $dept => $val) {
                if ($deptAllowed((string)$dept)) {
                    $filteredRows[$dept] = $val;
                }
            }
            if (count($filteredRows) > 0) {
                $copy = $dayVal;
                $copy['rows'] = asObj($filteredRows);
                $vehicleManual[$date] = $copy;
            }
        }
    }

    $allAudit = is_array($db['auditLogs'] ?? null) ? $db['auditLogs'] : [];
    $auditLogs = ($role === 'admin' || !empty($perms['viewFactorySummary']) || !empty($perms['approveReports']))
        ? array_slice($allAudit, 0, 200)
        : array_slice(array_values(array_filter($allAudit, static function ($a) use ($deptAllowed): bool {
            $td = (string)($a['targetDept'] ?? '');
            return $td === '' || $deptAllowed($td);
        })), 0, 100);

    $allChat = is_array($db['chatMessages'] ?? null) ? $db['chatMessages'] : [];
    $chatMessages = count($allChat) > 200 ? array_slice($allChat, -200) : array_values($allChat);

    $storeOut = [
        'rows' => $rows,
        'departmentMeta' => asObj($departmentMeta),
        'products' => array_values(is_array($db['store']['products'] ?? null) ? $db['store']['products'] : []),
        'productGroups' => array_values(is_array($db['store']['productGroups'] ?? null) ? $db['store']['productGroups'] : DEFAULT_PRODUCT_GROUPS),
        'subcontractorUnits' => array_values(is_array($db['store']['subcontractorUnits'] ?? null) ? $db['store']['subcontractorUnits'] : []),
        'subcontractorManagers' => asObj($db['store']['subcontractorManagers'] ?? []),
        'subcontractorOrder' => asObj($db['store']['subcontractorOrder'] ?? []),
        'subcontractorVisibility' => asObj($db['store']['subcontractorVisibility'] ?? []),
        'subcontractorIndustries' => asObj($db['store']['subcontractorIndustries'] ?? []),
        'industries' => array_values(is_array($db['store']['industries'] ?? null) ? $db['store']['industries'] : DEFAULT_INDUSTRIES),
        'depts' => array_values(is_array($db['store']['depts'] ?? null) ? $db['store']['depts'] : DEFAULT_DEPTS),
        'industryVisibility' => asObj($db['store']['industryVisibility'] ?? []),
        'departmentReportVisibility' => asObj($db['store']['departmentReportVisibility'] ?? []),
        'departmentOrder' => asObj($db['store']['departmentOrder'] ?? []),
        'departmentBlock' => asObj($db['store']['departmentBlock'] ?? []),
        'teamIndustryAliases' => asObj($db['store']['teamIndustryAliases'] ?? []),
        'teamIndustries' => asObj($db['store']['teamIndustries'] ?? []),
        'deptTeams' => asObj($db['store']['deptTeams'] ?? []),
        'deptTeamHeadcounts' => asObj($db['store']['deptTeamHeadcounts'] ?? []),
        'teamPersonnel' => asObj($db['store']['teamPersonnel'] ?? []),
        'productNorms' => asObj($db['store']['productNorms'] ?? []),
        'reportApprovals' => asObj($reportApprovals),
        'reportSignatures' => asObj($db['store']['reportSignatures'] ?? []),
    ];

    return [
        'version' => (int)($db['version'] ?? 1),
        'store' => $storeOut,
        'overtimePacks' => $overtimePacks,
        'overtimeCatalog' => $db['overtimeCatalog'] ?? null,
        'overtimeHourLevels' => array_values(is_array($db['overtimeHourLevels'] ?? null) ? $db['overtimeHourLevels'] : [1, 2, 3, 4, 6]),
        'overtimeAliases' => asObj($db['overtimeAliases'] ?? []),
        'overtimeSubUnits' => array_values(is_array($db['overtimeSubUnits'] ?? null) ? $db['overtimeSubUnits'] : []),
        'overtimeHolidayConfig' => $db['overtimeHolidayConfig'] ?? ['customHolidays' => [], 'excludedFixed' => [], 'hoursPerDay' => 8],
        'vehicleImports' => $vehicleImports,
        'vehicleManual' => asObj($vehicleManual),
        'compareDecisions' => array_values(is_array($db['compareDecisions'] ?? null) ? $db['compareDecisions'] : []),
        'auditLogs' => $auditLogs,
        'chatMessages' => $chatMessages,
        'uiConfig' => asObj($db['uiConfig'] ?? []),
        'availableYears' => collectAvailableYearsPhp($db),
        'filteredYear' => $cleanYear !== '' ? $cleanYear : 'all',
    ];
}

function getAuthHeader(): string
{
    if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
        return (string)$_SERVER['HTTP_AUTHORIZATION'];
    }
    if (!empty($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
        return (string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
    }
    if (function_exists('apache_request_headers')) {
        $headers = apache_request_headers();
        foreach ($headers as $k => $v) {
            if (strtolower((string)$k) === 'authorization') {
                return (string)$v;
            }
        }
    }
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $k => $v) {
            if (strtolower((string)$k) === 'authorization') {
                return (string)$v;
            }
        }
    }
    return '';
}

function isSameOriginOrXhrPhp(): bool
{
    $xhr = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    if ($xhr === 'xmlhttprequest') {
        return true;
    }
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $host = explode(',', (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? ''))[0];
    $host = trim($host);
    if ($origin === '' || $host === '') {
        return false;
    }
    $originHost = (string)(parse_url($origin, PHP_URL_HOST) ?? '');
    $originPort = parse_url($origin, PHP_URL_PORT);
    $originFull = $originPort ? "{$originHost}:{$originPort}" : $originHost;
    return strtolower($originFull) === strtolower($host) || strtolower($originHost) === strtolower($host);
}

function requireAuthUser(array $db, string $secret): array
{
    $header = getAuthHeader();
    $token = '';
    $fromCookie = false;
    if (str_starts_with($header, 'Bearer ')) {
        $token = trim(substr($header, 7));
    } elseif (!empty($_COOKIE['bcnc_session'])) {
        $token = trim((string)$_COOKIE['bcnc_session']);
        $fromCookie = true;
    }
    if ($token === '') {
        sendJson(['error' => 'Vui lòng đăng nhập để tiếp tục.'], 401);
    }
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($fromCookie && in_array($method, ['POST', 'PUT', 'PATCH', 'DELETE'], true) && !isSameOriginOrXhrPhp()) {
        sendJson(['error' => 'Yêu cầu không hợp lệ (kiểm tra nguồn gốc phiên).'], 403);
    }
    $payload = verifyToken($token, $secret);
    if ($payload === null) {
        sendJson(['error' => 'Phiên đăng nhập đã hết hạn, vui lòng đăng nhập lại.'], 401);
    }
    foreach (($db['users'] ?? []) as $u) {
        if ((string)($u['id'] ?? '') === $payload['uid'] && ($u['active'] ?? true) !== false) {
            $tv = getUserTokenVersion($db, (string)$u['id']);
            if ($tv !== (int)$payload['tv']) {
                sendJson(['error' => 'Phiên đăng nhập đã hết hiệu lực do mật khẩu hoặc trạng thái tài khoản vừa thay đổi.'], 401);
            }
            return $u;
        }
    }
    sendJson(['error' => 'Tài khoản không tồn tại hoặc đã bị khóa.'], 401);
}

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return [];
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : [];
}

function ensureEnvAdmin(array &$db, string $envUser, string $envPass): bool
{
    if ($envPass === '') {
        return false;
    }
    foreach ($db['users'] as $u) {
        if (strtolower((string)($u['username'] ?? '')) === $envUser) {
            return false;
        }
    }
    $now = nowIso();
    $pw = hashUserPassword($envPass);
    $db['users'][] = [
        'id' => 'usr_admin_env',
        'username' => $envUser,
        'fullName' => 'Quản trị hệ thống (Admin)',
        'title' => 'Quản trị viên',
        'role' => 'admin',
        'assignedDepts' => [],
        'permissions' => ADMIN_PERMS,
        'active' => true,
        'passwordHash' => $pw['hash'],
        'passwordSalt' => $pw['salt'],
        'createdAt' => $now,
        'updatedAt' => $now,
    ];
    return true;
}

// Resolve route path cleanly across Apache / LiteSpeed / Nginx
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$route = '';
if (isset($_GET['route']) && is_string($_GET['route']) && $_GET['route'] !== '') {
    $route = '/' . ltrim($_GET['route'], '/');
} else {
    $uriPath = (string)(parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
    $apiPos = strpos($uriPath, '/api/');
    if ($apiPos !== false) {
        $route = substr($uriPath, $apiPos);
    } else {
        $route = $uriPath;
    }
}
$route = rtrim($route, '/');

withDbLock(function () use ($method, $route, $SESSION_SECRET, $ENV_ADMIN_USERNAME, $ENV_ADMIN_PASSWORD): void {
    $db = loadDb();
    if (ensureEnvAdmin($db, $ENV_ADMIN_USERNAME, $ENV_ADMIN_PASSWORD)) {
        saveDb($db);
    }

    // 1. Health check
    if ($method === 'GET' && $route === '/api/health') {
        global $USE_MYSQL;
        sendJson([
            'ok' => true,
            'version' => (int)$db['version'],
            'runtime' => 'php-' . PHP_VERSION,
            'storage' => $USE_MYSQL ? 'mysql' : 'json',
        ]);
    }

    // 2. Auth status
    if ($method === 'GET' && $route === '/api/auth/status') {
        $hasAnyAdmin = false;
        foreach ($db['users'] as $u) {
            if (($u['role'] ?? '') === 'admin' && ($u['active'] ?? true) !== false) {
                $hasAnyAdmin = true;
                break;
            }
        }
        $needsSetup = ($ENV_ADMIN_PASSWORD === '') && !$hasAnyAdmin;
        sendJson(['needsSetup' => $needsSetup, 'hasEnvAdmin' => $ENV_ADMIN_PASSWORD !== '']);
    }

    // 3. First-run Admin bootstrap
    if ($method === 'POST' && $route === '/api/auth/setup-admin') {
        $hasAdminUser = false;
        foreach ($db['users'] as $u) {
            if (($u['role'] ?? '') === 'admin') {
                $hasAdminUser = true;
                break;
            }
        }
        if ($ENV_ADMIN_PASSWORD !== '' || $hasAdminUser) {
            sendJson(['error' => 'Hệ thống đã được khởi tạo tài khoản Quản trị viên.'], 403);
        }
        $body = readJsonBody();
        $username = strtolower(trim((string)($body['username'] ?? 'admin')));
        $fullName = trim((string)($body['fullName'] ?? 'Quản trị viên hệ thống'));
        $password = (string)($body['password'] ?? '');

        if (!preg_match('/^[a-z0-9._-]{3,32}$/', $username)) {
            sendJson(['error' => 'Tên đăng nhập từ 3-32 ký tự (chữ thường, số, ., _, -).'], 400);
        }
        if (strlen($password) < 6) {
            sendJson(['error' => 'Mật khẩu quản trị phải có tối thiểu 6 ký tự.'], 400);
        }
        $now = nowIso();
        $pw = hashUserPassword($password);
        $adminUser = [
            'id' => 'usr_' . (int)(microtime(true) * 1000),
            'username' => $username,
            'fullName' => $fullName !== '' ? $fullName : 'Quản trị viên',
            'title' => 'Quản trị hệ thống',
            'role' => 'admin',
            'assignedDepts' => [],
            'permissions' => ADMIN_PERMS,
            'active' => true,
            'passwordHash' => $pw['hash'],
            'passwordSalt' => $pw['salt'],
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        $db['users'][] = $adminUser;
        $db['version'] = (int)$db['version'] + 1;
        appendAudit($db, $adminUser, 'setup_admin', "Khởi tạo tài khoản quản trị viên đầu tiên ({$username})");
        saveDb($db);

        $token = signToken($adminUser['id'], $SESSION_SECRET, getUserTokenVersion($db, $adminUser['id']));
        setSessionCookiePhp($token);
        sendJson([
            'token' => $token,
            'user' => toPublicUser($adminUser),
        ]);
    }

    // 4. Login (with brute-force protection + HttpOnly cookie)
    if ($method === 'POST' && $route === '/api/auth/login') {
        $body = readJsonBody();
        $username = strtolower(trim((string)($body['username'] ?? '')));
        $password = (string)($body['password'] ?? '');
        if ($username === '' || $password === '') {
            sendJson(['error' => 'Vui lòng nhập đầy đủ tên đăng nhập và mật khẩu.'], 400);
        }

        $clientIp = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? 'unknown'))[0]);
        $rateKey = $clientIp . ':' . $username;
        $waitSec = checkLoginRateLimitPhp($rateKey);
        if ($waitSec > 0) {
            $mins = intdiv($waitSec, 60);
            $secs = $waitSec % 60;
            $waitText = $mins > 0 ? "{$mins} phút {$secs} giây" : "{$secs} giây";
            sendJson(['error' => "Bạn đã nhập sai mật khẩu quá 5 lần. Vui lòng thử lại sau {$waitText}."], 429);
        }

        if ($ENV_ADMIN_PASSWORD !== '' && $username === $ENV_ADMIN_USERNAME) {
            if (!hash_equals(hash('sha256', $ENV_ADMIN_PASSWORD), hash('sha256', $password))) {
                $left = recordLoginFailurePhp($rateKey);
                $msg = $left > 0
                    ? "Tên đăng nhập hoặc mật khẩu không chính xác (còn {$left} lần thử)."
                    : 'Tài khoản tạm khóa 5 phút do nhập sai quá 5 lần.';
                sendJson(['error' => $msg], 401);
            }
            $envAdmin = null;
            foreach ($db['users'] as $u) {
                if (strtolower((string)($u['username'] ?? '')) === $ENV_ADMIN_USERNAME) {
                    $envAdmin = $u;
                    break;
                }
            }
            if ($envAdmin === null) {
                sendJson(['error' => 'Không thể khởi tạo tài khoản quản trị.'], 500);
            }
            clearLoginFailuresPhp($rateKey);
            $token = signToken((string)$envAdmin['id'], $SESSION_SECRET, getUserTokenVersion($db, (string)$envAdmin['id']));
            setSessionCookiePhp($token);
            sendJson([
                'token' => $token,
                'user' => toPublicUser($envAdmin),
            ]);
        }

        $found = null;
        foreach ($db['users'] as $u) {
            if (strtolower((string)($u['username'] ?? '')) === $username) {
                $found = $u;
                break;
            }
        }
        if ($found === null || !verifyUserPassword($password, $found)) {
            $left = recordLoginFailurePhp($rateKey);
            $msg = $left > 0
                ? "Tên đăng nhập hoặc mật khẩu không chính xác (còn {$left} lần thử)."
                : 'Tài khoản tạm khóa 5 phút do nhập sai quá 5 lần.';
            sendJson(['error' => $msg], 401);
        }
        if (($found['active'] ?? true) === false) {
            sendJson(['error' => 'Tài khoản này đang bị tạm khóa. Vui lòng liên hệ Admin.'], 403);
        }
        clearLoginFailuresPhp($rateKey);
        $token = signToken((string)$found['id'], $SESSION_SECRET, getUserTokenVersion($db, (string)$found['id']));
        setSessionCookiePhp($token);
        sendJson([
            'token' => $token,
            'user' => toPublicUser($found),
        ]);
    }

    // 4b. Logout
    if ($method === 'POST' && $route === '/api/auth/logout') {
        clearSessionCookiePhp();
        sendJson(['ok' => true]);
    }

    // 5. Current user (restores session seamlessly after F5 via HttpOnly cookie)
    if ($method === 'GET' && $route === '/api/auth/me') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $freshToken = signToken((string)$user['id'], $SESSION_SECRET, getUserTokenVersion($db, (string)$user['id']));
        setSessionCookiePhp($freshToken);
        sendJson(['user' => toPublicUser($user), 'token' => $freshToken]);
    }

    // 6. Change own password (revokes other sessions + rate-limited)
    if ($method === 'POST' && $route === '/api/auth/change-password') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $rateKey = 'chpw:' . ($_SERVER['REMOTE_ADDR'] ?? 'unknown') . ':' . (string)$user['id'];
        $waitSec = checkLoginRateLimitPhp($rateKey);
        if ($waitSec > 0) {
            sendJson(['error' => "Bạn đã nhập sai mật khẩu hiện tại nhiều lần. Vui lòng thử lại sau {$waitSec} giây."], 429);
        }
        $body = readJsonBody();
        $oldPassword = (string)($body['oldPassword'] ?? '');
        $newPassword = (string)($body['newPassword'] ?? '');
        if (strlen($newPassword) < 6) {
            sendJson(['error' => 'Mật khẩu mới phải có tối thiểu 6 ký tự.'], 400);
        }
        if (!verifyUserPassword($oldPassword, $user)) {
            recordLoginFailurePhp($rateKey);
            sendJson(['error' => 'Mật khẩu hiện tại không đúng.'], 400);
        }
        clearLoginFailuresPhp($rateKey);
        $pw = hashUserPassword($newPassword);
        foreach ($db['users'] as &$u) {
            if ((string)$u['id'] === (string)$user['id']) {
                $u['passwordHash'] = $pw['hash'];
                $u['passwordSalt'] = $pw['salt'];
                $u['updatedAt'] = nowIso();
                break;
            }
        }
        unset($u);
        $newTv = bumpUserTokenVersion($db, (string)$user['id']);
        saveDb($db);
        $freshToken = signToken((string)$user['id'], $SESSION_SECRET, $newTv);
        setSessionCookiePhp($freshToken);
        sendJson(['ok' => true, 'token' => $freshToken]);
    }

    // 7. Live polling version
    if ($method === 'GET' && $route === '/api/state/version') {
        requireAuthUser($db, $SESSION_SECRET);
        sendJson(['version' => (int)$db['version']]);
    }

    // 8. Scoped full state (supports optional ?year=YYYY)
    if ($method === 'GET' && $route === '/api/state') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $year = trim((string)($_GET['year'] ?? ''));
        sendJson(buildScopedState($db, $user, $year));
    }

    // 9. Save department labor
    if ($method === 'POST' && $route === '/api/labor/department') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['enterLabor'])) {
            sendJson(['error' => 'Bạn không có quyền nhập liệu nhân công.'], 403);
        }
        $body = readJsonBody();
        $date = trim((string)($body['date'] ?? ''));
        $rawDept = trim((string)($body['dept'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $rawDept === '') {
            sendJson(['error' => 'Thiếu ngày báo cáo hoặc tên bộ phận hợp lệ.'], 400);
        }
        $matchedDept = '';
        foreach (($db['store']['depts'] ?? []) as $d) {
            if (normKey($d) === normKey($rawDept)) {
                $matchedDept = (string)$d;
                break;
            }
        }
        if ($matchedDept === '') {
            sendJson(['error' => "Đơn vị \"{$rawDept}\" chưa có trong danh mục Hệ thống. Vui lòng tạo tại menu Hệ thống trước khi nhập liệu."], 400);
        }
        $dept = $matchedDept;

        if (!canAccessDept($user, $dept)) {
            $list = implode(', ', $user['assignedDepts'] ?? []) ?: 'Chưa gán';
            sendJson(['error' => "Bạn chỉ được phép nhập liệu cho bộ phận được phân công ({$list})."], 403);
        }

        $key = "{$date}|{$dept}";
        $approval = $db['store']['reportApprovals'][$key] ?? null;
        if (is_array($approval) && ($approval['status'] ?? '') === 'locked' && ($user['role'] ?? '') !== 'admin' && empty($perms['approveReports'])) {
            sendJson(['error' => "Báo cáo {$dept} ngày {$date} đã được duyệt khóa sổ. Liên hệ Nhân viên TCLĐ hoặc Admin để mở khóa."], 403);
        }

        $incomingRows = is_array($body['rows'] ?? null) ? $body['rows'] : [];
        $hasMeta = array_key_exists('meta', $body);
        $incomingMeta = $body['meta'] ?? null;
        $mode = (string)($body['mode'] ?? 'all');
        $subUnit = trim((string)($body['subUnit'] ?? ''));
        $deptKey = normKey($dept);
        $expectedUpdatedAt = trim((string)($body['expectedUpdatedAt'] ?? ''));
        $forceOverwrite = !empty($body['forceOverwrite']);

        // Chống ghi đè đồng thời khi 2 người cùng nhập 1 phân xưởng
        if ($mode === 'factory' && !$forceOverwrite && $expectedUpdatedAt !== '') {
            $existingMeta = $db['store']['departmentMeta'][$key] ?? null;
            $curUpdatedAt = is_array($existingMeta) ? trim((string)($existingMeta['updatedAt'] ?? '')) : '';
            if ($curUpdatedAt !== '' && $curUpdatedAt !== $expectedUpdatedAt) {
                $byName = is_array($existingMeta) ? (string)($existingMeta['updatedBy'] ?? 'người dùng khác') : 'người dùng khác';
                sendJson([
                    'code' => 'CONFLICT',
                    'updatedBy' => $byName,
                    'updatedAt' => $curUpdatedAt,
                    'error' => "Dữ liệu {$dept} ngày {$date} vừa được cập nhật bởi {$byName} trong lúc bạn đang nhập. Hãy kiểm tra lại trước khi ghi đè.",
                ], 409);
            }
        }

        $officialDeptTeams = is_array($db['store']['deptTeams'][$dept] ?? null) ? $db['store']['deptTeams'][$dept] : [];

        // Kiểm tra danh mục Hệ thống & cân đối quân số phía máy chủ
        if ($mode === 'factory' && is_array($incomingMeta) && is_array($incomingMeta['excelTeams'] ?? null)) {
            foreach ($incomingMeta['excelTeams'] as $idx => $t) {
                if (!is_array($t)) {
                    continue;
                }
                $name = trim((string)($t['team'] ?? ''));
                if (count($officialDeptTeams) > 0 && $name !== '') {
                    $official = resolveOfficialTeamPhp($name, $officialDeptTeams);
                    if ($official === null) {
                        sendJson([
                            'error' => "Tổ \"{$name}\" chưa có trong danh mục Tổ sản xuất của {$dept}. Vui lòng tạo tại menu Hệ thống trước khi nhập liệu.",
                        ], 400);
                    }
                    $incomingMeta['excelTeams'][$idx]['team'] = $official;
                    $name = $official;
                }
                $displayName = $name !== '' ? $name : 'Tổ';
                $tw = (float)($t['totalWorkers'] ?? 0);
                $lv = (float)($t['leave'] ?? 0);
                $rs = (float)($t['reason'] ?? 0);
                $up = (float)($t['unpaid'] ?? 0);
                $ab = $lv + $rs + $up;
                $pv = (float)($t['pvSx'] ?? 0);
                $ct = (float)($t['hocCt'] ?? 0);
                $alloc = (float)($t['productAllocated'] ?? 0);
                if ($tw < 0 || $lv < 0 || $rs < 0 || $up < 0 || $pv < 0 || $ct < 0 || $alloc < 0) {
                    sendJson(['error' => "Tổ \"{$displayName}\" chứa số liệu âm, không thể lưu."], 400);
                }
                if ($ab > $tw + 1e-6) {
                    sendJson(['error' => "Tổ \"{$displayName}\": quân số nghỉ ({$ab}) vượt quá Tổng QS ({$tw}), không thể lưu."], 400);
                }
                $remain = $tw - $ab - $pv - $ct - $alloc;
                if (abs($remain) > 1e-6) {
                    $remainStr = $remain > 0 ? "+{$remain}" : (string)$remain;
                    sendJson([
                        'error' => "Tổ \"{$displayName}\" chưa khớp quân số: Tổng QS ({$tw}) − Nghỉ ({$ab}) − PVSX ({$pv}) − Học CT ({$ct}) − Trên SP ({$alloc}) = {$remainStr}.",
                    ], 400);
                }
            }
        } elseif ($mode === 'sub') {
            if ($subUnit !== '') {
                $matchedSub = '';
                foreach (($db['store']['subcontractorUnits'] ?? []) as $su) {
                    if (normKey((string)$su) === normKey($subUnit)) {
                        $matchedSub = (string)$su;
                        break;
                    }
                }
                if ($matchedSub === '') {
                    sendJson([
                        'error' => "Đơn vị thầu phụ \"{$subUnit}\" chưa có trong danh mục Hệ thống. Vui lòng tạo mới tại menu Hệ thống trước khi nhập liệu.",
                    ], 400);
                }
                $subUnit = $matchedSub;
                $canManageCatalog = (($user['role'] ?? '') === 'admin' || !empty($perms['manageSystem']));
                if (!$canManageCatalog) {
                    $mgr = trim((string)($db['store']['subcontractorManagers'][$matchedSub] ?? ''));
                    if ($mgr === '' || !canAccessDept($user, $mgr) || normKey($mgr) !== $deptKey) {
                        $mgrLabel = $mgr !== '' ? $mgr : 'đơn vị khác';
                        sendJson([
                            'error' => "Đơn vị thầu phụ \"{$matchedSub}\" thuộc quản lý của {$mgrLabel} — bạn không có quyền nhập số liệu.",
                        ], 403);
                    }
                }
            }
            if (count($incomingRows) > 0 && is_array($incomingRows[0])) {
                $first = $incomingRows[0];
                $worked = (float)($first['subWorked'] ?? 0);
                $pv = (float)($first['pvSx'] ?? 0);
                $ct = (float)($first['hocCt'] ?? 0);
                $totalAlloc = 0.0;
                foreach ($incomingRows as $r) {
                    if (is_array($r) && is_array($r['vals'] ?? null)) {
                        foreach ($r['vals'] as $v) {
                            $totalAlloc += (float)$v;
                        }
                    }
                }
                $remain = $worked - $pv - $ct - $totalAlloc;
                if ($worked < 0 || $pv < 0 || $ct < 0 || abs($remain) > 1e-6) {
                    $remainStr = $remain > 0 ? "+{$remain}" : (string)$remain;
                    $label = $subUnit !== '' ? $subUnit : $dept;
                    sendJson([
                        'error' => "Thầu phụ \"{$label}\" chưa khớp quân số: Đi làm ({$worked}) − PVSX ({$pv}) − Học CT ({$ct}) − Trên SP ({$totalAlloc}) = {$remainStr}.",
                    ], 400);
                }
            }
        }

        $saveNowIso = nowIso();
        $normalizedIncoming = [];
        foreach ($incomingRows as $r) {
            if (!is_array($r)) {
                continue;
            }
            $row = $r;
            $row['date'] = $date;
            $row['dept'] = $dept;
            $row['updatedAt'] = $saveNowIso;
            if (($row['kind'] ?? '') === 'factory') {
                $teamName = trim((string)($row['team'] ?? ''));
                if (count($officialDeptTeams) > 0 && $teamName !== '') {
                    $official = resolveOfficialTeamPhp($teamName, $officialDeptTeams);
                    if ($official === null) {
                        sendJson([
                            'error' => "Tổ \"{$teamName}\" chưa có trong danh mục Tổ sản xuất của {$dept}. Vui lòng tạo tại menu Hệ thống.",
                        ], 400);
                    }
                    $teamName = $official;
                }
                $row['team'] = $teamName;
                unset($row['managerDept'], $row['sourceDept']);
            } elseif (($row['kind'] ?? '') === 'sub') {
                $rawSub = trim((string)($row['sub'] ?? $row['team'] ?? $subUnit));
                $matchedSub = '';
                foreach (($db['store']['subcontractorUnits'] ?? []) as $su) {
                    if (normKey((string)$su) === normKey($rawSub)) {
                        $matchedSub = (string)$su;
                        break;
                    }
                }
                if ($matchedSub === '') {
                    sendJson([
                        'error' => "Đơn vị thầu phụ \"{$rawSub}\" chưa có trong danh mục Hệ thống. Vui lòng tạo tại menu Hệ thống.",
                    ], 400);
                }
                $row['sub'] = $matchedSub;
                $row['team'] = $matchedSub;
                $row['managerDept'] = !empty($row['managerDept']) ? $row['managerDept'] : $dept;
                $row['sourceDept'] = !empty($row['sourceDept']) ? $row['sourceDept'] : $dept;
            }
            $normalizedIncoming[] = $row;
        }

        $keptRows = [];
        foreach (($db['store']['rows'] ?? []) as $r) {
            if ((string)($r['date'] ?? '') !== $date) {
                $keptRows[] = $r;
                continue;
            }
            if ($mode === 'factory') {
                if (!(($r['kind'] ?? '') === 'factory' && normKey($r['dept'] ?? '') === $deptKey)) {
                    $keptRows[] = $r;
                }
            } elseif ($mode === 'sub') {
                $sameMgr = normKey($r['managerDept'] ?? $r['sourceDept'] ?? $r['dept'] ?? '') === $deptKey;
                if ($subUnit !== '') {
                    if (!(($r['kind'] ?? '') === 'sub' && $sameMgr && normKey($r['sub'] ?? '') === normKey($subUnit))) {
                        $keptRows[] = $r;
                    }
                } else {
                    if (!(($r['kind'] ?? '') === 'sub' && $sameMgr)) {
                        $keptRows[] = $r;
                    }
                }
            } else {
                $isDeptFactory = ($r['kind'] ?? '') === 'factory' && normKey($r['dept'] ?? '') === $deptKey;
                $isDeptSub = ($r['kind'] ?? '') === 'sub' && normKey($r['sourceDept'] ?? $r['managerDept'] ?? $r['dept'] ?? '') === $deptKey;
                if (!$isDeptFactory && !$isDeptSub) {
                    $keptRows[] = $r;
                }
            }
        }

        $db['store']['rows'] = array_merge($keptRows, $normalizedIncoming);

        if ($hasMeta && ($mode === 'factory' || $mode === 'all')) {
            if ($incomingMeta === null) {
                unset($db['store']['departmentMeta'][$key]);
            } elseif (is_array($incomingMeta)) {
                $incomingMeta['updatedBy'] = $user['fullName'];
                $incomingMeta['updatedAt'] = nowIso();
                $db['store']['departmentMeta'][$key] = $incomingMeta;
            }
        }

        // Only allow memorizing team->industry aliases; master catalogs are managed exclusively in menu Hệ thống.
        if (is_array($body['teamIndustryAliases'] ?? null)) {
            foreach ($body['teamIndustryAliases'] as $ak => $av) {
                $kk = trim((string)$ak);
                $vv = trim((string)$av);
                if ($kk !== '' && $vv !== '') {
                    $db['store']['teamIndustryAliases'][$kk] = $vv;
                }
            }
        }

        if (!isset($db['store']['reportApprovals'][$key])) {
            $db['store']['reportApprovals'][$key] = [
                'status' => 'draft',
                'updatedAt' => nowIso(),
                'updatedBy' => $user['username'],
                'updatedByName' => $user['fullName'],
            ];
        }

        $db['version'] = (int)$db['version'] + 1;
        $count = count($normalizedIncoming);
        $kindLabel = $mode === 'sub' ? "Thầu phụ {$subUnit}" : 'Nhà máy';
        appendAudit($db, $user, 'save_labor', "Lưu nhân công ({$kindLabel}) {$dept} ngày {$date} ({$count} dòng)", $date, $dept);
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 10. Delete department labor
    if ($method === 'DELETE' && $route === '/api/labor/department') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['enterLabor'])) {
            sendJson(['error' => 'Bạn không có quyền xóa dữ liệu nhân công.'], 403);
        }
        $body = readJsonBody();
        $date = trim((string)($_GET['date'] ?? $body['date'] ?? ''));
        $dept = trim((string)($_GET['dept'] ?? $body['dept'] ?? ''));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $dept === '') {
            sendJson(['error' => 'Thiếu ngày hoặc bộ phận cần xóa.'], 400);
        }
        if (!canAccessDept($user, $dept)) {
            sendJson(['error' => 'Bạn không có quyền xóa dữ liệu của bộ phận này.'], 403);
        }
        $key = "{$date}|{$dept}";
        if (($db['store']['reportApprovals'][$key]['status'] ?? '') === 'locked' && ($user['role'] ?? '') !== 'admin' && empty($perms['approveReports'])) {
            sendJson(['error' => 'Báo cáo đã khóa sổ, không thể xóa.'], 403);
        }
        $dk = normKey($dept);
        $db['store']['rows'] = array_values(array_filter($db['store']['rows'], static function ($r) use ($date, $dk): bool {
            if ((string)($r['date'] ?? '') !== $date) {
                return true;
            }
            if (normKey($r['dept'] ?? '') === $dk) {
                return false;
            }
            if (($r['kind'] ?? '') === 'sub' && normKey($r['sourceDept'] ?? $r['managerDept'] ?? '') === $dk) {
                return false;
            }
            return true;
        }));
        unset($db['store']['departmentMeta'][$key], $db['store']['reportApprovals'][$key]);
        $db['version'] = (int)$db['version'] + 1;
        appendAudit($db, $user, 'delete_labor', "Xóa dữ liệu nhân công {$dept} ngày {$date}", $date, $dept);
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 11. Dept teams & personnel
    if ($method === 'POST' && $route === '/api/dept/teams') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        $body = readJsonBody();
        $dept = trim((string)($body['dept'] ?? ''));
        if ($dept === '') {
            sendJson(['error' => 'Thiếu tên bộ phận.'], 400);
        }
        if (($user['role'] ?? '') !== 'admin' && empty($perms['manageSystem'])) {
            sendJson(['error' => 'Chỉ Quản trị viên (Admin) mới được phép tạo/sửa danh mục Tổ sản xuất.'], 403);
        }
        if (is_array($body['teams'] ?? null)) {
            $db['store']['deptTeams'][$dept] = array_values(array_unique(array_filter(array_map(static fn($t) => trim((string)$t), $body['teams']))));
        }
        if (is_array($body['deptTeamHeadcounts'] ?? null)) {
            $cleanHc = [];
            foreach ($body['deptTeamHeadcounts'] as $tn => $val) {
                $teamName = trim((string)$tn);
                if ($teamName !== '' && is_numeric($val) && (float)$val >= 0) {
                    $cleanHc[$teamName] = (float)$val;
                }
            }
            $db['store']['deptTeamHeadcounts'][$dept] = $cleanHc;
        }
        if (is_array($body['teamIndustryAliases'] ?? null)) {
            foreach ($body['teamIndustryAliases'] as $ak => $av) {
                $kk = trim((string)$ak);
                $vv = trim((string)$av);
                if ($kk !== '' && $vv !== '') {
                    $db['store']['teamIndustryAliases'][$kk] = $vv;
                }
            }
        }
        if (is_array($body['teamPersonnel'] ?? null)) {
            foreach ($body['teamPersonnel'] as $tk => $names) {
                if (is_array($names)) {
                    $db['store']['teamPersonnel'][$tk] = array_values(array_unique(array_filter(array_map(static fn($n) => trim((string)$n), $names))));
                }
            }
        }
        $db['version'] = (int)$db['version'] + 1;
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 11b. Learn product alias from Excel import
    if ($method === 'POST' && $route === '/api/labor/product-alias') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['enterLabor']) && empty($perms['manageSystem'])) {
            sendJson(['error' => 'Bạn không có quyền gán bí danh sản phẩm.'], 403);
        }
        $body = readJsonBody();
        $rawName = trim((string)($body['rawName'] ?? ''));
        $productCode = trim((string)($body['productCode'] ?? ''));
        if ($rawName === '' || $productCode === '') {
            sendJson(['error' => 'Thiếu tên sản phẩm gốc hoặc mã sản phẩm.'], 400);
        }
        $rk = normKey($rawName);
        $ck = normKey($productCode);
        foreach ($db['store']['products'] as $idx => $p) {
            if (is_array($p) && normKey($p[2] ?? '') === $ck) {
                $aliases = is_array($p[3] ?? null) ? $p[3] : [];
                $exists = false;
                foreach ($aliases as $a) {
                    if (normKey($a) === $rk) {
                        $exists = true;
                        break;
                    }
                }
                if (!$exists) {
                    $aliases[] = $rawName;
                }
                $db['store']['products'][$idx] = [$p[0] ?? '', $p[1] ?? 'Khác', $p[2] ?? '', $aliases];
            }
        }
        $db['version'] = (int)$db['version'] + 1;
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 12. Workflow approval status
    if ($method === 'POST' && $route === '/api/workflow/status') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        $body = readJsonBody();
        $date = trim((string)($body['date'] ?? ''));
        $dept = trim((string)($body['dept'] ?? ''));
        $status = trim((string)($body['status'] ?? ''));
        $note = trim((string)($body['note'] ?? ''));

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $dept === '' || !in_array($status, ['draft', 'submitted', 'locked'], true)) {
            sendJson(['error' => 'Thông tin trạng thái phê duyệt không hợp lệ.'], 400);
        }
        $isApprover = ($user['role'] ?? '') === 'admin' || !empty($perms['approveReports']);
        if ($status === 'locked' && !$isApprover) {
            sendJson(['error' => 'Chỉ Thủ trưởng hoặc Admin mới được quyền Duyệt & Khóa sổ.'], 403);
        }
        $key = "{$date}|{$dept}";
        $current = (string)($db['store']['reportApprovals'][$key]['status'] ?? 'draft');
        if ($current === 'locked' && !$isApprover) {
            sendJson(['error' => 'Chỉ Thủ trưởng hoặc Admin mới được mở khóa báo cáo đã chốt.'], 403);
        }
        if (!$isApprover && !(!empty($perms['enterLabor']) && canAccessDept($user, $dept))) {
            sendJson(['error' => 'Bạn không có quyền gửi duyệt bộ phận này.'], 403);
        }

        $db['store']['reportApprovals'][$key] = [
            'status' => $status,
            'updatedAt' => nowIso(),
            'updatedBy' => $user['username'],
            'updatedByName' => $user['fullName'],
            'note' => $note,
        ];
        $db['version'] = (int)$db['version'] + 1;
        $labels = ['draft' => 'Mở lại (Đang nhập)', 'submitted' => 'Gửi duyệt', 'locked' => 'Duyệt & Khóa sổ'];
        $noteSuffix = $note !== '' ? " ({$note})" : '';
        appendAudit($db, $user, 'workflow_status', "{$labels[$status]} báo cáo {$dept} ngày {$date}{$noteSuffix}", $date, $dept);
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 12b. Bulk workflow lock/unlock
    if ($method === 'POST' && $route === '/api/workflow/bulk-status') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        $isApprover = ($user['role'] ?? '') === 'admin' || !empty($perms['approveReports']);
        if (!$isApprover) {
            sendJson(['error' => 'Chỉ Thủ trưởng hoặc Admin mới có quyền chốt sổ hàng loạt.'], 403);
        }
        $body = readJsonBody();
        $date = trim((string)($body['date'] ?? ''));
        $status = trim((string)($body['status'] ?? ''));
        $note = trim((string)($body['note'] ?? ''));
        $depts = is_array($body['depts'] ?? null)
            ? array_values(array_filter(array_map(static fn($d) => trim((string)$d), $body['depts'])))
            : [];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !in_array($status, ['draft', 'locked'], true) || count($depts) === 0) {
            sendJson(['error' => 'Thông tin chốt sổ hàng loạt không hợp lệ.'], 400);
        }
        $now = nowIso();
        foreach ($depts as $d) {
            $db['store']['reportApprovals']["{$date}|{$d}"] = [
                'status' => $status,
                'updatedAt' => $now,
                'updatedBy' => $user['username'],
                'updatedByName' => $user['fullName'],
                'note' => $note,
            ];
        }
        $db['version'] = (int)$db['version'] + 1;
        $label = $status === 'locked' ? 'Khóa sổ hàng loạt' : 'Mở khóa hàng loạt';
        appendAudit($db, $user, 'workflow_bulk_status', "{$label} " . count($depts) . " đơn vị ngày {$date}: " . implode(', ', $depts), $date);
        saveDb($db);
        sendJson(['count' => count($depts), 'state' => buildScopedState($db, $user)]);
    }

    // 13. Save overtime pack
    if ($method === 'POST' && $route === '/api/overtime/pack') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['enterOvertime'])) {
            sendJson(['error' => 'Bạn không có quyền đăng ký thêm giờ.'], 403);
        }
        $body = readJsonBody();
        $pack = $body['pack'] ?? null;
        if (!is_array($pack) || empty($pack['date']) || empty($pack['department'])) {
            sendJson(['error' => 'Thiếu ngày hoặc bộ phận cho bản ghi thêm giờ.'], 400);
        }
        if (!canAccessDept($user, (string)$pack['department'])) {
            $list = implode(', ', $user['assignedDepts'] ?? []);
            sendJson(['error' => "Bạn chỉ được đăng ký thêm giờ cho bộ phận quản lý ({$list})."], 403);
        }

        $rawDept = trim((string)($pack['department'] ?? $pack['dept'] ?? ''));
        $isSubPack = (string)($pack['manualGroup'] ?? '') === 'sub';
        $catalogList = $isSubPack ? ($db['store']['subcontractorUnits'] ?? []) : ($db['store']['depts'] ?? []);
        $matchedDept = '';
        foreach ($catalogList as $item) {
            if (normKey((string)$item) === normKey($rawDept)) {
                $matchedDept = (string)$item;
                break;
            }
        }
        if ($matchedDept === '') {
            sendJson([
                'error' => $isSubPack
                    ? "Đơn vị thầu phụ \"{$rawDept}\" chưa có trong danh mục Hệ thống. Vui lòng chọn đúng đơn vị hoặc tạo mới tại menu Hệ thống."
                    : "Bộ phận \"{$rawDept}\" chưa có trong danh mục Hệ thống. Vui lòng chọn bộ phận hợp lệ hoặc tạo mới tại menu Hệ thống.",
            ], 400);
        }

        $cleanPack = $pack;
        $cleanDept = $matchedDept;
        $cleanPack['department'] = $cleanDept;
        $cleanPack['dept'] = $cleanDept;
        $cleanPack['id'] = !empty($pack['id']) ? (string)$pack['id'] : ('ot_' . (int)(microtime(true) * 1000) . '_' . bin2hex(random_bytes(3)));
        $cleanPack['updatedAt'] = nowIso();
        $cleanPack['updatedBy'] = $user['fullName'];

        $replaced = false;
        foreach ($db['overtimePacks'] as $idx => $p) {
            $sameId = (string)($p['id'] ?? '') === $cleanPack['id'];
            $sameComposite = (string)($p['date'] ?? '') === (string)$cleanPack['date']
                && normKey($p['department'] ?? $p['dept'] ?? '') === normKey($cleanDept)
                && (string)($p['manualGroup'] ?? $p['group'] ?? '') === (string)($cleanPack['manualGroup'] ?? $cleanPack['group'] ?? '');
            if ($sameId || $sameComposite) {
                $db['overtimePacks'][$idx] = $cleanPack;
                $replaced = true;
                break;
            }
        }
        if (!$replaced) {
            $db['overtimePacks'][] = $cleanPack;
        }
        $db['version'] = (int)$db['version'] + 1;
        appendAudit($db, $user, 'save_overtime', "Lưu đăng ký thêm giờ {$cleanDept} ngày {$cleanPack['date']}", (string)$cleanPack['date'], $cleanDept);
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 13b. Overtime settings
    if ($method === 'POST' && $route === '/api/overtime/settings') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['enterOvertime']) && empty($perms['viewFactoryOvertime']) && empty($perms['viewFactorySummary']) && empty($perms['manageSystem'])) {
            sendJson(['error' => 'Bạn không có quyền cập nhật cài đặt thêm giờ.'], 403);
        }
        $body = readJsonBody();
        if (is_array($body['overtimeHourLevels'] ?? null) && count($body['overtimeHourLevels']) > 0) {
            $lvls = array_values(array_unique(array_filter(array_map(static fn($n) => is_numeric($n) ? (float)$n : 0, $body['overtimeHourLevels']), static fn($n) => $n > 0)));
            sort($lvls);
            if (count($lvls) > 0) $db['overtimeHourLevels'] = $lvls;
        }
        if (is_array($body['overtimeAliases'] ?? null)) {
            $db['overtimeAliases'] = array_merge(is_array($db['overtimeAliases'] ?? null) ? $db['overtimeAliases'] : [], $body['overtimeAliases']);
        }
        if (is_array($body['overtimeSubUnits'] ?? null)) {
            $db['overtimeSubUnits'] = array_values(array_unique(array_filter(array_map(static fn($s) => trim((string)$s), $body['overtimeSubUnits']))));
        }
        if (is_array($body['overtimeHolidayConfig'] ?? null)) {
            $hc = $body['overtimeHolidayConfig'];
            $cur = $db['overtimeHolidayConfig'] ?? ['customHolidays' => [], 'excludedFixed' => [], 'hoursPerDay' => 8];
            $db['overtimeHolidayConfig'] = [
                'customHolidays' => is_array($hc['customHolidays'] ?? null) ? $hc['customHolidays'] : ($cur['customHolidays'] ?? []),
                'excludedFixed' => is_array($hc['excludedFixed'] ?? null) ? $hc['excludedFixed'] : ($cur['excludedFixed'] ?? []),
                'hoursPerDay' => (float)($hc['hoursPerDay'] ?? 0) > 0 ? (float)$hc['hoursPerDay'] : (float)($cur['hoursPerDay'] ?? 8),
            ];
        }
        $db['version'] = (int)$db['version'] + 1;
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 14. Delete overtime pack
    if ($method === 'DELETE' && preg_match('#^/api/overtime/pack/([^/]+)$#', $route, $m)) {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['enterOvertime'])) {
            sendJson(['error' => 'Bạn không có quyền xóa bản ghi thêm giờ.'], 403);
        }
        $targetId = urldecode($m[1]);
        $existing = null;
        foreach ($db['overtimePacks'] as $p) {
            if ((string)($p['id'] ?? '') === $targetId) {
                $existing = $p;
                break;
            }
        }
        if ($existing === null) {
            sendJson(['error' => 'Không tìm thấy bản ghi thêm giờ.'], 404);
        }
        $existingDept = (string)($existing['department'] ?? $existing['dept'] ?? '');
        if (!canAccessDept($user, $existingDept)) {
            sendJson(['error' => 'Bạn không có quyền xóa thêm giờ của bộ phận khác.'], 403);
        }
        $db['overtimePacks'] = array_values(array_filter($db['overtimePacks'], static fn($p) => (string)($p['id'] ?? '') !== $targetId));
        $db['version'] = (int)$db['version'] + 1;
        appendAudit($db, $user, 'delete_overtime', "Xóa đăng ký thêm giờ {$existingDept} ngày " . (string)($existing['date'] ?? ''), (string)($existing['date'] ?? ''), $existingDept);
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 15. Vehicle report
    if ($method === 'POST' && $route === '/api/vehicle/report') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['enterVehicle'])) {
            sendJson(['error' => 'Bạn không có quyền nhập báo xe ca.'], 403);
        }
        $body = readJsonBody();
        $type = (string)($body['type'] ?? '');
        $date = trim((string)($body['date'] ?? ''));
        $department = trim((string)($body['department'] ?? ''));
        $payload = $body['payload'] ?? null;

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            sendJson(['error' => 'Ngày báo xe không hợp lệ.'], 400);
        }
        if ($department !== '' && !canAccessDept($user, $department)) {
            sendJson(['error' => 'Bạn chỉ được nhập báo xe cho bộ phận quản lý.'], 403);
        }

        if ($type === 'import' && is_array($payload)) {
            $rawValues = is_array($payload['values'] ?? null) ? $payload['values'] : [];
            $canonicalValues = [];
            foreach ($rawValues as $deptName => $rowObj) {
                $matched = '';
                foreach (($db['store']['depts'] ?? []) as $d) {
                    if (normKey((string)$d) === normKey((string)$deptName)) {
                        $matched = (string)$d;
                        break;
                    }
                }
                if ($matched === '') {
                    sendJson([
                        'error' => "Bộ phận \"{$deptName}\" chưa có trong danh mục Hệ thống. Vui lòng đối chiếu chọn bộ phận hợp lệ trước khi lưu báo xe.",
                    ], 400);
                }
                if (!isset($canonicalValues[$matched])) {
                    $canonicalValues[$matched] = [];
                }
                if (is_array($rowObj)) {
                    foreach ($rowObj as $rk => $rv) {
                        $n = (float)$rv;
                        if ($n > 0) {
                            $canonicalValues[$matched][$rk] = (float)($canonicalValues[$matched][$rk] ?? 0) + $n;
                        }
                    }
                }
            }
            $rawHeaderDept = $department !== '' ? $department : ((string)($payload['department'] ?? 'Toàn nhà máy'));
            $matchedHeaderDept = $rawHeaderDept;
            if ($rawHeaderDept !== 'Toàn nhà máy') {
                foreach (($db['store']['depts'] ?? []) as $d) {
                    if (normKey((string)$d) === normKey($rawHeaderDept)) {
                        $matchedHeaderDept = (string)$d;
                        break;
                    }
                }
            }
            $rec = $payload;
            $rec['values'] = $canonicalValues;
            $rec['id'] = !empty($payload['id']) ? (string)$payload['id'] : ('veh_' . (int)(microtime(true) * 1000) . '_' . bin2hex(random_bytes(2)));
            $rec['date'] = $date;
            $rec['department'] = $matchedHeaderDept;
            $rec['updatedAt'] = nowIso();
            $rec['updatedBy'] = $user['fullName'];
            $db['vehicleImports'] = array_values(array_filter($db['vehicleImports'], static function ($v) use ($rec): bool {
                return !((string)($v['date'] ?? '') === $rec['date'] && normKey($v['department'] ?? '') === normKey($rec['department']) && (string)($v['source'] ?? '') === (string)($rec['source'] ?? ''));
            }));
            $db['vehicleImports'][] = $rec;
            appendAudit($db, $user, 'save_vehicle', "Nhập Excel báo xe ca ({$rec['department']}) ngày {$date}", $date, $rec['department']);
        } elseif ($type === 'manual' && $department !== '' && is_array($payload)) {
            $matchedDept = '';
            foreach (($db['store']['depts'] ?? []) as $d) {
                if (normKey((string)$d) === normKey($department)) {
                    $matchedDept = (string)$d;
                    break;
                }
            }
            if ($matchedDept === '') {
                sendJson([
                    'error' => "Bộ phận \"{$department}\" chưa có trong danh mục Hệ thống. Vui lòng tạo tại menu Hệ thống trước khi nhập báo xe.",
                ], 400);
            }
            $dayObj = is_array($db['vehicleManual'][$date] ?? null) ? $db['vehicleManual'][$date] : ['cols' => [], 'rows' => []];
            if (!is_array($dayObj['rows'] ?? null)) {
                $dayObj['rows'] = [];
            }
            if (is_array($payload['cols'] ?? null)) {
                $colMap = [];
                foreach (($dayObj['cols'] ?? []) as $c) {
                    if (is_array($c) && isset($c['route'], $c['time'])) {
                        $colMap[$c['route'] . '|' . $c['time']] = $c;
                    }
                }
                foreach ($payload['cols'] as $c) {
                    if (is_array($c) && isset($c['route'], $c['time'])) {
                        $colMap[$c['route'] . '|' . $c['time']] = $c;
                    }
                }
                $dayObj['cols'] = array_values($colMap);
            }
            $rowData = is_array($payload['row'] ?? null) ? $payload['row'] : (is_array($payload['routes'] ?? null) ? $payload['routes'] : []);
            if (count($rowData) === 0) {
                unset($dayObj['rows'][$matchedDept]);
            } else {
                $dayObj['rows'][$matchedDept] = $rowData;
            }
            $dayObj['updatedAt'] = nowIso();
            $db['vehicleManual'][$date] = $dayObj;
            appendAudit($db, $user, 'save_vehicle', "Lưu báo xe ca trực tiếp {$matchedDept} ngày {$date}", $date, $matchedDept);
        } elseif ($type === 'delete-day' && $date !== '') {
            if (($user['role'] ?? '') !== 'admin' && count($user['assignedDepts'] ?? []) > 0) {
                $allowed = [];
                foreach ($user['assignedDepts'] as $d) $allowed[normKey($d)] = true;
                $db['vehicleImports'] = array_values(array_filter($db['vehicleImports'], static fn($v) => !((string)($v['date'] ?? '') === $date && isset($allowed[normKey($v['department'] ?? '')]))));
                if (is_array($db['vehicleManual'][$date]['rows'] ?? null)) {
                    foreach (array_keys($db['vehicleManual'][$date]['rows']) as $d) {
                        if (isset($allowed[normKey($d)])) unset($db['vehicleManual'][$date]['rows'][$d]);
                    }
                }
            } else {
                $db['vehicleImports'] = array_values(array_filter($db['vehicleImports'], static fn($v) => (string)($v['date'] ?? '') !== $date));
                unset($db['vehicleManual'][$date]);
            }
            appendAudit($db, $user, 'delete_vehicle', "Xóa dữ liệu xe ca ngày {$date}", $date);
        } elseif ($type === 'delete-import' && !empty($body['id'])) {
            $delId = (string)$body['id'];
            foreach ($db['vehicleImports'] as $v) {
                if ((string)($v['id'] ?? '') === $delId && !empty($v['department']) && !canAccessDept($user, (string)$v['department'])) {
                    sendJson(['error' => 'Không có quyền xóa bản ghi xe ca của bộ phận khác.'], 403);
                }
            }
            $db['vehicleImports'] = array_values(array_filter($db['vehicleImports'], static fn($v) => (string)($v['id'] ?? '') !== $delId));
        } else {
            sendJson(['error' => 'Yêu cầu cập nhật xe ca không hợp lệ.'], 400);
        }

        $db['version'] = (int)$db['version'] + 1;
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 16. Update System catalog (supports atomic key-level storePatch to prevent concurrent overwrites)
    if ($method === 'PUT' && $route === '/api/system') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['manageSystem'])) {
            sendJson(['error' => 'Bạn không có quyền chỉnh sửa danh mục hệ thống.'], 403);
        }
        $body = readJsonBody();

        // 1. Atomic key-level storePatch (preferred)
        if (is_array($body['storePatch'] ?? null)) {
            $p = $body['storePatch'];
            $flatMapKeys = [
                'departmentOrder', 'departmentBlock',
                'subcontractorManagers', 'subcontractorOrder', 'subcontractorVisibility', 'subcontractorIndustries',
                'industryVisibility', 'teamIndustries', 'teamIndustryAliases', 'deptTeams', 'teamPersonnel', 'productNorms',
            ];
            foreach ($flatMapKeys as $mk) {
                if (isset($p[$mk]) && is_array($p[$mk])) {
                    if (!is_array($db['store'][$mk] ?? null)) {
                        $db['store'][$mk] = [];
                    }
                    foreach ($p[$mk] as $k => $v) {
                        $ks = (string)$k;
                        if ($ks === '') continue;
                        if ($v === null) {
                            unset($db['store'][$mk][$ks]);
                        } else {
                            $db['store'][$mk][$ks] = $v;
                        }
                    }
                }
            }
            if (isset($p['departmentReportVisibility']) && is_array($p['departmentReportVisibility'])) {
                if (!is_array($db['store']['departmentReportVisibility'] ?? null)) {
                    $db['store']['departmentReportVisibility'] = [];
                }
                foreach ($p['departmentReportVisibility'] as $dept => $val) {
                    $ds = (string)$dept;
                    if ($ds === '') continue;
                    if ($val === null) {
                        unset($db['store']['departmentReportVisibility'][$ds]);
                    } elseif (is_array($val)) {
                        $cur = is_array($db['store']['departmentReportVisibility'][$ds] ?? null) ? $db['store']['departmentReportVisibility'][$ds] : [];
                        $db['store']['departmentReportVisibility'][$ds] = array_merge($cur, $val);
                    }
                }
            }
            if (isset($p['deptTeamHeadcounts']) && is_array($p['deptTeamHeadcounts'])) {
                if (!is_array($db['store']['deptTeamHeadcounts'] ?? null)) {
                    $db['store']['deptTeamHeadcounts'] = [];
                }
                foreach ($p['deptTeamHeadcounts'] as $dept => $val) {
                    $ds = (string)$dept;
                    if ($ds === '') continue;
                    if ($val === null) {
                        unset($db['store']['deptTeamHeadcounts'][$ds]);
                    } elseif (is_array($val)) {
                        $cur = is_array($db['store']['deptTeamHeadcounts'][$ds] ?? null) ? $db['store']['deptTeamHeadcounts'][$ds] : [];
                        foreach ($val as $tm => $num) {
                            $ts = (string)$tm;
                            if ($ts === '') continue;
                            if ($num === null || !is_numeric($num) || (int)floor((float)$num) <= 0) {
                                unset($cur[$ts]);
                            } else {
                                $cur[$ts] = (int)floor((float)$num);
                            }
                        }
                        $db['store']['deptTeamHeadcounts'][$ds] = $cur;
                    }
                }
            }

            if (is_array($p['addDept'] ?? null)) {
                $name = trim((string)($p['addDept']['name'] ?? ''));
                if ($name !== '') {
                    $exists = false;
                    foreach (($db['store']['depts'] ?? []) as $d) {
                        if (normKey($d) === normKey($name)) { $exists = true; break; }
                    }
                    if (!$exists) $db['store']['depts'][] = $name;
                    $blk = ($p['addDept']['block'] ?? '') === 'indirect' ? 'indirect' : 'direct';
                    if (!is_array($db['store']['departmentBlock'] ?? null)) $db['store']['departmentBlock'] = [];
                    $db['store']['departmentBlock'][$name] = $blk;
                    if (is_array($p['addDept']['visibility'] ?? null)) {
                        $curVis = is_array($db['store']['departmentReportVisibility'][$name] ?? null) ? $db['store']['departmentReportVisibility'][$name] : [];
                        $db['store']['departmentReportVisibility'][$name] = array_merge($curVis, $p['addDept']['visibility']);
                    }
                }
            }
            if (is_string($p['removeDept'] ?? null) && trim($p['removeDept']) !== '') {
                $dept = trim($p['removeDept']);
                $db['store']['depts'] = array_values(array_filter($db['store']['depts'] ?? [], static fn($d) => (string)$d !== $dept));
                unset($db['store']['departmentOrder'][$dept], $db['store']['departmentReportVisibility'][$dept], $db['store']['departmentBlock'][$dept]);
            }
            if (is_array($p['addSub'] ?? null)) {
                $name = trim((string)($p['addSub']['name'] ?? ''));
                if ($name !== '') {
                    $exists = false;
                    foreach (($db['store']['subcontractorUnits'] ?? []) as $s) {
                        if (normKey($s) === normKey($name)) { $exists = true; break; }
                    }
                    if (!$exists) $db['store']['subcontractorUnits'][] = $name;
                    $mgr = trim((string)($p['addSub']['manager'] ?? ''));
                    if ($mgr !== '') $db['store']['subcontractorManagers'][$name] = $mgr;
                    if (is_numeric($p['addSub']['order'] ?? null) && (int)$p['addSub']['order'] > 0) {
                        $db['store']['subcontractorOrder'][$name] = (int)floor((float)$p['addSub']['order']);
                    }
                    if (is_array($p['addSub']['industries'] ?? null)) {
                        $cleanInds = array_values(array_filter(array_map(static fn($x) => trim((string)$x), $p['addSub']['industries'])));
                        if (count($cleanInds) > 0) {
                            $db['store']['subcontractorIndustries'][$name] = $cleanInds;
                        }
                    }
                    if (is_bool($p['addSub']['visible'] ?? null)) {
                        $db['store']['subcontractorVisibility'][$name] = $p['addSub']['visible'];
                    }
                }
            }
            if (is_string($p['removeSub'] ?? null) && trim($p['removeSub']) !== '') {
                $su = trim($p['removeSub']);
                $db['store']['subcontractorUnits'] = array_values(array_filter($db['store']['subcontractorUnits'] ?? [], static fn($x) => (string)$x !== $su));
                unset(
                    $db['store']['subcontractorManagers'][$su],
                    $db['store']['subcontractorOrder'][$su],
                    $db['store']['subcontractorVisibility'][$su],
                    $db['store']['subcontractorIndustries'][$su]
                );
            }
            if (is_array($p['addTeam'] ?? null)) {
                $dept = trim((string)($p['addTeam']['dept'] ?? ''));
                $team = trim((string)($p['addTeam']['team'] ?? ''));
                if ($dept !== '' && $team !== '') {
                    $curList = is_array($db['store']['deptTeams'][$dept] ?? null) ? array_values($db['store']['deptTeams'][$dept]) : [];
                    $exists = false;
                    foreach ($curList as $t) {
                        if (canonicalTeamKeyPhp($t) === canonicalTeamKeyPhp($team)) { $exists = true; break; }
                    }
                    if (!$exists) {
                        $curList[] = $team;
                        $db['store']['deptTeams'][$dept] = $curList;
                    }
                    $hcNum = max(0, (int)floor((float)($p['addTeam']['headcount'] ?? 0)));
                    if ($hcNum > 0) {
                        if (!is_array($db['store']['deptTeamHeadcounts'][$dept] ?? null)) {
                            $db['store']['deptTeamHeadcounts'][$dept] = [];
                        }
                        $db['store']['deptTeamHeadcounts'][$dept][$team] = $hcNum;
                    }
                    if (is_array($p['addTeam']['industries'] ?? null)) {
                        $cleanInds = array_values(array_filter(array_map(static fn($x) => trim((string)$x), $p['addTeam']['industries'])));
                        if (count($cleanInds) > 0) {
                            $tk = normKey("{$dept}|{$team}");
                            $db['store']['teamIndustries'][$tk] = $cleanInds;
                            $db['store']['teamIndustryAliases'][$tk] = $cleanInds[0];
                        }
                    }
                }
            }
            if (is_array($p['removeTeam'] ?? null)) {
                $dept = trim((string)($p['removeTeam']['dept'] ?? ''));
                $team = trim((string)($p['removeTeam']['team'] ?? ''));
                if ($dept !== '' && $team !== '') {
                    $curList = is_array($db['store']['deptTeams'][$dept] ?? null) ? $db['store']['deptTeams'][$dept] : [];
                    $db['store']['deptTeams'][$dept] = array_values(array_filter($curList, static fn($t) => (string)$t !== $team));
                    if (is_array($db['store']['deptTeamHeadcounts'][$dept] ?? null)) {
                        unset($db['store']['deptTeamHeadcounts'][$dept][$team]);
                    }
                    $tk = normKey("{$dept}|{$team}");
                    $rawTk = "{$dept}|{$team}";
                    unset($db['store']['teamIndustries'][$tk], $db['store']['teamIndustries'][$rawTk]);
                    unset($db['store']['teamIndustryAliases'][$tk], $db['store']['teamIndustryAliases'][$rawTk]);
                }
            }
            if (is_string($p['addIndustry'] ?? null) && trim($p['addIndustry']) !== '') {
                $ind = trim($p['addIndustry']);
                $exists = false;
                foreach (($db['store']['industries'] ?? []) as $i) {
                    if (normKey($i) === normKey($ind)) { $exists = true; break; }
                }
                if (!$exists) $db['store']['industries'][] = $ind;
            }
            if (is_string($p['removeIndustry'] ?? null) && trim($p['removeIndustry']) !== '') {
                $ind = trim($p['removeIndustry']);
                $db['store']['industries'] = array_values(array_filter($db['store']['industries'] ?? [], static fn($i) => (string)$i !== $ind));
            }
            if (is_string($p['addProductGroup'] ?? null) && trim($p['addProductGroup']) !== '') {
                $grp = trim($p['addProductGroup']);
                $exists = false;
                foreach (($db['store']['productGroups'] ?? []) as $g) {
                    if (normKey($g) === normKey($grp)) { $exists = true; break; }
                }
                if (!$exists) {
                    $groups = $db['store']['productGroups'] ?? [];
                    if (in_array('Cầu Niệm', $groups, true)) {
                        $filtered = array_values(array_filter($groups, static fn($g) => $g !== 'Cầu Niệm'));
                        $filtered[] = $grp;
                        $filtered[] = 'Cầu Niệm';
                        $db['store']['productGroups'] = $filtered;
                    } else {
                        $db['store']['productGroups'][] = $grp;
                    }
                }
            }
            if (is_array($p['addProduct'] ?? null)) {
                $name = trim((string)($p['addProduct']['name'] ?? ''));
                $group = trim((string)($p['addProduct']['group'] ?? 'Khác')) ?: 'Khác';
                if ($name !== '') {
                    $exists = false;
                    $maxNum = 0;
                    foreach (($db['store']['products'] ?? []) as $item) {
                        if (is_array($item) && normKey($item[0] ?? '') === normKey($name)) {
                            $exists = true;
                        }
                        if (is_array($item) && preg_match('/^SP(\d+)$/i', (string)($item[2] ?? ''), $mm)) {
                            $maxNum = max($maxNum, (int)$mm[1]);
                        }
                    }
                    if (!$exists) {
                        $code = trim((string)($p['addProduct']['code'] ?? ''));
                        if ($code === '') {
                            $code = 'SP' . str_pad((string)($maxNum + 1), 3, '0', STR_PAD_LEFT);
                        }
                        $aliases = is_array($p['addProduct']['aliases'] ?? null)
                            ? array_values(array_filter(array_map(static fn($x) => trim((string)$x), $p['addProduct']['aliases'])))
                            : [];
                        $db['store']['products'][] = [$name, $group, $code, $aliases];
                        foreach ($db['store']['rows'] as &$rRef) {
                            $vals = is_array($rRef['vals'] ?? null) ? array_values($rRef['vals']) : [];
                            $vals[] = '';
                            $rRef['vals'] = $vals;
                        }
                        unset($rRef);
                    }
                }
            }
            if (is_array($p['updateProductAliases'] ?? null)) {
                $code = trim((string)($p['updateProductAliases']['code'] ?? ''));
                $aliases = is_array($p['updateProductAliases']['aliases'] ?? null)
                    ? array_values(array_filter(array_map(static fn($x) => trim((string)$x), $p['updateProductAliases']['aliases'])))
                    : [];
                if ($code !== '') {
                    $ck = normKey($code);
                    foreach ($db['store']['products'] as $idx => $item) {
                        if (is_array($item) && normKey($item[2] ?? '') === $ck) {
                            $db['store']['products'][$idx] = [$item[0], $item[1], $item[2], $aliases];
                        }
                    }
                }
            }
            if (is_array($p['deleteProduct'] ?? null)) {
                $code = trim((string)($p['deleteProduct']['code'] ?? ''));
                $ck = normKey($code);
                $delIdx = -1;
                foreach (($db['store']['products'] ?? []) as $idx => $item) {
                    if (is_array($item) && normKey($item[2] ?? '') === $ck) {
                        $delIdx = (int)$idx;
                        break;
                    }
                }
                if ($delIdx >= 0) {
                    array_splice($db['store']['products'], $delIdx, 1);
                    foreach ($db['store']['rows'] as &$rRef) {
                        $vals = is_array($rRef['vals'] ?? null) ? array_values($rRef['vals']) : [];
                        if (isset($vals[$delIdx])) {
                            array_splice($vals, $delIdx, 1);
                        }
                        $rRef['vals'] = $vals;
                    }
                    unset($rRef);
                }
            }
        }

        // 2. Legacy full-field store update (used for catalog JSON import / settings)
        $allowFullReplace = ($body['allowFullReplace'] ?? false) === true;
        if (is_array($body['store'] ?? null)) {
            $s = $body['store'];
            $keys = [
                'depts', 'industries', 'productGroups', 'products', 'subcontractorUnits',
                'subcontractorManagers', 'subcontractorOrder', 'subcontractorVisibility', 'subcontractorIndustries',
                'industryVisibility', 'departmentReportVisibility',
                'departmentOrder', 'departmentBlock', 'teamIndustryAliases', 'teamIndustries',
                'deptTeams', 'deptTeamHeadcounts', 'teamPersonnel', 'productNorms',
            ];
            if ($allowFullReplace) {
                $keys[] = 'rows';
                $keys[] = 'departmentMeta';
            }
            foreach ($keys as $k) {
                if (array_key_exists($k, $s) && is_array($s[$k])) {
                    $db['store'][$k] = $s[$k];
                }
            }
        }
        if (is_array($body['overtimeHourLevels'] ?? null)) $db['overtimeHourLevels'] = $body['overtimeHourLevels'];
        if (is_array($body['overtimeHolidayConfig'] ?? null)) $db['overtimeHolidayConfig'] = $body['overtimeHolidayConfig'];
        if (is_array($body['overtimeAliases'] ?? null)) $db['overtimeAliases'] = $body['overtimeAliases'];
        if (is_array($body['overtimeSubUnits'] ?? null)) $db['overtimeSubUnits'] = $body['overtimeSubUnits'];
        if ($allowFullReplace) {
            if (is_array($body['overtimePacks'] ?? null)) $db['overtimePacks'] = $body['overtimePacks'];
            if (is_array($body['vehicleImports'] ?? null)) $db['vehicleImports'] = $body['vehicleImports'];
            if (is_array($body['vehicleManual'] ?? null)) $db['vehicleManual'] = $body['vehicleManual'];
        }

        $db['version'] = (int)$db['version'] + 1;
        appendAudit($db, $user, 'update_system', (string)($body['auditSummary'] ?? 'Cập nhật cấu hình danh mục hệ thống'));
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 16b. Atomic server-side entity rename / merge / team move across ALL years & ALL maps
    if ($method === 'POST' && $route === '/api/system/rename-entity') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['manageSystem'])) {
            sendJson(['error' => 'Bạn không có quyền đổi tên hoặc gộp danh mục hệ thống.'], 403);
        }
        $body = readJsonBody();
        $entityType = trim((string)($body['entityType'] ?? ''));
        $mode = trim((string)($body['mode'] ?? 'rename'));
        $oldName = trim((string)($body['oldName'] ?? ''));
        $newName = trim((string)($body['newName'] ?? ''));
        $dept = trim((string)($body['dept'] ?? ''));
        $targetDept = trim((string)($body['targetDept'] ?? ''));

        $migrateTeamMap = static function (array &$map, string $fromDept, string $fromTeam, string $toDept, string $toTeam): void {
            $oldNorm = normKey("{$fromDept}|{$fromTeam}");
            $oldRaw = "{$fromDept}|{$fromTeam}";
            $newNorm = normKey("{$toDept}|{$toTeam}");
            if ($newNorm === '') return;
            $hasVal = array_key_exists($oldNorm, $map) || array_key_exists($oldRaw, $map);
            $val = array_key_exists($oldNorm, $map) ? $map[$oldNorm] : ($map[$oldRaw] ?? null);
            if ($hasVal && !array_key_exists($newNorm, $map)) {
                $map[$newNorm] = $val;
            }
            if ($oldNorm !== $newNorm) unset($map[$oldNorm]);
            if ($oldRaw !== $newNorm) unset($map[$oldRaw]);
        };

        if ($entityType === 'dept' && ($mode === 'rename' || $mode === 'merge')) {
            if ($oldName === '' || $newName === '' || $oldName === $newName) {
                sendJson(['error' => 'Tên bộ phận cũ hoặc mới không hợp lệ.'], 400);
            }
            if ($mode === 'rename') {
                foreach (($db['store']['depts'] ?? []) as $d) {
                    if ((string)$d !== $oldName && normKey($d) === normKey($newName)) {
                        sendJson(['error' => "Tên bộ phận \"{$newName}\" đã tồn tại."], 409);
                    }
                }
            }
            $ok = normKey($oldName);
            if ($mode === 'rename') {
                $db['store']['depts'] = array_values(array_map(
                    static fn($d) => normKey($d) === $ok ? $newName : $d,
                    $db['store']['depts'] ?? []
                ));
            }
            foreach ($db['store']['rows'] as &$r) {
                if (($r['kind'] ?? '') === 'factory' && normKey($r['dept'] ?? '') === $ok) $r['dept'] = $newName;
                if (!empty($r['sourceDept']) && normKey($r['sourceDept']) === $ok) $r['sourceDept'] = $newName;
                if (!empty($r['managerDept']) && normKey($r['managerDept']) === $ok) $r['managerDept'] = $newName;
            }
            unset($r);

            $nextMeta = [];
            foreach (($db['store']['departmentMeta'] ?? []) as $k => $v) {
                $pos = strpos((string)$k, '|');
                if ($pos !== false) {
                    $dt = substr((string)$k, 0, $pos);
                    $dp = substr((string)$k, $pos + 1);
                    if (normKey($dp) === $ok) {
                        $tk = "{$dt}|{$newName}";
                        if (!isset($nextMeta[$tk])) $nextMeta[$tk] = $v;
                        continue;
                    }
                }
                $nextMeta[(string)$k] = $v;
            }
            $db['store']['departmentMeta'] = $nextMeta;

            $nextApprovals = [];
            foreach (($db['store']['reportApprovals'] ?? []) as $k => $v) {
                $pos = strpos((string)$k, '|');
                if ($pos !== false) {
                    $dt = substr((string)$k, 0, $pos);
                    $dp = substr((string)$k, $pos + 1);
                    if (normKey($dp) === $ok) {
                        $tk = "{$dt}|{$newName}";
                        if (!isset($nextApprovals[$tk])) $nextApprovals[$tk] = $v;
                        continue;
                    }
                }
                $nextApprovals[(string)$k] = $v;
            }
            $db['store']['reportApprovals'] = $nextApprovals;

            foreach (($db['store']['subcontractorManagers'] ?? []) as $su => $mgr) {
                if (normKey($mgr) === $ok) {
                    $db['store']['subcontractorManagers'][$su] = $newName;
                }
            }

            if ($mode === 'rename') {
                foreach (['departmentOrder', 'departmentReportVisibility', 'departmentBlock', 'deptTeamHeadcounts'] as $mk) {
                    if (isset($db['store'][$mk][$oldName])) {
                        $db['store'][$mk][$newName] = $db['store'][$mk][$oldName];
                        unset($db['store'][$mk][$oldName]);
                    }
                }
                if (isset($db['store']['deptTeams'][$oldName])) {
                    $oldTeams = is_array($db['store']['deptTeams'][$oldName]) ? $db['store']['deptTeams'][$oldName] : [];
                    $db['store']['deptTeams'][$newName] = $oldTeams;
                    unset($db['store']['deptTeams'][$oldName]);
                    if (!is_array($db['store']['teamIndustries'] ?? null)) $db['store']['teamIndustries'] = [];
                    if (!is_array($db['store']['teamIndustryAliases'] ?? null)) $db['store']['teamIndustryAliases'] = [];
                    foreach ($oldTeams as $tm) {
                        $migrateTeamMap($db['store']['teamIndustries'], $oldName, (string)$tm, $newName, (string)$tm);
                        $migrateTeamMap($db['store']['teamIndustryAliases'], $oldName, (string)$tm, $newName, (string)$tm);
                    }
                }
                foreach ($db['users'] as &$uRef) {
                    if (is_array($uRef['assignedDepts'] ?? null)) {
                        $uRef['assignedDepts'] = array_values(array_map(
                            static fn($d) => normKey($d) === $ok ? $newName : $d,
                            $uRef['assignedDepts']
                        ));
                    }
                }
                unset($uRef);
            }

            $targetBlk = $db['store']['departmentBlock'][$newName] ?? null;
            foreach ($db['overtimePacks'] as &$pRef) {
                if (($pRef['manualGroup'] ?? '') === 'sub') continue;
                $d = (string)($pRef['department'] ?? $pRef['dept'] ?? '');
                if (normKey($d) !== $ok) continue;
                $pRef['department'] = $newName;
                $pRef['dept'] = $newName;
                if ($mode === 'merge' && is_string($targetBlk) && $targetBlk !== '') {
                    $pRef['manualGroup'] = $targetBlk;
                }
            }
            unset($pRef);

            foreach ($db['vehicleImports'] as &$impRef) {
                $nextVals = [];
                foreach (($impRef['values'] ?? []) as $d => $v) {
                    $dest = normKey($d) === $ok ? $newName : (string)$d;
                    if (!isset($nextVals[$dest])) {
                        $nextVals[$dest] = is_array($v) ? $v : [];
                    } elseif (is_array($v)) {
                        foreach ($v as $ck => $num) {
                            $nextVals[$dest][$ck] = (float)($nextVals[$dest][$ck] ?? 0) + (float)$num;
                        }
                    }
                }
                if (normKey($impRef['department'] ?? '') === $ok) {
                    $impRef['department'] = $newName;
                }
                $impRef['values'] = $nextVals;
            }
            unset($impRef);

            foreach ($db['vehicleManual'] as $dt => $day) {
                $nextR = [];
                foreach (($day['rows'] ?? []) as $d => $v) {
                    $dest = normKey($d) === $ok ? $newName : (string)$d;
                    if (!isset($nextR[$dest])) {
                        $nextR[$dest] = is_array($v) ? $v : [];
                    } elseif (is_array($v)) {
                        foreach ($v as $ck => $num) {
                            $nextR[$dest][$ck] = (float)($nextR[$dest][$ck] ?? 0) + (float)$num;
                        }
                    }
                }
                $day['rows'] = $nextR;
                $db['vehicleManual'][$dt] = $day;
            }

            $db['version'] = (int)$db['version'] + 1;
            $summary = $mode === 'merge'
                ? "Gộp bộ phận ngoài danh mục \"{$oldName}\" vào \"{$newName}\" trên toàn hệ thống"
                : "Đổi tên đơn vị \"{$oldName}\" → \"{$newName}\" trên toàn hệ thống";
            appendAudit($db, $user, 'update_system', $summary);
            saveDb($db);
            sendJson(buildScopedState($db, $user));
        }

        if ($entityType === 'sub' && $mode === 'rename') {
            if ($oldName === '' || $newName === '' || $oldName === $newName) {
                sendJson(['error' => 'Tên đơn vị thầu phụ không hợp lệ.'], 400);
            }
            foreach (($db['store']['subcontractorUnits'] ?? []) as $s) {
                if ((string)$s !== $oldName && normKey($s) === normKey($newName)) {
                    sendJson(['error' => "Đơn vị thầu phụ \"{$newName}\" đã tồn tại."], 409);
                }
            }
            $ok = normKey($oldName);
            $db['store']['subcontractorUnits'] = array_values(array_map(
                static fn($s) => (string)$s === $oldName ? $newName : $s,
                $db['store']['subcontractorUnits'] ?? []
            ));
            foreach (['subcontractorManagers', 'subcontractorOrder', 'subcontractorVisibility', 'subcontractorIndustries'] as $mk) {
                if (isset($db['store'][$mk][$oldName])) {
                    $db['store'][$mk][$newName] = $db['store'][$mk][$oldName];
                    unset($db['store'][$mk][$oldName]);
                }
            }
            foreach ($db['store']['rows'] as &$r) {
                if (($r['kind'] ?? '') === 'sub' && normKey($r['sub'] ?? '') === $ok) {
                    $r['sub'] = $newName;
                    if (normKey($r['team'] ?? '') === $ok) $r['team'] = $newName;
                }
            }
            unset($r);
            foreach ($db['overtimePacks'] as &$pRef) {
                if (($pRef['manualGroup'] ?? '') !== 'sub') continue;
                $d = (string)($pRef['department'] ?? $pRef['dept'] ?? '');
                if (normKey($d) === $ok) {
                    $pRef['department'] = $newName;
                    $pRef['dept'] = $newName;
                }
            }
            unset($pRef);

            $db['version'] = (int)$db['version'] + 1;
            appendAudit($db, $user, 'update_system', "Đổi tên thầu phụ \"{$oldName}\" → \"{$newName}\"");
            saveDb($db);
            sendJson(buildScopedState($db, $user));
        }

        if ($entityType === 'team' && $mode === 'rename') {
            if ($dept === '' || $oldName === '' || $newName === '' || $oldName === $newName) {
                sendJson(['error' => 'Thông tin đổi tên tổ sản xuất không hợp lệ.'], 400);
            }
            $list = is_array($db['store']['deptTeams'][$dept] ?? null) ? $db['store']['deptTeams'][$dept] : [];
            foreach ($list as $t) {
                if ((string)$t !== $oldName && canonicalTeamKeyPhp($t) === canonicalTeamKeyPhp($newName)) {
                    sendJson(['error' => "Tên tổ \"{$newName}\" đã tồn tại trong {$dept}."], 409);
                }
            }
            $db['store']['deptTeams'][$dept] = array_values(array_map(
                static fn($t) => (string)$t === $oldName ? $newName : $t,
                $list
            ));
            if (isset($db['store']['deptTeamHeadcounts'][$dept][$oldName])) {
                $db['store']['deptTeamHeadcounts'][$dept][$newName] = $db['store']['deptTeamHeadcounts'][$dept][$oldName];
                unset($db['store']['deptTeamHeadcounts'][$dept][$oldName]);
            }
            if (!is_array($db['store']['teamIndustries'] ?? null)) $db['store']['teamIndustries'] = [];
            if (!is_array($db['store']['teamIndustryAliases'] ?? null)) $db['store']['teamIndustryAliases'] = [];
            $migrateTeamMap($db['store']['teamIndustries'], $dept, $oldName, $dept, $newName);
            $migrateTeamMap($db['store']['teamIndustryAliases'], $dept, $oldName, $dept, $newName);

            $db['version'] = (int)$db['version'] + 1;
            appendAudit($db, $user, 'update_system', "Đổi tên tổ \"{$oldName}\" → \"{$newName}\" ({$dept})");
            saveDb($db);
            sendJson(buildScopedState($db, $user));
        }

        if ($entityType === 'team' && $mode === 'move_team') {
            if ($dept === '' || $targetDept === '' || $oldName === '' || $dept === $targetDept) {
                sendJson(['error' => 'Thông tin chuyển tổ sản xuất không hợp lệ.'], 400);
            }
            $targetList = is_array($db['store']['deptTeams'][$targetDept] ?? null) ? array_values($db['store']['deptTeams'][$targetDept]) : [];
            foreach ($targetList as $t) {
                if (canonicalTeamKeyPhp($t) === canonicalTeamKeyPhp($oldName)) {
                    sendJson(['error' => "Đơn vị {$targetDept} đã có tổ \"{$oldName}\"."], 409);
                }
            }
            $srcList = is_array($db['store']['deptTeams'][$dept] ?? null) ? $db['store']['deptTeams'][$dept] : [];
            $db['store']['deptTeams'][$dept] = array_values(array_filter($srcList, static fn($t) => (string)$t !== $oldName));
            $targetList[] = $oldName;
            $db['store']['deptTeams'][$targetDept] = $targetList;
            if (isset($db['store']['deptTeamHeadcounts'][$dept][$oldName])) {
                if (!is_array($db['store']['deptTeamHeadcounts'][$targetDept] ?? null)) {
                    $db['store']['deptTeamHeadcounts'][$targetDept] = [];
                }
                $db['store']['deptTeamHeadcounts'][$targetDept][$oldName] = $db['store']['deptTeamHeadcounts'][$dept][$oldName];
                unset($db['store']['deptTeamHeadcounts'][$dept][$oldName]);
            }
            if (!is_array($db['store']['teamIndustries'] ?? null)) $db['store']['teamIndustries'] = [];
            if (!is_array($db['store']['teamIndustryAliases'] ?? null)) $db['store']['teamIndustryAliases'] = [];
            $migrateTeamMap($db['store']['teamIndustries'], $dept, $oldName, $targetDept, $oldName);
            $migrateTeamMap($db['store']['teamIndustryAliases'], $dept, $oldName, $targetDept, $oldName);

            $db['version'] = (int)$db['version'] + 1;
            appendAudit($db, $user, 'update_system', "Chuyển tổ \"{$oldName}\" từ {$dept} sang {$targetDept}");
            saveDb($db);
            sendJson(buildScopedState($db, $user));
        }

        sendJson(['error' => 'Loại thao tác đổi tên/gộp danh mục không được hỗ trợ.'], 400);
    }

    // 17. Storage backup (always export FULL unfiltered store so no year/department is ever dropped)
    if ($method === 'GET' && $route === '/api/storage/backup') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['manageStorage'])) {
            sendJson(['error' => 'Bạn không có quyền sao lưu toàn hệ thống.'], 403);
        }
        $st = $db['store'] ?? [];
        $fullStore = [
            'rows' => array_values(is_array($st['rows'] ?? null) ? $st['rows'] : []),
            'departmentMeta' => asObj($st['departmentMeta'] ?? []),
            'products' => array_values(is_array($st['products'] ?? null) ? $st['products'] : []),
            'productGroups' => array_values(is_array($st['productGroups'] ?? null) ? $st['productGroups'] : DEFAULT_PRODUCT_GROUPS),
            'subcontractorUnits' => array_values(is_array($st['subcontractorUnits'] ?? null) ? $st['subcontractorUnits'] : []),
            'subcontractorManagers' => asObj($st['subcontractorManagers'] ?? []),
            'subcontractorOrder' => asObj($st['subcontractorOrder'] ?? []),
            'subcontractorVisibility' => asObj($st['subcontractorVisibility'] ?? []),
            'subcontractorIndustries' => asObj($st['subcontractorIndustries'] ?? []),
            'industries' => array_values(is_array($st['industries'] ?? null) ? $st['industries'] : DEFAULT_INDUSTRIES),
            'depts' => array_values(is_array($st['depts'] ?? null) ? $st['depts'] : DEFAULT_DEPTS),
            'industryVisibility' => asObj($st['industryVisibility'] ?? []),
            'departmentReportVisibility' => asObj($st['departmentReportVisibility'] ?? []),
            'departmentOrder' => asObj($st['departmentOrder'] ?? []),
            'departmentBlock' => asObj($st['departmentBlock'] ?? []),
            'teamIndustryAliases' => asObj($st['teamIndustryAliases'] ?? []),
            'teamIndustries' => asObj($st['teamIndustries'] ?? []),
            'deptTeams' => asObj($st['deptTeams'] ?? []),
            'deptTeamHeadcounts' => asObj($st['deptTeamHeadcounts'] ?? []),
            'teamPersonnel' => asObj($st['teamPersonnel'] ?? []),
            'productNorms' => asObj($st['productNorms'] ?? []),
            'reportApprovals' => asObj($st['reportApprovals'] ?? []),
            'reportSignatures' => asObj($st['reportSignatures'] ?? []),
        ];
        $payload = array_merge([
            'format' => 'BCNC_FULL_BACKUP_V4',
            'exportedAt' => nowIso(),
        ], $fullStore, [
            'overtime' => [
                'packs' => $db['overtimePacks'],
                'catalog' => $db['overtimeCatalog'],
                'manualUnits' => [
                    'indirect' => $db['store']['depts'],
                    'direct' => $db['store']['depts'],
                    'sub' => $db['overtimeSubUnits'],
                ],
                'hourLevels' => $db['overtimeHourLevels'],
                'productAliases' => asObj($db['overtimeAliases']),
                'holidayConfig' => $db['overtimeHolidayConfig'],
            ],
            'compareDecisions' => $db['compareDecisions'],
            'vehicle' => [
                'imports' => $db['vehicleImports'],
                'manual' => asObj($db['vehicleManual']),
            ],
            'chatMessages' => $db['chatMessages'] ?? [],
            'auditLogs' => $db['auditLogs'] ?? [],
            'uiConfig' => asObj($db['uiConfig'] ?? []),
        ]);
        if (($user['role'] ?? '') === 'admin') {
            $payload['users'] = $db['users'] ?? [];
        }
        sendJson($payload);
    }

    // 18. Storage restore
    if ($method === 'POST' && $route === '/api/storage/restore') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['manageStorage'])) {
            sendJson(['error' => 'Bạn không có quyền khôi phục dữ liệu.'], 403);
        }
        $raw = readJsonBody();
        if ($raw === []) {
            sendJson(['error' => 'Nội dung file sao lưu không hợp lệ.'], 400);
        }
        // Always capture a fresh pre-restore snapshot before modifying current DB
        ensureDailySnapshotPhp($db, true);

        $mainObj = $raw;
        if (($raw['format'] ?? '') === 'BCNC_LOCAL_BACKUP_V2_FULL' && is_array($raw['localStorage'] ?? null)) {
            $ls = $raw['localStorage'];
            $parseKey = static function (string $k, mixed $fb) use ($ls) {
                if (!isset($ls[$k]) || !is_string($ls[$k])) return $fb;
                $dec = json_decode($ls[$k], true);
                return $dec !== null ? $dec : $fb;
            };
            $mainObj = $parseKey('bcnc_input_v3', []);
            $db['overtimePacks'] = $parseKey('BCNC_MASTER_OVERTIME_V1', []);
            $db['overtimeCatalog'] = $parseKey('BCNC_OVERTIME_CATALOG_V1', null);
            $db['overtimeHourLevels'] = $parseKey('BCNC_OVERTIME_HOUR_LEVELS_V1', [1, 2, 3, 4, 6]);
            $db['overtimeAliases'] = $parseKey('BCNC_OVERTIME_PRODUCT_ALIASES_V1', []);
            $db['vehicleImports'] = $parseKey('master_vehicle_imports_v1', []);
            $db['vehicleManual'] = $parseKey('master_vehicle_manual_v1', []);
        } elseif (is_array($raw['store'] ?? null)) {
            $mainObj = $raw['store'];
        }

        $freshStore = createInitialDb()['store'];
        $storeKeys = [
            'rows', 'departmentMeta', 'products', 'subcontractorUnits', 'subcontractorManagers',
            'subcontractorOrder', 'subcontractorVisibility', 'subcontractorIndustries',
            'industryVisibility', 'departmentReportVisibility', 'departmentOrder', 'departmentBlock',
            'teamIndustryAliases', 'teamIndustries', 'deptTeams', 'deptTeamHeadcounts', 'teamPersonnel',
            'productNorms', 'reportApprovals', 'reportSignatures',
        ];
        foreach ($storeKeys as $k) {
            if (isset($mainObj[$k]) && is_array($mainObj[$k])) {
                $freshStore[$k] = $mainObj[$k];
            }
        }
        foreach (['productGroups', 'industries', 'depts'] as $nonEmptyKey) {
            if (isset($mainObj[$nonEmptyKey]) && is_array($mainObj[$nonEmptyKey]) && count($mainObj[$nonEmptyKey]) > 0) {
                $freshStore[$nonEmptyKey] = $mainObj[$nonEmptyKey];
            }
        }
        $db['store'] = $freshStore;

        if (is_array($raw['overtime'] ?? null)) {
            $ot = $raw['overtime'];
            if (is_array($ot['packs'] ?? null)) $db['overtimePacks'] = $ot['packs'];
            if (is_array($ot['catalog'] ?? null)) $db['overtimeCatalog'] = $ot['catalog'];
            if (is_array($ot['hourLevels'] ?? null) && count($ot['hourLevels']) > 0) $db['overtimeHourLevels'] = $ot['hourLevels'];
            if (is_array($ot['productAliases'] ?? null)) $db['overtimeAliases'] = $ot['productAliases'];
            if (is_array($ot['manualUnits']['sub'] ?? null)) $db['overtimeSubUnits'] = $ot['manualUnits']['sub'];
            if (is_array($ot['holidayConfig'] ?? null)) {
                $hc = $ot['holidayConfig'];
                $db['overtimeHolidayConfig'] = [
                    'customHolidays' => is_array($hc['customHolidays'] ?? null) ? $hc['customHolidays'] : [],
                    'excludedFixed' => is_array($hc['excludedFixed'] ?? null) ? $hc['excludedFixed'] : [],
                    'hoursPerDay' => (float)($hc['hoursPerDay'] ?? 8) > 0 ? (float)$hc['hoursPerDay'] : 8,
                ];
            }
        } else {
            if (is_array($raw['overtimePacks'] ?? null)) $db['overtimePacks'] = $raw['overtimePacks'];
            if (is_array($raw['overtimeHourLevels'] ?? null) && count($raw['overtimeHourLevels']) > 0) $db['overtimeHourLevels'] = $raw['overtimeHourLevels'];
            if (is_array($raw['overtimeAliases'] ?? null)) $db['overtimeAliases'] = $raw['overtimeAliases'];
            if (is_array($raw['overtimeSubUnits'] ?? null)) $db['overtimeSubUnits'] = $raw['overtimeSubUnits'];
        }
        if (is_array($raw['vehicle'] ?? null)) {
            if (is_array($raw['vehicle']['imports'] ?? null)) $db['vehicleImports'] = $raw['vehicle']['imports'];
            if (is_array($raw['vehicle']['manual'] ?? null)) $db['vehicleManual'] = $raw['vehicle']['manual'];
        } else {
            if (is_array($raw['vehicleImports'] ?? null)) $db['vehicleImports'] = $raw['vehicleImports'];
            if (is_array($raw['vehicleManual'] ?? null)) $db['vehicleManual'] = $raw['vehicleManual'];
        }
        if (is_array($raw['compareDecisions'] ?? null)) $db['compareDecisions'] = $raw['compareDecisions'];
        if (is_array($raw['chatMessages'] ?? null)) $db['chatMessages'] = array_slice($raw['chatMessages'], -500);
        if (is_array($raw['auditLogs'] ?? null)) $db['auditLogs'] = array_slice($raw['auditLogs'], 0, 1000);

        $rawUi = is_array($raw['uiPreferences'] ?? null)
            ? $raw['uiPreferences']
            : (is_array($raw['uiConfig'] ?? null) ? $raw['uiConfig'] : null);
        if (is_array($rawUi)) {
            $cleanUi = [];
            if (($rawUi['theme'] ?? '') === 'dark' || ($rawUi['theme'] ?? '') === 'light') {
                $cleanUi['theme'] = $rawUi['theme'];
            }
            if (isset($rawUi['sidebarCollapsed']) && is_bool($rawUi['sidebarCollapsed'])) {
                $cleanUi['sidebarCollapsed'] = $rawUi['sidebarCollapsed'];
            }
            $sy = (string)($rawUi['stateYear'] ?? '');
            if ($sy === 'all' || preg_match('/^\d{4}$/', $sy)) {
                $cleanUi['stateYear'] = $sy;
            }
            $db['uiConfig'] = $cleanUi;
        }

        $restoredUsersCount = 0;
        if (($user['role'] ?? '') === 'admin' && is_array($raw['users'] ?? null) && count($raw['users']) > 0) {
            $validRoles = ['admin', 'leader', 'tcld_manager', 'tcld_staff', 'statistician', 'custom'];
            $validUsers = [];
            $seenU = [];
            foreach ($raw['users'] as $u) {
                if (!is_array($u)) continue;
                $uname = strtolower(trim((string)($u['username'] ?? '')));
                $uid = trim((string)($u['id'] ?? ''));
                $ph = trim((string)($u['passwordHash'] ?? ''));
                $ps = trim((string)($u['passwordSalt'] ?? ''));
                if ($uname === '' || $uid === '' || $ph === '' || $ps === '' || isset($seenU[$uname])) continue;
                $seenU[$uname] = true;
                $uRole = in_array((string)($u['role'] ?? ''), $validRoles, true) ? (string)$u['role'] : 'statistician';
                $validUsers[] = [
                    'id' => $uid,
                    'username' => $uname,
                    'fullName' => trim((string)($u['fullName'] ?? $uname)),
                    'title' => trim((string)($u['title'] ?? '')),
                    'role' => $uRole,
                    'assignedDepts' => is_array($u['assignedDepts'] ?? null) ? array_values(array_filter(array_map(static fn($d) => trim((string)$d), $u['assignedDepts']))) : [],
                    'permissions' => sanitizePermissions($u['permissions'] ?? [], $uRole),
                    'active' => ($u['active'] ?? true) !== false,
                    'passwordHash' => $ph,
                    'passwordSalt' => $ps,
                    'createdAt' => (string)($u['createdAt'] ?? nowIso()),
                    'updatedAt' => (string)($u['updatedAt'] ?? nowIso()),
                ];
            }
            if (count($validUsers) > 0) {
                $foundCur = false;
                foreach ($validUsers as $idx => $vu) {
                    if ($vu['id'] === (string)$user['id'] || $vu['username'] === strtolower((string)$user['username'])) {
                        $validUsers[$idx]['id'] = (string)$user['id'];
                        $validUsers[$idx]['role'] = 'admin';
                        $validUsers[$idx]['permissions'] = ADMIN_PERMS;
                        $validUsers[$idx]['active'] = true;
                        $foundCur = true;
                        break;
                    }
                }
                if (!$foundCur) {
                    $keepCur = $user;
                    $keepCur['role'] = 'admin';
                    $keepCur['permissions'] = ADMIN_PERMS;
                    $keepCur['active'] = true;
                    array_unshift($validUsers, $keepCur);
                }
                $db['users'] = $validUsers;
                $restoredUsersCount = count($validUsers);
            }
        }

        $db['version'] = (int)$db['version'] + 1;
        $rc = count($db['store']['rows']);
        $oc = count($db['overtimePacks']);
        $dc = count($db['store']['depts']);
        $ic = count($db['store']['industries']);
        $uNote = $restoredUsersCount > 0 ? ", {$restoredUsersCount} tài khoản" : '';
        appendAudit($db, $user, 'restore_backup', "Khôi phục toàn hệ thống ({$dc} bộ phận, {$ic} ngành, {$rc} dòng nhân công, {$oc} bản ghi thêm giờ{$uNote})");
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 19. Clear period data
    if ($method === 'POST' && $route === '/api/storage/clear-period') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['manageStorage'])) {
            sendJson(['error' => 'Bạn không có quyền dọn dữ liệu.'], 403);
        }
        $body = readJsonBody();
        $mode = ($body['mode'] ?? '') === 'year' ? 'year' : 'month';
        $period = trim((string)($body['period'] ?? ''));
        ensureDailySnapshotPhp($db, true);
        $matches = static function (string $d) use ($mode, $period): bool {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) return false;
            return $mode === 'month' ? substr($d, 0, 7) === $period : substr($d, 0, 4) === $period;
        };

        $removed = 0;
        $origRows = count($db['store']['rows']);
        $db['store']['rows'] = array_values(array_filter($db['store']['rows'], static fn($r) => !$matches((string)($r['date'] ?? ''))));
        $removed += $origRows - count($db['store']['rows']);

        foreach (array_keys($db['store']['departmentMeta']) as $k) {
            $d = explode('|', (string)$k)[0] ?? '';
            if ($matches($d)) {
                unset($db['store']['departmentMeta'][$k]);
                $removed++;
            }
        }
        foreach (array_keys($db['store']['reportApprovals']) as $k) {
            $d = explode('|', (string)$k)[0] ?? '';
            if ($matches($d)) {
                unset($db['store']['reportApprovals'][$k]);
            }
        }
        $origOt = count($db['overtimePacks']);
        $db['overtimePacks'] = array_values(array_filter($db['overtimePacks'], static fn($p) => !$matches((string)($p['date'] ?? ''))));
        $removed += $origOt - count($db['overtimePacks']);

        $origVeh = count($db['vehicleImports']);
        $db['vehicleImports'] = array_values(array_filter($db['vehicleImports'], static fn($v) => !$matches((string)($v['date'] ?? ''))));
        $removed += $origVeh - count($db['vehicleImports']);

        foreach (array_keys($db['vehicleManual']) as $d) {
            if ($matches((string)$d)) {
                unset($db['vehicleManual'][$d]);
                $removed++;
            }
        }

        $db['version'] = (int)$db['version'] + 1;
        appendAudit($db, $user, 'clear_period', "Dọn dữ liệu kỳ {$period} ({$removed} mục đã xóa)");
        saveDb($db);
        sendJson(['removed' => $removed, 'state' => buildScopedState($db, $user)]);
    }

    // 19b. Auto-snapshots (list, download, restore)
    if ($method === 'GET' && $route === '/api/storage/snapshots') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['manageStorage'])) {
            sendJson(['error' => 'Bạn không có quyền xem bản sao lưu tự động.'], 403);
        }
        ensureDailySnapshotPhp($db);
        sendJson(['snapshots' => listAutoSnapshotsPhp()]);
    }

    if ($method === 'GET' && preg_match('#^/api/storage/snapshots/([^/]+)$#', $route, $m)) {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['manageStorage'])) {
            sendJson(['error' => 'Bạn không có quyền tải bản sao lưu tự động.'], 403);
        }
        $snapPath = resolveSnapshotPathPhp(urldecode($m[1]));
        if ($snapPath === null) {
            sendJson(['error' => 'Không tìm thấy bản sao lưu hợp lệ.'], 404);
        }
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . basename($snapPath) . '"');
        readfile($snapPath);
        exit;
    }

    if ($method === 'POST' && $route === '/api/storage/snapshots/restore') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['manageStorage'])) {
            sendJson(['error' => 'Bạn không có quyền khôi phục bản sao lưu.'], 403);
        }
        $body = readJsonBody();
        $filename = trim((string)($body['filename'] ?? ''));
        $snapPath = resolveSnapshotPathPhp($filename);
        if ($snapPath === null) {
            sendJson(['error' => 'Không tìm thấy bản sao lưu yêu cầu.'], 404);
        }
        $raw = @file_get_contents($snapPath);
        $parsed = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($parsed) || !is_array($parsed['store'] ?? null)) {
            sendJson(['error' => 'Nội dung bản sao lưu bị hỏng.'], 400);
        }
        ensureDailySnapshotPhp($db, true);
        $fresh = createInitialDb();
        $db['store'] = array_merge($fresh['store'], $parsed['store']);
        if (is_array($parsed['overtimePacks'] ?? null)) $db['overtimePacks'] = $parsed['overtimePacks'];
        if (is_array($parsed['overtimeHourLevels'] ?? null)) $db['overtimeHourLevels'] = $parsed['overtimeHourLevels'];
        if (is_array($parsed['overtimeAliases'] ?? null)) $db['overtimeAliases'] = $parsed['overtimeAliases'];
        if (is_array($parsed['overtimeSubUnits'] ?? null)) $db['overtimeSubUnits'] = $parsed['overtimeSubUnits'];
        if (is_array($parsed['overtimeHolidayConfig'] ?? null)) $db['overtimeHolidayConfig'] = array_merge($fresh['overtimeHolidayConfig'], $parsed['overtimeHolidayConfig']);
        if (is_array($parsed['vehicleImports'] ?? null)) $db['vehicleImports'] = $parsed['vehicleImports'];
        if (is_array($parsed['vehicleManual'] ?? null)) $db['vehicleManual'] = $parsed['vehicleManual'];
        if (is_array($parsed['compareDecisions'] ?? null)) $db['compareDecisions'] = $parsed['compareDecisions'];
        if (is_array($parsed['chatMessages'] ?? null)) $db['chatMessages'] = $parsed['chatMessages'];
        if (is_array($parsed['auditLogs'] ?? null)) $db['auditLogs'] = $parsed['auditLogs'];
        if (is_array($parsed['uiConfig'] ?? null)) $db['uiConfig'] = $parsed['uiConfig'];
        $db['version'] = (int)$db['version'] + 1;
        appendAudit($db, $user, 'restore_snapshot', "Khôi phục tự động từ bản chụp {$filename}");
        saveDb($db);
        sendJson(buildScopedState($db, $user));
    }

    // 19c. Chat & Commander Directives
    if ($method === 'GET' && $route === '/api/chat/messages') {
        requireAuthUser($db, $SESSION_SECRET);
        $all = is_array($db['chatMessages'] ?? null) ? $db['chatMessages'] : [];
        $members = [];
        foreach (($db['users'] ?? []) as $u) {
            if (($u['active'] ?? true) === false) continue;
            $members[] = [
                'id' => (string)($u['id'] ?? ''),
                'username' => (string)($u['username'] ?? ''),
                'fullName' => (string)($u['fullName'] ?? ''),
                'title' => (string)($u['title'] ?? ''),
                'role' => (string)($u['role'] ?? 'statistician'),
                'assignedDepts' => array_values(is_array($u['assignedDepts'] ?? null) ? $u['assignedDepts'] : []),
                'active' => true,
                'createdAt' => (string)($u['createdAt'] ?? ''),
                'updatedAt' => (string)($u['updatedAt'] ?? ''),
                'permissions' => sanitizePermissions($u['permissions'] ?? [], (string)($u['role'] ?? 'statistician')),
            ];
        }
        sendJson([
            'messages' => count($all) > 200 ? array_slice($all, -200) : array_values($all),
            'onlineUsers' => [],
            'members' => $members,
        ]);
    }

    // 19d. Report Handwritten & Digital Signatures
    if ($method === 'POST' && $route === '/api/report-signature') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        $body = readJsonBody();
        $rtRaw = trim((string)($body['reportType'] ?? ''));
        $reportType = ($rtRaw === 'overtime' || $rtRaw === 'industry' || $rtRaw === 'dept_labor') ? $rtRaw : '';
        $date = trim((string)($body['date'] ?? ''));
        $dept = trim((string)($body['dept'] ?? ''));
        $note = mb_substr(trim((string)($body['note'] ?? '')), 0, 240, 'UTF-8');
        $action = trim((string)($body['action'] ?? ''));

        if ($reportType === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            sendJson(['error' => 'Thiếu loại báo cáo hoặc ngày không hợp lệ.'], 400);
        }
        if ($reportType === 'dept_labor' && $dept === '') {
            sendJson(['error' => 'Thiếu tên bộ phận / phân xưởng cần ký duyệt.'], 400);
        }

        $key = $reportType === 'dept_labor' ? ('dept_labor|' . $date . '|' . $dept) : ($reportType . '|' . $date);
        $approvalKey = $reportType === 'dept_labor' ? ($date . '|' . $dept) : '';
        if (!isset($db['store']['reportSignatures']) || !is_array($db['store']['reportSignatures'])) {
            $db['store']['reportSignatures'] = [];
        }
        $cur = is_array($db['store']['reportSignatures'][$key] ?? null)
            ? $db['store']['reportSignatures'][$key]
            : array_merge(['reportKey' => $key, 'reportType' => $reportType, 'date' => $date], $dept !== '' ? ['dept' => $dept] : []);

        $isAdminUser = (($user['role'] ?? '') === 'admin');
        $canPreparerSign = $isAdminUser || (
            $reportType === 'industry'
                ? !empty($perms['signLaborPreparer'])
                : ($reportType === 'overtime'
                    ? !empty($perms['signOvertimePreparer'])
                    : (!empty($perms['enterLabor']) && canAccessDept($user, $dept)))
        );
        $canLeaderApprove = $isAdminUser || (
            $reportType === 'industry'
                ? !empty($perms['approveLaborReport'])
                : ($reportType === 'overtime'
                    ? !empty($perms['approveOvertimeReport'])
                    : !empty($perms['approveReports']))
        );
        $nowIso = gmdate('c');
        $reportLabel = $reportType === 'dept_labor'
            ? "Nhân công bộ phận {$dept}"
            : ($reportType === 'industry' ? 'Tổng hợp nhân công & nhóm ngành' : 'Tổng hợp thêm giờ');
        $defaultPreparerTitle = $reportType === 'dept_labor' ? "Thống kê {$dept}" : 'Nhân viên Phòng TCLĐ';
        $defaultApproverTitle = $reportType === 'industry'
            ? 'Trưởng phòng TCLĐ'
            : ($reportType === 'overtime' ? 'Thủ trưởng Nhà máy' : 'Nhân viên Phòng TCLĐ');
        $userTitleClean = trim((string)($user['title'] ?? ''));

        if ($action === 'preparer_sign') {
            if (!$canPreparerSign) {
                $msg = $reportType === 'industry'
                    ? 'Chỉ Nhân viên Phòng TCLĐ (có quyền Ký lập BCNC & BC ngành) hoặc Admin mới được ký vị trí Người lập bảng.'
                    : ($reportType === 'overtime'
                        ? 'Chỉ Nhân viên Phòng TCLĐ (có quyền Ký lập Thêm giờ) hoặc Admin mới được ký vị trí Người lập biểu.'
                        : "Bạn không có quyền ký gửi báo cáo nhân công cho bộ phận {$dept}.");
                sendJson(['error' => $msg], 403);
            }
            if (!empty($cur['leaderDigitalSigned']) && !$isAdminUser) {
                sendJson(['error' => "Báo cáo {$reportLabel} ngày {$date} đã được ký số phê duyệt."], 403);
            }
            $sigUrl = trim((string)($body['signatureDataUrl'] ?? ''));
            if (!preg_match('/^data:image\/png;base64,[A-Za-z0-9+\/=]+$/', $sigUrl) || strlen($sigUrl) > 220000) {
                sendJson(['error' => 'Chữ ký tay không hợp lệ hoặc vượt quá dung lượng cho phép.'], 400);
            }
            if ($dept !== '') {
                $cur['dept'] = $dept;
            }
            if ($note !== '') {
                $cur['note'] = $note;
            }
            $cur['preparerSignatureDataUrl'] = $sigUrl;
            $cur['preparerId'] = (string)$user['id'];
            $cur['preparerName'] = (string)$user['fullName'];
            $cur['preparerTitle'] = $userTitleClean !== '' ? $userTitleClean : $defaultPreparerTitle;
            $cur['preparerSignedAt'] = $nowIso;
            $cur['submittedToLeader'] = true;
            $db['store']['reportSignatures'][$key] = $cur;
            if ($approvalKey !== '' && (($db['store']['reportApprovals'][$approvalKey]['status'] ?? '') !== 'locked')) {
                $db['store']['reportApprovals'][$approvalKey] = [
                    'status' => 'submitted',
                    'updatedAt' => $nowIso,
                    'updatedBy' => (string)$user['username'],
                    'updatedByName' => (string)$user['fullName'],
                    'note' => $note !== '' ? $note : 'Thống kê đã ký tay và đẩy báo cáo lên hệ thống',
                ];
            }
            $db['version'] = (int)$db['version'] + 1;
            appendAudit($db, $user, 'report_preparer_sign', "Ký tay & đẩy trình báo cáo {$reportLabel} ngày {$date}", $date, $dept !== '' ? $dept : null);
            saveDb($db);
            sendJson(buildScopedState($db, $user));
        }

        if ($action === 'leader_view') {
            if (!$canLeaderApprove) {
                sendJson(['error' => 'Chỉ người có quyền phê duyệt báo cáo này mới ghi nhận trạng thái đã xem.'], 403);
            }
            if (empty($cur['leaderDigitalSigned'])) {
                if (empty($cur['leaderViewedAt'])) {
                    $cur['leaderViewedAt'] = $nowIso;
                }
                if (empty($cur['leaderViewerName'])) {
                    $cur['leaderViewerName'] = (string)$user['fullName'];
                }
                if (empty($cur['leaderViewerTitle'])) {
                    $cur['leaderViewerTitle'] = $userTitleClean !== '' ? $userTitleClean : $defaultApproverTitle;
                }
                $db['store']['reportSignatures'][$key] = $cur;
                $db['version'] = (int)$db['version'] + 1;
                saveDb($db);
            }
            sendJson(buildScopedState($db, $user));
        }

        if ($action === 'leader_sign') {
            if (!$canLeaderApprove) {
                $msg = $reportType === 'industry'
                    ? 'Chỉ Trưởng phòng hoặc Phó phòng TCLĐ (có quyền Duyệt BCNC & BC ngành) hoặc Admin mới được ký số.'
                    : ($reportType === 'overtime'
                        ? 'Chỉ Thủ trưởng Nhà máy (có quyền Duyệt Thêm giờ) hoặc Admin mới được ký số.'
                        : 'Chỉ Nhân viên Phòng TCLĐ (có quyền Khóa sổ hệ thống) hoặc Admin mới được ký duyệt khóa sổ.');
                sendJson(['error' => $msg], 403);
            }
            if (empty($cur['submittedToLeader']) || empty($cur['preparerSignatureDataUrl'])) {
                sendJson(['error' => 'Người lập biểu / Thống kê phải ký tay và đẩy lên hệ thống trước khi phê duyệt.'], 400);
            }
            $certHash = strtoupper(substr(hash('sha256', "{$key}|{$user['id']}|{$nowIso}|Z189"), 0, 8));
            $cur['leaderDigitalSigned'] = true;
            $cur['leaderSignerId'] = (string)$user['id'];
            $cur['leaderSignerName'] = (string)$user['fullName'];
            $cur['leaderSignerTitle'] = $userTitleClean !== '' ? $userTitleClean : $defaultApproverTitle;
            $cur['leaderSignedAt'] = $nowIso;
            $cur['leaderCertCode'] = 'Z189-KS-' . str_replace('-', '', $date) . '-' . $certHash;
            $db['store']['reportSignatures'][$key] = $cur;
            if ($approvalKey !== '') {
                $db['store']['reportApprovals'][$approvalKey] = [
                    'status' => 'locked',
                    'updatedAt' => $nowIso,
                    'updatedBy' => (string)$user['username'],
                    'updatedByName' => (string)$user['fullName'],
                    'note' => 'Đã ký duyệt & khóa sổ báo cáo bộ phận',
                ];
            }
            $db['version'] = (int)$db['version'] + 1;
            appendAudit($db, $user, 'report_leader_sign', "Ký số phê duyệt báo cáo {$reportLabel} ngày {$date}", $date, $dept !== '' ? $dept : null);
            saveDb($db);
            sendJson(buildScopedState($db, $user));
        }

        if ($action === 'reset') {
            $canResetApproved = $isAdminUser || $canLeaderApprove || !empty($perms['approveReports']);
            if (!$canResetApproved && (string)($cur['preparerId'] ?? '') !== (string)$user['id']) {
                sendJson(['error' => 'Bạn không có quyền hủy chữ ký báo cáo này.'], 403);
            }
            if (!empty($cur['leaderDigitalSigned']) && !$canResetApproved) {
                sendJson(['error' => 'Báo cáo đã được ký số phê duyệt — chỉ Admin hoặc người phê duyệt mới có thể mở lại.'], 403);
            }
            unset($db['store']['reportSignatures'][$key]);
            if ($approvalKey !== '' && isset($db['store']['reportApprovals'][$approvalKey])) {
                $db['store']['reportApprovals'][$approvalKey] = [
                    'status' => 'draft',
                    'updatedAt' => $nowIso,
                    'updatedBy' => (string)$user['username'],
                    'updatedByName' => (string)$user['fullName'],
                    'note' => 'Đã mở lại để chỉnh sửa và ký lại',
                ];
            }
            $db['version'] = (int)$db['version'] + 1;
            appendAudit($db, $user, 'report_signature_reset', "Mở lại / đặt lại ký duyệt báo cáo {$reportLabel} ngày {$date}", $date, $dept !== '' ? $dept : null);
            saveDb($db);
            sendJson(buildScopedState($db, $user));
        }

        sendJson(['error' => 'Hành động ký xác nhận không hợp lệ.'], 400);
    }

    if ($method === 'POST' && $route === '/api/chat/messages') {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        $body = readJsonBody();
        $text = trim((string)($body['text'] ?? ''));
        $kind = ($body['kind'] ?? '') === 'directive' ? 'directive' : 'chat';
        $priority = ($body['priority'] ?? '') === 'urgent' ? 'urgent' : 'normal';
        $targetDept = mb_substr(trim((string)($body['targetDept'] ?? '')), 0, 80);

        if ($text === '') {
            sendJson(['error' => 'Vui lòng nhập nội dung tin nhắn hoặc chỉ đạo.'], 400);
        }
        if (mb_strlen($text) > 2000) {
            sendJson(['error' => 'Nội dung không vượt quá 2.000 ký tự.'], 400);
        }
        $canPostDirective = ($user['role'] ?? '') === 'admin' || !empty($perms['sendDirective']);
        if ($kind === 'directive' && !$canPostDirective) {
            sendJson(['error' => 'Tài khoản chưa được cấp quyền nhắn tin Chỉ đạo trong phần Chat.'], 403);
        }

        $msg = [
            'id' => 'msg_' . (int)(microtime(true) * 1000) . '_' . bin2hex(random_bytes(3)),
            'kind' => $kind,
            'text' => $text,
            'authorId' => (string)$user['id'],
            'authorUsername' => (string)$user['username'],
            'authorName' => (string)$user['fullName'],
            'authorRole' => (string)$user['role'],
            'authorDepts' => is_array($user['assignedDepts'] ?? null) ? $user['assignedDepts'] : [],
            'createdAt' => nowIso(),
            'pinned' => ($kind === 'directive' && $priority === 'urgent'),
            'ackedBy' => [],
        ];
        if ($kind === 'directive') {
            $msg['priority'] = $priority;
            if ($targetDept !== '') {
                $msg['targetDept'] = $targetDept;
            }
        }
        if (!is_array($db['chatMessages'] ?? null)) {
            $db['chatMessages'] = [];
        }
        $db['chatMessages'][] = $msg;
        if (count($db['chatMessages']) > 500) {
            $db['chatMessages'] = array_slice($db['chatMessages'], -500);
        }
        $db['version'] = (int)$db['version'] + 1;
        if ($kind === 'directive') {
            $tag = $priority === 'urgent' ? ' [KHẨN]' : '';
            $scope = $targetDept !== '' ? " cho {$targetDept}" : ' toàn nhà máy';
            appendAudit($db, $user, 'commander_directive', "Đăng chỉ đạo{$tag}{$scope}: " . mb_substr($text, 0, 80));
        }
        saveDb($db);
        sendJson(['message' => $msg], 201);
    }

    if ($method === 'POST' && preg_match('#^/api/chat/messages/([^/]+)/ack$#', $route, $m)) {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $targetId = urldecode($m[1]);
        $updated = null;
        if (is_array($db['chatMessages'] ?? null)) {
            foreach ($db['chatMessages'] as &$msg) {
                if ((string)($msg['id'] ?? '') === $targetId) {
                    if (!is_array($msg['ackedBy'] ?? null)) {
                        $msg['ackedBy'] = [];
                    }
                    $exists = false;
                    foreach ($msg['ackedBy'] as $a) {
                        if ((string)($a['userId'] ?? '') === (string)$user['id']) {
                            $exists = true;
                            break;
                        }
                    }
                    if (!$exists) {
                        $ack = [
                            'userId' => (string)$user['id'],
                            'fullName' => (string)$user['fullName'],
                            'at' => nowIso(),
                        ];
                        $deptStr = implode(', ', is_array($user['assignedDepts'] ?? null) ? $user['assignedDepts'] : []);
                        if ($deptStr !== '') {
                            $ack['dept'] = $deptStr;
                        }
                        $msg['ackedBy'][] = $ack;
                        $db['version'] = (int)$db['version'] + 1;
                        saveDb($db);
                    }
                    $updated = $msg;
                    break;
                }
            }
            unset($msg);
        }
        if ($updated === null) {
            sendJson(['error' => 'Không tìm thấy nội dung chỉ đạo.'], 404);
        }
        sendJson(['message' => $updated]);
    }

    if ($method === 'POST' && preg_match('#^/api/chat/messages/([^/]+)/pin$#', $route, $m)) {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $perms = sanitizePermissions($user['permissions'] ?? [], (string)$user['role']);
        if (($user['role'] ?? '') !== 'admin' && empty($perms['sendDirective']) && empty($perms['approveReports'])) {
            sendJson(['error' => 'Bạn không có quyền ghim hoặc bỏ ghim chỉ đạo.'], 403);
        }
        $targetId = urldecode($m[1]);
        $updated = null;
        if (is_array($db['chatMessages'] ?? null)) {
            foreach ($db['chatMessages'] as &$msg) {
                if ((string)($msg['id'] ?? '') === $targetId) {
                    $msg['pinned'] = empty($msg['pinned']);
                    $db['version'] = (int)$db['version'] + 1;
                    saveDb($db);
                    $updated = $msg;
                    break;
                }
            }
            unset($msg);
        }
        if ($updated === null) {
            sendJson(['error' => 'Không tìm thấy tin nhắn.'], 404);
        }
        sendJson(['message' => $updated]);
    }

    if ($method === 'DELETE' && preg_match('#^/api/chat/messages/([^/]+)$#', $route, $m)) {
        $user = requireAuthUser($db, $SESSION_SECRET);
        $targetId = urldecode($m[1]);
        $foundMsg = null;
        foreach (($db['chatMessages'] ?? []) as $msg) {
            if ((string)($msg['id'] ?? '') === $targetId) {
                $foundMsg = $msg;
                break;
            }
        }
        if ($foundMsg === null) {
            sendJson(['error' => 'Không tìm thấy tin nhắn.'], 404);
        }
        $canDel = ((string)($foundMsg['authorId'] ?? '') === (string)$user['id'])
            || ($user['role'] ?? '') === 'admin'
            || ($user['role'] ?? '') === 'leader';
        if (!$canDel) {
            sendJson(['error' => 'Bạn chỉ có thể xóa tin nhắn của chính mình.'], 403);
        }
        $db['chatMessages'] = array_values(array_filter($db['chatMessages'] ?? [], static fn($x) => (string)($x['id'] ?? '') !== $targetId));
        $db['version'] = (int)$db['version'] + 1;
        saveDb($db);
        sendJson(['ok' => true, 'id' => $targetId]);
    }

    // 20. Users list (Admin only)
    if ($method === 'GET' && $route === '/api/users') {
        $actor = requireAuthUser($db, $SESSION_SECRET);
        if (!hasAdmin($actor)) {
            sendJson(['error' => 'Chỉ Admin mới có quyền quản lý người dùng và ma trận phân quyền.'], 403);
        }
        sendJson(['users' => array_map('toPublicUser', $db['users'])]);
    }

    // 21. Create user (Admin only)
    if ($method === 'POST' && $route === '/api/users') {
        $actor = requireAuthUser($db, $SESSION_SECRET);
        if (!hasAdmin($actor)) {
            sendJson(['error' => 'Chỉ Admin mới có quyền quản lý người dùng và ma trận phân quyền.'], 403);
        }
        $body = readJsonBody();
        $username = strtolower(trim((string)($body['username'] ?? '')));
        $fullName = trim((string)($body['fullName'] ?? ''));
        $title = trim((string)($body['title'] ?? ''));
        $password = (string)($body['password'] ?? '');
        $role = in_array($body['role'] ?? '', ['admin', 'leader', 'tcld_manager', 'tcld_staff', 'statistician', 'custom'], true)
            ? (string)$body['role']
            : 'statistician';
        $assignedDepts = is_array($body['assignedDepts'] ?? null)
            ? array_values(array_filter(array_map(static fn($d) => trim((string)$d), $body['assignedDepts'])))
            : [];

        if (!preg_match('/^[a-z0-9._-]{3,32}$/', $username)) {
            sendJson(['error' => 'Tên đăng nhập từ 3-32 ký tự (chữ thường, số, ., _, -).'], 400);
        }
        if ($fullName === '') {
            sendJson(['error' => 'Vui lòng nhập họ tên cá nhân.'], 400);
        }
        if (strlen($password) < 6) {
            sendJson(['error' => 'Mật khẩu phải có tối thiểu 6 ký tự.'], 400);
        }
        foreach ($db['users'] as $u) {
            if (strtolower((string)($u['username'] ?? '')) === $username) {
                sendJson(['error' => "Tên đăng nhập \"{$username}\" đã tồn tại."], 409);
            }
        }

        $now = nowIso();
        $pw = hashUserPassword($password);
        $created = [
            'id' => 'usr_' . (int)(microtime(true) * 1000) . '_' . bin2hex(random_bytes(2)),
            'username' => $username,
            'fullName' => $fullName,
            'title' => $title,
            'role' => $role,
            'assignedDepts' => $role === 'admin' ? [] : $assignedDepts,
            'permissions' => sanitizePermissions($body['permissions'] ?? [], $role),
            'active' => ($body['active'] ?? true) !== false,
            'passwordHash' => $pw['hash'],
            'passwordSalt' => $pw['salt'],
            'createdAt' => $now,
            'updatedAt' => $now,
        ];
        $db['users'][] = $created;
        $db['version'] = (int)$db['version'] + 1;
        $deptNote = count($created['assignedDepts']) > 0 ? (' · BP: ' . implode(', ', $created['assignedDepts'])) : '';
        appendAudit($db, $actor, 'create_user', "Tạo tài khoản {$created['fullName']} ({$created['username']}) - Vai trò: {$created['role']}{$deptNote}");
        saveDb($db);
        sendJson(['user' => toPublicUser($created), 'users' => array_map('toPublicUser', $db['users'])], 201);
    }

    // 22. Update user (Admin only)
    if ($method === 'PUT' && preg_match('#^/api/users/([^/]+)$#', $route, $m)) {
        $actor = requireAuthUser($db, $SESSION_SECRET);
        if (!hasAdmin($actor)) {
            sendJson(['error' => 'Chỉ Admin mới có quyền quản lý người dùng và ma trận phân quyền.'], 403);
        }
        $targetId = urldecode($m[1]);
        $targetIdx = null;
        foreach ($db['users'] as $idx => $u) {
            if ((string)$u['id'] === $targetId) {
                $targetIdx = $idx;
                break;
            }
        }
        if ($targetIdx === null) {
            sendJson(['error' => 'Không tìm thấy tài khoản.'], 404);
        }
        $target = $db['users'][$targetIdx];
        $body = readJsonBody();
        $nextRole = in_array($body['role'] ?? '', ['admin', 'leader', 'tcld_manager', 'tcld_staff', 'statistician', 'custom'], true)
            ? (string)$body['role']
            : (string)$target['role'];
        $nextActive = array_key_exists('active', $body) ? (bool)$body['active'] : (($target['active'] ?? true) !== false);

        if (($target['role'] ?? '') === 'admin' && ($nextRole !== 'admin' || !$nextActive)) {
            $otherAdmins = array_filter($db['users'], static fn($u) => (string)$u['id'] !== $targetId && ($u['role'] ?? '') === 'admin' && ($u['active'] ?? true) !== false);
            if (count($otherAdmins) === 0) {
                sendJson(['error' => 'Không thể hạ quyền hoặc khóa tài khoản Admin hoạt động duy nhất.'], 400);
            }
        }

        if (isset($body['fullName'])) {
            $fn = trim((string)$body['fullName']);
            if ($fn !== '') $target['fullName'] = $fn;
        }
        if (isset($body['title'])) {
            $target['title'] = trim((string)$body['title']);
        }
        $target['role'] = $nextRole;
        $target['active'] = $nextActive;
        if (is_array($body['assignedDepts'] ?? null)) {
            $target['assignedDepts'] = $nextRole === 'admin'
                ? []
                : array_values(array_filter(array_map(static fn($d) => trim((string)$d), $body['assignedDepts'])));
        }
        if (is_array($body['permissions'] ?? null)) {
            $target['permissions'] = sanitizePermissions($body['permissions'], $nextRole);
        } elseif ($nextRole === 'admin') {
            $target['permissions'] = ADMIN_PERMS;
        }
        if (isset($body['newPassword']) && is_string($body['newPassword']) && $body['newPassword'] !== '') {
            if (strlen($body['newPassword']) < 6) {
                sendJson(['error' => 'Mật khẩu mới phải có tối thiểu 6 ký tự.'], 400);
            }
            $pw = hashUserPassword($body['newPassword']);
            $target['passwordHash'] = $pw['hash'];
            $target['passwordSalt'] = $pw['salt'];
            bumpUserTokenVersion($db, $targetId);
        }
        if (!$nextActive) {
            bumpUserTokenVersion($db, $targetId);
        }
        $target['updatedAt'] = nowIso();
        $db['users'][$targetIdx] = $target;
        $db['version'] = (int)$db['version'] + 1;
        $deptNote = count($target['assignedDepts'] ?? []) > 0 ? (' · BP: ' . implode(', ', $target['assignedDepts'])) : '';
        appendAudit($db, $actor, 'update_user', "Cập nhật phân quyền cho {$target['fullName']} ({$target['username']}) - {$target['role']}{$deptNote}");
        saveDb($db);
        sendJson(['user' => toPublicUser($target), 'users' => array_map('toPublicUser', $db['users'])]);
    }

    // 23. Delete user (Admin only)
    if ($method === 'DELETE' && preg_match('#^/api/users/([^/]+)$#', $route, $m)) {
        $actor = requireAuthUser($db, $SESSION_SECRET);
        if (!hasAdmin($actor)) {
            sendJson(['error' => 'Chỉ Admin mới có quyền quản lý người dùng và ma trận phân quyền.'], 403);
        }
        $targetId = urldecode($m[1]);
        $target = null;
        foreach ($db['users'] as $u) {
            if ((string)$u['id'] === $targetId) {
                $target = $u;
                break;
            }
        }
        if ($target === null) {
            sendJson(['error' => 'Không tìm thấy tài khoản.'], 404);
        }
        if ((string)$target['id'] === (string)$actor['id']) {
            sendJson(['error' => 'Không thể tự xóa tài khoản đang đăng nhập.'], 400);
        }
        if (($target['role'] ?? '') === 'admin') {
            $otherAdmins = array_filter($db['users'], static fn($u) => (string)$u['id'] !== $targetId && ($u['role'] ?? '') === 'admin' && ($u['active'] ?? true) !== false);
            if (count($otherAdmins) === 0) {
                sendJson(['error' => 'Không thể xóa Admin hoạt động duy nhất.'], 400);
            }
        }
        $db['users'] = array_values(array_filter($db['users'], static fn($u) => (string)$u['id'] !== $targetId));
        $db['version'] = (int)$db['version'] + 1;
        appendAudit($db, $actor, 'delete_user', "Xóa tài khoản {$target['fullName']} ({$target['username']})");
        saveDb($db);
        sendJson(['users' => array_map('toPublicUser', $db['users'])]);
    }

    // Fallback for export buttons when already running on PHP hosting
    if ($method === 'GET' && ($route === '/api/storage/export-source' || $route === '/api/storage/export-php83')) {
        sendJson(['error' => 'Bản chạy trên PHP Hosting không đóng gói lại mã nguồn. Vui lòng sao lưu dữ liệu bằng file JSON.'], 400);
    }

    sendJson(['error' => 'Không tìm thấy API: ' . $route], 404);
});
