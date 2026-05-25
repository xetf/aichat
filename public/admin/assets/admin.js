/**
 * @file admin/assets/admin.js
 * @brief 后台通用 JS 工具 — fetch封装 / Toast / 确认对话框 / HTML转义 / 防抖
 */
(function () {
    'use strict';

    function fetchJson(url, options) {
        options = options || {};
        options.credentials = 'include';
        options.headers = options.headers || {};
        if (options.body && typeof options.body === 'object' && !(options.body instanceof FormData)) {
            options.headers['Content-Type'] = 'application/json';
            options.body = JSON.stringify(options.body);
        }
        var csrfMeta = document.querySelector('meta[name="csrf-token"]');
        if (csrfMeta) {
            options.headers['X-CSRF-Token'] = csrfMeta.getAttribute('content');
        }
        return fetch(url, options).then(function (r) {
            return r.text().then(function (text) {
                var data = null;
                if (text) {
                    try {
                        data = JSON.parse(text);
                    } catch (e) {
                        data = null;
                    }
                }

                if (!r.ok && data) return data;
                if (!r.ok) throw new Error('HTTP ' + r.status);
                return data || {};
            });
        });
    }

    function showToast(message, type) {
        type = type || 'success';
        var toast = document.createElement('div');
        toast.className = 'admin-toast ' + type;
        toast.textContent = message;
        document.body.appendChild(toast);
        setTimeout(function () { toast.remove(); }, 3000);
    }

    function confirmDialog(message) {
        return new Promise(function (resolve) {
            var overlay = document.createElement('div');
            overlay.className = 'confirm-overlay';
            overlay.innerHTML =
                '<div class="confirm-dialog">' +
                '<p>' + escapeHtml(message) + '</p>' +
                '<div class="confirm-actions">' +
                '<button class="btn btn-secondary" id="confirm-cancel">取消</button>' +
                '<button class="btn btn-primary" id="confirm-ok">确认</button>' +
                '</div></div>';
            document.body.appendChild(overlay);
            overlay.querySelector('#confirm-cancel').addEventListener('click', function () {
                document.body.removeChild(overlay);
                resolve(false);
            });
            overlay.querySelector('#confirm-ok').addEventListener('click', function () {
                document.body.removeChild(overlay);
                resolve(true);
            });
        });
    }

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    }

    function getQueryParam(name) {
        return (new URL(window.location.href)).searchParams.get(name);
    }

    function debounce(fn, delay) {
        var timer = null;
        return function () {
            var ctx = this, args = arguments;
            clearTimeout(timer);
            timer = setTimeout(function () { fn.apply(ctx, args); }, delay);
        };
    }

    function initMobileNav() {
        var btn = document.getElementById('topbar-menu-btn');
        var backdrop = document.getElementById('admin-sidebar-backdrop');
        var sidebar = document.getElementById('admin-sidebar');
        if (!btn || !backdrop || !sidebar) return;

        function open() { document.body.classList.add('is-nav-open'); }
        function close() { document.body.classList.remove('is-nav-open'); }
        function toggle() {
            if (document.body.classList.contains('is-nav-open')) close();
            else open();
        }

        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            toggle();
        });
        backdrop.addEventListener('click', close);

        // 点导航项后自动关闭抽屉
        sidebar.addEventListener('click', function (e) {
            if (e.target.closest('.nav-item, .nav-subitem')) close();
        });

        // ESC 关闭
        document.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') close();
        });

        // 切换到桌面宽度时强制关闭抽屉
        window.addEventListener('resize', function () {
            if (window.innerWidth > 768) close();
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', initMobileNav);
    } else {
        initMobileNav();
    }

    window.Admin = {
        fetchJson: fetchJson,
        showToast: showToast,
        confirmDialog: confirmDialog,
        escapeHtml: escapeHtml,
        getQueryParam: getQueryParam,
        debounce: debounce
    };
})();
