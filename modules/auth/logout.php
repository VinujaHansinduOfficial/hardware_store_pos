<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;

Auth::logout($pdo);
$loginUrl = BASE_URL . '/modules/auth/login.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta http-equiv="refresh" content="1;url=<?= e($loginUrl) ?>">
    <title>Signing out…</title>
</head>
<body style="font-family:system-ui,sans-serif;padding:40px;text-align:center;">
<p>Signing out and clearing local cache…</p>
<script>
(async function () {
    try {
        if ('caches' in window) {
            const keys = await caches.keys();
            await Promise.all(keys.map(k => caches.delete(k)));
        }
        sessionStorage.clear();
    } catch (_) {}
    window.location.replace(<?= json_encode($loginUrl) ?>);
})();
</script>
</body>
</html>
