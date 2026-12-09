<?php
declare(strict_types=1);
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/content.php';

function is_site_admin_user(): bool {
    $user = current_user();
    if (!$user) {
        return false;
    }

    if (in_array('administrator', $user['roles'] ?? [], true)) {
        return true;
    }

    return user_has_permission('administer_site');
}

function resolve_admin_landing_url(): string {
    if (is_site_admin_user()) {
        return base_path('admin/index.php');
    }

    return base_path('admin/account.php');
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';

    if (authenticate_user($username, $password)) {
        header('Location: ' . resolve_admin_landing_url());
        exit;
    } else {
        $error = 'Invalid credentials or account disabled.';
    }
}

$user = current_user();
if ($user && !is_site_admin_user()) {
    header('Location: ' . base_path('admin/account.php'));
    exit;
}
?>
<!DOCTYPE html>
<html>
<head>
    <title><?= $user ? 'Admin Dashboard' : 'Login' ?> - FRNP CMS Admin</title>
    <link rel="stylesheet" href="<?= base_path('assets/css/admin.css') ?>">
    <style>
        .login-box { max-width: 420px; margin: 100px auto; background: #fff; padding: 30px; border-radius: 4px; box-shadow: 0 4px 15px rgba(0,0,0,0.1); border-top: 4px solid #003366; }
        .login-box h2 { margin-bottom: 20px; color: #003366; }
    </style>
</head>
<body style="background: #f0f2f5;">
    <?php if ($user): ?>
        <div class="admin-wrapper">
            <aside class="admin-nav">
                <?php if (file_exists(__DIR__ . '/nav.php')) { require __DIR__ . '/nav.php'; } ?>
            </aside>
            <main class="admin-main">
                <h1>Admin Dashboard</h1>
                <p>Welcome back, <strong><?= htmlspecialchars((string)$user['username']) ?></strong>. Use the navigation menu to manage site modules.</p>
            </main>
        </div>
    <?php else: ?>
        <div class="login-box">
            <h2>FRNP CMS Login</h2>
            <?php if ($error): ?><div class="notice" style="background:#fee; border-color:#c00; color:#c00;"><?= htmlspecialchars($error) ?></div><?php endif; ?>
            <form method="POST">
                <div class="form-row">
                    <label>Username</label>
                    <input type="text" name="username" required autofocus>
                </div>
                <div class="form-row">
                    <label>Password</label>
                    <input type="password" name="password" required>
                </div>
                <button type="submit" class="btn-primary" style="width: 100%; margin-top: 10px;">Sign In</button>
            </form>
        </div>
    <?php endif; ?>
</body>
</html>
