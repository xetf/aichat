/**
 * @module ProgressView
 * @description 学习进度视图。展示用户的学习统计：已学概念数、浏览次数、最近学习、周活跃度。
 *              挂载为右侧抽屉面板，风格与历史/收藏一致。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies api-client.js, event-bus.js
 */
(function () {
    'use strict';

    /** @type {HTMLElement|null} 抽屉DOM */
    var _drawer = null;

    /** @type {HTMLElement|null} 内容容器 */
    var _contentEl = null;

    /** @type {boolean} 抽屉是否打开 */
    var _isOpen = false;

    /**
     * 初始化进度视图
     */
    function init() {
        if (document.getElementById('progress-drawer')) {
            _drawer = document.getElementById('progress-drawer');
            _contentEl = document.getElementById('progress-content');
            bindEvents();
            return;
        }
        createDrawerDOM();
        bindEvents();
    }

    /**
     * 打开进度抽屉并加载数据
     */
    function open() {
        if (!_drawer) return;
        _isOpen = true;
        _drawer.classList.add('progress-drawer--visible');
        _drawer.setAttribute('aria-hidden', 'false');
        loadProgress();

        // 记录来源抽屉，便于概念面板关闭后返回
        if (window.App && typeof App.recordActiveDrawer === 'function') {
            App.recordActiveDrawer('progress');
        }
    }

    /**
     * 关闭进度抽屉。
     * 注意：不在此处清除 activeDrawer 记录，
     * 因为关闭可能是被概念面板覆盖触发的（需保留记录以便返回）。
     */
    function close() {
        if (!_drawer) return;
        if (_drawer.contains(document.activeElement) &&
            typeof document.activeElement.blur === 'function') {
            document.activeElement.blur();
        }
        _isOpen = false;
        _drawer.classList.remove('progress-drawer--visible');
        _drawer.setAttribute('aria-hidden', 'true');
    }

    /**
     * 切换开关状态
     */
    function toggle() {
        if (_isOpen) close(); else open();
    }

    // ---- 内部方法 ----

    function createDrawerDOM() {
        _drawer = document.createElement('aside');
        _drawer.id = 'progress-drawer';
        _drawer.className = 'progress-drawer';
        _drawer.setAttribute('aria-hidden', 'true');
        _drawer.innerHTML =
            '<div class="progress-drawer__header">' +
                '<div>' +
                    '<div class="progress-drawer__title">学习进度</div>' +
                    '<div class="progress-drawer__subtitle">你的探索足迹</div>' +
                '</div>' +
                '<div class="progress-drawer__actions">' +
                    '<button id="progress-close-btn" class="progress-drawer__close" type="button" aria-label="关闭">&times;</button>' +
                '</div>' +
            '</div>' +
            '<div id="progress-content" class="progress-drawer__body"></div>';

        document.body.appendChild(_drawer);
        _contentEl = document.getElementById('progress-content');
    }

    function bindEvents() {
        var closeBtn = document.getElementById('progress-close-btn');
        // 用户主动点 × → 先清除来源记录
        if (closeBtn) closeBtn.addEventListener('click', function () {
            if (window.App && typeof App.clearActiveDrawer === 'function') {
                App.clearActiveDrawer();
            }
            close();
        });

        // 点击外部关闭
        document.addEventListener('click', function (e) {
            if (_isOpen && _drawer && !_drawer.contains(e.target)) {
                var trigger = e.target.closest('[data-action="progress"]');
                if (!trigger) close();
            }
        });
    }

    /**
     * 加载进度数据并渲染
     */
    function loadProgress() {
        if (!_contentEl) return;

        _contentEl.innerHTML = '<div class="progress-drawer__loading">加载中...</div>';

        if (!window.AppAPI || typeof AppAPI.getProgress !== 'function') {
            renderError('进度功能暂不可用');
            return;
        }

        AppAPI.getProgress().then(function (data) {
            if (!data) { renderEmpty(); return; }
            render(data);
        }).catch(function () {
            renderError('加载失败，请稍后重试');
        });
    }

    /**
     * 渲染完整进度面板
     *
     * @param {Object} data - API 返回的进度数据
     */
    function render(data) {
        if (!_contentEl) return;

        var totalConcepts = data.total_concepts || 0;
        var totalViews = data.total_views || 0;
        var recentConcepts = data.recent_concepts || [];
        var weeklyActivity = data.weekly_activity || [];

        // 统计卡片
        var statsHtml =
            '<div class="progress-stats">' +
                '<div class="progress-stat__card">' +
                    '<div class="progress-stat__number">' + totalConcepts + '</div>' +
                    '<div class="progress-stat__label">已学概念</div>' +
                '</div>' +
                '<div class="progress-stat__card">' +
                    '<div class="progress-stat__number">' + totalViews + '</div>' +
                    '<div class="progress-stat__label">总浏览次数</div>' +
                '</div>' +
            '</div>';

        // 周活跃度柱状图
        var weeklyHtml = buildWeeklyChart(weeklyActivity);

        // 最近学习的概念列表
        var recentHtml = '';
        if (recentConcepts.length > 0) {
            recentHtml = '<div class="progress-section"><div class="progress-section__title">最近学习</div><ul class="progress-recent-list">';
            for (var i = 0; i < recentConcepts.length; i++) {
                var item = recentConcepts[i];
                var timeText = formatTime(item.last_viewed_at || item.viewed_at);
                recentHtml +=
                    '<li class="progress-recent-item" data-keyword="' + escapeHtml(item.keyword) + '">' +
                        '<span class="progress-recent-item__keyword">' + escapeHtml(item.keyword) + '</span>' +
                        '<span class="progress-recent-item__time">' + timeText + '</span>' +
                    '</li>';
            }
            recentHtml += '</ul></div>';
        } else {
            recentHtml = '<div class="progress-section"><div class="progress-section__title">最近学习</div><div class="progress-empty">还没有学习记录，开始探索吧</div></div>';
        }

        _contentEl.innerHTML = statsHtml + weeklyHtml + recentHtml;

        // 绑定最近概念点击事件
        bindRecentClickEvents();
    }

    /**
     * 构建周活跃度 HTML（简易柱状图）
     */
    function buildWeeklyChart(weeklyActivity) {
        // 获取最近7天的日期标签
        var days = [];
        var dayNames = ['日', '一', '二', '三', '四', '五', '六'];
        for (var d = 6; d >= 0; d--) {
            var date = new Date();
            date.setDate(date.getDate() - d);
            var dateStr = date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
            days.push({ date: dateStr, label: '周' + dayNames[date.getDay()] });
        }

        // 构建数据映射
        var activityMap = {};
        for (var j = 0; j < weeklyActivity.length; j++) {
            activityMap[weeklyActivity[j].date] = parseInt(weeklyActivity[j].count, 10) || 0;
        }

        // 找最大值用于计算高度比例
        var maxCount = 1;
        for (var k = 0; k < days.length; k++) {
            var c = activityMap[days[k].date] || 0;
            if (c > maxCount) maxCount = c;
        }

        var barsHtml = '';
        for (var m = 0; m < days.length; m++) {
            var count = activityMap[days[m].date] || 0;
            var heightPct = Math.max(count / maxCount * 100, count > 0 ? 8 : 4);
            barsHtml +=
                '<div class="progress-bar-col">' +
                    '<div class="progress-bar-wrapper"><div class="progress-bar" style="height:' + heightPct + '%"></div></div>' +
                    '<span class="progress-bar-label">' + days[m].label + '</span>' +
                '</div>';
        }

        return '<div class="progress-section"><div class="progress-section__title">近7天活跃度</div><div class="progress-chart">' + barsHtml + '</div></div>';
    }

    /**
     * 渲染空状态
     */
    function renderEmpty() {
        if (!_contentEl) return;
        _contentEl.innerHTML =
            '<div class="progress-empty-state">' +
                '<div class="progress-empty-icon">&#128214;</div>' +
                '<div>还没有学习记录</div>' +
                '<div class="progress-empty-hint">点击星空节点或搜索概念开始探索</div>' +
            '</div>';
    }

    /**
     * 渲染错误状态
     */
    function renderError(message) {
        if (!_contentEl) return;
        _contentEl.innerHTML = '<div class="progress-empty-state"><div>' + escapeHtml(message || '加载失败') + '</div></div>';
    }

    /**
     * 绑定最近概念点击事件
     */
    function bindRecentClickEvents() {
        if (!_contentEl) return;
        var items = _contentEl.querySelectorAll('.progress-recent-item');
        items.forEach(function (item) {
            item.addEventListener('click', function () {
                var keyword = this.getAttribute('data-keyword');
                if (keyword) {
                    close();
                    AppEventBus.publish('CONSOLE_SEARCH', { keyword: keyword });
                }
            });
        });
    }

    // ---- 工具函数 ----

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
        } catch (e) { return isoString; }
    }

    function pad(n) { return n < 10 ? '0' + n : '' + n; }

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.textContent = str || '';
        return div.innerHTML;
    }

    window.ProgressView = {
        init: init,
        open: open,
        close: close,
        toggle: toggle
    };

})();
