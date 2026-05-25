/**
 * 概念面板 - 全屏 push 页面
 * 包含：释义、分支、收藏、深度解析、追问
 * 内部维护 back/forward 导航栈，分支跳转不经过 MRouter
 */
(function () {
    'use strict';

    /** SVG 灯泡（currentColor 跟随父 color） */
    var M_LIGHTBULB_SVG =
        '<svg class="m-deep-sheet__reasoning-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
          '<path d="M9 18h6"/>' +
          '<path d="M10 22h4"/>' +
          '<path d="M15.09 14c.18-.98.65-1.74 1.41-2.5A4.65 4.65 0 0 0 18 8 6 6 0 0 0 6 8c0 1 .23 2.23 1.5 3.5A4.61 4.61 0 0 1 8.91 14"/>' +
        '</svg>';

    var _page = null;
    var _currentKeyword = '';
    var _currentData = null;
    var _currentLearningContext = null;
    var _isFavorited = false;
    var _qnaHistory = [];

    // ===== 思考模式（深度思考）状态 =====
    /** 会话内记忆的开关状态 */
    var _mReasoningEnabled = false;
    /** 运行时推理能力配置（来自 /api/app-settings.php） */
    var _mReasoningConfig = { supported: true, has_default: false, effort_label: '' };
    /** 是否已加载过配置，避免重复请求 */
    var _mReasoningLoaded = false;

    function _loadMReasoningConfig(cb) {
        if (_mReasoningLoaded) { if (cb) cb(); return; }
        _mReasoningLoaded = true;
        try {
            fetch('/api/app-settings.php', { credentials: 'include' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var info = (j && j.data && j.data.ai_reasoning) ? j.data.ai_reasoning : null;
                    if (info) {
                        _mReasoningConfig = {
                            supported: !!info.supported,
                            has_default: !!info.has_default,
                            effort_label: info.effort_label || ''
                        };
                        if (_mReasoningConfig.supported && _mReasoningConfig.has_default) {
                            _mReasoningEnabled = true;
                        }
                    }
                    if (cb) cb();
                })
                .catch(function () { if (cb) cb(); });
        } catch (e) { if (cb) cb(); }
    }

    function _applyMReasoningChip() {
        var chip = document.getElementById('m-deep-qna-reasoning');
        if (!chip) return;
        var disabled = !_mReasoningConfig.supported;
        chip.disabled = disabled;
        chip.classList.toggle('is-disabled', disabled);
        chip.classList.toggle('is-active', !disabled && _mReasoningEnabled);
        chip.setAttribute('aria-pressed', (!disabled && _mReasoningEnabled) ? 'true' : 'false');
        if (disabled) {
            chip.title = '当前模型被标记为“非推理模型”，不支持深度思考';
        } else if (_mReasoningEnabled) {
            chip.title = '思考模式已开启' + (_mReasoningConfig.effort_label ? '（强度：' + _mReasoningConfig.effort_label + '）' : '') + '。点击关闭。';
        } else {
            chip.title = '点击开启思考模式。AI 会先思考再回答。';
        }
    }

    // === 深度解析 sheet 的 sticky-scroll：底部跟随、上滑停住 ===
    var DEEP_STICKY_THRESHOLD_PX = 40;
    var _deepAtBottom = true;

    /** 绑定滚动监听：用户手动滚动时更新 _deepAtBottom，幂等（dataset 守卫） */
    function _bindDeepScrollTracker() {
        var scroll = document.getElementById('deep-sheet-scroll');
        if (!scroll || scroll.dataset.stickyBound === '1') return;
        scroll.dataset.stickyBound = '1';
        _deepAtBottom = true;
        scroll.addEventListener('scroll', function () {
            var distance = scroll.scrollHeight - scroll.scrollTop - scroll.clientHeight;
            _deepAtBottom = distance <= DEEP_STICKY_THRESHOLD_PX;
        }, { passive: true });
    }

    /** 仅在用户仍处于底部时自动跟随 */
    function _autoFollowDeepScroll() {
        var scroll = document.getElementById('deep-sheet-scroll');
        if (!scroll) return;
        if (_deepAtBottom) scroll.scrollTop = scroll.scrollHeight;
    }

    /** 强制回到底部并将 sticky 状态重置（用户发送新消息等场景） */
    function _forceScrollDeepToBottom() {
        var scroll = document.getElementById('deep-sheet-scroll');
        if (!scroll) return;
        scroll.scrollTop = scroll.scrollHeight;
        _deepAtBottom = true;
    }

    // 内部导航栈
    var _navStack = [];   // [{keyword, data}] 历史
    var _fwdStack = [];   // [{keyword, data}] 前进

    function init() {
        _page = document.getElementById('page-concept');

        window.addEventListener('m-page-show', function (e) {
            if (e.detail.pageId === 'page-concept') {
                var p = e.detail.params;
                // 每次从外部打开面板，重置内部导航栈 + 追问历史
                _navStack = [];
                _fwdStack = [];
                _resetQna();
                _currentLearningContext = null;
                if (p.learningPathId && p.learningItemId) _fetchLearningAndRender(p.learningPathId, p.learningItemId);
                else if (p.keyword) _fetchAndRender(p.keyword);
                else if (p.explore) _fetchAndRender(p.explore);
            }
        });
    }

    /** 从外部打开（收藏、历史、chips 等） */
    function open(keyword) {
        MRouter.push('page-concept', { keyword: keyword });
    }

    /** 从外部探索新概念 */
    function explore(keyword) {
        MRouter.push('page-concept', { explore: keyword });
    }

    function openLearning(pathId, itemId) {
        MRouter.push('page-concept', { learningPathId: pathId, learningItemId: itemId });
    }

    /** 面板内部分支跳转：保存当前到历史，清空前进栈 */
    function _navTo(keyword, reason) {
        var chain = _navStack.map(function (s) { return s.keyword; });
        if (_currentKeyword) chain.push(_currentKeyword);
        if (chain.length > 5) chain = chain.slice(chain.length - 5);
        if (_currentData) {
            _navStack.push({ keyword: _currentKeyword, data: _currentData });
        }
        _fwdStack = [];
        _resetQna();
        _isFavorited = false;
        _fetchAndRender(keyword, chain, reason || '');
    }

    /** 返回上一概念；若历史空则关闭面板。学习路径模式下：跳到路径上一步。 */
    function _goBack() {
        if (_currentData && _currentData.scope === 'learning_path' && _currentData.previous_step) {
            _navToLearning(_currentData.path_id, _currentData.previous_step.item_id);
            return;
        }
        if (_navStack.length > 0) {
            _fwdStack.push({ keyword: _currentKeyword, data: _currentData });
            var prev = _navStack.pop();
            _currentKeyword = prev.keyword;
            _resetQna();
            _isFavorited = false;
            // 恢复占位（data 为 null）：用当前 navStack 作为 chain 重新 fetch
            if (!prev.data) {
                var prefix = _navStack.map(function (s) { return s.keyword; });
                _fetchAndRender(prev.keyword, prefix, '');
                return;
            }
            _currentData = prev.data;
            _renderFull();
            _checkFavorite();
        } else {
            MRouter.pop();
        }
    }

    /** 前进到下一概念。学习路径模式下：跳到路径下一步。 */
    function _goForward() {
        if (_currentData && _currentData.scope === 'learning_path' && _currentData.next_step) {
            _navToLearning(_currentData.path_id, _currentData.next_step.item_id);
            return;
        }
        if (_fwdStack.length === 0) return;
        _navStack.push({ keyword: _currentKeyword, data: _currentData });
        var next = _fwdStack.pop();
        _currentKeyword = next.keyword;
        _currentData = next.data;
        _resetQna();
        _isFavorited = false;
        _renderFull();
        _checkFavorite();
    }

    function _fetchAndRender(keyword, chain, reason, opts) {
        _currentKeyword = keyword;
        _currentData = null;
        _currentLearningContext = null;
        _renderSkeleton();

        var inputChain = Array.isArray(chain) ? chain : [];
        var isExternalEntry = inputChain.length === 0;
        var fresh = !!(opts && opts.fresh);

        MApi.explore(keyword, inputChain, reason || '', { fresh: fresh }).then(function (data) {
            _currentData = _normalizeData(data, keyword);
            // 后端返回的 chain 为权威链路（已 normalize），用于追问 / 深度解析时传回
            _currentData.chain = Array.isArray(data && data.chain) ? data.chain.slice() : [];
            _currentData.restored_chain = !!(data && data.restored_chain);

            // 链路恢复：仅在"外部入口直接进入"且后端确认恢复时，才重建 navStack
            if (isExternalEntry && _currentData.restored_chain && _currentData.chain.length > 0) {
                _navStack = _currentData.chain.map(function (kw) {
                    return { keyword: kw, data: null }; // data 留空，_goBack 时按需重新 fetch
                });
                _fwdStack = [];
            }

            _renderFull();
            MApi.recordHistory(keyword, 'search').catch(function () {});
            window.dispatchEvent(new CustomEvent('m-concept-viewed', { detail: { keyword: keyword } }));
        }).catch(function (err) {
            _renderError(err.message || '加载失败');
        });
    }

    function _fetchLearningAndRender(pathId, itemId) {
        _currentData = null;
        _currentLearningContext = { path_id: pathId, item_id: itemId };
        _renderSkeleton();

        MApi.getLearningConcept(pathId, itemId).then(function (data) {
            _currentData = _normalizeData(data, data.keyword || '');
            _currentData.scope = 'learning_path';
            _currentData.path_id = data.path_id;
            _currentData.item_id = data.item_id;
            _currentKeyword = _currentData.keyword;
            _currentLearningContext = { path_id: data.path_id, item_id: data.item_id };
            _renderFull();
            window.dispatchEvent(new CustomEvent('m-concept-viewed', { detail: { keyword: _currentKeyword, path_id: data.path_id, item_id: data.item_id } }));
        }).catch(function (err) {
            _renderError(err.message || '加载失败');
        });
    }

    function _normalizeData(data, keyword) {
        var kw = data.keyword || keyword;
        var base = data.base_explanation || data.explanation || '';
        var branches = data.branches || data.related_concepts || [];
        if (typeof branches === 'string') {
            try { branches = JSON.parse(branches); } catch (e) { branches = []; }
        }
        if (!Array.isArray(branches)) branches = [];
        branches = branches.map(function (b) {
            if (typeof b === 'string') return { label: b, keyword: b, reason: '' };
            return {
                label:   b.direction_name || b.keyword || b.name || '',
                keyword: b.next_keyword   || b.keyword || b.name || '',
                reason:  b.reason || '',
                scope:   b.scope || null,
                path_id: b.path_id || null,
                item_id: b.item_id || null
            };
        });
        return {
            keyword: kw,
            base_explanation: base,
            branches: branches,
            previous_step: data.previous_step || null,
            next_step: data.next_step || null
        };
    }

    function _resetQna() {
        _qnaHistory = [];
    }

    function _renderSkeleton() {
        _page.innerHTML =
            _headerHtml('加载中...', false) +
            '<div class="m-concept">' +
                '<div class="m-loading-full"><span class="m-spinner"></span> 正在加载...</div>' +
            '</div>';
        _bindNav();
    }

    function _renderError(msg) {
        _page.innerHTML =
            _headerHtml('出错了', false) +
            '<div class="m-concept">' +
                '<div class="m-loading-full" style="color:var(--m-danger)">' + _esc(msg) + '</div>' +
            '</div>';
        _bindNav();
    }

    function _renderFull() {
        var d = _currentData;
        var isLearningPath = d.scope === 'learning_path';
        var hasFwd = isLearningPath ? !!d.next_step : _fwdStack.length > 0;
        var branchesHtml = d.branches.map(function (b) {
            var scopeAttr = b.scope ? ' data-scope="' + _esc(b.scope) + '"' : '';
            var pathAttr = b.path_id ? ' data-path-id="' + _esc(b.path_id) + '"' : '';
            var itemAttr = b.item_id ? ' data-item-id="' + _esc(b.item_id) + '"' : '';
            return '<button class="m-branch-chip" data-keyword="' + _esc(b.keyword) + '" data-reason="' + _esc(b.reason || '') + '"' + scopeAttr + pathAttr + itemAttr + '>' +
                '<span class="m-branch-chip__kw">→ ' + _esc(b.keyword) + '</span>' +
                (b.label ? '<span class="m-branch-chip__dir">' + _esc(b.label) + '</span>' : '') +
            '</button>';
        }).join('');

        // 链路恢复 banner（仅当本次响应是恢复且非学习路径模式）
        var restoredBannerHtml = '';
        if (!isLearningPath && d.restored_chain && d.chain && d.chain.length > 0) {
            var chainText = d.chain.concat([d.keyword]).join(' → ');
            restoredBannerHtml =
                '<div class="m-concept__restored-banner" id="concept-restored-banner">' +
                    '<span class="m-concept__restored-icon">↺</span>' +
                    '<span class="m-concept__restored-text">已恢复上次探索路径：' + _esc(chainText) + '</span>' +
                    '<button class="m-concept__restored-reset" id="concept-restored-reset">重置</button>' +
                '</div>';
        }

        _page.innerHTML =
            _headerHtml(d.keyword, true, hasFwd) +
            '<div class="m-concept">' +
                restoredBannerHtml +
                '<div class="m-concept__title">' + _esc(d.keyword) + '</div>' +

                '<div class="m-concept__section">' +
                    '<div class="m-concept__section-label">基础释义</div>' +
                    '<div class="m-concept__explanation">' + _esc(d.base_explanation) + '</div>' +
                '</div>' +

                (d.branches.length > 0 ?
                    '<div class="m-concept__section">' +
                        '<div class="m-concept__section-label">分支推演</div>' +
                        '<div class="m-concept__branches">' + branchesHtml + '</div>' +
                    '</div>' : '') +

                '<button class="m-concept__deep-btn" id="concept-deep-btn">' +
                    '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>' +
                    '\u6df1\u5ea6\u89e3\u6790' +
                '</button>' +

                '<button class="m-concept__note-btn" id="concept-note-btn">' +
                    '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/><path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/></svg>' +
                    '\u6211\u7684\u7b14\u8bb0' +
                '</button>' +
                '<div class="m-note" id="concept-note">' +
                    '<div class="m-note__header">' +
                        '<span class="m-note__header-title">\u7b14\u8bb0 \u00b7 ' + _esc(d.keyword) + '</span>' +
                        '<button class="m-note__close" id="note-close">\u00d7</button>' +
                    '</div>' +
                    '<textarea class="m-note__textarea" id="note-textarea" placeholder="\u8bb0\u5f55\u4f60\u5bf9\u300c' + _esc(d.keyword) + '\u300d\u7684\u7406\u89e3\u3001\u8054\u60f3\u6216\u95ee\u9898..."></textarea>' +
                    '<div class="m-note__footer">' +
                        '<span class="m-note__hint" id="note-hint"></span>' +
                        '<button class="m-note__save" id="note-save">\u4fdd\u5b58</button>' +
                    '</div>' +
                '</div>' +
            '</div>';

        _bindNav();
        _bindBranches();
        _bindActions();
        _checkFavorite();
        _checkNoteExists();
    }

    function _headerHtml(title, showFav, hasFwd) {
        var fwdBtn = hasFwd
            ? '<button class="m-push-header__fwd" id="concept-fwd" title="前进">' +
                '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="9 18 15 12 9 6"/></svg>' +
              '</button>'
            : '';
        var actionsHtml =
            '<div class="m-push-header__actions">' +
                fwdBtn +
                '<button class="m-push-header__home" id="concept-home" title="返回主页">' +
                    '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>' +
                '</button>' +
                (showFav ?
                    '<button id="concept-fav-btn" title="收藏">' +
                        '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.84 4.61a5.5 5.5 0 00-7.78 0L12 5.67l-1.06-1.06a5.5 5.5 0 00-7.78 7.78l1.06 1.06L12 21.23l7.78-7.78 1.06-1.06a5.5 5.5 0 000-7.78z"/></svg>' +
                    '</button>' : '') +
            '</div>';

        return '<div class="m-push-header">' +
            '<button class="m-push-header__back" id="concept-back">' +
                '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>' +
            '</button>' +
            '<span class="m-push-header__title">' + _esc(title) + '</span>' +
            actionsHtml +
        '</div>';
    }

    function _bindNav() {
        var back = document.getElementById('concept-back');
        if (back) back.addEventListener('click', _goBack);
        var fwd = document.getElementById('concept-fwd');
        if (fwd) fwd.addEventListener('click', _goForward);
        var home = document.getElementById('concept-home');
        if (home) home.addEventListener('click', function () { MRouter.popToRoot(); });
    }

    function _bindBranches() {
        var chips = _page.querySelectorAll('.m-branch-chip');
        for (var i = 0; i < chips.length; i++) {
            chips[i].addEventListener('click', function () {
                var scope = this.getAttribute('data-scope') || '';
                var pathId = this.getAttribute('data-path-id');
                var itemId = this.getAttribute('data-item-id');
                if (scope === 'learning_path' && pathId && itemId) {
                    _navToLearning(parseInt(pathId, 10), parseInt(itemId, 10));
                    return;
                }
                _navTo(this.getAttribute('data-keyword'), this.getAttribute('data-reason') || '');
            });
        }
    }

    /** 学习路径相邻跳转：保持内部历史栈，但获取数据走学习概念专用接口 */
    function _navToLearning(pathId, itemId) {
        if (!pathId || !itemId) return;
        if (_currentData) {
            _navStack.push({ keyword: _currentKeyword, data: _currentData });
        }
        _fwdStack = [];
        _resetQna();
        _isFavorited = false;
        _fetchLearningAndRender(pathId, itemId);
    }

    function _bindActions() {
        // 链路恢复 banner：重置按钮 → 清空 navStack 并以 fresh=true 重新加载
        var restoreReset = document.getElementById('concept-restored-reset');
        if (restoreReset) {
            restoreReset.addEventListener('click', function () {
                _navStack = [];
                _fwdStack = [];
                _resetQna();
                _fetchAndRender(_currentKeyword, [], '', { fresh: true });
            });
        }

        // 收藏
        var favBtn = document.getElementById('concept-fav-btn');
        if (favBtn) {
            favBtn.addEventListener('click', function () {
                if (!MAuth.requireLogin('收藏')) return;
                _toggleFavorite();
            });
        }

        // 深度解析
        var deepBtn = document.getElementById('concept-deep-btn');
        if (deepBtn) {
            deepBtn.addEventListener('click', function () { _loadDeepParse(); });
        }

        // 笔记
        var noteBtn = document.getElementById('concept-note-btn');
        if (noteBtn) {
            noteBtn.addEventListener('click', function () {
                if (!MAuth.requireLogin('记笔记')) return;
                _openNote();
            });
        }
        var noteSaveBtn = document.getElementById('note-save');
        if (noteSaveBtn) noteSaveBtn.addEventListener('click', _saveNote);
        var noteClose = document.getElementById('note-close');
        if (noteClose) {
            noteClose.addEventListener('click', function () {
                var noteSection = document.getElementById('concept-note');
                var btn = document.getElementById('concept-note-btn');
                if (noteSection) noteSection.classList.remove('m-note--visible');
                if (btn) btn.classList.remove('m-concept__note-btn--active');
            });
        }
    }

    function _checkFavorite() {
        if (!MAuth.isLoggedIn()) return;
        var sourceType = (_currentData && _currentData.scope === 'learning_path') ? 'learning_path' : 'home';
        MApi.getFavorites().then(function (data) {
            var items = (data && data.items) || [];
            _isFavorited = items.some(function (item) {
                if (item.keyword !== _currentKeyword) return false;
                var itemSource = item.source_type || 'home';
                if (sourceType !== itemSource) return false;
                // learning_path 还要匹配同一 path/item，避免不同步骤误判
                if (sourceType === 'learning_path') {
                    return Number(item.path_id) === Number(_currentData.path_id)
                        && Number(item.item_id) === Number(_currentData.item_id);
                }
                return true;
            });
            _updateFavIcon();
        }).catch(function () {});
    }

    function _toggleFavorite() {
        var opts = { source_type: 'home' };
        if (_currentData && _currentData.scope === 'learning_path') {
            opts.source_type = 'learning_path';
            opts.path_id = _currentData.path_id;
            opts.item_id = _currentData.item_id;
        }

        var promise = _isFavorited
            ? MApi.removeFavorite(_currentKeyword, { source_type: opts.source_type })
            : MApi.addFavorite(_currentKeyword, opts);

        promise.then(function () {
            _isFavorited = !_isFavorited;
            _updateFavIcon();
            MToast.show(_isFavorited ? '已收藏' : '已取消收藏');
        }).catch(function (err) {
            MToast.show(err.message || '操作失败', 'error');
        });
    }

    function _updateFavIcon() {
        var btn = document.getElementById('concept-fav-btn');
        if (!btn) return;
        if (_isFavorited) {
            btn.classList.add('active');
            btn.querySelector('svg').setAttribute('fill', 'currentColor');
        } else {
            btn.classList.remove('active');
            btn.querySelector('svg').setAttribute('fill', 'none');
        }
    }

    function _loadDeepParse() {
        var btn = document.getElementById('concept-deep-btn');
        if (!btn) return;

        // 防止重复打开
        if (_page.querySelector('.m-deep-sheet')) return;

        btn.disabled = true;
        btn.innerHTML = '<span class="m-spinner"></span> 正在深度解析...';

        // 立刻创建 sheet（loading 状态）
        var sheet = document.createElement('div');
        sheet.className = 'm-deep-sheet';
        sheet.innerHTML =
            '<div class="m-deep-sheet__backdrop"></div>' +
            '<div class="m-deep-sheet__panel">' +
                '<div class="m-deep-sheet__handle"></div>' +
                '<div class="m-deep-sheet__header">' +
                    '<span class="m-deep-sheet__title">\u6df1\u5ea6\u89e3\u6790 \u00b7 ' + _esc(_currentKeyword) + '</span>' +
                    '<button class="m-deep-sheet__close" id="deep-sheet-close">\u00d7</button>' +
                '</div>' +
                '<div class="m-deep-sheet__scroll" id="deep-sheet-scroll">' +
                    '<div class="m-deep-sheet__loading"><span class="m-spinner"></span> 系统正在深度解析中...</div>' +
                '</div>' +
                '<div class="m-deep-sheet__footer" id="deep-sheet-footer"></div>' +
            '</div>';

        _page.appendChild(sheet);
        requestAnimationFrame(function () { sheet.classList.add('m-deep-sheet--open'); });

        document.getElementById('deep-sheet-close').addEventListener('click', function () {
            _closeDeepSheet(sheet, btn);
        });
        sheet.querySelector('.m-deep-sheet__backdrop').addEventListener('click', function () {
            _closeDeepSheet(sheet, btn);
        });

        // 深度解析的 chain 直接用 explore 响应里的权威链路（与 chain_signature 一致）
        var deepChain = (_currentData && Array.isArray(_currentData.chain)) ? _currentData.chain.slice() : [];

        var accumulatedText = '';
        var streamContentDiv = document.createElement('div');
        streamContentDiv.className = 'm-markdown-body';
        var streamStableEl = document.createElement('div');
        streamStableEl.className = 'm-deep-sheet__stream-stable';
        var streamTailEl = document.createElement('div');
        streamTailEl.className = 'm-deep-sheet__stream-tail';
        streamTailEl.style.whiteSpace = 'pre-wrap';
        var streamingMounted = false;
        var pendingDeepRenderTimer = null;
        var lastDeepRenderedText = '';
        var lastStableText = '';

        // Sticky-scroll 状态与工具已提到模块顶层（_deepAtBottom / _bindDeepScrollTracker / _autoFollowDeepScroll），
        // 以便 _sendDeepQna 追问也能共享同一套 atBottom 追踪。
        var bindDeepScrollTracker = _bindDeepScrollTracker;
        var autoFollowDeepScroll = _autoFollowDeepScroll;

        function ensureStreamingMounted() {
            if (streamingMounted) return;
            streamContentDiv.innerHTML = '';
            streamContentDiv.appendChild(streamStableEl);
            streamContentDiv.appendChild(streamTailEl);
            streamingMounted = true;
        }
        function renderStreamingDeep(text) {
            var scroll = document.getElementById('deep-sheet-scroll');
            if (!scroll) return;
            bindDeepScrollTracker();
            ensureStreamingMounted();
            var lastBoundary = text.lastIndexOf('\n\n');
            var stableText;
            var tailText;
            if (lastBoundary === -1) {
                stableText = '';
                tailText = text;
            } else {
                stableText = text.slice(0, lastBoundary);
                tailText = text.slice(lastBoundary + 2);
            }
            if (stableText !== lastStableText) {
                lastStableText = stableText;
                if (stableText && window.AppMarkdown) {
                    streamStableEl.innerHTML = AppMarkdown.render(stableText);
                } else if (stableText) {
                    streamStableEl.textContent = stableText;
                } else {
                    streamStableEl.innerHTML = '';
                }
            }
            if (tailText !== streamTailEl.textContent) {
                streamTailEl.textContent = tailText;
            }
            if (!streamContentDiv.parentNode) {
                scroll.innerHTML = '';
                scroll.appendChild(streamContentDiv);
            }
            autoFollowDeepScroll();
        }
        function renderFinalDeep(text) {
            var scroll = document.getElementById('deep-sheet-scroll');
            if (!scroll) return;
            bindDeepScrollTracker();
            streamingMounted = false;
            if (window.AppMarkdown) {
                streamContentDiv.style.whiteSpace = '';
                streamContentDiv.innerHTML = AppMarkdown.render(text);
            } else {
                streamContentDiv.style.whiteSpace = 'pre-wrap';
                streamContentDiv.textContent = text;
            }
            if (!streamContentDiv.parentNode) {
                scroll.innerHTML = '';
                scroll.appendChild(streamContentDiv);
            }
            autoFollowDeepScroll();
        }
        function scheduleDeepRender() {
            if (pendingDeepRenderTimer) return;
            pendingDeepRenderTimer = setTimeout(function () {
                pendingDeepRenderTimer = null;
                if (!accumulatedText || accumulatedText === lastDeepRenderedText) return;
                lastDeepRenderedText = accumulatedText;
                renderStreamingDeep(accumulatedText);
            }, 120);
        }
        function cancelDeepRender() {
            if (pendingDeepRenderTimer) {
                clearTimeout(pendingDeepRenderTimer);
                pendingDeepRenderTimer = null;
            }
        }

        // 经过 AppStreamCache：同 key 30s 内 in-flight 流会被复用，避免重新调用大模型
        var cacheKey = (_currentData && _currentData.scope === 'learning_path')
            ? 'deep:lp:' + _currentData.path_id + ':' + _currentData.item_id
            : 'deep:' + _currentKeyword;

        var streamHandle = window.AppStreamCache.start(cacheKey, function (handlers) {
            return (_currentData && _currentData.scope === 'learning_path')
                ? MApi.deepParseLearningConceptStream(_currentData.path_id, _currentData.item_id, {
                    onDelta: function (text) { handlers.onDelta(text); }
                })
                : MApi.deepParseStream(_currentKeyword, deepChain, {
                    onDelta: function (text) { handlers.onDelta(text); }
                });
        });

        // 该 sheet 已被关闭后重新打开复用同一 cache 时，避免旧 sheet 的回调更新到不存在的 DOM
        var sheetAlive = true;
        sheet.addEventListener('m-deep-sheet-closed', function () { sheetAlive = false; });

        streamHandle.attach({
            onAccumulated: function (full) {
                if (!sheetAlive) return;
                accumulatedText = full;
                renderStreamingDeep(full);
                lastDeepRenderedText = full;
            },
            onDelta: function (_delta, full) {
                if (!sheetAlive) return;
                accumulatedText = full;
                scheduleDeepRender();
            },
            onDone: function (data, full) {
                if (!sheetAlive) return;
                cancelDeepRender();
                var explanation = '';
                if (typeof data === 'string') explanation = data;
                else if (data && data.deep_explanation) explanation = data.deep_explanation;
                else if (data && data.explanation) explanation = data.explanation;
                else explanation = JSON.stringify(data);
                if ((!explanation || explanation === '{}') && full) explanation = full;

                var scroll = document.getElementById('deep-sheet-scroll');
                var footer = document.getElementById('deep-sheet-footer');
                if (!scroll) return;

                renderFinalDeep(explanation);
                _afterDeepLoaded(scroll, footer, btn);
            },
            onError: function (err) {
                if (!sheetAlive) return;
                cancelDeepRender();
                btn.disabled = false;
                btn.innerHTML =
                    '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>' +
                    '\u6df1\u5ea6\u89e3\u6790';
                _closeDeepSheet(sheet, btn);
                MToast.show(err.message || '深度解析失败', 'error');
            }
        });

        // 占位：原 then 块已被 onDone 接管，这里保留一个 no-op promise 以便 finally 不漏
        var deepRequest = streamHandle.promise;
        deepRequest.then(function () {
            // onDone 已处理 UI；此处无需再做事
        }).catch(function () {
            // onError 已处理；吞掉避免未捕获 promise
        });

        // 把"成功后的 UI 装配"从 then 体里抽出，便于 onDone 复用
        function _afterDeepLoaded(scroll, footer, btn) {

            // 历史追问区（由"查看历史"按钮控制，初始不存在）
            var historyBlock = document.createElement('div');
            historyBlock.id = 'deep-qna-history';
            historyBlock.className = 'm-deep-sheet__qna-history';
            historyBlock.style.display = 'none';
            scroll.appendChild(historyBlock);

            // QnA 区域（初始隐藏）
            var qnaMsgs = document.createElement('div');
            qnaMsgs.id = 'deep-qna-msgs';
            qnaMsgs.className = 'm-deep-sheet__qna-msgs';
            qnaMsgs.style.display = 'none';
            var divider = document.createElement('hr');
            divider.className = 'm-deep-sheet__qna-divider';
            divider.style.display = 'none';
            scroll.appendChild(divider);
            scroll.appendChild(qnaMsgs);

            // footer: 追问按钮 + 历史按钮 + 导出按钮（普通 / 学习路径都支持）
            if (footer) {
                footer.innerHTML =
                    '<div class="m-deep-sheet__actions">' +
                        '<button class="m-deep-sheet__qna-open-btn" id="deep-qna-open">' +
                            '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15a2 2 0 01-2 2H7l-4 4V5a2 2 0 012-2h14a2 2 0 012 2z"/></svg>' +
                            '\u5411 AI \u8ffd\u95ee' +
                        '</button>' +
                        '<button class="m-deep-sheet__qna-history-btn" id="deep-qna-history-btn">' +
                            '\ud83d\udcdc \u5386\u53f2' +
                        '</button>' +
                        '<button class="m-deep-sheet__qna-export-btn" id="deep-qna-export-btn" title="\u5bfc\u51fa\u4e3a Markdown">' +
                            '\u2b07 \u5bfc\u51fa' +
                        '</button>' +
                    '</div>';
                document.getElementById('deep-qna-open').addEventListener('click', function () {
                    _openDeepQna(footer, qnaMsgs, divider);
                });
                document.getElementById('deep-qna-history-btn').addEventListener('click', function () {
                    _toggleDeepQnaHistory(historyBlock, this);
                });
                var expBtn = document.getElementById('deep-qna-export-btn');
                if (expBtn) {
                    expBtn.addEventListener('click', _triggerExport);
                }
            }

            btn.disabled = false;
            btn.innerHTML =
                '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>' +
                '\u6df1\u5ea6\u89e3\u6790';
        }
    }

    /**
     * 触发浏览器下载当前概念的 Markdown 导出文件。
     * - 学习路径模式：URL 参数为 path_id + item_id
     * - 普通模式：URL 参数为 concept + chain
     */
    function _triggerExport() {
        var url;
        if (_currentData && _currentData.scope === 'learning_path' && _currentData.path_id && _currentData.item_id) {
            url = '/api/export-concept.php?path_id=' + encodeURIComponent(_currentData.path_id) +
                '&item_id=' + encodeURIComponent(_currentData.item_id);
        } else {
            if (!_currentKeyword) return;
            var chain = (_currentData && Array.isArray(_currentData.chain)) ? _currentData.chain : [];
            url = '/api/export-concept.php?concept=' + encodeURIComponent(_currentKeyword);
            if (chain.length > 0) {
                url += '&chain=' + encodeURIComponent(chain.join(','));
            }
        }
        var a = document.createElement('a');
        a.href = url;
        a.rel = 'noopener';
        a.style.display = 'none';
        document.body.appendChild(a);
        a.click();
        setTimeout(function () {
            if (a.parentNode) a.parentNode.removeChild(a);
        }, 1000);
    }

    function _closeDeepSheet(sheet, btn) {
        if (!sheet) return;
        // 通知附在 stream cache 上的回调：DOM 即将销毁，停止往里写
        try { sheet.dispatchEvent(new CustomEvent('m-deep-sheet-closed')); } catch (e) {}
        sheet.classList.remove('m-deep-sheet--open');
        setTimeout(function () { if (sheet.parentNode) sheet.parentNode.removeChild(sheet); }, 300);
        if (btn) {
            btn.disabled = false;
            btn.innerHTML =
                '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>' +
                '\u6df1\u5ea6\u89e3\u6790';
        }
    }

    function _openDeepQna(footer, qnaMsgs, divider) {
        if (footer) {
            footer.innerHTML =
                '<div class="m-deep-sheet__input-wrap">' +
                    '<button class="m-deep-sheet__reasoning-toggle" id="m-deep-qna-reasoning" type="button" aria-pressed="false" title="思考模式">' +
                        '<span class="m-deep-sheet__reasoning-icon">' + M_LIGHTBULB_SVG + '</span>' +
                    '</button>' +
                    '<input class="m-deep-sheet__input" id="deep-qna-input" type="text" placeholder="\u8f93\u5165\u95ee\u9898..." />' +
                    '<button class="m-deep-sheet__send" id="deep-qna-send">' +
                        '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>' +
                    '</button>' +
                '</div>';
            var sendFn = function () { _sendDeepQna(footer, qnaMsgs, divider); };
            document.getElementById('deep-qna-send').addEventListener('click', sendFn);
            document.getElementById('deep-qna-input').addEventListener('keydown', function (e) {
                if (e.key === 'Enter') { e.preventDefault(); sendFn(); }
            });
            var chip = document.getElementById('m-deep-qna-reasoning');
            if (chip) {
                chip.addEventListener('click', function () {
                    if (!_mReasoningConfig.supported) return;
                    _mReasoningEnabled = !_mReasoningEnabled;
                    _applyMReasoningChip();
                });
            }
            // 拉取运行时配置后同步 chip 状态
            _loadMReasoningConfig(_applyMReasoningChip);
            // 首次插入后立即渲染一下（偺如配置已缓存）
            _applyMReasoningChip();

            document.getElementById('deep-qna-input').focus();
        }
        if (qnaMsgs) qnaMsgs.style.display = '';
        if (divider) divider.style.display = '';
    }

    function _sendDeepQna(footer, qnaMsgs, divider) {
        var input = document.getElementById('deep-qna-input');
        if (!input) return;
        var q = input.value.trim();
        if (!q) return;

        input.value = '';

        var useReasoning = _mReasoningConfig.supported && _mReasoningEnabled;

        _appendDeepQnaMsg(qnaMsgs, 'user', q);
        // AI 气泡：启用思考时预插入思考面板
        _appendDeepQnaMsg(qnaMsgs, 'ai', '思考中...', { withThinking: useReasoning });

        var sendBtn = document.getElementById('deep-qna-send');
        if (sendBtn) sendBtn.disabled = true;

        var apiHistory = _qnaHistory.map(function (m) {
            return { role: m.role === 'user' ? 'user' : 'assistant', content: m.text };
        });

        // 确保 sticky 监听已绑定（deep-sheet-scroll 首次进入时已绑，这里幂等兑底）
        _bindDeepScrollTracker();

        // 累积流式输出 + 节流渲染
        var fullText = '';
        var thinkingText = '';
        var thinkingStartAt = 0;
        var renderTimer = null;
        var firstDeltaArrived = false;

        function flushRender() {
            renderTimer = null;
            // 流式中：用 stable/tail split 避免反复重建 DOM（尤其是表格场景会卡死）
            _streamRenderLastQna(qnaMsgs, fullText || '思考中...');
            // 用户若已上滑阅读前文，流式增量不强制拽回底部
            _autoFollowDeepScroll();
        }

        function scheduleRender() {
            if (renderTimer) return;
            renderTimer = setTimeout(flushRender, 120);
        }

        var handlers = {
            onDelta: function (text) {
                if (!firstDeltaArrived) {
                    firstDeltaArrived = true;
                    fullText = '';
                }
                fullText += text;
                scheduleRender();
            },
            onThinking: function (text) {
                if (thinkingStartAt === 0) thinkingStartAt = Date.now();
                thinkingText += text;
                _appendThinkingToLastQna(qnaMsgs, thinkingText);
                _autoFollowDeepScroll();
            },
            onDone: function (payload) {
                if (renderTimer) { clearTimeout(renderTimer); renderTimer = null; }
                var reply = (payload && payload.reply) ? payload.reply : fullText;
                var reasoning = (payload && payload.reasoning) ? payload.reasoning : thinkingText;
                fullText = reply;
                _qnaHistory.push({ role: 'user', text: q });
                _qnaHistory.push({ role: 'ai', text: reply, reasoning: reasoning });
                var elapsed = thinkingStartAt > 0
                    ? Math.max(1, Math.round((Date.now() - thinkingStartAt) / 1000))
                    : 0;
                _replaceLastDeepQnaMsg(qnaMsgs, reply, { reasoning: reasoning, elapsed: elapsed });
                // 流结束也遵守 sticky，不抢用户的滚动位置
                _autoFollowDeepScroll();
                if (sendBtn) sendBtn.disabled = false;
            }
        };

        var qnaChain = (_currentData && Array.isArray(_currentData.chain)) ? _currentData.chain : [];
        var streamOpts = { reasoning: useReasoning };
        var stream = _currentData && _currentData.scope === 'learning_path'
            ? MApi.sendLearningConceptQNAStream(_currentData.path_id, _currentData.item_id, q, apiHistory, handlers, streamOpts)
            : MApi.sendQNAStream(_currentKeyword, q, apiHistory, handlers, qnaChain, streamOpts);

        stream.catch(function (err) {
            if (renderTimer) { clearTimeout(renderTimer); renderTimer = null; }
            _replaceLastDeepQnaMsg(qnaMsgs, '回答失败: ' + (err.message || '未知错误'));
            if (sendBtn) sendBtn.disabled = false;
        });

        // 用户主动发送新消息时强制滚到底并重置 sticky，确保新气泡可见
        _forceScrollDeepToBottom();
        setTimeout(_forceScrollDeepToBottom, 100);
    }

    /**
     * 切换"历史追问"区块的展开/收起。首次展开时从后端拉取当前用户对该概念的全部追问记录。
     *
     * @param {HTMLElement} container - 历史区容器（深度解析 sheet scroll 内的一个 div）
     * @param {HTMLButtonElement} btn - 历史按钮（用于切换文案）
     */
    function _toggleDeepQnaHistory(container, btn) {
        if (!container) return;
        if (container.style.display !== 'none') {
            container.style.display = 'none';
            if (btn) btn.textContent = '\ud83d\udcdc \u5386\u53f2';
            return;
        }

        container.style.display = '';
        if (btn) btn.textContent = '\ud83d\udcdc \u6536\u8d77\u5386\u53f2';

        // 首次展开或上次加载失败时拉取；成功后会写入 data-loaded=1
        if (container.getAttribute('data-loaded') === '1') return;

        container.innerHTML =
            '<div class="m-deep-sheet__qna-history__title">\ud83d\udcdc \u5386\u53f2\u8ffd\u95ee</div>' +
            '<div class="m-deep-sheet__qna-history__body m-deep-sheet__qna-history__body--loading">\u52a0\u8f7d\u4e2d...</div>';

        var histChain = (_currentData && Array.isArray(_currentData.chain)) ? _currentData.chain : [];
        var historyRequest = _currentData && _currentData.scope === 'learning_path'
            ? MApi.getLearningConceptQNAHistory(_currentData.path_id, _currentData.item_id)
            : MApi.getQNAHistory(_currentKeyword, histChain);

        historyRequest.then(function (data) {
            _renderDeepQnaHistory(container, (data && data.history) || []);
            container.setAttribute('data-loaded', '1');
        }).catch(function (err) {
            container.innerHTML =
                '<div class="m-deep-sheet__qna-history__title">\ud83d\udcdc \u5386\u53f2\u8ffd\u95ee</div>' +
                '<div class="m-deep-sheet__qna-history__body m-deep-sheet__qna-history__body--error">\u52a0\u8f7d\u5931\u8d25\uff1a' + _esc(err.message || '未知错误') + '</div>';
        });
    }

    /**
     * 将历史消息数组渲染为只读的对话气泡列表。
     *
     * @param {HTMLElement} container - 历史区容器
     * @param {Array<{role:string,content:string,created_at?:string}>} messages
     */
    function _renderDeepQnaHistory(container, messages) {
        if (!container) return;
        var html = '<div class="m-deep-sheet__qna-history__title">\ud83d\udcdc \u5386\u53f2\u8ffd\u95ee</div>';

        if (!messages || messages.length === 0) {
            html += '<div class="m-deep-sheet__qna-history__empty">\u4f60\u8fd8\u6ca1\u5bf9\u8fd9\u4e2a\u6982\u5ff5\u63d0\u8fc7\u95ee\u3002</div>';
            container.innerHTML = html;
            return;
        }

        html += '<div class="m-deep-sheet__qna-history__body">';
        messages.forEach(function (msg) {
            var role = msg.role === 'assistant' ? 'ai' : 'user';
            var content = msg.content || '';
            var rendered;
            if (role === 'ai' && window.AppMarkdown) {
                rendered = AppMarkdown.render(content);
            } else {
                rendered = _esc(content);
            }
            html += '<div class="m-qna__msg m-qna__msg--' + role + '">' +
                        '<div class="m-qna__bubble' + (role === 'ai' ? ' m-markdown-body' : '') + '">' + rendered + '</div>' +
                    '</div>';
        });
        html += '</div>';

        container.innerHTML = html;
    }

    function _appendDeepQnaMsg(container, role, text, opts) {
        if (!container) return;
        var div = document.createElement('div');
        div.className = 'm-qna__msg m-qna__msg--' + role;
        var bubble = document.createElement('div');
        bubble.className = 'm-qna__bubble';

        if (role === 'ai') {
            // AI 气泡一次性建好结构：思考面板（可选）+ stable/tail 流式容器
            // 这样 _streamRenderLastQna 后续 query 到 stable/tail 直接复用，不会 wipe 思考面板。
            var thinkingHtml = '';
            if (opts && opts.withThinking) {
                thinkingHtml =
                    '<details class="m-qna__thinking" open>' +
                      '<summary class="m-qna__thinking-summary">' + M_LIGHTBULB_SVG + '<span class="m-qna__thinking-text">思考中</span><span class="m-qna__thinking-spinner"></span></summary>' +
                      '<pre class="m-qna__thinking-content"></pre>' +
                    '</details>';
            }
            bubble.classList.add('m-markdown-body');
            bubble.innerHTML = thinkingHtml + '<div class="m-qna__stable"></div><div class="m-qna__tail"></div>';
            // placeholder（如"思考中..."）放到 tail 里
            var tail = bubble.querySelector('.m-qna__tail');
            if (tail) tail.textContent = text;
        } else {
            bubble.textContent = text;
        }

        div.appendChild(bubble);
        container.appendChild(div);
    }

    function _appendThinkingToLastQna(container, text) {
        if (!container) return;
        var msgs = container.querySelectorAll('.m-qna__msg--ai');
        if (!msgs.length) return;
        var last = msgs[msgs.length - 1];
        var details = last.querySelector('.m-qna__thinking');
        if (!details) {
            // 迟创建思考面板（用户未开启但后端仍返回了 reasoning）
            details = document.createElement('details');
            details.className = 'm-qna__thinking';
            details.open = true;
            details.innerHTML =
                '<summary class="m-qna__thinking-summary">' + M_LIGHTBULB_SVG + '<span class="m-qna__thinking-text">思考中</span><span class="m-qna__thinking-spinner"></span></summary>' +
                '<pre class="m-qna__thinking-content"></pre>';
            var bubble0 = last.querySelector('.m-qna__bubble');
            if (bubble0) bubble0.insertBefore(details, bubble0.firstChild);
        }
        var pre = details.querySelector('.m-qna__thinking-content');
        if (pre) pre.textContent = text;
    }

    function _replaceLastDeepQnaMsg(container, text, opts) {
        if (!container) return;
        var msgs = container.querySelectorAll('.m-qna__msg');
        if (!msgs.length) return;
        var last = msgs[msgs.length - 1];
        var bubble = last.querySelector('.m-qna__bubble');
        if (!bubble) return;

        // 保留思考面板（如有 reasoning）重建为“已思考 N 秒”折叠态
        var thinkingHtml = '';
        var reasoning = opts && opts.reasoning ? String(opts.reasoning) : '';
        if (reasoning && last.classList.contains('m-qna__msg--ai')) {
            var elapsed = (opts && opts.elapsed) || 0;
            var summary = elapsed > 0 ? ('已思考 ' + elapsed + ' 秒') : '思考过程';
            thinkingHtml =
                '<details class="m-qna__thinking is-done">' +
                  '<summary class="m-qna__thinking-summary">' + M_LIGHTBULB_SVG + '<span class="m-qna__thinking-text">' + _esc(summary) + '</span></summary>' +
                  '<pre class="m-qna__thinking-content">' + _esc(reasoning) + '</pre>' +
                '</details>';
        }

        if (last.classList.contains('m-qna__msg--ai') && window.AppMarkdown) {
            bubble.classList.add('m-markdown-body');
            bubble.innerHTML = thinkingHtml + AppMarkdown.render(text);
        } else {
            bubble.textContent = text;
        }
    }

    /**
     * 流式渲染最后一条 AI 消息：按最后一个 \n\n 划分 stable/tail。
     * - stable：已稳定的段落，仅变化时走 markdown 渲染一次
     * - tail：当前未结束的段（包括未完成表格）走 plain text，避免反复重建 DOM
     */
    function _streamRenderLastQna(container, text) {
        if (!container) return;
        var msgs = container.querySelectorAll('.m-qna__msg');
        if (!msgs.length) return;
        var last = msgs[msgs.length - 1];
        if (!last.classList.contains('m-qna__msg--ai')) {
            // 非 AI 消息不需要 markdown
            var b0 = last.querySelector('.m-qna__bubble');
            if (b0) b0.textContent = text;
            return;
        }
        var bubble = last.querySelector('.m-qna__bubble');
        if (!bubble) return;

        // 首次进入流式：安装 stable/tail 子容器
        var stableEl = bubble.querySelector('.m-qna__stable');
        var tailEl = bubble.querySelector('.m-qna__tail');
        if (!stableEl || !tailEl) {
            bubble.classList.add('m-markdown-body');
            bubble.innerHTML = '<div class="m-qna__stable"></div><div class="m-qna__tail"></div>';
            stableEl = bubble.querySelector('.m-qna__stable');
            tailEl = bubble.querySelector('.m-qna__tail');
        }

        var lastBoundary = text.lastIndexOf('\n\n');
        var stableText, tailText;
        if (lastBoundary === -1) {
            stableText = '';
            tailText = text;
        } else {
            stableText = text.slice(0, lastBoundary);
            tailText = text.slice(lastBoundary + 2);
        }

        if (stableText !== bubble._lastStableText) {
            bubble._lastStableText = stableText;
            if (stableText && window.AppMarkdown) {
                stableEl.innerHTML = AppMarkdown.render(stableText);
            } else if (stableText) {
                stableEl.textContent = stableText;
            } else {
                stableEl.innerHTML = '';
            }
        }
        if (tailText !== tailEl.textContent) {
            tailEl.textContent = tailText;
        }
    }

    function _checkNoteExists() {
        if (!MAuth.isLoggedIn()) return;
        MApi.getNote(_currentKeyword).then(function (data) {
            if (data && data.has_note) {
                var btn = document.getElementById('concept-note-btn');
                if (btn) btn.classList.add('m-concept__note-btn--has-note');
            }
        }).catch(function () {});
    }

    function _openNote() {
        var noteSection = document.getElementById('concept-note');
        var noteBtn = document.getElementById('concept-note-btn');
        if (!noteSection) return;

        // 已打开则不重复加载
        if (noteSection.classList.contains('m-note--visible')) return;

        noteSection.classList.add('m-note--visible');
        if (noteBtn) noteBtn.classList.add('m-concept__note-btn--active');

        var textarea = document.getElementById('note-textarea');
        var hint = document.getElementById('note-hint');
        if (hint) hint.textContent = '加载中...';

        MApi.getNote(_currentKeyword).then(function (data) {
            if (data && data.has_note && data.note && data.note.note_content) {
                if (textarea) textarea.value = data.note.note_content;
                if (hint) hint.textContent = '已保存';
            } else {
                if (hint) hint.textContent = '尚未记录';
            }
            if (textarea) textarea.focus();
        }).catch(function () {
            if (hint) hint.textContent = '加载失败';
        });
    }

    function _saveNote() {
        var textarea = document.getElementById('note-textarea');
        var saveBtn = document.getElementById('note-save');
        var hint = document.getElementById('note-hint');
        if (!textarea) return;

        var content = textarea.value;
        if (saveBtn) saveBtn.disabled = true;
        if (hint) hint.textContent = '保存中...';

        MApi.saveNote(_currentKeyword, content).then(function () {
            if (hint) hint.textContent = '已保存 ✓';
            if (saveBtn) saveBtn.disabled = false;
            var noteBtn = document.getElementById('concept-note-btn');
            if (noteBtn) noteBtn.classList.add('m-concept__note-btn--has-note');
        }).catch(function (err) {
            if (hint) hint.textContent = '保存失败';
            if (saveBtn) saveBtn.disabled = false;
            MToast.show(err.message || '保存失败', 'error');
        });
    }

    function _esc(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    window.MConceptPanel = {
        init: init,
        open: open,
        explore: explore,
        openLearning: openLearning
    };
})();
