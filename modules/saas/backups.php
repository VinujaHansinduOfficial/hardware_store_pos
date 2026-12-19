<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Services\BackupService;

Auth::requirePermission($pdo, 'saas.manage');

// Authenticated secure download
if (isset($_GET['download'])) {
    $fname = basename((string)$_GET['download']);
    $path  = BackupService::backupDir() . DIRECTORY_SEPARATOR . $fname;
    if (preg_match('/^backup_\d{8}_\d{6}\.sql(\.enc)?$/', $fname) && is_file($path)) {
        header('Content-Type: application/octet-stream');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        header('Content-Length: ' . filesize($path));
        readfile($path);
        exit;
    }
    Flash::set('danger', 'Backup file not found on disk.');
    redirect('backups.php');
}

if (is_post()) {
    $act = (string)($_POST['form_action'] ?? 'create_backup');
    if ($act === 'verify_backup') {
        try {
            $v = BackupService::verifyBackup($pdo, (string)($_POST['filename'] ?? ''));
            Flash::set('success', "Verified '{$v['filename']}': SHA-256 valid, decrypted cleanly ({$v['table_creates']} tables, " . number_format($v['sql_bytes'] / 1024, 1) . ' KB SQL).');
        } catch (Throwable $e) {
            Flash::set('danger', $e->getMessage());
        }
        redirect('backups.php');
    }

    $encrypt = isset($_POST['encrypt']);
    try {
        $res = BackupService::createBackup($pdo, $encrypt, Auth::user()['username'] ?? 'admin', 30);
        Flash::set('success', "Backup '{$res['filename']}' created ({$res['tables']} tables, " . number_format($res['size'] / 1024, 1) . ' KB).');
    } catch (Throwable $e) {
        \App\Core\ErrorHandler::log('BACKUP_ERR', $e->getMessage());
        Flash::set('danger', 'Backup failed. Check server logs for details.');
    }
    redirect('backups.php');
}

$logs = $pdo->query("SELECT * FROM backup_logs ORDER BY created_at DESC LIMIT 50")->fetchAll();
$backupDir = BackupService::backupDir();

$pageTitle = page_title('Automated Encrypted Backups');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Automated Encrypted Backups</h1>
        <p class="page-head__sub">AES-256-CBC encrypted MySQL snapshots with SHA-256 checksums and nightly cron automation</p>
    </div>
</div>

<?php include __DIR__ . '/_nav.php'; ?>

<div style="display:grid;grid-template-columns:360px minmax(0,1fr);gap:18px;align-items:start;">
    <div style="display:flex;flex-direction:column;gap:16px;">
        <section class="card">
            <div class="card-header"><h2 class="card-header__title">Run Manual Backup</h2></div>
            <div class="card-body">
                <form method="post">
                    <?= csrf_field() ?>
                    <input type="hidden" name="form_action" value="create_backup">
                    <div class="mb-3" style="display:flex;align-items:center;gap:8px;">
                        <input id="bkEnc" type="checkbox" name="encrypt" value="1" checked style="width:18px;height:18px;accent-color:var(--primary);">
                        <label for="bkEnc" style="font-size:0.88rem;font-weight:600;margin:0;cursor:pointer;">Encrypt with AES-256-CBC (.sql.enc)</label>
                    </div>
                    <p style="font-size:0.8rem;color:var(--muted);margin-top:0;">
                        Stored in protected directory <code>storage/backups/</code>. Retention automatically keeps the latest 30 snapshots.
                    </p>
                    <button type="submit" class="btn btn-primary" style="width:100%;">Create Encrypted Backup Now</button>
                </form>
            </div>
        </section>

        <section class="card">
            <div class="card-header"><h2 class="card-header__title">Nightly Cron Automation</h2></div>
            <div class="card-body">
                <p style="font-size:0.82rem;color:var(--muted);margin-top:0;">Add to Ubuntu VPS crontab (<code>crontab -e</code>) for daily 2:00 AM encrypted backups:</p>
                <pre style="background:var(--dark);color:#ff9b3d;padding:10px 12px;border-radius:var(--radius-sm);font-size:0.74rem;overflow-x:auto;margin:0;">0 2 * * * /usr/bin/php /var/www/hardware-pos/cli/run_backup.php >> /var/log/hwpos-backup.log 2>&1</pre>
            </div>
        </section>
    </div>

    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">Backup History</h2>
            <span class="toolbar-meta"><?= count($logs) ?> snapshots</span>
        </div>
        <?php if (empty($logs)): ?>
        <div class="empty-state">
            <div class="empty-state__title">No backups recorded yet</div>
            <div class="empty-state__desc">Click "Create Encrypted Backup Now" to generate your first AES-256 database snapshot.</div>
        </div>
        <?php else: ?>
        <div class="table-responsive" tabindex="0" role="region" aria-label="Backup logs">
            <table class="table table-stack">
                <thead>
                    <tr><th>Snapshot File</th><th>Security</th><th style="text-align:end;">Size</th><th>Date &amp; Trigger</th><th>Action</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $l):
                        $exists = is_file($backupDir . DIRECTORY_SEPARATOR . basename($l['filename']));
                    ?>
                    <tr>
                        <td data-label="File">
                            <div class="mono cell-primary" style="font-size:0.82rem;"><?= e($l['filename']) ?></div>
                            <?php if ($l['sha256_hash']): ?>
                            <div class="cell-sub mono">SHA256: <?= e(substr($l['sha256_hash'], 0, 16)) ?>…</div>
                            <?php endif; ?>
                        </td>
                        <td data-label="Security">
                            <?= $l['encrypted'] ? '<span class="status-badge status-badge--success">AES-256</span>' : '<span class="status-badge status-badge--warning">Plain SQL</span>' ?>
                            <?php if (!empty($l['verification_status'])): ?>
                            <div class="cell-sub" style="margin-top:4px;color:<?= $l['verification_status'] === 'verified_ok' ? 'var(--success)' : 'var(--danger)' ?>;">
                                <?= e($l['verification_status']) ?>
                            </div>
                            <?php endif; ?>
                        </td>
                        <td data-label="Size" class="cell-num"><?= number_format(((int)$l['file_size_bytes']) / 1024, 1) ?> KB</td>
                        <td data-label="Created" class="mono" style="font-size:0.78rem;color:var(--muted);">
                            <div><?= date('d M Y, H:i', strtotime($l['created_at'])) ?></div>
                            <div class="cell-sub"><?= e($l['triggered_by']) ?> &middot; <?= e($l['notes'] ?? '') ?></div>
                        </td>
                        <td data-label="Action">
                            <?php if ($exists): ?>
                            <div class="module-actions">
                                <?= post_action_btn('backups.php', ['form_action' => 'verify_backup', 'filename' => $l['filename']], 'Verify', 'btn btn-sm btn-primary') ?>
                                <a href="?download=<?= urlencode($l['filename']) ?>" class="btn btn-sm btn-outline-secondary">Download</a>
                            </div>
                            <?php else: ?>
                            <span style="font-size:0.75rem;color:var(--muted);">Pruned</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </section>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
