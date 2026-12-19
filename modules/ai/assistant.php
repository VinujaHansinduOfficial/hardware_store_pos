<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\TenantScope;
use App\Services\AiAnalyticsAssistantService;

Auth::requirePermission($pdo, 'ai.view');
$tenantId = TenantScope::id($pdo);
$authUser = Auth::user();
$pinnedBranchId = (($authUser['role_name'] ?? '') !== 'Admin' && !empty($authUser['assigned_branch_id']))
    ? (int)$authUser['assigned_branch_id']
    : null;

$granted = [];
foreach (['reports.view', 'customers.manage', 'inventory.manage', 'purchases.manage'] as $perm) {
    if (Auth::can($pdo, $perm)) $granted[] = $perm;
}

$question = trim((string)($_POST['question'] ?? $_GET['q'] ?? ''));
$answer = null;
$errorMsg = null;

if ($question !== '') {
    try {
        $answer = AiAnalyticsAssistantService::ask($pdo, $question, $tenantId, Auth::id(), $granted, $pinnedBranchId);
    } catch (Throwable $e) {
        $errorMsg = $e->getMessage();
    }
}

$quickPrompts = [
    'How has revenue changed compared with last month?',
    'Which products generated the highest gross profit?',
    'Which products are selling slowly?',
    'Which warehouse has the lowest stock?',
    'Which customers have overdue balances?',
    'What should we purchase this week?',
    'Which branch is performing best?',
];

$pageTitle = page_title('AI Business Analytics Assistant');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">AI Business Analytics Assistant</h1>
        <p class="page-head__sub">Permission-enforced, branch-scoped insights backed strictly by parameterized queries &amp; audited access (zero unrestricted SQL)</p>
    </div>
    <div class="page-head__actions">
        <a href="forecasting.php" class="btn btn-outline-secondary btn-sm">Demand Forecasting</a>
    </div>
</div>

<section class="card" style="margin-block-end:18px;">
    <div class="card-body">
        <form method="post" style="display:flex;gap:10px;margin-block-end:12px;">
            <?= csrf_field() ?>
            <input type="text" name="question" value="<?= e($question) ?>" class="form-control" placeholder="Ask about monthly sales, gross profit, slow-moving stock, overdue credit, or what to purchase..." required>
            <button type="submit" class="btn btn-primary">Ask Assistant</button>
        </form>
        <div style="display:flex;gap:6px;flex-wrap:wrap;">
            <?php foreach ($quickPrompts as $qp): ?>
            <a href="?q=<?= urlencode($qp) ?>" class="btn btn-sm btn-outline-secondary"><?= e($qp) ?></a>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<?php if ($errorMsg): ?>
<div class="alert alert-danger"><?= e($errorMsg) ?></div>
<?php endif; ?>

<?php if ($answer): ?>
<section class="card">
    <div class="card-header">
        <h2 class="card-header__title"><?= e($answer['summary']) ?></h2>
        <span class="status-badge <?= $answer['data_source'] === 'ai_prediction' ? 'status-badge--warning' : 'status-badge--success' ?>">
            <?= $answer['data_source'] === 'ai_prediction' ? 'AI Statistical Prediction' : 'Verified Historical Data' ?>
        </span>
    </div>
    <div class="card-body">
        <?php if (!empty($answer['caveat'])): ?>
        <div class="alert alert-warning" style="margin-block-end:14px;"><?= e($answer['caveat']) ?></div>
        <?php endif; ?>
        <?php if (empty($answer['rows'])): ?>
        <div class="cell-sub">No matching records for this query.</div>
        <?php else: ?>
        <div class="table-responsive">
            <table class="table table-stack">
                <thead>
                    <tr>
                        <?php foreach ($answer['columns'] as $col): ?>
                        <th><?= e($col) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($answer['rows'] as $row): ?>
                    <tr>
                        <?php foreach ($row as $cell): ?>
                        <td><?= e($cell) ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>
    </div>
</section>
<?php endif; ?>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
