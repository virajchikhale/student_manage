<?php
// {role, email, password} -> starts the session
require_once __DIR__ . '/../includes/bootstrap.php';
api_guard();

$role  = role_param();
$email = post('email');
$pass  = $_POST['password'] ?? '';
$pass  = is_string($pass) ? $pass : '';

// Failed attempts are counted per (address, account) and per address, in the database
$ip       = client_ip();
$acctKey  = $ip . '|' . $role . '|' . $email;
$tooMany  = 'Too many attempts. Please wait 15 minutes and try again.';
if (rate_blocked('login', $acctKey, 5, 900) || rate_blocked('login_ip', $ip, 30, 900)) {
    header('Retry-After: 900');
    fail($tooMany, 429);
}

$table = ROLES[$role]['table'];
$u = find_account($role, $email);

$ok = false;
if ($u) {
    if (password_verify($pass, $u['password'])) {
        $ok = true;
        if (password_needs_rehash($u['password'], PASSWORD_DEFAULT)) {
            $u['password'] = password_hash($pass, PASSWORD_DEFAULT);
            db()->prepare("UPDATE $table SET password = ? WHERE id = ?")->execute([$u['password'], $u['id']]);
        }
    } elseif (strlen($u['password']) === 32 && hash_equals($u['password'], md5($pass))) {
        // Account created by the old version (unsalted MD5): accept once and upgrade the hash
        $ok = true;
        $u['password'] = password_hash($pass, PASSWORD_DEFAULT);
        db()->prepare("UPDATE $table SET password = ? WHERE id = ?")->execute([$u['password'], $u['id']]);
    }
} else {
    password_verify($pass, '$2y$10$usesomesillystringforsaltsalt.0123456789abcdefghijklmn'); // equalise timing
}

if (!$ok) {
    rate_hit('login', $acctKey, 900);
    rate_hit('login_ip', $ip, 900);
    fail('Incorrect email or password.', 401);
}

rate_clear('login', $acctKey);
if (!is_approved($u)) {
    fail('Your account is waiting for approval.', 403);
}
if (is_inactive($u)) {
    fail('Your account is inactive. Please contact your department.', 403);
}
login_session($role, (int) $u['id'], $u['password']);
json_out(['ok' => true, 'redirect' => url(ROLES[$role]['home'])]);
