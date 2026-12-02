<?php
/**
 * TPSL website — enquiry form handler.
 *
 * Every valid enquiry is:
 *   1. saved to the website's MySQL database (so it is never lost),
 *   2. sent to Zoho CRM as a new Lead (Leads API v8, India data centre),
 *   3. emailed to the sales mailbox (backup / alert).
 *
 * If Zoho CRM is unavailable, the enquiry stays in the database marked
 * "failed" and is re-sent by the cPanel cron job (see RETRY below), so
 * no lead is silently dropped.
 *
 * Secrets (database login, Zoho Client ID / Secret / Refresh Token) are NOT
 * kept in this file. They are read from tpsl-db-config.php in the cPanel home
 * folder (one level above public_html), which the web cannot reach.
 * See server-config/tpsl-db-config.sample.php.
 *
 * RETRY (cPanel → Cron Jobs, every 15 minutes):
 *   /usr/local/bin/php /home/<cpanel-user>/public_html/tpsl.in/enquiry.php retry-zoho
 *
 * Requirements: PHP 8.1+ with PDO MySQL, cURL and mail() (standard on cPanel).
 */

declare(strict_types=1);

const RECIPIENTS    = ['sales@tpsl.in'];            // fallback only: set 'recipients' in tpsl-db-config.php
const FROM_ADDRESS  = 'no-reply@tpsl.in';           // must be a sender allowed by tpsl.in SPF/DKIM
const ALLOWED_HOSTS = ['www.tpsl.in', 'tpsl.in', 'dg4.335.mytemp.website'];   // live + cPanel preview address
const MAX_PER_HOUR  = 5;                             // submissions per IP per hour
const DUPLICATE_WINDOW_MIN = 10;                     // same email + message within this many minutes = repeat click

const ZOHO_ACCOUNTS_URL = 'https://accounts.zoho.in'; // India data centre (from the Zoho handover document)
const ZOHO_API_VERSION  = 'v8';
const ZOHO_MAX_ATTEMPTS = 12;                         // cron retries (every 15 min ≈ 3 hours) before giving up
const ZOHO_RETRY_DAYS   = 7;                          // only retry enquiries newer than this

const ENQUIRY_TYPES = [
    'In-Store Payments (POS, Soft POS, Sound Box)',
    'Online Payments (Gateway, Recurring, Payment Links)',
    'Cross-Border Payments', 'Value Added Services', 'Partnership', 'Existing Merchant Support', 'Other',
];

/* =====================================================================
 * Settings, database
 * ===================================================================== */

/** Folder that holds tpsl-db-config.php (also where the Zoho token cache is kept). */
function settingsDir(): ?string
{
    foreach ([dirname(__DIR__, 2), dirname(__DIR__)] as $dir) {   // /home/<user>/  then  /home/<user>/public_html/
        if (is_file($dir . '/tpsl-db-config.php')) {
            return $dir;
        }
    }
    return null;
}

function settings(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    $dir = settingsDir();
    if ($dir === null) {
        error_log('TPSL enquiry: tpsl-db-config.php not found');
        return $cfg = [];
    }
    $loaded = require $dir . '/tpsl-db-config.php';
    return $cfg = is_array($loaded) ? $loaded : [];
}

