<?php
// Teacher and HOD sign-ups: {action: approve | reject, role, id}. A principal decides on both, an HOD on own teachers.
require_once __DIR__ . '/../includes/bootstrap.php';
api_guard();
$me   = api_user('principal', 'hod');
$pdo  = db();
$role = role_param();
if (!in_array($role, $me['role'] === 'principal' ? ['hod', 'teacher'] : ['teacher'], true)) {
    fail('You are not allowed to do that.', 403);
}
$table = ROLES[$role]['table'];

$st = $pdo->prepare("SELECT * FROM $table WHERE id = ? AND NOT approved");
$st->execute([(int) post('id')]);
$account = $st->fetch() ?: fail('This sign-up is no longer waiting for approval.', 404);
$deptId = $account['department_id'] === null ? null : (int) $account['department_id'];
if (!can_manage_dept($me, $deptId)) {
    fail('You can only approve teachers of your own department.', 403);
}

switch (post('action')) {
    case 'approve':
        $pdo->prepare("UPDATE $table SET approved = TRUE WHERE id = ?")->execute([$account['id']]);
        send_mail($account['email'], 'Account approved - ' . env('MAIL_FROM_NAME', 'Student Management'),
            'Your ' . ROLES[$role]['label'] . ' account has been approved. You can now sign in.');
        break;

    case 'reject':
        $pdo->beginTransaction();
        $st = $pdo->prepare("DELETE FROM $table WHERE id = ? AND NOT approved");
        $st->execute([$account['id']]);
        if ($role === 'hod' && $st->rowCount() === 1) {
            $pdo->prepare('UPDATE department SET status = 0 WHERE id = ?')->execute([$deptId]);
        }
        $pdo->commit();
        break;

    default:
        fail('Unknown action');
}
json_out(['ok' => true]);
