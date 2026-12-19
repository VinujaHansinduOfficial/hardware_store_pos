<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;

if (Auth::check()) {
    redirect(BASE_URL . '/modules/dashboard/index.php');
}

$error = '';
$next  = $_GET['next'] ?? (BASE_URL . '/modules/dashboard/index.php');
// Prevent open redirects
if (!str_starts_with($next, '/')) {
    $next = BASE_URL . '/modules/dashboard/index.php';
}

if (is_post()) {
    $username = trim($_POST['username'] ?? '');
    $password = (string)($_POST['password'] ?? '');
    if ($username === '' || $password === '') {
        $error = 'Please enter both username and password.';
    } elseif (Auth::attempt($pdo, $username, $password)) {
        Flash::set('success', 'Welcome back, ' . (Auth::user()['full_name'] ?? $username) . '!');
        redirect($next);
    } else {
        $error = 'Invalid username or password, or account is inactive.';
    }
}

$pageTitle = page_title('Sign In');
include __DIR__ . '/../../includes/header.php';
?>
<style>
.auth-shell {
    min-height: 100dvh;
    display: grid;
    place-items: center;
    padding: 24px 16px;
    position: relative;
    z-index: 1;
}
.auth-card {
    width: 100%;
    max-width: 420px;
    background: var(--surface);
    border: 1px solid var(--border);
    border-radius: var(--radius-lg);
    box-shadow: var(--shadow-lg);
    overflow: hidden;
}
.auth-banner {
    background: var(--dark);
    color: #fff;
    padding: 28px 28px 24px;
    border-block-end: 3px solid var(--primary);
    display: flex;
    align-items: center;
    gap: 14px;
}
.auth-banner h1 {
    color: #fff;
    font-size: 1.25rem;
    margin: 0;
}
.auth-banner p {
    margin: 2px 0 0;
    color: rgba(255, 255, 255, 0.65);
    font-size: 0.8rem;
    font-family: var(--font-mono);
}
.auth-body {
    padding: 26px 28px 28px;
}
.auth-hint {
    margin-block-start: 18px;
    padding: 10px 12px;
    background: var(--surface-subtle);
    border: 1px dashed var(--border-strong);
    border-radius: var(--radius-sm);
    font-size: 0.76rem;
    color: var(--muted);
    font-family: var(--font-mono);
}
</style>

<main class="auth-shell" id="main-content">
    <div class="auth-card">
        <div class="auth-banner">
            <span class="site-brand__mark" aria-hidden="true" style="width:44px;height:44px;">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" style="width:23px;height:23px;">
                    <path d="M14.7 6.3a1 1 0 000 1.4l1.6 1.6a1 1 0 001.4 0l3.77-3.77a6 6 0 01-7.94 7.94l-6.91 6.91a2.12 2.12 0 01-3-3l6.91-6.91a6 6 0 017.94-7.94l-3.76 3.76z"/>
                </svg>
            </span>
            <div>
                <h1><?= e(APP_NAME) ?></h1>
                <p>Staff Sign In &middot; Role-Based POS</p>
            </div>
        </div>

        <div class="auth-body">
            <?php if ($error !== ''): ?>
            <div class="alert alert-danger" role="alert"><?= e($error) ?></div>
            <?php endif; ?>

            <form method="post">
                <div class="mb-3">
                    <label class="form-label" for="loginUser">Username or Email</label>
                    <input id="loginUser" type="text" name="username" class="form-control" value="<?= e(old('username')) ?>" required autofocus autocomplete="username" placeholder="e.g. admin">
                </div>
                <div class="mb-3">
                    <label class="form-label" for="loginPass">Password</label>
                    <input id="loginPass" type="password" name="password" class="form-control" required autocomplete="current-password" placeholder="Enter your password">
                </div>
                <button type="submit" class="btn btn-primary btn-lg" style="width:100%;margin-block-start:6px;">Sign In to POS</button>
            </form>

            <div class="auth-hint">
                Default Admin: <strong>admin</strong> / <strong>admin123</strong><br>
                Change password under Users after first sign in.
            </div>
        </div>
    </div>
</main>
</body>
</html>