function db(): ?PDO
{
    static $pdo = false;
    if ($pdo !== false) return $pdo;
    $cfg = settings();
    if (empty($cfg['name']) || empty($cfg['user'])) {
        return $pdo = null;
    }
    try {
        $pdo = new PDO(
            'mysql:host=' . ($cfg['host'] ?? 'localhost') . ';dbname=' . $cfg['name'] . ';charset=utf8mb4',
            $cfg['user'],
            $cfg['pass'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false, PDO::ATTR_TIMEOUT => 5]
        );
        $pdo->exec("CREATE TABLE IF NOT EXISTS enquiries (
            id            INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            submitted_at  DATETIME     NOT NULL COMMENT 'UTC',
            full_name     VARCHAR(100) NOT NULL,
            company       VARCHAR(150) NOT NULL,
            email         VARCHAR(150) NOT NULL,
            phone         VARCHAR(16)  NOT NULL,
            enquiry_type  VARCHAR(80)  NOT NULL,
            message       TEXT         NOT NULL,
            source_page   VARCHAR(120) NULL,
            consent       TINYINT(1)   NOT NULL DEFAULT 1,
            email_sent    TINYINT(1)   NOT NULL DEFAULT 0,
            status        ENUM('new','contacted','closed') NOT NULL DEFAULT 'new',
            zoho_status   ENUM('off','pending','sent','failed') NOT NULL DEFAULT 'off',
            zoho_lead_id  VARCHAR(30)  NULL,
            zoho_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            zoho_error    VARCHAR(255) NULL,
            KEY idx_submitted (submitted_at),
            KEY idx_status (status),
            KEY idx_zoho (zoho_status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        upgradeTable($pdo);
        return $pdo;
    } catch (Throwable $e) {
        error_log('TPSL enquiry: database connection failed: ' . $e->getMessage());
        return $pdo = null;
    }
}

/** Adds the Zoho columns to a table created by the earlier version (works on MySQL and MariaDB). */
function upgradeTable(PDO $pdo): void
{
    $have = $pdo->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'enquiries'")->fetchAll(PDO::FETCH_COLUMN);
    $add = [
        // Enquiries saved before Zoho was connected stay 'off' (not sent to Zoho).
        'zoho_status'   => "ADD COLUMN zoho_status ENUM('off','pending','sent','failed') NOT NULL DEFAULT 'off'",
        'zoho_lead_id'  => 'ADD COLUMN zoho_lead_id VARCHAR(30) NULL',
        'zoho_attempts' => 'ADD COLUMN zoho_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0',
        'zoho_error'    => 'ADD COLUMN zoho_error VARCHAR(255) NULL',
    ];
    $missing = array_diff_key($add, array_flip($have));
    if ($missing) {
        $pdo->exec('ALTER TABLE enquiries ' . implode(', ', $missing) . (isset($missing['zoho_status']) ? ', ADD KEY idx_zoho (zoho_status)' : ''));
    }
}

/* =====================================================================
 * Zoho CRM
 * ===================================================================== */

function zohoConfigured(): bool
{
    $c = settings();
    return !empty($c['zoho_client_id']) && !empty($c['zoho_client_secret']) && !empty($c['zoho_refresh_token']);
}

/** POST helper. Returns [httpStatus, decodedJsonOrNull]; status 0 = network error. */
function httpPost(string $url, array $headers, string $body, int $timeout): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $body,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => true,
    ]);
    $raw = curl_exec($ch);
    $status = $raw === false ? 0 : (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    if ($raw === false) {
        error_log('TPSL enquiry: Zoho network error: ' . curl_error($ch));
    }
    curl_close($ch);
    $json = is_string($raw) ? json_decode($raw, true) : null;
    return [$status, is_array($json) ? $json : null];
}

function tokenCacheFile(): string
{
    return (settingsDir() ?? sys_get_temp_dir()) . '/.tpsl-zoho-token.json';
}

/**
 * Returns ['token' => ..., 'api_domain' => ...] or null.
 * Access tokens last 1 hour; the cached one is reused until 2 minutes before expiry.
 */
function zohoAccessToken(bool $forceRefresh = false): ?array
{
    $file = tokenCacheFile();
    if (!$forceRefresh && is_file($file)) {
        $c = json_decode((string)@file_get_contents($file), true);
        if (is_array($c) && !empty($c['token']) && ($c['expires'] ?? 0) > time() + 120) {
            return $c;
        }
    }
    $cfg = settings();
    [$status, $res] = httpPost(
        ($cfg['zoho_accounts_url'] ?? ZOHO_ACCOUNTS_URL) . '/oauth/v2/token',
        ['Content-Type: application/x-www-form-urlencoded'],
        http_build_query([
            'grant_type'    => 'refresh_token',
            'client_id'     => $cfg['zoho_client_id'],
            'client_secret' => $cfg['zoho_client_secret'],
            'refresh_token' => $cfg['zoho_refresh_token'],
        ]),
        10
    );
    if ($status !== 200 || empty($res['access_token'])) {
        // Never log the secrets or tokens: only Zoho's error code.
        error_log('TPSL enquiry: Zoho token refresh failed (HTTP ' . $status . ', ' . ($res['error'] ?? 'no response') . ')');
        return null;
    }
    $c = [
        'token'      => $res['access_token'],
        'api_domain' => $res['api_domain'] ?? 'https://www.zohoapis.in',
        'expires'    => time() + (int)($res['expires_in'] ?? 3600),
    ];
    if (@file_put_contents($file, json_encode($c), LOCK_EX) !== false) {
        @chmod($file, 0600);
    }
    return $c;
}

