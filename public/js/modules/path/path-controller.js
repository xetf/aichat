/**
 * @module PathController
 * @description 学习路径业务控制器。管理多轮对话状态、事件总线订阅、API 调用协调。
 *              状态机: idle → chatting → draft_preview → confirmed
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies event-bus.js, api-client.js, path-view.js, auth-state.js
 */
(function () {
    'use strict';

    // ---- 状态常量 ----

    var STATE_IDLE = 'idle';
    var STATE_CHATTING = 'chatting';
    var STATE_DRAFT = 'draft_preview';   // AI 返回了可确认的 path_data

    /** @type {string} 当前状态 */
    var _state = STATE_IDLE;

    /** @type {Array} 对话历史 [{role, content}, ...] */
    var _history = [];

    /** @type {number} 已使用轮次（仅用于本地展示） */
    var _roundUsed = 0;

    /** @type {Object|null} AI 最新返回的 path_data（待确认） */
    var _pendingPathData = null;

    /** @type {Object|null} 关键词存在性映射 */
    var _pendingKeywordExists = null;

    /** @type {string|null} 上下文概念（从概念面板发起时传入） */
    var _contextKeyword = null;

    /** @type {Object|null} 当前打开的已保存路径详情 */
    var _currentPathDetail = null;

    /** @type {Object|null} 正在深化的原学习路径 */
    var _ultraSourcePath = null;

    /** @type {string} 当前规划模式 */
    var _pathChatMode = 'standard';

    /** @type {number} 超详细规划的原路径 ID */
    var _sourcePathId = 0;

    /** @type {number} 当前草稿会话 ID（后端返回、后续 chat/confirm 携带） */
    var _currentSessionId = 0;

    /** @type {AbortController|null} 当前在途的 pathChat 请求，关闭面板/切换草稿时主动 abort */
    var _pathChatAbortController = null;

    // ---- 初始化 ----

    function init() {
        bindEventBus();
        bindViewEvents();
        if (window.PathView) {
            PathView.init();
        }
    }

    // ---- 事件总线订阅 ----

    function bindEventBus() {
        // 打开规划器（从外部触发）
        AppEventBus.subscribe('PATH_PLANNER_OPEN', function (data) {
            data = data || {};
            resetState();
            _contextKeyword = data.context_keyword || null;
            PathView.openPlanner({
                anchor: data.anchor,
                placeholder: data.placeholder || undefined
            });

            // 如果有上下文概念，自动发送引导消息
            if (_contextKeyword) {
                setTimeout(function () {
                    sendContextMessage(_contextKeyword);
                }, 400);
            }
        });

        // 用户发送消息
        AppEventBus.subscribe('PATH_SEND_MESSAGE', function (data) {
            if (data && data.message) {
                handleUserMessage(data.message);
            }
        });

        // 确认路线
        AppEventBus.subscribe('PATH_CONFIRM_CLICK', function () {
            handleConfirm();
        });

        // 拒绝/继续调整
        AppEventBus.subscribe('PATH_REJECT_CLICK', function () {
            PathView.hideConfirmBar();
            PathView.setInputDisabled(false);
            PathView.clearInput();
            _state = STATE_CHATTING;
            // 追加一条系统提示
            PathView.appendMessage('ai', '好的，请告诉我你想怎么调整？（精简、替换某一步、加长等）');
        });

        // 删除已保存的路径
        AppEventBus.subscribe('PATH_DELETE_CLICK', function () {
            handleDeleteCurrent();
        });

        // 步骤项点击 → 跳转概念
        AppEventBus.subscribe('PATH_STEP_CLICK', function (data) {
            if (data && data.keyword) {
                var item = findCurrentPathItem(data.keyword);
                var pathId = _currentPathDetail && _currentPathDetail.id;
                closeAll();
                if (pathId && item && item.id) {
                    AppEventBus.publish('LEARNING_CONCEPT_OPEN', {
                        keyword: data.keyword,
                        path_id: pathId,
                        item_id: item.id
                    });
                } else {
                    AppEventBus.publish('CONSOLE_SEARCH', { keyword: data.keyword });
                }
            }
        });

        // 关闭规划器
        AppEventBus.subscribe('PATH_PLANNER_CLOSE', function () {
            // 关闭面板时立刻取消在途请求，避免占满 php -S 单线程让整站卡死
            abortCurrentChat();
            closeAll();
        });

        // 列表项点击 → 查看路线详情
        AppEventBus.subscribe('PATH_LIST_ITEM_CLICK', function (data) {
            if (data && data.path_id) {
                handleViewPath(data.path_id);
            }
        });

        // 列表新建按钮 → 打开规划对话框
        AppEventBus.subscribe('PATH_LIST_NEW_CLICK', function () {
            abortCurrentChat();
            PathView.closePathList();
            resetState();
            PathView.openPlanner({ placeholder: '描述你的学习目标...' });
        });

        // 路线图面板返回按钮 → 回到列表
        AppEventBus.subscribe('PATH_ROUTE_BACK_CLICK', function () {
            PathView.closeRoutePanel();
            loadPathList();
        });

        AppEventBus.subscribe('PATH_ULTRA_DETAIL_CLICK', function (data) {
            handleUltraDetailRequest(data || {});
        });

        AppEventBus.subscribe('PATH_VIEW_RELATED_CLICK', function (data) {
            if (data && data.path_id) {
                handleViewPath(data.path_id);
            }
        });

        AppEventBus.subscribe('PATH_AUTO_CONFIRM_CLICK', function () {
            PathView.hideAutoConfirmBar();
            handleUserMessage('确认，请继续生成学习路径，并严格输出可保存的 path_json。');
        });

        // 草稿列表事件
        AppEventBus.subscribe('PATH_DRAFT_RESUME_CLICK', function (data) {
            if (data && data.session_id) {
                handleResumeDraft(data.session_id);
            }
        });

        AppEventBus.subscribe('PATH_DRAFT_DELETE_CLICK', function (data) {
            if (data && data.session_id) {
                handleDeleteDraft(data.session_id);
            }
        });
    }

    // ---- 视图内部事件 ----

    function bindViewEvents() {
        // 已在 path-view.js 中通过事件总线转发，无需额外绑定
    }

    // ---- 核心流程：用户消息处理 ----

    /**
     * 公共流式调用 helper：发起 pathChatStream，统一处理 typing/streaming/confirm/abort。
     * 调用方负责事先把用户气泡 / 历史 / 状态准备好。
     *
     * @param {Object}   opts                          - 透传给 AppAPI.pathChatStream 的字段
     * @param {Function} [onAfterPathExtracted]        - function(pathData): void 在 path_data 落地前给调用方机会改写（如 ultra_detail 元字段）
     */
    function runPathChatStream(opts, onAfterPathExtracted) {
        PathView.setInputDisabled(true);
        PathView.showTypingIndicator(opts.mode || _pathChatMode);

        abortCurrentChat();
        _pathChatAbortController = new AbortController();
        var localAbort = _pathChatAbortController;

        var streamingStarted = false;
        var pathHandled = false;

        function ensureStreamBegan() {
            if (streamingStarted) return;
            streamingStarted = true;
            PathView.hideTypingIndicator();
            PathView.beginStreamingAiMessage();
        }

        function applyPath(pd, keywordExists) {
            if (!pd) return;
            if (typeof onAfterPathExtracted === 'function') {
                try { onAfterPathExtracted(pd); } catch (e) {}
            }
            _pendingPathData = pd;
            _pendingKeywordExists = keywordExists || null;
            _state = STATE_DRAFT;
            PathView.showConfirmBar();
            pathHandled = true;
        }

        return AppAPI.pathChatStream({
            message: opts.message,
            history: opts.history || [],
            context_keyword: opts.context_keyword || '',
            mode: opts.mode || _pathChatMode,
            source_path_id: opts.source_path_id || 0,
            session_id: _currentSessionId,
            signal: localAbort.signal,
            onStart: function (info) {
                if (info && info.session_id) _currentSessionId = info.session_id;
            },
            onDelta: function (text) {
                ensureStreamBegan();
                PathView.appendStreamingAiDelta(text);
            },
            onPath: function (info) {
                if (!info) return;
                // path_json 流式中提前落地：立即显示确认条
                applyPath(info.path_data, info.keyword_exists);
            }
        }).then(function (result) {
            if (_pathChatAbortController === localAbort) _pathChatAbortController = null;
            result = result || {};

            // 定型流式 AI 消息为 markdown
            if (streamingStarted) {
                PathView.finalizeStreamingAiMessage(result.reply || '');
            } else if (result.reply) {
                PathView.hideTypingIndicator();
                PathView.appendMessage('ai', result.reply);
            } else {
                PathView.hideTypingIndicator();
            }
            PathView.setInputDisabled(false);

            if (result.reply) {
                _history.push({ role: 'assistant', content: result.reply });
            }
            if (result.round_used) _roundUsed = result.round_used;
            if (result.session_id) _currentSessionId = result.session_id;

            // 兜底：onPath 没触发但 done 有 path_data（极少见，提示词没遵循 path_json 时）
            if (!pathHandled && result.path_data) {
                applyPath(result.path_data, result.keyword_exists);
            } else if (!pathHandled) {
                _pendingPathData = null;
                _pendingKeywordExists = null;
                if (looksLikeConfirmationRequest(result.reply || '')) {
                    PathView.showAutoConfirmBar();
                }
            }

            return result;
        }).catch(function (err) {
            if (_pathChatAbortController === localAbort) _pathChatAbortController = null;

            // 用户主动取消：不弹错误，但把已显示的半成品留住（草稿系统会保留对应文本）
            if (err && err.code === 'ABORTED') {
                if (streamingStarted) PathView.abandonStreamingAiMessage();
                PathView.hideTypingIndicator();
                return;
            }

            if (streamingStarted) PathView.abandonStreamingAiMessage();
            PathView.hideTypingIndicator();
            PathView.setInputDisabled(false);
            console.error('[PathController] 流式失败:', err);
            PathView.appendMessage('ai', '网络请求失败，请重试。');
        });
    }

    /**
     * 处理用户发送的消息
     *
     * @param {string} message - 用户输入文本
     */
    function handleUserMessage(message) {
        // 渲染用户气泡
        PathView.appendMessage('user', message);
        PathView.clearInput();
        PathView.hideAutoConfirmBar();

        // 更新状态与历史
        _state = STATE_CHATTING;
        _roundUsed++;
        _history.push({ role: 'user', content: message });

        runPathChatStream({
            message: message,
            history: _history.slice(0, -1),  // 不含刚追加的当前消息，由后端拼接
            context_keyword: _contextKeyword || '',
            mode: _pathChatMode,
            source_path_id: _sourcePathId
        }, function (pd) {
            if (_pathChatMode === 'ultra_detail') {
                pd.path_type = 'ultra_detail';
                pd.parent_path_id = _sourcePathId;
            }
        });
    }

    /**
     * 有上下文概念时自动发送引导消息
     *
     * @param {string} keyword - 当前学习的概念名
     */
    function sendContextMessage(keyword) {
        var msg = '我正在学习「' + keyword + '」，请以此为基础为我规划一条后续学习路线。';

        PathView.appendMessage('user', msg);
        _state = STATE_CHATTING;
        _roundUsed = 1;
        _history.push({ role: 'user', content: msg });

        runPathChatStream({
            message: msg,
            history: [],
            context_keyword: keyword,
            mode: _pathChatMode,
            source_path_id: _sourcePathId
        });
    }

    // ---- 路径列表 ----

    /**
     * 加载并刷新路径列表视图
     */
    function loadPathList() {
        PathView.openPathList();

        AppAPI.getPathList(20, 0).then(function (data) {
            var paths = data.paths || (data.data && data.data.paths) || [];
            PathView.renderPathList(paths);
        }).catch(function (err) {
            console.error('[PathController] 加载路径列表失败:', err);
            PathView.renderPathList([]);
        });

        // 并行拉取草稿列表并渲染在列表顶部
        AppAPI.listPathDrafts().then(function (data) {
            var drafts = (data && data.drafts) || [];
            if (PathView.renderPathDraftList) {
                PathView.renderPathDraftList(drafts);
            }
        }).catch(function (err) {
            console.warn('[PathController] 加载草稿列表失败:', err);
            if (PathView.renderPathDraftList) {
                PathView.renderPathDraftList([]);
            }
        });
    }

    /**
     * 查看单条路径详情
     *
     * @param {number} pathId
     */
    function handleViewPath(pathId) {
        PathView.closePathList();

        AppAPI.getPathDetail(pathId).then(function (data) {
            var pathDetail = data.path || data;
            _currentPathDetail = pathDetail;
            PathView.openRoutePanel(pathDetail);

            // 存储当前路径ID以供删除
            var panelEl = document.getElementById('path-route-panel');
            if (panelEl) panelEl.setAttribute('data-path-id', pathId);
        }).catch(function (err) {
            console.error('[PathController] 获取路径详情失败:', err);
            alert('获取路线详情失败，请重试。');
        });
    }

    // ---- 确认入库 ----

    function handleConfirm() {
        if (!_pendingPathData) return;

        PathView.showTypingIndicator('saving');
        PathView.setConfirmBarLoading(true);

        AppAPI.confirmPath({
            path_data: _pendingPathData,
            title: _pendingPathData.title || '',
            goal: _pendingPathData.goal || '',
            path_type: _pendingPathData.path_type || 'standard',
            parent_path_id: _pendingPathData.parent_path_id || 0,
            session_id: _currentSessionId
        }).then(function (result) {
            PathView.hideTypingIndicator();
            PathView.setConfirmBarLoading(false);

            _state = 'confirmed';
            var savedPath = result.path;
            _currentPathDetail = savedPath;

            // 关闭对话框 → 展示正式路线图
            PathView.closePlanner();
            PathView.closePathList();
            PathView.openRoutePanel(savedPath);

            // 草稿在后端已被标为 confirmed，本地重置即可
            _currentSessionId = 0;

            AppEventBus.publish('PATH_CONFIRMED', {
                path_id: savedPath.id,
                path: savedPath
            });
        }).catch(function (err) {
            PathView.hideTypingIndicator();
            PathView.setConfirmBarLoading(false);
            console.error('[PathController] 确认失败:', err);
            alert('网络请求失败，请重试。');
        });
    }

    // ---- 删除路径 ----

    function handleDeleteCurrent() {
        if (!confirm('确定要删除这条学习路线吗？')) return;

        // 从面板中获取 pathId（通过 data 属性或闭包变量）
        // 这里简化为调用 API 后关闭面板
        var panelEl = document.getElementById('path-route-panel');
        var pathId = panelEl ? panelEl.getAttribute('data-path-id') : 0;

        if (!pathId) {
            PathView.closeRoutePanel();
            return;
        }

        AppAPI.deletePath(pathId).then(function () {
            PathView.closeRoutePanel();
            loadPathList();
            AppEventBus.publish('PATH_DELETED', { path_id: pathId });
        }).catch(function () {
            alert('网络请求失败。');
        });
    }

    /**
     * 恢复一条草稿对话，进入 chatting 状态。
     * @param {number} sessionId
     */
    function handleResumeDraft(sessionId) {
        AppAPI.getPathDraft(sessionId).then(function (data) {
            var draft = (data && data.draft) || null;
            if (!draft) {
                alert('草稿不存在或已被删除。');
                return;
            }

            resetState();
            _currentSessionId = draft.id || sessionId;
            _pathChatMode = draft.mode === 'ultra_detail' ? 'ultra_detail' : 'standard';
            _sourcePathId = draft.source_path_id || 0;
            _history = Array.isArray(draft.messages) ? draft.messages.slice() : [];
            _roundUsed = _history.filter(function (m) { return m.role === 'user'; }).length;
            _pendingPathData = draft.path_data || null;
            if (_pendingPathData && _pathChatMode === 'ultra_detail') {
                _pendingPathData.path_type = 'ultra_detail';
                _pendingPathData.parent_path_id = _sourcePathId;
            }

            PathView.closePathList();
            PathView.openPlanner({
                placeholder: _pathChatMode === 'ultra_detail' ? '继续完善超详细规划...' : '继续与 AI 探讨学习路线...'
            });
            PathView.clearChatArea();
            for (var i = 0; i < _history.length; i++) {
                var msg = _history[i];
                var role = (msg.role === 'assistant') ? 'ai' : 'user';
                PathView.appendMessage(role, String(msg.content || ''));
            }
            PathView.setInputDisabled(false);

            _state = STATE_CHATTING;
            if (_pendingPathData) {
                _state = STATE_DRAFT;
                PathView.showConfirmBar();
            }
        }).catch(function (err) {
            console.error('[PathController] 恢复草稿失败:', err);
            alert('恢复草稿失败，请稍后重试。');
        });
    }

    /**
     * 删除一条草稿（带确认）
     * @param {number} sessionId
     */
    function handleDeleteDraft(sessionId) {
        if (!confirm('确定要删除这条草稿对话吗？此操作不可恢复。')) return;

        AppAPI.deletePathDraft(sessionId).then(function () {
            // 重新加载列表（同时刷新草稿区）
            loadPathList();
        }).catch(function (err) {
            console.error('[PathController] 删除草稿失败:', err);
            alert('删除失败，请稍后重试。');
        });
    }

    function handleUltraDetailRequest() {
        var sourcePath = _currentPathDetail;
        if (!sourcePath || !sourcePath.id) return;

        if (sourcePath.ultra_detail_path && sourcePath.ultra_detail_path.id) {
            handleViewPath(sourcePath.ultra_detail_path.id);
            return;
        }

        _ultraSourcePath = sourcePath;
        _pendingPathData = null;
        _pendingKeywordExists = null;
        _history = [];
        _roundUsed = 0;
        _contextKeyword = null;
        _pathChatMode = 'ultra_detail';
        _sourcePathId = sourcePath.id;
        _state = STATE_CHATTING;

        var msg = '请把当前学习路线深化为超详细学习路径，拆成一个小点一个小点的认知阶梯。';
        _history.push({ role: 'user', content: msg });

        PathView.closeRoutePanel();
        PathView.openPlanner({
            placeholder: '正在生成超详细规划...'
        });
        PathView.appendMessage('user', msg);

        runPathChatStream({
            message: msg,
            history: [],
            context_keyword: '',
            mode: _pathChatMode,
            source_path_id: _sourcePathId
        }, function (pd) {
            pd.path_type = 'ultra_detail';
            pd.parent_path_id = sourcePath.id;
        });
    }

    // ---- 辅助方法 ----

    function resetState() {
        _state = STATE_IDLE;
        _history = [];
        _roundUsed = 0;
        _pendingPathData = null;
        _pendingKeywordExists = null;
        _currentPathDetail = null;
        _ultraSourcePath = null;
        _contextKeyword = null;
        _pathChatMode = 'standard';
        _sourcePathId = 0;
        _currentSessionId = 0;
        // 防御性恢复 UI：关闭/切换规划时，上次可能停留在 disabled+typing 状态
        if (window.PathView) {
            try { PathView.hideTypingIndicator(); } catch (e) {}
            try { PathView.setInputDisabled(false); } catch (e) {}
            try { PathView.hideConfirmBar(); } catch (e) {}
            try { PathView.hideAutoConfirmBar(); } catch (e) {}
        }
    }

    /** 取消当前在途的 pathChat 请求（如果有） */
    function abortCurrentChat() {
        if (_pathChatAbortController) {
            try { _pathChatAbortController.abort(); } catch (e) {}
            _pathChatAbortController = null;
        }
    }

    function looksLikeConfirmationRequest(text) {
        if (!text) return false;
        return /(确认|同意|继续|是否|回复|confirm|continue)/i.test(text)
            && /(学习路径|学习路线|规划|路线|path_json|json|方案)/i.test(text);
    }

    function findCurrentPathItem(keyword) {
        if (!_currentPathDetail || !_currentPathDetail.items) return null;
        for (var i = 0; i < _currentPathDetail.items.length; i++) {
            if (_currentPathDetail.items[i].keyword === keyword) {
                return _currentPathDetail.items[i];
            }
        }
        return null;
    }

    function closeAll() {
        abortCurrentChat();
        PathView.closePlanner();
        PathView.closeRoutePanel();
        PathView.closePathList();
        resetState();
    }

    // ---- 公开 API ----

    window.PathController = {
        init: init,
        openFromConcept: function (keyword, anchorEl) {
            AppEventBus.publish('PATH_PLANNER_OPEN', {
                context_keyword: keyword,
                anchor: anchorEl,
                placeholder: '基于「' + keyword + '」规划后续路线...'
            });
        },
        openBlank: function (anchorEl) {
            loadPathList();
        },
        close: closeAll,
        getState: function () { return _state; }
    };

})();
