/**
 * @module UserMenu
 * @description 右上角用户菜单 UI - 未登录显示登录按钮, 已登录显示用户菜单
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 使用方弟:
 *   UserMenu.init()   // 在页面 header 区域的挂载点渲染菜单
 *
 * 前提: HTML 中需要有一个容器 <div id="user-menu-anchor"></div>
 */
(function () {
    'use strict';

    var _anchor = null;
    var _menuEl = null;
    var _menuOpen = false;
    // BT 入口可见性缓存，由 /chat/api/public_status.php 异步加载
    var _chatStatus = null;
    var _chatStatusLoading = null;

    /**
     * 加载 chat 模块对外可见性（一次会话内缓存）。
     * 失败 / 接口不存在 → 静默返回 entry_visible=false（不渲染 BT 项）。
     */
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

    function init(anchor) {
        _anchor = typeof anchor === 'string'
            ? document.querySelector(anchor)
            : anchor;

        if (!_anchor) {
            console.warn('[UserMenu] 找不到挂载点, 请确保页面中有 #user-menu-anchor');
            return;
        }

        // 启动时异步拉一次 chat 入口可见性；拿到结果后再次 render（避免首屏闪烁）
        loadChatStatus().then(function () { render(); });
        render();

        function scheduleRender() {
            render();
            Promise.resolve().then(function () { render(); });
        }

        window.addEventListener('AUTH_STATE_CHANGED', scheduleRender);
        window.addEventListener('AUTH_LOGIN_SUCCESS', scheduleRender);
        window.addEventListener('AUTH_LOGOUT_SUCCESS', scheduleRender);
        window.addEventListener('AUTH_KICKED', function (e) {
            alert(e.detail || '账户已被禁用，请重新登录');
            window.location.href = '/dl.html';
        });

        document.addEventListener('click', function (e) {
            if (_menuOpen && _menuEl && !_menuEl.contains(e.target)) {
                closeMenu();
            }
        });
    }

    function render() {
        var isLoggedIn = AuthState.isLoggedIn();
        var user = AuthState.getUser();
        var isRegEnabled = AuthState.isRegistrationEnabled();

        _anchor.innerHTML = '';

        if (isLoggedIn && user) {
            var menu = document.createElement('div');
            menu.className = 'user-menu-wrapper';

            var trigger = document.createElement('button');
            trigger.className = 'user-menu-trigger';
            trigger.innerHTML =
                '<span class="user-avatar">' +
                    (user.display_name ? user.display_name.charAt(0).toUpperCase() : 'U') +
                '</span>' +
                '<span class="user-name">' + escapeHtml(user.display_name || user.username) + '</span>' +
                '<span class="menu-arrow">&#9662;</span>';
            trigger.addEventListener('click', function (e) {
                e.stopPropagation();
                toggleMenu();
            });
            menu.appendChild(trigger);

            // BT 入口仅在 chat 模块「开启 + 入口可见」都为 true 时显示
            var showChatEntry = !!(_chatStatus && _chatStatus.enabled && _chatStatus.entry_visible);
            var chatEntryHtml = showChatEntry
                ? '<div class="dropdown-item dropdown-item--with-icon" data-action="chat">' +
                    '<svg class="dropdown-item__icon" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
                        '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"></path>' +
                    '</svg>' +
                    '<span>BT</span>' +
                  '</div>'
                : '';

            _menuEl = document.createElement('div');
            _menuEl.className = 'user-dropdown-menu';
            _menuEl.innerHTML =
                '<div class="dropdown-item" data-action="profile">个人中心</div>' +
                '<div class="dropdown-divider"></div>' +
                '<div class="dropdown-item" data-action="favorites">我的收藏</div>' +
                '<div class="dropdown-item" data-action="path">学习规划</div>' +
                '<div class="dropdown-item" data-action="progress">学习进度</div>' +
                '<div class="dropdown-item" data-action="history">学习历史</div>' +
                chatEntryHtml +
                '<div class="dropdown-divider"></div>' +
                '<div class="dropdown-item dropdown-logout" data-action="logout">退出登录</div>';

            _menuEl.addEventListener('click', handleMenuAction);
            menu.appendChild(_menuEl);
            _anchor.appendChild(menu);
        } else {
            var wrapper = document.createElement('div');
            wrapper.className = 'auth-buttons-wrapper';

            var loginBtn = document.createElement('button');
            loginBtn.className = 'btn-login';
            loginBtn.textContent = '登 录';
            loginBtn.addEventListener('click', function () { AuthController.openLogin(); });
            wrapper.appendChild(loginBtn);

            if (isRegEnabled) {
                var regBtn = document.createElement('button');
                regBtn.className = 'btn-register';
                regBtn.textContent = '注 册';
                regBtn.addEventListener('click', function () { AuthController.openRegister(); });
                wrapper.appendChild(regBtn);
            }

            _anchor.appendChild(wrapper);
        }
    }

    function toggleMenu() {
        if (!_menuEl) return;
        var willOpen = !_menuOpen;
        _menuOpen = willOpen;
        _menuEl.classList.toggle('open', willOpen);
        // 仅在"由关变开"时关闭其他全屏/半屏视图：避免菜单叠加遮挡
        if (willOpen) closeOtherViews(null);
    }

    function closeMenu() {
        _menuOpen = false;
        if (_menuEl) _menuEl.classList.remove('open');
    }

    // ---- 视图互斥：同一时间只保留一个全局视图 ----
    // 各视图的"关闭"桥接。保持静默：视图不存在或抛错都不要影响菜单逻辑。
    var VIEW_CLOSERS = {
        favorites: function () {
            if (window.AppFavoritesView && typeof AppFavoritesView.close === 'function') {
                try { AppFavoritesView.close(); } catch (e) {}
            }
        },
        path: function () {
            if (window.PathController && typeof PathController.close === 'function') {
                try { PathController.close(); } catch (e) {}
            }
        },
        progress: function () {
            if (window.ProgressView && typeof ProgressView.close === 'function') {
                try { ProgressView.close(); } catch (e) {}
            }
        },
        history: function () {
            if (window.HistoryView && typeof HistoryView.close === 'function') {
                try { HistoryView.close(); } catch (e) {}
            }
        }
    };

    /**
     * 关闭除指定视图之外的所有同级视图（含 profile modal）。
     * @param {string|null} except - 需要跳过的 key，null 表示全关
     */
    function closeOtherViews(except) {
        Object.keys(VIEW_CLOSERS).forEach(function (key) {
            if (key !== except) VIEW_CLOSERS[key]();
        });
        // profile 弹窗与上述抽屉/面板同为"大窗口"，同样互斥
        if (except !== 'profile') closeProfileModal();
    }

    function handleMenuAction(e) {
        // 子元素（SVG / span）冒泡上来时，e.target 不是 dropdown-item div；用 closest 兜底
        var item = e.target.closest && e.target.closest('[data-action]');
        var action = item ? item.getAttribute('data-action') : (e.target.getAttribute && e.target.getAttribute('data-action'));
        if (!action) return;

        closeMenu();

        var needLoginActions = ['favorites', 'path', 'progress', 'history', 'profile', 'chat'];
        if (needLoginActions.indexOf(action) !== -1 && !AuthState.isLoggedIn()) {
            showToast('请先登录后再使用此功能');
            AuthController.openLogin();
            return;
        }

        switch (action) {
            case 'logout':
                AuthController.logout().then(function () {
                    window.location.href = '/dl.html';
                });
                break;
            case 'favorites':
                if (window.AppFavoritesView && typeof AppFavoritesView.toggle === 'function') {
                    // 先关其他面板，避免叠加遮挡
                    closeOtherViews('favorites');
                    AppFavoritesView.toggle();
                } else {
                    showToast('收藏夹功能暂不可用');
                }
                break;
            case 'path':
                if (window.PathController && typeof PathController.openBlank === 'function') {
                    closeOtherViews('path');
                    PathController.openBlank(null);
                } else {
                    showToast('学习规划功能暂不可用');
                }
                break;
            case 'progress':
                if (window.ProgressView && typeof ProgressView.toggle === 'function') {
                    closeOtherViews('progress');
                    ProgressView.toggle();
                } else {
                    showToast('学习进度功能即将上线');
                }
                break;
            case 'history':
                if (window.HistoryView && typeof HistoryView.toggle === 'function') {
                    closeOtherViews('history');
                    HistoryView.toggle();
                } else {
                    showToast('学习历史功能即将上线');
                }
                break;
            case 'profile':
                closeOtherViews('profile');
                openProfileModal();
                break;
            case 'chat':
                // BT 是独立 SPA，直接跳页面（保持用户的输入状态由 chat 自己 SessionStorage 管理）
                window.location.href = '/chat/';
                break;
        }
    }

    function openProfileModal() {
        var user = AuthState.getUser();
        if (!user) return;
        if (document.getElementById('profile-modal-overlay')) return;

        var overlay = document.createElement('div');
        overlay.id = 'profile-modal-overlay';
        overlay.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.55);z-index:10000;display:flex;align-items:center;justify-content:center;backdrop-filter:blur(4px);-webkit-backdrop-filter:blur(4px);';

        var modal = document.createElement('div');
        modal.style.cssText = 'background:rgba(26,31,46,0.88);border:1px solid rgba(79,195,247,0.2);border-radius:16px;padding:32px;width:420px;max-width:90vw;box-shadow:0 8px 40px rgba(0,0,0,0.5),0 0 20px rgba(79,195,247,0.1);position:relative;backdrop-filter:blur(16px);-webkit-backdrop-filter:blur(16px);';
        modal.innerHTML =
            '<h3 style="margin:0 0 24px;font-size:18px;color:#4fc3f7;font-weight:700;text-shadow:0 0 10px rgba(79,195,247,0.3);">个人中心</h3>' +
            '<div style="margin-bottom:20px;">' +
                '<div style="font-size:13px;color:#8892a4;margin-bottom:4px;">用户名</div>' +
                '<div style="font-size:15px;font-weight:600;color:#e0e6f0;">' + escapeHtml(user.username) + '</div>' +
            '</div>' +
            '<div style="margin-bottom:24px;">' +
                '<label style="font-size:13px;color:#8892a4;display:block;margin-bottom:4px;">昵称</label>' +
                '<div style="display:flex;gap:8px;">' +
                    '<input type="text" id="profile-nickname" value="' + escapeHtml(user.display_name || '') + '" style="flex:1;padding:10px 14px;border:1px solid rgba(79,195,247,0.25);border-radius:8px;font-size:14px;color:#e0e6f0;background:rgba(255,255,255,0.05);outline:none;transition:border-color 0.2s;">' +
                    '<button id="profile-save-nickname" class="btn-login" style="padding:8px 20px;white-space:nowrap;border-radius:8px;background:rgba(79,195,247,0.15);color:#4fc3f7;border:1px solid rgba(79,195,247,0.35);transition:all 0.2s;">保存</button>' +
                '</div>' +
                '<span id="profile-nickname-status" style="font-size:12px;color:#81c784;display:none;"></span>' +
            '</div>' +
            '<div style="border-top:1px solid rgba(255,255,255,0.07);padding-top:20px;margin-bottom:8px;">' +
                '<div style="font-size:14px;font-weight:600;margin-bottom:12px;color:#e0e6f0;">修改密码</div>' +
                '<input type="password" id="profile-old-pwd" placeholder="当前密码" style="width:100%;padding:10px 14px;border:1px solid rgba(79,195,247,0.2);border-radius:8px;font-size:14px;color:#e0e6f0;background:rgba(255,255,255,0.05);margin-bottom:10px;box-sizing:border-box;outline:none;transition:border-color 0.2s;">' +
                '<input type="password" id="profile-new-pwd" placeholder="新密码（至少 8 位）" style="width:100%;padding:10px 14px;border:1px solid rgba(79,195,247,0.2);border-radius:8px;font-size:14px;color:#e0e6f0;background:rgba(255,255,255,0.05);margin-bottom:10px;box-sizing:border-box;outline:none;transition:border-color 0.2s;">' +
                '<input type="password" id="profile-confirm-pwd" placeholder="确认新密码" style="width:100%;padding:10px 14px;border:1px solid rgba(79,195,247,0.2);border-radius:8px;font-size:14px;color:#e0e6f0;background:rgba(255,255,255,0.05);margin-bottom:12px;box-sizing:border-box;outline:none;transition:border-color 0.2s;">' +
                '<button id="profile-change-pwd" class="btn-login" style="width:100%;border-radius:8px;background:rgba(79,195,247,0.15);color:#4fc3f7;border:1px solid rgba(79,195,247,0.35);padding:10px;transition:all 0.2s;">修改密码</button>' +
                '<span id="profile-pwd-status" style="font-size:12px;display:block;margin-top:6px;text-align:center;"></span>' +
            '</div>' +
            '<button id="profile-close" style="position:absolute;top:12px;right:16px;background:none;border:none;font-size:20px;cursor:pointer;color:#8892a4;width:32px;height:32px;display:flex;align-items:center;justify-content:center;border-radius:50%;transition:all 0.2s;">&times;</button>';

        overlay.appendChild(modal);
        document.body.appendChild(overlay);

        modal.querySelector('#profile-close').addEventListener('click', closeProfileModal);
        overlay.addEventListener('click', function (e) { if (e.target === overlay) closeProfileModal(); });

        var closeBtn = modal.querySelector('#profile-close');
        closeBtn.addEventListener('mouseenter', function () { this.style.color = '#e0e6f0'; this.style.background = 'rgba(255,255,255,0.1)'; });
        closeBtn.addEventListener('mouseleave', function () { this.style.color = '#8892a4'; this.style.background = 'none'; });

        var profileInputs = modal.querySelectorAll('input[type="text"], input[type="password"]');
        for (var pi = 0; pi < profileInputs.length; pi++) {
            (function (el) {
                el.addEventListener('focus', function () { el.style.borderColor = 'rgba(79,195,247,0.6)'; });
                el.addEventListener('blur', function () { el.style.borderColor = 'rgba(79,195,247,0.2)'; });
            })(profileInputs[pi]);
        }

        var saveBtn = modal.querySelector('#profile-save-nickname');
        saveBtn.addEventListener('mouseenter', function () { this.style.background = 'rgba(79,195,247,0.28)'; this.style.borderColor = 'rgba(79,195,247,0.55)'; });
        saveBtn.addEventListener('mouseleave', function () { this.style.background = 'rgba(79,195,247,0.15)'; this.style.borderColor = 'rgba(79,195,247,0.35)'; });

        var pwdBtn = modal.querySelector('#profile-change-pwd');
        pwdBtn.addEventListener('mouseenter', function () { this.style.background = 'rgba(79,195,247,0.28)'; this.style.borderColor = 'rgba(79,195,247,0.55)'; });
        pwdBtn.addEventListener('mouseleave', function () { this.style.background = 'rgba(79,195,247,0.15)'; this.style.borderColor = 'rgba(79,195,247,0.35)'; });

        modal.querySelector('#profile-save-nickname').addEventListener('click', function () {
            var nn = modal.querySelector('#profile-nickname').value.trim();
            var status = modal.querySelector('#profile-nickname-status');
            if (!nn) { status.style.color = '#ef5350'; status.textContent = '昵称不能为空'; status.style.display = ''; return; }
            status.style.display = ''; status.style.color = '#8892a4'; status.textContent = '保存中...';
            fetch(AppConfig.API_BASE_URL + '/user/profile.php', {
                method: 'POST',
                credentials: 'include',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'update_nickname', display_name: nn })
            }).then(function (r) { return r.json(); })
            .then(function (resp) {
                if (resp.success) {
                    status.style.color = '#81c784'; status.textContent = '昵称已更新';
                    var cu = JSON.parse(sessionStorage.getItem('_mksx_user') || '{}');
                    cu.display_name = nn;
                    sessionStorage.setItem('_mksx_user', JSON.stringify(cu));
                    window.dispatchEvent(new CustomEvent('AUTH_STATE_CHANGED', { detail: cu }));
                } else {
                    status.style.color = '#ef5350'; status.textContent = resp.message || '保存失败';
                }
            }).catch(function () { status.style.color = '#ef5350'; status.textContent = '网络错误'; });
        });

        modal.querySelector('#profile-change-pwd').addEventListener('click', function () {
            var oldPwd = modal.querySelector('#profile-old-pwd').value;
            var newPwd = modal.querySelector('#profile-new-pwd').value;
            var cfmPwd = modal.querySelector('#profile-confirm-pwd').value;
            var status = modal.querySelector('#profile-pwd-status');
            if (!oldPwd) { status.style.color = '#ef5350'; status.textContent = '请输入当前密码'; return; }
            if (newPwd.length < 8) { status.style.color = '#ef5350'; status.textContent = '新密码至少 8 个字符'; return; }
            if (newPwd !== cfmPwd) { status.style.color = '#ef5350'; status.textContent = '两次输入的新密码不致'; return; }
            status.style.color = '#8892a4'; status.textContent = '提交中...';
            fetch(AppConfig.API_BASE_URL + '/user/profile.php', {
                method: 'POST',
                credentials: 'include',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'change_password', old_password: oldPwd, new_password: newPwd, confirm_password: cfmPwd })
            }).then(function (r) { return r.json(); })
            .then(function (resp) {
                if (resp.success) {
                    status.style.color = '#81c784'; status.textContent = '密码修改成功';
                    modal.querySelector('#profile-old-pwd').value = '';
                    modal.querySelector('#profile-new-pwd').value = '';
                    modal.querySelector('#profile-confirm-pwd').value = '';
                } else {
                    status.style.color = '#ef5350'; status.textContent = resp.message || '修改失败';
                }
            }).catch(function () { status.style.color = '#ef5350'; status.textContent = '网络错误'; });
        });
    }

    function closeProfileModal() {
        var overlay = document.getElementById('profile-modal-overlay');
        if (overlay) overlay.remove();
    }

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    function showToast(msg) {
        var toast = document.createElement('div');
        toast.textContent = msg;
        toast.style.cssText =
            'position:fixed;bottom:24px;left:50%;transform:translateX(-50%);' +
            'background:#1a1a2e;color:#fff;padding:10px 20px;border-radius:6px;' +
            'z-index:10001;font-size:14px;';
        document.body.appendChild(toast);
        setTimeout(function () { toast.remove(); }, 2500);
    }

    window.UserMenu = {
        init: init,
        render: render
    };
})();
