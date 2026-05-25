/**
 * 学习进度页
 */
(function () {
    'use strict';

    var _page = null;
    var DAYS = ['日', '一', '二', '三', '四', '五', '六'];

    function init() {
        _page = document.getElementById('page-progress');
        window.addEventListener('m-page-show', function (e) {
            if (e.detail.pageId === 'page-progress') _load();
        });
    }

    function _load() {
        _page.innerHTML =
            '<div class="m-push-header">' +
                '<button class="m-push-header__back" id="prog-back">' +
                    '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>' +
                '</button>' +
                '<span class="m-push-header__title">学习进度</span>' +
                '<div class="m-push-header__actions">' +
                    '<button class="m-push-header__home" id="prog-home" title="返回主页">' +
                        '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>' +
                    '</button>' +
                '</div>' +
            '</div>' +
            '<div id="prog-content"><div class="m-loading-full"><span class="m-spinner"></span> 加载中...</div></div>';

        document.getElementById('prog-back').addEventListener('click', function () { MRouter.pop(); });
        document.getElementById('prog-home').addEventListener('click', function () { MRouter.popToRoot(); });

        MApi.getProgress().then(function (data) {
            _renderProgress(data);
        }).catch(function (err) {
            document.getElementById('prog-content').innerHTML =
                '<div class="m-list__empty">' + (err.message || '加载失败') + '</div>';
        });
    }

    function _renderProgress(data) {
        var content = document.getElementById('prog-content');
        if (!content) return;

        var totalConcepts = data.total_concepts || 0;
        var totalViews = data.total_views || 0;
        var weekly = data.weekly_activity || [];

        // 统计卡片
        var html = '<div class="m-stats">' +
            '<div class="m-stat-card">' +
                '<div class="m-stat-card__value">' + totalConcepts + '</div>' +
                '<div class="m-stat-card__label">已学概念</div>' +
            '</div>' +
            '<div class="m-stat-card">' +
                '<div class="m-stat-card__value">' + totalViews + '</div>' +
                '<div class="m-stat-card__label">总浏览次数</div>' +
            '</div>' +
        '</div>';

        // 周活跃度
        if (weekly.length > 0) {
            var maxCount = Math.max.apply(null, weekly.map(function (w) { return w.count || 0; })) || 1;
            var barsHtml = weekly.map(function (w) {
                var h = Math.round(((w.count || 0) / maxCount) * 80) + 4;
                var d = new Date(w.date);
                var dayLabel = isNaN(d.getTime()) ? '' : DAYS[d.getDay()];
                return '<div class="m-weekly__bar-col">' +
                    '<div class="m-weekly__bar" style="height:' + h + 'px"></div>' +
                    '<div class="m-weekly__bar-label">' + dayLabel + '</div>' +
                '</div>';
            }).join('');

            html += '<div class="m-weekly"><div class="m-weekly__chart">' +
                '<div class="m-weekly__title">最近 7 天活跃度</div>' +
                '<div class="m-weekly__bars">' + barsHtml + '</div>' +
            '</div></div>';
        }

        // 最近学习
        var recent = data.recent_concepts || [];
        if (recent.length > 0) {
            html += '<div class="m-list m-px-md">';
            html += recent.map(function (r) {
                var kw = typeof r === 'string' ? r : (r.keyword || '');
                return '<div class="m-list-item" data-keyword="' + _esc(kw) + '">' +
                    '<div class="m-list-item__title">' + _esc(kw) + '</div>' +
                '</div>';
            }).join('');
            html += '</div>';
        }

        content.innerHTML = html;

        // 绑定点击
        var items = content.querySelectorAll('.m-list-item');
        for (var i = 0; i < items.length; i++) {
            items[i].addEventListener('click', function () {
                MConceptPanel.open(this.getAttribute('data-keyword'));
            });
        }
    }

    function _esc(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    window.MProgress = { init: init };
})();
