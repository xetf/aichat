/**
 * @module HistoryView
 * @description 浏览历史抽屉 UI。展示最近浏览的概念列表，支持点击进入、删除单条、清空全部。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies api-client.js, event-bus.js
 */
(function () {
    'use strict';

    /** @type {HTMLElement|null} 抽屉DOM */
    var _drawer = null;

    /** @type {HTMLElement|null} 列表容器DOM */
    var _listEl = null;

    /** @type {HTMLElement|null} 标题DOM */
    var _titleEl = null;

    /** @type {boolean} 抽屉是否打开 */
    var _isOpen = false;

    /** @type {Array<Object>} 当前历史记录缓存 */
    var _records = [];

    /**
     * 初始化历史视图
     * 创建抽屉 DOM 并绑定事件
     */
    function init() {
        // 如果已存在则不再创建（防止重复初始化）
        if (document.getElementById('history-drawer')) {
            _drawer = document.getElementById('history-drawer');
            _listEl = document.getElementById('history-list');
            _titleEl = document.getElementById('history-title');
            bindDrawerEvents();
            return;
        }

        createDrawerDOM();
        bindDrawerEvents();
    }

    /**
     * 打开历史抽屉并加载数据
     */
    function open() {
        if (!_drawer) return;
        _isOpen = true;
        _drawer.classList.add('history-drawer--visible');
        loadHistory();

        // 记录来源抽屉，便于概念面板关闭后返回
        if (window.App && typeof App.recordActiveDrawer === 'function') {
            App.recordActiveDrawer('history');
        }
    }

    /**
     * 关闭历史抽屉。
     * 注意：不在此处清除 activeDrawer 记录，
     * 因为关闭可能是被概念面板覆盖触发的（需保留记录以便返回）。
     */
    function close() {
        if (!_drawer) return;
        _isOpen = false;
        _drawer.classList.remove('history-drawer--visible');
    }

    /**
     * 切换抽屉开关状态
     */
    function toggle() {
        if (_isOpen) {
            close();
        } else {
            open();
        }
    }

    // ---- 内部方法 ----

    function createDrawerDOM() {
        _drawer = document.createElement('aside');
        _drawer.id = 'history-drawer';
        _drawer.className = 'history-drawer';
        _drawer.setAttribute('aria-hidden', 'true');
        _drawer.innerHTML =
            '<div class="history-drawer__header">' +
                '<div>' +
                    '<div id="history-title" class="history-drawer__title">最近浏览</div>' +
                    '<div class="history-drawer__subtitle">点击概念可重新进入</div>' +
                '</div>' +
                '<div class="history-drawer__actions">' +
                    '<button id="history-clear-btn" class="history-drawer__clear-btn" type="button" title="清空历史">清空</button>' +
                    '<button id="history-close-btn" class="history-drawer__close" type="button" aria-label="关闭历史抽屉">&times;</button>' +
                '</div>' +
            '</div>' +
            '<div id="history-list" class="history-drawer__list"></div>';

        document.body.appendChild(_drawer);
        _listEl = document.getElementById('history-list');
        _titleEl = document.getElementById('history-title');
    }

    function bindDrawerEvents() {
        // 关闭按钮（用户主动关闭 → 清除来源记录）
        var closeBtn = document.getElementById('history-close-btn');
        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                if (window.App && typeof App.clearActiveDrawer === 'function') {
                    App.clearActiveDrawer();
                }
                close();
            });
        }

        // 清空按钮
        var clearBtn = document.getElementById('history-clear-btn');
        if (clearBtn) {
            clearBtn.addEventListener('click', handleClear);
        }

        // 点击外部关闭
        document.addEventListener('click', function (e) {
            if (_isOpen && _drawer && !_drawer.contains(e.target)) {
                // 如果点击的是触发打开历史的按钮，不关闭（由 toggle 处理）
                var trigger = e.target.closest('[data-action="history"]');
                if (!trigger) {
                    close();
                }
            }
        });
    }

    function loadHistory() {
        if (!_listEl) return;

        _listEl.innerHTML = '<div class="history-drawer__loading">加载中...</div>';

        if (!window.AppAPI || typeof AppAPI.getHistory !== 'function') {
            renderEmpty('历史功能暂不可用');
            return;
        }

        AppAPI.getHistory({ limit: 30, unique: true })
            .then(function (res) {
                // api-client.js 已解包 data 层，res 直接是后端返回的数据对象
                var records = res && res.records ? res.records : (Array.isArray(res) ? res : []);
                if (records.length > 0) {
                    _records = records;
                    renderList(_records);
                } else {
                    renderEmpty('暂无浏览记录');
                }
            })
            .catch(function () {
                renderEmpty('加载失败，请稍后重试');
            });
    }

    function renderList(records) {
        if (!_listEl) return;

        if (!records || records.length === 0) {
            renderEmpty('暂无浏览记录');
            return;
        }

        _listEl.innerHTML = '';

        for (var i = 0; i < records.length; i++) {
            var record = records[i];
            var item = createHistoryItem(record, i);
            _listEl.appendChild(item);
        }
    }

    function createHistoryItem(record, index) {
        var el = document.createElement('div');
        el.className = 'history-drawer__item';
        el.setAttribute('data-index', index);

        // 来源标签映射
        var sourceLabels = {
            node: '星空',
            branch: '分支',
            search: '搜索',
            favorite: '收藏',
            history: '历史'
        };
        var sourceLabel = sourceLabels[record.source] || record.source || '浏览';

        // 格式化时间
        var timeText = formatTime(record.viewed_at || record.last_viewed_at);

        el.innerHTML =
            '<div class="history-drawer__item__main">' +
                '<span class="history-drawer__item__keyword">' + escapeHtml(record.keyword) + '</span>' +
                '<span class="history-drawer__item__source">' + escapeHtml(sourceLabel) + '</span>' +
            '</div>' +
            '<div class="history-drawer__item__meta">' +
                '<span>' + timeText + '</span>' +
            '</div>';

        // 点击进入概念
        el.addEventListener('click', function (e) {
            // 如果点击的是删除按钮，不触发进入
            if (e.target.closest('.history-drawer__item__delete')) return;

            close();
            AppEventBus.publish('CONSOLE_SEARCH', { keyword: record.keyword });
        });

        return el;
    }

    function renderEmpty(message) {
        if (!_listEl) return;
        _listEl.innerHTML =
            '<div class="history-drawer__empty">' +
                '<div>' + escapeHtml(message || '暂无浏览记录') + '</div>' +
                '<div class="history-drawer__empty__hint">探索概念后将自动记录</div>' +
            '</div>';
    }

    function handleClear() {
        if (!confirm('确定要清空全部浏览历史吗？')) return;

        if (!window.AppAPI || typeof AppAPI.clearHistory !== 'function') return;

        AppAPI.clearHistory()
            .then(function (res) {
                // api-client.js 已解包 data 层，只要没抛异常即视为成功
                _records = [];
                renderEmpty('浏览历史已清空');
            })
            .catch(function () {
                alert('清空失败，请稍后重试');
            });
    }

    function formatTime(isoString) {
        if (!isoString) return '';
        try {
            // 后端已统一使用上海时区 (Asia/Shanghai)，时间字符串为本地时间
            var date = new Date(isoString.replace(' ', 'T'));
            if (isNaN(date.getTime())) return isoString;

            var now = new Date();
            var diff = now - date;

            if (diff < 60000) return '刚刚';
            if (diff < 3600000) return Math.floor(diff / 60000) + '分钟前';
            if (diff < 86400000) return Math.floor(diff / 3600000) + '小时前';
            if (diff < 604800000) return Math.floor(diff / 86400000) + '天前';

            return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
        } catch (e) {
            return isoString;
        }
    }

    function pad(n) {
        return n < 10 ? '0' + n : n;
    }

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str || '';
        return div.innerHTML;
    }

    window.HistoryView = {
        init: init,
        open: open,
        close: close,
        toggle: toggle
    };
})();
