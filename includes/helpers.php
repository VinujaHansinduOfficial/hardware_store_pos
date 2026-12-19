<?php
function e($value) {
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function redirect($url) {
    header("Location: $url");
    exit;
}

function is_post() {
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}

function old($key, $default = '') {
    return $_POST[$key] ?? $default;
}

function page_title($title = '') {
    return $title ? $title . ' | ' . APP_NAME : APP_NAME;
}

function csrf_field(): string {
    return '<input type="hidden" name="_csrf" value="' . e(\App\Core\Auth::csrfToken()) . '">';
}

/**
 * Renders a CSRF-protected inline POST button (replaces unsafe state-changing GET links).
 */
function post_action_btn(string $actionUrl, array $fields, string $label, string $btnClass = 'btn btn-sm btn-secondary', string $confirm = ''): string {
    $onsubmit = $confirm !== '' ? ' onsubmit="return confirm(' . e(json_encode($confirm)) . ')"' : '';
    $html = '<form method="post" action="' . e($actionUrl) . '" style="display:inline;"' . $onsubmit . '>' . csrf_field();
    foreach ($fields as $k => $v) {
        $html .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    $html .= '<button type="submit" class="' . e($btnClass) . '">' . e($label) . '</button></form>';
    return $html;
}

function get_count(PDO $pdo, string $table, string $where = '1=1'): int {
    $safeTable = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
    $stmt = $pdo->query("SELECT COUNT(*) AS total FROM `{$safeTable}` WHERE {$where}");
    $row = $stmt->fetch();
    return (int)($row['total'] ?? 0);
}

function active_badge($status) {
    return ((int)$status === 1)
        ? '<span class="badge bg-success">Active</span>'
        : '<span class="badge bg-secondary">Inactive</span>';
}

function format_money($amount): string {
    return CURRENCY . ' ' . number_format((float)$amount, 2);
}

function format_qty($qty): string {
    return rtrim(rtrim(number_format((float)$qty, 2, '.', ','), '0'), '.');
}

function stock_badge($qty, $reorderLevel = 5): string {
    $q = (float)$qty;
    $formatted = format_qty($q);
    if ($q <= 0) {
        return '<span class="status-badge status-badge--danger">Out (' . $formatted . ')</span>';
    }
    if ($q <= (float)$reorderLevel) {
        return '<span class="status-badge status-badge--warning">Low (' . $formatted . ')</span>';
    }
    return '<span class="status-badge status-badge--success">' . $formatted . ' in stock</span>';
}

function render_flashes(): void {
    if (!class_exists(\App\Core\Flash::class)) return;
    foreach (\App\Core\Flash::getAll() as $f) {
        $type = in_array($f['type'], ['success', 'danger', 'warning', 'info'], true) ? $f['type'] : 'info';
        echo '<div class="alert alert-' . $type . ' auto-hide" role="status">' . e($f['message']) . '</div>';
    }
}
?>
