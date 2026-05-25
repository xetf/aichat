/**
 * @module ChatUI
 * @description 聊天对话框UI。消息列表渲染、气泡生成、自动滚动到底部，
 *              新增：思考模式开关 + 思考内容折叠面板（基于后端 ai_reasoning 配置）。
 * @author Marx-Nexus Team
 * @version 1.1.0
 * @dependencies event-bus.js, config.js
 *
 * @example
 *   AppChatUI.init();
 *   AppChatUI.addMessage('user', '什么是剩余价值？');
 *   AppChatUI.beginAssistantStreaming({ withThinking: true });
 *   AppChatUI.appendAssistantThinking('我先想想 ...');
 *   AppChatUI.appendAssistantDelta('剩余价值是 ...');
 *   AppChatUI.finalizeAssistantMessage('剩余价值是 ...（完整文本）');
 */
(function () {
    'use strict';

    /** SVG 灯泡（currentColor 跟随父 color） */
    var LIGHTBULB_SVG =
        '<svg class="chat-dialog__reasoning-svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' +
          '<path d="M9 18h6"/>' +
          '<path d="M10 22h4"/>' +
          '<path d="M15.09 14c.18-.98.65-1.74 1.41-2.5A4.65 4.65 0 0 0 18 8 6 6 0 0 0 6 8c0 1 .23 2.23 1.5 3.5A4.61 4.61 0 0 1 8.91 14"/>' +
        '</svg>';

    /** @type {HTMLElement|null} 聊天对话框容器 */
    var $chatDialogElement = null;
    /** @type {HTMLElement|null} 消息列表容器 */
    var $messagesElement = null;
    /** @type {HTMLElement|null} 输入框元素引用 */
    var $inputFieldRef = null;
    /** @type {HTMLElement|null} 发送按钮元素引用 */
    var $sendBtnRef = null;
    /** @type {HTMLElement|null} 思考模式开关 chip */
    var $reasoningToggle = null;

    /** @type {boolean} 聊天对话框是否可见 */
    var isVisible = false;
    /** @type {boolean} 聊天是否正在发送中（防暴击锁） */
    var isSending = false;
    /** @type {HTMLElement|null} AI 思考中占位气泡（三点） */
    var $thinkingBubble = null;

    /** @type {boolean} 思考模式是否开启（会话内记忆） */
    var reasoningEnabled = false;
    /** @type {{supported:boolean, has_default:boolean, effort_label:string}} 运行时推理能力配置 */
    var reasoningConfig = { supported: true, has_default: false, effort_label: '' };

    /** Sticky-scroll：靠近底部则自动跟随，用户上滑后停住 */
    var STICKY_THRESHOLD_PX = 40;
    var atBottom = true;

    // ---- 流式状态 ----
    /** @type {HTMLElement|null} 当前流式 assistant 气泡 */
    var $streamingBubble = null;
    /** @type {HTMLElement|null} 气泡内的思考折叠面板 */
    var $streamingThinking = null;
    /** @type {HTMLElement|null} 思考面板内的 <pre> 文本容器 */
    var $streamingThinkingPre = null;
    /** @type {string} 已累积正文 */
    var streamingBuf = '';
    /** @type {string} 已累积思考文本 */
    var streamingThinkingBuf = '';
    /** @type {number} 思考起始时间戳 */
    var streamingThinkingStartAt = 0;
    /** @type {number} 上次正文渲染时间戳，用于节流 */
    var streamingLastRenderAt = 0;
    /** @type {string} 上次 stable 文本，用于跳过未变化的重渲 */
    var streamingLastStable = '';

    function init() {
        buildChatDialogDOM();
        bindEvents();
    }

    function buildChatDialogDOM() {
        $chatDialogElement = document.createElement('div');
        $chatDialogElement.className = 'chat-dialog';
        $chatDialogElement.style.display = 'none';

        $messagesElement = document.createElement('div');
        $messagesElement.className = 'chat-dialog__messages';
        $messagesElement.addEventListener('scroll', function () {
            var distance = $messagesElement.scrollHeight - $messagesElement.scrollTop - $messagesElement.clientHeight;
            atBottom = distance <= STICKY_THRESHOLD_PX;
        }, { passive: true });

        var $inputArea = document.createElement('div');
        $inputArea.className = 'chat-dialog__input-area';

        // 思考模式 chip：点击切换开/关；disabled 由 reasoningConfig.supported 决定
        $reasoningToggle = document.createElement('button');
        $reasoningToggle.type = 'button';
        $reasoningToggle.className = 'chat-dialog__reasoning-toggle';
        $reasoningToggle.id = 'chat-reasoning-toggle';
        $reasoningToggle.setAttribute('aria-pressed', 'false');
        $reasoningToggle.innerHTML = '<span class="chat-dialog__reasoning-icon">' + LIGHTBULB_SVG + '</span><span class="chat-dialog__reasoning-label">思考</span>';
        $reasoningToggle.addEventListener('click', toggleReasoning);

        $inputFieldRef = document.createElement('input');
        $inputFieldRef.type = 'text';
        $inputFieldRef.className = 'chat-dialog__input';
        $inputFieldRef.placeholder = '输入你的疑问...';
        $inputFieldRef.id = 'chat-input-field';

        $sendBtnRef = document.createElement('button');
        $sendBtnRef.className = 'chat-dialog__send-btn';
        $sendBtnRef.textContent = '发送';
        $sendBtnRef.id = 'chat-send-btn';

        $inputArea.appendChild($reasoningToggle);
        $inputArea.appendChild($inputFieldRef);
        $inputArea.appendChild($sendBtnRef);

        $chatDialogElement.appendChild($messagesElement);
        $chatDialogElement.appendChild($inputArea);

        applyReasoningToggleState();
        loadReasoningConfig();
    }

    /**
     * 拉取 /api/app-settings.php 的 ai_reasoning 配置，同步到 chip 状态。
     * - reasoning_effort = 'none' → 开关 disabled 置灰
     * - has_default=true → 默认开启
     * - 其他 → 默认关闭，可手动开启
     */
    function loadReasoningConfig() {
        if (!window.AppConfig || !AppConfig.API_BASE_URL) return;
        try {
            fetch(AppConfig.API_BASE_URL + '/app-settings.php', { credentials: 'include' })
                .then(function (r) { return r.json(); })
                .then(function (j) {
                    var info = (j && j.data && j.data.ai_reasoning) ? j.data.ai_reasoning : null;
                    if (!info) return;
                    reasoningConfig = {
                        supported: !!info.supported,
                        has_default: !!info.has_default,
                        effort_label: info.effort_label || ''
                    };
                    if (reasoningConfig.supported && reasoningConfig.has_default) {
                        reasoningEnabled = true;
                    }
                    applyReasoningToggleState();
                })
                .catch(function () { /* 静默降级 */ });
        } catch (e) { /* 静默 */ }
    }

    function toggleReasoning() {
        if (!reasoningConfig.supported) return; // disabled 状态不响应
        reasoningEnabled = !reasoningEnabled;
        applyReasoningToggleState();
    }

    function applyReasoningToggleState() {
        if (!$reasoningToggle) return;
        var disabled = !reasoningConfig.supported;
        $reasoningToggle.disabled = disabled;
        $reasoningToggle.classList.toggle('is-disabled', disabled);
        $reasoningToggle.classList.toggle('is-active', !disabled && reasoningEnabled);
        $reasoningToggle.setAttribute('aria-pressed', (!disabled && reasoningEnabled) ? 'true' : 'false');
        if (disabled) {
            $reasoningToggle.title = '当前模型被标记为"非推理模型"（admin 提供商.reasoning_effort = none），不支持深度思考';
        } else if (reasoningEnabled) {
            $reasoningToggle.title = '思考模式已开启' + (reasoningConfig.effort_label ? '（强度：' + reasoningConfig.effort_label + '）' : '') + '。点击关闭。';
        } else {
            $reasoningToggle.title = '点击开启思考模式。AI 会先思考再回答，思考过程可折叠查看。';
        }
    }

    function bindEvents() {
        if ($sendBtnRef) {
            $sendBtnRef.addEventListener('click', handleSendMessage);
        }
        if ($inputFieldRef) {
            $inputFieldRef.addEventListener('keydown', function (event) {
                if (event.key === 'Enter' && !event.shiftKey) {
                    event.preventDefault();
                    handleSendMessage();
                }
            });
        }
    }

    function handleSendMessage() {
        if (!$inputFieldRef) return;
        var message = $inputFieldRef.value.trim();
        if (!message) return;
        if (isSending) return;

        var currentKeyword = AppBreadcrumb.getCurrentKeyword();
        if (!currentKeyword) return;

        isSending = true;
        lockInput();

        addMessage('user', message);
        $inputFieldRef.value = '';
        showThinking();

        AppEventBus.publish('QNA_MESSAGE_SENT', {
            keyword: currentKeyword,
            message: message,
            reasoning: reasoningConfig.supported && reasoningEnabled
        });
    }

    function unlockSending() {
        isSending = false;
        hideThinking();
        unlockInput();
    }

    function showThinking() {
        if (!$messagesElement) return;
        hideThinking();

        $thinkingBubble = document.createElement('div');
        $thinkingBubble.className = 'chat-dialog__message chat-dialog__message--assistant chat-dialog__thinking';

        var dotsContainer = document.createElement('span');
        dotsContainer.className = 'chat-dialog__typing-dots';
        for (var i = 0; i < 3; i++) {
            var dot = document.createElement('span');
            dot.className = 'chat-dialog__typing-dot';
            dot.style.animationDelay = (i * 0.15) + 's';
            dotsContainer.appendChild(dot);
        }
        $thinkingBubble.appendChild(dotsContainer);
        $messagesElement.appendChild($thinkingBubble);
        forceScrollToBottom();
    }

    function hideThinking() {
        if ($thinkingBubble && $thinkingBubble.parentNode) {
            $thinkingBubble.parentNode.removeChild($thinkingBubble);
            $thinkingBubble = null;
        }
    }

    function show() {
        if (isVisible) return;
        isVisible = true;

        var $deepDiveElement = document.querySelector('.panel__deep-dive__content');
        if ($deepDiveElement && $chatDialogElement) {
            $deepDiveElement.appendChild($chatDialogElement);
            $chatDialogElement.style.display = 'block';
        }
        resetState();
        AppEventBus.publish('QNA_DIALOG_OPENED', {});
    }

    function resetState() {
        clearMessages();
        hideThinking();
        isSending = false;
        unlockInput();
    }

    function hide() {
        isVisible = false;
        if ($chatDialogElement && $chatDialogElement.parentNode) {
            $chatDialogElement.parentNode.removeChild($chatDialogElement);
        }
    }

    function addMessage(role, content) {
        if (!$messagesElement) return;
        var $messageBubble = document.createElement('div');
        $messageBubble.className = 'chat-dialog__message chat-dialog__message--' + role;

        if (role === 'assistant' && window.AppMarkdown) {
            $messageBubble.className += ' markdown-body';
            $messageBubble.innerHTML = window.AppMarkdown.render(content);
        } else {
            $messageBubble.textContent = content;
        }

        $messagesElement.appendChild($messageBubble);
        forceScrollToBottom();
    }

    /**
     * 创建一条空的 assistant 流式气泡。
     *
     * @param {Object}  [opts]
     * @param {boolean} [opts.withThinking] 是否预插入思考折叠面板（应在已开启思考模式时传 true）
     */
    function beginAssistantStreaming(opts) {
        if (!$messagesElement) return;
        if ($streamingBubble) {
            try { finalizeAssistantMessage(streamingBuf); } catch (e) {}
        }

        // 流式气泡接管思考气泡的位置：先移除"思考中"3 点占位
        hideThinking();

        var $bubble = document.createElement('div');
        $bubble.className = 'chat-dialog__message chat-dialog__message--assistant markdown-body';

        var withThinking = !!(opts && opts.withThinking);
        var thinkingHtml = '';
        if (withThinking) {
            thinkingHtml =
                '<details class="chat-stream__thinking" open>' +
                  '<summary class="chat-stream__thinking-summary">' + LIGHTBULB_SVG + '<span class="chat-stream__thinking-text">思考中</span><span class="chat-stream__thinking-spinner"></span></summary>' +
                  '<pre class="chat-stream__thinking-content"></pre>' +
                '</details>';
        }
        $bubble.innerHTML = thinkingHtml + '<div class="chat-stream__stable"></div><div class="chat-stream__tail"></div>';
        $messagesElement.appendChild($bubble);

        $streamingBubble = $bubble;
        $streamingThinking = withThinking ? $bubble.querySelector('.chat-stream__thinking') : null;
        $streamingThinkingPre = withThinking ? $bubble.querySelector('.chat-stream__thinking-content') : null;
        streamingBuf = '';
        streamingThinkingBuf = '';
        streamingThinkingStartAt = 0;
        streamingLastRenderAt = 0;
        streamingLastStable = '';

        forceScrollToBottom();
    }

    /**
     * 累积一段思考 delta。如果初始未构建思考面板（用户关闭了开关但后端仍返回 reasoning），
     * 也会在气泡顶部动态创建。
     */
    function appendAssistantThinking(text) {
        if (!$streamingBubble || !text) return;
        if (!$streamingThinking) {
            var $details = document.createElement('details');
            $details.className = 'chat-stream__thinking';
            $details.open = true;
            $details.innerHTML =
                '<summary class="chat-stream__thinking-summary">' + LIGHTBULB_SVG + '<span class="chat-stream__thinking-text">思考中</span><span class="chat-stream__thinking-spinner"></span></summary>' +
                '<pre class="chat-stream__thinking-content"></pre>';
            $streamingBubble.insertBefore($details, $streamingBubble.firstChild);
            $streamingThinking = $details;
            $streamingThinkingPre = $details.querySelector('.chat-stream__thinking-content');
        }
        if (streamingThinkingStartAt === 0) {
            streamingThinkingStartAt = Date.now();
        }
        streamingThinkingBuf += text;
        if ($streamingThinkingPre) {
            $streamingThinkingPre.textContent = streamingThinkingBuf;
        }
        autoScrollIfSticky();
    }

    /**
     * 累积一段正文 delta。120ms 节流渲染避免高频回流。
     */
    function appendAssistantDelta(text) {
        if (!$streamingBubble || !text) return;
        streamingBuf += text;

        var now = Date.now();
        if (now - streamingLastRenderAt < 120) return;
        streamingLastRenderAt = now;
        renderStreamingNow();
    }

    function renderStreamingNow() {
        if (!$streamingBubble) return;

        var stableEl = $streamingBubble.querySelector('.chat-stream__stable');
        var tailEl = $streamingBubble.querySelector('.chat-stream__tail');

        if (!stableEl || !tailEl) {
            // 兜底：split 容器缺失（异常情况）退回全量渲染
            if (window.AppMarkdown) {
                $streamingBubble.innerHTML = window.AppMarkdown.render(streamingBuf);
            } else {
                $streamingBubble.textContent = streamingBuf;
            }
            autoScrollIfSticky();
            return;
        }

        var lastBoundary = streamingBuf.lastIndexOf('\n\n');
        var stableText, tailText;
        if (lastBoundary === -1) {
            stableText = '';
            tailText = streamingBuf;
        } else {
            stableText = streamingBuf.slice(0, lastBoundary);
            tailText = streamingBuf.slice(lastBoundary + 2);
        }

        if (stableText !== streamingLastStable) {
            streamingLastStable = stableText;
            if (stableText && window.AppMarkdown) {
                stableEl.innerHTML = window.AppMarkdown.render(stableText);
            } else if (stableText) {
                stableEl.textContent = stableText;
            } else {
                stableEl.innerHTML = '';
            }
        }
        if (tailText !== tailEl.textContent) {
            tailEl.textContent = tailText;
        }
        autoScrollIfSticky();
    }

    /**
     * 流结束：用 fullText 做最终 markdown 渲染并清理流式状态；
     * 思考面板（如有）以"已思考 N 秒"折叠态保留在气泡顶部。
     */
    function finalizeAssistantMessage(fullText) {
        if (!$streamingBubble) return;
        var text = (typeof fullText === 'string' && fullText !== '') ? fullText : streamingBuf;

        var thinkingHtml = '';
        if ($streamingThinking && streamingThinkingBuf) {
            var elapsed = streamingThinkingStartAt > 0
                ? Math.max(1, Math.round((Date.now() - streamingThinkingStartAt) / 1000))
                : 0;
            var summaryText = elapsed > 0 ? ('已思考 ' + elapsed + ' 秒') : '思考过程';
            thinkingHtml =
                '<details class="chat-stream__thinking is-done">' +
                  '<summary class="chat-stream__thinking-summary">' + LIGHTBULB_SVG + '<span class="chat-stream__thinking-text">' + escapeHtmlSafe(summaryText) + '</span></summary>' +
                  '<pre class="chat-stream__thinking-content">' + escapeHtmlSafe(streamingThinkingBuf) + '</pre>' +
                '</details>';
        }

        var bodyHtml = window.AppMarkdown ? window.AppMarkdown.render(text) : escapeHtmlSafe(text);
        $streamingBubble.innerHTML = thinkingHtml + bodyHtml;
        autoScrollIfSticky();

        $streamingBubble = null;
        $streamingThinking = null;
        $streamingThinkingPre = null;
        streamingBuf = '';
        streamingThinkingBuf = '';
        streamingThinkingStartAt = 0;
        streamingLastRenderAt = 0;
        streamingLastStable = '';
    }

    function escapeHtmlSafe(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;');
    }

    function lockInput() {
        var $inputField = document.getElementById('chat-input-field');
        var $sendBtn = document.getElementById('chat-send-btn');
        if ($inputField) $inputField.disabled = true;
        if ($sendBtn) $sendBtn.disabled = true;
    }

    function unlockInput() {
        var $inputField = document.getElementById('chat-input-field');
        var $sendBtn = document.getElementById('chat-send-btn');
        if ($inputField) $inputField.disabled = false;
        if ($sendBtn) $sendBtn.disabled = false;
    }

    function clearMessages() {
        if ($messagesElement) {
            $messagesElement.innerHTML = '';
        }
        atBottom = true;
    }

    function forceScrollToBottom() {
        if (!$messagesElement) return;
        $messagesElement.scrollTop = $messagesElement.scrollHeight;
        atBottom = true;
    }

    function autoScrollIfSticky() {
        if (!$messagesElement) return;
        if (atBottom) {
            $messagesElement.scrollTop = $messagesElement.scrollHeight;
        }
    }

    window.AppChatUI = {
        init: init,
        show: show,
        hide: hide,
        addMessage: addMessage,
        beginAssistantStreaming: beginAssistantStreaming,
        appendAssistantDelta: appendAssistantDelta,
        appendAssistantThinking: appendAssistantThinking,
        finalizeAssistantMessage: finalizeAssistantMessage,
        lockInput: lockInput,
        unlockInput: unlockInput,
        unlockSending: unlockSending,
        clearMessages: clearMessages,
        isReasoningEnabled: function () { return reasoningConfig.supported && reasoningEnabled; },
        getReasoningConfig: function () { return Object.assign({}, reasoningConfig); }
    };

})();
