<?php
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/helpers.php';

use App\Core\Auth;
use App\Core\Flash;
use App\Core\TenantScope;
use App\Core\Upload;

Auth::requirePermission($pdo, 'mobile.inventory');
$tenantId = TenantScope::id($pdo);

// Mobile product photo capture upload
if (is_post() && ($_POST['form_action'] ?? '') === 'upload_photo') {
    try {
        $pid = (int)($_POST['product_id'] ?? 0);
        TenantScope::assertOwns($pdo, 'products', $pid, $tenantId);
        if (empty($_FILES['photo']['name'])) {
            throw new RuntimeException('Please capture or select an image.');
        }
        $relPath = Upload::saveProductImage($_FILES['photo']);
        $pdo->prepare("UPDATE products SET image_path = ? WHERE id = ? AND tenant_id = ?")->execute([$relPath, $pid, $tenantId]);
        Flash::set('success', 'Product photo updated successfully.');
    } catch (Throwable $e) {
        Flash::set('danger', $e->getMessage());
    }
    redirect('inventory.php');
}

$whSt = $pdo->prepare("SELECT id, name, code FROM warehouses WHERE tenant_id = ? AND is_active = 1 ORDER BY is_default DESC, name ASC");
$whSt->execute([$tenantId]);
$warehouses = $whSt->fetchAll();

