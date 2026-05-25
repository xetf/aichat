/**
 * @module AuthController
 * @description 认证业务控制器 - 调用 API 处理登录/注册/退出/迁移逻辑
 * @author Marx-Nexus Team
 * @version 1.0.0
 */
(function () {
    'use strict';

    /**
     * 退出登录
     *
     * @returns {Promise<void>}
     */
    function logout() {
        return fetch(AppConfig.API_BASE_URL + '/auth/logout.php', {
            method: 'POST',
            credentials: 'include'
        })
        .then(function (r) { return r.json(); })
        .then(function () {
            AuthState.logout();
        });
    }

    /**
     * 触发匿名数据迁移（登录后调用）
     *
     * @param {string} clientId - 当前设备的匿名 ID
     * @returns {Promise<Object>} 迁移结果
     */
    function migrateAnonymous(clientId) {
        if (!clientId || !AuthState.isLoggedIn()) return Promise.resolve(null);

        return fetch(AppConfig.API_BASE_URL + '/auth/migrate_anonymous.php', {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ client_id: clientId })
        })
        .then(function (r) { return r.json(); })
        .then(function (json) {
            if (json && json.success && json.data && json.data.total > 0) {
                publish('ANONYMOUS_DATA_MIGRATED', json.data);
                showToast('已同步本设备收藏数据');
                // 通知其他模块刷新数据
                if (window.AppAPI && typeof AppAPI.getFavorites === 'function') {
                    return AppAPI.getFavorites().then(function () { return json.data; });
                }
            }
            return null;
        });
    }

    /** 跳转到登录页 */
    function openLogin() {
        window.location.href = '/dl.html';
    }

    /** 跳转到注册页 */
    function openRegister() {
        window.location.href = '/dl.html';
    }

    function publish(eventName, data) {
        if (typeof window.CustomEvent === 'function') {
            window.dispatchEvent(new CustomEvent(eventName, { detail: data }));
        }
    }

    function showToast(msg) {
        var toast = document.createElement('div');
        toast.className = 'auth-toast';
        toast.textContent = msg;
        toast.style.cssText =
            'position:fixed;bottom:24px;left:50%;transform:translateX(-50%);' +
            'background:#1a1a2e;color:#fff;padding:10px 20px;border-radius:6px;' +
            'z-index:10001;font-size:14px;animation:fadeInUp 0.3s ease';
        document.body.appendChild(toast);
        setTimeout(function () { toast.remove(); }, 3000);
    }

    window.AuthController = {
        logout: logout,
        migrateAnonymous: migrateAnonymous,
        openLogin: openLogin,
        openRegister: openRegister
    };
})();
