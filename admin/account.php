<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content.php';

enforce_session_timeout();
$session_user = current_user();
if (!$session_user) {
    header('Location: ' . base_path('admin/index.php'));
    exit;
}

$db = get_db();
$user_id = (int)$session_user['id'];

$stmt = $db->prepare('SELECT id, username, email, password_hash, status, created_at FROM users WHERE id = :id LIMIT 1');
$stmt->execute(['id' => $user_id]);
$account = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$account || (int)$account['status'] !== 1) {
    $_SESSION = [];
    session_destroy();
    header('Location: ' . base_path('admin/index.php'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'change_password') {
    validate_csrf();

    $current_password = $_POST['current_password'] ?? '';
    $new_password     = $_POST['new_password'] ?? '';
    $confirm_password = $_POST['confirm_password'] ?? '';

    if ($current_password === '' || $new_password === '' || $confirm_password === '') {
        set_flash('error', 'All password fields are required.');
    } elseif (!password_verify($current_password, (string)$account['password_hash'])) {
        set_flash('error', 'Your current password is incorrect.');
    } elseif (strlen($new_password) < 8) {
        set_flash('error', 'New password must be at least 8 characters long.');
    } elseif (!hash_equals($new_password, $confirm_password)) {
        set_flash('error', 'New password and confirmation password do not match.');
    } else {
        $new_hash = password_hash($new_password, PASSWORD_DEFAULT);
        $upd = $db->prepare('UPDATE users SET password_hash = :hash WHERE id = :id');
        $upd->execute([
            'hash' => $new_hash,
            'id'   => $user_id,
        ]);
        $account['password_hash'] = $new_hash;
        watchdog('auth', "User '{$account['username']}' updated their account password.", 'notice');
        set_flash('success', 'Your password has been updated.');
    }

    header('Location: ' . base_path('admin/account.php'));
    exit;
}

$roles_list = $session_user['roles'] ?? [];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>My Account - FRNP CMS</title>
    <link rel="stylesheet" href="<?= base_path('assets/css/admin.css') ?>">
</head>
<body>
    <div class="admin-wrapper">
        <aside class="admin-nav">
            <?php if (file_exists(__DIR__ . '/nav.php')) { require __DIR__ . '/nav.php'; } ?>
        </aside>
        <main class="admin-main">
            <h1>My Account</h1>
            <?php render_flash_messages(); ?>

            <section class="card" style="margin-bottom: 20px;">
                <h3>Account Information</h3>
                <p><strong>Username:</strong> <?= htmlspecialchars((string)$account['username']) ?></p>
                <p><strong>Email:</strong> <?= htmlspecialchars((string)$account['email']) ?></p>
                <p>
                    <strong>Roles:</strong>
                    <?= !empty($roles_list) ? htmlspecialchars(implode(', ', $roles_list)) : 'Authenticated User' ?>
                </p>
                <p>
                    <strong>Member Since:</strong>
                    <?= !empty($account['created_at']) ? htmlspecialchars(date('M j, Y', strtotime((string)$account['created_at']))) : 'N/A' ?>
                </p>
            </section>

            <section class="card">
                <h3>Change Password (Optional)</h3>
                <form method="POST" action="">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(get_csrf_token()) ?>">
                    <input type="hidden" name="action" value="change_password">

                    <div class="form-row">
                        <label for="current_password">Current Password *</label>
                        <input type="password" id="current_password" name="current_password" required>
                    </div>

                    <div class="form-row">
                        <label for="new_password">New Password (min. 8 characters) *</label>
                        <input type="password" id="new_password" name="new_password" minlength="8" required>
                    </div>

                    <div class="form-row">
                        <label for="confirm_password">Confirm New Password *</label>
                        <input type="password" id="confirm_password" name="confirm_password" minlength="8" required>
                    </div>

                    <button type="submit" class="btn-primary">Update Password</button>
                </form>
            </section>
        </main>
    </div>
</body>
</html>
