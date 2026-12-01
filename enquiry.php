<?php
/**
 * TPSL website — enquiry form handler.
 *
 * Every valid enquiry is (1) saved to a MySQL database and (2) emailed.
 * The visitor sees "thank you" if at least one of the two succeeds, so an
 * enquiry is never lost because of a mail problem.
 *
 * Database login details are NOT kept in this file. They are read from
 * tpsl-db-config.php, placed in the cPanel home folder (one level above
 * public_html), where the web can't reach it. See tpsl-db-config.sample.php.
 *
 * Requirements: PHP 8.1+ with PDO MySQL (standard on cPanel) and mail().
 *
 * CONFIGURE the constants below before go-live.
 */

declare(strict_types=1);

const RECIPIENTS    = ['sales@tpsl.in'];            // fallback only: set 'recipients' in tpsl-db-config.php
const FROM_ADDRESS  = 'no-reply@tpsl.in';           // TODO: must be a sender allowed by tpsl.in SPF/DKIM
const ALLOWED_HOSTS = ['www.tpsl.in', 'tpsl.in', 'dg4.335.mytemp.website'];   // live + cPanel preview address
const MAX_PER_HOUR  = 5;                             // submissions per IP per hour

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

$allowedTypes = [
    'In-Store Payments (POS, Soft POS, Sound Box)',
    'Online Payments (Gateway, Recurring, Payment Links)',
    'Cross-Border Payments', 'Value Added Services', 'Partnership', 'Existing Merchant Support', 'Other',
];

$errors = [];
if ($name === '')                                         $errors[] = 'name';
if ($company === '')                                      $errors[] = 'company';
if (!filter_var($email, FILTER_VALIDATE_EMAIL))           $errors[] = 'email';
if (!preg_match('/^\+?[0-9][0-9\s-]{7,15}$/', $phone))    $errors[] = 'phone';
if (!in_array($type, $allowedTypes, true))                $errors[] = 'enquiry type';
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

/* ---------- Private settings (database login, mailbox) ---------- */
function settings(): array
{
    static $cfg = null;
    if ($cfg !== null) return $cfg;
    foreach ([dirname(__DIR__, 2), dirname(__DIR__)] as $dir) {   // /home/<user>/  then  /home/<user>/public_html/
        $file = $dir . '/tpsl-db-config.php';
        if (is_file($file)) {
            $loaded = require $file;
            return $cfg = is_array($loaded) ? $loaded : [];
        }
    }
    error_log('TPSL enquiry: tpsl-db-config.php not found');
    return $cfg = [];
}

/* ---------- 1. Save to the database ---------- */
function db(): ?PDO
{
    $cfg = settings();
    if (empty($cfg['name']) || empty($cfg['user'])) {
        return null;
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
            KEY idx_submitted (submitted_at),
            KEY idx_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        return $pdo;
    } catch (Throwable $e) {
        error_log('TPSL enquiry: database connection failed: ' . $e->getMessage());
        return null;
    }
}

$pdo = db();
$enquiryId = null;
if ($pdo) {
    try {
        $stmt = $pdo->prepare('INSERT INTO enquiries
            (submitted_at, full_name, company, email, phone, enquiry_type, message, source_page, consent)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)');
        $stmt->execute([$submittedAt, $name, $company, $email, $phone, $type, $message, $source ?: null]);
        $enquiryId = (int)$pdo->lastInsertId();
    } catch (Throwable $e) {
        error_log('TPSL enquiry: database insert failed: ' . $e->getMessage());
    }
}

/* ---------- 2. Email the enquiry ---------- */
$ref = $enquiryId ? "Reference:    #{$enquiryId}\n" : '';
$body = "New website enquiry\n"
      . "-------------------\n"
      . $ref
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

if (!$sent && !$enquiryId) {
    respond(false, 'We could not submit your enquiry right now. Please try again or write to us directly.', 500);
}

respond(true, 'Thank you. Your enquiry has been received.');
