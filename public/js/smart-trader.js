/**
 * Smart Trader AI — Shared Theme, Sidebar, Filter, Copy & Accessibility Utilities
 */
(function () {
    'use strict';

    const THEME_KEY = 'st_theme';
    const SIDEBAR_KEY = 'st_sidebar_collapsed';

    function applyTheme(theme) {
        const resolved = theme === 'dark' ? 'dark' : 'light';
        document.documentElement.setAttribute('data-bs-theme', resolved);
        const labelEl = document.getElementById('themeToggleLabel');
        if (labelEl) {
            labelEl.textContent = resolved === 'dark' ? 'Dark' : 'Light';
        }
    }

    function toggleTheme() {
        const current = document.documentElement.getAttribute('data-bs-theme') === 'dark' ? 'dark' : 'light';
        const next = current === 'dark' ? 'light' : 'dark';
        try {
            localStorage.setItem(THEME_KEY, next);
        } catch (_) {}
        applyTheme(next);
        window.dispatchEvent(new CustomEvent('st:theme-changed', { detail: { theme: next } }));
    }

    function applySidebarState() {
        try {
            const collapsed = localStorage.getItem(SIDEBAR_KEY) === '1';
            document.body.classList.toggle('st-sidebar-collapsed', collapsed);
        } catch (_) {}
    }

    function toggleSidebar() {
        const next = !document.body.classList.contains('st-sidebar-collapsed');
        document.body.classList.toggle('st-sidebar-collapsed', next);
        try {
            localStorage.setItem(SIDEBAR_KEY, next ? '1' : '0');
        } catch (_) {}
        window.dispatchEvent(new Event('resize'));
    }

    function initIstClock() {
        const el = document.getElementById('globalIstClock');
        if (!el) {
            return;
        }
        const update = () => {
            try {
                el.textContent = new Date().toLocaleTimeString('en-IN', {
                    timeZone: 'Asia/Kolkata',
                    hour: '2-digit',
                    minute: '2-digit',
                    second: '2-digit',
                    hour12: false,
                }) + ' IST';
            } catch (_) {}
        };
        update();
        setInterval(update, 1000);
    }

    function initCopyButtons() {
        document.addEventListener('click', async (event) => {
            const btn = event.target.closest('[data-copy-target], [data-copy-text]');
            if (!btn) {
                return;
            }
            let text = btn.getAttribute('data-copy-text') || '';
            const targetSelector = btn.getAttribute('data-copy-target');
            if (!text && targetSelector) {
                const targetEl = document.querySelector(targetSelector);
                text = targetEl ? (targetEl.value || targetEl.textContent || '').trim() : '';
            }
            if (!text) {
                return;
            }
            const original = btn.textContent;
            try {
                await navigator.clipboard.writeText(text);
                btn.textContent = 'Copied';
                setTimeout(() => { btn.textContent = original; }, 1600);
            } catch (_) {
                btn.textContent = 'Copy unavailable';
                setTimeout(() => { btn.textContent = original; }, 1600);
            }
        });
    }

    function initTableFilters() {
        document.querySelectorAll('[data-table-filter]').forEach((input) => {
            const targetSel = input.getAttribute('data-table-filter');
            const table = targetSel ? document.querySelector(targetSel) : null;
            if (!table) {
                return;
            }
            input.addEventListener('input', () => {
                const q = input.value.trim().toLowerCase();
                table.querySelectorAll('tbody tr').forEach((row) => {
                    if (row.querySelector('[colspan]')) {
                        return;
                    }
                    const match = q === '' || row.textContent.toLowerCase().includes(q);
                    row.style.display = match ? '' : 'none';
                });
            });
        });
    }

    function initTooltips() {
        if (!window.bootstrap || !window.bootstrap.Tooltip) {
            return;
        }
        document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((el) => {
            new window.bootstrap.Tooltip(el);
        });
    }

    document.addEventListener('DOMContentLoaded', () => {
        applyTheme(document.documentElement.getAttribute('data-bs-theme') || 'light');
        applySidebarState();
        initIstClock();
        initCopyButtons();
        initTableFilters();
        initTooltips();

        const themeBtn = document.getElementById('themeToggleBtn');
        if (themeBtn) {
            themeBtn.addEventListener('click', toggleTheme);
        }
        const sidebarBtn = document.getElementById('sidebarCollapseBtn');
        if (sidebarBtn) {
            sidebarBtn.addEventListener('click', toggleSidebar);
        }
    });
})();
