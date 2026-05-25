/**
 * @module FavoritesController
 * @description 收藏功能控制器。负责前端收藏状态管理和收藏 API 编排。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies event-bus.js, api-client.js
 *
 * @example
 * AppFavoritesController.init();
 */
(function () {
    'use strict';

    /** @type {Array<Object>} 当前收藏项列表 */
    var favoriteItems = [];

    /** @type {Object<string, boolean>} 收藏关键字快速索引 */
    var favoriteKeywordMap = {};

    /** @type {string|null} 当前面板正在查看的概念关键字 */
    var currentKeyword = null;

    /** @type {boolean} 是否存在未完成的收藏请求 */
    var isSyncing = false;

    /**
     * 初始化收藏控制器。
     */
    function init() {
        AppEventBus.subscribe('CONCEPT_VIEWED', handleConceptViewed);
        AppEventBus.subscribe('FAVORITE_TOGGLE_REQUESTED', handleFavoriteToggleRequested);
        AppEventBus.subscribe('FAVORITE_ITEM_SELECTED', handleFavoriteSelected);

        loadFavorites();
    }

    /**
     * 加载当前匿名身份下的全部收藏。
     */
    function loadFavorites() {
        AppAPI.getFavorites().then(function (responseData) {
            var items = responseData && Array.isArray(responseData.items) ? responseData.items : [];
            setFavoriteItems(items);
            publishFavoriteState();
        }).catch(function (error) {
            console.warn('[FavoritesController] 收藏列表加载失败:', error.message || error);
        });
    }

    /**
     * 更新当前概念上下文。
     *
     * @param {Object} data - 概念事件数据
     */
    function handleConceptViewed(data) {
        if (!data || !data.keyword) {
            return;
        }

        currentKeyword = data.keyword;
        publishCurrentFavoriteStatus();
    }

    /**
     * 处理面板收藏按钮的切换请求。
     *
     * @param {Object} data - 收藏切换事件数据
     */
    function handleFavoriteToggleRequested(data) {
        if (!data || !data.keyword || isSyncing) {
            return;
        }

        var keyword = data.keyword;
        isSyncing = true;

        if (hasFavorite(keyword)) {
            removeFavorite(keyword);
            return;
        }

        addFavorite(keyword);
    }

    /**
     * 处理收藏项点击，复用现有概念搜索链路。
     *
     * @param {Object} data - 收藏项点击事件数据
     */
    function handleFavoriteSelected(data) {
        if (!data || !data.keyword) {
            return;
        }

        AppEventBus.publish('CONSOLE_SEARCH', {
            keyword: data.keyword
        });
    }

    /**
     * 添加收藏。
     *
     * @param {string} keyword - 概念关键字
     */
    function addFavorite(keyword) {
        AppAPI.addFavorite(keyword, { source_type: 'home' }).then(function (responseData) {
            if (responseData && responseData.item) {
                upsertFavoriteItem(responseData.item);
            }

            isSyncing = false;
            publishFavoriteState();
        }).catch(function (error) {
            handleSyncFailure(keyword, error);
        });
    }

    /**
     * 移除收藏。
     *
     * @param {string} keyword - 概念关键字
     */
    function removeFavorite(keyword) {
        AppAPI.removeFavorite(keyword, { source_type: 'home' }).then(function () {
            // 仅移除 home 源记录，保留其他来源（如 learning_path）
            favoriteItems = favoriteItems.filter(function (item) {
                if (item.keyword !== keyword) return true;
                return (item.source_type || 'home') !== 'home';
            });
            rebuildFavoriteKeywordMap();

            isSyncing = false;
            publishFavoriteState();
        }).catch(function (error) {
            handleSyncFailure(keyword, error);
        });
    }

    /**
     * 在本地状态中新增或更新收藏项。
     *
     * @param {Object} item - 收藏项数据
     */
    function upsertFavoriteItem(item) {
        favoriteItems = favoriteItems.filter(function (existingItem) {
            return existingItem.keyword !== item.keyword;
        });
        favoriteItems.unshift(item);
        rebuildFavoriteKeywordMap();
    }

    /**
     * 用完整列表覆盖当前收藏状态。
     *
     * @param {Array<Object>} items - 收藏项数组
     */
    function setFavoriteItems(items) {
        favoriteItems = items.slice();
        rebuildFavoriteKeywordMap();
    }

    /**
     * 重建收藏关键字索引。
     */
    function rebuildFavoriteKeywordMap() {
        favoriteKeywordMap = {};
        favoriteItems.forEach(function (item) {
            // 仅索引 home 来源：桌面面板收藏按钮只针对首页/深度解析场景
            var src = item.source_type || 'home';
            if (src === 'home') {
                favoriteKeywordMap[item.keyword] = true;
            }
        });
    }

    /**
     * 判断关键字是否已被收藏。
     *
     * @param {string} keyword - 概念关键字
     * @returns {boolean} 是否已收藏
     */
    function hasFavorite(keyword) {
        return !!favoriteKeywordMap[keyword];
    }

    /**
     * 发布收藏列表和当前概念收藏状态。
     */
    function publishFavoriteState() {
        AppEventBus.publish('FAVORITES_UPDATED', {
            items: favoriteItems.slice(),
            count: favoriteItems.length
        });

        publishCurrentFavoriteStatus();
    }

    /**
     * 发布当前概念的收藏状态。
     */
    function publishCurrentFavoriteStatus() {
        if (!currentKeyword) {
            return;
        }

        AppEventBus.publish('CURRENT_FAVORITE_STATUS_CHANGED', {
            keyword: currentKeyword,
            isFavorited: hasFavorite(currentKeyword)
        });
    }

    /**
     * 处理收藏同步失败。
     *
     * @param {string} keyword - 操作失败的关键字
     * @param {Object} error - 错误对象
     */
    function handleSyncFailure(keyword, error) {
        isSyncing = false;
        publishCurrentFavoriteStatus();

        AppEventBus.publish('FAVORITES_SYNC_FAILED', {
            keyword: keyword,
            message: error && error.message ? error.message : '收藏同步失败'
        });

        console.warn('[FavoritesController] 收藏同步失败:', error && error.message ? error.message : error);
    }

    window.AppFavoritesController = {
        init: init
    };

})();