/**
 * Creates the Lead. Returns ['ok' => bool, 'id' => ?string, 'error' => ?string].
 * Field mapping follows section 6 of the TPSL Zoho CRM developer handover document.
 */
function zohoCreateLead(array $e): array
{
    $map = settings()['zoho_enquiry_map'] ?? [];          // optional: website option => Zoho picklist value
    $lead = [
        'Last_Name'         => mb_substr($e['full_name'], 0, 80),
        'Company'           => mb_substr($e['company'], 0, 200),
        'Email'             => $e['email'],
        'Mobile'            => $e['phone'],
        'Nature_of_Enquiry' => $map[$e['enquiry_type']] ?? $e['enquiry_type'],
        'Description'       => $e['message'],
        'Consent'           => (bool)$e['consent'],
        'Lead_Status'       => 'Fresh Lead',
        'Lead_Source'       => 'Website',
    ];
    $body = json_encode(['data' => [$lead]], JSON_UNESCAPED_UNICODE);

    for ($try = 0; $try < 2; $try++) {
        $tok = zohoAccessToken($try > 0);
        if (!$tok) {
            return ['ok' => false, 'id' => null, 'error' => 'Could not get a Zoho access token'];
        }
        [$status, $res] = httpPost(
            rtrim($tok['api_domain'], '/') . '/crm/' . ZOHO_API_VERSION . '/Leads',
            ['Authorization: Zoho-oauthtoken ' . $tok['token'], 'Content-Type: application/json'],
            $body,
            15
        );
        $row  = $res['data'][0] ?? null;
        $code = (string)($row['code'] ?? ($res['code'] ?? ''));

        if ($status === 401 && $try === 0) {               // INVALID_TOKEN / expired: refresh once and retry
            continue;
        }
        if (in_array($status, [200, 201, 202], true) && $code === 'SUCCESS') {
            return ['ok' => true, 'id' => (string)($row['details']['id'] ?? ''), 'error' => null];
        }
        if ($code === 'DUPLICATE_DATA') {                  // CRM's duplicate rule matched: the lead already exists
            return ['ok' => true, 'id' => (string)($row['details']['duplicate_record']['id'] ?? ($row['details']['id'] ?? '')), 'error' => 'Duplicate in CRM'];
        }
        $msg = trim('HTTP ' . $status . ' ' . $code . ' ' . (string)($row['message'] ?? ($res['message'] ?? '')))
             . (isset($row['details']['api_name']) ? ' (field ' . $row['details']['api_name'] . ')' : '');
        error_log('TPSL enquiry: Zoho lead not created: ' . $msg);
        return ['ok' => false, 'id' => null, 'error' => mb_substr($msg, 0, 255)];
    }
    return ['ok' => false, 'id' => null, 'error' => 'Zoho rejected the access token'];
}