$dlvSt = $pdo->prepare("
    SELECT id, delivery_number, customer_name, delivery_address, status
    FROM deliveries
    WHERE tenant_id = ? AND status NOT IN ('delivered','cancelled')
    ORDER BY scheduled_date ASC, id DESC
    LIMIT 15
");
$dlvSt->execute([$tenantId]);
$activeDeliveries = $dlvSt->fetchAll();

$lowSt = $pdo->prepare("SELECT id, name, sku, stock_qty, reorder_level FROM products WHERE tenant_id = ? AND is_active = 1 AND stock_qty <= reorder_level ORDER BY stock_qty ASC LIMIT 12");
$lowSt->execute([$tenantId]);
$lowStock = $lowSt->fetchAll();

$pageTitle = page_title('Mobile Inventory PWA');
include __DIR__ . '/../../includes/header.php';
include __DIR__ . '/../../includes/navbar.php';
?>

<div class="page-head">
    <div>
        <h1 class="page-head__title">Mobile Inventory &amp; Yard PWA</h1>
        <p class="page-head__sub">Camera barcode lookup, offline-capable cycle counting with conflict check, quick transfers, photo capture &amp; delivery POD</p>
    </div>
    <div class="page-head__actions">
        <span id="mobNetBadge" class="status-badge status-badge--success">Online</span>
        <button id="mobSyncQueueBtn" type="button" class="btn btn-sm btn-warning" style="display:none;" onclick="syncOfflineCounts()">Sync Queued (<span id="mobQueueCount">0</span>)</button>
        <a href="owner_dashboard.php" class="btn btn-outline-secondary btn-sm">Owner Mobile View</a>
    </div>
</div>

<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px;align-items:start;">
    <!-- 1. Barcode Scan & Stock Lookup -->
    <section class="card">
        <div class="card-header">
            <h2 class="card-header__title">1. Scan / Lookup Product</h2>
            <button type="button" class="btn btn-sm btn-primary" onclick="toggleCameraScanner()">Camera Scan</button>
        </div>
        <div class="card-body">
            <div id="camWrap" style="display:none;margin-block-end:12px;">
                <video id="camVideo" playsinline autoplay muted style="width:100%;max-height:220px;border-radius:8px;background:#000;object-fit:cover;"></video>
                <div style="display:flex;justify-content:space-between;align-items:center;margin-top:6px;">
                    <span id="camStatus" class="cell-sub">Point camera at barcode...</span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" onclick="stopCameraScanner()">Stop</button>
                </div>
            </div>
            <div style="display:flex;gap:8px;margin-block-end:12px;">
                <input id="mobSearch" type="search" class="form-control" placeholder="Scan barcode, SKU, or product name..." onkeydown="if(event.key==='Enter'){lookupProduct();}">
                <button type="button" class="btn btn-dark" onclick="lookupProduct()">Find</button>
            </div>
            <div id="mobResults" style="display:flex;flex-direction:column;gap:10px;">
                <div class="cell-sub">Scan a barcode or search to inspect warehouse &amp; bin quantities, count stock, or capture a photo.</div>
            </div>
        </div>
    </section>

    <!-- 2. Offline-Capable Cycle Count & Quick Transfer -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">2. Quick Cycle Count &amp; Photo</h2></div>
        <div class="card-body">
            <div id="selectedProdBanner" class="alert alert-info" style="margin-block-end:12px;">Select a product from Search/Scan on the left.</div>
            <div class="mb-3">
                <label class="form-label" for="mobWh">Warehouse</label>
                <select id="mobWh" class="form-select">
                    <?php foreach ($warehouses as $w): ?>
                    <option value="<?= (int)$w['id'] ?>"><?= e($w['name']) ?> (<?= e($w['code']) ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:10px;" class="mb-3">
                <div>
                    <label class="form-label" for="mobCountQty">Physical Counted Qty</label>
                    <input id="mobCountQty" type="number" step="0.01" min="0" class="form-control mono" placeholder="0.00">
                </div>
                <div>
                    <label class="form-label" for="mobCountNotes">Note</label>
                    <input id="mobCountNotes" type="text" class="form-control" placeholder="Bin check">
                </div>
            </div>
            <button type="button" class="btn btn-primary" style="width:100%;margin-block-end:14px;" onclick="submitMobileCount()">Record / Queue Count</button>

            <hr style="margin:14px 0;">
            <form method="post" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="form_action" value="upload_photo">
                <input type="hidden" id="mobPhotoProdId" name="product_id" value="">
                <label class="form-label" for="mobPhotoInput">Capture / Upload Product Photo</label>
                <div style="display:flex;gap:8px;">
                    <input id="mobPhotoInput" type="file" name="photo" accept="image/*" capture="environment" class="form-control" required>
                    <button type="submit" class="btn btn-secondary">Upload</button>
                </div>
            </form>
        </div>
    </section>

    <!-- 3. Active Deliveries & Low-Stock Alerts -->
    <section class="card">
        <div class="card-header"><h2 class="card-header__title">3. Active Deliveries &amp; Low Stock</h2></div>
        <div class="card-body">
            <h3 style="font-size:0.9rem;margin-bottom:8px;">Quick Delivery POD Update</h3>
            <?php if (empty($activeDeliveries)): ?>
            <div class="cell-sub" style="margin-bottom:14px;">No active deliveries pending drop-off.</div>
            <?php else: ?>
            <div style="display:flex;flex-direction:column;gap:8px;margin-bottom:16px;">
                <?php foreach ($activeDeliveries as $d): ?>
                <div style="border:1px solid var(--border);border-radius:8px;padding:10px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;">
                        <strong class="mono"><?= e($d['delivery_number']) ?></strong>
                        <span class="status-badge status-badge--info"><?= ucfirst(str_replace('_', ' ', e($d['status']))) ?></span>
                    </div>
                    <div class="cell-sub"><?= e($d['customer_name']) ?> &mdash; <?= e($d['delivery_address']) ?></div>
                    <div style="display:flex;gap:6px;margin-top:8px;">
                        <input type="text" id="pod_<?= (int)$d['id'] ?>" class="form-control" style="height:30px;font-size:0.8rem;" placeholder="Receiver name (POD)">
                        <button type="button" class="btn btn-sm btn-success" onclick="markDelivered(<?= (int)$d['id'] ?>)">Delivered</button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <h3 style="font-size:0.9rem;margin-bottom:8px;">Low-Stock Alerts (<?= count($lowStock) ?>)</h3>
            <?php foreach ($lowStock as $ls): ?>
            <div style="display:flex;justify-content:space-between;padding:6px 0;border-bottom:1px solid var(--border);font-size:0.84rem;">
                <span><?= e($ls['name']) ?></span>
                <span class="mono" style="color:var(--danger);font-weight:700;"><?= format_qty($ls['stock_qty']) ?> / <?= (int)$ls['reorder_level'] ?></span>
            </div>
            <?php endforeach; ?>
        </div>
    </section>
</div>

<script>
const MOB_API = '<?= BASE_URL ?>/ajax/mobile_inventory_ajax.php';
const QUEUE_KEY = 'hwpos_mobile_count_queue_v1';
let selectedProd = null;
let camStream = null;
let camRaf = null;

function getCsrf() {
    const m = document.querySelector('meta[name="csrf-token"]');
    return m ? m.getAttribute('content') : '';
}

function updateNetUi() {
    const b = document.getElementById('mobNetBadge');
    const online = navigator.onLine;
    b.textContent = online ? 'Online' : 'Offline Mode';
    b.className = 'status-badge ' + (online ? 'status-badge--success' : 'status-badge--warning');
    const q = JSON.parse(localStorage.getItem(QUEUE_KEY) || '[]');
    const btn = document.getElementById('mobSyncQueueBtn');
    document.getElementById('mobQueueCount').textContent = q.length;
    btn.style.display = q.length > 0 ? 'inline-flex' : 'none';
}
window.addEventListener('online', () => { updateNetUi(); syncOfflineCounts(); });
window.addEventListener('offline', updateNetUi);
updateNetUi();

async function lookupProduct() {
    const q = document.getElementById('mobSearch').value.trim();
    if (!q) return;
    const res = await fetch(`${MOB_API}?action=lookup&q=${encodeURIComponent(q)}`);
    const data = await res.json();
    const box = document.getElementById('mobResults');
    if (!data.success || !data.products.length) {
        box.innerHTML = '<div class="cell-sub">No matching product found.</div>';
        return;
    }
    box.innerHTML = data.products.map(p => {
        const whHtml = (p.warehouses || []).map(w =>
            `<span class="sku-chip">${w.warehouse_name}: ${w.stock_qty}${w.bin_code ? ' [' + w.aisle + '-' + w.rack + '-' + w.bin_code + ']' : ''}</span>`
        ).join(' ');
        return `<div style="border:1px solid var(--border);border-radius:8px;padding:10px;cursor:pointer;" onclick='selectProd(${JSON.stringify(p)})'>
            <div style="display:flex;justify-content:space-between;">
                <strong>${p.name}</strong>
                <span class="mono" style="color:var(--primary);">${p.stock_qty} ${p.unit_short}</span>
            </div>
            <div class="cell-sub mono">${p.sku || ''} ${p.barcode ? '· ' + p.barcode : ''}</div>
            <div style="margin-top:6px;display:flex;gap:4px;flex-wrap:wrap;">${whHtml || '<span class="cell-sub">No warehouse stock rows</span>'}</div>
        </div>`;
    }).join('');
    if (data.products.length === 1) selectProd(data.products[0]);
}

function selectProd(p) {
    selectedProd = p;
    document.getElementById('mobPhotoProdId').value = p.id;
    document.getElementById('selectedProdBanner').innerHTML = `<strong>${p.name}</strong> (Total: <span class="mono">${p.stock_qty}</span>)`;
}

async function submitMobileCount() {
    if (!selectedProd) { alert('Select a product first.'); return; }
    const whId = parseInt(document.getElementById('mobWh').value, 10);
    const qty  = parseFloat(document.getElementById('mobCountQty').value);
    const notes = document.getElementById('mobCountNotes').value.trim();
    if (isNaN(qty) || qty < 0) { alert('Enter a valid non-negative count.'); return; }

    const whMatch = (selectedProd.warehouses || []).find(w => parseInt(w.warehouse_id, 10) === whId);
    const payload = {
        action: 'sync_count',
        warehouse_id: whId,
        product_id: selectedProd.id,
        product_name: selectedProd.name,
        counted_qty: qty,
        expected_system_qty: whMatch ? parseFloat(whMatch.stock_qty) : 0,
        notes: notes || 'Mobile PWA cycle count'
    };

    if (!navigator.onLine) {
        const q = JSON.parse(localStorage.getItem(QUEUE_KEY) || '[]');
        q.push(payload);
        localStorage.setItem(QUEUE_KEY, JSON.stringify(q));
        updateNetUi();
        alert('Offline: count queued locally. It will validate against live stock when back online.');
        return;
    }

    await sendCountPayload(payload);
}

async function sendCountPayload(payload) {
    const res = await fetch(`${MOB_API}?action=sync_count`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
        body: JSON.stringify(payload)
    });
    const data = await res.json();
    if (res.status === 409 && data.conflict) {
        if (confirm(data.message + '\n\nApply your counted quantity anyway?')) {
            payload.force = true;
            return sendCountPayload(payload);
        }
        return false;
    }
    if (!data.success) { alert(data.message || 'Count failed.'); return false; }
    alert(`Cycle count reconciled (#${data.count_id}). New warehouse stock: ${data.new_stock}`);
    lookupProduct();
    return true;
}

async function syncOfflineCounts() {
    if (!navigator.onLine) return;
    const q = JSON.parse(localStorage.getItem(QUEUE_KEY) || '[]');
    if (!q.length) return;
    const remaining = [];
    for (const item of q) {
        const ok = await sendCountPayload(item);
        if (!ok) remaining.push(item);
    }
    localStorage.setItem(QUEUE_KEY, JSON.stringify(remaining));
    updateNetUi();
}

async function markDelivered(dlvId) {
    const recv = document.getElementById('pod_' + dlvId).value.trim();
    const res = await fetch(`${MOB_API}?action=delivery_status`, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
        body: JSON.stringify({ delivery_id: dlvId, status: 'delivered', received_by_name: recv })
    });
    const data = await res.json();
    if (data.success) location.reload();
    else alert(data.message || 'Could not update delivery.');
}

