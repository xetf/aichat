/**
 * 星空页 - 搜索 + 最近概念 chips
 */
(function () {
    'use strict';

    var _container = null;
    var _recentChips = [];
    var _expanded = false;
    var _searchTimer = null;
    var _hasHistory = false;
    var _isRemoving = false; // 长按进入"删除模式"：所有 chip 显示叉号，点击即抹除

    function init() {
        _container = document.getElementById('page-starry');
        render();
        loadRecent();
    }

    function render() {
        _container.innerHTML =
            '<div class="m-starry m-starry--empty" id="starry-content">' +
                '<div class="m-recent m-hidden" id="starry-recent">' +
                    '<div class="m-recent__header">' +
                        '<span class="m-recent__label">最近探索</span>' +
                        '<div class="m-recent__header-actions">' +
                            '<button class="m-recent__done m-hidden" id="starry-recent-done">完成</button>' +
                            '<button class="m-recent__toggle" id="starry-toggle">' +
                                '<span id="starry-toggle-text">展开</span>' +
                                '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="6 9 12 15 18 9"/></svg>' +
                            '</button>' +
                        '</div>' +
                    '</div>' +
                    '<div class="m-recent__chips m-recent__chips--collapsed" id="starry-chips"></div>' +
                '</div>' +
                '<div style="flex:1"></div>' +
                '<div class="m-search" id="starry-search">' +
                    '<div class="m-search__results" id="search-results"></div>' +
                    '<div class="m-search__input-wrap">' +
                        '<span class="m-search__icon">' +
                            '<svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>' +
                        '</span>' +
                        '<input class="m-search__input" id="search-input" type="text" placeholder="搜索你想探索的概念..." autocomplete="off" />' +
                    '</div>' +
                '</div>' +
                '<div style="height:16px"></div>' +
            '</div>';

        _bindEvents();
    }

    function _bindEvents() {
        var input = document.getElementById('search-input');
        var toggle = document.getElementById('starry-toggle');

        input.addEventListener('input', function () {
            clearTimeout(_searchTimer);
            var q = this.value.trim();
            if (q.length < 2) {
                _hideResults();
                return;
            }
            _searchTimer = setTimeout(function () { _doSearch(q); }, 300);
        });

        input.addEventListener('focus', function () {
            var q = this.value.trim();
            if (q.length >= 2) _doSearch(q);
        });

        // 点击外部关闭搜索结果
        document.addEventListener('click', function (e) {
            var searchBox = document.getElementById('starry-search');
            if (searchBox && !searchBox.contains(e.target)) {
                _hideResults();
            }
        });

        toggle.addEventListener('click', function () {
            _expanded = !_expanded;
            _updateChipsState();
        });

        var doneBtn = document.getElementById('starry-recent-done');
        if (doneBtn) {
            doneBtn.addEventListener('click', _exitRemoveMode);
        }
    }

    function loadRecent() {
        if (!MAuth.isLoggedIn()) {
            _hasHistory = false;
            _updateLayout();
            return;
        }

        MApi.getHistory(10, true).then(function (data) {
            var records = (data && data.records) || [];
            _recentChips = records.map(function (r) { return r.keyword; });
            _hasHistory = _recentChips.length > 0;
            _renderChips();
            _updateLayout();
        }).catch(function () {
            _hasHistory = false;
            _updateLayout();
        });
    }

    function _renderChips() {
        var container = document.getElementById('starry-chips');
        if (!container) return;

        container.innerHTML = _recentChips.map(function (name) {
            return '<button class="m-chip" data-concept="' + _escHtml(name) + '">' +
                '<span class="m-chip__label">' + _escHtml(name) + '</span>' +
                '<span class="m-chip__remove" aria-hidden="true">\u2715</span>' +
            '</button>';
        }).join('');

        // 长按 + 点击分流（普通模式：打开概念；删除模式：抹除）
        var chips = container.querySelectorAll('.m-chip');
        for (var i = 0; i < chips.length; i++) {
            _bindChipPress(chips[i]);
        }

        // 同步删除模式视觉（首次渲染或刷新时）
        if (_isRemoving) container.classList.add('is-removing');
        else container.classList.remove('is-removing');

        _updateChipsState();
    }

    function _updateChipsState() {
        var chips = document.getElementById('starry-chips');
        var toggleText = document.getElementById('starry-toggle-text');
        var toggle = document.getElementById('starry-toggle');
        if (!chips) return;

        if (_expanded) {
            chips.classList.remove('m-recent__chips--collapsed');
            chips.style.maxHeight = '';
            toggleText.textContent = '收起';
            toggle.classList.add('m-recent__toggle--expanded');
        } else {
            chips.classList.add('m-recent__chips--collapsed');
            toggleText.textContent = '展开';
            toggle.classList.remove('m-recent__toggle--expanded');
        }
    }

    function _updateLayout() {
        var content = document.getElementById('starry-content');
        var recent = document.getElementById('starry-recent');
        if (!content || !recent) return;

        if (_hasHistory) {
            content.classList.remove('m-starry--empty');
            recent.classList.remove('m-hidden');
        } else {
            content.classList.add('m-starry--empty');
            recent.classList.add('m-hidden');
            // 列表已空，自动退出删除模式
            if (_isRemoving) _exitRemoveMode();
        }
    }

    /**
     * 给单个 chip 绑定：长按 ≥ 500ms → 进入删除模式；点击 → 普通模式打开 / 删除模式抹除。
     */
    function _bindChipPress(chip) {
        var pressTimer = null;
        var startX = 0, startY = 0;
        var moved = false;
        var triggered = false; // 长按是否已触发，用于吞掉随后的 click
        var MOVE_THRESHOLD = 10;
        var LONG_PRESS_MS = 500;

        function clearTimer() {
            if (pressTimer) {
                clearTimeout(pressTimer);
                pressTimer = null;
            }
        }

        function pressStart(e) {
            if (_isRemoving) return; // 删除模式下不再响应长按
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

        chip.addEventListener('touchstart', pressStart, { passive: true });
        chip.addEventListener('touchmove',  pressMove,  { passive: true });
        chip.addEventListener('touchend',   pressEnd);
        chip.addEventListener('touchcancel', pressEnd);
        chip.addEventListener('mousedown',  pressStart);
        chip.addEventListener('mousemove',  pressMove);
        chip.addEventListener('mouseup',    pressEnd);
        chip.addEventListener('mouseleave', pressEnd);

        chip.addEventListener('click', function (e) {
            // 长按刚触发那次抬手会顺带产生 click，吞掉避免误删
            if (triggered) {
                triggered = false;
                e.preventDefault();
                e.stopPropagation();
                return;
            }
            var keyword = this.getAttribute('data-concept');
            if (!keyword) return;
            if (_isRemoving) {
                e.preventDefault();
                e.stopPropagation();
                _deleteChip(this, keyword);
                return;
            }
            MConceptPanel.open(keyword);
        });
    }

    function _enterRemoveMode() {
        if (_isRemoving) return;
        _isRemoving = true;

        var chips = document.getElementById('starry-chips');
        if (chips) chips.classList.add('is-removing');

        var doneBtn = document.getElementById('starry-recent-done');
        var toggle  = document.getElementById('starry-toggle');
        if (doneBtn) doneBtn.classList.remove('m-hidden');
        if (toggle)  toggle.classList.add('m-hidden');

        // 强制展开，确保所有 chip 都可见可点
        if (!_expanded) {
            _expanded = true;
            _updateChipsState();
        }

        if (window.navigator && navigator.vibrate) {
            try { navigator.vibrate(20); } catch (_) {}
        }
    }

    function _exitRemoveMode() {
        if (!_isRemoving) return;
        _isRemoving = false;

        var chips = document.getElementById('starry-chips');
        if (chips) chips.classList.remove('is-removing');

        var doneBtn = document.getElementById('starry-recent-done');
        var toggle  = document.getElementById('starry-toggle');
        if (doneBtn) doneBtn.classList.add('m-hidden');
        if (toggle)  toggle.classList.remove('m-hidden');
    }

    /**
     * 调 API 抹除该 keyword（user_history + user_progress），成功后从 _recentChips 数组与 DOM 移除。
     * 若全部删完 → 自动隐藏整个 recent 区并退出删除模式。
     */
    function _deleteChip(chipEl, keyword) {
        if (chipEl.classList.contains('is-deleting')) return;
        chipEl.classList.add('is-deleting');

        MApi.removeHistoryByKeyword(keyword).then(function () {
            chipEl.classList.add('is-removed');
            // 等过渡结束再清理 DOM 与状态
            setTimeout(function () {
                _recentChips = _recentChips.filter(function (k) { return k !== keyword; });
                if (chipEl.parentNode) chipEl.parentNode.removeChild(chipEl);

                if (_recentChips.length === 0) {
                    _hasHistory = false;
                    _updateLayout(); // _updateLayout 内部会 _exitRemoveMode
                }
            }, 200);
            if (window.MToast) MToast.show('已删除');
        }).catch(function (err) {
            chipEl.classList.remove('is-deleting');
            if (window.MToast) MToast.show((err && err.message) || '删除失败', 'error');
        });
    }

    function _doSearch(q) {
        MApi.search(q, 10).then(function (data) {
            var results = (data && data.results) || [];
            _showResults(results, q);
        }).catch(function (err) {
            // 如果是需要登录，提示用户
            if (err && err.status === 401) {
                _showExploreOnly(q);
            }
        });
    }

    function _showResults(results, q) {
        var container = document.getElementById('search-results');
        if (!container) return;

        if (results.length === 0) {
            container.innerHTML =
                '<div class="m-search__result-empty">' +
                    '未找到相关概念<br>' +
                    '<span class="m-search__result-explore" id="search-explore">让 AI 探索「' + _escHtml(q) + '」</span>' +
                '</div>';
            var exploreBtn = document.getElementById('search-explore');
            if (exploreBtn) {
                exploreBtn.addEventListener('click', function () {
                    _hideResults();
                    document.getElementById('search-input').value = '';
                    MConceptPanel.explore(q);
                });
            }
        } else {
            container.innerHTML = results.map(function (r) {
                return '<div class="m-search__result-item" data-keyword="' + _escHtml(r.keyword) + '">' +
                    '<div class="m-search__result-item__name">' + _escHtml(r.keyword) + '</div>' +
                    (r.snippet ? '<div class="m-search__result-item__snippet">' + _escHtml(r.snippet) + '</div>' : '') +
                '</div>';
            }).join('') +
            '<div class="m-search__deep-explore" id="search-deep-explore">' +
                '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg> ' +
                '深度搜索概念「' + _escHtml(q) + '」' +
            '</div>';

            var items = container.querySelectorAll('.m-search__result-item');
            for (var i = 0; i < items.length; i++) {
                items[i].addEventListener('click', function () {
                    var kw = this.getAttribute('data-keyword');
                    _hideResults();
                    document.getElementById('search-input').value = '';
                    MConceptPanel.open(kw);
                });
            }

            var deepBtn = document.getElementById('search-deep-explore');
            if (deepBtn) {
                deepBtn.addEventListener('click', function () {
                    _hideResults();
                    document.getElementById('search-input').value = '';
                    MConceptPanel.explore(q);
                });
            }
        }

        // 搜索结果统一显示在搜索框上方，避免被键盘或屏幕底部遮挡
        container.classList.remove('m-search__results--below');
        container.classList.add('m-search__results--visible');
    }

    function _showExploreOnly(q) {
        var container = document.getElementById('search-results');
        if (!container) return;
        container.innerHTML =
            '<div class="m-search__result-empty">' +
                '<span class="m-search__result-explore" id="search-explore">探索「' + _escHtml(q) + '」</span>' +
            '</div>';
        var exploreBtn = document.getElementById('search-explore');
        if (exploreBtn) {
            exploreBtn.addEventListener('click', function () {
                _hideResults();
                document.getElementById('search-input').value = '';
                MConceptPanel.explore(q);
            });
        }
        container.classList.remove('m-search__results--below');
        container.classList.add('m-search__results--visible');
    }

    function _hideResults() {
        var container = document.getElementById('search-results');
        if (container) container.classList.remove('m-search__results--visible');
    }

    function _escHtml(str) {
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    // 公开刷新方法
    function refresh() {
        loadRecent();
    }

    window.MStarry = {
        init: init,
        refresh: refresh
    };
})();
