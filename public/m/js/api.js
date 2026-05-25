/**
 * 移动端 API 客户端
 * 复用桌面端 /api/ 后端接口，简化封装
 */
(function () {
    'use strict';

    var BASE = '/api';
    var TIMEOUT = 300000;  // 5 分钟，与桌面端保持一致；超详细规划可能耗时 60-120s

    function request(url, options) {
        options = options || {};
        var opts = Object.assign({ credentials: 'include' }, options);
        if (!opts.headers) opts.headers = {};
        // signal 透传给 fetch，调用方 abort 后立刻断开连接

        return Promise.race([
            fetch(url, opts).then(function (res) {
                return res.json().then(function (json) {
                    if (!res.ok) {
                        var err = new Error((json && json.message) || ('HTTP ' + res.status));
                        err.code = (json && json.error && json.error.code) || null;
                        err.detail = (json && json.error && json.error.detail) || null;
                        err.status = res.status;
                        throw err;
                    }
                    if (json.success === false) {
                        var e = new Error(json.message || '请求失败');
                        e.code = (json.error && json.error.code) || null;
                        throw e;
                    }
                    return json.data !== undefined && json.data !== null ? json.data : json;
                });
            }).catch(function (err) {
                // 用户主动取消的请求归一成 ABORTED 错误
                if (err && (err.name === 'AbortError' || err.code === 20)) {
                    var aborted = new Error('请求已取消');
                    aborted.code = 'ABORTED';
                    throw aborted;
                }
                throw err;
            }),
            new Promise(function (_, reject) {
                setTimeout(function () { reject(new Error('请求超时')); }, TIMEOUT);
            })
        ]);
    }

    function get(path) {
        return request(BASE + path);
    }

    function post(path, body, signal) {
        var opts = {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body)
        };
        if (signal) opts.signal = signal;
        return request(BASE + path, opts);
    }

    function del(path, body) {
        var opts = { method: 'DELETE' };
        if (body) {
            opts.headers = { 'Content-Type': 'application/json' };
            opts.body = JSON.stringify(body);
        }
        return request(BASE + path, opts);
    }

    function streamRequest(url, options, handlers) {
        options = options || {};
        handlers = handlers || {};
        var opts = Object.assign({ credentials: 'include' }, options);
        opts.headers = Object.assign({}, opts.headers || {}, { Accept: 'text/event-stream' });
        // signal 透传：调用方 abort 后立刻断流
        if (options.signal) opts.signal = options.signal;

        return Promise.race([
            fetch(url, opts).then(function (res) {
                var contentType = res.headers.get('content-type') || '';
                if (!res.ok || contentType.indexOf('text/event-stream') === -1 || !res.body) {
                    return res.text().then(function (text) {
                        var json = null;
                        try { json = JSON.parse(text); } catch (e) {}
                        if (!res.ok || (json && json.success === false)) {
                            var err = new Error((json && json.message) || text || ('HTTP ' + res.status));
                            err.code = json && json.error && json.error.code;
                            err.status = res.status;
                            throw err;
                        }
                        var data = json && json.data !== undefined ? json.data : json;
                        if (handlers.onDone) handlers.onDone(data);
                        return data;
                    });
                }

                return readStream(res.body, handlers);
            }).catch(function (err) {
                if (err && (err.name === 'AbortError' || err.code === 20)) {
                    var aborted = new Error('请求已取消');
                    aborted.code = 'ABORTED';
                    throw aborted;
                }
                throw err;
            }),
            new Promise(function (_, reject) {
                setTimeout(function () { reject(new Error('请求超时')); }, TIMEOUT);
            })
        ]);
    }

    function readStream(body, handlers) {
        var reader = body.getReader();
        var decoder = new TextDecoder('utf-8');
        var buffer = '';
        var donePayload = null;
        var chunkDelta = '';
        var chunkThinking = '';

        function flushDelta() {
            if (!chunkDelta) return;
            var text = chunkDelta;
            chunkDelta = '';
            if (handlers.onDelta) handlers.onDelta(text);
        }
        function flushThinking() {
            if (!chunkThinking) return;
            var text = chunkThinking;
            chunkThinking = '';
            if (handlers.onThinking) handlers.onThinking(text);
        }

        function handleBlock(block) {
            var eventName = 'message';
            var dataLines = [];
            block.split('\n').forEach(function (line) {
                if (line.indexOf('event:') === 0) eventName = line.slice(6).trim();
                else if (line.indexOf('data:') === 0) dataLines.push(line.slice(5).trim());
            });
            if (!dataLines.length) return;
            var payload;
            try { payload = JSON.parse(dataLines.join('\n')); } catch (e) { payload = { text: dataLines.join('\n') }; }
            if (eventName === 'delta') {
                flushThinking();
                if (payload.text) chunkDelta += payload.text;
            } else if (eventName === 'thinking') {
                if (payload.text) chunkThinking += payload.text;
            } else if (eventName === 'done') {
                flushThinking();
                flushDelta();
                donePayload = payload;
                if (handlers.onDone) handlers.onDone(payload);
            } else if (eventName === 'error') {
                var err = new Error(payload.message || '流式输出失败');
                err.code = payload.code || 'STREAM_ERROR';
                throw err;
            } else if (handlers.onEvent) {
                handlers.onEvent(eventName, payload);
            }
        }

        function pump() {
            return reader.read().then(function (result) {
                if (result.done) {
                    if (buffer.trim()) handleBlock(buffer);
                    flushThinking();
                    flushDelta();
                    return donePayload || {};
                }
                buffer += decoder.decode(result.value, { stream: true }).replace(/\r\n/g, '\n');
                var index;
                while ((index = buffer.indexOf('\n\n')) !== -1) {
                    handleBlock(buffer.slice(0, index));
                    buffer = buffer.slice(index + 2);
                }
                flushThinking();
                flushDelta();
                return pump();
            });
        }

        return pump();
    }

    window.MApi = {
        // Auth
        getMe: function () { return get('/auth/me.php'); },
        login: function (username, password) {
            return post('/auth/login.php', { username: username, password: password });
        },
        logout: function () { return post('/auth/logout.php', {}); },

        // Explore / Concepts
        explore: function (concept, chain, reason, opts) {
            var url = '/explore.php?concept=' + encodeURIComponent(concept);
            if (chain && chain.length > 0) url += '&chain=' + encodeURIComponent(chain.join(','));
            if (reason) url += '&reason=' + encodeURIComponent(reason);
            if (opts && opts.fresh) url += '&fresh=1';
            return get(url);
        },
        search: function (q, limit) {
            return get('/search.php?q=' + encodeURIComponent(q) + '&limit=' + (limit || 20));
        },

        // Deep parse
        deepParse: function (concept, chain) {
            var url = '/deep_parse.php?concept=' + encodeURIComponent(concept);
            if (chain && chain.length > 0) url += '&chain=' + encodeURIComponent(chain.join(','));
            return get(url);
        },
        deepParseStream: function (concept, chain, handlers) {
            var url = BASE + '/deep_parse.php?concept=' + encodeURIComponent(concept) + '&stream=1';
            if (chain && chain.length > 0) url += '&chain=' + encodeURIComponent(chain.join(','));
            return streamRequest(url, {}, handlers || {});
        },
        getLearningConcept: function (pathId, itemId) {
            return get('/learning-concept.php?path_id=' + encodeURIComponent(pathId) + '&item_id=' + encodeURIComponent(itemId));
        },
        deepParseLearningConcept: function (pathId, itemId) {
            return post('/learning-concept.php', { action: 'deep_parse', path_id: pathId, item_id: itemId });
        },
        deepParseLearningConceptStream: function (pathId, itemId, handlers) {
            return streamRequest(BASE + '/learning-concept.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'deep_parse', path_id: pathId, item_id: itemId, stream: true })
            }, handlers || {});
        },

        // QnA
        sendQNA: function (concept, question, history, chain) {
            return post('/qna.php', {
                concept: concept,
                question: question,
                history: history || [],
                chain: chain || []
            });
        },
        /**
         * 流式版 QNA：通过 SSE 逐 token 输出深度解析追问回复。
         * handlers: { onDelta(text), onDone(payload), onEvent?(name, payload) }
         * @param {string[]} [chain] 前序节点链路（不含末端自身）。后端据此计算 chain_signature
         */
        sendQNAStream: function (concept, question, history, handlers, chain, options) {
            var reasoning = !!(options && options.reasoning);
            return streamRequest(BASE + '/qna.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    concept: concept,
                    question: question,
                    history: history || [],
                    chain: chain || [],
                    stream: true,
                    reasoning: reasoning ? 1 : 0
                })
            }, handlers || {});
        },
        sendLearningConceptQNA: function (pathId, itemId, question, history) {
            return post('/learning-concept.php', { action: 'qna', path_id: pathId, item_id: itemId, question: question, history: history || [] });
        },
        /**
         * 流式版学习路径概念追问：通过 SSE 逐 token 输出。
         */
        sendLearningConceptQNAStream: function (pathId, itemId, question, history, handlers, options) {
            var reasoning = !!(options && options.reasoning);
            return streamRequest(BASE + '/learning-concept.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'qna',
                    path_id: pathId,
                    item_id: itemId,
                    question: question,
                    history: history || [],
                    stream: true,
                    reasoning: reasoning ? 1 : 0
                })
            }, handlers || {});
        },

        // QnA 历史（当前用户 + 当前链路下的全部追问记录，按时间升序）
        getQNAHistory: function (concept, chain) {
            var url = '/qna-history.php?concept=' + encodeURIComponent(concept);
            if (chain && chain.length > 0) {
                url += '&chain=' + encodeURIComponent(chain.join(','));
            }
            return get(url);
        },
        getLearningConceptQNAHistory: function (pathId, itemId) {
            return get('/learning-concept.php?action=qna-history&path_id=' + encodeURIComponent(pathId) + '&item_id=' + encodeURIComponent(itemId));
        },

        // Favorites
        getFavorites: function () { return get('/favorites.php'); },
        addFavorite: function (keyword, opts) {
            var body = { keyword: keyword };
            if (opts && opts.source_type) body.source_type = opts.source_type;
            if (opts && opts.path_id) body.path_id = opts.path_id;
            if (opts && opts.item_id) body.item_id = opts.item_id;
            return post('/favorites.php', body);
        },
        removeFavorite: function (keyword, opts) {
            var body = { keyword: keyword };
            if (opts && opts.source_type) body.source_type = opts.source_type;
            return del('/favorites.php', body);
        },

        // History
        getHistory: function (limit, unique) {
            var q = '?limit=' + (limit || 50) + '&unique=' + (unique ? '1' : '0');
            return get('/history.php' + q);
        },
        recordHistory: function (keyword, source) {
            return post('/history.php', { keyword: keyword, source: source || 'search' });
        },
        clearHistory: function () { return del('/history.php?clear=1'); },
        removeHistoryByKeyword: function (keyword) {
            return del('/history.php?keyword=' + encodeURIComponent(keyword));
        },

        // Notes
        getNote: function (keyword) {
            return get('/notes.php?keyword=' + encodeURIComponent(keyword));
        },
        saveNote: function (keyword, content) {
            return post('/notes.php', { keyword: keyword, note_content: content });
        },

        // Progress
        getProgress: function () { return get('/progress.php'); },

        // Learning paths
        getPathList: function () { return get('/learning-path.php?list=1&limit=50'); },
        getPathDetail: function (id) { return get('/learning-path.php?id=' + id); },
        pathChat: function (message, history, contextKeyword, mode, sourcePathId, sessionId, signal) {
            return post('/learning-path.php', {
                action: 'chat',
                message: message,
                history: history || [],
                context_keyword: contextKeyword || '',
                mode: mode || 'standard',
                source_path_id: sourcePathId || 0,
                session_id: sessionId || 0
            }, signal);
        },
        /**
         * 流式版 pathChat：通过 SSE 逐 token 接收 AI 输出。
         *
         * @param {Object}   params
         * @param {string}   params.message
         * @param {Array}    [params.history]
         * @param {string}   [params.context_keyword]
         * @param {string}   [params.mode]
         * @param {number}   [params.source_path_id]
         * @param {number}   [params.session_id]
         * @param {AbortSignal} [params.signal]
         * @param {Function} [params.onDelta]  function(text): void
         * @param {Function} [params.onPath]   function({path_data, keyword_exists}): void path_json 流式提取成功
         * @param {Function} [params.onStart]  function({session_id, mode}): void
         * @param {Function} [params.onDone]   function(donePayload): void
         * @returns {Promise<Object>} 解析为 done payload
         */
        pathChatStream: function (params) {
            params = params || {};
            var handlers = {
                onDelta: typeof params.onDelta === 'function' ? params.onDelta : null,
                onDone:  typeof params.onDone === 'function' ? params.onDone : null,
                onEvent: function (eventName, payload) {
                    if (eventName === 'start' && typeof params.onStart === 'function') {
                        params.onStart(payload);
                    } else if (eventName === 'path' && typeof params.onPath === 'function') {
                        params.onPath(payload);
                    }
                }
            };
            return streamRequest(BASE + '/learning-path.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'chat',
                    stream: true,
                    message: params.message,
                    history: params.history || [],
                    context_keyword: params.context_keyword || '',
                    mode: params.mode || 'standard',
                    source_path_id: params.source_path_id || 0,
                    session_id: params.session_id || 0
                }),
                signal: params.signal || null
            }, handlers);
        },
        confirmPath: function (pathData, title, goal, pathType, parentPathId, sessionId) {
            return post('/learning-path.php', {
                action: 'confirm',
                path_data: pathData,
                title: title || '',
                goal: goal || '',
                path_type: pathType || (pathData && pathData.path_type) || 'standard',
                parent_path_id: parentPathId || (pathData && pathData.parent_path_id) || 0,
                session_id: sessionId || 0
            });
        },
        deletePath: function (id) { return del('/learning-path.php?id=' + id); },
        listPathDrafts: function () {
            return post('/learning-path.php', { action: 'list_drafts' });
        },
        getPathDraft: function (sessionId) {
            return post('/learning-path.php', { action: 'get_draft', session_id: sessionId });
        },
        deletePathDraft: function (sessionId) {
            return post('/learning-path.php', { action: 'delete_draft', session_id: sessionId });
        },

        // User profile
        updateProfile: function (data) { return post('/user/profile.php', data); },

        // App settings (public, no auth required)
        getAppSettings: function () { return get('/app-settings.php'); }
    };
})();
