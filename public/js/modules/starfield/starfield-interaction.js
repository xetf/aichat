/**
 * @module StarfieldInteraction
 * @description 星空交互器。节点点击事件、拖拽平移、滚轮缩放、节点高亮。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies config.js, event-bus.js, starfield-renderer.js
 * 
 * @example
 * AppStarfieldInteraction.init();
 */
(function () {
    'use strict';

    /** @type {Object|null} ECharts实例缓存 */
    var chartInstance = null;

    /** @type {number|null} 节点点击防抖定时器 */
    var clickDebounceTimer = null;

    /** @type {number} 节点点击防抖延迟（毫秒） */
    var CLICK_DEBOUNCE_MS = 300;

    /** @type {boolean} 是否已绑定过事件（防止重复绑定） */
    var isEventsBound = false;

    /**
     * 初始化星空交互事件
     * 【防御1：防止事件幽灵】先解绑旧事件再重新绑定，杜绝重复触发
     * 
     * @example
     * AppStarfieldInteraction.init();
     */
    function init() {
        chartInstance = AppStarfieldRenderer.getChartInstance();
        if (!chartInstance) {
            console.warn('[StarfieldInteraction] ECharts实例未就绪');
            return;
        }

        // 如果之前已绑定过，先执行解绑操作
        if (isEventsBound) {
            unbindAllEvents();
        }

        bindNodeClickEvent();
        bindNodeHoverEvent();
        isEventsBound = true;
    }

    /**
     * 【防御1】解绑所有ECharts事件监听
     * 在重新绑定前调用，清除可能残留的旧监听器
     */
    function unbindAllEvents() {
        if (!chartInstance) return;

        // 使用 ECharts 的 off 方法移除所有已注册的事件处理器
        chartInstance.off('click');
        chartInstance.off('mouseover');
        chartInstance.off('mouseout');
    }

    /**
     * 绑定节点点击事件
     * 点击概念文字时，通过事件总线通知面板模块
     * 添加防抖机制，防止频繁点击
     */
    function bindNodeClickEvent() {
        chartInstance.on('click', { seriesIndex: 0 }, function (params) {
            if (params.data && params.data.name) {
                // 清除上一次未执行的定时器
                if (clickDebounceTimer !== null) {
                    clearTimeout(clickDebounceTimer);
                }
                
                // 设置新的防抖定时器
                var keyword = params.data.name;
                clickDebounceTimer = setTimeout(function () {
                    clickDebounceTimer = null;
                    AppEventBus.publish('NODE_CLICKED', { keyword: keyword });
                }, CLICK_DEBOUNCE_MS);
            }
        });
    }

    /**
     * 绑定节点鼠标悬停/离开事件
     * 使用 ECharts 原生 dispatchAction O(1) 操作，不再 getOption/setOption
     */
    function bindNodeHoverEvent() {
        chartInstance.on('mouseover', { seriesIndex: 0 }, function (params) {
            if (params.data && params.data.name) {
                highlightNode(params.data.name);
            }
        });

        chartInstance.on('mouseout', { seriesIndex: 0 }, function () {
            downplayAllNodes();
        });
    }

    /** @type {string|null} 当前高亮的节点名 */
    var currentHighlight = null;

    /**
     * 高亮指定节点，其余自动进入 blur 态（褪色不隐藏）
     * O(1) 操作 — 通过 dispatchAction 触发 ECharts 三态引擎
     *
     * @param {string} keyword - 概念名称
     */
    function highlightNode(keyword) {
        if (!chartInstance) return;
        currentHighlight = keyword;

        chartInstance.dispatchAction({
            type: 'highlight',
            seriesIndex: 0,
            name: keyword
        });
    }

    /**
     * 取消所有高亮/模糊状态，恢复默认
     * O(1) 操作 — 通过 dispatchAction 触发 ECharts 三态引擎
     */
    function downplayAllNodes() {
        if (!chartInstance) return;
        currentHighlight = null;

        chartInstance.dispatchAction({
            type: 'downplay',
            seriesIndex: 0
        });
    }

    /**
     * 使星空画布恢复清晰（面板关闭后调用）
     */
    function restoreStarfield() {
        var containerElement = document.getElementById('starfield-container');
        if (containerElement) {
            containerElement.classList.remove('starfield--blurred');
        }
    }

    /**
     * 使星空画布模糊（面板打开时调用）
     */
    function blurStarfield() {
        var containerElement = document.getElementById('starfield-container');
        if (containerElement) {
            containerElement.classList.add('starfield--blurred');
        }
    }

    /**
     * 恢复所有节点默认亮度（返回主页/关闭面板时调用）
     * O(1) 操作 — 复用 downplayAllNodes 取消所有高亮/模糊状态
     */
    function restoreAllNodes() {
        downplayAllNodes();
    }

    window.AppStarfieldInteraction = {
        init: init,
        unbindAllEvents: unbindAllEvents,
        highlightNode: highlightNode,
        restoreAllNodes: restoreAllNodes,
        restoreStarfield: restoreStarfield,
        blurStarfield: blurStarfield
    };

})();
