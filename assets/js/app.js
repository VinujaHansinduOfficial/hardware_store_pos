/* ==========================================================================
   Hardware Store POS — Core UI Interactions
   ========================================================================== */

(function () {
    'use strict';

    // 0. Automatic CSRF token injection for ALL POST forms & same-origin fetch() calls
    function getCsrfToken() {
        const meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    const origFetch = window.fetch;
    window.fetch = function (input, init = {}) {
        const method = String((init && init.method) || 'GET').toUpperCase();
        if (['POST', 'PUT', 'PATCH', 'DELETE'].includes(method)) {
            const token = getCsrfToken();
            if (token) {
                init = Object.assign({}, init);
                const headers = new Headers(init.headers || {});
                if (!headers.has('X-CSRF-Token')) headers.set('X-CSRF-Token', token);
                init.headers = headers;
            }
        }
        return origFetch.call(this, input, init);
    };

    function injectFormCsrf(root = document) {
        const token = getCsrfToken();
        if (!token) return;
        root.querySelectorAll('form').forEach(form => {
            if ((form.getAttribute('method') || 'get').toLowerCase() !== 'post') return;
            if (!form.querySelector('input[name="_csrf"]')) {
                const inp = document.createElement('input');
                inp.type = 'hidden';
                inp.name = '_csrf';
                inp.value = token;
                form.prepend(inp);
            }
        });
    }

    document.addEventListener('DOMContentLoaded', () => injectFormCsrf(document));

    // 1. Toast notification utility (replaces jarring alert() dialogs)
    window.showToast = function (message, type = 'info', duration = 3500) {
        let stack = document.getElementById('toastStack');
        if (!stack) {
            stack = document.createElement('div');
            stack.id = 'toastStack';
            stack.className = 'toast-stack';
            stack.setAttribute('aria-live', 'polite');
            document.body.appendChild(stack);
        }

        const toast = document.createElement('div');
        toast.className = `app-toast app-toast--${type}`;
        toast.setAttribute('role', 'status');

        const text = document.createElement('span');
        text.textContent = message;

        const close = document.createElement('button');
        close.type = 'button';
        close.className = 'app-toast__close';
        close.setAttribute('aria-label', 'Dismiss notification');
        close.textContent = '✕';
        close.addEventListener('click', () => toast.remove());

        toast.append(text, close);
        stack.appendChild(toast);

        if (duration > 0) {
            setTimeout(() => {
                if (toast.isConnected) toast.remove();
            }, duration);
        }
    };

    // 2. Popover polyfill (loaded ONLY when native Popover API is unsupported)
    if (!Object.hasOwn(HTMLElement.prototype, 'popover')) {
        const script = document.createElement('script');
        script.type = 'module';
        script.src = 'https://unpkg.com/@oddbird/popover-polyfill@latest/dist/popover.min.js';
        document.head.appendChild(script);
    }

    document.addEventListener('DOMContentLoaded', () => {
        // 3. Auto-hide flash alerts
        document.querySelectorAll('.auto-hide').forEach(alert => {
            setTimeout(() => alert.remove(), 3500);
        });

        // 4. Adaptive Site Navigation (single tree: popover when narrow, inline when wide)
        const header = document.getElementById('siteHeader');
        const inner = header ? header.querySelector('.header-inner') : null;
        const menu = document.getElementById('site-menu');

        if (header && inner && menu) {
            let lastWidth = 0;

            const syncNavLayout = (forceMeasure = false) => {
                const currentWidth = header.clientWidth;
                const isCurrentlyWide = header.classList.contains('is-wide');

                if (!forceMeasure && !isCurrentlyWide && currentWidth <= lastWidth) {
                    lastWidth = currentWidth;
                    return;
                }
                lastWidth = currentWidth;

                const wasOpen = !isCurrentlyWide && menu.matches(':popover-open');
                header.classList.add('is-measuring');
                header.classList.add('is-wide');
                menu.removeAttribute('popover');

                const fits = inner.scrollWidth <= inner.clientWidth + 1;

                if (fits) {
                    header.classList.add('is-wide');
                } else {
                    header.classList.remove('is-wide');
                    menu.setAttribute('popover', 'auto');
                    if (wasOpen && typeof menu.showPopover === 'function') {
                        try { menu.showPopover(); } catch (_) {}
                    }
                }

                requestAnimationFrame(() => {
                    header.classList.remove('is-measuring');
                });
            };

            if ('ResizeObserver' in window) {
                const ro = new ResizeObserver(() => syncNavLayout(false));
                ro.observe(header);
                ro.observe(menu);
            } else {
                window.addEventListener('resize', () => syncNavLayout(true));
            }

            if (document.fonts && document.fonts.ready) {
                document.fonts.ready.then(() => syncNavLayout(true));
            }
            syncNavLayout(true);
        }

        // 5. Generic client-side table search (any input with [data-table-search])
        document.querySelectorAll('[data-table-search]').forEach(input => {
            const targetId = input.getAttribute('data-table-search');
            const table = document.getElementById(targetId);
            const countEl = document.getElementById(input.getAttribute('data-count-target') || '');
            if (!table) return;

            const rows = Array.from(table.querySelectorAll('tbody tr[data-search-row]'));
            const emptyRow = table.querySelector('tbody tr[data-empty-filter]');

            input.addEventListener('input', () => {
                const q = input.value.trim().toLowerCase();
                let visible = 0;
                rows.forEach(row => {
                    const match = !q || row.textContent.toLowerCase().includes(q);
                    row.hidden = !match;
                    if (match) visible++;
                });
                if (emptyRow) emptyRow.hidden = visible > 0 || rows.length === 0;
                if (countEl) countEl.textContent = `${visible} of ${rows.length}`;
            });
        });
    });
})();
