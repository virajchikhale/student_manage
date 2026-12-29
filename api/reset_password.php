<?php
// Forgot password: {role, email, otp, password}
require_once __DIR__ . '/../includes/bootstrap.php';
api_guard();

$role  = role_param();
$email = post('email');
$pass  = $_POST['password'] ?? '';
$pass  = is_string($pass) ? $pass : '';

if (strlen($pass) < 8) {
    fail('Password must be at least 8 characters.');
}
$account = valid_email($email) ? find_account($role, $email) : null;
if (!$account || !otp_consume('forgot', $role, $account['email'], post('otp'))) {
    fail('Invalid or expired OTP.');
}

$table = ROLES[$role]['table'];
db()->prepare("UPDATE $table SET password = ? WHERE id = ?")->execute([password_hash($pass, PASSWORD_DEFAULT), $account['id']]);

send_mail($account['email'], 'Alert from ' . env('MAIL_FROM_NAME', 'Student Management'),
    'The password for ' . e($account['email']) . ' has been changed. If this was not you, contact your administrator.');
json_out(['ok' => true, 'redirect' => url(ROLES[$role]['login'])]);
