/**
 * @module HistoryController
 * @description 浏览历史业务控制器。监听 CONCEPT_VIEWED 事件，自动记录浏览历史。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies api-client.js, auth-state.js
 */
(function () {
    'use strict';

    /** @type {boolean} 是否已初始化 */
    var _initialized = false;

    /**
     * 初始化历史记录控制器
     * 订阅 CONCEPT_VIEWED 事件，自动发送记录请求
     */
    function init() {
        if (_initialized) return;

        // 监听概念被查看事件 → 自动记录历史
        AppEventBus.subscribe('CONCEPT_VIEWED', function (data) {
            if (data && data.keyword) {
                recordView(data.keyword, data.source || 'node');
            }
        });

        _initialized = true;
    }

    /**
     * 记录一次浏览（内部调用）
     *
     * @param {string} keyword - 概念名称
     * @param {string} source - 来源
     */
    function recordView(keyword, source) {
        if (!window.AppAPI || typeof AppAPI.recordHistory !== 'function') {
            return;
        }

        AppAPI.recordHistory(keyword, source).catch(function (err) {
            // 静默失败，不影响用户体验
            console.warn('[HistoryController] 记录历史失败:', err);
        });
    }

    window.HistoryController = {
        init: init
    };
})();
