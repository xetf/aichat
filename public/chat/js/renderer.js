(function () {
    'use strict';

    function escapeHtml(text) {
        return String(text || '').replace(/[&<>'"]/g, function (char) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                "'": '&#39;',
                '"': '&quot;'
            }[char];
        });
    }

    function formatTime(text) {
        if (!text) {
            return '';
        }
        return String(text).slice(5, 16);
    }

    function formatBytes(bytes) {
        bytes = parseInt(bytes || 0, 10);
        if (!bytes || bytes < 0) {
            return '';
        }
        if (bytes < 1024) {
            return bytes + ' B';
        }
        if (bytes < 1024 * 1024) {
            return (bytes / 1024).toFixed(1).replace(/\.0$/, '') + ' KB';
        }
        return (bytes / 1024 / 1024).toFixed(1).replace(/\.0$/, '') + ' MB';
    }

    function roleLabel(role) {
        if (role === 'user') {
            return 'User';
        }
        if (role === 'assistant') {
            return 'AI';
        }
        return role || 'Message';
    }

    var STICKY_THRESHOLD_PX = 48;
    var messageListAtBottom = true;
    var messageNavItems = [];
    var messageNavActiveId = null;
    var messageNavSignature = '';
    var messageNavTicking = false;
    var suppressMessageNavigatorRender = false;
    var messageNavMobileState = {
        touching: false,
        startIndex: 0,
        selectedIndex: 0,
        lastY: 0,
        stepRemainder: 0,
        loadingOlder: false,
        loadingNewer: false,
        pendingCommit: false
    };
    var MESSAGE_NAV_WINDOW_SIZE = 5;
    var MESSAGE_NAV_ITEM_GAP_PX = 40;
    var MOBILE_MESSAGE_NAV_STEP_PX = 30;
    var MESSAGE_NAV_PREVIEW_ROW_CENTER_OFFSET_PX = 28;
    var MESSAGE_NAV_PREVIEW_ROW_HEIGHT_PX = 30;
    var MESSAGE_NAV_PREVIEW_GAP_PX = 10;
    var MESSAGE_NAV_PREVIEW_VERTICAL_PADDING_PX = 24;
    var historyLoadTimer = null;

    function getMessageList() {
        return document.getElementById('message-list');
    }

    function ensureMessageScrollBound() {
        var list = getMessageList();
        if (!list || list.__chatScrollBound) {
            return;
        }
        list.__chatScrollBound = true;
        list.addEventListener('scroll', function () {
            var distance = list.scrollHeight - list.scrollTop - list.clientHeight;
            messageListAtBottom = distance <= STICKY_THRESHOLD_PX;
            updateScrollBottomButton(distance);
            scheduleMessageNavigatorActiveUpdate();
            clearTimeout(historyLoadTimer);
            historyLoadTimer = setTimeout(function () {
                if (list.scrollTop < 80 && ChatState.state.hasMoreHistory && !ChatState.state.historyLoading) {
                    if (typeof window.ChatApp_loadMoreHistory === 'function') {
                        window.ChatApp_loadMoreHistory();
                    }
                } else if (distance < 80 && ChatState.state.hasMoreNewer && !ChatState.state.historyLoading) {
                    if (typeof window.ChatApp_loadMoreNewerHistory === 'function') {
                        window.ChatApp_loadMoreNewerHistory();
                    }
                }
            }, 150);
        }, { passive: true });
    }

    function isMobileViewport() {
        return window.matchMedia && window.matchMedia('(max-width: 900px)').matches;
    }

    function updateScrollBottomButton(distance) {
        var btn = document.getElementById('scroll-bottom-btn');
        if (!btn) {
            return;
        }
        if (distance > 180 && ChatState.state.messages.length) {
            btn.hidden = false;
            btn.classList.add('is-visible');
        } else {
            btn.classList.remove('is-visible');
            btn.hidden = true;
        }
    }

    function autoScrollIfSticky() {
        ensureMessageScrollBound();
        if (messageListAtBottom) {
            scrollToBottom();
        }
    }

    // 把 <file type="..." name="...">...</file> 块从流式/最终文本中剥离。
    // 完整块直接删除；流式中未闭合的 <file> 用占位提示替代，避免暴露文件原文。
    function stripFileBlocks(text) {
        var raw = String(text || '');
        raw = raw.replace(/<file\b[^>]*>[\s\S]*?<\/file>/gi, '');
        var openIndex = raw.search(/<file\b[^>]*>/i);
        if (openIndex !== -1) {
            raw = raw.slice(0, openIndex) + '\n\n_📄 正在生成文件…_\n';
        }
        return raw;
    }

    function renderMarkdownLite(text) {
        var raw = stripFileBlocks(text);
        // 把 markdown 图片占位为不可见 token，避免 HTML 转义破坏 data: URL
        // 允许三类 URL：
        //   1) 完整 http(s)
        //   2) data:image/... base64
        //   3) 本站相对路径 /chat/api/image.php?... （本地化后的图片）
        var imgPlaceholders = [];
        var imageHosts = []; // 用来识别紧跟在图片后的「下载」链接
        var imgUrlRegex = /!\[([^\]]*)\]\((https?:\/\/[^\s)]+|data:image\/[^\s)]+|\/chat\/api\/image\.php\?[^\s)]+)\)/g;
        raw = raw.replace(imgUrlRegex, function (_, alt, url) {
            var idx = imgPlaceholders.push({ alt: alt || 'image', url: url }) - 1;
            // 记录"图片基础 URL"（去掉 query），用于识别同源下载链接
            var base = url.split('?')[0];
            if (imageHosts.indexOf(base) === -1) { imageHosts.push(base); }
            return '__CHAT_IMG_' + idx + '__';
        });

        // 把紧跟图片的「下载/原图」链接转成极简按钮 token，避免被默认蓝色链接样式污染
        // 匹配：[任意文本](图片同基础 URL 的任何 query)，或 [下载]/[原图]/[查看大图] 这种语义标签 + 任意 URL
        var downloadPlaceholders = [];
        if (imageHosts.length) {
            raw = raw.replace(/\s*\[([^\]]+)\]\((https?:\/\/[^\s)]+|data:image\/[^\s)]+|\/chat\/api\/[^\s)]+)\)/g, function (whole, label, url) {
                var base = url.split('?')[0];
                var isSameImage = imageHosts.indexOf(base) !== -1;
                var labelText = String(label).trim();
                // 宽松匹配：label 含【下载/原图/查看大图/查看原图/download】字样即识别
                // （兼容中转站常见的 [下载⬇️] / [👁查看原图] 这种带 emoji 的）
                var isDownloadLabel = /下载|原图|查看大图|查看原图|download|view\s+image/i.test(labelText);
                if (isSameImage || isDownloadLabel) {
                    var idx = downloadPlaceholders.push({ label: labelText || '下载', url: url }) - 1;
                    return ' __CHAT_DL_' + idx + '__';
                }
                return whole;
            });
        }

        // 交给主站完整 Markdown 渲染器（表格/标题/列表/引用/链接/斜体/粗体/代码块）
        var html = window.AppMarkdown ? window.AppMarkdown.render(raw) : escapeHtml(raw).replace(/\n/g, '<br>');

        // 还原图片 token 为真正的 <img>
        html = html.replace(/__CHAT_IMG_(\d+)__/g, function (_, idx) {
            var item = imgPlaceholders[parseInt(idx, 10)];
            if (!item) { return ''; }
            var safeAlt = escapeHtml(item.alt);
            return '<img class="message-content__image" src="' + escapeHtml(item.url) + '" alt="' + safeAlt + '" loading="lazy">';
        });

        // 还原下载 token 为极简白色按钮
        html = html.replace(/__CHAT_DL_(\d+)__/g, function (_, idx) {
            var item = downloadPlaceholders[parseInt(idx, 10)];
            if (!item) { return ''; }
            return '<a class="message-image-download" href="' + escapeHtml(item.url) + '" target="_blank" rel="noopener noreferrer" download>'
                + '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v12m0 0-4-4m4 4 4-4M5 20h14"/></svg>'
                + '<span>' + escapeHtml(item.label) + '</span>'
                + '</a>';
        });
        return html;
    }

    function isLastAssistantMessage(message) {
        if (!message || message.role !== 'assistant') {
            return false;
        }
        var last = ChatState.state.messages[ChatState.state.messages.length - 1];
        if (!last || last.role !== 'assistant') {
            return false;
        }
        return String(last.id) === String(message.id);
    }

    function isLastUserMessage(message) {
        if (!message || message.role !== 'user') {
            return false;
        }
        for (var i = ChatState.state.messages.length - 1; i >= 0; i--) {
            if (ChatState.state.messages[i].role === 'user') {
                return String(ChatState.state.messages[i].id) === String(message.id);
            }
        }
        return false;
    }

    function findLastUserMessage() {
        for (var i = ChatState.state.messages.length - 1; i >= 0; i--) {
            if (ChatState.state.messages[i].role === 'user') {
                return ChatState.state.messages[i];
            }
        }
        return null;
    }

    function isReplyToLastUserMessage(message, userMessage) {
        if (!message || message.role !== 'assistant' || !userMessage || !isLastAssistantMessage(message)) {
            return false;
        }
        if (message.parent_user_message_id) {
            return String(message.parent_user_message_id) === String(userMessage.id);
        }
        var userIndex = -1;
        var assistantIndex = -1;
        ChatState.state.messages.forEach(function (item, index) {
            if (String(item.id) === String(userMessage.id)) {
                userIndex = index;
            }
            if (String(item.id) === String(message.id)) {
                assistantIndex = index;
            }
        });
        return userIndex >= 0 && assistantIndex > userIndex;
    }

    function isEditingMessage(message) {
        var editing = ChatState.state.editingMessage;
        return !!(editing && message && String(editing.id) === String(message.id));
    }

    function renderActionIcon(name) {
        if (name === 'copy') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="9" y="9" width="10" height="10" rx="2"></rect><path d="M5 15V7a2 2 0 0 1 2-2h8"></path></svg>';
        }
        if (name === 'regenerate') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M20 12a8 8 0 0 1-13.7 5.7"></path><path d="M4 12A8 8 0 0 1 17.7 6.3"></path><path d="M7 18H3v-4"></path><path d="M17 6h4v4"></path></svg>';
        }
        if (name === 'edit') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 20h4l10-10-4-4L4 16v4Z"></path><path d="m14 6 4 4"></path></svg>';
        }
        if (name === 'quote') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M7 7h10M7 12h8M7 17h5"></path><path d="M4 4h16v16H4z"></path></svg>';
        }
        if (name === 'delete') {
            return '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16"></path><path d="M10 11v6M14 11v6"></path><path d="M6 7l1 14h10l1-14"></path><path d="M9 7V4h6v3"></path></svg>';
        }
        return '';
    }

    function renderMessageActions(message) {
        var html = '<button type="button" class="message-action-btn copy-message-btn" aria-label="复制消息" title="复制">' + renderActionIcon('copy') + '</button>';
        html += '<button type="button" class="message-action-btn quote-message-btn" aria-label="引用消息" title="引用">' + renderActionIcon('quote') + '</button>';
        var lastUserMessage = findLastUserMessage();
        if (message.role === 'user' && isLastUserMessage(message) && !ChatState.state.streaming) {
            html += '<button type="button" class="message-action-btn edit-message-btn" aria-label="编辑消息" title="编辑">' + renderActionIcon('edit') + '</button>';
        } else if (isReplyToLastUserMessage(message, lastUserMessage) && !ChatState.state.streaming) {
            html += '<button type="button" class="message-action-btn edit-message-btn" data-edit-message-id="' + escapeHtml(String(lastUserMessage.id)) + '" aria-label="编辑上一条用户消息" title="编辑上一条提问">' + renderActionIcon('edit') + '</button>';
        }
        if (message.role === 'assistant' && isLastAssistantMessage(message) && !ChatState.state.streaming) {
            html += '<button type="button" class="message-action-btn regenerate-message-btn" aria-label="重新生成" title="重新生成">' + renderActionIcon('regenerate') + '</button>';
        }
        if (!ChatState.state.streaming) {
            html += '<button type="button" class="message-action-btn delete-message-btn" aria-label="删除消息" title="删除">' + renderActionIcon('delete') + '</button>';
        }
        if (message.status === 'streaming') {
            // 思考阶段不显示底部"生成中"：等正文真正开始流式后再亮。
            // 判定"正文已开始"的标准：content 去掉 <file> 块和空白后非空。
            var visibleContent = stripFileBlocks(String(message.content || '')).replace(/\s+/g, '');
            if (visibleContent !== '') {
                html += '<span class="typing-dot">生成中</span>';
            }
        } else if (message.status === 'cancelled') {
            html += '<span class="typing-dot">已停止</span>';
        } else if (message.status === 'failed') {
            html += '<span class="typing-dot">生成失败</span>';
        }
        return html;
    }

    function renderAssistantPlaceholder() {
        return '<div class="assistant-placeholder" role="status" aria-live="polite">正在回复</div>';
    }

    function buildToolStepsNode(message) {
        var steps = message.tool_steps || (message.metadata && message.metadata.tool_steps);
        if (!Array.isArray(steps) || !steps.length) {
            return null;
        }
        var details = document.createElement('details');
        details.className = 'message-tool-steps';
        var hasFailure = steps.some(function (s) { return s && s.status === 'failed'; });
        var inFlight = steps.some(function (s) { return s && s.status !== 'completed' && s.status !== 'failed'; });
        var label = hasFailure ? '工具调用（含失败）' : (inFlight ? '工具调用中…' : '工具调用 · ' + steps.length);
        var summary = document.createElement('summary');
        summary.className = 'message-tool-steps__summary';
        summary.textContent = label;
        details.appendChild(summary);

        var list = document.createElement('div');
        list.className = 'message-tool-steps__list';
        steps.forEach(function (step) {
            var row = document.createElement('div');
            var status = String(step.status || '');
            row.className = 'message-tool-step' + (status ? ' is-' + status : '');
            var stateLabel = status === 'completed' ? '已调用' : (status === 'failed' ? '调用失败' : '调用中');
            var summaryText = step.summary ? ' · ' + step.summary : '';
            row.textContent = stateLabel + ' ' + (step.title || step.tool_name || '工具') + summaryText;
            list.appendChild(row);
        });
        details.appendChild(list);
        if (inFlight) {
            details.open = true;
        }
        return details;
    }

    function buildGeneratedFilesNode(message) {
        var files = (message.metadata && Array.isArray(message.metadata.generated_files)) ? message.metadata.generated_files : [];
        if (!files.length) {
            return null;
        }
        var wrap = document.createElement('div');
        wrap.className = 'message-files';
        files.forEach(function (file) {
            if (!file || !file.url) { return; }
            var card = document.createElement('div');
            card.className = 'message-file-card';

            var icon = document.createElement('span');
            icon.className = 'message-file-card__icon';
            icon.textContent = fileIconFor(file.type, file.mime, file.name);

            var meta = document.createElement('div');
            meta.className = 'message-file-card__meta';
            var nameRow = document.createElement('div');
            nameRow.className = 'message-file-card__name';
            nameRow.textContent = file.name || '下载文件';
            var subRow = document.createElement('div');
            subRow.className = 'message-file-card__sub';
            var subParts = [];
            if (file.type) { subParts.push(String(file.type).toUpperCase()); }
            if (file.size) { subParts.push(formatBytes(file.size)); }
            subRow.textContent = subParts.join(' · ');
            meta.appendChild(nameRow);
            if (subRow.textContent) { meta.appendChild(subRow); }

            var actions = document.createElement('div');
            actions.className = 'message-file-card__actions';
            var download = document.createElement('a');
            download.className = 'message-file-card__btn';
            download.href = file.url;
            download.target = '_blank';
            download.rel = 'noopener';
            download.setAttribute('download', file.name || '');
            download.title = '下载';
            download.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 4v10"/><path d="m7 11 5 5 5-5"/><path d="M5 19h14"/></svg>';
            actions.appendChild(download);

            if (String(file.type || '').toLowerCase() === 'html') {
                var preview = document.createElement('a');
                preview.className = 'message-file-card__btn';
                preview.href = file.url + (file.url.indexOf('?') === -1 ? '?preview=1' : '&preview=1');
                preview.target = '_blank';
                preview.rel = 'noopener';
                preview.title = '预览';
                preview.innerHTML = '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/><circle cx="12" cy="12" r="3"/></svg>';
                actions.appendChild(preview);
            }

            card.appendChild(icon);
            card.appendChild(meta);
            card.appendChild(actions);
            wrap.appendChild(card);
        });
        return wrap.children.length ? wrap : null;
    }

    function fileIconFor(type, mime, name) {
        var t = String(type || '').toLowerCase();
        if (t === 'html') { return '🌐'; }
        if (t === 'md' || t === 'markdown') { return '📝'; }
        if (t === 'txt') { return '📄'; }
        if (t === 'docx' || /word/i.test(String(mime || ''))) { return '📘'; }
        if (t === 'xlsx' || /sheet|excel/i.test(String(mime || ''))) { return '📊'; }
        if (t === 'pptx' || /presentation|powerpoint/i.test(String(mime || ''))) { return '📽️'; }
        if (/\.pdf$/i.test(String(name || ''))) { return '📕'; }
        return '📄';
    }

    function renderMessageContent(content, message, options) {
        var raw = String(message.content || '');
        if (message.role === 'assistant' && message.status === 'streaming' && raw.trim() === '') {
            if (message.reasoning_status_only) {
                content.innerHTML = '';
                delete content.dataset.lastStableText;
                return;
            }
            if (shouldShowPendingImageAttachment(message)) {
                content.innerHTML = '';
                delete content.dataset.lastStableText;
                return;
            }
            content.innerHTML = renderAssistantPlaceholder(message);
            delete content.dataset.lastStableText;
            return;
        }
        if (options.streamingSplit) {
            renderStreamingContent(content, raw);
        } else {
            content.innerHTML = renderMarkdownLite(raw);
            delete content.dataset.lastStableText;
        }
    }

    function setEmptyMode(isEmpty) {
        var app = document.getElementById('chat-app');
        if (app) {
            app.classList.toggle('has-empty-chat', !!isEmpty);
        }
    }

    function renderConversations() {
        var list = document.getElementById('conversation-list');
        var current = ChatState.state.currentConversation;
        list.innerHTML = '';
        list.classList.toggle('is-search-mode', !!(ChatState.state.search && ChatState.state.search.active));

        if (ChatState.state.search && ChatState.state.search.active) {
            renderSearchResults();
            return;
        }

        if (!ChatState.state.conversations.length) {
            var empty = document.createElement('div');
            empty.className = 'conversation-empty';
            empty.textContent = '暂无会话';
            list.appendChild(empty);
            return;
        }

        ChatState.state.conversations.forEach(function (conversation) {
            var item = document.createElement('div');
            item.className = 'conversation-item' + (current && String(current.id) === String(conversation.id) ? ' active' : '');
            item.dataset.id = conversation.id;
            item.setAttribute('role', 'button');
            item.tabIndex = 0;
            item.innerHTML = '<span class="conversation-item-title">' + escapeHtml(conversation.title || '新对话') + '</span>' +
                '<span class="conversation-item-time">' + escapeHtml(formatTime(conversation.updated_at)) + '</span>' +
                '<button type="button" class="conversation-item-action" aria-label="更多操作" aria-haspopup="true" aria-expanded="false">' +
                    '<svg viewBox="0 0 24 24" aria-hidden="true">' +
                        '<circle cx="5" cy="12" r="1.6"></circle>' +
                        '<circle cx="12" cy="12" r="1.6"></circle>' +
                        '<circle cx="19" cy="12" r="1.6"></circle>' +
                    '</svg>' +
                '</button>' +
                '<div class="conversation-item-menu" hidden>' +
                    '<button type="button" class="conversation-item-menu__btn" data-action="rename">' +
                        '<svg viewBox="0 0 24 24" aria-hidden="true">' +
                            '<path d="M4 20h4l10-10-4-4L4 16v4Z"></path>' +
                            '<path d="m14 6 4 4"></path>' +
                        '</svg>' +
                        '<span>重命名</span>' +
                    '</button>' +
                    '<button type="button" class="conversation-item-menu__btn" data-action="archive">' +
                        '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M4 7h16v11a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V7Z"></path><path d="M7 4h10l1 3H6l1-3Z"></path></svg>' +
                        '<span>归档</span>' +
                    '</button>' +
                    '<button type="button" class="conversation-item-menu__btn danger" data-action="delete">' +
                        '<svg viewBox="0 0 24 24" aria-hidden="true">' +
                            '<path d="M4 7h16"></path>' +
                            '<path d="M10 11v6M14 11v6"></path>' +
                            '<path d="M6 7l1 14h10l1-14"></path>' +
                            '<path d="M9 7V4h6v3"></path>' +
                        '</svg>' +
                        '<span>删除</span>' +
                    '</button>' +
                '</div>';
            list.appendChild(item);
        });
    }

    function highlightSearchTerms(text, terms) {
        var safe = escapeHtml(text || '');
        var list = Array.isArray(terms) ? terms.filter(Boolean).slice(0, 8) : [];
        list.sort(function (a, b) {
            return String(b).length - String(a).length;
        });
        list.forEach(function (term) {
            var escaped = String(term).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
            if (!escaped) {
                return;
            }
            safe = safe.replace(new RegExp(escaped, 'gi'), function (match) {
                return '<mark>' + match + '</mark>';
            });
        });
        return safe;
    }

    function renderSearchResults() {
        var list = document.getElementById('conversation-list');
        if (!list) {
            return;
        }
        var search = ChatState.state.search || {};
        list.innerHTML = '';
        list.classList.toggle('is-search-mode', !!search.active);

        if (search.loading && (!search.results || !search.results.length)) {
            var loading = document.createElement('div');
            loading.className = 'conversation-search-state';
            loading.textContent = '搜索中...';
            list.appendChild(loading);
            return;
        }

        if (search.error) {
            var error = document.createElement('div');
            error.className = 'conversation-search-state is-error';
            error.textContent = search.error;
            list.appendChild(error);
            return;
        }

        if (!search.results || !search.results.length) {
            var empty = document.createElement('div');
            empty.className = 'conversation-search-state';
            empty.textContent = '没有找到相关消息';
            list.appendChild(empty);
            return;
        }

        var groups = [];
        var byId = {};
        search.results.forEach(function (result) {
            var key = String(result.conversation_id);
            if (!byId[key]) {
                byId[key] = {
                    conversation_id: result.conversation_id,
                    title: result.conversation_title || '新对话',
                    archived: !!result.conversation_archived,
                    updated_at: result.conversation_updated_at || '',
                    items: []
                };
                groups.push(byId[key]);
            }
            byId[key].items.push(result);
        });

        groups.forEach(function (group) {
            var groupNode = document.createElement('section');
            groupNode.className = 'conversation-search-group';
            groupNode.dataset.conversationId = group.conversation_id;
            groupNode.innerHTML = '<button type="button" class="conversation-search-group__head" data-conversation-id="' + escapeHtml(String(group.conversation_id)) + '">' +
                '<span class="conversation-search-group__title">' + escapeHtml(group.title || '新对话') + '</span>' +
                '<span class="conversation-search-group__meta">' + (group.archived ? '归档 · ' : '') + escapeHtml(formatTime(group.updated_at)) + '</span>' +
                '</button>';
            group.items.forEach(function (result) {
                var item = document.createElement('button');
                item.type = 'button';
                item.className = 'conversation-search-result';
                item.dataset.conversationId = result.conversation_id;
                item.dataset.messageId = result.message_id;
                item.innerHTML = '<span class="conversation-search-result__meta">' +
                    '<span>' + escapeHtml(roleLabel(result.message_role)) + '</span>' +
                    '<span>' + escapeHtml(formatTime(result.message_created_at)) + '</span>' +
                    '</span>' +
                    '<span class="conversation-search-result__snippet">' + highlightSearchTerms(result.snippet || '', result.matched_terms || search.terms || []) + '</span>';
                groupNode.appendChild(item);
            });
            list.appendChild(groupNode);
        });

        if (search.hasMore) {
            var more = document.createElement('button');
            more.type = 'button';
            more.className = 'conversation-search-more';
            more.dataset.action = 'load-more-search';
            more.disabled = !!search.loading;
            more.textContent = search.loading ? '加载中...' : '加载更多结果';
            list.appendChild(more);
        }
    }

    function renderHeader() {
        var current = ChatState.state.currentConversation;
        var switcher = document.getElementById('model-switcher');
        if (switcher) {
            switcher.title = current ? (current.title || '新对话') : '新对话';
        }
    }

    function renderMessages() {
        ensureMessageScrollBound();
        var list = getMessageList();
        list.innerHTML = '';
        setEmptyMode(!ChatState.state.messages.length);

        if (!ChatState.state.messages.length) {
            var empty = document.createElement('div');
            empty.className = 'empty-state';
            list.appendChild(empty);
            messageListAtBottom = true;
            renderMessageNavigator();
            updateScrollBottomButton(0);
            return;
        }

        suppressMessageNavigatorRender = true;
        ChatState.state.messages.forEach(function (message) {
            appendMessageElement(message);
        });
        suppressMessageNavigatorRender = false;
        renderMessageNavigator();
        if (ChatState.state.anchorMessageId) {
            var anchorId = ChatState.state.anchorMessageId;
            ChatState.set({ anchorMessageId: null });
            scrollToMessage(anchorId);
        } else {
            scrollToBottom();
        }
    }

    function appendMessageElement(message) {
        var list = document.getElementById('message-list');
        setEmptyMode(false);
        var row = document.createElement('article');
        var roleClass = message.role === 'user' ? 'user' : 'assistant';
        var statusClass = message.status === 'streaming' ? ' is-streaming' : '';
        var editingClass = isEditingMessage(message) ? ' is-editing-message' : '';
        row.className = 'message-row ' + roleClass + statusClass + editingClass;
        row.dataset.messageId = message.id;
        row.id = 'chat-message-' + message.id;

        var avatar = document.createElement('div');
        avatar.className = 'message-avatar';
        avatar.textContent = message.role === 'user' ? '你' : 'AI';

        var body = document.createElement('div');
        body.className = 'message-body';

        if (message.role === 'assistant') {
            body.appendChild(buildReasoningSection(message));
        }

        if (isEditingMessage(message)) {
            body.appendChild(buildInlineEditNode(message));
            row.appendChild(avatar);
            row.appendChild(body);
            list.appendChild(row);
            return;
        }

        var content = document.createElement('div');
        content.className = 'message-content markdown-body';
        renderMessageContent(content, message, {});

        var mediaNode = buildMessageMediaNode(message);
        var attachmentsNode = buildAttachmentsNode(message, { skipImages: !!mediaNode });
        var referencesNode = buildReferencesNode(message);
        var versionsNode = buildVersionNode(message);
        var generatedFilesNode = message.role === 'assistant' ? buildGeneratedFilesNode(message) : null;

        var actions = document.createElement('div');
        actions.className = 'message-actions';
        actions.innerHTML = renderMessageActions(message);

        if (referencesNode) {
            body.appendChild(referencesNode);
        }
        if (mediaNode) {
            body.appendChild(mediaNode);
        }
        if (attachmentsNode && message.role === 'user') {
            body.appendChild(attachmentsNode);
        }
        body.appendChild(content);
        if (generatedFilesNode) {
            body.appendChild(generatedFilesNode);
        }
        if (attachmentsNode && message.role !== 'user') {
            body.appendChild(attachmentsNode);
        }
        if (versionsNode) {
            body.appendChild(versionsNode);
        }
        body.appendChild(actions);
        row.appendChild(avatar);
        row.appendChild(body);
        list.appendChild(row);
        if (!suppressMessageNavigatorRender) {
            renderMessageNavigator();
        }
    }

    function messagePreview(message, index) {
        var text = String((message && message.content) || '').replace(/<file\b[^>]*>[\s\S]*?<\/file>/gi, '').replace(/\s+/g, ' ').trim();
        if (!text) {
            text = '用户消息';
        }
        if (text.length > 34) {
            text = text.slice(0, 34) + '...';
        }
        return text;
    }

    function getMessageNavIndex(id) {
        return messageNavItems.findIndex(function (item) {
            return item.id === String(id || '');
        });
    }

    function clampMessageNavStart(start) {
        var maxStart = Math.max(0, messageNavItems.length - MESSAGE_NAV_WINDOW_SIZE);
        return Math.max(0, Math.min(maxStart, start || 0));
    }

    function getMobileMessageNavStart(activeId) {
        var activeIndex = getMessageNavIndex(activeId);
        if (activeIndex < 0) {
            activeIndex = messageNavItems.length - 1;
        }
        return clampMessageNavStart(activeIndex - MESSAGE_NAV_WINDOW_SIZE + 1);
    }

    function getMobileMessageNavItems() {
        messageNavMobileState.startIndex = clampMessageNavStart(messageNavMobileState.startIndex);
        var shown = messageNavItems.slice(
            messageNavMobileState.startIndex,
            messageNavMobileState.startIndex + MESSAGE_NAV_WINDOW_SIZE
        );
        messageNavMobileState.selectedIndex = Math.max(0, Math.min(shown.length - 1, messageNavMobileState.selectedIndex || 0));
        return shown;
    }

    function getMobileMessageNavSelectedItem() {
        var shown = getMobileMessageNavItems();
        return shown[messageNavMobileState.selectedIndex] || null;
    }

    function getMobileMessageNavIndexFromY(nav, clientY, count) {
        var total = Math.max(1, count || 1);
        if (total === 1) {
            return 0;
        }
        var rect = nav.getBoundingClientRect();
        var pad = Math.min(24, rect.height * 0.16);
        var top = rect.top + pad;
        var height = Math.max(1, rect.height - pad * 2);
        var ratio = (clientY - top) / height;
        return Math.max(0, Math.min(total - 1, Math.round(ratio * (total - 1))));
    }

    function updateMobileMessageNavSelection() {
        var nav = document.getElementById('message-navigator');
        if (!nav || nav.hidden || !messageNavItems.length) {
            return;
        }
        var shown = getMobileMessageNavItems();
        var selected = shown[messageNavMobileState.selectedIndex] || shown[shown.length - 1];
        if (!selected) {
            return;
        }
        setMessageNavigatorActive(selected.id);
        renderMessageNavigatorTrack(shown, selected.id);
        renderMessageNavigatorPreview([selected], selected.id);
    }

    function moveMobileMessageNavSelection(direction) {
        if (messageNavMobileState.loadingOlder || messageNavMobileState.loadingNewer) {
            return;
        }
        var shown = getMobileMessageNavItems();
        if (!shown.length) {
            return;
        }
        if (direction < 0) {
            if (messageNavMobileState.selectedIndex > 0) {
                messageNavMobileState.selectedIndex -= 1;
                updateMobileMessageNavSelection();
                return;
            }
            if (messageNavMobileState.startIndex > 0) {
                messageNavMobileState.startIndex -= 1;
                messageNavMobileState.selectedIndex = 0;
                updateMobileMessageNavSelection();
                return;
            }
            loadMobileMessageNavHistory('older');
            return;
        }
        if (messageNavMobileState.selectedIndex < shown.length - 1) {
            messageNavMobileState.selectedIndex += 1;
            updateMobileMessageNavSelection();
            return;
        }
        if (messageNavMobileState.startIndex + shown.length < messageNavItems.length) {
            messageNavMobileState.startIndex += 1;
            messageNavMobileState.selectedIndex = shown.length - 1;
            updateMobileMessageNavSelection();
            return;
        }
        loadMobileMessageNavHistory('newer');
    }

    function loadMobileMessageNavHistory(direction) {
        var older = direction === 'older';
        var loadFn = older ? window.ChatApp_loadMoreHistory : window.ChatApp_loadMoreNewerHistory;
        if (typeof loadFn !== 'function') {
            return;
        }
        if (older) {
            if (!ChatState.state.hasMoreHistory || messageNavMobileState.loadingOlder) {
                return;
            }
            messageNavMobileState.loadingOlder = true;
        } else {
            if (!ChatState.state.hasMoreNewer || messageNavMobileState.loadingNewer) {
                return;
            }
            messageNavMobileState.loadingNewer = true;
        }
        var nav = document.getElementById('message-navigator');
        var selectedBefore = getMobileMessageNavSelectedItem();
        if (nav) {
            nav.classList.add('is-loading');
        }
        Promise.resolve(loadFn()).then(function (loaded) {
            renderMessageNavigator();
            var selectedIndex = selectedBefore ? getMessageNavIndex(selectedBefore.id) : -1;
            if (older) {
                var targetOlderIndex = loaded && selectedIndex > 0 ? selectedIndex - 1 : selectedIndex;
                if (targetOlderIndex < 0) {
                    targetOlderIndex = 0;
                }
                messageNavMobileState.startIndex = clampMessageNavStart(targetOlderIndex);
                messageNavMobileState.selectedIndex = 0;
            } else {
                var targetNewerIndex = selectedIndex >= 0 ? selectedIndex + (loaded ? 1 : 0) : messageNavItems.length - 1;
                targetNewerIndex = Math.max(0, Math.min(messageNavItems.length - 1, targetNewerIndex));
                messageNavMobileState.startIndex = clampMessageNavStart(targetNewerIndex - MESSAGE_NAV_WINDOW_SIZE + 1);
                messageNavMobileState.selectedIndex = Math.max(0, Math.min(MESSAGE_NAV_WINDOW_SIZE - 1, targetNewerIndex - messageNavMobileState.startIndex));
            }
            updateMobileMessageNavSelection();
        }).catch(function () {
            updateMobileMessageNavSelection();
        }).finally(function () {
            if (older) {
                messageNavMobileState.loadingOlder = false;
            } else {
                messageNavMobileState.loadingNewer = false;
            }
            if (nav) {
                nav.classList.remove('is-loading');
            }
            if (messageNavMobileState.pendingCommit) {
                messageNavMobileState.pendingCommit = false;
                commitMobileMessageNavSelection();
            }
        });
    }

    function commitMobileMessageNavSelection() {
        var selected = getMobileMessageNavSelectedItem();
        if (selected) {
            scrollToMessage(selected.id);
        }
    }

    function endMobileMessageNavTouch(nav, commit) {
        if (!messageNavMobileState.touching) {
            return;
        }
        messageNavMobileState.touching = false;
        messageNavMobileState.stepRemainder = 0;
        if (nav) {
            nav.classList.remove('is-touching');
            nav.__chatMobileGestureHandled = true;
        }
        if (commit) {
            if (messageNavMobileState.loadingOlder || messageNavMobileState.loadingNewer) {
                messageNavMobileState.pendingCommit = true;
                return;
            }
            commitMobileMessageNavSelection();
        } else {
            messageNavMobileState.pendingCommit = false;
            updateMessageNavigatorActive();
        }
    }

    function bindMessageNavigatorTouch(nav) {
        if (!nav || nav.__chatMobileNavBound) {
            return;
        }
        nav.__chatMobileNavBound = true;
        nav.addEventListener('pointerdown', function (event) {
            if (!isMobileViewport() || nav.hidden || !messageNavItems.length) {
                return;
            }
            event.preventDefault();
            if (nav.setPointerCapture && event.pointerId != null) {
                try {
                    nav.setPointerCapture(event.pointerId);
                } catch (e) {}
            }
            var activeIndex = getMessageNavIndex(messageNavActiveId);
            if (activeIndex < 0) {
                activeIndex = messageNavItems.length - 1;
            }
            messageNavMobileState.touching = true;
            messageNavMobileState.pendingCommit = false;
            messageNavMobileState.loadingOlder = false;
            messageNavMobileState.loadingNewer = false;
            messageNavMobileState.startIndex = getMobileMessageNavStart(messageNavActiveId || (messageNavItems[activeIndex] && messageNavItems[activeIndex].id));
            var shown = getMobileMessageNavItems();
            messageNavMobileState.selectedIndex = getMobileMessageNavIndexFromY(nav, event.clientY || 0, shown.length);
            messageNavMobileState.lastY = event.clientY || 0;
            messageNavMobileState.stepRemainder = 0;
            nav.classList.add('is-touching');
            updateMobileMessageNavSelection();
        });
        nav.addEventListener('pointermove', function (event) {
            if (!messageNavMobileState.touching) {
                return;
            }
            event.preventDefault();
            var y = event.clientY || messageNavMobileState.lastY || 0;
            var dy = y - messageNavMobileState.lastY;
            messageNavMobileState.lastY = y;
            messageNavMobileState.stepRemainder += dy;
            while (messageNavMobileState.stepRemainder <= -MOBILE_MESSAGE_NAV_STEP_PX) {
                messageNavMobileState.stepRemainder += MOBILE_MESSAGE_NAV_STEP_PX;
                moveMobileMessageNavSelection(-1);
            }
            while (messageNavMobileState.stepRemainder >= MOBILE_MESSAGE_NAV_STEP_PX) {
                messageNavMobileState.stepRemainder -= MOBILE_MESSAGE_NAV_STEP_PX;
                moveMobileMessageNavSelection(1);
            }
        });
        nav.addEventListener('pointerup', function (event) {
            if (!messageNavMobileState.touching) {
                return;
            }
            event.preventDefault();
            endMobileMessageNavTouch(nav, true);
        });
        nav.addEventListener('pointercancel', function () {
            endMobileMessageNavTouch(nav, false);
        });
    }

    function renderMessageNavigator() {
        var nav = document.getElementById('message-navigator');
        if (!nav) {
            return;
        }
        bindMessageNavigatorTouch(nav);
        var track = nav.querySelector('.message-nav-track');
        var preview = nav.querySelector('.message-nav-preview');
        var list = getMessageList();
        var messages = ChatState.state.messages.filter(function (message) {
            return message && message.role === 'user';
        });
        messageNavItems = messages.map(function (message, index) {
            return {
                id: String(message.id),
                role: message.role,
                label: messagePreview(message, index),
                index: index + 1
            };
        });
        if (!track || !list || list.scrollHeight <= list.clientHeight + 24 || messageNavItems.length < 1) {
            nav.hidden = true;
            messageNavSignature = '';
            messageNavActiveId = null;
            if (track) {
                track.innerHTML = '';
            }
            if (preview) {
                preview.innerHTML = '';
                preview.classList.remove('has-items');
            }
            return;
        }
        nav.hidden = false;
        if (messageNavActiveId && !messageNavItems.some(function (item) {
            return item.id === messageNavActiveId;
        })) {
            messageNavActiveId = null;
        }
        var signature = messageNavItems.map(function (item) {
            return item.id + ':' + item.label;
        }).join('|') + ':' + (getMessageList() ? getMessageList().scrollHeight : 0);
        if (signature === messageNavSignature) {
            updateMessageNavigatorActive();
            return;
        }
        messageNavSignature = signature;
        if (!messageNavMobileState.touching) {
            messageNavActiveId = null;
        }
        updateMessageNavigatorActive();
        if (messageNavMobileState.touching) {
            updateMobileMessageNavSelection();
        }
    }

    function scheduleMessageNavigatorActiveUpdate() {
        if (messageNavTicking) {
            return;
        }
        messageNavTicking = true;
        window.requestAnimationFrame(function () {
            messageNavTicking = false;
            updateMessageNavigatorActive();
        });
    }

    function updateMessageNavigatorActive() {
        var list = getMessageList();
        var nav = document.getElementById('message-navigator');
        if (!list || !nav || nav.hidden || !messageNavItems.length) {
            return;
        }
        if (isMobileViewport() && messageNavMobileState.touching) {
            updateMobileMessageNavSelection();
            return;
        }
        var listRect = list.getBoundingClientRect();
        var targetY = listRect.top + Math.min(220, listRect.height * 0.35);
        var active = messageNavItems[0] ? messageNavItems[0].id : null;
        if (isMobileViewport()) {
            active = messageNavActiveId || (messageNavItems[messageNavItems.length - 1] ? messageNavItems[messageNavItems.length - 1].id : null);
            if (active && getMessageNavIndex(active) < 0) {
                active = messageNavItems[messageNavItems.length - 1] ? messageNavItems[messageNavItems.length - 1].id : null;
            }
            var mobileShown = getMessageNavWindowItems(active);
            setMessageNavigatorActive(active);
            renderMessageNavigatorTrack(mobileShown, active);
            renderMessageNavigatorPreview(mobileShown, active);
            return;
        }
        messageNavItems.forEach(function (item) {
            var node = findMessageNode(item.id);
            if (!node) {
                return;
            }
            var rect = node.getBoundingClientRect();
            if (rect.top <= targetY) {
                active = item.id;
            }
        });
        var shown = getMessageNavWindowItems(active);
        setMessageNavigatorActive(active);
        renderMessageNavigatorTrack(shown, active);
        renderMessageNavigatorPreview(shown, active);
    }

    function setMessageNavigatorActive(id) {
        var nextId = String(id || '');
        if (messageNavActiveId === nextId) {
            document.querySelectorAll('.message-nav-item, .message-nav-preview__item').forEach(function (item) {
                item.classList.toggle('is-active', item.dataset.messageId === nextId);
            });
            return;
        }
        messageNavActiveId = nextId;
        document.querySelectorAll('.message-nav-item, .message-nav-preview__item').forEach(function (item) {
            item.classList.toggle('is-active', item.dataset.messageId === messageNavActiveId);
        });
    }

    function renderMessageNavigatorTrack(items, activeId) {
        var nav = document.getElementById('message-navigator');
        if (!nav || nav.hidden) {
            return;
        }
        var track = nav.querySelector('.message-nav-track');
        if (!track) {
            return;
        }
        var shown = items && items.length ? items.slice() : [];
        if (!shown.length) {
            track.innerHTML = '';
            return;
        }
        var layout = getMessageNavWindowLayout(shown, activeId);
        track.innerHTML = shown.map(function (item, index) {
            var top = layout.top + index * MESSAGE_NAV_ITEM_GAP_PX;
            if (isMobileViewport()) {
                top = getMobileMessageNavTickTop(index, shown.length);
            }
            return '<button type="button" class="message-nav-item' + (item.id === String(activeId) ? ' is-active' : '') + '" data-message-id="' + escapeHtml(item.id) + '" title="' + escapeHtml(item.label) + '" aria-label="跳转到' + escapeHtml(item.label) + '" style="top:' + top + 'px">' +
                '<span class="message-nav-item__tick"></span>' +
                '</button>';
        }).join('');
    }

    function getMobileMessageNavTickTop(index, count) {
        var nav = document.getElementById('message-navigator');
        if (!nav) {
            return 0;
        }
        var total = Math.max(1, count || 1);
        var rect = nav.getBoundingClientRect();
        var pad = Math.min(24, rect.height * 0.16);
        if (total === 1) {
            return Math.round(rect.height / 2);
        }
        return Math.round(pad + (rect.height - pad * 2) * (index / (total - 1)));
    }

    function renderMessageNavigatorPreview(items, activeId) {
        var nav = document.getElementById('message-navigator');
        if (!nav || nav.hidden) {
            return;
        }
        var preview = nav.querySelector('.message-nav-preview');
        if (!preview) {
            return;
        }
        var shown = items && items.length ? items.slice() : [];
        if (!shown.length && activeId) {
            var activeItem = messageNavItems.find(function (item) {
                return item.id === String(activeId);
            });
            if (activeItem) {
                shown = [activeItem];
            }
        }
        if (!shown.length) {
            preview.innerHTML = '';
            preview.classList.remove('has-items');
            return;
        }
        preview.innerHTML = shown.map(function (item) {
            return '<button type="button" class="message-nav-preview__item' + (item.id === String(activeId) ? ' is-active' : '') + '" data-message-id="' + escapeHtml(item.id) + '" title="' + escapeHtml(item.label) + '">' +
                '<span class="message-nav-preview__text">' + escapeHtml(item.label) + '</span>' +
                '<span class="message-nav-preview__dash"></span>' +
                '</button>';
        }).join('');
        preview.style.top = (isMobileViewport() ? getMobileMessageNavPreviewTop() : getMessageNavPreviewTop(shown, activeId)) + 'px';
        preview.classList.add('has-items');
    }

    function getMobileMessageNavPreviewTop() {
        var nav = document.getElementById('message-navigator');
        if (!nav) {
            return 0;
        }
        return Math.round(nav.getBoundingClientRect().height / 2);
    }

    function getMessageNavWindowItems(activeId) {
        var activeIndex = messageNavItems.findIndex(function (item) {
            return item.id === String(activeId || '');
        });
        if (activeIndex < 0) {
            activeIndex = messageNavItems.length - 1;
        }
        if (activeIndex < 0) {
            return [];
        }
        return messageNavItems.slice(Math.max(0, activeIndex - MESSAGE_NAV_WINDOW_SIZE + 1), activeIndex + 1);
    }

    function getMessageNavPercent(id) {
        var list = getMessageList();
        var node = findMessageNode(id);
        if (!list || !node) {
            return 0;
        }
        var maxScroll = Math.max(1, list.scrollHeight - list.clientHeight);
        var targetScroll = node.offsetTop - list.clientHeight * 0.35;
        targetScroll = Math.max(0, Math.min(maxScroll, targetScroll));
        return Math.max(2, Math.min(98, Math.round((targetScroll / maxScroll) * 1000) / 10));
    }

    function getMessageNavWindowLayout(items, activeId) {
        var nav = document.getElementById('message-navigator');
        if (!nav) {
            return { top: 80, activeIndex: 0 };
        }
        var shown = items && items.length ? items : [];
        var navRect = nav.getBoundingClientRect();
        var activeIndex = shown.findIndex(function (item) {
            return item.id === String(activeId || '');
        });
        if (activeIndex < 0) {
            activeIndex = shown.length - 1;
        }
        activeIndex = Math.max(0, activeIndex);
        var activeCenter = navRect.height / 2;
        var activeNode = activeId ? findMessageNode(activeId) : null;
        if (activeNode) {
            var activeRect = activeNode.getBoundingClientRect();
            activeCenter = activeRect.top + activeRect.height / 2 - navRect.top;
        }
        var groupHeight = Math.max(0, (shown.length - 1) * MESSAGE_NAV_ITEM_GAP_PX);
        var top = activeCenter - activeIndex * MESSAGE_NAV_ITEM_GAP_PX;
        top = Math.max(24, Math.min(navRect.height - groupHeight - 24, top));
        return { top: Math.round(top), activeIndex: activeIndex };
    }

    function getMessageNavPreviewTop(items, activeId) {
        var nav = document.getElementById('message-navigator');
        if (!nav) {
            return 80;
        }
        var shown = items && items.length ? items : [];
        var navRect = nav.getBoundingClientRect();
        var layout = getMessageNavWindowLayout(shown, activeId);
        var previewHeight = shown.length * MESSAGE_NAV_PREVIEW_ROW_HEIGHT_PX
            + Math.max(0, shown.length - 1) * MESSAGE_NAV_PREVIEW_GAP_PX
            + MESSAGE_NAV_PREVIEW_VERTICAL_PADDING_PX;
        return Math.round(Math.max(0, Math.min(navRect.height - previewHeight, layout.top - MESSAGE_NAV_PREVIEW_ROW_CENTER_OFFSET_PX)));
    }

    function scrollToMessage(id) {
        var node = findMessageNode(id);
        if (!node) {
            return;
        }
        node.scrollIntoView({ block: 'center', behavior: 'smooth' });
        setMessageNavigatorActive(String(id));
        node.classList.add('is-jump-highlight');
        window.setTimeout(function () {
            node.classList.remove('is-jump-highlight');
        }, 900);
    }

    function appendMessagesAndKeepPosition(count) {
        if (count <= 0) {
            return;
        }
        var list = getMessageList();
        var wasAtBottom = false;
        if (list) {
            wasAtBottom = list.scrollHeight - list.scrollTop - list.clientHeight < 80;
        }
        var messages = ChatState.state.messages;
        var start = Math.max(0, messages.length - count);
        suppressMessageNavigatorRender = true;
        for (var i = start; i < messages.length; i++) {
            appendMessageElement(messages[i]);
        }
        suppressMessageNavigatorRender = false;
        renderMessageNavigator();
        if (wasAtBottom) {
            scrollToBottom();
        }
    }

    function findMessageNode(id) {
        var list = getMessageList();
        if (!list) {
            return null;
        }
        var rows = list.querySelectorAll('.message-row');
        for (var i = 0; i < rows.length; i++) {
            if (rows[i].dataset.messageId === String(id)) {
                return rows[i];
            }
        }
        return null;
    }

    function buildInlineEditNode(message) {
        var editing = ChatState.state.editingMessage || {};
        var wrap = document.createElement('div');
        wrap.className = 'message-inline-edit';
        var textarea = document.createElement('textarea');
        textarea.className = 'message-inline-edit__input';
        textarea.value = editing.content || message.content || '';
        textarea.rows = 3;
        textarea.dataset.messageId = message.id;
        var actions = document.createElement('div');
        actions.className = 'message-inline-edit__actions';
        actions.innerHTML = '<button type="button" class="message-inline-edit__btn inline-edit-cancel-btn">取消</button>' +
            '<button type="button" class="message-inline-edit__btn message-inline-edit__btn--send inline-edit-send-btn">发送</button>';
        wrap.appendChild(textarea);
        wrap.appendChild(actions);
        setTimeout(function () {
            textarea.style.height = 'auto';
            textarea.style.height = Math.min(textarea.scrollHeight, 220) + 'px';
            textarea.focus();
            textarea.selectionStart = textarea.value.length;
            textarea.selectionEnd = textarea.value.length;
        }, 0);
        return wrap;
    }

    function buildMessageMediaNode(message) {
        if (!message || message.role !== 'user') {
            return null;
        }
        var attachments = Array.isArray(message.attachments) ? message.attachments : [];
        var refs = message.references || (message.metadata && message.metadata.references) || {};
        var images = [];
        (refs.images || []).slice(0, 6).forEach(function (ref) {
            if (!ref) { return; }
            var src = ref.url || '';
            if (!src && ref.id) {
                src = '/chat/api/image.php?id=' + encodeURIComponent(String(ref.id));
            }
            if (!src) { return; }
            images.push({
                source: 'reference',
                src: src,
                name: ref.name || ('#' + ref.id),
                asset_id: ref.id || 0,
                width: parseInt(ref.width || 0, 10) || 0,
                height: parseInt(ref.height || 0, 10) || 0
            });
        });
        var messageContent = String(message.content || '');
        attachments.forEach(function (att) {
            if (!att || att.kind !== 'image') { return; }
            var src = att.url || att.data_url || '';
            if (!src && att.asset_id) {
                src = '/chat/api/image.php?id=' + encodeURIComponent(String(att.asset_id));
            }
            if (!src || messageContent.indexOf(src) !== -1) { return; }
            images.push({
                source: 'upload',
                src: src,
                name: att.name || 'image',
                asset_id: att.asset_id || 0,
                width: parseInt(att.width || 0, 10) || 0,
                height: parseInt(att.height || 0, 10) || 0
            });
        });
        if (!images.length) {
            return null;
        }
        images.sort(function (a, b) {
            if (a.source === b.source) { return 0; }
            return a.source === 'upload' ? -1 : 1;
        });
        var wrap = document.createElement('div');
        wrap.className = 'message-media';
        images.forEach(function (item) {
            var card = document.createElement('div');
            card.className = 'message-media__item message-media__item--' + item.source;
            card.title = item.source === 'reference' ? ('引用图片：' + item.name) : item.name;

            var img = document.createElement('img');
            img.className = 'message-media__image';
            img.src = item.src;
            img.alt = item.name || 'image';
            img.loading = message.status === 'streaming' ? 'eager' : 'lazy';
            img.decoding = 'async';
            if (item.width > 0 && item.height > 0) {
                img.width = item.width;
                img.height = item.height;
            }
            img.addEventListener('click', function () {
                if (window.ChatLightbox) {
                    window.ChatLightbox.open(item.src, item.name || 'image');
                }
            });
            card.appendChild(img);

            if (item.source === 'reference') {
                var badge = document.createElement('span');
                badge.className = 'message-media__badge';
                badge.title = '引用图片';
                badge.textContent = '引用';
                card.appendChild(badge);
            } else if (item.asset_id) {
                var refBtn = document.createElement('button');
                refBtn.type = 'button';
                refBtn.className = 'message-media__ref-btn quote-image-btn';
                refBtn.dataset.assetId = item.asset_id;
                refBtn.dataset.assetUrl = item.src;
                refBtn.setAttribute('aria-label', '引用此图');
                refBtn.title = '引用此图';
                refBtn.textContent = '引用';
                card.appendChild(refBtn);
            }
            wrap.appendChild(card);
        });
        return wrap.children.length ? wrap : null;
    }

    function buildAttachmentsNode(message, options) {
        options = options || {};
        var attachments = Array.isArray(message.attachments) ? message.attachments : [];
        var pendingImage = shouldShowPendingImageAttachment(message);
        if (!attachments.length && !pendingImage) {
            return null;
        }
        var messageContent = String(message.content || '');
        var wrap = document.createElement('div');
        wrap.className = 'message-attachments';
        var hasImageAttachment = false;
        attachments.forEach(function (att) {
            if (!att) { return; }
            if (att.kind === 'image') {
                if (options.skipImages) {
                    return;
                }
                var src = att.url || att.data_url || '';
                if (!src && att.asset_id) {
                    src = '/chat/api/image.php?id=' + encodeURIComponent(String(att.asset_id));
                }
                if (!src) { return; }
                if (src && messageContent.indexOf(src) !== -1) { return; }
                hasImageAttachment = true;
                var img = document.createElement('img');
                img.className = 'message-attachments__image';
                img.src = src;
                img.alt = att.name || 'image';
                img.loading = (message.role === 'user' || message.status === 'streaming') ? 'eager' : 'lazy';
                img.decoding = 'async';
                img.title = att.revised_prompt || att.name || '';
                var width = parseInt(att.width || 0, 10) || 0;
                var height = parseInt(att.height || 0, 10) || 0;
                if (width > 0 && height > 0) {
                    img.width = width;
                    img.height = height;
                    img.style.aspectRatio = String(width) + ' / ' + String(height);
                }
                img.addEventListener('click', function () {
                    if (!img.src) { return; }
                    if (window.ChatLightbox) {
                        window.ChatLightbox.open(img.src, att.name || 'image');
                    }
                });
                var imageCard = document.createElement('div');
                imageCard.className = 'message-attachments__image-card';
                imageCard.appendChild(img);
                if (att.asset_id) {
                    var refBtn = document.createElement('button');
                    refBtn.type = 'button';
                    refBtn.className = 'message-attachments__ref-btn quote-image-btn';
                    refBtn.dataset.assetId = att.asset_id;
                    refBtn.dataset.assetUrl = src;
                    refBtn.setAttribute('aria-label', '引用此图');
                    refBtn.title = '引用此图';
                    refBtn.textContent = '引用';
                    imageCard.appendChild(refBtn);
                }
                wrap.appendChild(imageCard);
            } else if (att.kind === 'file') {
                var card = document.createElement('div');
                card.className = 'message-attachments__file';
                card.innerHTML = '<span class="message-attachments__file-icon">📎</span>' +
                    '<span>' + escapeHtml(att.name || 'file') + '</span>';
                wrap.appendChild(card);
            }
        });
        if (pendingImage && !hasImageAttachment) {
            wrap.appendChild(buildPendingImageAttachment(message));
        }
        return wrap.children.length ? wrap : null;
    }

    function shouldShowPendingImageAttachment(message) {
        if (!message || message.role !== 'assistant' || message.status !== 'streaming') {
            return false;
        }
        var trace = getAgentTrace(message);
        return trace.some(function (item) {
            if (!item || String(item.type || '') !== 'tool') { return false; }
            var name = String(item.tool_name || '');
            var status = String(item.status || '');
            return (name === 'generate_image' || name === 'edit_image') && status !== 'failed';
        });
    }

    function buildPendingImageAttachment(message) {
        var latest = latestImageToolTrace(message);
        var toolName = String((latest && latest.tool_name) || 'generate_image');
        var status = String((latest && latest.status) || 'running');
        var args = (latest && latest.arguments) || {};
        var card = document.createElement('div');
        card.className = 'message-image-placeholder' + (status === 'completed' ? ' is-completed' : '');

        var head = document.createElement('div');
        head.className = 'message-image-placeholder__head';
        var title = document.createElement('strong');
        title.textContent = toolName === 'edit_image' ? '正在修改图片' : '正在生成图片';
        var state = document.createElement('span');
        state.textContent = status === 'completed' ? '整理中' : '运行中';
        head.appendChild(title);
        head.appendChild(state);

        var canvas = document.createElement('div');
        canvas.className = 'message-image-placeholder__canvas';
        var ratio = imagePlaceholderRatio(args);
        if (ratio) {
            canvas.style.aspectRatio = ratio;
        }
        var spinner = document.createElement('span');
        spinner.className = 'message-image-placeholder__spinner';
        canvas.appendChild(spinner);

        card.appendChild(head);
        card.appendChild(canvas);
        return card;
    }

    function latestImageToolTrace(message) {
        var trace = getAgentTrace(message);
        for (var i = trace.length - 1; i >= 0; i--) {
            var item = trace[i];
            var name = String((item && item.tool_name) || '');
            if (String((item && item.type) || '') === 'tool' && (name === 'generate_image' || name === 'edit_image')) {
                return item;
            }
        }
        return null;
    }

    function imagePlaceholderRatio(args) {
        var size = String((args && args.size) || '').trim();
        var match = /^(\d{2,5})\s*[xX*×]\s*(\d{2,5})$/.exec(size);
        if (match) {
            return String(parseInt(match[1], 10) || 1) + ' / ' + String(parseInt(match[2], 10) || 1);
        }
        return '1 / 1';
    }

    function buildReferencesNode(message) {
        var refs = message.references || (message.metadata && message.metadata.references);
        if (!refs || !refs.messages || !refs.messages.length) {
            return null;
        }
        var wrap = document.createElement('div');
        wrap.className = 'message-references';
        (refs.messages || []).slice(0, 3).forEach(function (ref) {
            var item = document.createElement('div');
            item.className = 'message-reference-chip';
            item.textContent = '引用消息：' + (ref.preview || ('#' + ref.id));
            wrap.appendChild(item);
        });
        return wrap.children.length ? wrap : null;
        /*
        (refs.images || []).slice(0, 3).forEach(function (ref) {
            var item = document.createElement('div');
            item.className = 'message-reference-chip message-reference-chip--image';
            var src = ref.url || '';
            if (!src && ref.id) {
                src = '/chat/api/image.php?id=' + encodeURIComponent(String(ref.id));
            }
            item.title = ref.name || ('#' + ref.id);
            item.innerHTML = '<span class="message-reference-chip__thumb" aria-hidden="true">' +
                (src ? '<img src="' + escapeHtml(src) + '" alt="' + escapeHtml(ref.name || ('#' + ref.id)) + '">' : '<span class="message-reference-chip__thumb-fallback">图</span>') +
                '</span>' +
                '<span class="sr-only">引用图片：' + escapeHtml(ref.name || ('#' + ref.id)) + '</span>';
            if (src) {
                item.addEventListener('click', function () {
                    if (window.ChatLightbox) {
                        window.ChatLightbox.open(src, ref.name || ('#' + ref.id));
                    }
                });
            }
            wrap.appendChild(item);
        });
        return wrap.children.length ? wrap : null;
        */
    }

    function buildVersionNode(message) {
        if (message.role !== 'user' || !message.version_total || message.version_total <= 1) {
            return null;
        }
        var wrap = document.createElement('div');
        wrap.className = 'message-version-nav';
        wrap.innerHTML = '<button type="button" class="message-version-btn message-version-prev" aria-label="上一个版本">‹</button>' +
            '<span>' + escapeHtml(String(message.version_index || 1)) + ' / ' + escapeHtml(String(message.version_total)) + '</span>' +
            '<button type="button" class="message-version-btn message-version-next" aria-label="下一个版本">›</button>';
        return wrap;
    }

    function updateMessageElement(message, options) {
        options = options || {};
        var node = document.querySelector('[data-message-id="' + message.id + '"]');
        if (!node) {
            appendMessageElement(message);
            autoScrollIfSticky();
            return;
        }
        if (message.role === 'assistant') {
            var details = node.querySelector('.reasoning-section');
            if (!details) {
                var body = node.querySelector('.message-body');
                body.insertBefore(buildReasoningSection(message), body.firstChild);
            } else {
                syncReasoningSection(details, message);
            }
        }
        node.classList.toggle('is-streaming', message.status === 'streaming');
        var content = node.querySelector('.message-content');
        var actions = node.querySelector('.message-actions');
        renderMessageContent(content, message, options);
        if (!options.skipActions) {
            actions.innerHTML = renderMessageActions(message);
        }
        var staleToolSteps = node.querySelector('.message-tool-steps');
        if (staleToolSteps) {
            staleToolSteps.remove();
        }

        if (!options.skipAttachments) {
            var existingReferences = node.querySelector('.message-references');
            var nextReferences = buildReferencesNode(message);
            if (existingReferences) {
                existingReferences.remove();
            }
            if (nextReferences) {
                content.parentNode.insertBefore(nextReferences, content);
            }
            var existingMedia = node.querySelector('.message-media');
            var nextMedia = buildMessageMediaNode(message);
            if (existingMedia) {
                existingMedia.remove();
            }
            if (nextMedia) {
                content.parentNode.insertBefore(nextMedia, content);
            }
            var existing = node.querySelector('.message-attachments');
            var nextAttachments = buildAttachmentsNode(message, { skipImages: !!nextMedia });
            if (existing) {
                existing.remove();
            }
            if (nextAttachments) {
                if (message.role === 'user') {
                    content.parentNode.insertBefore(nextAttachments, content);
                } else {
                    actions.parentNode.insertBefore(nextAttachments, actions);
                }
            }
        }
        if (message.role === 'assistant') {
            var existingFiles = node.querySelector('.message-files');
            var nextFiles = buildGeneratedFilesNode(message);
            if (existingFiles) {
                existingFiles.remove();
            }
            if (nextFiles) {
                if (content.nextSibling) {
                    content.parentNode.insertBefore(nextFiles, content.nextSibling);
                } else {
                    content.parentNode.appendChild(nextFiles);
                }
            }
        }
        autoScrollIfSticky();
        if (!message.status || message.status !== 'streaming') {
            renderMessageNavigator();
        }
    }

    function renderStreamingContent(content, text) {
        var raw = String(text || '');
        var stableEl = content.querySelector('.chat-stream__stable');
        var tailEl = content.querySelector('.chat-stream__tail');
        if (!stableEl || !tailEl) {
            content.innerHTML = '<div class="chat-stream__stable"></div><div class="chat-stream__tail"></div>';
            stableEl = content.querySelector('.chat-stream__stable');
            tailEl = content.querySelector('.chat-stream__tail');
        }

        var safeRaw = stripFileBlocks(raw);
        var lastBoundary = safeRaw.lastIndexOf('\n\n');
        var stableText = '';
        var tailText = safeRaw;
        if (lastBoundary !== -1) {
            stableText = safeRaw.slice(0, lastBoundary);
            tailText = safeRaw.slice(lastBoundary + 2);
        }

        if (stableText !== content.dataset.lastStableText) {
            content.dataset.lastStableText = stableText;
            if (stableText) {
                stableEl.innerHTML = renderMarkdownLite(stableText);
            } else {
                stableEl.innerHTML = '';
            }
        }
        if (tailText !== tailEl.textContent) {
            tailEl.textContent = tailText;
        }
    }

    function buildReasoningSection(message) {
        var details = document.createElement('details');
        details.className = 'reasoning-section';
        var summary = document.createElement('summary');
        summary.className = 'reasoning-summary';
        summary.innerHTML = '<svg class="reasoning-icon" viewBox="0 0 24 24" aria-hidden="true">' +
                '<path d="M12 3 9.6 8.6 4 11l5.6 2.4L12 19l2.4-5.6L20 11l-5.6-2.4L12 3Z"></path>' +
            '</svg>' +
            '<span class="reasoning-label"></span>' +
            '<svg class="reasoning-caret" viewBox="0 0 24 24" aria-hidden="true"><path d="m6 9 6 6 6-6"></path></svg>';
        summary.addEventListener('click', function () {
            details.dataset.userToggled = '1';
        });
        var content = document.createElement('div');
        content.className = 'reasoning-content';
        details.appendChild(summary);
        details.appendChild(content);
        syncReasoningSection(details, message);
        return details;
    }

    function syncReasoningSection(details, message) {
        var raw = String(message.reasoning_content || '');
        var trace = getAgentTrace(message);
        var hasVisibleToolTrace = hasAgentToolTrace(trace);
        var statusOnly = !!message.reasoning_status_only;
        var hasReasoning = raw.trim().length > 0;
        var hasTrace = trace.length > 0;
        details.hidden = !(hasReasoning || statusOnly || hasTrace);
        details.classList.toggle('is-status-only', statusOnly);
        details.classList.toggle('has-agent-trace', hasVisibleToolTrace);
        var contentNode = details.querySelector('.reasoning-content');
        var labelNode = details.querySelector('.reasoning-label');
        if (contentNode) {
            var traceForContent = hasVisibleToolTrace || !hasReasoning ? trace : [];
            contentNode.hidden = statusOnly && !hasTrace;
            syncReasoningContent(contentNode, statusOnly ? '' : raw, traceForContent);
        }
        if (labelNode) {
            labelNode.textContent = reasoningLabel(message);
        }
        if (statusOnly && !hasTrace) {
            details.open = false;
        } else if (!details.dataset.userToggled) {
            details.open = message.status === 'streaming' && (hasReasoning || hasTrace);
        }
    }

    function syncReasoningContent(contentNode, raw, trace) {
        var key = JSON.stringify({
            raw: raw || '',
            trace: trace || []
        });
        if (contentNode.dataset.renderKey === key) {
            return;
        }
        contentNode.dataset.renderKey = key;
        contentNode.textContent = '';

        var hasFinalThoughtTrace = Array.isArray(trace) && trace.some(function (item) {
            return item && String(item.type || '') === 'thought' && String(item.phase || '') === 'final';
        });

        if (Array.isArray(trace) && trace.length) {
            contentNode.appendChild(buildAgentTraceNode(trace));
        }

        if (String(raw || '').trim() && !hasFinalThoughtTrace) {
            var text = document.createElement('div');
            text.className = 'reasoning-text';
            text.textContent = raw;
            contentNode.appendChild(text);
        }
    }

    function buildAgentTraceNode(trace) {
        var wrap = document.createElement('div');
        wrap.className = 'reasoning-agent-trace';
        trace.forEach(function (item) {
            if (!item) {
                return;
            }
            var type = String(item.type || 'tool');
            var row = document.createElement('div');
            row.className = 'reasoning-agent-trace__item is-' + type + (item.status ? ' is-' + String(item.status) : '');

            var icon = document.createElement('span');
            icon.className = 'reasoning-agent-trace__icon';
            icon.setAttribute('aria-hidden', 'true');
            icon.textContent = type === 'thought' ? '·' : '⌕';
            row.appendChild(icon);

            var body = document.createElement('div');
            body.className = 'reasoning-agent-trace__body';
            if (type === 'thought') {
                var thought = document.createElement('div');
                thought.className = 'reasoning-agent-trace__text';
                thought.textContent = String(item.text || '');
                body.appendChild(thought);
            } else {
                var toolName = String(item.tool_name || '');
                var title = document.createElement('div');
                title.className = 'reasoning-agent-trace__title';
                title.textContent = String(item.label || item.title || item.tool_name || '调用工具');
                title.textContent = String(item.label || traceToolLabel(toolName, String(item.status || '')) || item.title || toolName || '调用工具');
                body.appendChild(title);

                var detail = String(item.detail || traceToolDetail(toolName, item.arguments || {}) || '');
                if (detail) {
                    var detailNode = document.createElement('div');
                    detailNode.className = 'reasoning-agent-trace__detail';
                    detailNode.textContent = detail;
                    body.appendChild(detailNode);
                }

                var summary = String(item.summary || '');
                if (summary) {
                    var summaryDetails = document.createElement('details');
                    summaryDetails.className = 'reasoning-agent-trace__summary';
                    var summaryHead = document.createElement('summary');
                    summaryHead.textContent = item.status === 'failed' ? '查看失败原因' : '展开结果摘要';
                    var summaryBody = document.createElement('div');
                    summaryBody.className = 'reasoning-agent-trace__summary-body';
                    summaryBody.textContent = summary;
                    summaryDetails.appendChild(summaryHead);
                    summaryDetails.appendChild(summaryBody);
                    body.appendChild(summaryDetails);
                }

                var metaText = formatAgentTraceMeta(item);
                if (metaText) {
                    var meta = document.createElement('div');
                    meta.className = 'reasoning-agent-trace__meta';
                    meta.textContent = metaText;
                    body.appendChild(meta);
                }
            }
            row.appendChild(body);
            wrap.appendChild(row);
        });
        return wrap;
    }

    function getAgentTrace(message) {
        if (!message) {
            return [];
        }
        var metadata = message.metadata || {};
        var trace = Array.isArray(message.agent_trace) ? message.agent_trace : (Array.isArray(metadata.agent_trace) ? metadata.agent_trace : null);
        if (trace && trace.length) {
            return trace.filter(isVisibleTraceItem);
        }
        var steps = message.tool_steps || metadata.tool_steps;
        return buildAgentTraceFromSteps(Array.isArray(steps) ? steps : []);
    }

    function buildAgentTraceFromSteps(steps) {
        return steps.filter(function (step) {
            return step && !isInternalToolStep(step);
        }).map(function (step) {
            var toolName = String(step.tool_name || '');
            return {
                type: 'tool',
                tool_name: toolName,
                title: traceToolTitle(toolName, step.title || ''),
                status: String(step.status || ''),
                label: traceToolLabel(toolName, String(step.status || '')),
                detail: traceToolDetail(toolName, step.arguments || {}),
                summary: limitTraceText(String(step.summary || '').replace(/\s+/g, ' ').trim(), 900),
                arguments: step.arguments || {},
                trace_id: String(step.trace_id || ''),
                duration_ms: parseInt(step.duration_ms || 0, 10) || 0,
                tool_run_id: parseInt(step.tool_run_id || 0, 10) || 0
            };
        });
    }

    function isVisibleTraceItem(item) {
        if (!item) {
            return false;
        }
        if (String(item.type || '') === 'thought') {
            return String(item.text || '').trim().length > 0;
        }
        return !(String(item.type || '') === 'tool' && (String(item.tool_name || '') === 'get_current_time' || String(item.tool_name || '') === 'agent_loop' || item.internal || (Object.prototype.hasOwnProperty.call(item, 'visible') && !item.visible)));
    }

    function hasAgentToolTrace(trace) {
        return Array.isArray(trace) && trace.some(function (item) {
            return item && String(item.type || '') === 'tool';
        });
    }

    function isInternalToolStep(step) {
        var toolName = String(step.tool_name || '');
        return toolName === 'get_current_time' || toolName === 'agent_loop' || !!step.internal || (Object.prototype.hasOwnProperty.call(step, 'visible') && !step.visible);
    }

    function traceToolTitle(toolName, fallback) {
        var map = {
            web_search: '联网搜索',
            fetch_url: '读取网页',
            create_txt: '生成 TXT 文件',
            create_markdown: '生成 Markdown 文件',
            create_html: '生成 HTML 文件',
            create_docx: '生成 Word 文件',
            create_xlsx: '生成 Excel 表格',
            create_pptx: '生成 PowerPoint',
            analyze_image: '分析图片',
            generate_image: '生成图片',
            edit_image: '修改图片',
            agent_loop: 'Agent Loop'
        };
        return map[toolName] || fallback || toolName || '工具';
    }

    function traceToolLabel(toolName, status) {
        if (status === 'failed') {
            return '调用失败';
        }
        if (toolName === 'generate_image') {
            return '生成图片';
        }
        if (toolName === 'edit_image') {
            return '修改图片';
        }
        if (toolName === 'analyze_image') {
            return '分析图片';
        }
        if (status && status !== 'completed') {
            return '正在调用';
        }
        if (toolName === 'web_search') {
            return '搜索网页';
        }
        if (toolName === 'fetch_url') {
            return '读取网页';
        }
        if (toolName.indexOf('create_') === 0) {
            return '生成文件';
        }
        return '调用工具';
        if (status === 'failed') {
            return '调用失败';
        }
        if (status && status !== 'completed') {
            return '正在调用';
        }
        if (toolName === 'web_search') {
            return '搜索网页';
        }
        if (toolName === 'fetch_url') {
            return '读取网页';
        }
        if (toolName.indexOf('create_') === 0) {
            return '生成文件';
        }
        return '调用工具';
    }

    function traceToolDetail(toolName, args) {
        args = args || {};
        if (toolName === 'web_search') {
            var safeQuery = limitTraceText(String(args.query || '').trim(), 180);
            var safeCount = parseInt(args.count || 0, 10) || 0;
            return safeQuery ? ('关键词：' + safeQuery + (safeCount ? '；数量：' + safeCount : '')) : '';
        }
        if (toolName === 'fetch_url') {
            var safeUrl = limitTraceText(String(args.url || '').trim(), 240);
            return safeUrl ? ('URL：' + safeUrl) : '';
        }
        if (toolName === 'analyze_image') {
            var analysisParts = [];
            var question = limitTraceText(String(args.question || '').trim(), 240);
            var analysisSourceId = parseInt(args.source_image_id || 0, 10) || 0;
            if (analysisSourceId) {
                analysisParts.push('图片 #' + analysisSourceId);
            }
            if (question) {
                analysisParts.push('问题：' + question);
            }
            return analysisParts.join('；');
        }
        if (toolName === 'generate_image' || toolName === 'edit_image') {
            var imageParts = [];
            var prompt = limitTraceText(String(args.prompt || args.instruction || '').trim(), 240);
            var sourceId = parseInt(args.source_image_id || 0, 10) || 0;
            var imageSize = limitTraceText(String(args.size || '').trim(), 40);
            var quality = limitTraceText(String(args.quality || '').trim(), 40);
            var count = parseInt(args.n || 0, 10) || 0;
            if (prompt) {
                imageParts.push((toolName === 'edit_image' ? '修改要求：' : '提示词：') + prompt);
            }
            if (sourceId) {
                imageParts.push('原图 #' + sourceId);
            }
            if (imageSize) {
                imageParts.push('尺寸：' + imageSize);
            }
            if (quality) {
                imageParts.push('质量：' + quality);
            }
            if (count) {
                imageParts.push('数量：' + count);
            }
            return imageParts.join('；');
        }
        if (toolName.indexOf('create_') === 0) {
            var safeParts = [];
            var safeFilename = limitTraceText(String(args.filename || '').trim(), 180);
            var safeChars = parseInt(args.content_chars || 0, 10) || 0;
            if (safeFilename) {
                safeParts.push('文件名：' + safeFilename);
            }
            if (safeChars) {
                safeParts.push('内容约 ' + safeChars + ' 字符');
            }
            return safeParts.join('；');
        }
        return '';
        if (toolName === 'web_search') {
            var query = limitTraceText(String(args.query || '').trim(), 180);
            var count = parseInt(args.count || 0, 10) || 0;
            return query ? ('关键词：' + query + (count ? '；数量：' + count : '')) : '';
        }
        if (toolName === 'fetch_url') {
            var url = limitTraceText(String(args.url || '').trim(), 240);
            return url ? ('URL：' + url) : '';
        }
        if (toolName.indexOf('create_') === 0) {
            var parts = [];
            var filename = limitTraceText(String(args.filename || '').trim(), 180);
            var chars = parseInt(args.content_chars || 0, 10) || 0;
            if (filename) {
                parts.push('文件名：' + filename);
            }
            if (chars) {
                parts.push('内容约 ' + chars + ' 字符');
            }
            return parts.join('；');
        }
        return '';
    }

    function formatAgentTraceMeta(item) {
        var cleanParts = [];
        if (item.status === 'failed') {
            cleanParts.push('失败');
        }
        var cleanDuration = parseInt(item.duration_ms || 0, 10) || 0;
        if (cleanDuration > 0) {
            cleanParts.push(cleanDuration >= 1000 ? ((cleanDuration / 1000).toFixed(1) + ' 秒') : (cleanDuration + ' ms'));
        }
        return cleanParts.join(' · ');
        var parts = [];
        if (item.status === 'failed') {
            parts.push('失败');
        }
        var duration = parseInt(item.duration_ms || 0, 10) || 0;
        if (duration > 0) {
            parts.push(duration >= 1000 ? ((duration / 1000).toFixed(1) + ' 秒') : (duration + ' ms'));
        }
        return parts.join(' · ');
    }

    function limitTraceText(text, max) {
        text = String(text || '');
        return text.length > max ? text.slice(0, max) + '...' : text;
    }

    function hasReasoningRequestSignal(message) {
        if (!message) {
            return false;
        }
        var metadata = message.metadata || {};
        var request = metadata.request || {};
        return !!(
            request.reasoning_enabled ||
            request.reasoning_observed ||
            parseInt(request.reasoning_chars || 0, 10) > 0 ||
            request.outbound_has_reasoning_signal ||
            String(request.request_reasoning_effort || '').trim()
        );
    }

    function reasoningLabel(message) {
        var trace = getAgentTrace(message);
        var hasThoughtTrace = trace.some(function (item) { return item && String(item.type || '') === 'thought' && String(item.text || '').trim(); });
        var hasToolTrace = trace.some(function (item) { return item && String(item.type || '') === 'tool'; });
        var hasRawReasoning = !message.reasoning_status_only && String(message.reasoning_content || '').trim().length > 0;
        if (message.reasoning_status_only && !hasToolTrace && hasReasoningRequestSignal(message)) {
            if (message.status === 'cancelled') {
                return '已停止思考';
            }
            return message.status === 'streaming' ? '正在思考' : '已思考';
        }
        if (hasToolTrace && (hasThoughtTrace || hasRawReasoning || hasReasoningRequestSignal(message))) {
            return message.status === 'streaming' ? '正在思考与调用工具' : '思考与工具过程';
        }
        if (hasToolTrace) {
            return message.status === 'streaming' ? '正在调用工具' : '工具过程';
        }
        if (hasThoughtTrace || hasRawReasoning) {
            return message.status === 'streaming' ? '正在思考' : '思考过程';
        }
        if (message.reasoning_status_only) {
            return message.status === 'streaming' ? '正在处理' : '已处理';
        }
        return '思考过程';
        var hasTrace = getAgentTrace(message).length > 0;
        if (hasTrace && !message.reasoning_status_only && message.status !== 'streaming') {
            return '思考与工具过程';
        }
        if (message.reasoning_status_only) {
            if (message.status === 'cancelled') {
                return '已停止思考';
            }
            if (message.status === 'streaming' && message.reasoning_status !== 'done' && !(message.content || '').trim()) {
                return '正在思考…';
            }
            return '已思考';
        }
        if (message.status === 'streaming') {
            return (message.content || '').trim() ? '已思考' : '正在思考…';
        }
        return '思考过程';
    }

    function renderUser() {
        var chip = document.getElementById('user-chip');
        var avatar = document.getElementById('user-avatar');
        var nameNode = document.getElementById('user-name');
        var user = ChatState.state.user;
        var name = user ? (user.display_name || user.username || '已登录') : '';
        var initial = name ? name.charAt(0).toUpperCase() : '用';
        if (avatar) {
            avatar.textContent = initial;
        }
        if (nameNode) {
            nameNode.textContent = name;
        }
        if (chip) {
            chip.title = name;
        }
    }

    function setStatus(text) {
        document.getElementById('status-line').textContent = text || '';
    }

    function scrollToBottom() {
        var list = getMessageList();
        if (!list) {
            return;
        }
        list.scrollTo({ top: list.scrollHeight, behavior: 'instant' });
        messageListAtBottom = true;
        updateScrollBottomButton(0);
        scheduleMessageNavigatorActiveUpdate();
    }

    function renderAll() {
        renderConversations();
        renderHeader();
        renderMessages();
        renderUser();
    }

    function renderArchiveConversations() {
        var list = document.getElementById('archive-conversation-list');
        if (!list) {
            return;
        }
        var current = ChatState.state.currentConversation;
        var conversations = ChatState.state.archiveConversations || [];
        list.innerHTML = '';

        if (!conversations.length) {
            var empty = document.createElement('div');
            empty.className = 'conversation-empty';
            empty.textContent = '暂无归档会话';
            list.appendChild(empty);
            return;
        }

        conversations.forEach(function (conversation) {
            var item = document.createElement('div');
            item.className = 'conversation-item' + (current && String(current.id) === String(conversation.id) ? ' active' : '');
            item.dataset.id = conversation.id;
            item.setAttribute('role', 'button');
            item.tabIndex = 0;
            item.innerHTML = '<span class="conversation-item-title">' + escapeHtml(conversation.title || '新对话') + '</span>' +
                '<span class="conversation-item-time">' + escapeHtml(formatTime(conversation.updated_at)) + '</span>' +
                '<button type="button" class="conversation-item-action" aria-label="更多操作" aria-haspopup="true" aria-expanded="false">' +
                    '<svg viewBox="0 0 24 24" aria-hidden="true">' +
                        '<circle cx="5" cy="12" r="1.6"></circle>' +
                        '<circle cx="12" cy="12" r="1.6"></circle>' +
                        '<circle cx="19" cy="12" r="1.6"></circle>' +
                    '</svg>' +
                '</button>' +
                '<div class="conversation-item-menu" hidden>' +
                    '<button type="button" class="conversation-item-menu__btn" data-action="unarchive">' +
                        '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M5 3v18l7-3 7 3V3Z"></path></svg>' +
                        '<span>恢复到主列表</span>' +
                    '</button>' +
                    '<button type="button" class="conversation-item-menu__btn danger" data-action="delete">' +
                        '<svg viewBox="0 0 24 24" aria-hidden="true">' +
                            '<path d="M4 7h16"></path>' +
                            '<path d="M10 11v6M14 11v6"></path>' +
                            '<path d="M6 7l1 14h10l1-14"></path>' +
                            '<path d="M9 7V4h6v3"></path>' +
                        '</svg>' +
                        '<span>删除</span>' +
                    '</button>' +
                '</div>';
            list.appendChild(item);
        });
    }

    function prependMessagesAndRestoreScroll(count, oldScrollHeight) {
        var list = getMessageList();
        if (!list || count <= 0) {
            renderMessages();
            return;
        }
        var messages = ChatState.state.messages;
        var fragment = document.createDocumentFragment();
        for (var i = 0; i < count && i < messages.length; i++) {
            var row = document.createElement('article');
            var message = messages[i];
            var roleClass = message.role === 'user' ? 'user' : 'assistant';
            var statusClass = message.status === 'streaming' ? ' is-streaming' : '';
            var editingClass = isEditingMessage(message) ? ' is-editing-message' : '';
            row.className = 'message-row ' + roleClass + statusClass + editingClass;
            row.dataset.messageId = message.id;
            row.id = 'chat-message-' + message.id;

            var avatar = document.createElement('div');
            avatar.className = 'message-avatar';
            avatar.textContent = message.role === 'user' ? '你' : 'AI';

            var body = document.createElement('div');
            body.className = 'message-body';

            if (message.role === 'assistant') {
                body.appendChild(buildReasoningSection(message));
            }

            if (isEditingMessage(message)) {
                body.appendChild(buildInlineEditNode(message));
                row.appendChild(avatar);
                row.appendChild(body);
                fragment.appendChild(row);
                continue;
            }

            var content = document.createElement('div');
            content.className = 'message-content markdown-body';
            renderMessageContent(content, message, {});

            var mediaNode = buildMessageMediaNode(message);
            var attachmentsNode = buildAttachmentsNode(message, { skipImages: !!mediaNode });
            var referencesNode = buildReferencesNode(message);
            var versionsNode = buildVersionNode(message);
            var generatedFilesNode = message.role === 'assistant' ? buildGeneratedFilesNode(message) : null;

            var actions = document.createElement('div');
            actions.className = 'message-actions';
            actions.innerHTML = renderMessageActions(message);

            if (referencesNode) {
                body.appendChild(referencesNode);
            }
            if (mediaNode) {
                body.appendChild(mediaNode);
            }
            if (attachmentsNode && message.role === 'user') {
                body.appendChild(attachmentsNode);
            }
            body.appendChild(content);
            if (generatedFilesNode) {
                body.appendChild(generatedFilesNode);
            }
            if (attachmentsNode && message.role !== 'user') {
                body.appendChild(attachmentsNode);
            }
            if (versionsNode) {
                body.appendChild(versionsNode);
            }
            body.appendChild(actions);
            row.appendChild(avatar);
            row.appendChild(body);
            fragment.appendChild(row);
        }
        var firstChild = list.firstChild;
        if (firstChild) {
            list.insertBefore(fragment, firstChild);
        } else {
            list.appendChild(fragment);
        }
        renderMessageNavigator();
        var oldScrollTop = list.scrollTop;
        var oldBehavior = list.style.scrollBehavior;
        list.style.scrollBehavior = 'auto';
        requestAnimationFrame(function () {
            requestAnimationFrame(function () {
                var newScrollHeight = list.scrollHeight;
                var heightDiff = newScrollHeight - oldScrollHeight;
                var newScrollTop = oldScrollTop + heightDiff;
                list.scrollTop = newScrollTop;
                list.style.scrollBehavior = oldBehavior;
            });
        });
    }

    window.ChatRenderer = {
        escapeHtml: escapeHtml,
        renderAll: renderAll,
        renderConversations: renderConversations,
        renderSearchResults: renderSearchResults,
        renderHeader: renderHeader,
        renderMessages: renderMessages,
        renderUser: renderUser,
        updateMessageElement: updateMessageElement,
        setStatus: setStatus,
        scrollToBottom: scrollToBottom,
        scrollToMessage: scrollToMessage,
        renderMessageNavigator: renderMessageNavigator,
        updateMessageNavigatorActive: updateMessageNavigatorActive,
        renderArchiveConversations: renderArchiveConversations,
        prependMessagesAndRestoreScroll: prependMessagesAndRestoreScroll,
        appendMessagesAndKeepPosition: appendMessagesAndKeepPosition,
        getMessageList: getMessageList
    };
})();
