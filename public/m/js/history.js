/**
 * 历史页
 *
 * 交互：
 * - 普通模式：点击进入概念面板。
 * - 长按任意项 ≥ 500ms → 进入"删除模式"：所有项轻抖动 + 右上角小叉号；header 变为"完成"按钮。
 * - 删除模式下点击任意项 → DELETE /api/history.php?keyword=xxx 抹除（同时清 user_history + user_progress），DOM 移除。
 * - 点"完成"或全部删完 → 退出删除模式。
 */
(function () {
    'use strict';

    var _page = null;
    var _isRemoving = false; // 是否处于删除模式

    function init() {
        _page = document.getElementById('page-history');
        window.addEventListener('m-page-show', function (e) {
            if (e.detail.pageId === 'page-history') _load();
        });
    }

    function _load() {
        _isRemoving = false;
        _page.innerHTML =
            '<div class="m-push-header">' +
                '<button class="m-push-header__back" id="hist-back">' +
                    '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>' +
                '</button>' +
                '<span class="m-push-header__title">学习历史</span>' +
                '<div class="m-push-header__actions" id="hist-actions"></div>' +
            '</div>' +
            '<div class="m-list" id="hist-list"><div class="m-loading-full"><span class="m-spinner"></span> 加载中...</div></div>';

        document.getElementById('hist-back').addEventListener('click', function () { MRouter.pop(); });
        _renderHeaderActions();

        MApi.getHistory(30, true).then(function (data) {
            var records = (data && data.records) || [];
            _renderList(records);
        }).catch(function (err) {
            document.getElementById('hist-list').innerHTML =
                '<div class="m-list__empty">' + (err.message || '加载失败') + '</div>';
        });
    }

    /** 根据当前模式渲染顶部右侧动作区。 */
    function _renderHeaderActions() {
        var actions = document.getElementById('hist-actions');
        if (!actions) return;
        if (_isRemoving) {
            actions.innerHTML =
                '<button class="m-clear-btn m-clear-btn--done" id="hist-done">完成</button>';
            document.getElementById('hist-done').addEventListener('click', _exitRemoveMode);
        } else {
            actions.innerHTML =
                '<button class="m-clear-btn" id="hist-clear">清空</button>' +
                '<button class="m-push-header__home" id="hist-home" title="返回主页">' +
                    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>' +
                '</button>';
            document.getElementById('hist-home').addEventListener('click', function () { MRouter.popToRoot(); });
            document.getElementById('hist-clear').addEventListener('click', function () {
                MDialog.confirm('清空历史', '确定要清空所有浏览历史吗？', function () {
                    MApi.clearHistory().then(function () {
                        _load();
                        MToast.show('历史已清空');
                    }).catch(function (err) {
                        MToast.show(err.message || '清空失败', 'error');
                    });
                });
            });
        }
    }

    function _enterRemoveMode() {
        if (_isRemoving) return;
        _isRemoving = true;
        var list = document.getElementById('hist-list');
        if (list) list.classList.add('m-list--removing');
        _renderHeaderActions();
        if (window.navigator && navigator.vibrate) {
            try { navigator.vibrate(20); } catch (_) {}
        }
    }

    function _exitRemoveMode() {
        if (!_isRemoving) return;
        _isRemoving = false;
        var list = document.getElementById('hist-list');
        if (list) list.classList.remove('m-list--removing');
        _renderHeaderActions();
    }

    function _renderList(records) {
        var list = document.getElementById('hist-list');
        if (!list) return;

        if (records.length === 0) {
            list.innerHTML = '<div class="m-list__empty">暂无浏览记录</div>';
            return;
        }

        list.innerHTML = records.map(function (r) {
            return '<div class="m-list-item" data-keyword="' + _esc(r.keyword) + '">' +
                '<div class="m-list-item__title">' + _esc(r.keyword) + '</div>' +
                '<div class="m-list-item__meta">' +
                    (r.source ? _esc(r.source) + ' · ' : '') +
                    _esc(r.created_at || r.last_viewed_at || '') +
                '</div>' +
                '<span class="m-list-item__remove" aria-hidden="true">\u2715</span>' +
            '</div>';
        }).join('');

        var items = list.querySelectorAll('.m-list-item');
        for (var i = 0; i < items.length; i++) {
            _bindItem(items[i]);
        }
    }

    /**
     * 给单个 item 绑定：长按触发删除模式 + 点击根据模式分流（打开 / 删除）。
     */
    function _bindItem(item) {
        var pressTimer = null;
        var startX = 0, startY = 0;
        var moved = false;
        var triggered = false; // 长按是否已触发，用于阻止 long-press 后立即冒泡的 click
        var MOVE_THRESHOLD = 10;
        var LONG_PRESS_MS = 500;

        function clearTimer() {
            if (pressTimer) {
                clearTimeout(pressTimer);
                pressTimer = null;
            }
        }

        function pressStart(e) {
            if (_isRemoving) return; // 删除模式下不再启动长按
            triggered = false;
            moved = false;
            var p = e.touches ? e.touches[0] : e;
            startX = p.clientX; startY = p.clientY;
            clearTimer();
            pressTimer = setTimeout(function () {
                if (!moved) {
                    triggered = true;
                    _enterRemoveMode();
                }
            }, LONG_PRESS_MS);
        }

        function pressMove(e) {
            if (!pressTimer) return;
            var p = e.touches ? e.touches[0] : e;
            if (Math.abs(p.clientX - startX) > MOVE_THRESHOLD ||
                Math.abs(p.clientY - startY) > MOVE_THRESHOLD) {
                moved = true;
                clearTimer();
            }
        }

        function pressEnd() {
            clearTimer();
        }

        item.addEventListener('touchstart', pressStart, { passive: true });
        item.addEventListener('touchmove', pressMove, { passive: true });
        item.addEventListener('touchend', pressEnd);
        item.addEventListener('touchcancel', pressEnd);
        item.addEventListener('mousedown', pressStart);
        item.addEventListener('mousemove', pressMove);
        item.addEventListener('mouseup', pressEnd);
        item.addEventListener('mouseleave', pressEnd);

        item.addEventListener('click', function (e) {
            // 长按刚触发完的那次抬手会顺带产生 click，吞掉避免误删
            if (triggered) {
                triggered = false;
                e.preventDefault();
                e.stopPropagation();
                return;
            }
            var keyword = this.getAttribute('data-keyword');
            if (!keyword) return;
            if (_isRemoving) {
                e.preventDefault();
                e.stopPropagation();
                _deleteItem(this, keyword);
                return;
            }
            MConceptPanel.open(keyword);
        });
    }

    /**
     * 调 API 抹除该 keyword（user_history + user_progress），成功后从 DOM 移除。
     */
    function _deleteItem(item, keyword) {
        if (item.classList.contains('is-deleting')) return;
        item.classList.add('is-deleting');

        MApi.removeHistoryByKeyword(keyword).then(function () {
            // 平滑移除
            item.classList.add('is-removed');
            setTimeout(function () {
                if (item.parentNode) item.parentNode.removeChild(item);
                var list = document.getElementById('hist-list');
                if (list && !list.querySelector('.m-list-item')) {
                    list.innerHTML = '<div class="m-list__empty">暂无浏览记录</div>';
                    _exitRemoveMode();
                }
            }, 180);
            MToast.show('已删除');
        }).catch(function (err) {
            item.classList.remove('is-deleting');
            MToast.show(err.message || '删除失败', 'error');
        });
    }

    function _esc(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    window.MHistory = { init: init };
})();