/** Sends one saved enquiry to Zoho and records the result. Returns the zohoCreateLead() result. */
function pushToZoho(PDO $pdo, array $e): array
{
    $r = zohoCreateLead($e);
    try {
        $pdo->prepare('UPDATE enquiries SET zoho_status = ?, zoho_lead_id = ?, zoho_error = ?,
                       zoho_attempts = LEAST(zoho_attempts + 1, 255) WHERE id = ?')
            ->execute([$r['ok'] ? 'sent' : 'failed', $r['id'] ?: null, $r['error'], $e['id']]);
    } catch (Throwable $ex) {
        error_log('TPSL enquiry: could not record Zoho result: ' . $ex->getMessage());
    }
    return $r;
}

/* =====================================================================
 * RETRY mode (run by the cPanel cron job, never from the web)
 * ===================================================================== */

if (PHP_SAPI === 'cli') {
    if (($argv[1] ?? '') !== 'retry-zoho') {
        fwrite(STDERR, "Usage: php enquiry.php retry-zoho\n");
        exit(2);
    }
    $pdo = db();
    if (!$pdo || !zohoConfigured()) {
        fwrite(STDERR, "Database or Zoho settings missing in tpsl-db-config.php\n");
        exit(1);
    }
    $rows = $pdo->prepare("SELECT * FROM enquiries
                           WHERE zoho_status IN ('pending','failed') AND zoho_attempts < ?
                             AND submitted_at > UTC_TIMESTAMP() - INTERVAL ? DAY
                           ORDER BY id LIMIT 50");
    $rows->execute([ZOHO_MAX_ATTEMPTS, ZOHO_RETRY_DAYS]);
    $sent = $failed = 0;
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $e) {
        pushToZoho($pdo, $e)['ok'] ? $sent++ : $failed++;
    }
    echo gmdate('Y-m-d H:i:s') . " UTC  Zoho retry: {$sent} sent, {$failed} still failing\n";
    exit(0);
}

/* =====================================================================
 * WEB: handle a form submission
 * ===================================================================== */

header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$wantsJson = (isset($_SERVER['HTTP_ACCEPT']) && str_contains($_SERVER['HTTP_ACCEPT'], 'application/json'));

function respond(bool $ok, string $message, int $code = 200): never
{
    global $wantsJson;
    http_response_code($code);
    if ($wantsJson) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => $ok, 'message' => $message]);
    } elseif ($ok) {
        header('Location: /thank-you.html', true, 303);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
    }
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respond(false, 'Method not allowed.', 405);
}

/* Same-origin check (blocks cross-site form posting). */
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
$originHost = $origin ? parse_url($origin, PHP_URL_HOST) : null;
if ($originHost !== null && !in_array(strtolower((string)$originHost), ALLOWED_HOSTS, true)) {
    respond(false, 'Invalid request origin.', 403);
}

/* Honeypot: real users never fill this hidden field. Pretend success for bots. */
if (!empty($_POST['website'])) {
    respond(true, 'Thank you.');
}

/* Rate limit per IP (hashed; no raw IP is written to disk). */
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$bucket = sys_get_temp_dir() . '/tpsl_rl_' . hash('sha256', $ip . date('YmdH'));
$count = is_file($bucket) ? (int)file_get_contents($bucket) : 0;
if ($count >= MAX_PER_HOUR) {
    respond(false, 'Too many submissions. Please try again later.', 429);
}
@file_put_contents($bucket, (string)($count + 1), LOCK_EX);

/* Validate input. */
function field(string $key, int $max): string
{
    $v = trim((string)($_POST[$key] ?? ''));
    $v = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $v) ?? '';
    return mb_substr($v, 0, $max);
}
function oneLine(string $v): string
{
    return trim(preg_replace('/[\r\n]+/', ' ', $v) ?? '');
}

$name    = oneLine(field('full_name', 100));
$company = oneLine(field('company', 150));
$email   = oneLine(field('email', 150));
$phone   = oneLine(field('phone', 16));
$type    = oneLine(field('enquiry_type', 80));
$message = field('message', 2000);
$consent = ($_POST['consent'] ?? '') === 'yes';

$errors = [];
if ($name === '')                                         $errors[] = 'name';
if ($company === '')                                      $errors[] = 'company';
if (!filter_var($email, FILTER_VALIDATE_EMAIL))           $errors[] = 'email';
if (!preg_match('/^\+?[0-9][0-9\s-]{7,15}$/', $phone))    $errors[] = 'phone';
if (!in_array($type, ENQUIRY_TYPES, true))                $errors[] = 'enquiry type';
if ($message === '')                                      $errors[] = 'message';
if (!$consent)                                            $errors[] = 'consent';

if ($errors) {
    respond(false, 'Please check the following: ' . implode(', ', $errors) . '.', 422);
}

/* Reject messages that look like they contain card numbers (PCI hygiene). */
if (preg_match('/\b(?:\d[ -]?){13,19}\b/', $message)) {
    respond(false, 'For your security, please do not include card or account numbers in your message.', 422);
}

$submittedAt = gmdate('Y-m-d H:i:s');
$source = mb_substr(oneLine((string)parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''), PHP_URL_PATH)), 0, 120);
$successMessage = 'Thank you for contacting TPSL! Your enquiry has been submitted successfully. '
                . 'Our team will review your request and get in touch with you shortly. We appreciate your interest in TPSL.';

