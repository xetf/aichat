(function () {
    'use strict';

    var JSON_HEADERS = { 'Content-Type': 'application/json' };
    var csrfToken = '';

    function setCsrfToken(token) {
        csrfToken = token || '';
        if (csrfToken) {
            try {
                window.sessionStorage && window.sessionStorage.setItem('_mksx_csrf', csrfToken);
            } catch (e) {}
        }
    }

    function getCsrfToken() {
        if (csrfToken) {
            return csrfToken;
        }
        try {
            csrfToken = window.sessionStorage ? (window.sessionStorage.getItem('_mksx_csrf') || '') : '';
        } catch (e) {
            csrfToken = '';
        }
        return csrfToken;
    }

    function prepareOptions(options) {
        options = Object.assign({}, options || {});
        var method = String(options.method || 'GET').toUpperCase();
        if (['GET', 'HEAD', 'OPTIONS'].indexOf(method) === -1) {
            var headers = Object.assign({}, options.headers || {});
            var token = getCsrfToken();
            if (token) {
                headers['X-CSRF-Token'] = token;
            }
            options.headers = headers;
        }
        return options;
    }

    function request(url, options) {
        return fetch(url, Object.assign({ credentials: 'include' }, prepareOptions(options))).then(function (response) {
            return response.text().then(function (text) {
                var json = null;
                try {
                    json = text ? JSON.parse(text) : null;
                } catch (e) {
                    json = null;
                }
                if (!response.ok || (json && json.success === false)) {
                    var message = json && json.message ? json.message : '请求失败';
                    var error = new Error(message);
                    error.status = response.status;
                    error.payload = json;
                    throw error;
                }
                return json;
            });
        });
    }

    function getMe() {
        return request('/api/auth/me.php', { method: 'GET' }).then(function (json) {
            var data = json && json.data ? json.data : {};
            if (data.csrf_token) {
                setCsrfToken(data.csrf_token);
            }
            return data.user || null;
        });
    }

    function getProviderCapabilities() {
        return request('/chat/api/provider_capabilities.php', { method: 'GET' }).then(function (json) {
            return json && json.data ? json.data.capabilities : null;
        });
    }

    function listConversations() {
        return request('/chat/api/conversations.php', { method: 'GET' }).then(function (json) {
            return json.data.conversations || [];
        });
    }

    function listArchivedConversations() {
        return request('/chat/api/conversations.php?archived=1', { method: 'GET' }).then(function (json) {
            return json.data.conversations || [];
        });
    }

    function createConversation() {
        return request('/chat/api/conversations.php', {
            method: 'POST',
            headers: JSON_HEADERS,
            body: JSON.stringify({ title: '新对话' })
        }).then(function (json) {
            return json.data.conversation;
        });
    }

    function getConversation(id, limit, beforeId, options) {
        options = options || {};
        var params = 'id=' + encodeURIComponent(id);
        if (limit) { params += '&limit=' + encodeURIComponent(limit); }
        if (beforeId) { params += '&before_id=' + encodeURIComponent(beforeId); }
        if (options.afterId) { params += '&after_id=' + encodeURIComponent(options.afterId); }
        if (options.anchorMessageId) { params += '&anchor_message_id=' + encodeURIComponent(options.anchorMessageId); }
        if (typeof options.before !== 'undefined') { params += '&before=' + encodeURIComponent(options.before); }
        if (typeof options.after !== 'undefined') { params += '&after=' + encodeURIComponent(options.after); }
        return request('/chat/api/conversation.php?' + params, { method: 'GET' }).then(function (json) {
            return json.data;
        });
    }

    function searchMessages(query, page, limit, includeArchived) {
        var params = 'q=' + encodeURIComponent(query || '');
        params += '&page=' + encodeURIComponent(page || 1);
        params += '&limit=' + encodeURIComponent(limit || 20);
        params += '&include_archived=' + (includeArchived === false ? '0' : '1');
        return request('/chat/api/search.php?' + params, { method: 'GET' }).then(function (json) {
            return json && json.data ? json.data : { results: [], pagination: { has_more: false } };
        });
    }

    function updateConversation(id, data) {
        return request('/chat/api/conversation.php?id=' + encodeURIComponent(id), {
            method: 'PATCH',
            headers: JSON_HEADERS,
            body: JSON.stringify(data || {})
        }).then(function (json) {
            return json.data.conversation;
        });
    }

    function deleteConversation(id) {
        return request('/chat/api/conversation.php?id=' + encodeURIComponent(id), { method: 'DELETE' }).then(function (json) {
            return json.data;
        });
    }

    function listArchiveCategories() {
        return request('/chat/api/archive_categories.php', { method: 'GET' }).then(function (json) {
            var data = (json && json.data) || {};
            return data.categories || [];
        });
    }

    function createArchiveCategory(name) {
        return request('/chat/api/archive_categories.php', {
            method: 'POST',
            headers: JSON_HEADERS,
            body: JSON.stringify({ name: name })
        }).then(function (json) {
            return json.data.category;
        });
    }

    function updateArchiveCategory(id, name) {
        return request('/chat/api/archive_categories.php?id=' + encodeURIComponent(id), {
            method: 'PATCH',
            headers: JSON_HEADERS,
            body: JSON.stringify({ name: name })
        }).then(function (json) {
            return json.data.category;
        });
    }

    function deleteArchiveCategory(id) {
        return request('/chat/api/archive_categories.php?id=' + encodeURIComponent(id), { method: 'DELETE' }).then(function (json) {
            return json.data;
        });
    }

    function deleteMessage(id, withAssistant) {
        var url = '/chat/api/message.php?id=' + encodeURIComponent(id);
        if (withAssistant) {
            url += '&with_assistant=1';
        }
        return request(url, { method: 'DELETE' }).then(function (json) {
            return json.data;
        });
    }

    function switchMessageVersion(id, direction, versionIndex) {
        return request('/chat/api/message.php?id=' + encodeURIComponent(id), {
            method: 'POST',
            headers: JSON_HEADERS,
            body: JSON.stringify({
                action: 'switch_version',
                direction: direction || 'next',
                version_index: versionIndex || 0
            })
        }).then(function (json) {
            return json.data;
        });
    }

    function stopGeneration(runId) {
        return request('/chat/api/stop.php', {
            method: 'POST',
            headers: JSON_HEADERS,
            body: JSON.stringify({ run_id: runId })
        }).then(function (json) {
            return json.data;
        });
    }

    function generateImage(payload) {
        return request('/chat/api/generate_image.php', {
            method: 'POST',
            headers: JSON_HEADERS,
            body: JSON.stringify(payload || {})
        }).then(function (json) {
            return json.data;
        });
    }

    function listMemories(page, limit, filters) {
        filters = filters || {};
        var params = [];
        if (page && page > 1) { params.push('page=' + encodeURIComponent(page)); }
        if (limit) { params.push('limit=' + encodeURIComponent(limit)); }
        if (filters.source && filters.source !== 'all') { params.push('source=' + encodeURIComponent(filters.source)); }
        if (filters.status && filters.status !== 'all') { params.push('status=' + encodeURIComponent(filters.status)); }
        if (filters.query) { params.push('query=' + encodeURIComponent(filters.query)); }
        var url = '/chat/api/memories.php' + (params.length ? '?' + params.join('&') : '');
        return request(url, { method: 'GET' }).then(function (json) {
            var data = (json && json.data) || {};
            return {
                memories: data.memories || [],
                total: data.total || 0,
                enabled_count: data.enabled_count || 0,
                manual_count: data.manual_count || 0,
                auto_count: data.auto_count || 0,
                pending_count: data.pending_count || 0,
                archived_count: data.archived_count || 0,
                suggestions_pending_count: data.suggestions_pending_count || 0,
                page: data.page || 1,
                per_page: data.per_page || 50,
                has_more: !!data.has_more,
                embedding: data.embedding || { enabled: false, model: '', pending_count: 0 }
            };
        });
    }

    function createMemory(content) {
        return request('/chat/api/memories.php', {
            method: 'POST',
            headers: JSON_HEADERS,
            body: JSON.stringify({ content: content })
        }).then(function (json) {
            return json.data.memory;
        });
    }

    function updateMemory(id, data) {
        return request('/chat/api/memories.php?id=' + encodeURIComponent(id), {
            method: 'PATCH',
            headers: JSON_HEADERS,
            body: JSON.stringify(data || {})
        }).then(function (json) {
            return json.data.memory;
        });
    }

    function deleteMemory(id) {
        return request('/chat/api/memories.php?id=' + encodeURIComponent(id), { method: 'DELETE' }).then(function (json) {
            return json.data;
        });
    }

    function listGlobalPrompts() {
        return request('/chat/api/global_prompts.php', { method: 'GET' }).then(function (json) {
            var data = (json && json.data) || {};
            return {
                prompts: data.prompts || [],
                total: data.total || 0,
                enabled_count: data.enabled_count || 0
            };
        });
    }

    function createGlobalPrompt(data) {
        return request('/chat/api/global_prompts.php', {
            method: 'POST',
            headers: JSON_HEADERS,
            body: JSON.stringify(data || {})
        }).then(function (json) {
            return json.data.prompt;
        });
    }

    function updateGlobalPrompt(id, data) {
        return request('/chat/api/global_prompts.php?id=' + encodeURIComponent(id), {
            method: 'PATCH',
            headers: JSON_HEADERS,
            body: JSON.stringify(data || {})
        }).then(function (json) {
            return json.data.prompt;
        });
    }

    function deleteGlobalPrompt(id) {
        return request('/chat/api/global_prompts.php?id=' + encodeURIComponent(id), { method: 'DELETE' }).then(function (json) {
            return json.data;
        });
    }

    /**
     * 导入：上传文件 或 直接传纯文本到记忆提炼
     * @param {Object} payload  { file?: File, text?: string, source_label?: string, max_items?: number }
     * @returns {Promise<{ created, skipped, items, extracted, truncated, provider }>}
     */
    function importMemories(payload) {
        payload = payload || {};
        var url = '/chat/api/memories/import.php';
        if (payload.file instanceof File || payload.file instanceof Blob) {
            var form = new FormData();
            form.append('file', payload.file, payload.file.name || 'imported.md');
            if (payload.source_label) form.append('source_label', payload.source_label);
            if (payload.max_items) form.append('max_items', String(payload.max_items));
            return request(url, { method: 'POST', body: form }).then(function (json) {
                return json && json.data ? json.data : null;
            });
        }
        var body = {
            text: payload.text || '',
            source_label: payload.source_label || '',
            max_items: payload.max_items || 50
        };
        return request(url, {
            method: 'POST',
            headers: JSON_HEADERS,
            body: JSON.stringify(body)
        }).then(function (json) {
            return json && json.data ? json.data : null;
        });
    }

    function recomputeMemoryEmbeddings(batchSize, ids) {
        var body = { batch_size: batchSize || 50 };
        if (Array.isArray(ids) && ids.length) {
            body.ids = ids;
        }
        return request('/chat/api/memories/recompute_embeddings.php', {
            method: 'POST',
            headers: JSON_HEADERS,
            body: JSON.stringify(body)
        }).then(function (json) {
            return json && json.data ? json.data : null;
        });
    }

    function extractMemoriesFromConversation(conversationId, maxItems) {
        return request('/chat/api/memories/extract_conversation.php', {
            method: 'POST',
            headers: JSON_HEADERS,
            body: JSON.stringify({
                conversation_id: conversationId,
                max_items: maxItems || 30
            })
        }).then(function (json) {
            return json && json.data ? json.data : null;
        });
    }

    function getExportUrl(id) {
        return '/chat/api/export.php?id=' + encodeURIComponent(id);
    }

    window.ChatAPI = {
        getMe: getMe,
        getProviderCapabilities: getProviderCapabilities,
        listConversations: listConversations,
        listArchivedConversations: listArchivedConversations,
        createConversation: createConversation,
        getConversation: getConversation,
        searchMessages: searchMessages,
        updateConversation: updateConversation,
        deleteConversation: deleteConversation,
        listArchiveCategories: listArchiveCategories,
        createArchiveCategory: createArchiveCategory,
        updateArchiveCategory: updateArchiveCategory,
        deleteArchiveCategory: deleteArchiveCategory,
        deleteMessage: deleteMessage,
        switchMessageVersion: switchMessageVersion,
        stopGeneration: stopGeneration,
        generateImage: generateImage,
        listMemories: listMemories,
        createMemory: createMemory,
        updateMemory: updateMemory,
        deleteMemory: deleteMemory,
        listGlobalPrompts: listGlobalPrompts,
        createGlobalPrompt: createGlobalPrompt,
        updateGlobalPrompt: updateGlobalPrompt,
        deleteGlobalPrompt: deleteGlobalPrompt,
        importMemories: importMemories,
        extractMemoriesFromConversation: extractMemoriesFromConversation,
        recomputeMemoryEmbeddings: recomputeMemoryEmbeddings,
        getExportUrl: getExportUrl,
        getCsrfToken: getCsrfToken,
        setCsrfToken: setCsrfToken
    };
})();
