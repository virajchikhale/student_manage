<?php
/*
 * Shared bootstrap: configuration from the environment, PDO connection, hardened
 * session, CSRF, JSON helpers and mail. Every page and API endpoint includes this.
 */
declare(strict_types=1);

function env(string $key, ?string $default = null): ?string
{
    $v = getenv($key);
    return ($v === false || $v === '') ? $default : $v;
}

date_default_timezone_set(env('APP_TIMEZONE', 'Asia/Kolkata'));

function demo_mode(): bool
{
    return in_array(strtolower((string) env('DEMO', 'false')), ['true', '1', 'yes'], true);
}

/** Role => table (the only table names that ever reach SQL), label and landing page. */
const ROLES = [
    'admin'     => ['table' => 'admin_reg',     'label' => 'Admin',     'home' => 'admin/dashboard.php',
                    'login' => 'admin/index.php'],
    'principal' => ['table' => 'principal_reg', 'label' => 'Principal', 'home' => 'portal/index.php',
                    'login' => 'login/principal_reg.php'],
    'hod'       => ['table' => 'hod_reg',       'label' => 'HOD',       'home' => 'portal/index.php',
                    'login' => 'login/hod_login.php'],
    'teacher'   => ['table' => 'teacher_reg',   'label' => 'Teacher',   'home' => 'portal/index.php',
                    'login' => 'login/teacher_reg.php'],
    'student'   => ['table' => 'student',       'label' => 'Student',   'home' => 'portal/index.php',
                    'login' => 'login/student_login.php'],
];

function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            env('DB_HOST', 'localhost'),
            env('DB_PORT', '5432'),
            env('DB_NAME', 'student_management')
        );
        $pdo = new PDO($dsn, env('DB_USER', 'postgres'), env('DB_PASSWORD', ''), [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]);
    }
    return $pdo;
}

/** URL path of the application root (works at the docroot or in a sub-folder like /student_manage). */
function app_root(): string
{
    $docroot = rtrim(str_replace('\\', '/', (string) ($_SERVER['DOCUMENT_ROOT'] ?? '')), '/');
    $app     = str_replace('\\', '/', dirname(__DIR__));
    return ($docroot !== '' && str_starts_with($app, $docroot)) ? substr($app, strlen($docroot)) : '';
}

function url(string $path = ''): string
{
    return app_root() . '/' . ltrim($path, '/');
}

/** Behind a reverse proxy that terminates TLS, set TRUST_PROXY=true so X-Forwarded-* headers are honoured. */
function trust_proxy(): bool
{
    return in_array(strtolower((string) env('TRUST_PROXY', 'false')), ['true', '1', 'yes'], true);
}

function is_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') {
        return true;
    }
    return trust_proxy() && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

/** The caller's address. X-Forwarded-For is only read when TRUST_PROXY=true, and then only its last entry
 *  (the one our own proxy appended), because earlier entries are client-controlled. */
function client_ip(): string
{
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
    if (trust_proxy() && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']));
        $last  = end($parts);
        if ($last !== false && filter_var($last, FILTER_VALIDATE_IP) !== false) {
            $ip = $last;
        }
    }
    return $ip;
}

