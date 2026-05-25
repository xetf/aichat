/**
 * "我的"页面
 */
(function () {
    'use strict';

    var _container = null;
    var _chatStatus = null;
    var _chatStatusLoading = null;

    function loadChatStatus() {
        if (_chatStatus !== null) return Promise.resolve(_chatStatus);
        if (_chatStatusLoading) return _chatStatusLoading;
        _chatStatusLoading = fetch('/chat/api/public_status.php', { credentials: 'include' })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (json) {
                _chatStatus = (json && json.success && json.data) ? json.data : { enabled: false, entry_visible: false };
                return _chatStatus;
            })
            .catch(function () {
                _chatStatus = { enabled: false, entry_visible: false };
                return _chatStatus;
            });
        return _chatStatusLoading;
    }

    function init() {
        _container = document.getElementById('page-my');
        // 先异步拉 chat 入口开关；MAuth.onReady 也独立触发 render，两次都是幂等
        loadChatStatus().then(function () { if (_container) render(); });
        MAuth.onReady(function () { render(); });
    }

    function render() {
        var user = MAuth.getUser();
        _container.innerHTML = user ? _loggedInHtml(user) : _guestHtml();
        _bindEvents(!!user);
    }

    function _guestHtml() {
        return '<div class="m-my">' +
            '<div class="m-my__profile-card">' +
                '<div class="m-my__avatar" style="background:var(--m-muted)">?</div>' +
                '<div>' +
                    '<div class="m-my__name">游客</div>' +
                    '<div class="m-my__login-hint">登录后解锁全部功能</div>' +
                    '<button class="m-my__login-btn" id="my-login-btn">登 录</button>' +
                '</div>' +
            '</div>' +
            _menuHtml(true) +
            '<div class="m-my__footer-link"><a href="/?desktop=1">切换到桌面版</a></div>' +
        '</div>';
    }

    function _loggedInHtml(user) {
        var initial = (user.display_name || user.username || '?').charAt(0).toUpperCase();
        var name = user.display_name || user.username || '用户';
        return '<div class="m-my">' +
            '<div class="m-my__profile-card">' +
                '<div class="m-my__avatar">' + _esc(initial) + '</div>' +
                '<div>' +
                    '<div class="m-my__name">' + _esc(name) + '</div>' +
                    '<div class="m-my__role">' + _esc(user.role || '普通用户') + '</div>' +
                '</div>' +
            '</div>' +
            _menuHtml(false) +
            '<button class="m-my__logout" id="my-logout-btn">退出登录</button>' +
            '<div class="m-my__footer-link"><a href="/?desktop=1">切换到桌面版</a></div>' +
        '</div>';
    }

    function _menuHtml(disabled) {
        var cls = disabled ? ' style="opacity:0.4;pointer-events:none"' : '';
        var arrow = '<span class="m-my__menu-item__arrow"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg></span>';
        return '<div class="m-my__menu"' + cls + '>' +
            '<button class="m-my__menu-item" data-page="page-progress">' +
                '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M22 12h-4l-3 9L9 3l-3 9H2"/></svg>' +
                '<span class="m-my__menu-item__text">学习进度</span>' + arrow +
            '</button>' +
            '<button class="m-my__menu-item" data-page="page-path">' +
                '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="10"/><polyline points="12 6 12 12 16 14"/></svg>' +
                '<span class="m-my__menu-item__text">学习规划</span>' + arrow +
            '</button>' +
            '<button class="m-my__menu-item" data-page="page-favorites">' +
                '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.84 4.61a5.5 5.5 0 00-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 00-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 000-7.78z"/></svg>' +
                '<span class="m-my__menu-item__text">学习收藏</span>' + arrow +
            '</button>' +
            '<button class="m-my__menu-item" data-page="page-history">' +
                '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="1 4 1 10 7 10"/><path d="M3.51 15a9 9 0 102.13-9.36L1 10"/></svg>' +
                '<span class="m-my__menu-item__text">学习历史</span>' + arrow +
            '</button>' +
            _btMenuItemHtml(arrow) +
            '<button class="m-my__menu-item" data-page="page-profile">' +
                '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 00.33 1.82l.06.06a2 2 0 010 2.83 2 2 0 01-2.83 0l-.06-.06a1.65 1.65 0 00-1.82-.33 1.65 1.65 0 00-1 1.51V21a2 2 0 01-4 0v-.09A1.65 1.65 0 009 19.4a1.65 1.65 0 00-1.82.33l-.06.06a2 2 0 01-2.83 0 2 2 0 010-2.83l.06-.06A1.65 1.65 0 004.68 15a1.65 1.65 0 00-1.51-1H3a2 2 0 010-4h.09A1.65 1.65 0 004.6 9a1.65 1.65 0 00-.33-1.82l-.06-.06a2 2 0 112.83-2.83l.06.06A1.65 1.65 0 009 4.68a1.65 1.65 0 001-1.51V3a2 2 0 014 0v.09a1.65 1.65 0 001 1.51 1.65 1.65 0 001.82-.33l.06-.06a2 2 0 012.83 2.83l-.06.06a1.65 1.65 0 00-.33 1.82V9a1.65 1.65 0 001.51 1H21a2 2 0 010 4h-.09a1.65 1.65 0 00-1.51 1z"/></svg>' +
                '<span class="m-my__menu-item__text">个人中心</span>' + arrow +
            '</button>' +
        '</div>';
    }

    function _btMenuItemHtml(arrow) {
        if (!_chatStatus || !_chatStatus.enabled || !_chatStatus.entry_visible) return '';
        return '<button class="m-my__menu-item" data-href="/chat/">' +
            '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>' +
            '<span class="m-my__menu-item__text">BT</span>' + arrow +
        '</button>';
    }

    function _bindEvents(loggedIn) {
        // 登录按钮
        var loginBtn = document.getElementById('my-login-btn');
        if (loginBtn) {
            loginBtn.addEventListener('click', function () {
                window.location.href = '/dl.html?from=mobile';
            });
        }

        // 菜单项：data-href 优先跳转独立 URL（如 BT 跳 /chat/），其次 data-page 走 MRouter
        var items = _container.querySelectorAll('.m-my__menu-item');
        for (var i = 0; i < items.length; i++) {
            items[i].addEventListener('click', function () {
                var href = this.getAttribute('data-href');
                if (href) {
                    if (loggedIn) {
                        window.location.href = href;
                    } else {
                        window.location.href = '/dl.html?from=mobile';
                    }
                    return;
                }
                var pageId = this.getAttribute('data-page');
                if (pageId) MRouter.push(pageId);
            });
        }

        // 退出登录
        var logoutBtn = document.getElementById('my-logout-btn');
        if (logoutBtn) {
            logoutBtn.addEventListener('click', function () {
                MDialog.confirm('退出登录', '确定要退出吗？', function () {
                    MApi.logout().then(function () {
                        MAuth.clear();
                        window.location.href = '/dl.html?from=mobile';
                    }).catch(function () {
                        MAuth.clear();
                        window.location.href = '/dl.html?from=mobile';
                    });
                });
            });
        }
    }

    function _esc(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    window.MMy = {
        init: init,
        render: render
    };
})();