/* ---------- 1. Save to the database ---------- */
$pdo = db();
$useZoho = zohoConfigured();
$enquiryId = null;
if ($pdo) {
    try {
        /* Repeated submission (double click, refresh, resend): same email + type + message within a few minutes. */
        $dup = $pdo->prepare('SELECT id FROM enquiries WHERE email = ? AND enquiry_type = ? AND message = ?
                              AND submitted_at > UTC_TIMESTAMP() - INTERVAL ? MINUTE LIMIT 1');
        $dup->execute([$email, $type, $message, DUPLICATE_WINDOW_MIN]);
        if ($dup->fetchColumn() !== false) {
            respond(true, $successMessage);
        }
        $stmt = $pdo->prepare('INSERT INTO enquiries
            (submitted_at, full_name, company, email, phone, enquiry_type, message, source_page, consent, zoho_status)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?)');
        $stmt->execute([$submittedAt, $name, $company, $email, $phone, $type, $message, $source ?: null, $useZoho ? 'pending' : 'off']);
        $enquiryId = (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        error_log('TPSL enquiry: database insert failed: ' . $e->getMessage());
    }
}

/* ---------- 2. Create the Lead in Zoho CRM ---------- */
$zoho = null;
if ($useZoho) {
    $record = ['id' => $enquiryId, 'full_name' => $name, 'company' => $company, 'email' => $email,
               'phone' => $phone, 'enquiry_type' => $type, 'message' => $message, 'consent' => $consent];
    $zoho = ($pdo && $enquiryId) ? pushToZoho($pdo, $record) : zohoCreateLead($record);
}

/* ---------- 3. Email the enquiry ---------- */
$ref = $enquiryId ? "Reference:    #{$enquiryId}\n" : '';
$crm = '';
if ($zoho !== null) {
    $crm = $zoho['ok']
        ? "Zoho CRM:     Lead created" . ($zoho['id'] ? " (ID {$zoho['id']})" : '') . "\n"
        : "Zoho CRM:     NOT created yet" . ($enquiryId ? ' – the website will retry automatically' : '') . "\n";
}
$body = "New website enquiry\n"
      . "-------------------\n"
      . $ref
      . $crm
      . "Name:         {$name}\n"
      . "Company:      {$company}\n"
      . "Email:        {$email}\n"
      . "Phone:        {$phone}\n"
      . "Enquiry type: {$type}\n"
      . "Submitted:    {$submittedAt} UTC\n\n"
      . "Message:\n{$message}\n";

$headers = [
    'From: TPSL Website <' . FROM_ADDRESS . '>',
    'Reply-To: ' . $email,
    'Content-Type: text/plain; charset=UTF-8',
    'X-Mailer: TPSL-Website',
];

$subject = '=?UTF-8?B?' . base64_encode('Website enquiry' . ($enquiryId ? " #{$enquiryId}" : '') . ': ' . $type . ' – ' . $company) . '?=';
$recipients = !empty(settings()['recipients']) ? (array)settings()['recipients'] : RECIPIENTS;
$sent = @mail(implode(',', $recipients), $subject, $body, implode("\r\n", $headers), '-f' . FROM_ADDRESS);

if ($sent && $pdo && $enquiryId) {
    try {
        $pdo->prepare('UPDATE enquiries SET email_sent = 1 WHERE id = ?')->execute([$enquiryId]);
    } catch (Throwable $e) {
        error_log('TPSL enquiry: could not mark email_sent: ' . $e->getMessage());
    }
}
if (!$sent) {
    error_log('TPSL enquiry: mail() failed' . ($enquiryId ? " (saved as #{$enquiryId})" : ''));
}

/* ---------- Result for the visitor ----------
 * Success when the Lead is in Zoho, or when the enquiry is safely stored for the
 * automatic Zoho retry (database) or delivered by email. Only if nothing worked
 * does the visitor see an error and get asked to try again. */
$zohoOk = $zoho !== null && $zoho['ok'];
if (!$zohoOk && !$enquiryId && !$sent) {
    respond(false, 'We could not submit your enquiry right now. Please try again or write to us directly.', 500);
}
respond(true, $successMessage);
