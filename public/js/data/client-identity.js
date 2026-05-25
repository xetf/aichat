/**
 * @module ClientIdentity
 * @description 生成并持久化最小匿名身份标识，用于个人收藏归属。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies 无
 *
 * @example
 * AppClientIdentity.init();
 * console.log(AppClientIdentity.getClientId());
 */
(function () {
    'use strict';

    /** @type {string} 匿名身份在 localStorage 中的存储键 */
    var STORAGE_KEY = 'marx_nexus_client_id';

    /** @type {string|null} 当前线程缓存的 client_id */
    var cachedClientId = null;

    /**
     * 初始化匿名身份。
     * 首次访问时自动生成，后续直接复用本地持久化值。
     */
    function init() {
        cachedClientId = loadOrCreateClientId();
    }

    /**
     * 获取当前匿名身份标识。
     *
     * @returns {string} 当前 client_id
     */
    function getClientId() {
        if (!cachedClientId) {
            cachedClientId = loadOrCreateClientId();
        }
        return cachedClientId;
    }

    /**
     * 读取本地身份；不存在时生成新身份。
     *
     * @returns {string} 有效的 client_id
     */
    function loadOrCreateClientId() {
        try {
            var existingClientId = window.localStorage.getItem(STORAGE_KEY);
            if (isValidClientId(existingClientId)) {
                return existingClientId;
            }

            var newClientId = generateClientId();
            window.localStorage.setItem(STORAGE_KEY, newClientId);
            return newClientId;
        } catch (error) {
            // localStorage 不可用时退化为会话级匿名身份，避免功能完全失效。
            return generateClientId();
        }
    }

    /**
     * 生成新的匿名身份标识。
     *
     * @returns {string} 新的 client_id
     */
    function generateClientId() {
        return 'client_' + Date.now().toString(36) + '_' + Math.random().toString(36).slice(2, 10);
    }

    /**
     * 校验 client_id 是否符合约定格式。
     *
     * @param {string|null} clientId - 待校验的标识
     * @returns {boolean} 是否为有效标识
     */
    function isValidClientId(clientId) {
        return typeof clientId === 'string' && /^client_[a-z0-9]+_[a-z0-9]+$/.test(clientId);
    }

    window.AppClientIdentity = {
        init: init,
        getClientId: getClientId
    };

})();
