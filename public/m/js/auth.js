/**
 * 移动端认证状态管理
 */
(function () {
    'use strict';

    var _user = null;
    var _ready = false;
    var _readyCallbacks = [];

    function init() {
        // 优先用 sessionStorage 缓存避免闪白
        try {
            var cached = sessionStorage.getItem('_m_user');
            if (cached) _user = JSON.parse(cached);
        } catch (e) {}

        return MApi.getMe().then(function (data) {
            if (data && data.user) {
                if (data.user.status === 'disabled') {
                    _user = null;
                    _clearCache();
                } else {
                    _user = data.user;
                    _saveCache(_user);
                }
            } else {
                _user = null;
                _clearCache();
            }
            _ready = true;
            _flushReady();
            return _user;
        }).catch(function () {
            _ready = true;
            _flushReady();
            return _user;
        });
    }

    function onReady(fn) {
        if (_ready) { fn(_user); return; }
        _readyCallbacks.push(fn);
    }

    function _flushReady() {
        _readyCallbacks.forEach(function (fn) { fn(_user); });
        _readyCallbacks = [];
    }

    function isLoggedIn() { return _user !== null; }
    function getUser() { return _user ? Object.assign({}, _user) : null; }

    function setUser(user) {
        _user = user;
        if (user) _saveCache(user); else _clearCache();
    }

    function clear() {
        _user = null;
        _clearCache();
    }

    function requireLogin(actionName) {
        if (_user) return true;
        MToast.show(actionName ? (actionName + '需要先登录') : '请先登录', 'error');
        return false;
    }

    function _saveCache(u) {
        try { sessionStorage.setItem('_m_user', JSON.stringify(u)); } catch (e) {}
    }
    function _clearCache() {
        try { sessionStorage.removeItem('_m_user'); } catch (e) {}
    }

    window.MAuth = {
        init: init,
        onReady: onReady,
        isLoggedIn: isLoggedIn,
        getUser: getUser,
        setUser: setUser,
        clear: clear,
        requireLogin: requireLogin
    };
})();
