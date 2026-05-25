/**
 * @module PathView
 * @description 学习路径 UI 视图。负责规划器对话框和路线图面板的 DOM 创建与渲染。
 *              规划器挂载于 body（position: fixed），通过 JS 动态定位。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies event-bus.js, api-client.js
 */
(function () {
    'use strict';

    /** @type {HTMLElement|null} 规划器主容器 */
    var _plannerEl = null;

    /** @type {HTMLElement|null} 对话消息区域 */
    var _chatArea = null;

    /** @type {HTMLElement|null} 输入框 */
    var _inputEl = null;

    /** @type {HTMLElement|null} 发送按钮 */
    var _sendBtn = null;

    /** @type {HTMLElement|null} 确认操作栏 */
    var _confirmBar = null;

    /** @type {HTMLElement|null} 路线图面板 */
    var _routePanel = null;

    /** @type {HTMLElement|null} 路线图步骤列表 */
    var _stepList = null;

    /** @type {HTMLElement|null} 路径列表面板 */
    var _pathListEl = null;

    /** @type {number} 布局动画后的定位校准延迟 */
    var POSITION_REFRESH_DELAY_MS = 520;

    var _typingTimer = null;

    // ---- 初始化 ----

    function init() {
        createPlanner();
        createRoutePanel();
        bindPlannerEvents();
    }

    // ---- DOM 创建 ----

    function createPlanner() {
        if (_plannerEl) return;

        _plannerEl = document.createElement('div');
        _plannerEl.className = 'path-planner';
        _plannerEl.id = 'path-planner';
        _plannerEl.innerHTML =
            '<div class="path-planner__header">' +
                '<span class="path-planner__title"><span class="path-planner__title-icon"></span> AI 学习规划师</span>' +
                '<button type="button" class="path-planner__close-btn" id="path-close-btn">&times;</button>' +
            '</div>' +
            '<div class="path-planner__chat-area" id="path-chat-area"></div>' +
            '<div class="path-confirm-bar" id="path-confirm-bar">' +
                '<button type="button" class="path-confirm-btn path-confirm-btn--confirm" id="path-confirm-btn">确认此路线</button>' +
                '<button type="button" class="path-confirm-btn path-confirm-btn--reject" id="path-reject-btn">继续调整</button>' +
            '</div>' +
            '<div class="path-auto-confirm-bar" id="path-auto-confirm-bar">' +
                '<button type="button" class="path-auto-confirm-btn" id="path-auto-confirm-btn">确认，继续生成规划</button>' +
            '</div>' +
            '<div class="path-planner__input-area">' +
                '<div class="path-input-row">' +
                    '<input type="text" class="path-planner__input" id="path-input" placeholder="描述你的学习目标，如「我想入门马克思主义哲学」" maxlength="200" autocomplete="off" />' +
                    '<button type="button" class="path-planner__send-btn" id="path-send-btn">发送</button>' +
                '</div>' +
            '</div>';

        document.body.appendChild(_plannerEl);

        _chatArea = document.getElementById('path-chat-area');
        _inputEl = document.getElementById('path-input');
        _sendBtn = document.getElementById('path-send-btn');
        _confirmBar = document.getElementById('path-confirm-bar');

        // 给消息区绑 sticky-scroll 监听：用户上滑就停止自动跟随
        bindChatScrollTracker();
    }

    // ---- 路径列表面板 DOM 创建 ----

    function createPathList() {
        if (_pathListEl) return;

        _pathListEl = document.createElement('div');
        _pathListEl.className = 'path-list-panel';
        _pathListEl.id = 'path-list-panel';
        _pathListEl.innerHTML =
            '<div class="path-list-header">' +
                '<span class="path-list-title">我的学习路线</span>' +
                '<button type="button" class="path-list-close-btn" id="path-list-close-btn">&times;</button>' +
            '</div>' +
            '<div class="path-list-body" id="path-list-body">' +
                '<div class="path-list-empty" id="path-list-empty">' +
                    '<span class="path-list-empty__icon">📋</span>' +
                    '<div class="path-list-empty__text">还没有学习路线<br>让 AI 帮你规划一条吧</div>' +
                    '<button type="button" class="path-list-empty__btn" id="path-list-empty-btn">开始规划</button>' +
                '</div>' +
            '</div>';

        document.body.appendChild(_pathListEl);

        // 空状态"开始规划"按钮
        var emptyBtn = document.getElementById('path-list-empty-btn');
        if (emptyBtn) {
            emptyBtn.addEventListener('click', function () {
                AppEventBus.publish('PATH_LIST_NEW_CLICK');
            });
        }

        // 关闭按钮
        var listCloseBtn = document.getElementById('path-list-close-btn');
        if (listCloseBtn) {
            listCloseBtn.addEventListener('click', function () {
                closePathList();
            });
        }
    }

    /**
     * 渲染路径列表卡片
     *
     * @param {Array} paths - 路径数组 [{id, title, goal, item_count, created_at, learned_count?}, ...]
     */
    function renderPathList(paths) {
        if (!_pathListEl) createPathList();

        var body = document.getElementById('path-list-body');
        var empty = document.getElementById('path-list-empty');
        if (!body) return;

        // 新建成交按钮（始终在顶部）
        var newBtn = document.getElementById('path-list-new-btn');
        if (!newBtn) {
            newBtn = document.createElement('button');
            newBtn.type = 'button';
            newBtn.className = 'path-list-new-btn';
            newBtn.id = 'path-list-new-btn';
            newBtn.textContent = '+ 新建学习路线';
            newBtn.addEventListener('click', function () {
                AppEventBus.publish('PATH_LIST_NEW_CLICK');
            });
        }

        // 清除旧卡片（保留新建按钮和空状态）
        var cards = body.querySelectorAll('.path-list-card');
        cards.forEach(function (c) { c.remove(); });

        // 控制空状态
        if (!paths || paths.length === 0) {
            if (empty) empty.classList.add('path-list-empty--visible');
            if (newBtn) newBtn.style.display = 'none';
            return;
        }

        if (empty) empty.classList.remove('path-list-empty--visible');
        if (newBtn) {
            newBtn.style.display = '';
            body.insertBefore(newBtn, empty);
        }

        // 渲染卡片
        paths.forEach(function (p) {
            var card = document.createElement('div');
            card.className = 'path-list-card';
            card.setAttribute('data-path-id', p.id);

            var totalSteps = parseInt(p.item_count) || 0;
            var learnedCount = parseInt(p.learned_count) || 0;
            var progressPercent = totalSteps > 0 ? Math.round((learnedCount / totalSteps) * 100) : 0;
            var typeText = p.path_type === 'ultra_detail' ? '超详细版 · ' : '';

            card.innerHTML =
                '<div class="path-list-card__header">' +
                    '<span class="path-list-card__title">' + escapeHtml(p.title || '未命名路线') + '</span>' +
                    '<span class="path-list-card__meta">' + formatTime(p.created_at) + '</span>' +
                '</div>' +
                '<div class="path-list-card__info">' + typeText + totalSteps + ' 步 · ' +
                    escapeHtml(p.estimated_time || '用时待定') + ' · ' +
                    '<span style="color:' + (progressPercent >= 100 ? '#34d399' : '#6aa8e8') + '">' + progressPercent + '% 已学</span>' +
                '</div>' +
                '<div class="path-list-card__progress">' +
                    '<div class="path-list-card__progress-fill" style="width:' + progressPercent + '%"></div>' +
                '</div>';

            card.addEventListener('click', function () {
                AppEventBus.publish('PATH_LIST_ITEM_CLICK', { path_id: p.id });
            });

            body.insertBefore(card, empty);
        });
    }

    /**
     * 渲染草稿对话列表（学习规划列表顶部）
     * 每条草稿可"继续探讨"或"删除"
     *
     * @param {Array} drafts - [{id, mode, title, preview, message_count, has_path_data, updated_at}, ...]
     */
    function renderPathDraftList(drafts) {
        if (!_pathListEl) createPathList();

        var body = document.getElementById('path-list-body');
        if (!body) return;

        var section = document.getElementById('path-draft-list');
        if (!section) {
            section = document.createElement('div');
            section.id = 'path-draft-list';
            section.className = 'path-draft-list';
            // 插到 body 最前面
            if (body.firstChild) {
                body.insertBefore(section, body.firstChild);
            } else {
                body.appendChild(section);
            }
        }

        if (!drafts || drafts.length === 0) {
            section.innerHTML = '';
            section.style.display = 'none';
            return;
        }

        section.style.display = '';
        // 折叠状态默认收起；本次渲染保留上次状态
        var expanded = section.classList.contains('path-draft-list--expanded');

        var cardsHtml = '';
        for (var i = 0; i < drafts.length; i++) {
            var d = drafts[i];
            var modeText = d.mode === 'ultra_detail' ? '超详细' : '普通';
            var pathBadge = d.has_path_data ? '<span class="path-draft-card__pathbadge">已生成方案</span>' : '';
            var daysIdle = parseInt(d.days_idle || 0, 10);
            var expiryBadge = '';
            if (daysIdle >= 5) {
                var leftDays = Math.max(0, 7 - daysIdle);
                expiryBadge = '<span class="path-draft-card__expiry">距离自动清理 ' + leftDays + ' 天</span>';
            }
            var aiSnippet = d.last_ai_reply
                ? '<div class="path-draft-card__ai">AI 上次说：' + escapeHtml(d.last_ai_reply) + '</div>'
                : '';
            var pathTitleLine = d.path_title
                ? '<div class="path-draft-card__pathline">📋 ' + escapeHtml(d.path_title) + '</div>'
                : '';

            cardsHtml +=
                '<div class="path-draft-card" data-session-id="' + d.id + '">' +
                    '<div class="path-draft-card__header">' +
                        '<span class="path-draft-card__title">' + escapeHtml(d.title || '未命名草稿') + '</span>' +
                        '<span class="path-draft-card__time">' + formatRelativeTime(d.updated_at) + '</span>' +
                    '</div>' +
                    '<div class="path-draft-card__meta">' +
                        '<span class="path-draft-card__mode">' + modeText + '</span>' +
                        ' · ' + (d.message_count || 0) + ' 条对话 ' + pathBadge + expiryBadge +
                    '</div>' +
                    (d.preview ? '<div class="path-draft-card__preview">你：' + escapeHtml(d.preview) + '</div>' : '') +
                    aiSnippet +
                    pathTitleLine +
                    '<div class="path-draft-card__actions">' +
                        '<button type="button" class="path-draft-card__btn path-draft-card__btn--primary" data-action="resume">继续探讨</button>' +
                        '<button type="button" class="path-draft-card__btn path-draft-card__btn--danger" data-action="delete">删除</button>' +
                    '</div>' +
                '</div>';
        }

        // 入口（始终可见） + 折叠面板（按 expanded 状态显示）
        var iconSvg = '<svg class="path-draft-list__entry-icon" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
                '<path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/>' +
                '<line x1="7" y1="9" x2="17" y2="9"/>' +
                '<line x1="7" y1="13" x2="13" y2="13"/>' +
            '</svg>';
        var arrowSvg = '<svg class="path-draft-list__entry-arrow" viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
                '<polyline points="6 9 12 15 18 9"/>' +
            '</svg>';
        var headerHtml =
            '<button type="button" class="path-draft-list__entry" id="path-draft-list-entry" aria-expanded="' + (expanded ? 'true' : 'false') + '">' +
                iconSvg +
                '<span class="path-draft-list__entry-text">未完成的探讨</span>' +
                '<span class="path-draft-list__entry-count">' + drafts.length + '</span>' +
                '<span class="path-draft-list__entry-hint">7 天未动会自动清理</span>' +
                arrowSvg +
            '</button>' +
            '<div class="path-draft-list__panel">' + cardsHtml + '</div>';

        section.innerHTML = headerHtml;
        if (expanded) {
            section.classList.add('path-draft-list--expanded');
        } else {
            section.classList.remove('path-draft-list--expanded');
        }

        // 入口点击 → 切换展开/收起
        var entryBtn = section.querySelector('#path-draft-list-entry');
        if (entryBtn) {
            entryBtn.addEventListener('click', function () {
                var nowExpanded = section.classList.toggle('path-draft-list--expanded');
                entryBtn.setAttribute('aria-expanded', nowExpanded ? 'true' : 'false');
            });
        }

        var cards = section.querySelectorAll('.path-draft-card');
        for (var j = 0; j < cards.length; j++) {
            (function (card) {
                var sessionId = parseInt(card.getAttribute('data-session-id') || '0', 10);
                var btns = card.querySelectorAll('button[data-action]');
                for (var k = 0; k < btns.length; k++) {
                    btns[k].addEventListener('click', function (ev) {
                        ev.stopPropagation();
                        var action = this.getAttribute('data-action');
                        if (action === 'resume') {
                            AppEventBus.publish('PATH_DRAFT_RESUME_CLICK', { session_id: sessionId });
                        } else if (action === 'delete') {
                            AppEventBus.publish('PATH_DRAFT_DELETE_CLICK', { session_id: sessionId });
                        }
                    });
                }
                // 卡片整体点击 = 继续探讨
                card.addEventListener('click', function () {
                    AppEventBus.publish('PATH_DRAFT_RESUME_CLICK', { session_id: sessionId });
                });
            })(cards[j]);
        }
    }

    function createRoutePanel() {
        if (_routePanel) return;

        _routePanel = document.createElement('div');
        _routePanel.className = 'path-route-panel';
        _routePanel.id = 'path-route-panel';
        _routePanel.innerHTML =
            '<div class="path-route-header">' +
                '<button type="button" class="path-route-back-btn" id="path-route-back-btn">← 返回列表</button>' +
                '<div class="path-route-title" id="route-title">学习路线</div>' +
                '<div class="path-route-goal" id="route-goal"></div>' +
                '<div class="path-route-time" id="route-time"></div>' +
            '</div>' +
            '<div class="path-step-list" id="path-step-list"></div>' +
            '<div class="path-route-footer">' +
                '<button type="button" class="path-route-action-btn path-route-action-btn--ultra" id="path-ultra-detail-btn">生成超详细规划</button>' +
                '<button type="button" class="path-route-action-btn path-route-action-btn--delete" id="path-delete-btn">删除此路线</button>' +
            '</div>';

        document.body.appendChild(_routePanel);
        _stepList = document.getElementById('path-step-list');
    }

    // ---- 事件绑定 ----

    function bindPlannerEvents() {
        // 关闭按钮
        var closeBtn = document.getElementById('path-close-btn');
        if (closeBtn) {
            closeBtn.addEventListener('click', function () {
                AppEventBus.publish('PATH_PLANNER_CLOSE');
            });
        }

        // 发送按钮
        if (_sendBtn) {
            _sendBtn.addEventListener('click', handleSend);
        }

        // 输入框回车
        if (_inputEl) {
            _inputEl.addEventListener('keydown', function (e) {
                if (e.key === 'Enter') {
                    e.preventDefault();
                    handleSend();
                }
            });
        }

        // 确认按钮
        var confirmBtn = document.getElementById('path-confirm-btn');
        if (confirmBtn) {
            confirmBtn.addEventListener('click', function () {
                AppEventBus.publish('PATH_CONFIRM_CLICK');
            });
        }

        // 拒绝/继续调整按钮
        var rejectBtn = document.getElementById('path-reject-btn');
        if (rejectBtn) {
            rejectBtn.addEventListener('click', function () {
                AppEventBus.publish('PATH_REJECT_CLICK');
            });
        }

        // 删除路线按钮
        var deleteBtn = document.getElementById('path-delete-btn');
        if (deleteBtn) {
            deleteBtn.addEventListener('click', function () {
                AppEventBus.publish('PATH_DELETE_CLICK');
            });
        }

        // 返回列表按钮
        var backBtn = document.getElementById('path-route-back-btn');
        if (backBtn) {
            backBtn.addEventListener('click', function () {
                AppEventBus.publish('PATH_ROUTE_BACK_CLICK');
            });
        }

        var ultraBtn = document.getElementById('path-ultra-detail-btn');
        if (ultraBtn) {
            ultraBtn.addEventListener('click', function () {
                var action = ultraBtn.getAttribute('data-action') || 'generate';
                var pathId = parseInt(ultraBtn.getAttribute('data-path-id') || '0', 10);
                if (action === 'view' && pathId) {
                    AppEventBus.publish('PATH_VIEW_RELATED_CLICK', { path_id: pathId });
                } else {
                    AppEventBus.publish('PATH_ULTRA_DETAIL_CLICK');
                }
            });
        }

        var autoConfirmBtn = document.getElementById('path-auto-confirm-btn');
        if (autoConfirmBtn) {
            autoConfirmBtn.addEventListener('click', function () {
                AppEventBus.publish('PATH_AUTO_CONFIRM_CLICK');
            });
        }

        // 点击外部关闭
        document.addEventListener('click', function (e) {
            if (_plannerEl && _plannerEl.classList.contains('path-planner--visible')) {
                if (!_plannerEl.contains(e.target)) {
                    // 不自动关闭，让控制器决定
                }
            }
        });
    }

    function handleSend() {
        if (!_inputEl) return;
        var msg = _inputEl.value.trim();
        if (!msg) return;
        AppEventBus.publish('PATH_SEND_MESSAGE', { message: msg });
    }

    // ---- 规划器显示控制 ----

    /**
     * 显示规划器并定位到目标元素附近
     *
     * @param {Object} [options]
     * @param {HTMLElement} [options.anchor] - 锚点元素（用于定位）
     * @param {string} [options.placeholder] - 自定义输入框占位符
     */
    function openPlanner(options) {
        options = options || {};
        createPlanner();

        // 设置自定义占位符
        if (options.placeholder && _inputEl) {
            _inputEl.placeholder = options.placeholder;
        } else if (_inputEl) {
            _inputEl.placeholder = '描述你的学习目标...';
        }

        _plannerEl.classList.add('path-planner--visible');
        positionPlanner(options.anchor);
        refreshPlannerPositionAfterLayout(options.anchor);

        // 自动聚焦输入框
        setTimeout(function () {
            if (_inputEl) _inputEl.focus();
        }, 300);
    }

    /**
     * 隐藏规划器
     */
    function closePlanner() {
        if (!_plannerEl) return;
        _plannerEl.classList.remove('path-planner--visible');
        hideConfirmBar();
        hideAutoConfirmBar();
        clearChatArea();

        if (_inputEl) {
            _inputEl.value = '';
        }
    }

    /**
     * 定位规划器到锚点附近
     *
     * @param {HTMLElement|undefined} anchor - 锚点元素
     */
    function positionPlanner(anchor) {
        if (!_plannerEl) return;

        var left, bottom;

        if (anchor && anchor.getBoundingClientRect) {
            var rect = anchor.getBoundingClientRect();
            left = Math.max(8, rect.left);
            bottom = window.innerHeight - rect.top + 12;
        } else {
            // 默认居中偏下
            left = (window.innerWidth - 420) / 2;
            bottom = 120;
        }

        // 防止右溢出
        if (left + 420 > window.innerWidth - 8) {
            left = window.innerWidth - 428;
        }

        var plannerHeight = _plannerEl.offsetHeight || 360;
        var maxBottom = Math.max(12, window.innerHeight - plannerHeight - 12);
        bottom = Math.min(bottom, maxBottom);

        _plannerEl.style.left = left + 'px';
        _plannerEl.style.bottom = bottom + 'px';
    }

    function refreshPlannerPositionAfterLayout(anchor) {
        window.setTimeout(function () {
            if (!_plannerEl || !_plannerEl.classList.contains('path-planner--visible')) return;
            positionPlanner(anchor);
        }, POSITION_REFRESH_DELAY_MS);
    }

    // ---- 消息渲染 ----

    /**
     * 追加一条消息到对话区
     *
     * @param {string} role - 'ai' | 'user'
     * @param {string} content - 消息文本内容
     */
    function appendMessage(role, content) {
        if (!_chatArea) return;

        var msgDiv = document.createElement('div');
        msgDiv.className = 'path-msg path-msg--' + role;

        var bubble = document.createElement('div');
        bubble.className = 'path-msg__bubble';

        if (role === 'ai' && window.AppMarkdown) {
            bubble.className += ' markdown-body';
            bubble.innerHTML = window.AppMarkdown.render(content);
        } else {
            bubble.textContent = content; // 用户输入继续走纯文本，避免放宽输入边界。
        }

        msgDiv.appendChild(bubble);
        _chatArea.appendChild(msgDiv);

        // 用户自己发的气泡：强制把视图拉回底部（用户预期立即看到刚发的）
        scrollToBottom(role === 'user');
    }

    // ---- 流式 AI 消息 ----

    /** @type {HTMLElement|null} 当前流式气泡的根 */
    var _streamingBubble = null;
    /** @type {HTMLElement|null} 已稳定区（markdown 渲染） */
    var _streamingStable = null;
    /** @type {HTMLElement|null} 末段未稳定区（plain text，等待落定） */
    var _streamingTail = null;
    /** @type {string} 累积的原始文本 */
    var _streamingBuf = '';
    /** @type {number} 渲染节流时间戳 */
    var _streamingLastRenderAt = 0;

    /**
     * 开始一条流式 AI 消息（占位）。返回供后续 update/finalize 使用的句柄。
     * 调用方在收到第一个 delta 前应先调一次 begin（建议放在隐藏 typingIndicator 之后）。
     */
    function beginStreamingAiMessage() {
        if (!_chatArea) return;
        // 若已有上一条流式残留，先 finalize 处理掉
        if (_streamingBubble) {
            try { finalizeStreamingAiMessage(_streamingBuf); } catch (e) {}
        }

        var msgDiv = document.createElement('div');
        msgDiv.className = 'path-msg path-msg--ai path-msg--streaming';

        var bubble = document.createElement('div');
        bubble.className = 'path-msg__bubble markdown-body';

        var stable = document.createElement('div');
        stable.className = 'path-msg__stable';
        var tail = document.createElement('pre');
        tail.className = 'path-msg__tail';

        bubble.appendChild(stable);
        bubble.appendChild(tail);
        msgDiv.appendChild(bubble);
        _chatArea.appendChild(msgDiv);

        _streamingBubble = bubble;
        _streamingStable = stable;
        _streamingTail = tail;
        _streamingBuf = '';
        _streamingLastRenderAt = 0;

        scrollToBottom();
    }

    /** 追加一段 delta 文本，节流渲染（120ms） */
    function appendStreamingAiDelta(text) {
        if (!_streamingBubble || !text) return;
        _streamingBuf += text;

        var now = Date.now();
        if (now - _streamingLastRenderAt < 120) return;
        _streamingLastRenderAt = now;
        renderStreamingChunks();
    }

    /** 渲染：以最后一个 \n\n 为界，前段重渲染为 markdown，后段保留 plain */
    function renderStreamingChunks() {
        if (!_streamingStable || !_streamingTail) return;

        var raw = _streamingBuf;
        // 流式过程中 path_json 标签让人困惑，临时隐藏（不影响最终 finalize）
        var visible = raw.replace(/<path_json>[\s\S]*?(<\/path_json>|$)/gi, '');
        var splitIdx = visible.lastIndexOf('\n\n');

        if (splitIdx > 0) {
            var stableText = visible.slice(0, splitIdx);
            var tailText = visible.slice(splitIdx + 2);
            if (window.AppMarkdown) {
                _streamingStable.innerHTML = window.AppMarkdown.render(stableText);
            } else {
                _streamingStable.textContent = stableText;
            }
            _streamingTail.textContent = tailText;
        } else {
            // 还没遇到段落分界，全部塞 tail
            _streamingStable.innerHTML = '';
            _streamingTail.textContent = visible;
        }

        scrollToBottom();
    }

    /** 流结束：用 fullText 做最终 markdown 渲染，并清理流式状态 */
    function finalizeStreamingAiMessage(fullText) {
        if (!_streamingBubble) return;

        var text = (typeof fullText === 'string' && fullText !== '') ? fullText : _streamingBuf;
        // 去掉 path_json 标签和裸 JSON
        text = text.replace(/<path_json>[\s\S]*?<\/path_json>/gi, '').trim();
        text = text.replace(/\[\s*\{[\s\S]*?"keyword"[\s\S]*?\}\s*\]/g, '').trim();

        if (window.AppMarkdown) {
            _streamingBubble.innerHTML = window.AppMarkdown.render(text);
        } else {
            _streamingBubble.textContent = text;
        }
        // 撤销 streaming 标记
        var msg = _streamingBubble.parentNode;
        if (msg && msg.classList) msg.classList.remove('path-msg--streaming');

        _streamingBubble = null;
        _streamingStable = null;
        _streamingTail = null;
        _streamingBuf = '';

        scrollToBottom();
    }

    /** 中断时不做最终渲染，原地留住已显示的内容（让用户能看到半成品） */
    function abandonStreamingAiMessage() {
        if (!_streamingBubble) return;
        // 强制把已累积的全部刷一次
        renderStreamingChunks();
        var msg = _streamingBubble.parentNode;
        if (msg && msg.classList) msg.classList.remove('path-msg--streaming');
        _streamingBubble = null;
        _streamingStable = null;
        _streamingTail = null;
        _streamingBuf = '';
    }

    /**
     * 显示 "AI 正在输入..." 动画
     */
    function showTypingIndicator(mode) {
        if (!_chatArea) return;

        var existing = _chatArea.querySelector('.path-typing');
        if (existing) return;

        var stages = getTypingStages(mode);
        var typing = document.createElement('div');
        typing.className = 'path-typing';
        typing.id = 'path-typing';
        typing.innerHTML =
            '<span class="path-typing__text">' + escapeHtml(stages[0]) + '</span>' +
            '<span class="path-typing__dot"></span>' +
            '<span class="path-typing__dot"></span>' +
            '<span class="path-typing__dot"></span>';

        _chatArea.appendChild(typing);
        startTypingStageLoop(stages);
        scrollToBottom();
    }

    /**
     * 移除 "AI 正在输入..." 动画
     */
    function hideTypingIndicator() {
        stopTypingStageLoop();
        var typing = document.getElementById('path-typing');
        if (typing) typing.remove();
    }

    function getTypingStages(mode) {
        if (mode === 'ultra_detail') {
            return [
                '系统正在读取原学习路线...',
                '系统正在拆解细化步骤...',
                '系统正在补充认知阶梯...',
                '系统正在整理超详细路线...',
                '内容较多，系统仍在处理中，请稍候...'
            ];
        }

        if (mode === 'saving') {
            return ['系统正在保存路线...'];
        }

        return [
            '系统正在分析学习目标...',
            '系统正在拆解知识结构...',
            '系统正在规划学习阶段...',
            '系统正在整理学习路线...',
            '系统仍在处理中，请稍候...'
        ];
    }

    function startTypingStageLoop(stages) {
        stopTypingStageLoop();
        if (!stages || stages.length <= 1) return;

        var startedAt = Date.now();
        var thresholds = [0, 8000, 20000, 40000, 70000];
        _typingTimer = window.setInterval(function () {
            var textEl = document.querySelector('#path-typing .path-typing__text');
            if (!textEl) {
                stopTypingStageLoop();
                return;
            }
            var elapsed = Date.now() - startedAt;
            var index = 0;
            for (var i = 0; i < thresholds.length && i < stages.length; i++) {
                if (elapsed >= thresholds[i]) index = i;
            }
            textEl.textContent = stages[index];
            scrollToBottom();
        }, 1000);
    }

    function stopTypingStageLoop() {
        if (_typingTimer) {
            window.clearInterval(_typingTimer);
            _typingTimer = null;
        }
    }

    /**
     * 清空对话区域
     */
    function clearChatArea() {
        if (_chatArea) _chatArea.innerHTML = '';
        hideConfirmBar();
        hideAutoConfirmBar();
    }

    // ---- Sticky 自动滚动 ----
    // 用户在底部时自动跟随；上滑后停止跟随；再回到底部又恢复。
    var _chatAtBottom = true;
    var _chatScrollBound = false;
    var STICKY_THRESHOLD_PX = 40;

    /** 给 _chatArea 绑 scroll 监听，更新 _chatAtBottom；createPlanner 后调用一次 */
    function bindChatScrollTracker() {
        if (_chatScrollBound || !_chatArea) return;
        _chatScrollBound = true;
        _chatArea.addEventListener('scroll', function () {
            var distance = _chatArea.scrollHeight - _chatArea.scrollTop - _chatArea.clientHeight;
            _chatAtBottom = distance <= STICKY_THRESHOLD_PX;
        }, { passive: true });
    }

    /**
     * 条件滚动到底部（默认）。force=true 则无论用户当前在哪里都拉回底部，
     * 用于"用户主动发送消息"等"用户期望立即跳转"的场景。
     */
    function scrollToBottom(force) {
        if (!_chatArea) return;
        if (force || _chatAtBottom) {
            _chatArea.scrollTop = _chatArea.scrollHeight;
            _chatAtBottom = true;
        }
    }

    // ---- 输入状态控制 ----

    /**
     * 禁用/启用输入
     *
     * @param {boolean} disabled - 是否禁用
     */
    function setInputDisabled(disabled) {
        if (_inputEl) _inputEl.disabled = disabled;
        if (_sendBtn) _sendBtn.disabled = disabled;
    }

    /**
     * 清空输入框
     */
    function clearInput() {
        if (_inputEl) _inputEl.value = '';
    }

    // ---- 确认栏控制 ----

    /**
     * 显示确认操作栏
     */
    function showConfirmBar() {
        if (_confirmBar) _confirmBar.classList.add('path-confirm-bar--visible');
    }

    /**
     * 隐藏确认操作栏
     */
    function hideConfirmBar() {
        if (_confirmBar) _confirmBar.classList.remove('path-confirm-bar--visible');
    }

    /**
     * 设置确认按钮加载状态
     *
     * @param {boolean} loading - 是否加载中
     */
    function setConfirmBarLoading(loading) {
        var confirmBtn = document.getElementById('path-confirm-btn');
        if (confirmBtn) {
            confirmBtn.disabled = loading;
            confirmBtn.textContent = loading ? '保存中...' : '确认此路线';
        }
    }

    function showAutoConfirmBar() {
        var bar = document.getElementById('path-auto-confirm-bar');
        if (bar) bar.classList.add('path-auto-confirm-bar--visible');
    }

    function hideAutoConfirmBar() {
        var bar = document.getElementById('path-auto-confirm-bar');
        if (bar) bar.classList.remove('path-auto-confirm-bar--visible');
    }

    // ---- 路线图面板控制 ----

    /**
     * 打开路线图面板并渲染数据
     *
     * @param {Object} pathData - 完整路径数据（含 items + learned_keywords）
     */
    function openRoutePanel(pathData) {
        if (!_routePanel) createRoutePanel();

        // 渲染头部
        var titleEl = document.getElementById('route-title');
        var goalEl = document.getElementById('route-goal');
        var timeEl = document.getElementById('route-time');

        if (titleEl) titleEl.textContent = pathData.title || '我的学习路线';
        if (goalEl) goalEl.textContent = pathData.goal || '';

        var timeText = '预计用时: ' + (pathData.estimated_time || '未指定');
        var createdText = '创建于: ' + formatTime(pathData.created_at);
        var typeText = pathData.path_type === 'ultra_detail' ? '超详细版' : '普通版';
        if (timeEl) timeEl.textContent = typeText + ' · ' + timeText + ' · ' + createdText;

        // 渲染步骤列表
        renderStepList(pathData.items || [], pathData.learned_keywords || []);

        // 渲染进度条
        renderRouteProgress(pathData.items || [], pathData.learned_keywords || []);

        renderRouteActions(pathData);

        _routePanel.classList.add('path-route-panel--open');
    }

    /**
     * 关闭路线图面板
     */
    function closeRoutePanel() {
        if (_routePanel) {
            _routePanel.classList.remove('path-route-panel--open');
        }
    }

    /**
     * 渲染步骤列表
     *
     * @param {Array} items - 步骤项数组
     * @param {Array} learnedKeywords - 已学关键词数组
     * @param {Object} [keywordExists] - 关键词存在性映射 { keyword: bool }
     */
    function renderStepList(items, learnedKeywords, keywordExists) {
        if (!_stepList) return;

        keywordExists = keywordExists || {};
        var html = '';

        for (var i = 0; i < items.length; i++) {
            var item = items[i];
            var keyword = item.keyword || '';
            var isLearned = learnedKeywords.indexOf(keyword) !== -1;
            var existsInDB = keywordExists[keyword] !== false; // 默认认为存在

            var indexClass = isLearned ? 'path-step__index--learned' : 'path-step__index--todo';
            var indexLabel = isLearned ? '✓' : String(i + 1);

            var badgeHtml = '';
            if (!existsInDB) {
                badgeHtml = '<span class="path-step__badge path-step__badge--new">新概念</span>';
            } else if (isLearned) {
                badgeHtml = '<span class="path-step__badge path-step__badge--learned">已学</span>';
            }

            html += '<li class="path-step-item" data-keyword="' + escapeAttr(keyword) + '" data-index="' + i + '">' +
                '<span class="path-step__index ' + indexClass + '">' + indexLabel + '</span>' +
                '<div class="path-step__content">' +
                    '<span class="path-step__keyword">' + escapeHtml(keyword) + badgeHtml + '</span>' +
                    '<div class="path-step__reason">' + escapeHtml(item.reason || '') + '</div>' +
                '</div>' +
            '</li>';
        }

        _stepList.innerHTML = html;

        // 绑定点击事件：跳转概念
        bindStepClickEvents();
    }

    /**
     * 绑定步骤项点击事件
     */
    function bindStepClickEvents() {
        if (!_stepList) return;

        var steps = _stepList.querySelectorAll('.path-step-item');
        steps.forEach(function (step) {
            step.addEventListener('click', function () {
                var kw = this.getAttribute('data-keyword');
                if (kw) {
                    AppEventBus.publish('PATH_STEP_CLICK', { keyword: kw });
                }
            });

            // 仅对 keyword 加 hover 光标
            var kwEl = step.querySelector('.path-step__keyword');
            if (kwEl) kwEl.style.cursor = 'pointer';
        });
    }

    /**
     * 渲染路线图顶部学习进度条
     *
     * @param {Array} items - 步骤项数组
     * @param {Array} learnedKeywords - 已学关键词
     */
    function renderRouteProgress(items, learnedKeywords) {
        // 移除旧进度条
        var oldBar = document.getElementById('path-route-progress');
        if (oldBar) oldBar.remove();

        var total = items.length;
        if (total === 0) return;

        var learned = 0;
        items.forEach(function (item) {
            if (learnedKeywords.indexOf(item.keyword) !== -1) learned++;
        });

        var pct = Math.round((learned / total) * 100);

        var progressEl = document.createElement('div');
        progressEl.className = 'path-route-progress';
        progressEl.id = 'path-route-progress';
        progressEl.innerHTML =
            '<div class="path-route-progress__text">学习进度 ' + learned + '/' + total + ' (' + pct + '%)</div>' +
            '<div class="path-route-progress__bar">' +
                '<div class="path-route-progress__fill" style="width:' + pct + '%"></div>' +
            '</div>';

        // 插入到 header 之后
        var header = _routePanel.querySelector('.path-route-header');
        if (header && header.nextSibling) {
            _routePanel.insertBefore(progressEl, header.nextSibling);
        } else {
            _routePanel.insertBefore(progressEl, _routePanel.firstChild);
        }
    }

    function renderRouteActions(pathData) {
        var ultraBtn = document.getElementById('path-ultra-detail-btn');
        if (!ultraBtn) return;

        var pathType = pathData.path_type || 'standard';
        var relatedPath = pathData.ultra_detail_path || null;

        ultraBtn.style.display = '';
        ultraBtn.removeAttribute('data-path-id');

        if (pathType === 'ultra_detail') {
            if (pathData.parent_path_id) {
                ultraBtn.textContent = '查看普通版';
                ultraBtn.setAttribute('data-action', 'view');
                ultraBtn.setAttribute('data-path-id', pathData.parent_path_id);
            } else {
                ultraBtn.style.display = 'none';
            }
            return;
        }

        if (relatedPath && relatedPath.id) {
            ultraBtn.textContent = '查看超详细版';
            ultraBtn.setAttribute('data-action', 'view');
            ultraBtn.setAttribute('data-path-id', relatedPath.id);
        } else {
            ultraBtn.textContent = '生成超详细规划';
            ultraBtn.setAttribute('data-action', 'generate');
        }
    }

    // ---- 工具函数 ----

    function escapeHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    }

    function escapeAttr(str) {
        return str.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function formatTime(dateStr) {
        if (!dateStr) return '';
        try {
            // 后端已统一使用上海时区 (Asia/Shanghai)，时间字符串为本地时间
            var d = new Date(dateStr.replace(' ', 'T'));
            if (isNaN(d.getTime())) return dateStr;
            return d.getFullYear() + '-' +
                String(d.getMonth() + 1).padStart(2, '0') + '-' +
                String(d.getDate()).padStart(2, '0');
        } catch (e) {
            return dateStr;
        }
    }

    /**
     * 把日期字符串渲染成相对时间文本：
     *   < 1min => 刚刚
     *   < 60min => N 分钟前
     *   < 24h => N 小时前
     *   < 30d => N 天前
     *   else => YYYY-MM-DD
     */
    function formatRelativeTime(dateStr) {
        if (!dateStr) return '';
        try {
            var d = new Date(String(dateStr).replace(' ', 'T'));
            if (isNaN(d.getTime())) return dateStr;
            var diff = Date.now() - d.getTime();
            if (diff < 60 * 1000) return '刚刚';
            if (diff < 60 * 60 * 1000) return Math.floor(diff / 60000) + ' 分钟前';
            if (diff < 24 * 60 * 60 * 1000) return Math.floor(diff / 3600000) + ' 小时前';
            if (diff < 30 * 24 * 60 * 60 * 1000) return Math.floor(diff / 86400000) + ' 天前';
            return formatTime(dateStr);
        } catch (e) {
            return dateStr;
        }
    }

    // ---- 路径列表控制 ----

    function openPathList() {
        createPathList();
        if (_pathListEl) _pathListEl.classList.add('path-list-panel--visible');
    }

    function closePathList() {
        if (_pathListEl) _pathListEl.classList.remove('path-list-panel--visible');
    }

    // ---- 公开 API ----

    window.PathView = {
        init: init,
        openPlanner: openPlanner,
        closePlanner: closePlanner,
        appendMessage: appendMessage,
        beginStreamingAiMessage: beginStreamingAiMessage,
        appendStreamingAiDelta: appendStreamingAiDelta,
        finalizeStreamingAiMessage: finalizeStreamingAiMessage,
        abandonStreamingAiMessage: abandonStreamingAiMessage,
        showTypingIndicator: showTypingIndicator,
        hideTypingIndicator: hideTypingIndicator,
        clearChatArea: clearChatArea,
        clearInput: clearInput,
        setInputDisabled: setInputDisabled,
        showConfirmBar: showConfirmBar,
        hideConfirmBar: hideConfirmBar,
        setConfirmBarLoading: setConfirmBarLoading,
        showAutoConfirmBar: showAutoConfirmBar,
        hideAutoConfirmBar: hideAutoConfirmBar,
        openRoutePanel: openRoutePanel,
        closeRoutePanel: closeRoutePanel,
        renderStepList: renderStepList,
        renderRouteProgress: renderRouteProgress,
        renderRouteActions: renderRouteActions,
        openPathList: openPathList,
        closePathList: closePathList,
        renderPathList: renderPathList,
        renderPathDraftList: renderPathDraftList,
        positionPlanner: positionPlanner
    };

})();
