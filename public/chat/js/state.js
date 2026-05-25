(function () {
    'use strict';

    var state = {
        user: null,
        conversations: [],
        archiveConversations: [],
        archiveCategories: [],
        archiveView: false,
        archiveCategoryId: 0,
        currentConversation: null,
        messages: [],
        streaming: false,
        stopping: false,
        streamController: null,
        currentRunId: null,
        streamTerminalStatus: null,
        references: [],
        editingMessage: null,
        historyLoading: false,
        hasMoreHistory: false,
        hasMoreNewer: false,
        newestLoadedMessageId: null,
        oldestLoadedMessageId: null,
        anchorMessageId: null,
        search: {
            query: '',
            results: [],
            page: 1,
            hasMore: false,
            loading: false,
            active: false,
            error: ''
        }
    };

    function set(partial) {
        Object.keys(partial || {}).forEach(function (key) {
            state[key] = partial[key];
        });
    }

    function upsertConversation(conversation) {
        if (!conversation) {
            return;
        }
        var found = false;
        state.conversations = state.conversations.map(function (item) {
            if (String(item.id) === String(conversation.id)) {
                found = true;
                return conversation;
            }
            return item;
        });
        if (!found) {
            state.conversations.unshift(conversation);
        }
    }

    function removeConversation(id) {
        state.conversations = state.conversations.filter(function (item) {
            return String(item.id) !== String(id);
        });
        state.archiveConversations = state.archiveConversations.filter(function (item) {
            return String(item.id) !== String(id);
        });
        if (state.currentConversation && String(state.currentConversation.id) === String(id)) {
            state.currentConversation = null;
            state.messages = [];
        }
    }

    function addMessage(message) {
        state.messages.push(message);
    }

    function updateMessage(id, patch) {
        state.messages = state.messages.map(function (message) {
            if (String(message.id) === String(id)) {
                return Object.assign({}, message, patch || {});
            }
            return message;
        });
    }

    function removeMessage(id) {
        state.messages = state.messages.filter(function (message) {
            return String(message.id) !== String(id);
        });
    }

    function setMessages(messages) {
        state.messages = Array.isArray(messages) ? messages : [];
        state.hasMoreHistory = false;
        state.hasMoreNewer = false;
        state.oldestLoadedMessageId = null;
        state.newestLoadedMessageId = null;
        state.anchorMessageId = null;
    }

    function prependMessages(olderMessages) {
        if (!Array.isArray(olderMessages) || olderMessages.length === 0) {
            return;
        }
        state.messages = olderMessages.concat(state.messages);
        if (olderMessages.length > 0) {
            state.oldestLoadedMessageId = olderMessages[0].id;
        }
    }

    function appendMessages(newerMessages) {
        if (!Array.isArray(newerMessages) || newerMessages.length === 0) {
            return;
        }
        state.messages = state.messages.concat(newerMessages);
        state.newestLoadedMessageId = newerMessages[newerMessages.length - 1].id;
    }

    function setHistoryState(hasMore, oldestId, hasMoreAfter, newestId, anchorId) {
        state.hasMoreHistory = !!hasMore;
        if (typeof hasMoreAfter !== 'undefined') {
            state.hasMoreNewer = !!hasMoreAfter;
        }
        state.oldestLoadedMessageId = oldestId || state.oldestLoadedMessageId;
        state.newestLoadedMessageId = newestId || state.newestLoadedMessageId;
        if (typeof anchorId !== 'undefined') {
            state.anchorMessageId = anchorId || null;
        }
    }

    function setSearch(partial) {
        state.search = Object.assign({}, state.search, partial || {});
    }

    function upsertArchiveConversation(conversation) {
        if (!conversation) {
            return;
        }
        var found = false;
        state.archiveConversations = state.archiveConversations.map(function (item) {
            if (String(item.id) === String(conversation.id)) {
                found = true;
                return conversation;
            }
            return item;
        });
        if (!found) {
            state.archiveConversations.unshift(conversation);
        }
    }

    window.ChatState = {
        state: state,
        set: set,
        upsertConversation: upsertConversation,
        upsertArchiveConversation: upsertArchiveConversation,
        removeConversation: removeConversation,
        addMessage: addMessage,
        updateMessage: updateMessage,
        removeMessage: removeMessage,
        setMessages: setMessages,
        prependMessages: prependMessages,
        appendMessages: appendMessages,
        setHistoryState: setHistoryState,
        setSearch: setSearch
    };
})();
