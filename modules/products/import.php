<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Services\InventoryService;

Auth::requirePermission($pdo, 'products.manage');

// Download CSV sample template
if (isset($_GET['template'])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="hardware_products_template.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['name', 'sku', 'barcode', 'category', 'unit', 'cost_price', 'selling_price', 'stock_qty', 'reorder_level']);
    fputcsv($out, ['PVC Pipe 1/2 inch (4m)', 'PVC-050', '2001000000014', 'Plumbing', 'pcs', '320.00', '450.00', '40', '10']);
    fputcsv($out, ['Stainless Steel Screws 2 inch', 'SCR-200', '2001000000021', 'Fasteners', 'pcs', '4.00', '7.50', '500', '50']);
    fclose($out);
    exit;
}

$report = null;

if (is_post() && isset($_FILES['csv_file'])) {
    $file = $_FILES['csv_file'];
    if ($file['error'] !== UPLOAD_ERR_OK) {
        $report = ['error' => 'Please select a valid CSV file to upload.'];
    } else {
        $fh = fopen($file['tmp_name'], 'r');
        if (!$fh) {
            $report = ['error' => 'Unable to read uploaded file.'];
        } else {
            $header = fgetcsv($fh);
            $header = array_map(fn($h) => strtolower(trim((string)$h)), $header ?: []);

            // Preload categories & units for fast mapping
            $catMap = [];
            foreach ($pdo->query("SELECT id, name FROM categories")->fetchAll() as $c) {
                $catMap[strtolower($c['name'])] = (int)$c['id'];
            }
            $unitMap = [];
            foreach ($pdo->query("SELECT id, name, short_name FROM units")->fetchAll() as $u) {
                $unitMap[strtolower($u['name'])] = (int)$u['id'];
                $unitMap[strtolower($u['short_name'])] = (int)$u['id'];
            }
            $defaultUnitId = $unitMap['pcs'] ?? null;

            $created = 0; $updated = 0; $skipped = 0; $errors = [];
            $lineNo = 1;

            while (($cols = fgetcsv($fh)) !== false) {
                $lineNo++;
                if (count(array_filter($cols, fn($v) => trim((string)$v) !== '')) === 0) continue;

                $data = [];
                foreach ($header as $idx => $colName) {
                    $data[$colName] = trim((string)($cols[$idx] ?? ''));
                }

                $name = $data['name'] ?? '';
                $sell = (float)($data['selling_price'] ?? 0);
                if ($name === '' || $sell <= 0) {
                    $skipped++;
                    $errors[] = "Row {$lineNo}: missing product name or selling_price <= 0.";
                    continue;
                }

                $sku      = ($data['sku'] ?? '') ?: null;
                $barcode  = ($data['barcode'] ?? '') ?: null;
                $cost     = (float)($data['cost_price'] ?? 0);
                $stock    = (float)($data['stock_qty'] ?? 0);
                $reorder  = isset($data['reorder_level']) && $data['reorder_level'] !== '' ? (float)$data['reorder_level'] : 5.0;

                // Resolve or create category
                $catId = null;
                $catName = $data['category'] ?? '';
                if ($catName !== '') {
                    $ck = strtolower($catName);
                    if (!isset($catMap[$ck])) {
                        $pdo->prepare("INSERT INTO categories (name, is_active) VALUES (?, 1)")->execute([$catName]);
                        $catMap[$ck] = (int)$pdo->lastInsertId();
                    }
                    $catId = $catMap[$ck];
                }

                // Resolve unit
                $unitKey = strtolower($data['unit'] ?? '');
                $unitId  = $unitMap[$unitKey] ?? $defaultUnitId;

                // Check existing by SKU or Barcode
                $existing = null;
                if ($sku) {
                    $st = $pdo->prepare("SELECT id, selling_price FROM products WHERE sku = ? LIMIT 1");
                    $st->execute([$sku]);
                    $existing = $st->fetch();
                }
                if (!$existing && $barcode) {
                    $st = $pdo->prepare("SELECT id, selling_price FROM products WHERE barcode = ? LIMIT 1");
                    $st->execute([$barcode]);
                    $existing = $st->fetch();
                }

                try {
                    if ($existing) {
                        $pdo->prepare("
                            UPDATE products
                            SET name=?, barcode=COALESCE(?, barcode), category_id=COALESCE(?, category_id),
                                unit_id=COALESCE(?, unit_id), cost_price=?, selling_price=?, reorder_level=?
                            WHERE id=?
                        ")->execute([$name, $barcode, $catId, $unitId, $cost, $sell, $reorder, $existing['id']]);
                        if ((float)$existing['selling_price'] !== $sell) {
                            $pdo->prepare("INSERT INTO product_price_history (product_id, old_price, new_price) VALUES (?, ?, ?)")
                                ->execute([$existing['id'], $existing['selling_price'], $sell]);
                        }
                        $updated++;
                    } else {
                        $pdo->prepare("
                            INSERT INTO products (name, sku, barcode, category_id, unit_id, cost_price, selling_price, stock_qty, reorder_level, is_active)
                            VALUES (?, ?, ?, ?, ?, ?, ?, 0, ?, 1)
                        ")->execute([$name, $sku, $barcode, $catId, $unitId, $cost, $sell, $reorder]);
                        $pid = (int)$pdo->lastInsertId();
                        if ($stock > 0) {
                            InventoryService::recordMovement($pdo, $pid, 'stock_in', $stock, 'import', $pid, 'CSV import opening stock', Auth::id());
                        }
                        $created++;
                    }
                } catch (Throwable $e) {
                    $skipped++;
                    $errors[] = "Row {$lineNo} ({$name}): " . $e->getMessage();
                }
            }
            fclose($fh);
            $report = compact('created', 'updated', 'skipped', 'errors');
        }
    }
}

$pageTitle = page_title('Import Products (CSV)');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Import Products (CSV)</h1>
        <p class="page-head__sub">Bulk create or update products, barcodes, categories, and opening stock</p>
    </div>
    <div class="page-head__actions">
        <a href="?template=1" class="btn btn-outline-secondary btn-sm">Download CSV Template</a>
        <a href="index.php" class="btn btn-outline-secondary btn-sm">← Back to Products</a>
    </div>
</div>

<?php if ($report): ?>
    <?php if (isset($report['error'])): ?>
    <div class="alert alert-danger"><?= e($report['error']) ?></div>
    <?php else: ?>
    <div class="alert alert-success">
        Import complete: <strong><?= $report['created'] ?> created</strong>,
        <strong><?= $report['updated'] ?> updated</strong>,
        <strong><?= $report['skipped'] ?> skipped</strong>.
    </div>
    <?php if (!empty($report['errors'])): ?>
    <div class="alert alert-warning">
        <div>
            <strong>Skipped rows:</strong>
            <?php foreach (array_slice($report['errors'], 0, 10) as $er): ?>
            <div><?= e($er) ?></div>
            <?php endforeach; ?>
        </div>
    </div>
    <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>

<div class="card form-card">
    <div class="card-header"><h2 class="card-header__title">Upload CSV File</h2></div>
    <div class="card-body">
        <p style="font-size:0.86rem;color:var(--muted);margin-top:0;">
            Expected columns: <code>name, sku, barcode, category, unit, cost_price, selling_price, stock_qty, reorder_level</code>.
            Existing products matching by <strong>SKU</strong> or <strong>Barcode</strong> are updated automatically; missing categories are created automatically.
        </p>
        <form method="post" enctype="multipart/form-data">
            <div class="mb-3">
                <label class="form-label" for="csvFile">Select CSV File *</label>
                <input id="csvFile" type="file" class="form-control" name="csv_file" accept=".csv,text/csv" required>
            </div>
            <div class="form-actions">
                <button class="btn btn-primary" type="submit">Run CSV Import</button>
                <a href="index.php" class="btn btn-secondary">Cancel</a>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
