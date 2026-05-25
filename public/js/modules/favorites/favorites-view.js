/**
 * @module FavoritesView
 * @description 收藏夹抽屉视图。负责收藏列表渲染、打开关闭和列表点击事件。
 *              抽屉DOM由模块自身创建并挂载到body，通过UserMenu或外部toggle调用。
 * @author Marx-Nexus Team
 * @version 2.0.0
 * @dependencies event-bus.js, api-client.js
 *
 * @example
 * AppFavoritesView.init();   // 页面加载时调用
 * AppFavoritesView.toggle(); // 切换抽屉开关
 */
(function () {
    'use strict';

    /** @type {HTMLElement|null} 收藏抽屉容器（动态创建） */
    var $drawerElement = null;

    /** @type {HTMLElement|null} 收藏列表容器 */
    var $listElement = null;

    /** @type {boolean} 收藏抽屉是否可见 */
    var isDrawerVisible = false;

    /** @type {number} 时间戳防抖：忽略菜单点击后的瞬时 document click */
    var lastOpenTimestamp = 0;

    /** @type {string|null} 当前高亮概念关键字 */
    var activeKeyword = null;

    /** @type {Array<Object>} 最近一次渲染的收藏项 */
    var renderedItems = [];

    /**
     * 初始化收藏视图。创建抽屉DOM并绑定事件。
     */
    function init() {
        // 如果页面中已有静态抽屉DOM则复用，否则动态创建
        $drawerElement = document.getElementById('favorites-drawer');
        if (!$drawerElement) {
            createDrawerDOM();
        } else {
            $listElement = document.getElementById('favorites-list');
        }

        bindEvents();
        renderFavorites([]);

        AppEventBus.subscribe('FAVORITES_UPDATED', handleFavoritesUpdated);
        AppEventBus.subscribe('CONCEPT_VIEWED', handleConceptViewed);
    }

    /**
     * 动态创建抽屉DOM并挂载到body
     */
    function createDrawerDOM() {
        $drawerElement = document.createElement('aside');
        $drawerElement.id = 'favorites-drawer';
        $drawerElement.className = 'favorites-drawer';
        $drawerElement.setAttribute('aria-hidden', 'true');
        $drawerElement.innerHTML =
            '<div class="favorites-drawer__header">' +
                '<div>' +
                    '<div class="favorites-drawer__title">我的收藏</div>' +
                    '<div class="favorites-drawer__subtitle">你收藏的概念都会在这里</div>' +
                '</div>' +
                '<button id="favorites-close-btn" class="favorites-drawer__close" type="button" aria-label="关闭收藏抽屉">&times;</button>' +
            '</div>' +
            '<div id="favorites-list" class="favorites-drawer__list"></div>';

        document.body.appendChild($drawerElement);
        $listElement = document.getElementById('favorites-list');
    }

    /**
     * 绑定交互事件。
     */
    function bindEvents() {
        var $closeButton = document.getElementById('favorites-close-btn');
        if ($closeButton) {
            // 用户主动点击 × 按钮 → 清除来源记录
            $closeButton.addEventListener('click', function () {
                if (window.App && typeof App.clearActiveDrawer === 'function') {
                    App.clearActiveDrawer();
                }
                closeDrawer();
            });
        }

        // 点击抽屉外部区域时关闭（不清除记录，可能是被概念面板覆盖）
        document.addEventListener('click', handleDocumentClick);
    }

    /**
     * 根据收藏状态事件刷新视图。
     *
     * @param {Object} data - 收藏列表事件数据
     */
    function handleFavoritesUpdated(data) {
        var items = data && Array.isArray(data.items) ? data.items : [];
        renderFavorites(items);
    }

    /**
     * 根据当前打开的概念刷新高亮项。
     *
     * @param {Object} data - 概念事件数据
     */
    function handleConceptViewed(data) {
        activeKeyword = data && data.keyword ? data.keyword : null;
        renderFavorites(renderedItems);
    }

    /**
     * 处理点击页面其他区域时关闭抽屉。
     *
     * @param {MouseEvent} event - 页面点击事件
     */
    function handleDocumentClick(event) {
        if (!isDrawerVisible || !$drawerElement) {
            return;
        }

        // 防抖：菜单点击后 300ms 内的 document click 忽略
        if (Date.now() - lastOpenTimestamp < 300) {
            return;
        }

        if ($drawerElement.contains(event.target)) {
            return;
        }

        closeDrawer();
    }

    /**
     * 打开或关闭收藏抽屉。
     */
    function toggleDrawer() {
        if (isDrawerVisible) {
            closeDrawer();
            return;
        }

        openDrawer();
    }

    /**
     * 打开收藏抽屉。
     */
    function openDrawer() {
        if (!$drawerElement) {
            return;
        }

        // 记录打开时间戳用于防抖
        lastOpenTimestamp = Date.now();

        isDrawerVisible = true;
        $drawerElement.classList.add('favorites-drawer--visible');
        $drawerElement.setAttribute('aria-hidden', 'false');

        // 记录来源抽屉，便于概念面板关闭后返回
        if (window.App && typeof App.recordActiveDrawer === 'function') {
            App.recordActiveDrawer('favorites');
        }
    }

    /**
     * 关闭收藏抽屉。
     * 注意：不在此处清除 activeDrawer 记录，
     * 因为关闭可能是被概念面板覆盖触发的（需保留记录以便返回）。
     */
    function closeDrawer() {
        if (!$drawerElement) {
            return;
        }

        isDrawerVisible = false;
        $drawerElement.classList.remove('favorites-drawer--visible');
        $drawerElement.setAttribute('aria-hidden', 'true');
    }

    /**
     * 收藏项和概念面板同时开启时，同步抽屉可见性。
     */
    function syncDrawerPosition() {
        if (isDrawerVisible && $drawerElement) {
            $drawerElement.classList.add('favorites-drawer--visible');
        }
    }

    /**
     * 渲染收藏列表。
     *
     * @param {Array<Object>} items - 收藏项数组
     */
    function renderFavorites(items) {
        if (!$listElement) {
            return;
        }

        renderedItems = items.slice();
        $listElement.innerHTML = '';

        if (renderedItems.length === 0) {
            $listElement.appendChild(createEmptyState());
            return;
        }

        renderedItems.forEach(function (item) {
            $listElement.appendChild(createFavoriteItem(item));
        });
    }

    /**
     * 创建空状态节点。
     *
     * @returns {HTMLElement} 空状态元素
     */
    function createEmptyState() {
        var emptyElement = document.createElement('div');
        emptyElement.className = 'favorites-drawer__empty';
        emptyElement.textContent = '还没有收藏概念。打开任意概念面板后，点击“收藏”即可留下你的个人探索路径。';
        return emptyElement;
    }

    /**
     * 创建单个收藏项按钮。
     *
     * @param {Object} item - 收藏项数据
     * @returns {HTMLButtonElement} 收藏项按钮
     */
    function createFavoriteItem(item) {
        var buttonElement = document.createElement('button');
        buttonElement.type = 'button';
        buttonElement.className = 'favorites-drawer__item';
        var sourceType = item.source_type || 'home';
        if (sourceType === 'learning_path') {
            buttonElement.classList.add('favorites-drawer__item--learning');
        }
        // 高亮匹配同 keyword + 同来源（避免不同源同名误高亮）
        if (item.keyword === activeKeyword && sourceType === 'home') {
            buttonElement.classList.add('favorites-drawer__item--active');
        }

        // keyword 行：concept name + 来源徽章
        var headRow = document.createElement('div');
        headRow.className = 'favorites-drawer__item__head';

        var keywordElement = document.createElement('div');
        keywordElement.className = 'favorites-drawer__item__keyword';
        keywordElement.textContent = item.keyword;
        headRow.appendChild(keywordElement);

        var badge = document.createElement('span');
        badge.className = 'favorites-drawer__item__badge favorites-drawer__item__badge--' + sourceType;
        badge.textContent = sourceType === 'learning_path' ? '学习规划' : '首页';
        headRow.appendChild(badge);

        buttonElement.appendChild(headRow);

        var summaryElement = document.createElement('div');
        summaryElement.className = 'favorites-drawer__item__summary';
        summaryElement.textContent = item.base_explanation || '暂无概念摘要';
        buttonElement.appendChild(summaryElement);

        var metaElement = document.createElement('div');
        metaElement.className = 'favorites-drawer__item__meta';
        metaElement.textContent = item.created_at ? ('收藏于 ' + item.created_at) : '已加入个人收藏';
        buttonElement.appendChild(metaElement);

        buttonElement.addEventListener('click', function () {
            closeDrawer();
            AppEventBus.publish('FAVORITE_ITEM_SELECTED', {
                keyword: item.keyword,
                source_type: sourceType,
                path_id: item.path_id || null,
                item_id: item.item_id || null
            });
        });

        return buttonElement;
    }

    window.AppFavoritesView = {
        init: init,
        toggle: toggleDrawer,
        open: openDrawer,
        close: closeDrawer
    };

})();
