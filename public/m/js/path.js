/**
 * 学习路径页
 */
(function () {
    'use strict';

    var _page = null;
    var _detailPage = null;

    // 当前打开的路径详情信息（用于实时更新列表计数）
    var _currentPathId = null;
    var _currentPathKeywords = {};  // {keyword: true}
    var _currentPathLearned = {};   // {keyword: true} 已标绿（防重复计数）
    var _currentPathDetail = null;

    function init() {
        _page = document.getElementById('page-path');
        _detailPage = document.getElementById('page-path-detail');

        window.addEventListener('m-page-show', function (e) {
            if (e.detail.pageId === 'page-path') _loadList();
            if (e.detail.pageId === 'page-path-detail') _loadDetail(e.detail.params);
        });

        window.addEventListener('m-path-saved', function () {
            _loadList();
        });

        window.addEventListener('m-path-open-detail', function (e) {
            var id = e.detail && e.detail.id;
            if (id) _loadDetail({ id: id });
        });

        // 概念被查看时，立即更新详情页小圆点 + 列表计数
        window.addEventListener('m-concept-viewed', function (e) {
            var kw = e.detail && e.detail.keyword;
            if (!kw) return;

            // 1. 详情页小圆点变绿
            var dot = _detailPage.querySelector('.m-timeline__dot[data-keyword="' + kw + '"]');
            if (dot) dot.classList.add('m-timeline__dot--done');

            // 2. 如果该关键词属于当前路径且之前未计数，更新列表中的计数显示
            if (_currentPathId && _currentPathKeywords[kw] && !_currentPathLearned[kw]) {
                _currentPathLearned[kw] = true;
                _updateListItemCount(_currentPathId);
            }
        });
    }

    /** 更新列表页中指定路径的"已学/总数"显示 */
    function _updateListItemCount(pathId) {
        var listItem = _page.querySelector('.m-path-item[data-id="' + pathId + '"]');
        if (!listItem) return;

        var learnedCount = Object.keys(_currentPathLearned).length;
        var totalCount = Object.keys(_currentPathKeywords).length;
        var pct = totalCount > 0 ? Math.round((learnedCount / totalCount) * 100) : 0;

        var meta = listItem.querySelector('.m-path-item__meta');
        if (meta) {
            // 只替换"X/Y 步"部分，保留后面的日期
            meta.textContent = meta.textContent.replace(/\d+\/\d+\s*步/, learnedCount + '/' + totalCount + ' 步');
        }
        var bar = listItem.querySelector('.m-path-item__progress-bar');
        if (bar) bar.style.width = pct + '%';
    }

    function _loadList() {
        _page.innerHTML =
            '<div class="m-push-header">' +
                '<button class="m-push-header__back" id="path-back">' +
                    '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>' +
                '</button>' +
                '<span class="m-push-header__title">学习规划</span>' +
                '<div class="m-push-header__actions">' +
                    '<button class="m-push-header__home" id="path-home" title="返回主页">' +
                        '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>' +
                    '</button>' +
                '</div>' +
            '</div>' +
            '<div id="path-drafts"></div>' +
            '<div class="m-list" id="path-list"><div class="m-loading-full"><span class="m-spinner"></span> 加载中...</div></div>';

        document.getElementById('path-back').addEventListener('click', function () { MRouter.pop(); });
        document.getElementById('path-home').addEventListener('click', function () { MRouter.popToRoot(); });

        MApi.getPathList().then(function (data) {
            var paths = (data && data.paths) || [];
            _renderPathList(paths);
            _addFab();
        }).catch(function (err) {
            document.getElementById('path-list').innerHTML =
                '<div class="m-list__empty">' + (err.message || '加载失败') + '</div>';
        });

        // 并行拉取草稿
        MApi.listPathDrafts().then(function (data) {
            var drafts = (data && data.drafts) || [];
            _renderDraftList(drafts);
        }).catch(function (err) {
            // 草稿不影响主列表展示
            _renderDraftList([]);
        });
    }

    function _renderDraftList(drafts) {
        var box = document.getElementById('path-drafts');
        if (!box) return;
        if (!drafts || drafts.length === 0) {
            box.innerHTML = '';
            box.classList.remove('m-path-drafts--expanded');
            return;
        }
        // 保留上次的展开状态
        var expanded = box.classList.contains('m-path-drafts--expanded');
        var cardsHtml = '';
        for (var i = 0; i < drafts.length; i++) {
            var d = drafts[i];
            var modeText = d.mode === 'ultra_detail' ? '超详细' : '普通';
            var pathBadge = d.has_path_data ? '<span class="m-path-draft__pathbadge">已生成方案</span>' : '';
            var daysIdle = parseInt(d.days_idle || 0, 10);
            var expiryBadge = '';
            if (daysIdle >= 5) {
                var leftDays = Math.max(0, 7 - daysIdle);
                expiryBadge = '<span class="m-path-draft__expiry">距清理 ' + leftDays + ' 天</span>';
            }
            var aiSnippet = d.last_ai_reply
                ? '<div class="m-path-draft__ai">AI 上次说：' + _esc(d.last_ai_reply) + '</div>'
                : '';
            var pathTitleLine = d.path_title
                ? '<div class="m-path-draft__pathline">📋 ' + _esc(d.path_title) + '</div>'
                : '';

            cardsHtml +=
                '<div class="m-path-draft" data-session-id="' + d.id + '">' +
                    '<div class="m-path-draft__header">' +
                        '<span class="m-path-draft__title">' + _esc(d.title || '未命名草稿') + '</span>' +
                        '<span class="m-path-draft__time">' + _formatRelativeTime(d.updated_at) + '</span>' +
                    '</div>' +
                    '<div class="m-path-draft__meta">' +
                        '<span class="m-path-draft__mode">' + modeText + '</span> · ' +
                        (d.message_count || 0) + ' 条对话 ' + pathBadge + expiryBadge +
                    '</div>' +
                    (d.preview ? '<div class="m-path-draft__preview">你：' + _esc(d.preview) + '</div>' : '') +
                    aiSnippet +
                    pathTitleLine +
                    '<div class="m-path-draft__actions">' +
                        '<button class="m-path-draft__btn m-path-draft__btn--primary" data-action="resume">继续探讨</button>' +
                        '<button class="m-path-draft__btn m-path-draft__btn--danger" data-action="delete">删除</button>' +
                    '</div>' +
                '</div>';
        }

        var iconSvg = '<svg class="m-path-drafts__entry-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
                '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>' +
                '<line x1="7" y1="9" x2="17" y2="9"/>' +
                '<line x1="7" y1="13" x2="13" y2="13"/>' +
            '</svg>';
        var arrowSvg = '<svg class="m-path-drafts__entry-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
                '<polyline points="6 9 12 15 18 9"/>' +
            '</svg>';
        var html =
            '<button type="button" class="m-path-drafts__entry" id="m-path-drafts-entry" aria-expanded="' + (expanded ? 'true' : 'false') + '">' +
                iconSvg +
                '<span class="m-path-drafts__entry-text">未完成的探讨</span>' +
                '<span class="m-path-drafts__entry-count">' + drafts.length + '</span>' +
                arrowSvg +
            '</button>' +
            '<div class="m-path-drafts__panel">' + cardsHtml + '</div>';

        box.innerHTML = html;
        if (expanded) {
            box.classList.add('m-path-drafts--expanded');
        } else {
            box.classList.remove('m-path-drafts--expanded');
        }

        var entryBtn = box.querySelector('#m-path-drafts-entry');
        if (entryBtn) {
            entryBtn.addEventListener('click', function () {
                var nowExpanded = box.classList.toggle('m-path-drafts--expanded');
                entryBtn.setAttribute('aria-expanded', nowExpanded ? 'true' : 'false');
            });
        }

        var cards = box.querySelectorAll('.m-path-draft');
        for (var j = 0; j < cards.length; j++) {
            (function (card) {
                var sid = parseInt(card.getAttribute('data-session-id') || '0', 10);
                card.querySelector('[data-action="resume"]').addEventListener('click', function (e) {
                    e.stopPropagation();
                    _resumeDraft(sid);
                });
                card.querySelector('[data-action="delete"]').addEventListener('click', function (e) {
                    e.stopPropagation();
                    _handleDeleteDraft(sid, card);
                });
                card.addEventListener('click', function () {
                    _resumeDraft(sid);
                });
            })(cards[j]);
        }
    }

    function _resumeDraft(sessionId) {
        if (!sessionId) return;
        MApi.getPathDraft(sessionId).then(function (data) {
            var draft = (data && data.draft) || null;
            if (!draft) {
                MToast.show('草稿不存在或已被删除', 'error');
                return;
            }
            MPathCreate.openDraft(draft);
        }).catch(function (err) {
            MToast.show((err && err.message) || '加载草稿失败', 'error');
        });
    }

    function _handleDeleteDraft(sessionId, card) {
        if (!sessionId) return;
        if (!window.confirm('确定要删除这条草稿对话吗？此操作不可恢复。')) return;

        MApi.deletePathDraft(sessionId).then(function () {
            if (card && card.parentNode) {
                card.parentNode.removeChild(card);
            }
            // 重新拉一次保证 title 计数同步
            MApi.listPathDrafts().then(function (data) {
                _renderDraftList((data && data.drafts) || []);
            }).catch(function () {});
        }).catch(function (err) {
            MToast.show((err && err.message) || '删除失败', 'error');
        });
    }

    /** 添加新建路径 FAB 按钮 */
    function _addFab() {
        var existing = _page.querySelector('.m-fab');
        if (existing) existing.remove();
        var fab = document.createElement('button');
        fab.className = 'm-fab';
        fab.title = '新建学习路径';
        fab.innerHTML = '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="12" y1="5" x2="12" y2="19"/><line x1="5" y1="12" x2="19" y2="12"/></svg>';
        fab.addEventListener('click', function () {
            MPathCreate.open('');
        });
        _page.appendChild(fab);
    }

    function _renderPathList(paths) {
        var list = document.getElementById('path-list');
        if (!list) return;

        if (paths.length === 0) {
            list.innerHTML = '<div class="m-list__empty">暂无学习路径<br>在概念面板中可以基于概念创建学习路径</div>';
            return;
        }

        list.innerHTML = paths.map(function (p) {
            var total = p.item_count || 0;
            var done = p.learned_count || 0;
            var pct = total > 0 ? Math.round((done / total) * 100) : 0;
            var typeText = _isUltraDetailPath(p) ? '超详细版 · ' : '';
            return '<div class="m-path-item" data-id="' + p.id + '">' +
                '<div class="m-path-item__title">' + _esc(p.title || '未命名路径') + '</div>' +
                '<div class="m-path-item__meta">' + typeText + done + '/' + total + ' 步 · ' + _esc(p.created_at || '') + '</div>' +
                '<div class="m-path-item__progress"><div class="m-path-item__progress-bar" style="width:' + pct + '%"></div></div>' +
            '</div>';
        }).join('');

        var items = list.querySelectorAll('.m-path-item');
        for (var i = 0; i < items.length; i++) {
            items[i].addEventListener('click', function () {
                var id = this.getAttribute('data-id');
                MRouter.push('page-path-detail', { id: id });
            });
        }
    }

    function _loadDetail(params) {
        if (!params || !params.id) return;
        _currentPathId = params.id;

        _detailPage.innerHTML =
            '<div class="m-push-header">' +
                '<button class="m-push-header__back" id="pathd-back">' +
                    '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>' +
                '</button>' +
                '<span class="m-push-header__title">路径详情</span>' +
                '<div class="m-push-header__actions">' +
                    '<button class="m-push-header__home" id="pathd-home" title="返回主页">' +
                        '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>' +
                    '</button>' +
                '</div>' +
            '</div>' +
            '<div id="pathd-content"><div class="m-loading-full"><span class="m-spinner"></span> 加载中...</div></div>';

        document.getElementById('pathd-back').addEventListener('click', function () { MRouter.pop(); });
        document.getElementById('pathd-home').addEventListener('click', function () { MRouter.popToRoot(); });

        MApi.getPathDetail(params.id).then(function (data) {
            _renderDetail(data);
        }).catch(function (err) {
            document.getElementById('pathd-content').innerHTML =
                '<div class="m-list__empty">' + (err.message || '加载失败') + '</div>';
        });
    }

    function _renderDetail(data) {
        var content = document.getElementById('pathd-content');
        if (!content) return;

        var items = data.items || data.steps || [];
        _currentPathDetail = data;
        var learnedSet = {};
        (data.learned_keywords || []).forEach(function (k) { learnedSet[k] = true; });
        var learnedItemSet = {};
        (data.learned_item_ids || []).forEach(function (id) { learnedItemSet[String(id)] = true; });

        // 填充当前路径追踪状态
        _currentPathKeywords = {};
        _currentPathLearned = {};
        items.forEach(function (step) {
            var kw = step.keyword || step.name || '';
            var itemId = step.id || step.item_id || '';
            if (kw) {
                _currentPathKeywords[kw] = true;
                if (learnedSet[kw] || learnedItemSet[String(itemId)]) _currentPathLearned[kw] = true;
            }
        });

        if (items.length === 0) {
            content.innerHTML = '<div class="m-list__empty">暂无步骤</div>';
            return;
        }

        var total = items.length;
        var done = Object.keys(_currentPathLearned).length;
        var pct = total > 0 ? Math.round((done / total) * 100) : 0;
        var typeText = _isUltraDetailPath(data) ? '超详细版' : '普通版';
        var actionHtml = _buildDetailActionHtml(data);
        var html = '<div class="m-path-detail-card">' +
            '<div class="m-path-detail-card__badge">' + typeText + '</div>' +
            '<div class="m-path-detail-card__title">' + _esc(data.title || '未命名路径') + '</div>' +
            (data.goal ? '<div class="m-path-detail-card__goal">' + _esc(data.goal) + '</div>' : '') +
            '<div class="m-path-detail-card__meta">' + done + '/' + total + ' 步已学 · ' + _esc(data.estimated_time || '用时待定') + '</div>' +
            '<div class="m-path-detail-card__progress"><div class="m-path-detail-card__progress-bar" style="width:' + pct + '%"></div></div>' +
            actionHtml +
        '</div>';
        html += '<div class="m-timeline">';
        items.forEach(function (step, idx) {
            var kw = step.keyword || step.name || '';
            var itemId = step.id || step.item_id || '';
            var reason = step.reason || step.description || '';
            var isDone = learnedSet[kw] || learnedItemSet[String(itemId)] || false;
            var isLast = idx === items.length - 1;

            html += '<div class="m-timeline__step">' +
                '<div class="m-timeline__dot-col">' +
                    '<div class="m-timeline__dot' + (isDone ? ' m-timeline__dot--done' : '') + '" data-keyword="' + _esc(kw) + '"></div>' +
                    (!isLast ? '<div class="m-timeline__line"></div>' : '') +
                '</div>' +
                '<div class="m-timeline__content" data-keyword="' + _esc(kw) + '" data-item-id="' + _esc(itemId) + '">' +
                    '<div class="m-timeline__step-name">' + _esc(kw) + '</div>' +
                    (reason ? '<div class="m-timeline__step-reason">' + _esc(reason) + '</div>' : '') +
                '</div>' +
            '</div>';
        });
        html += '</div>';

        content.innerHTML = html;

        var stepEls = content.querySelectorAll('.m-timeline__content');
        for (var i = 0; i < stepEls.length; i++) {
            stepEls[i].addEventListener('click', function () {
                var kw = this.getAttribute('data-keyword');
                var itemId = this.getAttribute('data-item-id');
                if (kw && itemId) MConceptPanel.openLearning(_currentPathId, itemId);
                else if (kw) MConceptPanel.open(kw);
            });
        }

        var actionBtns = content.querySelectorAll('.m-path-detail-action');
        for (var a = 0; a < actionBtns.length; a++) {
            actionBtns[a].addEventListener('click', function () {
                var action = this.getAttribute('data-action') || '';
                var pathId = this.getAttribute('data-path-id') || '';
                if (action === 'view' && pathId) {
                    MRouter.push('page-path-detail', { id: pathId });
                } else if (action === 'generate' && _currentPathDetail) {
                    var sourcePath = Object.assign({}, _currentPathDetail);
                    sourcePath.id = sourcePath.id || _currentPathId;
                    MPathCreate.openUltra(sourcePath);
                } else if (action === 'delete') {
                    _handleDeletePath();
                }
            });
        }
    }

    function _handleDeletePath() {
        if (!_currentPathId) return;
        if (!window.confirm('确定要删除这条学习路径吗？此操作不可恢复。')) return;

        var btn = _detailPage.querySelector('.m-path-detail-action[data-action="delete"]');
        if (btn) {
            btn.disabled = true;
            btn.textContent = '正在删除...';
        }

        MApi.deletePath(_currentPathId).then(function () {
            // 通知列表刷新并返回列表页
            window.dispatchEvent(new CustomEvent('m-path-saved'));
            if (typeof MRouter !== 'undefined' && MRouter.pop) {
                MRouter.pop();
            }
        }).catch(function (err) {
            if (btn) {
                btn.disabled = false;
                btn.textContent = '删除此规划';
            }
            window.alert('删除失败：' + ((err && err.message) || '未知错误'));
        });
    }

    function _buildDetailActionHtml(data) {
        var primary = '';
        if (_isUltraDetailPath(data)) {
            if (data.parent_path_id) {
                primary = '<button class="m-path-detail-action" data-action="view" data-path-id="' + _esc(data.parent_path_id) + '">查看普通版</button>';
            }
        } else if (data.ultra_detail_path && data.ultra_detail_path.id) {
            primary = '<button class="m-path-detail-action" data-action="view" data-path-id="' + _esc(data.ultra_detail_path.id) + '">查看超详细版</button>';
        } else {
            primary = '<button class="m-path-detail-action" data-action="generate">生成超详细规划</button>';
        }

        var del = '<button class="m-path-detail-action m-path-detail-action--danger" data-action="delete">删除此规划</button>';
        return primary + del;
    }

    function _isUltraDetailPath(path) {
        return !!path && (path.path_type === 'ultra_detail' || !!path.parent_path_id);
    }

    function _formatRelativeTime(dateStr) {
        if (!dateStr) return '';
        try {
            var d = new Date(String(dateStr).replace(' ', 'T'));
            if (isNaN(d.getTime())) return dateStr;
            var diff = Date.now() - d.getTime();
            if (diff < 60 * 1000) return '刚刚';
            if (diff < 3600 * 1000) return Math.floor(diff / 60000) + ' 分钟前';
            if (diff < 24 * 3600 * 1000) return Math.floor(diff / 3600000) + ' 小时前';
            if (diff < 30 * 24 * 3600 * 1000) return Math.floor(diff / 86400000) + ' 天前';
            return d.getFullYear() + '-' +
                String(d.getMonth() + 1).padStart(2, '0') + '-' +
                String(d.getDate()).padStart(2, '0');
        } catch (e) {
            return dateStr;
        }
    }

    function _esc(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    window.MPath = { init: init };
})();