async function toggleCameraScanner() {
    if (camStream) { stopCameraScanner(); return; }
    const wrap = document.getElementById('camWrap');
    const st = document.getElementById('camStatus');
    wrap.style.display = 'block';
    if (!('BarcodeDetector' in window)) {
        st.textContent = 'Camera BarcodeDetector not supported in this browser; use manual input or Bluetooth/USB scanner.';
        return;
    }
    try {
        camStream = await navigator.mediaDevices.getUserMedia({ video: { facingMode: 'environment' } });
        const vid = document.getElementById('camVideo');
        vid.srcObject = camStream;
        const detector = new BarcodeDetector({ formats: ['ean_13', 'ean_8', 'code_128', 'code_39', 'qr_code', 'upc_a'] });
        const scan = async () => {
            if (!camStream) return;
            try {
                const codes = await detector.detect(vid);
                if (codes.length > 0) {
                    document.getElementById('mobSearch').value = codes[0].rawValue;
                    stopCameraScanner();
                    lookupProduct();
                    return;
                }
            } catch (_) {}
            camRaf = requestAnimationFrame(scan);
        };
        camRaf = requestAnimationFrame(scan);
    } catch (e) {
        st.textContent = 'Camera access denied or unavailable.';
    }
}

function stopCameraScanner() {
    if (camRaf) cancelAnimationFrame(camRaf);
    if (camStream) camStream.getTracks().forEach(t => t.stop());
    camStream = null;
    document.getElementById('camWrap').style.display = 'none';
}
</script>

<?php include __DIR__ . '/../../includes/footer.php'; ?>
