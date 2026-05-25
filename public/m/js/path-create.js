/**
 * 学习路径新建 - 聊天式创建 UI
 */
(function () {
    'use strict';

    var _page = null;
    var _chatHistory = [];
    var _pathData = null;
    var _userRound = 0;   // 仅用于本地展示（"你已提问 n 次"），不再作为上限
    var _mode = 'standard';
    var _sourcePathId = 0;
    var _sourcePathTitle = '';
    var _sessionId = 0;
    var _planningProgressTimer = null;
    var _abortCtrl = null;  // 在途 pathChat/confirmPath 的 AbortController

    function init() {
        _page = document.getElementById('page-path-create');

        window.addEventListener('m-page-show', function (e) {
            if (e.detail.pageId === 'page-path-create') {
                _startSession(e.detail.params);
            }
        });
    }

    function open(contextKeyword) {
        MRouter.push('page-path-create', { contextKeyword: contextKeyword || '' });
    }

    function openDraft(draft) {
        if (!draft || !draft.id) return;
        MRouter.push('page-path-create', {
            draft: draft
        });
    }

    function openUltra(sourcePath) {
        sourcePath = sourcePath || {};
        var sourcePathId = parseInt(sourcePath.id || sourcePath.path_id || 0, 10);
        if (!sourcePathId) {
            MToast.show('缺少原学习路径 ID，无法生成超详细规划', 'error');
            return;
        }
        MRouter.push('page-path-create', {
            mode: 'ultra_detail',
            sourcePathId: sourcePathId,
            sourcePathTitle: sourcePath.title || ''
        });
    }

    function _startSession(params) {
        _stopPlanningProgress();
        _abortInFlight();
        _chatHistory = [];
        _pathData = null;
        _userRound = 0;
        _sessionId = 0;

        // 从草稿恢复对话
        var draft = params && params.draft;
        if (draft && draft.id) {
            _restoreFromDraft(draft);
            return;
        }

        _mode = (params && params.mode) === 'ultra_detail' ? 'ultra_detail' : 'standard';
        _sourcePathId = parseInt((params && params.sourcePathId) || 0, 10);
        _sourcePathTitle = (params && params.sourcePathTitle) || '';
        _render();

        var ctx = (params && params.contextKeyword) || '';
        var greeting = _mode === 'ultra_detail'
            ? '我会把「' + (_sourcePathTitle || '当前学习路线') + '」深化为超详细学习路径，拆成一个小点一个小点的认知阶梯。'
            : (ctx
            ? '你好！我看到你刚刚在探索「' + ctx + '」，想基于这个主题来规划学习路径吗？你可以告诉我你的学习目标，或者让我帮你设计一条从基础到深入的路径。'
            : '你好！我来帮你制定一条个性化的学习路径。请告诉我：\n\n1. 你想学习的主题或领域是什么？\n2. 你目前的基础如何？\n3. 希望达到什么程度？');

        _appendMsg('ai', greeting);

        if (_mode === 'ultra_detail' && _sourcePathId > 0) {
            setTimeout(function () {
                _sendMessage('请把当前学习路线深化为超详细学习路径，拆成一个小点一个小点的认知阶梯。');
            }, 300);
        } else if (_mode === 'ultra_detail') {
            _appendMsg('ai', '缺少原学习路径 ID，无法自动生成超详细规划。请返回路径详情页后重试。');
        }
    }

    /**
     * 从草稿恢复会话状态。
     * draft = { id, mode, source_path_id, title, messages, path_data }
     */
    function _restoreFromDraft(draft) {
        _mode = draft.mode === 'ultra_detail' ? 'ultra_detail' : 'standard';
        _sourcePathId = parseInt(draft.source_path_id || 0, 10);
        _sourcePathTitle = draft.title || '';
        _sessionId = parseInt(draft.id || 0, 10);
        _pathData = draft.path_data || null;
        if (_pathData && _mode === 'ultra_detail') {
            _pathData.path_type = 'ultra_detail';
            _pathData.parent_path_id = _sourcePathId;
        }

        _render();

        var msgs = Array.isArray(draft.messages) ? draft.messages : [];
        for (var i = 0; i < msgs.length; i++) {
            var m = msgs[i];
            var role = (m.role === 'assistant') ? 'ai' : 'user';
            var text = String(m.content || '');
            if (role === 'ai') {
                text = text.replace(/<path_json>[\s\S]*?<\/path_json>/gi, '').trim();
                text = text.replace(/\[\s*\{[\s\S]*?"keyword"[\s\S]*?\}\s*\]/g, '').trim();
                if (!text) text = '（已生成方案）';
            }
            _chatHistory.push({ role: m.role === 'user' ? 'user' : 'ai', text: String(m.content || '') });
            _appendMsg(role, text);
        }
        _userRound = _chatHistory.filter(function (x) { return x.role === 'user'; }).length;
        _updateRoundHint();
        _setInputEnabled(true);

        // 如果草稿中已有 path_data，让用户能看到 sheet
        if (_pathData) {
            // 不自动弹出，留个“查看方案” chip
            var chipArea = document.getElementById('pc-chip-area');
            if (chipArea) {
                chipArea.innerHTML = '<button class="m-path-create__auto-confirm-chip" id="pc-view-chip">查看上次生成的方案</button>';
                var btn = document.getElementById('pc-view-chip');
                if (btn) btn.addEventListener('click', _showSheet);
            }
        }
    }

    function _render() {
        _page.innerHTML =
            '<div class="m-push-header">' +
                '<button class="m-push-header__back" id="pc-back">' +
                    '<svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><polyline points="15 18 9 12 15 6"/></svg>' +
                '</button>' +
                '<span class="m-push-header__title">' + (_mode === 'ultra_detail' ? '超详细规划' : '新建学习路径') + '</span>' +
                '<div class="m-push-header__actions">' +
                    '<button class="m-push-header__home" id="pc-home" title="返回主页">' +
                        '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M3 9l9-7 9 7v11a2 2 0 01-2 2H5a2 2 0 01-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>' +
                    '</button>' +
                '</div>' +
            '</div>' +
            '<div class="m-path-create">' +
                '<div class="m-path-create__messages" id="pc-messages"></div>' +
                '<div id="pc-chip-area"></div>' +
                '<div class="m-path-create__round-hint" id="pc-round-hint"></div>' +
                '<div class="m-path-create__bottom">' +
                    '<input class="m-path-create__input" id="pc-input" type="text" placeholder="输入你的想法..." />' +
                    '<button class="m-path-create__send" id="pc-send">' +
                        '<svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><line x1="22" y1="2" x2="11" y2="13"/><polygon points="22 2 15 22 11 13 2 9 22 2"/></svg>' +
                    '</button>' +
                '</div>' +
            '</div>';

        document.getElementById('pc-back').addEventListener('click', function () {
            _abortInFlight();
            MRouter.pop();
        });
        document.getElementById('pc-home').addEventListener('click', function () {
            _abortInFlight();
            MRouter.popToRoot();
        });

        var sendBtn = document.getElementById('pc-send');
        var input = document.getElementById('pc-input');
        sendBtn.addEventListener('click', _send);
        input.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') { e.preventDefault(); _send(); }
        });
    }

    function _send() {
        var input = document.getElementById('pc-input');
        var msg = input.value.trim();
        if (!msg) return;

        input.value = '';
        _sendMessage(msg);
    }

    function _sendMessage(msg) {
        _hideAutoConfirmChip();
        _userRound++;
        _appendMsg('user', msg);
        _appendMsg('ai', _getPlanningProgressText(0));
        _startPlanningProgress();
        _setInputEnabled(false);
        _updateRoundHint();

        var apiHistory = _chatHistory.map(function (m) {
            return { role: m.role === 'user' ? 'user' : 'assistant', content: m.text };
        });

        _abortInFlight();
        _abortCtrl = new AbortController();
        var localAbort = _abortCtrl;

        // 流式累积态
        var accumulated = '';
        var streamingStarted = false;
        var pathHandled = false;
        var lastRenderAt = 0;

        function applyPath(info) {
            if (!info || !info.path_data) return;
            var pd = info.path_data;
            if (!pd.items || pd.items.length === 0) return;
            if (_mode === 'ultra_detail') {
                pd.path_type = 'ultra_detail';
                pd.parent_path_id = _sourcePathId;
            }
            _pathData = pd;
            pathHandled = true;
            // 不立即弹 sheet，避免打断用户阅读流式回复；done 时再弹
        }

        MApi.pathChatStream({
            message: msg,
            history: apiHistory,
            context_keyword: '',
            mode: _mode,
            source_path_id: _sourcePathId,
            session_id: _sessionId,
            signal: localAbort.signal,
            onStart: function (info) {
                if (info && info.session_id) _sessionId = info.session_id;
            },
            onDelta: function (text) {
                if (!streamingStarted) {
                    streamingStarted = true;
                    _stopPlanningProgress();
                }
                accumulated += text;
                // 节流渲染：每 120ms 刷一次纯文本（不走 markdown，避免 path_json 标签 / 半截 code fence 报错）
                var now = Date.now();
                if (now - lastRenderAt < 120) return;
                lastRenderAt = now;
                var visible = accumulated.replace(/<path_json>[\s\S]*?(<\/path_json>|$)/gi, '').trim();
                if (visible) _replaceLastMsg(visible, /* asPlain */ true);
            },
            onPath: function (info) {
                applyPath(info);
            }
        }).then(function (data) {
            if (_abortCtrl === localAbort) _abortCtrl = null;
            _stopPlanningProgress();
            data = data || {};
            if (data.session_id) _sessionId = data.session_id;

            var rawReply = data.reply || accumulated;  // done 没带 reply 时用累积文本兜底
            var reply = rawReply.replace(/<path_json>[\s\S]*?<\/path_json>/gi, '').trim();
            reply = reply.replace(/\[\s*\{[\s\S]*?"keyword"[\s\S]*?\}\s*\]/g, '').trim();
            // 最终用 markdown 渲染定型
            _replaceLastMsg(reply || '收到，正在为你生成方案…', /* asPlain */ false);

            _chatHistory.push({ role: 'user', text: msg });
            _chatHistory.push({ role: 'ai', text: rawReply });

            // path_data 兜底：onPath 没触发但 done 带了
            if (!pathHandled) {
                var pathData = (data.path_data && data.path_data.items && data.path_data.items.length > 0)
                    ? data.path_data
                    : _extractPathDataFromText(rawReply);
                if (pathData) {
                    if (_mode === 'ultra_detail') {
                        pathData.path_type = 'ultra_detail';
                        pathData.parent_path_id = _sourcePathId;
                    }
                    _pathData = pathData;
                    pathHandled = true;
                }
            }

            if (pathHandled && _pathData) {
                _showSheet();
            } else if (_looksLikeConfirmationRequest(rawReply)) {
                _showAutoConfirmChip();
            }

            _setInputEnabled(true);
        }).catch(function (err) {
            if (_abortCtrl === localAbort) _abortCtrl = null;
            _stopPlanningProgress();
            // 用户主动 abort（返回上一页 / 切草稿）不弹错；保留已显示的累积文本作半成品
            if (err && err.code === 'ABORTED') {
                if (streamingStarted && accumulated) {
                    var partialVisible = accumulated.replace(/<path_json>[\s\S]*?(<\/path_json>|$)/gi, '').trim();
                    if (partialVisible) _replaceLastMsg(partialVisible, true);
                }
                return;
            }
            _replaceLastMsg('出错了：' + _formatError(err), false);
            _setInputEnabled(true);
        });
    }

    function _abortInFlight() {
        if (_abortCtrl) {
            try { _abortCtrl.abort(); } catch (e) {}
            _abortCtrl = null;
        }
    }

    function _showSheet() {
        var existing = _page.querySelector('.m-path-sheet');
        if (existing) existing.remove();
        if (!_pathData) return;

        var items = _pathData.items || [];
        var stepsHtml = items.map(function (item, idx) {
            return '<div class="m-path-sheet__step">' +
                '<div class="m-path-sheet__step-num">' + (idx + 1) + '</div>' +
                '<div class="m-path-sheet__step-body">' +
                    '<div class="m-path-sheet__step-kw">' + _esc(item.keyword) + '</div>' +
                    (item.reason ? '<div class="m-path-sheet__step-reason">' + _esc(item.reason) + '</div>' : '') +
                '</div>' +
            '</div>';
        }).join('');

        var sheet = document.createElement('div');
        sheet.className = 'm-path-sheet';
        sheet.innerHTML =
            '<div class="m-path-sheet__backdrop" id="pc-sheet-backdrop"></div>' +
            '<div class="m-path-sheet__panel">' +
                '<div class="m-path-sheet__handle"></div>' +
                '<div class="m-path-sheet__header">' +
                    '<div class="m-path-sheet__title">' + _esc(_pathData.title || '学习路径方案') + '</div>' +
                    (_pathData.goal ? '<div class="m-path-sheet__subtitle">' + _esc(_pathData.goal) + '</div>' : '') +
                '</div>' +
                '<div class="m-path-sheet__content">' + stepsHtml + '</div>' +
                '<div class="m-path-sheet__actions">' +
                    '<button class="m-path-sheet__btn-secondary" id="pc-sheet-continue">继续探讨</button>' +
                    '<button class="m-path-sheet__btn-primary" id="pc-sheet-confirm">✓ 确认方案</button>' +
                '</div>' +
            '</div>';

        _page.appendChild(sheet);

        // 触发动画
        requestAnimationFrame(function () { sheet.classList.add('m-path-sheet--open'); });

        document.getElementById('pc-sheet-confirm').addEventListener('click', _confirm);
        document.getElementById('pc-sheet-continue').addEventListener('click', _dismissSheet);
        document.getElementById('pc-sheet-backdrop').addEventListener('click', _dismissSheet);
    }

    function _dismissSheet() {
        var sheet = _page.querySelector('.m-path-sheet');
        if (sheet) {
            sheet.classList.remove('m-path-sheet--open');
            setTimeout(function () { if (sheet.parentNode) sheet.parentNode.removeChild(sheet); }, 300);
        }
        // 显示「查看方案」chip
        var chipArea = document.getElementById('pc-chip-area');
        if (chipArea && _pathData) {
            chipArea.innerHTML = '<button class="m-path-create__view-chip" id="pc-view-chip">' +
                '<svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="18" height="18" rx="2"/><line x1="9" y1="9" x2="15" y2="9"/><line x1="9" y1="12" x2="15" y2="12"/><line x1="9" y1="15" x2="12" y2="15"/></svg>' +
                '查看当前方案' +
            '</button>';
            document.getElementById('pc-view-chip').addEventListener('click', _showSheet);
        }
        _setInputEnabled(true);
        var input = document.getElementById('pc-input');
        if (input) input.focus();
    }

    function _confirm() {
        if (!_pathData) return;
        var btn = document.getElementById('pc-sheet-confirm');
        if (btn) btn.disabled = true;

        MApi.confirmPath(
            _pathData,
            _pathData.title || '我的学习路径',
            _pathData.goal || '',
            _pathData.path_type || _mode,
            _pathData.parent_path_id || _sourcePathId,
            _sessionId
        ).then(function (result) {
            _sessionId = 0;
            MToast.show('路径已保存！');
            window.dispatchEvent(new CustomEvent('m-path-saved'));
            MRouter.pop();
            if (_mode === 'ultra_detail' && result && result.path && result.path.id) {
                setTimeout(function () {
                    window.dispatchEvent(new CustomEvent('m-path-open-detail', { detail: { id: result.path.id } }));
                }, 80);
            }
        }).catch(function (err) {
            MToast.show(err.message || '保存失败', 'error');
            if (btn) btn.disabled = false;
        });
    }

    // ---- Sticky 自动滚动 ----
    // 用户在底部时自动跟随；上滑后停止；回到底部恢复。
    var _msgAtBottom = true;
    var STICKY_THRESHOLD_PX = 40;

    function _bindMsgScrollTracker() {
        var container = document.getElementById('pc-messages');
        if (!container || container.dataset.stickyBound === '1') return;
        container.dataset.stickyBound = '1';
        _msgAtBottom = true;  // 新容器默认认为在底部
        container.addEventListener('scroll', function () {
            var distance = container.scrollHeight - container.scrollTop - container.clientHeight;
            _msgAtBottom = distance <= STICKY_THRESHOLD_PX;
        }, { passive: true });
    }

    /** force=true 时无视用户位置强行拉到底（用户主动操作专用） */
    function _scrollMsgToBottom(force) {
        var container = document.getElementById('pc-messages');
        if (!container) return;
        if (force || _msgAtBottom) {
            container.scrollTop = container.scrollHeight;
            _msgAtBottom = true;
        }
    }

    function _appendMsg(role, text) {
        var container = document.getElementById('pc-messages');
        if (!container) return;
        _bindMsgScrollTracker();  // 第一次 append 时绑定监听
        var div = document.createElement('div');
        div.className = 'm-path-create__msg m-path-create__msg--' + role;
        var bubble = document.createElement('div');
        bubble.className = 'm-path-create__bubble';
        if (role === 'ai' && window.AppMarkdown) {
            bubble.classList.add('m-markdown-body');
            bubble.innerHTML = AppMarkdown.render(text);
        } else {
            bubble.textContent = text;
        }
        div.appendChild(bubble);
        container.appendChild(div);
        // 用户自己发的气泡：强制把视图拉回底部
        _scrollMsgToBottom(role === 'user');
    }

    function _replaceLastMsg(text, asPlain) {
        var container = document.getElementById('pc-messages');
        if (!container) return;
        var msgs = container.querySelectorAll('.m-path-create__msg');
        if (!msgs.length) return;
        var last = msgs[msgs.length - 1];
        var bubble = last.querySelector('.m-path-create__bubble');
        var isAi = last.classList.contains('m-path-create__msg--ai');
        if (isAi && !asPlain && window.AppMarkdown) {
            bubble.classList.add('m-markdown-body');
            bubble.innerHTML = AppMarkdown.render(text);
        } else {
            // 纯文本：流式中间态 / 错误提示等
            if (isAi) bubble.classList.remove('m-markdown-body');
            bubble.textContent = text;
        }
        // 流式更新 / 进度提示：仅在用户位于底部时跟随
        _scrollMsgToBottom(false);
    }

    function _startPlanningProgress() {
        _stopPlanningProgress();
        var startedAt = Date.now();
        _planningProgressTimer = setInterval(function () {
            _replaceLastMsg(_getPlanningProgressText(Date.now() - startedAt));
        }, 1000);
    }

    function _stopPlanningProgress() {
        if (_planningProgressTimer) {
            clearInterval(_planningProgressTimer);
            _planningProgressTimer = null;
        }
    }

    function _getPlanningProgressText(elapsed) {
        var standardStages = [
            '系统正在分析学习目标...',
            '系统正在拆解知识结构...',
            '系统正在规划学习阶段...',
            '系统正在整理学习路线...',
            '系统仍在处理中，请稍候...'
        ];
        var ultraStages = [
            '系统正在读取原学习路线...',
            '系统正在拆解细化步骤...',
            '系统正在补充认知阶梯...',
            '系统正在整理超详细路线...',
            '内容较多，系统仍在处理中，请稍候...'
        ];
        var stages = _mode === 'ultra_detail' ? ultraStages : standardStages;
        var thresholds = [0, 8000, 20000, 40000, 70000];
        var index = 0;
        for (var i = 0; i < thresholds.length && i < stages.length; i++) {
            if (elapsed >= thresholds[i]) index = i;
        }
        return stages[index];
    }

    function _setInputEnabled(enabled) {
        var input = document.getElementById('pc-input');
        var send = document.getElementById('pc-send');
        if (input) input.disabled = !enabled;
        if (send) send.disabled = !enabled;
    }

    function _updateRoundHint() {
        var hint = document.getElementById('pc-round-hint');
        if (hint) hint.textContent = '你已提问 ' + _userRound + ' 次';
    }

    function _showAutoConfirmChip() {
        var chipArea = document.getElementById('pc-chip-area');
        if (!chipArea) return;
        chipArea.innerHTML = '<button class="m-path-create__auto-confirm-chip" id="pc-auto-confirm-chip">确认，继续生成规划</button>';
        document.getElementById('pc-auto-confirm-chip').addEventListener('click', function () {
            _sendMessage('确认，请继续生成学习路径，并严格输出可保存的 path_json。');
        });
    }

    function _hideAutoConfirmChip() {
        var chip = document.getElementById('pc-auto-confirm-chip');
        if (chip) chip.remove();
    }

    function _looksLikeConfirmationRequest(text) {
        if (!text) return false;
        return /(确认|同意|继续|是否|回复|confirm|continue)/i.test(text)
            && /(学习路径|学习路线|规划|路线|path_json|json|方案)/i.test(text);
    }

    function _formatError(err) {
        if (!err) return '请稍后重试';
        var parts = [err.message || '请稍后重试'];
        if (err.code) parts.push('错误码：' + err.code);
        if (err.status) parts.push('HTTP ' + err.status);
        if (err.detail) parts.push(err.detail);
        return parts.join('；');
    }

    /** 从 reply 原文中提取 path_data（后端未能解析时的兜底） */
    function _extractPathDataFromText(text) {
        if (!text) return null;
        try {
            // 匹配 <path_json>...</path_json>
            var tagMatch = text.match(/<path_json>([\s\S]*?)<\/path_json>/i);
            if (tagMatch) {
                var obj = JSON.parse(tagMatch[1].trim());
                if (obj && Array.isArray(obj.items) && obj.items.length > 0) return obj;
                // 有时直接是数组格式
                if (Array.isArray(obj) && obj.length > 0 && obj[0].keyword) {
                    return { title: '学习路径方案', goal: '', items: obj };
                }
            }
            // 匹配裸 JSON 数组 [{keyword:..., reason:...}, ...]
            var arrMatch = text.match(/\[\s*\{[\s\S]*?"keyword"[\s\S]*?\}\s*\]/);
            if (arrMatch) {
                var arr = JSON.parse(arrMatch[0]);
                if (Array.isArray(arr) && arr.length > 0 && arr[0].keyword) {
                    return { title: '学习路径方案', goal: '', items: arr };
                }
            }
        } catch (e) {}
        return null;
    }

    function _esc(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }

    window.MPathCreate = { init: init, open: open, openUltra: openUltra, openDraft: openDraft };
})();
