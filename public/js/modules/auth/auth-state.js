/**
 * @module AuthState
 * @description 认证状态管理 - 保存当前用户信息、登录状态、注册开关
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 使用方式：
 *   AuthState.init()          // 应用启动时调用，从 /api/auth/me.php 恢复登录态
 *   AuthState.isLoggedIn()    // 是否已登录
 *   AuthState.getUser()       // 获取当前用户对象或 null
 */
(function () {
    'use strict';

    /** @type {Object|null} 当前登录用户信息 */
    var _currentUser = null;

    /** @type {boolean} 是否已初始化（防止重复请求） */
    var _initialized = false;

    /** @type {boolean} 注册是否开放（服务端配置） */
    var _registrationEnabled = true;

    /**
     * 初始化认证状态（应用启动时调用）
     *
     * @returns {Promise<Object|null>} 当前用户对象或 null
     */
    function init() {
        if (_initialized) {
            return Promise.resolve(_currentUser);
        }

        // 先检查是否有本地缓存（避免闪烁）
        var cachedUser = loadFromSessionStorage();
        if (cachedUser) {
            _currentUser = cachedUser;
        }

        return fetch(AppConfig.API_BASE_URL + '/auth/me.php', {
            credentials: 'include'  // 携带 cookie
        })
        .then(function (response) { return response.json(); })
        .then(function (json) {
            if (json && json.data && json.data.user) {
                var user = json.data.user;
                if (user.status === 'disabled') {
                    // 账户已被管理员禁用 → 强制登出
                    _currentUser = null;
                    clearSessionStorage();
                    publish('AUTH_STATE_CHANGED', null);
                    publish('AUTH_KICKED', '账户已被禁用，请重新登录');
                    return null;
                }
                _currentUser = user;
                saveToSessionStorage(_currentUser);
                startHeartbeat();
                publish('AUTH_STATE_CHANGED', _currentUser);
            } else {
                // 未登录
                if (_currentUser !== null) {
                    publish('AUTH_STATE_CHANGED', null);
                }
                _currentUser = null;
                clearSessionStorage();
            }
            _initialized = true;
            return _currentUser;
        })
        .catch(function () {
            _initialized = true;
            return _currentUser; // 失败时使用缓存值
        });
    }

    /** 用户登录成功后更新状态 + 启动心跳 */
    function login(user, csrfToken) {
        _currentUser = user;
        saveToSessionStorage(user);
        if (csrfToken) {
            sessionStorage.setItem('_mksx_csrf', csrfToken);
        }
        startHeartbeat();
        publish('AUTH_LOGIN_SUCCESS', user);
        publish('AUTH_STATE_CHANGED', user);
    }

    /** 用户退出后清除状态 + 停止心跳 */
    function logout() {
        var prevUser = _currentUser;
        _currentUser = null;
        clearSessionStorage();
        stopHeartbeat();
        publish('AUTH_LOGOUT_SUCCESS', prevUser);
        publish('AUTH_STATE_CHANGED', null);
    }

    /** 判断是否已登录 */
    function isLoggedIn() {
        return _currentUser !== null;
    }

    /** 获取当前用户对象 */
    function getUser() {
        return _currentUser ? Object.assign({}, _currentUser) : null;
    }

    /** 获取 CSRF Token */
    function getCsrfToken() {
        return sessionStorage.getItem('_mksx_csrf') || '';
    }

    /** 设置注册开关状态 */
    function setRegistrationEnabled(enabled) {
        _registrationEnabled = !!enabled;
        if (!enabled) {
            publish('REGISTRATION_DISABLED_NOTICE');
        }
    }

    /** 注册是否开放 */
    function isRegistrationEnabled() {
        return _registrationEnabled;
    }

    /** @type {Object|null} 系统设置快照（从服务端加载） */
    var _settings = null;

    /** 加载系统设置快照 */
    function loadSettings() {
        return fetch(AppConfig.API_BASE_URL + '/admin/settings.php', { credentials: 'include' })
            .then(function (r) { return r.json(); })
            .then(function (json) {
                if (json && json.data && json.data.settings) {
                    var map = {};
                    json.data.settings.forEach(function (s) {
                        map[s.key] = s.value;
                    });
                    _settings = map;
                }
                return _settings;
            })
            .catch(function () {
                return null;
            });
    }

    /** 获取单个设置值 */
    function getSetting(key, defaultVal) {
        if (_settings && _settings.hasOwnProperty(key)) {
            return _settings[key];
        }
        return defaultVal;
    }

    /** 是否允许游客使用AI */
    function isGuestUsageEnabled() {
        var v = getSetting('ai.guest_usage_enabled', 'false');
        return v === 'true' || v === '1';
    }

    /** 是否允许AI实时生成 */
    function isRealtimeGenerationEnabled() {
        var v = getSetting('ai.realtime_generation_enabled', 'true');
        return v === 'true' || v === '1';
    }

    /** 每日AI操作次数上限 */
    function getDailyUserLimit() {
        var v = getSetting('ai.daily_user_limit', '10');
        return parseInt(v, 10) || 10;
    }

    /** AI生成内容是否自动发布 */
    function isAutoPublishAIEnabled() {
        var v = getSetting('content.auto_publish_ai_generated', 'false');
        return v === 'true' || v === '1';
    }

    /** 是否维护模式 */
    function isMaintenanceMode() {
        var v = getSetting('site.maintenance_mode', 'false');
        return v === 'true' || v === '1';
    }

    // ---- 内部方法 ----

    function saveToSessionStorage(user) {
        try {
            sessionStorage.setItem('_mksx_user', JSON.stringify(user));
        } catch (e) {
            // sessionStorage 不可用时静默失败
        }
    }

    function loadFromSessionStorage() {
        try {
            var raw = sessionStorage.getItem('_mksx_user');
            return raw ? JSON.parse(raw) : null;
        } catch (e) {
            return null;
        }
    }

    function clearSessionStorage() {
        try {
            sessionStorage.removeItem('_mksx_user');
            sessionStorage.removeItem('_mksx_csrf');
        } catch (e) {}
    }

    /** 发布全局事件 */
    function publish(eventName, data) {
        if (typeof window.CustomEvent === 'function') {
            window.dispatchEvent(new CustomEvent(eventName, { detail: data }));
        }
    }

    // ---- 在线心跳 ----

    var _heartbeatTimer = null;

    function startHeartbeat() {
        stopHeartbeat();
        // 立即发一次心跳，确保登录即刻标记在线
        sendHeartbeat();
        _heartbeatTimer = setInterval(sendHeartbeat, 120000);
    }

    function stopHeartbeat() {
        if (_heartbeatTimer) { clearInterval(_heartbeatTimer); _heartbeatTimer = null; }
    }

    function sendHeartbeat() {
        fetch(AppConfig.API_BASE_URL + '/heartbeat.php', {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ _: Date.now() })
        }).catch(function () {}); // 心跳失败静默，不影响用户体验
    }

    window.AuthState = {
        init: init,
        login: login,
        logout: logout,
        isLoggedIn: isLoggedIn,
        getUser: getUser,
        getCsrfToken: getCsrfToken,
        setRegistrationEnabled: setRegistrationEnabled,
        isRegistrationEnabled: isRegistrationEnabled,
        loadSettings: loadSettings,
        getSetting: getSetting,
        isGuestUsageEnabled: isGuestUsageEnabled,
        isRealtimeGenerationEnabled: isRealtimeGenerationEnabled,
        getDailyUserLimit: getDailyUserLimit,
        isAutoPublishAIEnabled: isAutoPublishAIEnabled,
        isMaintenanceMode: isMaintenanceMode
    };
})();
