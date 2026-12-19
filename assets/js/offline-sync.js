/* ==========================================================================
   Hardware Store POS — Offline Queue & Automatic Synchronization
   ========================================================================== */
(function () {
    'use strict';

    const STORAGE_KEY = 'hwpos_offline_sales_v1';

    function genUuid() {
        if (window.crypto && typeof window.crypto.randomUUID === 'function') {
            return window.crypto.randomUUID();
        }
        return 'tx-' + Date.now() + '-' + Math.random().toString(16).slice(2);
    }

    function getQueue() {
        try {
            return JSON.parse(localStorage.getItem(STORAGE_KEY) || '[]');
        } catch (_) {
            return [];
        }
    }

    function saveQueue(list) {
        localStorage.setItem(STORAGE_KEY, JSON.stringify(list));
        updateIndicators();
    }

    function enqueueSale(salePayload) {
        const list = getQueue();
        const entry = {
            client_tx_uuid: genUuid(),
            queued_at: new Date().toISOString(),
            ...salePayload
        };
        list.push(entry);
        saveQueue(list);
        return entry;
    }

    async function syncNow(baseUrl) {
        const queue = getQueue();
        if (!queue.length) return { synced: 0, remaining: 0 };
        if (!navigator.onLine) return { synced: 0, remaining: queue.length, offline: true };

        try {
            const csrfMeta = document.querySelector('meta[name="csrf-token"]');
            const headers = { 'Content-Type': 'application/json' };
            if (csrfMeta && csrfMeta.content) headers['X-CSRF-Token'] = csrfMeta.content;
            const res = await fetch(`${baseUrl}/ajax/sync_ajax.php`, {
                method: 'POST',
                headers,
                body: JSON.stringify({ sales: queue })
            });
            const data = await res.json();
            if (data.success && Array.isArray(data.results)) {
                const doneUuids = new Set(
                    data.results.filter(r => r.status === 'synced' || r.status === 'duplicate').map(r => r.client_tx_uuid)
                );
                const remaining = queue.filter(q => !doneUuids.has(q.client_tx_uuid));
                saveQueue(remaining);
                if (doneUuids.size > 0 && typeof window.showToast === 'function') {
                    window.showToast(`Synced ${doneUuids.size} offline sale(s) to server!`, 'success');
                }
                return { synced: doneUuids.size, remaining: remaining.length };
            }
        } catch (_) {
            // Still offline or transient error; keep queue intact
        }
        return { synced: 0, remaining: queue.length };
    }

    function updateIndicators() {
        const qCount = getQueue().length;
        const online = navigator.onLine;
        document.querySelectorAll('[data-offline-pill]').forEach(el => {
            if (!online) {
                el.textContent = `OFFLINE (${qCount} queued)`;
                el.className = 'status-badge status-badge--danger';
            } else if (qCount > 0) {
                el.textContent = `SYNC PENDING (${qCount})`;
                el.className = 'status-badge status-badge--warning';
            } else {
                el.textContent = 'ONLINE';
                el.className = 'status-badge status-badge--success';
            }
        });
    }

    window.HwPosOffline = { getQueue, enqueueSale, syncNow, updateIndicators };

    // Register Service Worker if supported
    if ('serviceWorker' in navigator && window.HWPOS_BASE_URL) {
        navigator.serviceWorker.register(`${window.HWPOS_BASE_URL}/sw.js`).catch(() => {});
    }

    window.addEventListener('online', () => {
        updateIndicators();
        if (window.HWPOS_BASE_URL) syncNow(window.HWPOS_BASE_URL);
    });
    window.addEventListener('offline', updateIndicators);
    document.addEventListener('DOMContentLoaded', updateIndicators);
})();
