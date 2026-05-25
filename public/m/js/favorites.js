/**
 * 收藏页
 */
(function () {
    'use strict';

    var _page = null;

    function init() {
        _page = document.getElementById('page-favorites');
        window.addEventListener('m-page-show', function (e) {
            if (e.detail.pageId === 'page-favorites') _load();
        });
    }

    function _load() {
        _page.innerHTML = _header('学习收藏') +
            '<div class="m-list" id="fav-list"><div class="m-loading-full"><span class="m-spinner"></span> 加载中...</div></div>';
        _bindBack();

        MApi.getFavorites().then(function (data) {
            var items = (data && data.items) || [];
            _renderList(items);
        }).catch(function (err) {
            document.getElementById('fav-list').innerHTML =
                '<div class="m-list__empty">' + (err.message || '加载失败') + '</div>';
        });
    }

    function _renderList(items) {
        var list = document.getElementById('fav-list');
        if (!list) return;

        if (items.length === 0) {
            list.innerHTML = '<div class="m-list__empty">暂无收藏</div>';
            return;
        }

        list.innerHTML = items.map(function (item, idx) {
            var kw = item.keyword || '';
            var time = item.created_at || '';
            var src = item.source_type || 'home';
            var pathId = item.path_id ? String(item.path_id) : '';
            var itemId = item.item_id ? String(item.item_id) : '';
            var badgeText = src === 'learning_path' ? '学习规划' : '首页';
            var badgeClass = 'm-fav-badge m-fav-badge--' + src;
            return '<div class="m-list-item m-fav-list-item" data-idx="' + idx + '"' +
                ' data-keyword="' + _esc(kw) + '"' +
                ' data-source="' + _esc(src) + '"' +
                ' data-path-id="' + _esc(pathId) + '"' +
                ' data-item-id="' + _esc(itemId) + '">' +
                '<div class="m-fav-list-item__head">' +
                    '<span class="m-list-item__title">' + _esc(kw) + '</span>' +
                    '<span class="' + badgeClass + '">' + badgeText + '</span>' +
                '</div>' +
                (time ? '<div class="m-list-item__meta">' + _esc(time) + '</div>' : '') +
            '</div>';
        }).join('');

        var listItems = list.querySelectorAll('.m-list-item');
        for (var i = 0; i < listItems.length; i++) {
            listItems[i].addEventListener('click', function () {
                var src = this.getAttribute('data-source') || 'home';
                var kw = this.getAttribute('data-keyword');
                if (src === 'learning_path' && MConceptPanel.openLearning) {
                    var pid = parseInt(this.getAttribute('data-path-id'), 10);
                    var iid = parseInt(this.getAttribute('data-item-id'), 10);
                    if (pid && iid) {
                        MConceptPanel.openLearning(pid, iid);
                        return;
                    }
                }
                MConceptPanel.open(kw);
            });
        }
    }

    function _header(title) {
        return '<div class="m-push-header">' +
            '<button class="m-push-header__back" id="fav-back">' +
                '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>' +
            '</button>' +
            '<span class="m-push-header__title">' + title + '</span>' +
            '<div class="m-push-header__actions">' +
                '<button class="m-push-header__home" id="fav-home" title="返回主页">' +
                    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>' +
                '</button>' +
            '</div>' +
        '</div>';
    }

    function _bindBack() {
        var btn = document.getElementById('fav-back');
        if (btn) btn.addEventListener('click', function () { MRouter.pop(); });
        var home = document.getElementById('fav-home');
        if (home) home.addEventListener('click', function () { MRouter.popToRoot(); });
    }

    function _esc(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    window.MFavorites = { init: init };
})();
