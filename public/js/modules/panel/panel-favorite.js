/**
 * @module PanelFavorite
 * @description 概念面板中的收藏按钮视图。只负责显示状态和触发收藏事件。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies event-bus.js
 *
 * @example
 * AppPanelFavorite.init();
 */
(function () {
    'use strict';

    /** @type {HTMLButtonElement|null} 面板收藏按钮 */
    var $favoriteButton = null;

    /** @type {string|null} 当前概念关键字 */
    var currentKeyword = null;

    /** @type {boolean} 当前概念是否已收藏 */
    var isFavorited = false;

    /** @type {boolean} 当前按钮是否处于请求中 */
    var isPending = false;

    /** @type {number|null} 失败提示恢复定时器 */
    var feedbackTimer = null;

    /**
     * 初始化面板收藏按钮。
     */
    function init() {
        $favoriteButton = document.getElementById('panel-favorite-btn');
        if (!$favoriteButton) {
            return;
        }

        renderButton();
        $favoriteButton.addEventListener('click', handleButtonClick);

        AppEventBus.subscribe('CONCEPT_VIEWED', handleConceptViewed);
        AppEventBus.subscribe('CURRENT_FAVORITE_STATUS_CHANGED', handleFavoriteStatusChanged);
        AppEventBus.subscribe('FAVORITES_SYNC_FAILED', handleFavoriteSyncFailed);
        AppEventBus.subscribe('PANEL_CLOSED', resetTransientState);
    }

    /**
     * 处理收藏按钮点击。
     */
    function handleButtonClick() {
        if (!$favoriteButton || !currentKeyword || isPending) {
            return;
        }

        isPending = true;
        renderButton();

        AppEventBus.publish('FAVORITE_TOGGLE_REQUESTED', {
            keyword: currentKeyword
        });
    }

    /**
     * 在概念切换时刷新按钮绑定的关键字。
     *
     * @param {Object} data - 概念展示事件数据
     */
    function handleConceptViewed(data) {
        if (!data || !data.keyword) {
            return;
        }

        clearFeedbackTimer();
        currentKeyword = data.keyword;
        isPending = false;
        renderButton();
    }

    /**
     * 根据收藏状态刷新按钮表现。
     *
     * @param {Object} data - 收藏状态事件数据
     */
    function handleFavoriteStatusChanged(data) {
        if (!data || !data.keyword || data.keyword !== currentKeyword) {
            return;
        }

        isFavorited = !!data.isFavorited;
        isPending = false;
        renderButton();
    }

    /**
     * 收藏同步失败时显示短暂反馈。
     *
     * @param {Object} data - 失败事件数据
     */
    function handleFavoriteSyncFailed(data) {
        if (!$favoriteButton || !data || data.keyword !== currentKeyword) {
            return;
        }

        isPending = false;
        $favoriteButton.textContent = '收藏失败';
        $favoriteButton.classList.remove('panel__header__favorite--active');

        clearFeedbackTimer();
        feedbackTimer = setTimeout(function () {
            feedbackTimer = null;
            renderButton();
        }, 1800);
    }

    /**
     * 重置临时状态，避免关闭面板后残留“处理中”。
     */
    function resetTransientState() {
        clearFeedbackTimer();
        isPending = false;
        renderButton();
    }

    /**
     * 清理失败反馈定时器。
     */
    function clearFeedbackTimer() {
        if (feedbackTimer !== null) {
            clearTimeout(feedbackTimer);
            feedbackTimer = null;
        }
    }

    /**
     * 根据当前状态渲染按钮文案和样式。
     */
    function renderButton() {
        if (!$favoriteButton) {
            return;
        }

        $favoriteButton.disabled = !currentKeyword || isPending;
        $favoriteButton.classList.toggle('panel__header__favorite--active', isFavorited);

        if (!currentKeyword) {
            $favoriteButton.textContent = '收藏';
            return;
        }

        if (isPending) {
            $favoriteButton.textContent = '处理中...';
            return;
        }

        $favoriteButton.textContent = isFavorited ? '已收藏' : '收藏';
    }

    window.AppPanelFavorite = {
        init: init
    };

})();