if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
    $secureCookie = match (strtolower((string) env('COOKIE_SECURE', 'auto'))) {
        'true', '1', 'yes' => true,
        'false', '0', 'no' => false,
        default            => is_https(),
    };
    session_name('SMSSESSID');
    session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'path' => '/', 'secure' => $secureCookie]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    session_start();
    if (is_https()) {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

function e(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/* ---------- CSRF ---------- */

function csrf_token(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}

/** Put inside <head>: exposes the CSRF token and app root to js/auth.js. */
function head_meta(): string
{
    return '<meta name="csrf-token" content="' . e(csrf_token()) . '">'
         . '<script>window.APP_ROOT=' . json_encode(app_root()) . ';</script>';
}

/* ---------- Auth ---------- */

function current_user(): ?array
{
    $a = $_SESSION['auth'] ?? null;
    if (!$a || !isset(ROLES[$a['role']])) {
        return null;
    }
    $st = db()->prepare('SELECT * FROM ' . ROLES[$a['role']]['table'] . ' WHERE id = ?');
    $st->execute([$a['id']]);
    $u = $st->fetch();
    // account deleted, waiting for approval, made inactive, or password changed since this session signed in
    if (!$u || !is_approved($u) || is_inactive($u) || !hash_equals(password_mark($u['password']), (string) ($a['pw'] ?? ''))) {
        unset($_SESSION['auth']);
        return null;
    }
    $u['role'] = $a['role'];
    return $u;
}

/** For pages: returns the logged-in user or redirects to that role's login page. */
function require_login(string ...$roles): array
{
    $u = current_user();
    if (!$u || ($roles && !in_array($u['role'], $roles, true))) {
        header('Location: ' . url($roles ? ROLES[$roles[0]]['login'] : 'index.php'));
        exit;
    }
    return $u;
}

function login_session(string $role, int $id, string $passwordHash): void
{
    session_regenerate_id(true);
    $_SESSION['auth'] = ['role' => $role, 'id' => $id, 'pw' => password_mark($passwordHash)];
}

/** Kept in the session, so changing the password ends every session opened with the old one. */
function password_mark(string $passwordHash): string
{
    return hash('sha256', $passwordHash);
}

/** Teachers and HODs who signed up wait for approval; the other tables have no such column. */
function is_approved(array $account): bool
{
    return (bool) ($account['approved'] ?? true);
}

/** Only students have a status. Graduated students keep access to their own results. */
function is_inactive(array $account): bool
{
    return ($account['status'] ?? '') === 'inactive';
}

/** Account by email, ignoring case. If two accounts differ only in case, only the exact spelling matches. */
function find_account(string $role, string $email): ?array
{
    $st = db()->prepare('SELECT * FROM ' . ROLES[$role]['table'] . ' WHERE lower(email) = ? ORDER BY (email = ?) DESC LIMIT 2');
    $st->execute([strtolower($email), $email]);
    $rows = $st->fetchAll();
    if (count($rows) > 1 && $rows[0]['email'] !== $email) {
        return null;
    }
    return $rows[0] ?? null;
}

/** Admin sign-up is only open for the very first admin, or to a logged-in admin adding another. */
function admin_signup_open(): bool
{
    $u = current_user();
    if ($u && $u['role'] === 'admin') {
        return true;
    }
    return (int) db()->query('SELECT COUNT(*) FROM admin_reg')->fetchColumn() === 0;
}

/* ---------- JSON API helpers ---------- */

function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(string $message, int $status = 400): never
{
    json_out(['ok' => false, 'error' => $message], $status);
}

/** First thing in every API endpoint: POST only, valid CSRF token, uncaught errors become JSON. */
function api_guard(): void
{
    set_exception_handler(function (Throwable $t): void {
        error_log('API error: ' . $t);
        fail('Server error, please try again.', 500);
    });
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        fail('POST required', 405);
    }
    $sent = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    if (!hash_equals(csrf_token(), (string) $sent)) {
        fail('Session expired, please reload the page.', 403);
    }
}

function post(string $key): string
{
    $v = $_POST[$key] ?? '';
    return is_string($v) ? trim($v) : '';
}

function role_param(string $key = 'role'): string
{
    $r = post($key);
    if (!isset(ROLES[$r])) {
        fail('Unknown role');
    }
    return $r;
}

/** Sign-up tells callers whether an email or phone is registered, so cap how often one address may ask. */
function limit_identity_checks(): void
{
    rate_limit_or_fail('identity_ip', client_ip(), 120, 3600, 'Too many checks. Please try again in an hour.');
}

/** Is this email (in any letter case) or phone already used by any role? */
function identity_taken(string $column, string $value): bool
{
    if ($column === 'email') {
        $column = 'lower(email)';
        $value  = strtolower($value);
    }
    foreach (ROLES as $r) {
        $st = db()->prepare("SELECT 1 FROM {$r['table']} WHERE $column = ? LIMIT 1");
        $st->execute([$value]);
        if ($st->fetchColumn()) {
            return true;
        }
    }
    return false;
}

function valid_email(string $s): bool
{
    return strlen($s) <= 255 && filter_var($s, FILTER_VALIDATE_EMAIL) !== false;
}

function valid_phone(string $s): bool
{
    return (bool) preg_match('/^\+?[0-9][0-9 \-]{6,18}$/', $s);
}

/* ---------- OTP (kept in the session, never sent to the browser except in DEMO) ---------- */

function otp_key(string $purpose, string $role, string $email): string
{
    return $purpose . '|' . $role . '|' . $email;
}

function otp_issue(string $purpose, string $role, string $email): string
{
    $k = otp_key($purpose, $role, $email);
    $prev = $_SESSION['otp'][$k] ?? null;
    if ($prev && time() - $prev['sent'] < 30) {
        fail('Please wait a few seconds before requesting another OTP.', 429);
    }
    $otp = (string) random_int(100000, 999999);
    $_SESSION['otp'][$k] = [
        'hash'  => hash_hmac('sha256', $otp, csrf_token()),
        'exp'   => time() + 600,
        'tries' => 0,
        'sent'  => time(),
    ];
    return $otp;
}

/** Single-use check: returns true once, then the OTP is gone. */
function otp_consume(string $purpose, string $role, string $email, string $otp): bool
{
    $k = otp_key($purpose, $role, $email);
    $rec = $_SESSION['otp'][$k] ?? null;
    if (!$rec || $rec['exp'] < time() || $rec['tries'] >= 5) {
        unset($_SESSION['otp'][$k]);
        return false;
    }
    if (!hash_equals($rec['hash'], hash_hmac('sha256', $otp, csrf_token()))) {
        $_SESSION['otp'][$k]['tries']++;
        return false;
    }
    unset($_SESSION['otp'][$k]);
    return true;
}

/* ---------- Rate limiting (stored in the database, so it cannot be dodged by dropping the session cookie) ---------- */

function rate_key(string $subject): string
{
    return hash('sha256', strtolower($subject));
}

/** Count one event in a fixed window and return how many have happened in it. */
function rate_hit(string $bucket, string $subject, int $windowSec): int
{
    if (random_int(1, 100) === 1) {   // prune stale rows now and then
        db()->exec("DELETE FROM rate_limit WHERE window_start < now() - interval '1 day'");
    }
    $st = db()->prepare(
        "INSERT INTO rate_limit (bucket, subject, hits, window_start) VALUES (?, ?, 1, now())
         ON CONFLICT (bucket, subject) DO UPDATE SET
           hits = CASE WHEN rate_limit.window_start < now() - (?::int * interval '1 second') THEN 1 ELSE rate_limit.hits + 1 END,
           window_start = CASE WHEN rate_limit.window_start < now() - (?::int * interval '1 second') THEN now() ELSE rate_limit.window_start END
         RETURNING hits"
    );
    $st->execute([$bucket, rate_key($subject), $windowSec, $windowSec]);
    return (int) $st->fetchColumn();
}

/** Has this subject already used up its allowance in the current window? (does not count) */
function rate_blocked(string $bucket, string $subject, int $max, int $windowSec): bool
{
    $st = db()->prepare(
        "SELECT hits FROM rate_limit WHERE bucket = ? AND subject = ? AND window_start >= now() - (?::int * interval '1 second')"
    );
    $st->execute([$bucket, rate_key($subject), $windowSec]);
    return (int) $st->fetchColumn() >= $max;
}

function rate_clear(string $bucket, string $subject): void
{
    db()->prepare('DELETE FROM rate_limit WHERE bucket = ? AND subject = ?')->execute([$bucket, rate_key($subject)]);
}

/** Count this request and answer 429 once the allowance is exceeded. */
function rate_limit_or_fail(string $bucket, string $subject, int $max, int $windowSec, string $message): void
{
    if (rate_hit($bucket, $subject, $windowSec) > $max) {
        header('Retry-After: ' . $windowSec);
        fail($message, 429);
    }
}

/* ---------- Mail ---------- */

function send_mail(string $to, string $subject, string $html): bool
{
    require_once __DIR__ . '/../email/phpmailer/src/Exception.php';
    require_once __DIR__ . '/../email/phpmailer/src/PHPMailer.php';
    require_once __DIR__ . '/../email/phpmailer/src/SMTP.php';
    try {
        $m = new PHPMailer\PHPMailer\PHPMailer(true);
        $m->isSMTP();
        $m->Host    = env('SMTP_HOST', 'localhost');
        $m->Port    = (int) env('SMTP_PORT', '1025');
        $m->Timeout = 5;
        $secure     = strtolower((string) env('SMTP_SECURE', 'none'));
        $m->SMTPSecure  = $secure === 'ssl' ? 'ssl' : ($secure === 'tls' ? 'tls' : '');
        $m->SMTPAutoTLS = $secure !== 'none';
        if (env('SMTP_USER')) {
            $m->SMTPAuth = true;
            $m->Username = (string) env('SMTP_USER');
            $m->Password = (string) env('SMTP_PASSWORD', '');
        }
        $m->setFrom((string) env('MAIL_FROM', 'no-reply@student.local'), (string) env('MAIL_FROM_NAME', 'Student Management'));
        $m->addAddress($to);
        $m->isHTML(true);
        $m->Subject = $subject;
        $m->Body    = $html;
        $m->send();
        return true;
    } catch (Throwable $t) {
        error_log('Mail to ' . $to . ' failed: ' . $t->getMessage());
        return false;
    }
}

/** Demo logins banner, shown on the login pages when DEMO=true. */
function demo_banner(string $role): string
{
    if (!demo_mode()) {
        return '';
    }
    $pw = e(env('DEMO_PASSWORD', 'demo12345'));
    $map = ['admin' => 'admin@demo.local', 'principal' => 'principal@demo.local',
            'hod' => 'hod.cs@demo.local', 'teacher' => 'teacher.cs1@demo.local', 'student' => 'student.cs1@demo.local'];
    return '<div style="background:#fff3cd;color:#664d03;border:1px solid #ffecb5;border-radius:6px;padding:8px 12px;margin:10px 0;font-size:13px;text-align:left">'
         . '<b>Demo mode</b> &mdash; sign in with <code>' . e($map[$role]) . '</code> / <code>' . $pw . '</code>'
         . '<br>Data is wiped when the demo stops. OTP codes are shown on screen.</div>';
}

require_once __DIR__ . '/domain.php';
require_once __DIR__ . '/layout.php';
require_once __DIR__ . '/dashboard.php';
