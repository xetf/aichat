(function () {
    'use strict';

    var input;
    var form;
    var sendBtn;
    var reasoningEnabled = false;
    var reasoningSupported = true;
    var modelOptions = [];
    var selectedProviderId = 0;
    var imageToolInputAllowed = false;
    var pendingStreamAssistant = null;
    var streamRenderTimer = null;
    var lastStreamRenderAt = 0;
    var STREAM_RENDER_INTERVAL_MS = 120;
    var memoryCache = [];
    var memoryPage = 1;
    var memoryHasMore = false;
    var memoryTotal = 0;
    var memoryGlobalStats = { enabled: 0, manual: 0, auto: 0 };
    var memoryFilters = { source: 'all', status: 'all', query: '' };
    var memoryFilterTimer = null;
    var memoryEditingId = null;
    var memoryPendingDeleteId = null;
    var settingsActiveTab = 'conversation';
    var globalPromptCache = [];
    var globalPromptEditingId = null;
    var globalPromptPendingDeleteId = null;
    var messageLongPressTimer = null;
    var messageLongPressTargetId = null;
    var messageLongPressStartX = 0;
    var messageLongPressStartY = 0;
    var webSearchOnce = false;
    var toolsEnabledLocal = true;
    var recoveryPollTimer = null;
    var recoveryPollConversationId = null;
    var RECOVERY_POLL_MS = 3000;
    var RECOVERY_POLL_MAX_TICKS = 200;
    var _recoveryLastHash = '';
    var _renderLocked = false;
    var pendingLocalUserMessageId = null;
    var streamDiagnosticsSeq = 0;
    var conversationSearchTimer = null;
    var conversationSearchSeq = 0;

    function init() {
        input = document.getElementById('message-input');
        form = document.getElementById('composer-form');
        sendBtn = document.getElementById('send-btn');
        try {
            reasoningEnabled = window.localStorage && window.localStorage.getItem('chat.reasoning_enabled') === '1';
        } catch (e) {
            reasoningEnabled = false;
        }
        try {
            toolsEnabledLocal = !(window.localStorage && window.localStorage.getItem('chat.tools_enabled_local') === '0');
        } catch (e) {
            toolsEnabledLocal = true;
        }
        bindEvents();
        if (window.ChatAttachments) {
            window.ChatAttachments.init();
        }
        bindImageOptionsMenu();
        bindPlusMenuToggles();
        applyReasoningButtonState();
        restoreSidebarState();
        bootstrap();
    }

    function bootstrap() {
        ChatAPI.getMe().then(function (user) {
            if (!user) {
                redirectToLogin();
                return;
            }
            ChatState.set({ user: user });
            document.getElementById('login-view').hidden = true;
            document.getElementById('chat-app').hidden = false;
            ChatRenderer.renderUser();
            ChatAPI.getProviderCapabilities().then(function (caps) {
                modelOptions = caps && Array.isArray(caps.providers) ? caps.providers : [];
                imageToolInputAllowed = !!(caps && caps.image_tool && caps.image_tool.input_enabled);
                var defaultId = caps && caps.default_provider_id ? parseInt(caps.default_provider_id, 10) : (modelOptions[0] && parseInt(modelOptions[0].id, 10)) || 0;
                var stored = 0;
                try {
                    stored = window.localStorage ? parseInt(window.localStorage.getItem('chat.selected_provider_id') || '0', 10) : 0;
                } catch (e) {}
                if (stored && modelOptions.some(function (m) { return parseInt(m.id, 10) === stored; })) {
                    selectedProviderId = stored;
                } else {
                    selectedProviderId = defaultId;
                }
                applyReasoningSupportFromSelection();
                applyModelSwitcherState();
                applyImageGenMode();
                syncAttachmentsProvider();
            }).catch(function () {
                modelOptions = [];
                selectedProviderId = 0;
                imageToolInputAllowed = false;
                reasoningSupported = true;
                applyReasoningButtonState();
                applyModelSwitcherState();
                applyImageGenMode();
                syncAttachmentsProvider();
            });
            return loadConversations();
        }).catch(function () {
            redirectToLogin();
        });
    }

    function redirectToLogin() {
        // iframe / 浏览器拦截跳转时仍露出静态登录提示页（HTML 里已有 #login-view）
        var loginView = document.getElementById('login-view');
        var app = document.getElementById('chat-app');
        if (loginView) loginView.hidden = false;
        if (app) app.hidden = true;
        try {
            window.location.replace('/dl.html');
        } catch (e) {
            window.location.href = '/dl.html';
        }
    }

    function bindEvents() {
        document.getElementById('new-chat-btn').addEventListener('click', function () {
            clearConversationSearch();
            createConversation();
        });

        var conversationSearchInput = document.getElementById('conversation-search-input');
        if (conversationSearchInput) {
            conversationSearchInput.addEventListener('input', function () {
                handleConversationSearchInput(conversationSearchInput.value);
            });
            conversationSearchInput.addEventListener('focus', function () {
                if (conversationSearchInput.value.trim()) {
                    openSidebar();
                }
            });
            conversationSearchInput.addEventListener('keydown', function (event) {
                if (event.key === 'Escape') {
                    clearConversationSearch();
                    conversationSearchInput.blur();
                }
            });
        }

        var conversationSearchClear = document.getElementById('conversation-search-clear');
        if (conversationSearchClear) {
            conversationSearchClear.addEventListener('click', function () {
                clearConversationSearch();
                if (conversationSearchInput) {
                    conversationSearchInput.focus();
                }
            });
        }

        /* ====== Archive events ====== */
        var archiveViewBtn = document.getElementById('archive-view-btn');
        if (archiveViewBtn) {
            archiveViewBtn.addEventListener('click', function () {
                clearConversationSearch();
                openArchiveView();
            });
        }

        var archiveBackBtn = document.getElementById('archive-back-btn');
        if (archiveBackBtn) {
            archiveBackBtn.addEventListener('click', function () {
                closeArchiveView();
            });
        }

        var modelBtn = document.getElementById('model-switcher');
        if (modelBtn) {
            modelBtn.addEventListener('click', function (event) {
                event.stopPropagation();
                toggleModelMenu();
            });
        }
        var modelMenu = document.getElementById('model-menu');
        if (modelMenu) {
            modelMenu.addEventListener('click', function (event) {
                var item = event.target.closest('.model-menu__item');
                if (!item) {
                    return;
                }
                event.stopPropagation();
                selectModel(item.dataset.providerId);
            });
        }
        document.addEventListener('click', function (event) {
            if (!event.target.closest('.model-menu')) {
                closeModelMenu();
            }
        });

        document.getElementById('mobile-sidebar-btn').addEventListener('click', function () {
            openSidebar();
        });

        document.getElementById('sidebar-expand-btn').addEventListener('click', function () {
            toggleSidebar();
        });

        document.getElementById('sidebar-mask').addEventListener('click', function () {
            closeSidebar();
        });

        document.getElementById('delete-chat-btn').addEventListener('click', function () {
            closeUserMenu();
            deleteCurrentConversation();
        });

        document.getElementById('settings-chat-btn').addEventListener('click', function () {
            closeUserMenu();
            closeSidebarIfMobile();
            openSettings();
        });

        document.getElementById('memory-chat-btn').addEventListener('click', function () {
            closeUserMenu();
            closeSidebarIfMobile();
            openMemoryModal();
        });

        document.getElementById('export-chat-btn').addEventListener('click', function () {
            closeUserMenu();
            closeSidebarIfMobile();
            exportCurrentConversation();
        });

        var mcpBtn = document.getElementById('mcp-chat-btn');
        if (mcpBtn) {
            mcpBtn.addEventListener('click', function () {
                closeUserMenu();
                ChatRenderer.setStatus('MCP 工具入口已预留，后续版本将在此配置 MCP 服务器');
            });
        }

        document.getElementById('user-chip').addEventListener('click', function (event) {
            event.stopPropagation();
            toggleUserMenu();
        });

        document.addEventListener('click', function (event) {
            if (!event.target.closest('.user-menu')) {
                closeUserMenu();
            }
        });

        document.getElementById('settings-close-btn').addEventListener('click', function () {
            closeSettings();
        });

        document.getElementById('settings-cancel-btn').addEventListener('click', function () {
            closeSettings();
        });

        document.getElementById('settings-modal').addEventListener('click', function (event) {
            if (event.target.id === 'settings-modal') {
                closeSettings();
            }
        });

        document.getElementById('memory-close-btn').addEventListener('click', function () {
            closeMemoryModal();
        });

        document.getElementById('memory-refresh-btn').addEventListener('click', function () {
            loadMemories();
        });

        document.getElementById('memory-modal').addEventListener('click', function (event) {
            if (event.target.id === 'memory-modal') {
                closeMemoryModal();
            }
        });

        document.getElementById('settings-form').addEventListener('submit', function (event) {
            event.preventDefault();
            saveSettings();
        });

        document.querySelectorAll('[data-settings-tab]').forEach(function (tabBtn) {
            tabBtn.addEventListener('click', function () {
                switchSettingsTab(tabBtn.dataset.settingsTab || 'conversation');
            });
        });

        document.getElementById('global-prompt-form').addEventListener('submit', function (event) {
            event.preventDefault();
            saveGlobalPrompt();
        });

        document.getElementById('global-prompt-refresh-btn').addEventListener('click', function () {
            loadGlobalPrompts();
        });

        document.getElementById('global-prompt-list').addEventListener('click', function (event) {
            var row = event.target.closest('.global-prompt-item');
            if (!row) {
                return;
            }
            if (event.target.closest('.global-prompt-edit-save-btn')) {
                saveGlobalPromptEdit(row.dataset.id);
                return;
            }
            if (event.target.closest('.global-prompt-edit-cancel-btn')) {
                globalPromptEditingId = null;
                renderGlobalPromptList();
                return;
            }
            if (event.target.closest('.global-prompt-edit-btn')) {
                globalPromptEditingId = row.dataset.id;
                globalPromptPendingDeleteId = null;
                renderGlobalPromptList();
                return;
            }
            if (event.target.closest('.global-prompt-toggle-btn')) {
                toggleGlobalPrompt(row.dataset.id, row.dataset.enabled !== '1');
                return;
            }
            if (event.target.closest('.global-prompt-move-up-btn')) {
                moveGlobalPrompt(row.dataset.id, -1);
                return;
            }
            if (event.target.closest('.global-prompt-move-down-btn')) {
                moveGlobalPrompt(row.dataset.id, 1);
                return;
            }
            if (event.target.closest('.global-prompt-confirm-delete-btn')) {
                deleteGlobalPrompt(row.dataset.id);
                return;
            }
            if (event.target.closest('.global-prompt-cancel-delete-btn')) {
                globalPromptPendingDeleteId = null;
                renderGlobalPromptList();
                return;
            }
            if (event.target.closest('.global-prompt-delete-btn')) {
                globalPromptPendingDeleteId = row.dataset.id;
                globalPromptEditingId = null;
                renderGlobalPromptList();
            }
        });

        document.getElementById('memory-form').addEventListener('submit', function (event) {
            event.preventDefault();
            saveMemory();
        });
        var memoryContentEl = document.getElementById('memory-content');
        if (memoryContentEl) {
            memoryContentEl.addEventListener('input', updateMemoryCounter);
        }

        // ======= 记忆弹窗 tab 切换 =======
        document.querySelectorAll('.memory-tab').forEach(function (tabBtn) {
            tabBtn.addEventListener('click', function () {
                switchMemoryTab(tabBtn.dataset.memoryTab);
            });
        });

        // ======= 记忆：文件选择 / 拖拽 =======
        var fileInput = document.getElementById('memory-file-input');
        var fileDrop = document.getElementById('memory-file-drop');
        if (fileInput && fileDrop) {
            fileInput.addEventListener('change', function () {
                var f = fileInput.files && fileInput.files[0];
                setMemoryFileMeta(f);
            });
            ['dragenter', 'dragover'].forEach(function (ev) {
                fileDrop.addEventListener(ev, function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    fileDrop.classList.add('is-dragover');
                });
            });
            ['dragleave', 'drop'].forEach(function (ev) {
                fileDrop.addEventListener(ev, function (e) {
                    e.preventDefault();
                    e.stopPropagation();
                    fileDrop.classList.remove('is-dragover');
                });
            });
            fileDrop.addEventListener('drop', function (e) {
                if (!e.dataTransfer || !e.dataTransfer.files || !e.dataTransfer.files.length) return;
                var dropped = e.dataTransfer.files[0];
                // 通过 DataTransfer 注回 input，以便表单读到
                try {
                    var dt = new DataTransfer();
                    dt.items.add(dropped);
                    fileInput.files = dt.files;
                } catch (ex) {
                    // 老浏览器：直接缓存到全局，importMemories 时优先读这个
                    fileDrop.__droppedFile = dropped;
                }
                setMemoryFileMeta(dropped);
            });
        }

        // ======= 记忆：导入按钮 =======
        var importBtn = document.getElementById('memory-import-btn');
        if (importBtn) {
            importBtn.addEventListener('click', function () {
                runMemoryImport();
            });
        }

        // ======= 记忆：从对话提炼按钮 =======
        var extractBtn = document.getElementById('memory-extract-btn');
        if (extractBtn) {
            extractBtn.addEventListener('click', function () {
                runMemoryExtract();
            });
        }
        var memorySearch = document.getElementById('memory-search-input');
        if (memorySearch) {
            memorySearch.addEventListener('input', function () {
                memoryFilters.query = memorySearch.value.trim();
                memoryEditingId = null;
                memoryPendingDeleteId = null;
                scheduleMemoryReload();
            });
        }
        document.querySelectorAll('[data-memory-source-filter]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                memoryFilters.source = btn.dataset.memorySourceFilter || 'all';
                memoryEditingId = null;
                memoryPendingDeleteId = null;
                loadMemories();
            });
        });
        document.querySelectorAll('[data-memory-status-filter]').forEach(function (btn) {
            btn.addEventListener('click', function () {
                memoryFilters.status = btn.dataset.memoryStatusFilter || 'all';
                memoryEditingId = null;
                memoryPendingDeleteId = null;
                loadMemories();
            });
        });

        document.getElementById('memory-list').addEventListener('click', function (event) {
            var row = event.target.closest('.memory-item');
            if (!row) {
                return;
            }
            if (event.target.closest('.memory-edit-save-btn')) {
                saveMemoryEdit(row.dataset.id);
                return;
            }
            if (event.target.closest('.memory-edit-cancel-btn')) {
                memoryEditingId = null;
                renderMemoryList();
                return;
            }
            if (event.target.closest('.memory-edit-btn')) {
                memoryEditingId = row.dataset.id;
                memoryPendingDeleteId = null;
                renderMemoryList();
                return;
            }
            if (event.target.closest('.memory-confirm-delete-btn')) {
                deleteMemory(row.dataset.id);
                return;
            }
            if (event.target.closest('.memory-cancel-delete-btn')) {
                memoryPendingDeleteId = null;
                renderMemoryList();
                return;
            }
            if (event.target.closest('.memory-toggle-btn')) {
                toggleMemory(row.dataset.id, row.dataset.enabled !== '1');
                return;
            }
            if (event.target.closest('.memory-vector-btn')) {
                recomputeMemoryEmbedding(row.dataset.id);
                return;
            }
            if (event.target.closest('.memory-delete-btn')) {
                memoryPendingDeleteId = row.dataset.id;
                memoryEditingId = null;
                renderMemoryList();
            }
        });
        document.getElementById('memory-list').addEventListener('change', function (event) {
            var sel = event.target.closest('.memory-weight-select');
            if (!sel) return;
            var row = event.target.closest('.memory-item');
            if (!row) return;
            changeMemoryWeight(row.dataset.id, sel.value);
        });

        function handleConversationItemClick(event) {
            var item = event.target.closest('.conversation-item');
            if (!item) {
                return;
            }
            var id = item.dataset.id;
            if (event.target.closest('.conversation-item-action')) {
                event.stopPropagation();
                toggleConversationMenu(item);
                return;
            }
            var menuBtn = event.target.closest('.conversation-item-menu__btn');
            if (menuBtn) {
                event.stopPropagation();
                var action = menuBtn.dataset.action;
                closeAllConversationMenus();
                if (action === 'rename') {
                    renameConversationById(id);
                } else if (action === 'delete') {
                    deleteConversationById(id);
                } else if (action === 'archive') {
                    archiveConversationById(id);
                } else if (action === 'unarchive') {
                    unarchiveConversationById(id);
                }
                return;
            }
            if (ChatState.state.streaming) {
                return;
            }
            closeAllConversationMenus();
            closeSidebarIfMobile();
            openConversation(id);
        }

        document.getElementById('conversation-list').addEventListener('click', function (event) {
            if (ChatState.state.search && ChatState.state.search.active) {
                handleConversationSearchClick(event);
                return;
            }
            handleConversationItemClick(event);
        });

        var archiveConversationList = document.getElementById('archive-conversation-list');
        if (archiveConversationList) {
            archiveConversationList.addEventListener('click', handleConversationItemClick);
        }

        document.addEventListener('click', function (event) {
            if (!event.target.closest('.conversation-item')) {
                closeAllConversationMenus();
            }
        });

        document.getElementById('message-list').addEventListener('click', function (event) {
            var copyButton = event.target.closest('.copy-message-btn');
            var regenerateButton = event.target.closest('.regenerate-message-btn');
            var quoteButton = event.target.closest('.quote-message-btn');
            var quoteImageButton = event.target.closest('.quote-image-btn');
            var editButton = event.target.closest('.edit-message-btn');
            var deleteButton = event.target.closest('.delete-message-btn');
            var versionPrevButton = event.target.closest('.message-version-prev');
            var versionNextButton = event.target.closest('.message-version-next');
            var inlineEditCancelButton = event.target.closest('.inline-edit-cancel-btn');
            var inlineEditSendButton = event.target.closest('.inline-edit-send-btn');
            if (!copyButton && !regenerateButton && !quoteButton && !quoteImageButton && !editButton && !deleteButton && !versionPrevButton && !versionNextButton && !inlineEditCancelButton && !inlineEditSendButton) {
                return;
            }
            var row = (copyButton || regenerateButton || quoteButton || quoteImageButton || editButton || deleteButton || versionPrevButton || versionNextButton || inlineEditCancelButton || inlineEditSendButton).closest('.message-row');
            var id = row ? row.dataset.messageId : null;
            var message = ChatState.state.messages.find(function (item) {
                return String(item.id) === String(id);
            });
            if (inlineEditCancelButton) {
                cancelEditMessage();
                return;
            }
            if (inlineEditSendButton && message) {
                var editInput = row ? row.querySelector('.message-inline-edit__input') : null;
                submitInlineEdit(message, editInput ? editInput.value : '');
                return;
            }
            if (copyButton && message) {
                copyText(message.content || '');
            }
            if (regenerateButton) {
                regenerateLastAnswer();
            }
            if (quoteButton && message) {
                addReference({ type: 'message', id: message.id, label: (message.content || '').slice(0, 40) || ('消息 #' + message.id) });
            }
            if (quoteImageButton) {
                addReference({
                    type: 'image',
                    id: quoteImageButton.dataset.assetId,
                    label: '图片 #' + quoteImageButton.dataset.assetId,
                    url: quoteImageButton.dataset.assetUrl || ''
                });
            }
            if (editButton) {
                var editMessageId = editButton.dataset.editMessageId || id;
                var editMessage = ChatState.state.messages.find(function (item) {
                    return String(item.id) === String(editMessageId);
                });
                if (editMessage) {
                    startEditMessage(editMessage);
                }
            }
            if (deleteButton && message) {
                deleteMessage(message);
            }
            if ((versionPrevButton || versionNextButton) && message) {
                switchMessageVersion(message, versionPrevButton ? 'prev' : 'next');
            }
        });

        var messageNavigator = document.getElementById('message-navigator');
        if (messageNavigator) {
            messageNavigator.addEventListener('click', function (event) {
                if (messageNavigator.__chatMobileGestureHandled) {
                    messageNavigator.__chatMobileGestureHandled = false;
                    event.preventDefault();
                    return;
                }
                var item = event.target.closest('.message-nav-item, .message-nav-preview__item');
                if (!item || !item.dataset.messageId) {
                    return;
                }
                event.preventDefault();
                ChatRenderer.scrollToMessage(item.dataset.messageId);
            });
        }
        var scrollBottomBtn = document.getElementById('scroll-bottom-btn');
        if (scrollBottomBtn) {
            scrollBottomBtn.addEventListener('click', function () {
                ChatRenderer.scrollToBottom();
            });
        }

        document.getElementById('message-list').addEventListener('pointerdown', function (event) {
            var row = event.target.closest('.message-row');
            if (!row || event.pointerType === 'mouse' || event.target.closest('button, a, textarea, input, img') || hasActiveTextSelection()) {
                return;
            }
            messageLongPressTargetId = row.dataset.messageId;
            messageLongPressStartX = event.clientX || 0;
            messageLongPressStartY = event.clientY || 0;
            clearTimeout(messageLongPressTimer);
            messageLongPressTimer = setTimeout(function () {
                if (hasActiveTextSelection()) {
                    clearMessageLongPress();
                    return;
                }
                var message = ChatState.state.messages.find(function (item) {
                    return String(item.id) === String(messageLongPressTargetId);
                });
                if (message) {
                    deleteMessage(message);
                }
            }, 650);
        });
        document.getElementById('message-list').addEventListener('pointermove', function (event) {
            if (!messageLongPressTimer) {
                return;
            }
            var dx = Math.abs((event.clientX || 0) - messageLongPressStartX);
            var dy = Math.abs((event.clientY || 0) - messageLongPressStartY);
            if (dx > 8 || dy > 8 || hasActiveTextSelection()) {
                clearMessageLongPress();
            }
        });
        ['pointerup', 'pointercancel', 'pointerleave'].forEach(function (eventName) {
            document.getElementById('message-list').addEventListener(eventName, function () {
                clearMessageLongPress();
            });
        });

        form.addEventListener('submit', function (event) {
            event.preventDefault();
            sendMessage();
        });

        input.addEventListener('keydown', function (event) {
            if (event.key === 'Enter' && !event.shiftKey) {
                event.preventDefault();
                form.requestSubmit();
            }
        });

        input.addEventListener('input', autoResizeInput);

        document.getElementById('message-list').addEventListener('input', function (event) {
            var editInput = event.target.closest('.message-inline-edit__input');
            if (!editInput) {
                return;
            }
            autoResizeTextarea(editInput, 220);
            var editing = ChatState.state.editingMessage;
            if (editing && String(editing.id) === String(editInput.dataset.messageId)) {
                ChatState.set({ editingMessage: Object.assign({}, editing, { content: editInput.value }) });
            }
        });

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState !== 'visible') return;
            var current = ChatState.state.currentConversation;
            if (!current || !current.id || !ChatState.state.streaming) return;
            if (recoveryPollConversationId && recoveryPollConversationId === String(current.id)) return;
            ChatAPI.getConversation(current.id).then(function (data) {
                if (!data) return;
                ChatState.upsertConversation(data.conversation);
                ChatState.set({
                    currentConversation: data.conversation,
                    messages: data.messages || [],
                    currentRunId: data.active_run ? data.active_run.run_id : null,
                    stopping: data.active_run && data.active_run.status === 'stopping',
                    historyLoading: false
                });
                if (data.pagination) {
                    ChatState.setHistoryState(
                        data.pagination.has_more,
                        data.messages && data.messages.length > 0 ? data.messages[0].id : null,
                        data.pagination.has_more_after,
                        data.messages && data.messages.length > 0 ? data.messages[data.messages.length - 1].id : null,
                        data.pagination.anchor_message_id || 0
                    );
                }
                _recoveryLastHash = messagesHash(data.messages, data.active_run ? data.active_run.run_id : null);
                safeRenderAll();
                if (data.active_run) {
                    setStreaming(true);
                    ChatRenderer.setStatus(data.active_run.status === 'stopping' ? '正在停止生成...' : '正在后台生成...');
                    startRecoveryPolling(current.id);
                } else {
                    setStreaming(false);
                    ChatRenderer.setStatus('生成完成');
                }
            }).catch(function () {});
        });

    }

    function loadConversations() {
        ChatRenderer.setStatus('正在加载会话...');
        return ChatAPI.listConversations().then(function (conversations) {
            ChatState.set({ conversations: conversations });
            ChatRenderer.renderConversations();
            ChatRenderer.renderUser();
            if (conversations.length) {
                return openConversation(conversations[0].id);
            }
            ChatRenderer.renderHeader();
            ChatRenderer.renderMessages();
            ChatRenderer.setStatus('Enter 发送，Shift + Enter 换行');
            return null;
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '会话加载失败');
        });
    }

    function updateConversationSearchClearButton() {
        var inputNode = document.getElementById('conversation-search-input');
        var clearBtn = document.getElementById('conversation-search-clear');
        if (!clearBtn || !inputNode) {
            return;
        }
        clearBtn.hidden = inputNode.value.trim() === '';
    }

    function handleConversationSearchInput(value) {
        var query = String(value || '').trim();
        updateConversationSearchClearButton();
        if (query && ChatState.state.archiveView) {
            closeArchiveView();
        }
        if (conversationSearchTimer !== null) {
            window.clearTimeout(conversationSearchTimer);
            conversationSearchTimer = null;
        }
        if (!query) {
            ChatState.setSearch({
                query: '',
                results: [],
                page: 1,
                hasMore: false,
                loading: false,
                active: false,
                error: ''
            });
            ChatRenderer.renderConversations();
            return;
        }
        if (query.length > 120) {
            ChatState.setSearch({
                query: query,
                results: [],
                page: 1,
                hasMore: false,
                loading: false,
                active: true,
                error: '搜索内容不能超过 120 个字符'
            });
            ChatRenderer.renderConversations();
            return;
        }
        ChatState.setSearch({
            query: query,
            results: [],
            page: 1,
            hasMore: false,
            loading: true,
            active: true,
            error: ''
        });
        ChatRenderer.renderConversations();
        conversationSearchTimer = window.setTimeout(function () {
            runConversationSearch(query, 1, false);
        }, 300);
    }

    function runConversationSearch(query, page, append) {
        var seq = ++conversationSearchSeq;
        ChatState.setSearch({ loading: true, active: true, error: '' });
        ChatRenderer.renderConversations();
        ChatAPI.searchMessages(query, page, 20, true).then(function (data) {
            if (seq !== conversationSearchSeq) {
                return;
            }
            var pagination = data.pagination || {};
            var nextResults = append ? (ChatState.state.search.results || []).concat(data.results || []) : (data.results || []);
            ChatState.setSearch({
                query: data.query || query,
                results: nextResults,
                page: pagination.page || page,
                hasMore: !!pagination.has_more,
                loading: false,
                active: true,
                error: '',
                terms: data.terms || []
            });
            ChatRenderer.renderConversations();
        }).catch(function (error) {
            if (seq !== conversationSearchSeq) {
                return;
            }
            ChatState.setSearch({
                loading: false,
                active: true,
                error: error.message || '搜索失败'
            });
            ChatRenderer.renderConversations();
        });
    }

    function clearConversationSearch() {
        if (conversationSearchTimer !== null) {
            window.clearTimeout(conversationSearchTimer);
            conversationSearchTimer = null;
        }
        conversationSearchSeq++;
        var inputNode = document.getElementById('conversation-search-input');
        if (inputNode) {
            inputNode.value = '';
        }
        ChatState.setSearch({
            query: '',
            results: [],
            page: 1,
            hasMore: false,
            loading: false,
            active: false,
            error: ''
        });
        updateConversationSearchClearButton();
        ChatRenderer.renderConversations();
    }

    function handleConversationSearchClick(event) {
        var more = event.target.closest('[data-action="load-more-search"]');
        if (more) {
            event.preventDefault();
            if (ChatState.state.search.loading || !ChatState.state.search.hasMore) {
                return;
            }
            runConversationSearch(ChatState.state.search.query, (ChatState.state.search.page || 1) + 1, true);
            return;
        }
        var result = event.target.closest('.conversation-search-result');
        if (result) {
            event.preventDefault();
            if (ChatState.state.streaming) {
                return;
            }
            openConversationAtMessage(result.dataset.conversationId, result.dataset.messageId);
            return;
        }
        var groupHead = event.target.closest('.conversation-search-group__head');
        if (groupHead) {
            event.preventDefault();
            if (ChatState.state.streaming) {
                return;
            }
            closeSidebarIfMobile();
            openConversation(groupHead.dataset.conversationId);
        }
    }

    function openConversationAtMessage(conversationId, messageId) {
        if (!conversationId || !messageId) {
            return;
        }
        if (ChatState.state.streamController) {
            ChatState.state.streamController.abort();
            ChatState.set({ streamController: null });
        }
        stopRecoveryPolling();
        closeSidebarIfMobile();
        ChatRenderer.setStatus('正在定位消息...');
        ChatAPI.getConversation(conversationId, 0, 0, {
            anchorMessageId: messageId,
            before: 25,
            after: 25
        }).then(function (data) {
            var messages = data.messages || [];
            ChatState.set({
                currentConversation: data.conversation,
                messages: messages,
                references: [],
                editingMessage: null,
                currentRunId: data.active_run ? data.active_run.run_id : null,
                stopping: data.active_run && data.active_run.status === 'stopping',
                historyLoading: false
            });
            var pagination = data.pagination || {};
            var anchorId = pagination.anchor_message_id || messageId;
            ChatState.setHistoryState(
                !!pagination.has_more_before || !!pagination.has_more,
                messages.length > 0 ? messages[0].id : null,
                !!pagination.has_more_after,
                messages.length > 0 ? messages[messages.length - 1].id : null,
                anchorId
            );
            renderReferenceBar();
            ChatState.upsertConversation(data.conversation);
            ChatRenderer.renderAll();
            window.setTimeout(function () {
                ChatRenderer.scrollToMessage(messageId);
            }, 80);
            if (data.active_run) {
                resumeActiveRun(data.active_run, data.conversation.id);
            } else {
                setStreaming(false);
                ChatRenderer.setStatus('已定位到搜索结果');
            }
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '定位消息失败');
        });
    }

    function createConversation() {
        if (ChatState.state.streaming) {
            return;
        }
        stopRecoveryPolling();
        closeSidebarIfMobile();
        ChatState.set({ currentConversation: null, messages: [], references: [], editingMessage: null, hasMoreHistory: false, hasMoreNewer: false, oldestLoadedMessageId: null, newestLoadedMessageId: null, anchorMessageId: null });
        renderReferenceBar();
        ChatRenderer.renderAll();
        ChatRenderer.setStatus('Enter 发送，Shift + Enter 换行');
        if (input) {
            input.focus();
        }
    }

    function openConversation(id) {
        if (ChatState.state.streamController) {
            ChatState.state.streamController.abort();
            ChatState.set({ streamController: null });
        }
        stopRecoveryPolling();
        ChatRenderer.setStatus('正在打开会话...');
        return ChatAPI.getConversation(id, 50).then(function (data) {
            ChatState.set({
                currentConversation: data.conversation,
                messages: data.messages || [],
                references: [],
                editingMessage: null,
                currentRunId: data.active_run ? data.active_run.run_id : null,
                stopping: data.active_run && data.active_run.status === 'stopping',
                historyLoading: false
            });
            if (data.pagination) {
                ChatState.setHistoryState(
                    data.pagination.has_more,
                    data.messages.length > 0 ? data.messages[0].id : null,
                    data.pagination.has_more_after,
                    data.messages.length > 0 ? data.messages[data.messages.length - 1].id : null,
                    data.pagination.anchor_message_id || 0
                );
            } else {
                ChatState.setHistoryState(false, data.messages.length > 0 ? data.messages[0].id : null, false, data.messages.length > 0 ? data.messages[data.messages.length - 1].id : null, 0);
            }
            renderReferenceBar();
            ChatState.upsertConversation(data.conversation);
            ChatRenderer.renderAll();
            ChatRenderer.scrollToBottom();
            if (data.active_run) {
                resumeActiveRun(data.active_run, data.conversation.id);
            } else {
                setStreaming(false);
                ChatRenderer.setStatus('Enter 发送，Shift + Enter 换行');
            }
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '打开会话失败');
        });
    }

    function loadMoreHistory() {
        if (ChatState.state.historyLoading || !ChatState.state.hasMoreHistory || !ChatState.state.currentConversation) {
            return Promise.resolve(false);
        }
        if (!ChatState.state.oldestLoadedMessageId) {
            return Promise.resolve(false);
        }
        ChatState.set({ historyLoading: true });
        ChatRenderer.setStatus('正在加载历史消息...');
        var convId = ChatState.state.currentConversation.id;
        var beforeId = ChatState.state.oldestLoadedMessageId;
        var scrollContainer = ChatRenderer.getMessageList();
        var oldScrollHeight = scrollContainer ? scrollContainer.scrollHeight : 0;

        return ChatAPI.getConversation(convId, 50, beforeId).then(function (data) {
            var olderMessages = data.messages || [];
            if (olderMessages.length === 0) {
                ChatState.setHistoryState(false, ChatState.state.oldestLoadedMessageId, ChatState.state.hasMoreNewer, ChatState.state.newestLoadedMessageId, ChatState.state.anchorMessageId);
                return false;
            }
            ChatState.prependMessages(olderMessages);
            if (data.pagination) {
                ChatState.setHistoryState(data.pagination.has_more, olderMessages[0].id, ChatState.state.hasMoreNewer, ChatState.state.newestLoadedMessageId, ChatState.state.anchorMessageId);
            }
            ChatRenderer.prependMessagesAndRestoreScroll(olderMessages.length, oldScrollHeight);
            return true;
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '加载历史消息失败');
            return false;
        }).finally(function () {
            ChatState.set({ historyLoading: false });
            if (!ChatState.state.streaming) {
                ChatRenderer.setStatus('Enter 发送，Shift + Enter 换行');
            }
        });
    }

    function loadMoreNewerHistory() {
        if (ChatState.state.historyLoading || !ChatState.state.hasMoreNewer || !ChatState.state.currentConversation) {
            return Promise.resolve(false);
        }
        if (!ChatState.state.newestLoadedMessageId) {
            return Promise.resolve(false);
        }
        ChatState.set({ historyLoading: true });
        ChatRenderer.setStatus('正在加载后续消息...');
        var convId = ChatState.state.currentConversation.id;
        var afterId = ChatState.state.newestLoadedMessageId;

        return ChatAPI.getConversation(convId, 50, 0, { afterId: afterId }).then(function (data) {
            var newerMessages = data.messages || [];
            if (newerMessages.length === 0) {
                ChatState.setHistoryState(ChatState.state.hasMoreHistory, ChatState.state.oldestLoadedMessageId, false, ChatState.state.newestLoadedMessageId, ChatState.state.anchorMessageId);
                return false;
            }
            ChatState.appendMessages(newerMessages);
            if (data.pagination) {
                ChatState.setHistoryState(
                    ChatState.state.hasMoreHistory,
                    ChatState.state.oldestLoadedMessageId,
                    data.pagination.has_more_after,
                    newerMessages[newerMessages.length - 1].id,
                    ChatState.state.anchorMessageId
                );
            }
            ChatRenderer.appendMessagesAndKeepPosition(newerMessages.length);
            return true;
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '加载后续消息失败');
            return false;
        }).finally(function () {
            ChatState.set({ historyLoading: false });
            if (!ChatState.state.streaming) {
                ChatRenderer.setStatus('Enter 发送，Shift + Enter 换行');
            }
        });
    }

    function resumeActiveRun(activeRun, conversationId) {
        if (!activeRun || !conversationId) {
            return;
        }
        applyActiveRunDisplayState(activeRun);
        var isStopping = activeRun.status === 'stopping';
        ChatState.set({
            currentRunId: activeRun.run_id || null,
            stopping: isStopping,
            streamController: null,
            streamTerminalStatus: null
        });
        setStreaming(true);
        ChatRenderer.setStatus(isStopping ? '正在停止生成...' : '正在后台生成...');
        startRecoveryPolling(conversationId);
    }

    function applyActiveRunDisplayState(activeRun) {
        var metadata = activeRun && activeRun.metadata ? activeRun.metadata : {};
        var providerId = parseInt(metadata.provider_id || '0', 10);
        if (providerId && modelOptions.some(function (m) { return parseInt(m.id, 10) === providerId; })) {
            selectedProviderId = providerId;
        }
        if (typeof metadata.reasoning_enabled !== 'undefined') {
            reasoningEnabled = !!metadata.reasoning_enabled;
        }
        applyReasoningSupportFromSelection();
        applyModelSwitcherState();
        applyImageGenMode();
        syncAttachmentsProvider();
    }

    function messagesHash(messages, runId) {
        if (!messages || !messages.length) return 'empty_' + (runId || '');
        var last = messages[messages.length - 1];
        return messages.length + '_' + (last ? last.id : '') + '_' + (last && last.content ? last.content.length : 0) + '_' + (runId || '');
    }

    function safeRenderAll() {
        if (_renderLocked) return;
        _renderLocked = true;
        try { ChatRenderer.renderAll(); } catch (_) {}
        _renderLocked = false;
    }

    function startRecoveryPolling(conversationId) {
        stopRecoveryPolling();
        recoveryPollConversationId = String(conversationId);
        _recoveryLastHash = '';
        var tickCount = 0;
        function tick() {
            if (!recoveryPollConversationId) {
                return;
            }
            tickCount++;
            if (tickCount > RECOVERY_POLL_MAX_TICKS) {
                stopRecoveryPolling();
                setStreaming(false);
                ChatRenderer.setStatus('生成已超时，请刷新页面');
                return;
            }
            var current = ChatState.state.currentConversation;
            if (!current || String(current.id) !== recoveryPollConversationId) {
                stopRecoveryPolling();
                return;
            }
            ChatAPI.getConversation(conversationId).then(function (data) {
                var latestCurrent = ChatState.state.currentConversation;
                if (!latestCurrent || String(latestCurrent.id) !== recoveryPollConversationId) {
                    stopRecoveryPolling();
                    return;
                }
                ChatState.upsertConversation(data.conversation);
                ChatState.set({
                    currentConversation: data.conversation,
                    messages: data.messages || [],
                    currentRunId: data.active_run ? data.active_run.run_id : null,
                    stopping: data.active_run && data.active_run.status === 'stopping',
                    historyLoading: false
                });
                if (data.pagination) {
                    ChatState.setHistoryState(
                        data.pagination.has_more,
                        data.messages && data.messages.length > 0 ? data.messages[0].id : null,
                        data.pagination.has_more_after,
                        data.messages && data.messages.length > 0 ? data.messages[data.messages.length - 1].id : null,
                        data.pagination.anchor_message_id || 0
                    );
                }
                var newHash = messagesHash(data.messages, data.active_run ? data.active_run.run_id : null);
                if (newHash !== _recoveryLastHash) {
                    _recoveryLastHash = newHash;
                    safeRenderAll();
                }
                if (data.active_run) {
                    setStreaming(true);
                    if (newHash !== _recoveryLastHash + '_status') {
                        ChatRenderer.setStatus(data.active_run.status === 'stopping' ? '正在停止生成...' : '正在后台生成...');
                    }
                    recoveryPollTimer = window.setTimeout(tick, RECOVERY_POLL_MS);
                    return;
                }
                safeRenderAll();
                stopRecoveryPolling();
                setStreaming(false);
                ChatRenderer.setStatus('生成完成');
            }).catch(function () {
                if (!recoveryPollConversationId) return;
                recoveryPollTimer = window.setTimeout(tick, RECOVERY_POLL_MS);
            });
        }
        recoveryPollTimer = window.setTimeout(tick, RECOVERY_POLL_MS);
    }

    function stopRecoveryPolling() {
        if (recoveryPollTimer !== null) {
            window.clearTimeout(recoveryPollTimer);
            recoveryPollTimer = null;
        }
        recoveryPollConversationId = null;
    }

    function deleteCurrentConversation() {
        var current = ChatState.state.currentConversation;
        if (!current || ChatState.state.streaming) {
            return;
        }
        if (!window.confirm('确定删除这个会话吗？')) {
            return;
        }
        ChatAPI.deleteConversation(current.id).then(function () {
            ChatState.removeConversation(current.id);
            ChatRenderer.renderAll();
            if (ChatState.state.conversations.length) {
                return openConversation(ChatState.state.conversations[0].id);
            }
            ChatRenderer.setStatus('会话已删除');
            return null;
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '删除失败');
        });
    }

    function openSettings() {
        if (ChatState.state.streaming) {
            return;
        }
        ensureConversation().then(function (conversation) {
            document.getElementById('settings-title').value = conversation.title || '新对话';
            document.getElementById('settings-system-prompt').value = conversation.system_prompt || '';
            document.getElementById('settings-memory-enabled').checked = String(conversation.memory_enabled || 0) !== '0';
            document.getElementById('settings-modal').hidden = false;
            switchSettingsTab('conversation');
            document.getElementById('settings-title').focus();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '打开设置失败');
        });
    }

    function closeSettings() {
        document.getElementById('settings-modal').hidden = true;
    }

    function saveSettings() {
        var current = ChatState.state.currentConversation;
        if (!current || ChatState.state.streaming) {
            return;
        }

        var title = document.getElementById('settings-title').value.trim();
        var systemPrompt = document.getElementById('settings-system-prompt').value.trim();
        if (!title) {
            ChatRenderer.setStatus('标题不能为空');
            return;
        }

        ChatAPI.updateConversation(current.id, {
            title: title,
            system_prompt: systemPrompt,
            memory_enabled: document.getElementById('settings-memory-enabled').checked
        }).then(function (conversation) {
            ChatState.upsertConversation(conversation);
            ChatState.set({ currentConversation: conversation });
            ChatRenderer.renderConversations();
            ChatRenderer.renderHeader();
            closeSettings();
            ChatRenderer.setStatus('会话设置已保存');
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '保存设置失败');
        });
    }

    function switchSettingsTab(tab) {
        settingsActiveTab = tab === 'global' ? 'global' : 'conversation';
        document.querySelectorAll('[data-settings-tab]').forEach(function (btn) {
            var active = (btn.dataset.settingsTab || 'conversation') === settingsActiveTab;
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        document.querySelectorAll('[data-settings-pane]').forEach(function (pane) {
            pane.classList.toggle('active', (pane.dataset.settingsPane || 'conversation') === settingsActiveTab);
        });
        if (settingsActiveTab === 'global') {
            loadGlobalPrompts();
            var contentEl = document.getElementById('global-prompt-content');
            if (contentEl) {
                contentEl.focus();
            }
        } else {
            var titleEl = document.getElementById('settings-title');
            if (titleEl) {
                titleEl.focus();
            }
        }
    }

    function loadGlobalPrompts() {
        var list = document.getElementById('global-prompt-list');
        var count = document.getElementById('global-prompt-list-count');
        if (count) {
            count.textContent = '正在加载...';
        }
        if (list) {
            list.innerHTML = '<div class="memory-empty is-loading"><span></span><strong>正在加载全局提示词</strong><p>这些提示词只属于当前登录用户。</p></div>';
        }
        ChatAPI.listGlobalPrompts().then(function (data) {
            data = data || {};
            globalPromptCache = data.prompts || [];
            renderGlobalPromptList(data.total || globalPromptCache.length, data.enabled_count || 0);
        }).catch(function (error) {
            if (count) {
                count.textContent = '加载失败';
            }
            if (list) {
                list.innerHTML = '<div class="memory-empty is-error"><span>!</span><strong>全局提示词加载失败</strong><p>' + escapeHtml(error.message || '请稍后重试') + '</p></div>';
            }
        });
    }

    function renderGlobalPromptList(total, enabledCount) {
        var list = document.getElementById('global-prompt-list');
        var count = document.getElementById('global-prompt-list-count');
        total = typeof total === 'number' ? total : globalPromptCache.length;
        enabledCount = typeof enabledCount === 'number'
            ? enabledCount
            : globalPromptCache.filter(function (prompt) { return String(prompt.enabled || 0) !== '0'; }).length;
        if (count) {
            count.textContent = total + ' 条 · 启用 ' + enabledCount + ' 条';
        }
        if (!list) {
            return;
        }
        if (!globalPromptCache.length) {
            list.innerHTML = '<div class="memory-empty"><span>＋</span><strong>暂无全局提示词</strong><p>新增后会自动注入到当前账号的每次聊天请求。</p></div>';
            return;
        }
        list.innerHTML = globalPromptCache.map(renderGlobalPromptItem).join('');
    }

    function renderGlobalPromptItem(prompt, index) {
        var id = String(prompt.id || '');
        var enabled = String(prompt.enabled || 0) !== '0';
        var isEditing = String(globalPromptEditingId || '') === id;
        var isConfirmingDelete = String(globalPromptPendingDeleteId || '') === id;
        var title = String(prompt.title || '').trim() || ('全局提示词 #' + (index + 1));
        var disabledClass = enabled ? '' : ' is-disabled';
        var canMoveUp = index > 0;
        var canMoveDown = index < globalPromptCache.length - 1;
        var contentHtml = isEditing
            ? '<div class="global-prompt-edit-box">'
                + '<input class="settings-input global-prompt-edit-title" maxlength="80" value="' + escapeHtml(prompt.title || '') + '" placeholder="名称">'
                + '<textarea class="settings-textarea global-prompt-edit-content" maxlength="4000" rows="6">' + escapeHtml(prompt.content || '') + '</textarea>'
                + '</div>'
            : '<div class="global-prompt-item__content">' + escapeHtml(prompt.content || '') + '</div>';
        var actionsHtml = isEditing
            ? '<button class="global-prompt-edit-save-btn solid-btn" type="button">保存修改</button><button class="global-prompt-edit-cancel-btn ghost-btn" type="button">取消</button>'
            : '<button class="global-prompt-move-up-btn ghost-btn" type="button"' + (canMoveUp ? '' : ' disabled') + '>上移</button>'
                + '<button class="global-prompt-move-down-btn ghost-btn" type="button"' + (canMoveDown ? '' : ' disabled') + '>下移</button>'
                + '<button class="global-prompt-edit-btn ghost-btn" type="button">编辑</button>'
                + '<button class="global-prompt-toggle-btn ghost-btn" type="button">' + (enabled ? '停用' : '启用') + '</button>'
                + '<button class="global-prompt-delete-btn ghost-btn danger" type="button">删除</button>';
        var confirmHtml = isConfirmingDelete
            ? '<div class="global-prompt-delete-confirm"><div><strong>删除这条全局提示词？</strong><span>删除后不会再参与任何新请求。</span></div><div><button class="global-prompt-cancel-delete-btn ghost-btn" type="button">取消</button><button class="global-prompt-confirm-delete-btn solid-btn danger-solid-btn" type="button">确认删除</button></div></div>'
            : '';

        return '<div class="global-prompt-item' + disabledClass + '" data-id="' + escapeHtml(id) + '" data-enabled="' + (enabled ? '1' : '0') + '">' +
            '<div class="global-prompt-item__top">' +
                '<div class="global-prompt-item__title">' + escapeHtml(title) + '</div>' +
                '<span class="global-prompt-status-pill ' + (enabled ? 'is-enabled' : 'is-disabled') + '">' + (enabled ? '已启用' : '已停用') + '</span>' +
            '</div>' +
            contentHtml +
            '<div class="global-prompt-item__footer">' +
                '<div class="global-prompt-item__meta">更新于 ' + escapeHtml(prompt.updated_at || '') + '</div>' +
                '<div class="global-prompt-item__actions">' + actionsHtml + '</div>' +
            '</div>' +
            confirmHtml +
        '</div>';
    }

    function saveGlobalPrompt() {
        var titleEl = document.getElementById('global-prompt-title');
        var contentEl = document.getElementById('global-prompt-content');
        var enabledEl = document.getElementById('global-prompt-enabled');
        var statusEl = document.getElementById('global-prompt-status');
        var btn = document.getElementById('global-prompt-save-btn');
        var content = contentEl ? contentEl.value.trim() : '';
        if (!content) {
            ChatRenderer.setStatus('全局提示词内容不能为空');
            if (statusEl) {
                statusEl.textContent = '内容不能为空';
            }
            return;
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = '保存中...';
        }
        if (statusEl) {
            statusEl.textContent = '';
        }
        ChatAPI.createGlobalPrompt({
            title: titleEl ? titleEl.value.trim() : '',
            content: content,
            enabled: !enabledEl || enabledEl.checked
        }).then(function () {
            if (titleEl) titleEl.value = '';
            if (contentEl) contentEl.value = '';
            if (enabledEl) enabledEl.checked = true;
            ChatRenderer.setStatus('全局提示词已保存');
            if (statusEl) {
                statusEl.textContent = '已保存';
            }
            loadGlobalPrompts();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '保存全局提示词失败');
            if (statusEl) {
                statusEl.textContent = error.message || '保存失败';
            }
        }).then(function () {
            if (btn) {
                btn.disabled = false;
                btn.textContent = '新增全局提示词';
            }
        });
    }

    function saveGlobalPromptEdit(id) {
        var row = findGlobalPromptRow(id);
        var titleEl = row ? row.querySelector('.global-prompt-edit-title') : null;
        var contentEl = row ? row.querySelector('.global-prompt-edit-content') : null;
        var btn = row ? row.querySelector('.global-prompt-edit-save-btn') : null;
        var content = contentEl ? contentEl.value.trim() : '';
        if (!content) {
            ChatRenderer.setStatus('全局提示词内容不能为空');
            return;
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = '保存中...';
        }
        ChatAPI.updateGlobalPrompt(id, {
            title: titleEl ? titleEl.value.trim() : '',
            content: content
        }).then(function () {
            globalPromptEditingId = null;
            ChatRenderer.setStatus('全局提示词已更新');
            loadGlobalPrompts();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '更新全局提示词失败');
            if (btn) {
                btn.disabled = false;
                btn.textContent = '保存修改';
            }
        });
    }

    function toggleGlobalPrompt(id, enabled) {
        ChatAPI.updateGlobalPrompt(id, { enabled: enabled }).then(function () {
            ChatRenderer.setStatus(enabled ? '全局提示词已启用' : '全局提示词已停用');
            loadGlobalPrompts();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '更新全局提示词失败');
        });
    }

    function moveGlobalPrompt(id, direction) {
        id = String(id);
        var index = globalPromptCache.findIndex(function (prompt) { return String(prompt.id) === id; });
        var targetIndex = index + direction;
        if (index < 0 || targetIndex < 0 || targetIndex >= globalPromptCache.length) {
            return;
        }
        var current = globalPromptCache[index];
        var target = globalPromptCache[targetIndex];
        var currentOrder = parseInt(current.sort_order, 10);
        var targetOrder = parseInt(target.sort_order, 10);
        if (isNaN(currentOrder)) currentOrder = (index + 1) * 10;
        if (isNaN(targetOrder)) targetOrder = (targetIndex + 1) * 10;
        Promise.all([
            ChatAPI.updateGlobalPrompt(current.id, { sort_order: targetOrder }),
            ChatAPI.updateGlobalPrompt(target.id, { sort_order: currentOrder })
        ]).then(function () {
            ChatRenderer.setStatus('全局提示词顺序已调整');
            loadGlobalPrompts();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '调整顺序失败');
        });
    }

    function deleteGlobalPrompt(id) {
        ChatAPI.deleteGlobalPrompt(id).then(function () {
            globalPromptPendingDeleteId = null;
            ChatRenderer.setStatus('全局提示词已删除');
            loadGlobalPrompts();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '删除全局提示词失败');
        });
    }

    function findGlobalPromptRow(id) {
        var rows = document.querySelectorAll('.global-prompt-item');
        id = String(id);
        for (var i = 0; i < rows.length; i++) {
            if (String(rows[i].dataset.id) === id) {
                return rows[i];
            }
        }
        return null;
    }

    function exportCurrentConversation() {
        var current = ChatState.state.currentConversation;
        if (!current) {
            ChatRenderer.setStatus('暂无可导出的会话');
            return;
        }
        window.open(ChatAPI.getExportUrl(current.id), '_blank', 'noopener');
        ChatRenderer.setStatus('正在导出 Markdown...');
    }

    function openMemoryModal() {
        if (ChatState.state.streaming) {
            return;
        }
        document.getElementById('memory-modal').hidden = false;
        switchMemoryTab('manual');
        refreshMemoryExtractInfo();
        updateMemoryCounter();
        loadMemories();
    }

    function closeMemoryModal() {
        document.getElementById('memory-modal').hidden = true;
    }

    function switchMemoryTab(tabName) {
        var tabs = document.querySelectorAll('.memory-tab');
        tabs.forEach(function (tab) {
            var active = tab.dataset.memoryTab === tabName;
            tab.classList.toggle('active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
        });
        var panes = document.querySelectorAll('.memory-pane');
        panes.forEach(function (pane) {
            pane.hidden = pane.dataset.memoryPane !== tabName;
        });
        if (tabName === 'extract') {
            refreshMemoryExtractInfo();
        }
    }

    function refreshMemoryExtractInfo() {
        var info = document.getElementById('memory-extract-info');
        if (!info) { return; }
        var current = ChatState.state.currentConversation;
        var btn = document.getElementById('memory-extract-btn');
        if (!current || !current.id) {
            info.innerHTML = '<strong>未选中会话</strong><span>请先打开一个会话，再从其中提炼稳定记忆。</span>';
            if (btn) btn.disabled = true;
            return;
        }
        var title = current.title || '未命名会话';
        info.innerHTML = '<strong>当前会话</strong><span>' + escapeHtml(title) + '</span>';
        if (btn) btn.disabled = false;
    }

    function updateMemoryCounter() {
        var inputEl = document.getElementById('memory-content');
        var counter = document.getElementById('memory-char-counter');
        if (!inputEl || !counter) { return; }
        var length = inputEl.value.length;
        counter.textContent = length + ' / 4000';
        counter.classList.toggle('is-near-limit', length > 3600);
    }

    function setMemoryFileMeta(file) {
        var nameEl = document.getElementById('memory-file-name');
        var fileDrop = document.getElementById('memory-file-drop');
        if (fileDrop) {
            fileDrop.classList.toggle('has-file', !!file);
        }
        if (!nameEl) { return; }
        if (!file) {
            nameEl.textContent = '';
            return;
        }
        nameEl.textContent = file.name + ' · ' + formatFileSize(file.size || 0);
    }

    function formatFileSize(bytes) {
        bytes = parseInt(bytes, 10) || 0;
        if (bytes >= 1024 * 1024) {
            return (bytes / 1024 / 1024).toFixed(1) + ' MB';
        }
        if (bytes >= 1024) {
            return Math.round(bytes / 1024) + ' KB';
        }
        return bytes + ' B';
    }

    function isMobileViewport() {
        return window.matchMedia && window.matchMedia('(max-width: 768px)').matches;
    }

    function persistSidebarState(open) {
        // 仅桌面端持久化；移动端的展开是临时抽屉，不该跨刷新保留
        if (isMobileViewport()) { return; }
        try {
            if (window.localStorage) {
                window.localStorage.setItem('chat.sidebar_open', open ? '1' : '0');
            }
        } catch (e) {}
    }

    function openSidebar() {
        document.getElementById('chat-app').classList.add('sidebar-open');
        persistSidebarState(true);
    }

    function closeSidebar(opts) {
        // opts.silent = true 时不写入 localStorage（用于「选会话/新会话后自动关移动端抽屉」这类场景）
        // 默认是用户主动操作（mask 点击 / toggle 关闭），需要持久化
        document.getElementById('chat-app').classList.remove('sidebar-open');
        if (!(opts && opts.silent)) {
            persistSidebarState(false);
        }
        closeUserMenu();
    }

    function closeSidebarIfMobile() {
        if (isMobileViewport()) {
            closeSidebar({ silent: true });
        }
    }

    function toggleSidebar() {
        var app = document.getElementById('chat-app');
        var willOpen = !app.classList.contains('sidebar-open');
        app.classList.toggle('sidebar-open');
        persistSidebarState(willOpen);
        closeUserMenu();
    }

    function restoreSidebarState() {
        // 移动端永远默认收起；桌面端读 localStorage
        if (isMobileViewport()) { return; }
        try {
            if (window.localStorage && window.localStorage.getItem('chat.sidebar_open') === '1') {
                document.getElementById('chat-app').classList.add('sidebar-open');
            }
        } catch (e) {}
    }

    function toggleReasoning() {
        if (!reasoningSupported) {
            ChatRenderer.setStatus('当前模型未配置推理，请先在后台聊天设置中设置推理强度');
            return;
        }
        reasoningEnabled = !reasoningEnabled;
        try {
            if (window.localStorage) {
                window.localStorage.setItem('chat.reasoning_enabled', reasoningEnabled ? '1' : '0');
            }
        } catch (e) {}
        applyReasoningButtonState();
        ChatRenderer.setStatus(reasoningEnabled ? '已开启深度思考' : '已关闭深度思考');
    }

    function applyReasoningButtonState() {
        var btn = document.getElementById('reasoning-toggle');
        if (btn) {
            btn.setAttribute('aria-pressed', reasoningEnabled ? 'true' : 'false');
            btn.classList.toggle('is-active', !!reasoningEnabled);
            btn.classList.toggle('is-disabled', !reasoningSupported);
            btn.disabled = !reasoningSupported;
            btn.title = reasoningSupported ? '深度思考' : '当前模型未启用推理（后台聊天设置 → 推理强度）';
        }
        var menuItem = document.getElementById('plus-toggle-reasoning');
        if (menuItem) {
            menuItem.classList.toggle('is-disabled', !reasoningSupported);
            menuItem.setAttribute('aria-disabled', reasoningSupported ? 'false' : 'true');
        }
        if (typeof applyPlusToggleState === 'function') {
            applyPlusToggleState();
        }
    }

    function applyReasoningSupportFromSelection(fallback) {
        var found = modelOptions.find(function (m) { return parseInt(m.id, 10) === selectedProviderId; });
        if (found) {
            reasoningSupported = !!found.reasoning;
        } else {
            reasoningSupported = !!fallback;
        }
        if (!reasoningSupported && reasoningEnabled) {
            reasoningEnabled = false;
            try {
                if (window.localStorage) {
                    window.localStorage.setItem('chat.reasoning_enabled', '0');
                }
            } catch (e) {}
        }
        applyReasoningButtonState();
    }

    function applyModelSwitcherState() {
        var nameEl = document.getElementById('model-switcher-name');
        var btn = document.getElementById('model-switcher');
        var menu = document.getElementById('model-menu');
        var current = modelOptions.find(function (m) { return parseInt(m.id, 10) === selectedProviderId; });
        var label = current ? current.label : (modelOptions[0] && modelOptions[0].label) || 'BT';
        if (nameEl) {
            nameEl.textContent = label;
        }
        if (btn) {
            btn.title = current ? current.label : '切换模型';
            btn.disabled = modelOptions.length <= 1;
            btn.classList.toggle('is-single', modelOptions.length <= 1);
        }
        if (!menu) {
            return;
        }
        menu.innerHTML = '';
        modelOptions.forEach(function (option) {
            var optId = parseInt(option.id, 10);
            var isCurrent = optId === selectedProviderId;
            var caps = option.capabilities || {};
            var input = caps.input || {};
            var feat = caps.features || {};
            var output = caps.output || {};
            var badges = '';
            if (option.reasoning || feat.reasoning) {
                badges += '<span class="model-menu__badge model-menu__badge--reasoning" title="支持推理">' +
                    '<svg viewBox="0 0 24 24" aria-hidden="true"><path d="M12 3a6 6 0 0 0-3.8 10.7c.5.4.8 1 .8 1.6V17h6v-1.7c0-.6.3-1.2.8-1.6A6 6 0 0 0 12 3Z"></path><path d="M9.5 20h5"></path><path d="M10 17h4"></path></svg>' +
                '</span>';
            }
            if (output.image) {
                badges += '<span class="model-menu__badge model-menu__badge--image" title="图像生成">' +
                    '<svg viewBox="0 0 24 24" aria-hidden="true"><rect x="4" y="5" width="16" height="14" rx="3"></rect><path d="m7 16 3.4-3.4 2.6 2.6 2-2L18 16"></path><circle cx="9" cy="9" r="1.2"></circle></svg>' +
                '</span>';
            }

            var item = document.createElement('button');
            item.type = 'button';
            item.className = 'model-menu__item' + (isCurrent ? ' is-current' : '');
            item.dataset.providerId = String(optId);
            item.setAttribute('role', 'option');
            var iconHtml = option.icon ? '<span class="model-menu__icon">' + ChatRenderer.escapeHtml(option.icon) + '</span> ' : '';
            item.innerHTML = iconHtml + '<span class="model-menu__label">' + ChatRenderer.escapeHtml(option.label) + '</span>' +
                badges +
                (isCurrent ? '<svg class="model-menu__check" viewBox="0 0 24 24" aria-hidden="true"><path d="m5 13 4 4 10-10"></path></svg>' : '');
            menu.appendChild(item);
        });
    }

    function toggleModelMenu() {
        var menu = document.getElementById('model-menu');
        var btn = document.getElementById('model-switcher');
        if (!menu || !btn || modelOptions.length <= 1) {
            return;
        }
        var willOpen = menu.hidden;
        menu.hidden = !willOpen;
        btn.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
    }

    function closeModelMenu() {
        var menu = document.getElementById('model-menu');
        var btn = document.getElementById('model-switcher');
        if (menu) {
            menu.hidden = true;
        }
        if (btn) {
            btn.setAttribute('aria-expanded', 'false');
        }
    }

    function selectModel(providerId) {
        var pid = parseInt(providerId, 10);
        if (!pid || pid === selectedProviderId) {
            closeModelMenu();
            return;
        }
        var match = modelOptions.find(function (m) { return parseInt(m.id, 10) === pid; });
        if (!match) {
            return;
        }
        selectedProviderId = pid;
        applyImageGenMode();
        syncAttachmentsProvider();
        try {
            if (window.localStorage) {
                window.localStorage.setItem('chat.selected_provider_id', String(pid));
            }
        } catch (e) {}
        applyReasoningSupportFromSelection();
        applyModelSwitcherState();
        closeModelMenu();
        ChatRenderer.setStatus('已切换到 ' + match.label);
    }

    function toggleConversationMenu(item) {
        var menu = item.querySelector('.conversation-item-menu');
        var btn = item.querySelector('.conversation-item-action');
        if (!menu || !btn) {
            return;
        }
        var willOpen = menu.hidden;
        closeAllConversationMenus();
        if (willOpen) {
            menu.hidden = false;
            btn.setAttribute('aria-expanded', 'true');
        }
    }

    function closeAllConversationMenus() {
        var menus = document.querySelectorAll('.conversation-item-menu');
        menus.forEach(function (menu) {
            menu.hidden = true;
        });
        var btns = document.querySelectorAll('.conversation-item-action');
        btns.forEach(function (btn) {
            btn.setAttribute('aria-expanded', 'false');
        });
    }

    function renameConversationById(id) {
        var conversation = ChatState.state.conversations.find(function (item) {
            return String(item.id) === String(id);
        });
        if (!conversation || ChatState.state.streaming) {
            return;
        }
        var current = conversation.title || '新对话';
        var next = window.prompt('重命名会话', current);
        if (next === null) {
            return;
        }
        next = next.trim();
        if (!next) {
            ChatRenderer.setStatus('标题不能为空');
            return;
        }
        if (next === current) {
            return;
        }
        ChatAPI.updateConversation(id, { title: next }).then(function (updated) {
            ChatState.upsertConversation(updated);
            if (ChatState.state.currentConversation && String(ChatState.state.currentConversation.id) === String(id)) {
                ChatState.set({ currentConversation: updated });
            }
            ChatRenderer.renderConversations();
            ChatRenderer.renderHeader();
            ChatRenderer.setStatus('已重命名');
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '重命名失败');
        });
    }

    function deleteConversationById(id) {
        if (ChatState.state.streaming) {
            return;
        }
        if (!window.confirm('确定删除这个会话吗？')) {
            return;
        }
        var wasCurrent = ChatState.state.currentConversation && String(ChatState.state.currentConversation.id) === String(id);
        ChatAPI.deleteConversation(id).then(function () {
            ChatState.removeConversation(id);
            ChatRenderer.renderConversations();
            if (wasCurrent) {
                if (ChatState.state.conversations.length) {
                    return openConversation(ChatState.state.conversations[0].id);
                }
                ChatState.set({ currentConversation: null, messages: [] });
                ChatRenderer.renderAll();
            }
            ChatRenderer.setStatus('会话已删除');
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '删除失败');
        });
    }

    /* ====== Archive functions ====== */

    function openArchiveView() {
        ChatState.set({ archiveView: true, archiveConversations: [] });
        document.getElementById('chat-app').classList.add('is-archive-view');
        document.getElementById('archive-panel').hidden = false;
        loadArchiveConversations();
        /* 展开侧边栏以便查看 */
        var app = document.getElementById('chat-app');
        if (app && !app.classList.contains('sidebar-open')) {
            openSidebar();
        }
    }

    function closeArchiveView() {
        ChatState.set({ archiveView: false, archiveConversations: [] });
        document.getElementById('chat-app').classList.remove('is-archive-view');
        document.getElementById('archive-panel').hidden = true;
        ChatRenderer.renderConversations();
    }

    function loadArchiveConversations() {
        ChatAPI.listArchivedConversations().then(function (conversations) {
            ChatState.set({ archiveConversations: conversations || [] });
            ChatRenderer.renderArchiveConversations();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '加载归档会话失败');
        });
    }

    function archiveConversationById(id) {
        if (ChatState.state.streaming) {
            return;
        }
        ChatAPI.updateConversation(id, { archived: 1 }).then(function (updated) {
            ChatState.removeConversation(id);
            ChatState.upsertArchiveConversation(updated);
            ChatRenderer.renderConversations();
            if (ChatState.state.archiveView) {
                loadArchiveConversations();
            }
            ChatRenderer.setStatus('已归档');
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '归档失败');
        });
    }

    function unarchiveConversationById(id) {
        if (ChatState.state.streaming) {
            return;
        }
        ChatAPI.updateConversation(id, { archived: 0 }).then(function (updated) {
            ChatState.removeConversation(id);
            ChatState.upsertConversation(updated);
            if (ChatState.state.archiveView) {
                loadArchiveConversations();
            }
            ChatRenderer.renderConversations();
            ChatRenderer.setStatus('已恢复到主列表');
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '恢复失败');
        });
    }

    function toggleUserMenu() {
        var menu = document.getElementById('user-action-menu');
        var chip = document.getElementById('user-chip');
        var nextOpen = menu.hidden;
        menu.hidden = !nextOpen;
        chip.setAttribute('aria-expanded', nextOpen ? 'true' : 'false');
    }

    function closeUserMenu() {
        var menu = document.getElementById('user-action-menu');
        var chip = document.getElementById('user-chip');
        if (!menu || !chip) {
            return;
        }
        menu.hidden = true;
        chip.setAttribute('aria-expanded', 'false');
    }

    function scheduleMemoryReload() {
        if (memoryFilterTimer) {
            clearTimeout(memoryFilterTimer);
        }
        memoryFilterTimer = setTimeout(function () {
            memoryFilterTimer = null;
            loadMemories();
        }, 260);
    }

    function loadMemories(append) {
        var list = document.getElementById('memory-list');
        var count = document.getElementById('memory-list-count');
        if (!append) {
            memoryPage = 1;
            if (count) { count.textContent = '正在同步...'; }
            list.innerHTML = '<div class="memory-empty is-loading"><span></span><strong>正在加载记忆</strong><p>同步你的长期偏好和稳定事实...</p></div>';
        } else {
            var loader = document.getElementById('memory-load-more');
            if (loader) { loader.disabled = true; loader.textContent = '加载中...'; }
        }
        var page = append ? memoryPage : 1;
        ChatAPI.listMemories(page, 50, memoryFilters).then(function (data) {
            data = data || {};
            renderEmbeddingBar(data.embedding || {});
            memoryGlobalStats = {
                enabled: data.enabled_count || 0,
                manual: data.manual_count || 0,
                auto: data.auto_count || 0
            };
            if (append) {
                var newMemories = data.memories || [];
                memoryCache = memoryCache.concat(newMemories);
                memoryHasMore = data.has_more;
                memoryTotal = data.total;
                renderMemoryList();
            } else {
                memoryCache = data.memories || [];
                memoryHasMore = data.has_more;
                memoryTotal = data.total;
                memoryPage = page;
                renderMemories(memoryCache);
            }
        }).catch(function (error) {
            if (count) { count.textContent = '加载失败'; }
            list.innerHTML = '<div class="memory-empty is-error"><span>!</span><strong>记忆加载失败</strong><p>' + escapeHtml(error.message || '请稍后重试') + '</p></div>';
            renderEmbeddingBar({ enabled: false });
        });
    }

    function renderEmbeddingBar(meta) {
        var bar = document.getElementById('memory-embedding-bar');
        if (!bar) return;
        if (!meta || !meta.enabled) {
            bar.hidden = true;
            bar.innerHTML = '';
            return;
        }
        var pending = parseInt(meta.pending_count, 10) || 0;
        bar.hidden = false;
        bar.classList.toggle('has-pending', pending > 0);
        var label = pending > 0
            ? '<strong>' + pending + '</strong> 条可注入记忆需要向量化'
            : '当前可注入记忆均已向量化';
        bar.innerHTML = '<span class="memory-embedding-bar__icon" aria-hidden="true">' + (pending > 0 ? '!' : '✓') + '</span>'
            + '<span class="memory-embedding-bar__text">' + label + '</span>'
            + ' <span class="memory-embedding-bar__model">' + escapeHtml(meta.model || '') + '</span>'
            + (pending > 0
                ? '<button class="memory-embedding-bar__btn" type="button" id="memory-embed-recompute-btn">批量重算（最多 50 条/次）</button>'
                : '');
        var btn = document.getElementById('memory-embed-recompute-btn');
        if (btn) {
            btn.addEventListener('click', runEmbeddingRecompute);
        }
    }

    function runEmbeddingRecompute() {
        var btn = document.getElementById('memory-embed-recompute-btn');
        if (btn) { btn.disabled = true; btn.textContent = '正在重算...'; }
        ChatAPI.recomputeMemoryEmbeddings(50).then(function (data) {
            data = data || {};
            var msg = '完成 ' + (data.success || 0) + ' / 选中 ' + (data.picked || 0)
                + (data.failed ? '，失败 ' + data.failed : '')
                + (data.remaining_after ? '，仍剩 ' + data.remaining_after + ' 条待算' : '');
            ChatRenderer.setStatus('记忆向量重算：' + msg);
            loadMemories();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '批量重算失败');
            if (btn) { btn.disabled = false; btn.textContent = '批量重算（最多 50 条/次）'; }
        });
    }

    function recomputeMemoryEmbedding(id) {
        id = Number(id || 0);
        if (!id) return;
        var row = document.querySelector('.memory-item[data-id="' + id + '"]');
        var btn = row ? row.querySelector('.memory-vector-btn') : null;
        if (btn) {
            btn.disabled = true;
            btn.textContent = '向量化中...';
        }
        ChatAPI.recomputeMemoryEmbeddings(1, [id]).then(function (data) {
            data = data || {};
            var msg = data.success
                ? '记忆向量化完成'
                : ('记忆向量化未完成' + (data.failed ? '，失败 ' + data.failed + ' 条' : ''));
            ChatRenderer.setStatus(msg);
            loadMemories();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '记忆向量化失败');
            if (btn) {
                btn.disabled = false;
                btn.textContent = '向量化';
            }
        });
    }

    var WEIGHT_TIERS = [
        { value: 0, label: '普通记忆', hint: '常规注入候选' },
        { value: 3, label: '重要记忆', hint: '更优先进入上下文' },
        { value: 7, label: '关键记忆', hint: '优先保留和注入' },
        { value: 10, label: '置顶记忆', hint: '最高优先级' }
    ];

    function nearestWeightTier(w) {
        w = Math.max(0, Math.min(10, parseInt(w, 10) || 0));
        if (w >= 9) return 10;
        if (w >= 5) return 7;
        if (w >= 1) return 3;
        return 0;
    }

    function getWeightTier(w) {
        var value = nearestWeightTier(w);
        for (var i = 0; i < WEIGHT_TIERS.length; i++) {
            if (WEIGHT_TIERS[i].value === value) {
                return WEIGHT_TIERS[i];
            }
        }
        return WEIGHT_TIERS[0];
    }

    function renderMemories(memories) {
        memoryCache = Array.isArray(memories) ? memories.slice() : [];
        memoryEditingId = null;
        memoryPendingDeleteId = null;
        renderMemoryList();
    }

    function loadMoreMemories() {
        memoryPage++;
        loadMemories(true);
    }

    function renderMemoryList() {
        var list = document.getElementById('memory-list');
        var count = document.getElementById('memory-list-count');
        syncMemoryFilters();
        if (!memoryCache.length && !memoryHasMore) {
            if (count) { count.textContent = '0 条记忆'; }
            list.innerHTML = '<div class="memory-empty"><span>✦</span><strong>暂无长期记忆</strong><p>可以手动添加一条偏好，或从当前会话中自动提炼。</p></div>';
            return;
        }
        if (count) {
            if (memoryHasMore) {
                count.textContent = '已加载 ' + memoryCache.length + ' / ' + memoryTotal + ' 条 · 全部启用 ' + memoryGlobalStats.enabled + ' · 手动 ' + memoryGlobalStats.manual + ' · 自动 ' + memoryGlobalStats.auto;
            } else {
                count.textContent = memoryTotal + ' 条 · 启用 ' + memoryGlobalStats.enabled + ' · 手动 ' + memoryGlobalStats.manual + ' · 自动 ' + memoryGlobalStats.auto;
            }
        }
        if (!memoryCache.length && !memoryHasMore) {
            list.innerHTML = '<div class="memory-empty"><span>⌕</span><strong>没有符合条件的记忆</strong><p>试试清空搜索词，或切换筛选条件。</p></div>';
            return;
        }
        var html = renderMemoryGroups(memoryCache);
        // 加载更多按钮
        if (memoryHasMore) {
            html += '<div class="memory-load-more-wrap"><button id="memory-load-more" class="ghost-btn memory-load-more-btn" type="button">加载更多（还剩 ' + Math.max(0, memoryTotal - memoryCache.length) + ' 条）</button></div>';
        } else if (memoryCache.length > 50) {
            html += '<div class="memory-load-more-wrap"><span class="memory-all-loaded">已加载全部 ' + memoryTotal + ' 条记忆</span></div>';
        }
        list.innerHTML = html;
        var loadMoreBtn = document.getElementById('memory-load-more');
        if (loadMoreBtn) {
            loadMoreBtn.addEventListener('click', loadMoreMemories);
        }
    }

    function syncMemoryFilters() {
        document.querySelectorAll('[data-memory-source-filter]').forEach(function (btn) {
            var active = (btn.dataset.memorySourceFilter || 'all') === memoryFilters.source;
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
        document.querySelectorAll('[data-memory-status-filter]').forEach(function (btn) {
            var active = (btn.dataset.memoryStatusFilter || 'all') === memoryFilters.status;
            btn.classList.toggle('active', active);
            btn.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
    }

    function getMemorySourceType(memory) {
        var origin = String((memory && (memory.origin || memory.source)) || '').toLowerCase();
        return origin.indexOf('auto:') === 0 ? 'auto' : 'manual';
    }

    function getMemorySourceLabel(memory) {
        return getMemorySourceType(memory) === 'auto' ? '系统自动提炼' : '手动添加';
    }

    function renderMemoryGroups(memories) {
        if (memoryFilters.source !== 'all') {
            return memories.map(renderMemoryItem).join('');
        }
        var manual = [];
        var auto = [];
        memories.forEach(function (memory) {
            if (getMemorySourceType(memory) === 'auto') {
                auto.push(memory);
            } else {
                manual.push(memory);
            }
        });
        var html = '';
        if (manual.length) {
            html += renderMemoryGroup('手动添加', manual);
        }
        if (auto.length) {
            html += renderMemoryGroup('系统自动提炼', auto);
        }
        return html;
    }

    function renderMemoryGroup(title, memories) {
        return '<div class="memory-section-title"><strong>' + escapeHtml(title) + '</strong><span>' + memories.length + ' 条</span></div>'
            + memories.map(renderMemoryItem).join('');
    }

    function renderMemoryItem(memory) {
        var id = String(memory.id || '');
        var enabled = String(memory.enabled || 0) !== '0';
        var weightTier = getWeightTier(memory.weight);
        var weight = weightTier.value;
        var sourceType = getMemorySourceType(memory);
        var isEditing = String(memoryEditingId || '') === id;
        var isConfirmingDelete = String(memoryPendingDeleteId || '') === id;
        var meta = [];
        meta.push('<span class="memory-source-pill is-' + sourceType + '">' + escapeHtml(getMemorySourceLabel(memory)) + '</span>');
        if (memory.category) {
            meta.push('<span class="memory-tag">' + escapeHtml(memory.category) + '</span>');
        }
        // embedding 状态徽标：用于 Task 5 之后区分「已向量化 / 待向量化 / 模型失效」
        if (memory.embedding_status === 'ready') {
            meta.push('<span class="memory-embed memory-embed-ready" title="已向量化（' + escapeHtml(memory.embedding_model || '') + '）">向量就绪</span>');
        } else if (memory.embedding_status === 'pending') {
            meta.push('<span class="memory-embed memory-embed-pending" title="这条记忆尚未向量化；若它满足注入条件，会被顶部批量重算处理">待向量</span>');
        } else if (memory.embedding_status === 'stale') {
            meta.push('<span class="memory-embed memory-embed-stale" title="向量已失效（模型已切换），点击下方「批量重算」">需重算</span>');
        }
        meta.push('<span class="memory-weight-pill" title="' + escapeHtml(weightTier.hint) + '">' + escapeHtml(weightTier.label) + '</span>');

        var weightOptions = WEIGHT_TIERS.map(function (tier) {
            return '<option value="' + tier.value + '"' + (tier.value === weight ? ' selected' : '') + '>'
                + escapeHtml(tier.label) + '</option>';
        }).join('');
        var pinClass = weight === 10 ? ' memory-item-pinned' : '';
        var disabledClass = enabled ? '' : ' memory-item-disabled';
        var contentHtml = isEditing
            ? '<div class="memory-edit-box"><textarea class="settings-textarea memory-edit-input" maxlength="4000" rows="5">' + escapeHtml(memory.content || '') + '</textarea><div class="memory-edit-note">仅修改记忆内容，来源分类保持不变。</div></div>'
            : '<div class="memory-item-content">' + escapeHtml(memory.content || '') + '</div>';
        var vectorAction = (!isEditing && (memory.embedding_status === 'pending' || memory.embedding_status === 'stale'))
            ? '<button class="memory-vector-btn ghost-btn vector" type="button" title="只给这条记忆生成或重建向量索引">向量化</button>'
            : '';
        var actionsHtml = isEditing
            ? '<button class="memory-edit-save-btn solid-btn" type="button">保存修改</button><button class="memory-edit-cancel-btn ghost-btn" type="button">取消</button>'
            : '<select class="memory-weight-select" title="' + escapeHtml(weightTier.hint) + '">' + weightOptions + '</select>' + vectorAction + '<button class="memory-edit-btn ghost-btn" type="button">编辑</button><button class="memory-toggle-btn ghost-btn" type="button">' + (enabled ? '停用' : '启用') + '</button><button class="memory-delete-btn ghost-btn danger" type="button">删除</button>';
        var confirmHtml = isConfirmingDelete
            ? '<div class="memory-delete-confirm"><div><strong>删除这条记忆？</strong><span>删除后不会再参与任何会话。</span></div><div><button class="memory-cancel-delete-btn ghost-btn" type="button">取消</button><button class="memory-confirm-delete-btn solid-btn danger-solid-btn" type="button">确认删除</button></div></div>'
            : '';

        return '<div class="memory-item' + pinClass + disabledClass + '" data-id="' + escapeHtml(id) + '" data-enabled="' + (enabled ? '1' : '0') + '" data-weight="' + weight + '" data-source="' + sourceType + '">' +
            '<div class="memory-item-top">' +
                '<div class="memory-item-badges">' + meta.join('') + '</div>' +
                '<span class="memory-status-pill ' + (enabled ? 'is-enabled' : 'is-disabled') + '">' + (enabled ? '已启用' : '已停用') + '</span>' +
            '</div>' +
            contentHtml +
            '<div class="memory-item-footer">' +
                '<div class="memory-item-meta">更新于 ' + escapeHtml(memory.updated_at || '') + '</div>' +
                '<div class="memory-item-actions">' + actionsHtml + '</div>' +
            '</div>' +
            confirmHtml +
        '</div>';
    }

    function runMemoryImport() {
        var statusEl = document.getElementById('memory-import-status');
        var btn = document.getElementById('memory-import-btn');
        var fileInput = document.getElementById('memory-file-input');
        var fileDrop = document.getElementById('memory-file-drop');
        var pasteEl = document.getElementById('memory-import-text');

        var file = (fileInput && fileInput.files && fileInput.files[0]) || (fileDrop && fileDrop.__droppedFile) || null;
        var pasted = (pasteEl && pasteEl.value || '').trim();

        if (!file && !pasted) {
            if (statusEl) statusEl.textContent = '请选择文件或粘贴一段文本';
            return;
        }
        if (file && file.size > 10 * 1024 * 1024) {
            if (statusEl) statusEl.textContent = '文件超过 10 MB 上限';
            return;
        }

        if (statusEl) statusEl.textContent = '正在调用记忆模型提炼，长文本可能需要数分钟…';
        if (btn) btn.disabled = true;

        var payload = file
            ? { file: file, max_items: 50 }
            : { text: pasted, source_label: '直接粘贴', max_items: 50 };

        ChatAPI.importMemories(payload).then(function (data) {
            data = data || {};
            var msg = '已新增 ' + (data.created || 0) + ' 条记忆，跳过 ' + (data.skipped || 0) + ' 条重复';
            if (data.truncated) {
                var maxK = data.max_chars ? Math.round(data.max_chars / 1000) : 200;
                msg += '（输入超长，已截断到 ' + maxK + 'k 字）';
            }
            if (data.embedding && data.embedding.success) {
                msg += '，已向量化 ' + data.embedding.success + ' 条';
            }
            if (data.provider && data.provider.model) {
                msg += '，使用模型：' + data.provider.model;
            }
            if (statusEl) statusEl.textContent = msg;
            ChatRenderer.setStatus('记忆导入完成：+' + (data.created || 0));
            // 清空输入
            if (fileInput) fileInput.value = '';
            if (fileDrop) fileDrop.__droppedFile = null;
            setMemoryFileMeta(null);
            if (pasteEl) pasteEl.value = '';
            loadMemories();
        }).catch(function (error) {
            if (statusEl) statusEl.textContent = error.message || '导入失败';
            ChatRenderer.setStatus(error.message || '导入失败');
        }).then(function () {
            if (btn) btn.disabled = false;
        });
    }

    function runMemoryExtract() {
        var statusEl = document.getElementById('memory-extract-status');
        var btn = document.getElementById('memory-extract-btn');
        var current = ChatState.state.currentConversation;
        if (!current || !current.id) {
            if (statusEl) statusEl.textContent = '请先选中一个会话';
            return;
        }
        if (statusEl) statusEl.textContent = '正在扫描会话并调记忆模型，可能需要 15-60 秒…';
        if (btn) btn.disabled = true;

        ChatAPI.extractMemoriesFromConversation(current.id, 30).then(function (data) {
            data = data || {};
            var msg = '提炼完成，新增 ' + (data.created || 0) + ' 条，跳过 ' + (data.skipped || 0) + ' 条重复';
            if (data.embedding && data.embedding.success) {
                msg += '，已向量化 ' + data.embedding.success + ' 条';
            }
            if (data.provider && data.provider.model) {
                msg += '，使用模型：' + data.provider.model;
            }
            if (statusEl) statusEl.textContent = msg;
            ChatRenderer.setStatus('从会话提炼记忆完成：+' + (data.created || 0));
            loadMemories();
        }).catch(function (error) {
            if (statusEl) statusEl.textContent = error.message || '提炼失败';
            ChatRenderer.setStatus(error.message || '提炼失败');
        }).then(function () {
            if (btn) btn.disabled = false;
        });
    }

    function saveMemory() {
        var inputEl = document.getElementById('memory-content');
        var btn = document.getElementById('memory-save-btn');
        var content = inputEl.value.trim();
        if (!content) {
            ChatRenderer.setStatus('记忆内容不能为空');
            return;
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = '保存中...';
        }
        ChatAPI.createMemory(content).then(function () {
            inputEl.value = '';
            updateMemoryCounter();
            ChatRenderer.setStatus('记忆已保存');
            loadMemories();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '保存记忆失败');
        }).then(function () {
            if (btn) {
                btn.disabled = false;
                btn.textContent = '保存记忆';
            }
        });
    }

    function toggleMemory(id, enabled) {
        ChatAPI.updateMemory(id, { enabled: enabled }).then(function () {
            loadMemories();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '更新记忆失败');
        });
    }

    function saveMemoryEdit(id) {
        var row = findMemoryRow(id);
        var inputEl = row ? row.querySelector('.memory-edit-input') : null;
        var btn = row ? row.querySelector('.memory-edit-save-btn') : null;
        if (!inputEl) {
            return;
        }
        var content = inputEl.value.trim();
        if (!content) {
            ChatRenderer.setStatus('记忆内容不能为空');
            return;
        }
        if (btn) {
            btn.disabled = true;
            btn.textContent = '保存中...';
        }
        ChatAPI.updateMemory(id, { content: content }).then(function () {
            memoryEditingId = null;
            ChatRenderer.setStatus('记忆已更新');
            loadMemories();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '更新记忆失败');
            if (btn) {
                btn.disabled = false;
                btn.textContent = '保存修改';
            }
        });
    }

    function findMemoryRow(id) {
        var rows = document.querySelectorAll('.memory-item');
        id = String(id);
        for (var i = 0; i < rows.length; i++) {
            if (String(rows[i].dataset.id) === id) {
                return rows[i];
            }
        }
        return null;
    }

    function changeMemoryWeight(id, weight) {
        var w = parseInt(weight, 10);
        if (isNaN(w)) return;
        ChatAPI.updateMemory(id, { weight: w }).then(function () {
            var tier = getWeightTier(w);
            ChatRenderer.setStatus('已设为' + tier.label);
            loadMemories();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '更新记忆失败');
        });
    }

    function deleteMemory(id) {
        ChatAPI.deleteMemory(id).then(function () {
            memoryPendingDeleteId = null;
            ChatRenderer.setStatus('记忆已删除');
            loadMemories();
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '删除记忆失败');
        });
    }

    function sendMessage() {
        if (ChatState.state.streaming) {
            requestStopGeneration();
            return;
        }
        if (ChatState.state.editingMessage) {
            ChatRenderer.setStatus('请在消息气泡内点击发送或取消编辑');
            return;
        }
        var content = input.value.trim();
        var attachments = window.ChatAttachments ? window.ChatAttachments.getAll() : [];
        var imageGen = isImageGenProvider();

        if (!content && !attachments.length) {
            return;
        }
        if (window.ChatAttachments && window.ChatAttachments.hasPending && window.ChatAttachments.hasPending()) {
            ChatRenderer.setStatus('附件还在解析中，请稍后重试');
            return;
        }
        if (imageGen && !content) {
            ChatRenderer.setStatus('请输入画图提示词');
            return;
        }

        var imageOptions = imageGen ? collectImageOptions() : null;
        var references = getReferencesPayload();

        ensureConversation().then(function (conversation) {
            if (!conversation) {
                throw new Error('会话创建失败');
            }
            if (imageGen && getImageApiMode() === 'images_generations') {
                if (attachments.length) {
                    throw new Error('当前图片生成接口暂不支持附件，请去掉附件后重试');
                }
                startImageGeneration(conversation.id, content, imageOptions, references);
                return;
            }
            startStream(conversation.id, content, 'send', attachments, imageOptions, references);
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '发送失败');
        });
    }

    function getSelectedProvider() {
        return modelOptions.find(function (m) { return parseInt(m.id, 10) === selectedProviderId; }) || null;
    }

    function isImageGenProvider() {
        var found = getSelectedProvider();
        return !!(found && found.capabilities && found.capabilities.output && found.capabilities.output.image);
    }

    function getImageApiMode() {
        var found = getSelectedProvider();
        var endpoint = String((found && found.endpoint_path) || '').toLowerCase();
        return endpoint.indexOf('/images/generations') !== -1 ? 'images_generations' : 'chat_completions';
    }

    function collectImageOptions() {
        var sizeEl = document.getElementById('image-mode-size');
        var countEl = document.getElementById('image-mode-count');
        var qualityEl = document.getElementById('image-mode-quality');
        var opts = {};
        if (sizeEl && sizeEl.value) { opts.size = sizeEl.value; }
        if (countEl && countEl.value) { opts.n = parseInt(countEl.value, 10); }
        if (qualityEl && qualityEl.value) { opts.quality = qualityEl.value; }
        return opts;
    }

    function applyImageGenMode() {
        var wrap = document.getElementById('image-options-wrap');
        var form = document.getElementById('composer-form');
        var on = isImageGenProvider();
        if (wrap) { wrap.hidden = !on; }
        if (form) { form.classList.toggle('is-image-mode', on); }
        if (on) {
            input.placeholder = '描述你想生成的图片。例：赛博朋克风格的太空狗';
        } else {
            input.placeholder = '给 BT 发消息';
            // 关闭可能还开着的参数弹层
            var menu = document.getElementById('image-options-menu');
            var btn = document.getElementById('image-options-btn');
            if (menu) { menu.hidden = true; }
            if (btn) { btn.setAttribute('aria-expanded', 'false'); }
        }
        applyReasoningButtonState();
    }

    function syncAttachmentsProvider() {
        if (!window.ChatAttachments) { return; }
        var found = modelOptions.find(function (m) { return parseInt(m.id, 10) === selectedProviderId; });
        if (window.ChatAttachments.setImageToolInputAllowed) {
            window.ChatAttachments.setImageToolInputAllowed(imageToolInputAllowed);
        }
        window.ChatAttachments.setProvider(found || null);
    }

    function bindPlusMenuToggles() {
        var menu = document.getElementById('composer-plus-menu');
        if (!menu) { return; }
        menu.addEventListener('click', function (e) {
            var item = e.target.closest('.composer-plus-menu__item[data-toggle]');
            if (!item) { return; }
            e.preventDefault();
            e.stopPropagation();
            var which = item.getAttribute('data-toggle');
            if (which === 'reasoning') {
                toggleReasoning();
            } else if (which === 'web_search') {
                webSearchOnce = !webSearchOnce;
            } else if (which === 'tools') {
                toolsEnabledLocal = !toolsEnabledLocal;
                try {
                    if (window.localStorage) {
                        window.localStorage.setItem('chat.tools_enabled_local', toolsEnabledLocal ? '1' : '0');
                    }
                } catch (err) {}
                if (!toolsEnabledLocal) { webSearchOnce = false; }
                ChatRenderer.setStatus(toolsEnabledLocal ? '已开启工具调用' : '已关闭工具调用');
            }
            applyPlusToggleState();
        });
        applyPlusToggleState();
    }

    function applyPlusToggleState() {
        setPlusToggleChecked('plus-toggle-reasoning', !!reasoningEnabled);
        setPlusToggleChecked('plus-toggle-web-search', !!webSearchOnce && toolsEnabledLocal);
        setPlusToggleChecked('plus-toggle-tools', !!toolsEnabledLocal);
        var webItem = document.getElementById('plus-toggle-web-search');
        if (webItem) {
            webItem.classList.toggle('is-disabled', !toolsEnabledLocal);
            webItem.setAttribute('aria-disabled', toolsEnabledLocal ? 'false' : 'true');
        }
    }

    function setPlusToggleChecked(id, on) {
        var el = document.getElementById(id);
        if (!el) { return; }
        el.classList.toggle('is-on', !!on);
        el.setAttribute('aria-checked', on ? 'true' : 'false');
    }

    function bindImageOptionsMenu() {
        var btn = document.getElementById('image-options-btn');
        var menu = document.getElementById('image-options-menu');
        if (!btn || !menu) { return; }
        btn.addEventListener('click', function (e) {
            e.stopPropagation();
            var open = !menu.hidden;
            menu.hidden = open;
            btn.setAttribute('aria-expanded', open ? 'false' : 'true');
        });
        document.addEventListener('click', function (e) {
            if (!menu.hidden && !menu.contains(e.target) && e.target !== btn && !btn.contains(e.target)) {
                menu.hidden = true;
                btn.setAttribute('aria-expanded', 'false');
            }
        });
    }

    function consumeToolModeForSend() {
        if (!toolsEnabledLocal) {
            return 'off';
        }
        if (webSearchOnce) {
            webSearchOnce = false;
            applyPlusToggleState();
            return 'force_web_search';
        }
        return 'auto';
    }

    function regenerateLastAnswer() {
        var current = ChatState.state.currentConversation;
        if (!current || ChatState.state.streaming) {
            return;
        }
        startStream(current.id, '', 'regenerate');
    }

    function addReference(ref) {
        if (!ref || !ref.id || !ref.type) {
            return;
        }
        var refs = ChatState.state.references.slice();
        var exists = refs.some(function (item) {
            return item.type === ref.type && String(item.id) === String(ref.id);
        });
        if (!exists) {
            refs.push(ref);
            ChatState.set({ references: refs });
        }
        renderReferenceBar();
        ChatRenderer.setStatus(ref.type === 'image' ? '已引用图片，发送时会用于当前对话或图像工具' : '已引用消息，发送时会作为上下文');
    }

    function getReferencesPayload() {
        return ChatState.state.references.map(function (ref) {
            return { type: ref.type, id: ref.id };
        });
    }

    function clearReferences() {
        ChatState.set({ references: [] });
        renderReferenceBar();
        ChatRenderer.setStatus('Enter 发送，Shift + Enter 换行');
    }

    function startEditMessage(message) {
        if (!message || ChatState.state.streaming) {
            return;
        }
        if (!isLastUserMessage(message)) {
            ChatRenderer.setStatus('仅支持编辑上一条用户消息');
            return;
        }
        ChatState.set({ editingMessage: { id: message.id, content: message.content || '' } });
        ChatRenderer.renderAll();
        ChatRenderer.setStatus('正在编辑上一条消息');
    }

    function cancelEditMessage() {
        ChatState.set({ editingMessage: null });
        ChatRenderer.renderAll();
        ChatRenderer.setStatus('已取消编辑');
    }

    function submitInlineEdit(message, value) {
        if (!message || ChatState.state.streaming) {
            return;
        }
        if (!isLastUserMessage(message)) {
            ChatRenderer.setStatus('仅支持编辑上一条用户消息');
            return;
        }
        var content = String(value || '').trim();
        if (!content) {
            ChatRenderer.setStatus('消息内容不能为空');
            return;
        }
        var current = ChatState.state.currentConversation;
        if (!current) {
            ChatRenderer.setStatus('未找到当前会话');
            return;
        }
        startStream(current.id, content, 'edit', [], null, getReferencesPayload(), message.id);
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

    function renderReferenceBar() {
        var old = document.getElementById('composer-reference-bar');
        var wrap = document.querySelector('.composer-wrap');
        var formEl = document.getElementById('composer-form');
        if (!wrap || !formEl) {
            return;
        }
        if (old) {
            old.remove();
        }
        var refs = ChatState.state.references || [];
        if (!refs.length) {
            return;
        }
        var bar = document.createElement('div');
        bar.id = 'composer-reference-bar';
        bar.className = 'composer-reference-bar';
        refs.forEach(function (ref, index) {
            var chip = document.createElement('div');
            chip.className = 'composer-reference-chip' + (ref.type === 'image' ? ' composer-reference-chip--image' : '');
            if (ref.type === 'image') {
                var src = ref.url || '';
                chip.title = ref.label || ('#' + ref.id);
                chip.innerHTML = '<span class="composer-reference-chip__thumb" aria-hidden="true">' +
                    (src ? '<img src="' + escapeLocal(src) + '" alt="' + escapeLocal(ref.label || ('#' + ref.id)) + '">' : '<span class="composer-reference-chip__thumb-fallback">图</span>') +
                    '</span>' +
                    '<button type="button" class="composer-reference-chip__remove" data-remove-ref="' + index + '" aria-label="移除引用图片">×</button>' +
                    '<span class="sr-only">' + escapeLocal(ref.label || ('#' + ref.id)) + '</span>';
            } else {
                chip.innerHTML = '<span>' + (ref.type === 'image' ? '图片' : '消息') + '：' + escapeLocal(ref.label || ('#' + ref.id)) + '</span><button type="button" data-remove-ref="' + index + '">×</button>';
            }
            bar.appendChild(chip);
        });
        bar.addEventListener('click', function (event) {
            var removeBtn = event.target.closest('[data-remove-ref]');
            if (removeBtn) {
                var idx = parseInt(removeBtn.dataset.removeRef, 10);
                var next = ChatState.state.references.slice();
                next.splice(idx, 1);
                ChatState.set({ references: next });
                renderReferenceBar();
                ChatRenderer.setStatus(next.length ? '已更新引用' : 'Enter 发送，Shift + Enter 换行');
                return;
            }
        });
        wrap.insertBefore(bar, formEl);
    }

    function clearMessageLongPress() {
        if (messageLongPressTimer) {
            clearTimeout(messageLongPressTimer);
        }
        messageLongPressTimer = null;
        messageLongPressTargetId = null;
        messageLongPressStartX = 0;
        messageLongPressStartY = 0;
    }

    function hasActiveTextSelection() {
        try {
            var sel = window.getSelection ? window.getSelection() : null;
            if (!sel) {
                return false;
            }
            if (typeof sel.isCollapsed === 'boolean' && sel.isCollapsed) {
                return false;
            }
            return String(sel.toString() || '').length > 0;
        } catch (e) {
            return false;
        }
    }

    function deleteMessage(message) {
        if (!message || ChatState.state.streaming) {
            return;
        }
        var withAssistant = false;
        if (message.role === 'user') {
            if (!window.confirm('确定删除这条用户消息吗？')) {
                return;
            }
            withAssistant = window.confirm('是否同时删除这条用户消息对应的助手回复？\n\n确定：一起删除\n取消：只删除当前消息');
        } else if (!window.confirm('确定删除这条消息吗？')) {
            return;
        }
        ChatAPI.deleteMessage(message.id, withAssistant).then(function (data) {
            if (data.conversation) {
                ChatState.upsertConversation(data.conversation);
                ChatState.set({ currentConversation: data.conversation });
            }
            ChatState.setMessages(data.messages || []);
            ChatRenderer.renderAll();
            ChatRenderer.setStatus('消息已删除');
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '删除消息失败');
        });
    }

    function switchMessageVersion(message, direction) {
        if (!message || ChatState.state.streaming) {
            return;
        }
        ChatAPI.switchMessageVersion(message.id, direction).then(function (data) {
            if (data.conversation) {
                ChatState.upsertConversation(data.conversation);
                ChatState.set({ currentConversation: data.conversation });
            }
            ChatState.setMessages(data.messages || []);
            ChatRenderer.renderAll();
            ChatRenderer.setStatus('已切换消息版本');
        }).catch(function (error) {
            ChatRenderer.setStatus(error.message || '切换版本失败');
        });
    }

    function escapeLocal(value) {
        return String(value || '').replace(/[&<>"']/g, function (ch) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[ch];
        });
    }

    function requestStopGeneration() {
        var runId = ChatState.state.currentRunId;
        if (!runId && ChatState.state.streamController) {
            ChatState.state.streamController.abort();
            ChatState.set({ stopping: false, streamTerminalStatus: 'cancelled', streamController: null });
            setStreaming(false);
            ChatRenderer.setStatus('已停止生成');
            return;
        }
        if (!runId || ChatState.state.stopping) {
            return;
        }
        var current = ChatState.state.currentConversation;
        var controller = ChatState.state.streamController;
        ChatState.set({ stopping: true, streamTerminalStatus: null, streamController: null });
        setStreaming(true);
        ChatRenderer.setStatus('正在停止生成...');
        if (controller) {
            controller.abort();
        }
        if (current) {
            startRecoveryPolling(current.id);
        }
        ChatAPI.stopGeneration(runId).catch(function (error) {
            ChatState.set({ stopping: false });
            ChatRenderer.setStatus(error.message || '停止生成失败');
        });
    }

    function markLocalAssistantCancelled() {
        var messages = ChatState.state.messages;
        for (var i = messages.length - 1; i >= 0; i--) {
            if (messages[i].role === 'assistant' && messages[i].status === 'streaming') {
                messages[i].status = 'cancelled';
                ChatRenderer.updateMessageElement(messages[i]);
                return;
            }
        }
    }

    function ensureConversation() {
        if (ChatState.state.currentConversation) {
            return Promise.resolve(ChatState.state.currentConversation);
        }
        return ChatAPI.createConversation().then(function (conversation) {
            ChatState.upsertConversation(conversation);
            ChatState.set({ currentConversation: conversation, messages: [] });
            ChatRenderer.renderAll();
            return conversation;
        });
    }

    function startImageGeneration(conversationId, content, imageOptions, references) {
        input.value = '';
        autoResizeInput();
        if (window.ChatAttachments) { window.ChatAttachments.clear(); }
        clearReferences();
        ChatState.set({ editingMessage: null });
        var localUserMessageId = appendLocalUserMessage(content, [], references);
        setStreaming(true);
        document.body.classList.toggle('is-image-streaming', true);
        ChatRenderer.setStatus('正在生成图片… (可能 10–60 秒)');

        var controller = new AbortController();
        ChatState.set({ streamController: controller, currentRunId: null, stopping: false, streamTerminalStatus: null });
        var payload = Object.assign({
            conversation_id: conversationId,
            provider_id: selectedProviderId || 0,
            prompt: content,
            references: references || []
        }, imageOptions || {});

        fetch('/chat/api/generate_image.php', {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload),
            signal: controller.signal
        }).then(function (response) {
            return response.text().then(function (text) {
                var json = null;
                try { json = text ? JSON.parse(text) : null; } catch (e) { json = null; }
                if (!response.ok || !json || json.success === false) {
                    throw new Error((json && json.message) || '图片生成失败');
                }
                return json.data || {};
            });
        }).then(function (data) {
            if (data.conversation) {
                ChatState.upsertConversation(data.conversation);
                ChatState.set({ currentConversation: data.conversation });
            }
            if (data.user_message) {
                pendingLocalUserMessageId = localUserMessageId;
                replacePendingLocalUserMessage(data.user_message);
            }
            if (data.assistant_message) {
                ChatState.addMessage(data.assistant_message);
            }
            ChatState.set({ streamTerminalStatus: 'done', streamController: null });
            ChatRenderer.renderAll();
            ChatRenderer.renderConversations();
            ChatRenderer.renderHeader();
            ChatRenderer.setStatus('图片生成完成');
        }).catch(function (error) {
            if (error.name !== 'AbortError') {
                markLocalUserMessageFailed(localUserMessageId);
                ChatRenderer.setStatus(error.message || '图片生成失败');
            }
        }).finally(function () {
            setStreaming(false);
        });
    }

    function startStream(conversationId, content, mode, attachments, imageOptions, references, editMessageId) {
        mode = mode || 'send';
        attachments = attachments || [];
        var localUserMessageId = null;
        if (mode === 'send' || mode === 'edit') {
            input.value = '';
            autoResizeInput();
            if (window.ChatAttachments) { window.ChatAttachments.clear(); }
            clearReferences();
            ChatState.set({ editingMessage: null });
            if (mode === 'send') {
                localUserMessageId = appendLocalUserMessage(content, attachments, references);
                pendingLocalUserMessageId = localUserMessageId;
            } else if (mode === 'edit') {
                ChatRenderer.renderAll();
            }
        }
        setStreaming(true);
        var imageGen = isImageGenProvider();
        document.body.classList.toggle('is-image-streaming', !!imageGen);
        ChatRenderer.setStatus(mode === 'regenerate' ? '正在重新生成...' : (imageGen ? '正在生成图片… (可能 10–60 秒)' : '正在生成...'));

        var controller = new AbortController();
        ChatState.set({ streamController: controller, currentRunId: null, stopping: false, streamTerminalStatus: null });

        var payload = {
            conversation_id: conversationId,
            content: content,
            mode: mode,
            reasoning: !!reasoningEnabled,
            provider_id: selectedProviderId || 0,
            attachments: attachments,
            references: references || [],
            tool_mode: consumeToolModeForSend(),
        };
        if (mode === 'edit' && editMessageId) {
            payload.edit_message_id = editMessageId;
        }
        if (imageOptions && Object.keys(imageOptions).length) {
            payload.image_options = imageOptions;
        }
        logStreamDiagnostic('fetch_start', {
            conversation_id: conversationId,
            mode: mode,
            reasoning: !!reasoningEnabled,
            provider_id: selectedProviderId || 0,
            tool_mode: payload.tool_mode,
            attachments: Array.isArray(attachments) ? attachments.length : 0,
            references: Array.isArray(references) ? references.length : 0
        });
        var streamHeaders = { 'Content-Type': 'application/json' };
        var streamCsrfToken = ChatAPI.getCsrfToken ? ChatAPI.getCsrfToken() : '';
        if (streamCsrfToken) {
            streamHeaders['X-CSRF-Token'] = streamCsrfToken;
        }
        fetch('/chat/api/stream.php', {
            method: 'POST',
            credentials: 'include',
            headers: streamHeaders,
            body: JSON.stringify(payload),
            signal: controller.signal
        }).then(function (response) {
            if (!response.ok || !response.body) {
                return response.text().then(function (text) {
                    var json = null;
                    try { json = text ? JSON.parse(text) : null; } catch (e) { json = null; }
                    throw new Error(response.status === 401 ? '请先登录' : ((json && json.message) || '聊天请求失败'));
                });
            }
            return readEventStream(response.body);
        }).catch(function (error) {
            if (error.name === 'AbortError') {
                if (ChatState.state.currentRunId && ChatState.state.currentConversation) {
                    ChatState.set({ streamController: null });
                    setStreaming(true);
                    ChatRenderer.setStatus('正在后台生成...');
                    startRecoveryPolling(ChatState.state.currentConversation.id);
                }
                return;
            }
            if (localUserMessageId) {
                markLocalUserMessageFailed(localUserMessageId);
            }
            ChatRenderer.setStatus(error.message || '生成失败');
            setStreaming(false);
        });
    }

    function appendLocalUserMessage(content, attachments, references) {
        var id = 'local-user-' + Date.now() + '-' + Math.random().toString(16).slice(2);
        var message = {
            id: id,
            role: 'user',
            content: content || '',
            status: 'pending',
            attachments: Array.isArray(attachments) ? attachments.slice() : [],
            metadata: buildLocalReferencesMetadata(references),
            created_at: new Date().toISOString(),
            local_pending: true
        };
        ChatState.addMessage(message);
        ChatRenderer.renderAll();
        return id;
    }

    function buildLocalReferencesMetadata(references) {
        var refs = { messages: [], images: [] };
        (references || []).forEach(function (ref) {
            if (!ref || !ref.type) { return; }
            if (ref.type === 'image') {
                refs.images.push({ id: ref.id, name: ref.label || '', url: ref.url || '' });
            } else {
                refs.messages.push({ id: ref.id, preview: ref.label || '' });
            }
        });
        return refs.messages.length || refs.images.length ? { references: refs } : {};
    }

    function isStreamDiagnosticsEnabled() {
        try {
            return !!(window.localStorage && window.localStorage.getItem('chat.stream_diagnostics') === '1');
        } catch (e) {
            return false;
        }
    }

    function textDiag(text) {
        text = String(text || '');
        var out = { chars: text.length };
        try {
            if (window.localStorage && window.localStorage.getItem('chat.stream_diagnostics_text') === '1') {
                out.text = text.length > 2000 ? text.slice(0, 2000) + '...[truncated]' : text;
            }
        } catch (e) {}
        return out;
    }

    function logStreamDiagnostic(stage, info) {
        if (!isStreamDiagnosticsEnabled() || !window.console || !console.debug) {
            return;
        }
        streamDiagnosticsSeq += 1;
        try {
            console.debug('[chat-stream-diagnostics]', Object.assign({
                seq: streamDiagnosticsSeq,
                stage: stage,
                at: new Date().toISOString()
            }, info || {}));
        } catch (e) {}
    }

    function replacePendingLocalUserMessage(realMessage) {
        if (!realMessage) { return; }
        if (pendingLocalUserMessageId) {
            ChatState.updateMessage(pendingLocalUserMessageId, realMessage);
            pendingLocalUserMessageId = null;
            return;
        }
        var exists = (ChatState.state.messages || []).some(function (message) {
            return String(message.id) === String(realMessage.id);
        });
        if (!exists) {
            ChatState.addMessage(realMessage);
        }
    }

    function markLocalUserMessageFailed(localId) {
        var message = null;
        ChatState.updateMessage(localId, { status: 'failed', local_pending: false });
        (ChatState.state.messages || []).some(function (item) {
            if (String(item.id) === String(localId)) {
                message = item;
                return true;
            }
            return false;
        });
        if (message) {
            ChatRenderer.updateMessageElement(message);
        }
    }

    function readEventStream(body) {
        var reader = body.getReader();
        var decoder = new TextDecoder('utf-8');
        var buffer = '';

        function pump() {
            return reader.read().then(function (result) {
                if (result.done) {
                    if (buffer.trim()) {
                        parseSseBlock(buffer);
                    }
                    if (ChatState.state.currentRunId && ChatState.state.streamTerminalStatus === null && ChatState.state.currentConversation) {
                        ChatState.set({ streamController: null });
                        setStreaming(true);
                        ChatRenderer.setStatus('正在后台生成...');
                        startRecoveryPolling(ChatState.state.currentConversation.id);
                        return;
                    }
                    setStreaming(false);
                    if (ChatState.state.streamTerminalStatus === 'cancelled') {
                        ChatRenderer.setStatus('已停止生成');
                    } else if (ChatState.state.streamTerminalStatus === null) {
                        ChatRenderer.setStatus('生成完成');
                    }
                    return;
                }
                buffer += decoder.decode(result.value, { stream: true });
                var parts = buffer.split('\n\n');
                buffer = parts.pop() || '';
                parts.forEach(function (part) {
                    parseSseBlock(part);
                });
                return pump();
            }).catch(function (error) {
                if (error && error.name === 'AbortError') {
                    return;
                }
                throw error;
            });
        }

        return pump();
    }

    function parseSseBlock(block) {
        var eventName = 'message';
        var dataLines = [];
        block.split('\n').forEach(function (line) {
            if (line.indexOf('event:') === 0) {
                eventName = line.slice(6).trim();
            } else if (line.indexOf('data:') === 0) {
                dataLines.push(line.slice(5).trim());
            }
        });
        if (!dataLines.length) {
            return;
        }
        var data;
        try {
            data = JSON.parse(dataLines.join('\n'));
        } catch (e) {
            logStreamDiagnostic('sse_parse_error', {
                event: eventName,
                error: e && e.message,
                raw: textDiag(dataLines.join('\n'))
            });
            return;
        }
        logStreamDiagnostic('sse_in', {
            event: eventName,
            keys: Object.keys(data || {}),
            text: data && typeof data.text === 'string' ? textDiag(data.text) : null,
            reply: data && typeof data.reply === 'string' ? textDiag(data.reply) : null,
            reasoning: data && typeof data.reasoning === 'string' ? textDiag(data.reasoning) : null,
            assistant_message_id: data && data.assistant_message ? data.assistant_message.id : null
        });
        handleStreamEvent(eventName, data);
    }

    function handleStreamEvent(eventName, data) {
        if (eventName === 'message_start') {
            cancelStreamingAssistantRender();
            ChatState.upsertConversation(data.conversation);
            ChatState.set({ currentConversation: data.conversation, currentRunId: data.run_id || null });
            if (data.mode === 'regenerate') {
                var previousLastAssistant = null;
                for (var i = ChatState.state.messages.length - 1; i >= 0; i--) {
                    if (ChatState.state.messages[i].role === 'assistant') {
                        previousLastAssistant = ChatState.state.messages[i];
                        break;
                    }
                }
                if (previousLastAssistant) {
                    ChatState.removeMessage(previousLastAssistant.id);
                }
            } else if (data.mode === 'edit' && data.user_message) {
                var oldMessages = ChatState.state.messages.slice();
                var removedAssistantIds = {};
                oldMessages.forEach(function (message, index) {
                    if (message.role === 'user' && String(message.version_group_id || message.id) === String(data.user_message.version_group_id || data.user_message.id)) {
                        var next = oldMessages[index + 1];
                        if (next && next.role === 'assistant') {
                            removedAssistantIds[String(next.id)] = true;
                        }
                    }
                });
                var nextMessages = oldMessages.filter(function (message) {
                    if (String(message.id) === String(data.user_message.id)) {
                        return false;
                    }
                    if (message.role === 'user' && String(message.version_group_id || message.id) === String(data.user_message.version_group_id || data.user_message.id)) {
                        return false;
                    }
                    if (message.role === 'assistant' && removedAssistantIds[String(message.id)]) {
                        return false;
                    }
                    return true;
                });
                ChatState.setMessages(nextMessages);
                ChatState.addMessage(data.user_message);
            } else {
                replacePendingLocalUserMessage(data.user_message);
            }
            if (Array.isArray(data.tool_steps) && data.tool_steps.length) {
                data.assistant_message.tool_steps = data.tool_steps;
                data.assistant_message.metadata = data.assistant_message.metadata || {};
                data.assistant_message.metadata.tool_steps = data.tool_steps;
            }
            if (Array.isArray(data.agent_trace) && data.agent_trace.length) {
                data.assistant_message.agent_trace = data.agent_trace;
                data.assistant_message.metadata = data.assistant_message.metadata || {};
                data.assistant_message.metadata.agent_trace = data.agent_trace;
            }
            ChatState.addMessage(data.assistant_message);
            logStreamDiagnostic('message_start_state', {
                run_id: data.run_id || null,
                user_message_id: data.user_message && data.user_message.id,
                assistant_message_id: data.assistant_message && data.assistant_message.id,
                reasoning_status_only: !!data.reasoning_status_only,
                reasoning: !!data.reasoning,
                tool_steps: Array.isArray(data.tool_steps) ? data.tool_steps.length : 0,
                agent_trace: Array.isArray(data.agent_trace) ? data.agent_trace.length : 0
            });
            if (data.reasoning_status_only) {
                markAssistantReasoningStatus('thinking', true);
            }
            ChatRenderer.renderAll();
            return;
        }
        if (eventName === 'delta') {
            markAssistantReasoningStatus('done');
            appendAssistantDelta(data.text || '');
            return;
        }
        if (eventName === 'thinking') {
            appendAssistantThinking(data.text || '');
            return;
        }
        if (eventName === 'tool_steps') {
            updateAssistantToolSteps(data.steps || [], data.agent_trace || []);
            return;
        }
        if (eventName === 'agent_trace') {
            updateAssistantAgentTrace(data.agent_trace || []);
            return;
        }
        if (eventName === 'agent_trace_delta') {
            applyAssistantAgentTraceDelta(data || {});
            return;
        }
        if (eventName === 'agent_status') {
            if (data && data.phase === 'time_context') {
                return;
            }
            if (data && data.message) {
                ChatRenderer.setStatus(data.message);
            }
            return;
        }
        if (eventName === 'heartbeat') {
            if (data.reasoning_status_only) {
                markAssistantReasoningStatus('thinking', true);
            }
            return;
        }
        if (eventName === 'message_end') {
            cancelStreamingAssistantRender();
            if (data.assistant_message) {
                if (isAssistantReasoningStatusOnly(data.assistant_message)) {
                    data.assistant_message.reasoning_status_only = true;
                    data.assistant_message.reasoning_status = 'done';
                }
                ChatState.updateMessage(data.assistant_message.id, data.assistant_message);
                ChatRenderer.updateMessageElement(data.assistant_message);
                logStreamDiagnostic('message_end_state', {
                    assistant_message_id: data.assistant_message.id,
                    content_chars: String(data.assistant_message.content || '').length,
                    reasoning_chars: String(data.assistant_message.reasoning_content || '').length,
                    reasoning_status_only: !!data.assistant_message.reasoning_status_only,
                    reasoning_status: data.assistant_message.reasoning_status || ''
                });
            }
            if (data.conversation) {
                ChatState.upsertConversation(data.conversation);
                ChatState.set({ currentConversation: data.conversation });
                ChatRenderer.renderConversations();
                ChatRenderer.renderHeader();
            }
            ChatState.set({ streamTerminalStatus: 'done' });
            setStreaming(false);
            ChatRenderer.setStatus('生成完成');
            return;
        }
        if (eventName === 'conversation_title') {
            if (data.conversation) {
                ChatState.upsertConversation(data.conversation);
                if (ChatState.state.currentConversation && String(ChatState.state.currentConversation.id) === String(data.conversation.id)) {
                    ChatState.set({ currentConversation: data.conversation });
                }
                ChatRenderer.renderConversations();
                ChatRenderer.renderHeader();
            }
            return;
        }
        if (eventName === 'message_cancelled') {
            cancelStreamingAssistantRender();
            if (data.assistant_message) {
                if (isAssistantReasoningStatusOnly(data.assistant_message)) {
                    data.assistant_message.reasoning_status_only = true;
                    data.assistant_message.reasoning_status = 'cancelled';
                }
                ChatState.updateMessage(data.assistant_message.id, data.assistant_message);
                ChatRenderer.updateMessageElement(data.assistant_message);
                logStreamDiagnostic('message_cancelled_state', {
                    assistant_message_id: data.assistant_message.id,
                    content_chars: String(data.assistant_message.content || '').length,
                    reasoning_chars: String(data.assistant_message.reasoning_content || '').length,
                    reasoning_status_only: !!data.assistant_message.reasoning_status_only,
                    reasoning_status: data.assistant_message.reasoning_status || ''
                });
            }
            if (data.user_message) {
                ChatState.updateMessage(data.user_message.id, data.user_message);
                ChatRenderer.updateMessageElement(data.user_message);
            }
            if (data.conversation) {
                ChatState.upsertConversation(data.conversation);
                ChatState.set({ currentConversation: data.conversation });
                ChatRenderer.renderConversations();
                ChatRenderer.renderHeader();
            }
            ChatState.set({ streamTerminalStatus: 'cancelled' });
            setStreaming(false);
            ChatRenderer.setStatus('已停止生成');
            return;
        }
        if (eventName === 'error') {
            cancelStreamingAssistantRender();
            ChatState.set({ streamTerminalStatus: 'error' });
            setStreaming(false);
            ChatRenderer.setStatus(data.message || '生成失败');
        }
    }

    function appendAssistantDelta(delta) {
        if (!delta) {
            return;
        }
        var assistant = findStreamingAssistant();
        if (!assistant) {
            logStreamDiagnostic('append_delta_missing_assistant', {
                delta: textDiag(delta)
            });
            return;
        }
        assistant.content = (assistant.content || '') + delta;
        assistant.status = 'streaming';
        logStreamDiagnostic('append_delta_state', {
            assistant_message_id: assistant.id,
            delta: textDiag(delta),
            content_chars: String(assistant.content || '').length,
            reasoning_chars: String(assistant.reasoning_content || '').length,
            reasoning_status_only: !!assistant.reasoning_status_only,
            reasoning_status: assistant.reasoning_status || ''
        });
        scheduleStreamingAssistantRender(assistant);
    }

    function appendAssistantThinking(delta) {
        if (!delta) {
            return;
        }
        var assistant = findStreamingAssistant();
        if (!assistant) {
            logStreamDiagnostic('append_thinking_missing_assistant', {
                delta: textDiag(delta)
            });
            return;
        }
        if (assistant.reasoning_status_only) {
            assistant.reasoning_status = 'thinking';
            assistant.reasoning_content = (assistant.reasoning_content || '') + delta;
            assistant.status = 'streaming';
            logStreamDiagnostic('append_thinking_status_only', {
                assistant_message_id: assistant.id,
                delta: textDiag(delta),
                reasoning_status: assistant.reasoning_status || '',
                reasoning_chars: String(assistant.reasoning_content || '').length
            });
            scheduleStreamingAssistantRender(assistant);
            return;
        }
        assistant.reasoning_content = (assistant.reasoning_content || '') + delta;
        assistant.status = 'streaming';
        logStreamDiagnostic('append_thinking_state', {
            assistant_message_id: assistant.id,
            delta: textDiag(delta),
            reasoning_chars: String(assistant.reasoning_content || '').length,
            content_chars: String(assistant.content || '').length
        });
        scheduleStreamingAssistantRender(assistant);
    }

    function updateAssistantToolSteps(steps, agentTrace) {
        if (!Array.isArray(steps)) {
            return;
        }
        var assistant = findStreamingAssistant();
        if (!assistant) {
            return;
        }
        assistant.tool_steps = steps;
        assistant.metadata = assistant.metadata || {};
        assistant.metadata.tool_steps = steps;
        if (Array.isArray(agentTrace)) {
            var mergedTrace = mergeAgentTrace(assistant.agent_trace || assistant.metadata.agent_trace || [], agentTrace);
            assistant.agent_trace = mergedTrace;
            assistant.metadata.agent_trace = mergedTrace;
        }
        ChatRenderer.updateMessageElement(assistant, { skipActions: true, skipAttachments: !shouldRefreshStreamingAttachments(assistant) });
    }

    function updateAssistantAgentTrace(agentTrace) {
        if (!Array.isArray(agentTrace)) {
            return;
        }
        var assistant = findStreamingAssistant();
        if (!assistant) {
            return;
        }
        assistant.metadata = assistant.metadata || {};
        assistant.agent_trace = mergeAgentTrace(assistant.agent_trace || assistant.metadata.agent_trace || [], agentTrace);
        assistant.metadata.agent_trace = assistant.agent_trace;
        ChatRenderer.updateMessageElement(assistant, { skipActions: true, skipAttachments: !shouldRefreshStreamingAttachments(assistant) });
    }

    function applyAssistantAgentTraceDelta(data) {
        var assistant = findStreamingAssistant();
        if (!assistant) {
            return;
        }
        var metadata = assistant.metadata || {};
        var trace = Array.isArray(assistant.agent_trace) ? assistant.agent_trace.slice() : (Array.isArray(metadata.agent_trace) ? metadata.agent_trace.slice() : []);
        var kind = String(data && data.kind || '');
        if (kind === 'thought_delta' && !agentTraceHasTool(trace)) {
            assistant.reasoning_content = (assistant.reasoning_content || '') + String(data.text || '');
            assistant.status = 'streaming';
            scheduleStreamingAssistantRender(assistant);
            return;
        }
        if (kind === 'thought_delta' || kind === 'final_thought_delta') {
            var phase = kind === 'final_thought_delta' ? 'final' : String(data.phase || 'decision');
            var thoughtId = String(data.trace_id || (phase + '_thought'));
            var thoughtIndex = findAgentTraceIndex(trace, { type: 'thought', trace_id: thoughtId, phase: phase });
            if (thoughtIndex < 0) {
                trace.push({
                    type: 'thought',
                    trace_id: thoughtId,
                    phase: phase,
                    text: String(data.text || ''),
                    round: parseInt(data.round || 0, 10) || trace.length + 1
                });
            } else {
                trace[thoughtIndex].text = String(trace[thoughtIndex].text || '') + String(data.text || '');
            }
        } else if (kind === 'tool_started' || kind === 'tool_completed' || kind === 'tool_failed') {
            var incomingToolName = String(data.tool_name || '');
            if (!incomingToolName || incomingToolName === 'get_current_time' || incomingToolName === 'agent_loop') {
                return;
            }
            if (kind === 'tool_started' && String(assistant.reasoning_content || '').trim() && !agentTraceHasThought(trace)) {
                trace.push({
                    type: 'thought',
                    trace_id: 'decision_pending',
                    phase: 'decision',
                    text: String(assistant.reasoning_content || ''),
                    round: 1
                });
                assistant.reasoning_content = '';
            }
            var incomingItem = {
                type: 'tool',
                trace_id: String(data.trace_id || ''),
                tool_name: incomingToolName,
                title: String(data.title || incomingToolName),
                status: kind === 'tool_started' ? 'running' : (kind === 'tool_failed' ? 'failed' : 'completed'),
                label: data.label ? String(data.label) : '',
                detail: data.detail ? String(data.detail) : '',
                summary: data.summary ? String(data.summary) : '',
                arguments: data.arguments && typeof data.arguments === 'object' ? data.arguments : {},
                duration_ms: parseInt(data.duration_ms || 0, 10) || 0,
                tool_run_id: parseInt(data.tool_run_id || 0, 10) || 0,
                context_chars: parseInt(data.context_chars || 0, 10) || 0
            };
            var toolIndex = findAgentTraceIndex(trace, incomingItem);
            if (toolIndex < 0) {
                trace.push(incomingItem);
            } else {
                trace[toolIndex] = Object.assign({}, trace[toolIndex], incomingItem);
            }
        } else {
            return;
        }
        assistant.agent_trace = trace;
        assistant.metadata = metadata;
        assistant.metadata.agent_trace = trace;
        scheduleStreamingAssistantRender(assistant);
        return;

        if (!data || data.phase !== 'tool_call') {
            return;
        }
        var toolName = String(data.tool_name || '');
        if (!toolName || toolName === 'get_current_time' || toolName === 'agent_loop') {
            return;
        }
        var assistant = findStreamingAssistant();
        if (!assistant) {
            return;
        }
        var metadata = assistant.metadata || {};
        var trace = Array.isArray(assistant.agent_trace) ? assistant.agent_trace.slice() : (Array.isArray(metadata.agent_trace) ? metadata.agent_trace.slice() : []);
        trace.push({
            type: 'tool',
            tool_name: toolName,
            title: String(data.title || toolName),
            status: 'running',
            label: '正在调用',
            detail: '',
            summary: '',
            duration_ms: 0
        });
        assistant.agent_trace = trace;
        assistant.metadata = metadata;
        assistant.metadata.agent_trace = trace;
        ChatRenderer.updateMessageElement(assistant, { skipActions: true, skipAttachments: !shouldRefreshStreamingAttachments(assistant) });
    }

    function agentTraceHasTool(trace) {
        return Array.isArray(trace) && trace.some(function (item) {
            return item && String(item.type || '') === 'tool';
        });
    }

    function agentTraceHasThought(trace) {
        return Array.isArray(trace) && trace.some(function (item) {
            return item && String(item.type || '') === 'thought' && String(item.text || '').trim();
        });
    }

    function mergeAgentTrace(current, incoming) {
        var result = Array.isArray(current) ? current.slice() : [];
        if (!Array.isArray(incoming)) {
            return result;
        }
        incoming.forEach(function (item) {
            if (!item || typeof item !== 'object') {
                return;
            }
            var index = findAgentTraceIndex(result, item);
            if (index < 0) {
                result.push(item);
            } else {
                result[index] = Object.assign({}, result[index], item);
            }
        });
        return result;
    }

    function findAgentTraceIndex(trace, item) {
        var type = String(item.type || '');
        var traceId = String(item.trace_id || '');
        if (traceId) {
            for (var i = 0; i < trace.length; i++) {
                if (String((trace[i] && trace[i].trace_id) || '') === traceId) {
                    return i;
                }
            }
        }
        if (type === 'tool') {
            var runId = parseInt(item.tool_run_id || 0, 10) || 0;
            if (runId > 0) {
                for (var j = 0; j < trace.length; j++) {
                    if (String((trace[j] && trace[j].type) || '') === 'tool' && (parseInt(trace[j].tool_run_id || 0, 10) || 0) === runId) {
                        return j;
                    }
                }
            }
        }
        if (type === 'thought') {
            var phase = String(item.phase || '');
            for (var k = trace.length - 1; k >= 0; k--) {
                if (String((trace[k] && trace[k].type) || '') === 'thought' && String(trace[k].phase || '') === phase) {
                    return k;
                }
            }
        }
        return -1;
    }

    function markAssistantReasoningStatus(status, force) {
        var assistant = findStreamingAssistant();
        if (!assistant) {
            return;
        }
        if (!force && !isReasoningStatusOnlyActive() && !assistant.reasoning_status_only) {
            return;
        }
        assistant.reasoning_status_only = true;
        assistant.reasoning_status = status || 'thinking';
        assistant.reasoning_content = '';
        if (assistant.status !== 'cancelled') {
            assistant.status = 'streaming';
        }
        logStreamDiagnostic('mark_reasoning_status', {
            assistant_message_id: assistant.id,
            status: assistant.reasoning_status,
            force: !!force,
            reasoning_status_only: !!assistant.reasoning_status_only,
            reasoning_chars: String(assistant.reasoning_content || '').length
        });
        scheduleStreamingAssistantRender(assistant);
    }

    function isReasoningStatusOnlyActive() {
        var current = modelOptions.find(function (m) { return parseInt(m.id, 10) === selectedProviderId; });
        return !!(reasoningEnabled && current && current.reasoning_status_only);
    }

    function isAssistantReasoningStatusOnly(message) {
        if (!message) {
            return false;
        }
        if (message.reasoning_status_only) {
            return true;
        }
        var metadata = message.metadata || {};
        if (metadata.reasoning_status_only) {
            return true;
        }
        return !!(metadata.request && metadata.request.reasoning_status_only);
    }

    function scheduleStreamingAssistantRender(assistant) {
        pendingStreamAssistant = assistant;
        if (streamRenderTimer !== null) {
            return;
        }
        var delay = Math.max(0, STREAM_RENDER_INTERVAL_MS - (Date.now() - lastStreamRenderAt));
        streamRenderTimer = window.setTimeout(flushStreamingAssistantRender, delay);
    }

    function flushStreamingAssistantRender() {
        if (streamRenderTimer !== null) {
            window.clearTimeout(streamRenderTimer);
            streamRenderTimer = null;
        }
        var assistant = pendingStreamAssistant;
        pendingStreamAssistant = null;
        lastStreamRenderAt = Date.now();
        if (assistant) {
            ChatRenderer.updateMessageElement(assistant, {
                streamingSplit: true,
                skipActions: true,
                skipAttachments: !shouldRefreshStreamingAttachments(assistant)
            });
        }
    }

    function shouldRefreshStreamingAttachments(message) {
        if (!message || message.role !== 'assistant') {
            return false;
        }
        var attachments = Array.isArray(message.attachments) ? message.attachments : [];
        if (attachments.some(function (att) { return att && att.kind === 'image'; })) {
            return true;
        }
        var metadata = message.metadata || {};
        var trace = Array.isArray(message.agent_trace) ? message.agent_trace : (Array.isArray(metadata.agent_trace) ? metadata.agent_trace : []);
        return trace.some(function (item) {
            if (!item || String(item.type || '') !== 'tool') {
                return false;
            }
            var name = String(item.tool_name || '');
            var status = String(item.status || '');
            return (name === 'generate_image' || name === 'edit_image') && status !== 'failed';
        });
    }

    function cancelStreamingAssistantRender() {
        if (streamRenderTimer !== null) {
            window.clearTimeout(streamRenderTimer);
            streamRenderTimer = null;
        }
        pendingStreamAssistant = null;
    }

    function findStreamingAssistant() {
        var messages = ChatState.state.messages;
        for (var i = messages.length - 1; i >= 0; i--) {
            if (messages[i].role === 'assistant') {
                return messages[i];
            }
        }
        return null;
    }

    function setStreaming(streaming) {
        ChatState.set({
            streaming: streaming,
            stopping: streaming ? ChatState.state.stopping : false,
            streamController: streaming ? ChatState.state.streamController : null,
            currentRunId: streaming ? ChatState.state.currentRunId : null
        });
        sendBtn.disabled = ChatState.state.stopping;
        sendBtn.setAttribute('aria-label', streaming ? '停止生成' : '发送');
        // 图标由 CSS 根据 body.is-streaming 切换；不再覆盖 sendBtn 内容
        input.disabled = streaming;
        document.body.classList.toggle('is-streaming', streaming);
        if (!streaming) {
            // 流结束（成功 / 取消 / 出错）时一并清掉画图占位
            document.body.classList.remove('is-image-streaming');
            var assistant = findStreamingAssistant();
            if (assistant) {
                ChatRenderer.updateMessageElement(assistant);
            }
        }
    }

    function autoResizeInput() {
        input.style.height = 'auto';
        input.style.height = Math.min(input.scrollHeight, 180) + 'px';
    }

    function autoResizeTextarea(node, maxHeight) {
        if (!node) {
            return;
        }
        node.style.height = 'auto';
        node.style.height = Math.min(node.scrollHeight, maxHeight || 180) + 'px';
    }

    function copyText(text) {
        if (!navigator.clipboard) {
            return;
        }
        navigator.clipboard.writeText(text).then(function () {
            ChatRenderer.setStatus('已复制');
        });
    }

    function escapeHtml(value) {
        return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
            return {
                '&': '&amp;',
                '<': '&lt;',
                '>': '&gt;',
                '"': '&quot;',
                "'": '&#039;'
            }[char];
        });
    }

    document.addEventListener('DOMContentLoaded', init);
    window.ChatApp_loadMoreHistory = loadMoreHistory;
    window.ChatApp_loadMoreNewerHistory = loadMoreNewerHistory;
})();
