/**
 * @module APIClient
 * @description 统一 API 客户端。负责真实后端与 Mock 模式切换、超时控制与错误解包。
 * @author Marx-Nexus Team
 * @version 1.1.0
 * @dependencies config.js, client-identity.js, api-mock-interceptor.js
 *
 * @example
 * AppAPI.explore('商品').then(function (data) {
 *     console.log(data.keyword);
 * });
 */
(function () {
    'use strict';

    /**
     * 探索概念，获取基础释义和分支方向。
     *
     * @param {string} conceptName - 概念名称
     * @param {string[]} [chain]   - 前序节点链路（不含末端自身）
     * @param {string}   [reason]  - 过渡说明（仅 prompt 用）
     * @param {{fresh?:boolean}} [opts]
     * @returns {Promise<Object>} 概念数据，含 base_explanation/branches/deep_explanation/chain/restored_chain
     */
    function exploreConcept(conceptName, chain, reason, opts) {
        if (!conceptName || typeof conceptName !== 'string') {
            return Promise.reject(createError('INVALID_PARAM', '概念名称不能为空'));
        }

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('explore', conceptName.trim());
        }

        var url = AppConfig.API_BASE_URL + '/explore.php?concept=' + encodeURIComponent(conceptName.trim());
        if (chain && chain.length > 0) {
            url += '&chain=' + encodeURIComponent(Array.isArray(chain) ? chain.join(',') : chain);
        }
        if (reason) {
            url += '&reason=' + encodeURIComponent(reason);
        }
        if (opts && opts.fresh) {
            url += '&fresh=1';
        }
        return fetchWithTimeout(url);
    }

    /**
     * 获取概念的深度解析。
     *
     * @param {string} conceptName - 概念名称
     * @returns {Promise<Object|string>} 深度解析数据
     */
    function deepParseConcept(conceptName, chain) {
        if (!conceptName || typeof conceptName !== 'string') {
            return Promise.reject(createError('INVALID_PARAM', '概念名称不能为空'));
        }

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('deepParse', conceptName.trim());
        }

        var url = AppConfig.API_BASE_URL + '/deep_parse.php?concept=' + encodeURIComponent(conceptName.trim());
        if (chain && chain.length > 0) {
            url += '&chain=' + encodeURIComponent(Array.isArray(chain) ? chain.join(',') : chain);
        }
        return fetchWithTimeout(url);
    }

    function deepParseConceptStream(conceptName, chain, handlers) {
        if (typeof chain === 'object' && !Array.isArray(chain) && handlers === undefined) {
            handlers = chain;
            chain = '';
        }
        if (!conceptName || typeof conceptName !== 'string') {
            return Promise.reject(createError('INVALID_PARAM', '概念名称不能为空'));
        }
        if (AppConfig.USE_MOCK) {
            return deepParseConcept(conceptName, chain).then(function (data) {
                var text = data && data.deep_explanation ? data.deep_explanation : (data && data.explanation ? data.explanation : String(data || ''));
                if (handlers && typeof handlers.onDelta === 'function') handlers.onDelta(text);
                if (handlers && typeof handlers.onDone === 'function') handlers.onDone(data);
                return data;
            });
        }

        var url = AppConfig.API_BASE_URL + '/deep_parse.php?concept=' + encodeURIComponent(conceptName.trim()) + '&stream=1';
        if (chain && chain.length > 0) {
            url += '&chain=' + encodeURIComponent(Array.isArray(chain) ? chain.join(',') : chain);
        }
        return fetchStreamWithTimeout(url, { credentials: 'include' }, handlers || {});
    }

    /**
     * 获取当前用户（或匿名身份）的收藏列表。
     * 已登录时使用 Session Cookie 自动识别用户。
     *
     * @returns {Promise<Object>} { count, items[] }
     */
    function getFavorites() {
        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('favoritesList');
        }

        var options = { method: 'GET' };
        // 已登录时携带 cookie 即可，后端从 Session 读 user_id
        options.credentials = 'include';

        return fetchWithTimeout(AppConfig.API_BASE_URL + '/favorites.php', options);
    }

    /**
     * 添加收藏。已登录时归属到用户账号，未登录时使用匿名身份。
     *
     * @param {string} conceptName - 概念名称
     * @returns {Promise<Object>} { item, is_favorited }
     */
    function addFavorite(conceptName, opts) {
        if (!conceptName || typeof conceptName !== 'string') {
            return Promise.reject(createError('INVALID_PARAM', '收藏的概念不能为空'));
        }

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('favoritesAdd', {
                keyword: conceptName.trim()
            });
        }

        var body = { keyword: conceptName.trim() };
        if (opts && opts.source_type) body.source_type = opts.source_type;
        if (opts && opts.path_id) body.path_id = opts.path_id;
        if (opts && opts.item_id) body.item_id = opts.item_id;

        var options = {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
            credentials: 'include'
        };

        return fetchWithTimeout(AppConfig.API_BASE_URL + '/favorites.php', options);
    }

    /**
     * 移除收藏。
     *
     * @param {string} conceptName - 概念名称
     * @returns {Promise<Object>} { keyword, removed, is_favorited }
     */
    function removeFavorite(conceptName, opts) {
        if (!conceptName || typeof conceptName !== 'string') {
            return Promise.reject(createError('INVALID_PARAM', '取消收藏时缺少概念关键字'));
        }

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('favoritesRemove', {
                keyword: conceptName.trim()
            });
        }

        var body = { keyword: conceptName.trim() };
        if (opts && opts.source_type) body.source_type = opts.source_type;

        var options = {
            method: 'DELETE',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
            credentials: 'include'
        };

        return fetchWithTimeout(AppConfig.API_BASE_URL + '/favorites.php', options);
    }

    /**
     * 发送追问消息。
     *
     * @param {string} conceptName - 当前概念名称
     * @param {string} message - 追问内容
     * @param {Array<Object>} history - 对话历史
     * @returns {Promise<Object|string>} AI 回复数据
     */
    function sendQNAMessage(conceptName, message, history, chain) {
        if (!conceptName || !message) {
            return Promise.reject(createError('INVALID_PARAM', '概念名称和问题不能为空'));
        }

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('qna', {
                keyword: conceptName.trim(),
                message: message.trim(),
                history: history || []
            });
        }

        return fetchWithTimeout(AppConfig.API_BASE_URL + '/qna.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                concept: conceptName.trim(),
                question: message.trim(),
                history: history || [],
                chain: chain || []
            })
        });
    }

    /**
     * 流式版追问。SSE 通过 handlers 回调逐 token 输出。
     *
     * @param {string} conceptName
     * @param {string} message
     * @param {Array<Object>} history
     * @param {{onDelta?:function,onDone?:function,onEvent?:function}} handlers
     * @param {string[]} [chain] 前序节点链路（不含末端自身）
     */
    function sendQNAStream(conceptName, message, history, handlers, chain, options) {
        if (!conceptName || !message) {
            return Promise.reject(createError('INVALID_PARAM', '概念名称和问题不能为空'));
        }

        var reasoning = !!(options && options.reasoning);
        return fetchStreamWithTimeout(AppConfig.API_BASE_URL + '/qna.php', {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                concept: conceptName.trim(),
                question: message.trim(),
                history: history || [],
                chain: chain || [],
                stream: true,
                reasoning: reasoning ? 1 : 0
            })
        }, handlers || {});
    }

    function getLearningConcept(pathId, itemId) {
        if (!pathId || !itemId) {
            return Promise.reject(createError('INVALID_PARAM', '学习路径和步骤不能为空'));
        }

        return fetchWithTimeout(
            AppConfig.API_BASE_URL + '/learning-concept.php?path_id=' + encodeURIComponent(pathId) + '&item_id=' + encodeURIComponent(itemId),
            { credentials: 'include' }
        );
    }

    function deepParseLearningConcept(pathId, itemId) {
        if (!pathId || !itemId) {
            return Promise.reject(createError('INVALID_PARAM', '学习路径和步骤不能为空'));
        }

        return fetchWithTimeout(AppConfig.API_BASE_URL + '/learning-concept.php', {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'deep_parse', path_id: pathId, item_id: itemId })
        });
    }

    function deepParseLearningConceptStream(pathId, itemId, handlers) {
        if (!pathId || !itemId) {
            return Promise.reject(createError('INVALID_PARAM', '学习路径和步骤不能为空'));
        }

        return fetchStreamWithTimeout(AppConfig.API_BASE_URL + '/learning-concept.php', {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'deep_parse', path_id: pathId, item_id: itemId, stream: true })
        }, handlers || {});
    }

    function sendLearningConceptQNA(pathId, itemId, question, history) {
        if (!pathId || !itemId || !question) {
            return Promise.reject(createError('INVALID_PARAM', '学习路径、步骤和问题不能为空'));
        }

        return fetchWithTimeout(AppConfig.API_BASE_URL + '/learning-concept.php', {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'qna', path_id: pathId, item_id: itemId, question: question, history: history || [] })
        });
    }

    /**
     * 流式版学习路径概念追问。
     */
    function sendLearningConceptQNAStream(pathId, itemId, question, history, handlers, options) {
        if (!pathId || !itemId || !question) {
            return Promise.reject(createError('INVALID_PARAM', '学习路径、步骤和问题不能为空'));
        }

        var reasoning = !!(options && options.reasoning);
        return fetchStreamWithTimeout(AppConfig.API_BASE_URL + '/learning-concept.php', {
            method: 'POST',
            credentials: 'include',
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
    }

    function getLearningConceptQNAHistory(pathId, itemId) {
        if (!pathId || !itemId) {
            return Promise.reject(createError('INVALID_PARAM', '学习路径和步骤不能为空'));
        }

        return fetchWithTimeout(
            AppConfig.API_BASE_URL + '/learning-concept.php?action=qna-history&path_id=' + encodeURIComponent(pathId) + '&item_id=' + encodeURIComponent(itemId),
            { credentials: 'include' }
        );
    }

    /**
     * 获取所有已入库概念，用于初始化星空节点。
     *
     * @returns {Promise<Object[]>} 概念数组
     */
    function getAllConcepts() {
        if (AppConfig.USE_MOCK) {
            try {
                var mockKeywords = AppMockData.getAllKeywords();
                var mockConcepts = mockKeywords.map(function (keyword) {
                    return AppMockData.getData(keyword);
                }).filter(Boolean);

                return Promise.resolve(mockConcepts);
            } catch (mockError) {
                console.warn('[APIClient] Mock 数据读取失败:', mockError.message);
                return Promise.resolve([]);
            }
        }

        return fetchWithTimeout(AppConfig.API_BASE_URL + '/concepts.php')
            .then(function (result) {
                if (!result || typeof result !== 'object') {
                    return [];
                }

                if (Array.isArray(result.concepts)) {
                    return result.concepts;
                }

                if (result.data && Array.isArray(result.data.concepts)) {
                    return result.data.concepts;
                }

                if (Array.isArray(result)) {
                    return result;
                }

                return [];
            })
            .catch(function (error) {
                console.warn('[APIClient] 概念列表请求失败:', error.message || error);
                return [];
            });
    }

    /**
     * 发起带超时控制的 fetch 请求。
     *
     * @param {string} url - 请求地址
     * @param {Object} [options] - fetch 选项
     * @returns {Promise<Object|string>} 已解包的数据
     */
    function fetchWithTimeout(url, options) {
        var timeoutMs = AppConfig.API_TIMEOUT_MS;
        var requestOptions = buildRequestOptions(options);

        // 支持调用方传入 AbortSignal：调用方 abort 时立刻断开连接
        var externalSignal = (options && options.signal) ? options.signal : null;
        if (externalSignal) {
            requestOptions.signal = externalSignal;
        }

        var timeoutId = null;

        return Promise.race([
            fetch(url, requestOptions)
                .then(function (response) {
                    return response.json().then(function (jsonBody) {
                        if (!response.ok) {
                            var msg = (jsonBody && jsonBody.message) ? jsonBody.message : ('HTTP ' + response.status);
                            var err = new Error(msg);
                            err.code = (jsonBody && jsonBody.error && jsonBody.error.code) ? jsonBody.error.code : null;
                            throw err;
                        }
                        return jsonBody;
                    });
                })
                .then(function (jsonBody) {
                    if (!jsonBody || typeof jsonBody !== 'object') {
                        throw new Error('响应格式异常');
                    }

                    if (jsonBody.success === false) {
                        var err = new Error(jsonBody.message || '服务端返回错误');
                        err.code = (jsonBody.error && jsonBody.error.code) ? jsonBody.error.code : null;
                        throw err;
                    }

                    if (jsonBody.status === 'error') {
                        throw new Error(jsonBody.message || '服务端返回错误');
                    }

                    if (jsonBody.data !== undefined && jsonBody.data !== null) {
                        return jsonBody.data;
                    }

                    return jsonBody;
                })
                .catch(function (err) {
                    // fetch 因外部 abort 抛出 AbortError，归一成 ABORTED 错误
                    if (err && (err.name === 'AbortError' || err.code === 20)) {
                        var abortErr = createError('ABORTED', '请求已取消');
                        throw abortErr;
                    }
                    throw err;
                })
                .finally(function () {
                    if (timeoutId !== null) {
                        clearTimeout(timeoutId);
                        timeoutId = null;
                    }
                }),
            new Promise(function (_, reject) {
                timeoutId = setTimeout(function () {
                    reject(createError('TIMEOUT', '请求超时（' + timeoutMs + 'ms）'));
                }, timeoutMs);
            })
        ]);
    }

    function fetchStreamWithTimeout(url, options, handlers) {
        var timeoutMs = AppConfig.API_TIMEOUT_MS;
        var streamOptions = options ? Object.assign({}, options) : {};
        var streamHeaders = Object.assign({}, streamOptions.headers || {});
        streamHeaders.Accept = 'text/event-stream';
        streamOptions.headers = streamHeaders;
        var requestOptions = buildRequestOptions(streamOptions);

        // 支持调用方传入 AbortSignal：abort 后立刻断流
        var externalSignal = (options && options.signal) ? options.signal : null;
        if (externalSignal) {
            requestOptions.signal = externalSignal;
        }

        return Promise.race([
            fetch(url, requestOptions).then(function (response) {
                var contentType = response.headers.get('content-type') || '';
                if (!response.ok || contentType.indexOf('text/event-stream') === -1 || !response.body) {
                    return response.text().then(function (text) {
                        var jsonBody = null;
                        try { jsonBody = JSON.parse(text); } catch (e) {}
                        if (!response.ok || (jsonBody && jsonBody.success === false)) {
                            var msg = jsonBody && jsonBody.message ? jsonBody.message : (text || ('HTTP ' + response.status));
                            var err = new Error(msg);
                            err.code = jsonBody && jsonBody.error && jsonBody.error.code ? jsonBody.error.code : null;
                            throw err;
                        }
                        var data = jsonBody && jsonBody.data !== undefined ? jsonBody.data : jsonBody;
                        if (handlers && typeof handlers.onDone === 'function') handlers.onDone(data);
                        return data;
                    });
                }

                return readSSEStream(response.body, handlers || {});
            }).catch(function (err) {
                // 用户主动 abort（关闭面板、切换草稿）归一为 ABORTED
                if (err && (err.name === 'AbortError' || err.code === 20)) {
                    throw createError('ABORTED', '请求已取消');
                }
                throw err;
            }),
            new Promise(function (_, reject) {
                setTimeout(function () {
                    reject(createError('TIMEOUT', '请求超时（' + timeoutMs + 'ms）'));
                }, timeoutMs);
            })
        ]);
    }

    function readSSEStream(body, handlers) {
        var reader = body.getReader();
        var decoder = new TextDecoder('utf-8');
        var buffer = '';
        var donePayload = null;
        var chunkDelta = '';
        var chunkThinking = '';

        function flushChunkDelta() {
            if (!chunkDelta) return;
            var text = chunkDelta;
            chunkDelta = '';
            if (handlers && typeof handlers.onDelta === 'function') handlers.onDelta(text);
        }
        function flushChunkThinking() {
            if (!chunkThinking) return;
            var text = chunkThinking;
            chunkThinking = '';
            if (handlers && typeof handlers.onThinking === 'function') handlers.onThinking(text);
        }

        function processBlock(block) {
            var lines = block.split('\n');
            var eventName = 'message';
            var dataLines = [];
            lines.forEach(function (line) {
                if (line.indexOf('event:') === 0) {
                    eventName = line.slice(6).trim();
                } else if (line.indexOf('data:') === 0) {
                    dataLines.push(line.slice(5).trim());
                }
            });
            if (!dataLines.length) return;

            var payload = {};
            try {
                payload = JSON.parse(dataLines.join('\n'));
            } catch (e) {
                payload = { text: dataLines.join('\n') };
            }

            if (eventName === 'delta') {
                // 收到正文 delta 前先把累积的 thinking 推完，保证 UI 看到的"先思考后回答"语义
                flushChunkThinking();
                var text = payload.text || payload.delta || '';
                if (text) chunkDelta += text;
            } else if (eventName === 'thinking') {
                var tt = payload.text || payload.delta || '';
                if (tt) chunkThinking += tt;
            } else if (eventName === 'done') {
                flushChunkThinking();
                flushChunkDelta();
                donePayload = payload;
                if (handlers && typeof handlers.onDone === 'function') handlers.onDone(payload);
            } else if (eventName === 'error') {
                var err = new Error(payload.message || '流式输出失败');
                err.code = payload.code || 'STREAM_ERROR';
                throw err;
            } else if (handlers && typeof handlers.onEvent === 'function') {
                handlers.onEvent(eventName, payload);
            }
        }

        function pump() {
            return reader.read().then(function (result) {
                if (result.done) {
                    if (buffer.trim()) processBlock(buffer);
                    flushChunkThinking();
                    flushChunkDelta();
                    return donePayload || {};
                }

                buffer += decoder.decode(result.value, { stream: true }).replace(/\r\n/g, '\n');
                var index;
                while ((index = buffer.indexOf('\n\n')) !== -1) {
                    processBlock(buffer.slice(0, index));
                    buffer = buffer.slice(index + 2);
                }
                flushChunkThinking();
                flushChunkDelta();
                return pump();
            });
        }

        return pump();
    }

    /**
     * 为请求统一注入匿名身份请求头。
     *
     * @param {Object} [options] - 原始 fetch 选项
     * @returns {Object} 归一化后的 fetch 选项
     */
    function buildRequestOptions(options) {
        var normalizedOptions = options ? Object.assign({}, options) : {};
        var normalizedHeaders = Object.assign({}, normalizedOptions.headers || {});

        if (window.AppClientIdentity) {
            normalizedHeaders['X-Client-Id'] = AppClientIdentity.getClientId();
        }

        normalizedOptions.headers = normalizedHeaders;
        return normalizedOptions;
    }

    /**
     * 创建标准错误对象。
     *
     * @param {string} code - 错误码
     * @param {string} message - 错误描述
     * @returns {Object} 错误对象
     */
    function createError(code, message) {
        return {
            status: 'error',
            code: code,
            message: message
        };
    }

    // ---- 浏览历史 API ----

    /**
     * 获取浏览历史列表
     *
     * @param {Object} [options] - 查询选项
     * @param {number} [options.limit=50] - 返回条数
     * @param {number} [options.offset=0] - 偏移量
     * @param {boolean} [options.unique=false] - 是否去重（只返回每个概念最新的一条）
     * @returns {Promise<Object>} {records, owner_type}
     */
    function getHistory(options) {
        options = options || {};
        var limit = options.limit || 50;
        var offset = options.offset || 0;
        var unique = options.unique ? '1' : '0';

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('history.list');
        }

        return fetchWithTimeout(
            AppConfig.API_BASE_URL + '/history.php?limit=' + limit + '&offset=' + offset + '&unique=' + unique,
            { credentials: 'include' }
        );
    }

    /**
     * 记录一次浏览历史
     *
     * @param {string} keyword - 概念名称
     * @param {string} [source='node'] - 来源: node/branch/search/favorite/history
     * @returns {Promise<Object>}
     */
    function recordHistory(keyword, source) {
        if (!keyword) {
            return Promise.reject(createError('INVALID_PARAM', '概念名称不能为空'));
        }

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('history.record', keyword);
        }

        return fetchWithTimeout(AppConfig.API_BASE_URL + '/history.php', {
            method: 'POST',
            credentials: 'include',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                keyword: keyword,
                source: source || 'node'
            })
        });
    }

    /**
     * 删除单条浏览历史
     *
     * @param {number} historyId - 历史记录ID
     * @returns {Promise<Object>}
     */
    function removeHistory(historyId) {
        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('history.remove', historyId);
        }

        return fetchWithTimeout(
            AppConfig.API_BASE_URL + '/history.php?id=' + encodeURIComponent(historyId),
            { method: 'DELETE', credentials: 'include' }
        );
    }

    /**
     * 清空全部浏览历史
     *
     * @returns {Promise<Object>}
     */
    function clearHistory() {
        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('history.clear');
        }

        return fetchWithTimeout(
            AppConfig.API_BASE_URL + '/history.php?clear=1',
            { method: 'DELETE', credentials: 'include' }
        );
    }

    // ---- 学习笔记 API ----

    /**
     * 获取某概念的笔记（单条）
     *
     * @param {string} keyword - 概念名称
     * @returns {Promise<Object>} { note, has_note, owner_type }
     */
    function getNote(keyword) {
        if (!keyword || typeof keyword !== 'string') {
            return Promise.reject(createError('INVALID_PARAM', '概念名称不能为空'));
        }

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('notes.get', keyword);
        }

        return fetchWithTimeout(
            AppConfig.API_BASE_URL + '/notes.php?keyword=' + encodeURIComponent(keyword.trim()),
            { credentials: 'include' }
        );
    }

    /**
     * 保存/更新笔记（同一用户对同一概念只有一条，已存在则覆盖）
     *
     * @param {string} keyword - 概念名称
     * @param {string} content - 笔记内容
     * @returns {Promise<Object>} { note, owner_type }
     */
    function saveNote(keyword, content) {
        if (!keyword || typeof keyword !== 'string') {
            return Promise.reject(createError('INVALID_PARAM', '概念名称不能为空'));
        }

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('notes.save', { keyword: keyword, note_content: content });
        }

        var body = { keyword: keyword.trim(), note_content: content || '' };
        var options = {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
            credentials: 'include'
        };

        return fetchWithTimeout(AppConfig.API_BASE_URL + '/notes.php', options);
    }

    /**
     * 删除笔记
     *
     * @param {string} keyword - 概念名称
     * @returns {Promise<Object>} { keyword, removed }
     */
    function deleteNote(keyword) {
        if (!keyword || typeof keyword !== 'string') {
            return Promise.reject(createError('INVALID_PARAM', '概念名称不能为空'));
        }

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('notes.delete', keyword);
        }

        var body = { keyword: keyword.trim() };
        var options = {
            method: 'DELETE',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(body),
            credentials: 'include'
        };

        return fetchWithTimeout(AppConfig.API_BASE_URL + '/notes.php', options);
    }

    /**
     * 获取笔记列表（所有概念）
     *
     * @param {Object} [options] - 查询选项
     * @param {number} [options.limit=50] - 返回条数
     * @param {number} [options.offset=0] - 偏移量
     * @returns {Promise<Object>} { notes, count, total, owner_type }
     */
    function listNotes(options) {
        options = options || {};
        var limit = options.limit || 50;
        var offset = options.offset || 0;

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('notes.list');
        }

        return fetchWithTimeout(
            AppConfig.API_BASE_URL + '/notes.php?limit=' + limit + '&offset=' + offset,
            { credentials: 'include' }
        );
    }

    // ---- 全文搜索 API ----

    /**
     * 全文搜索概念
     * 搜索范围：keyword、base_explanation、deep_explanation
     *
     * @param {string} query - 搜索关键词（至少2字符）
     * @returns {Promise<Object>} { q, total, results[] }
     */
    function search(query) {
        if (!query || typeof query !== 'string' || query.trim().length < 2) {
            return Promise.reject(createError('INVALID_PARAM', '搜索关键词至少需要2个字符'));
        }

        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('search', { q: query.trim() });
        }

        var encodedQuery = encodeURIComponent(query.trim());
        return fetchWithTimeout(
            AppConfig.API_BASE_URL + '/search.php?q=' + encodedQuery + '&limit=20'
        );
    }

    // ---- 追问历史 API ----

    /**
     * 获取当前用户在指定概念下的追问历史（按时间升序）。
     * 未登录时后端返回空集合。
     *
     * @param {string} conceptName - 概念名称
     * @returns {Promise<Object>} { concept, history: [{ role, content, created_at }] }
     */
    function getQNAHistory(conceptName, chain) {
        if (!conceptName || typeof conceptName !== 'string') {
            return Promise.reject(createError('INVALID_PARAM', '概念名称不能为空'));
        }

        if (AppConfig.USE_MOCK) {
            return Promise.resolve({ concept: conceptName, history: [] });
        }

        var url = AppConfig.API_BASE_URL + '/qna-history.php?concept=' + encodeURIComponent(conceptName.trim());
        if (chain && chain.length > 0) {
            url += '&chain=' + encodeURIComponent(chain.join(','));
        }
        return fetchWithTimeout(url, { credentials: 'include' });
    }

    // ---- 学习进度 API ----

    /**
     * 获取学习进度统计
     * 返回已学概念数、总浏览次数、最近学习概念、7天活跃度
     *
     * @returns {Promise<Object>} { total_concepts, total_views, recent_concepts[], weekly_activity[], owner_type }
     */
    function getProgress() {
        if (AppConfig.USE_MOCK) {
            return AppMockInterceptor.route('progress');
        }

        return fetchWithTimeout(
            AppConfig.API_BASE_URL + '/progress.php',
            { credentials: 'include' }
        );
    }

    window.AppAPI = {
        explore: exploreConcept,
        deepParse: deepParseConcept,
        deepParseStream: deepParseConceptStream,
        getFavorites: getFavorites,
        addFavorite: addFavorite,
        removeFavorite: removeFavorite,
        sendQNA: sendQNAMessage,
        sendQNAStream: sendQNAStream,
        getLearningConcept: getLearningConcept,
        deepParseLearningConcept: deepParseLearningConcept,
        deepParseLearningConceptStream: deepParseLearningConceptStream,
        sendLearningConceptQNA: sendLearningConceptQNA,
        sendLearningConceptQNAStream: sendLearningConceptQNAStream,
        getLearningConceptQNAHistory: getLearningConceptQNAHistory,
        getAllConcepts: getAllConcepts,
        getHistory: getHistory,
        recordHistory: recordHistory,
        removeHistory: removeHistory,
        clearHistory: clearHistory,
        getNote: getNote,
        saveNote: saveNote,
        deleteNote: deleteNote,
        listNotes: listNotes,
        search: search,
        getProgress: getProgress,
        getQNAHistory: getQNAHistory,
        pathChat: pathChat,
        pathChatStream: pathChatStream,
        confirmPath: confirmPath,
        getPathList: getPathList,
        getPathDetail: getPathDetail,
        deletePath: deletePath,
        listPathDrafts: listPathDrafts,
        getPathDraft: getPathDraft,
        deletePathDraft: deletePathDraft
    };

    // ---- 学习路径 API ----

    /**
     * 发送学习路径对话消息
         *
         * @param {Object} params
         * @param {string} params.message - 用户消息
         * @param {Array}  params.history - 历史消息数组
         * @param {string} [params.context_keyword] - 当前概念（可选上下文）
         * @returns {Promise<Object>} { reply, path_data, round_used, keyword_exists }
         */
        function pathChat(params) {
            if (!params || !params.message) {
                return Promise.reject(createError('INVALID_PARAM', '消息内容不能为空'));
            }

            var body = JSON.stringify({
                action: 'chat',
                message: params.message.trim(),
                history: params.history || [],
                context_keyword: params.context_keyword || '',
                mode: params.mode || 'standard',
                source_path_id: params.source_path_id || 0,
                session_id: params.session_id || 0
            });

            return fetchWithTimeout(
                AppConfig.API_BASE_URL + '/learning-path.php',
                {
                    method: 'POST',
                    body: body,
                    credentials: 'include',
                    signal: params.signal || null
                }
            );
        }

        /**
         * 流式版 pathChat：通过 SSE 接收 AI 逐 token 输出。
         *
         * @param {Object}   params
         * @param {Function} [params.onDelta] - function(text): void 每个 token 累积字串
         * @param {Function} [params.onPath]  - function({path_data, keyword_exists}): void path_json 完整解析时触发
         * @param {Function} [params.onStart] - function({session_id, mode}): void
         * @param {Function} [params.onDone]  - function(donePayload): void 流结束（含 partial 标志）
         * @param {Function} [params.onError] - function(err): void
         * @returns {Promise<Object>} 解析为最终 done payload；调用方 abort 抛 ABORTED
         */
        function pathChatStream(params) {
            if (!params || !params.message) {
                return Promise.reject(createError('INVALID_PARAM', '消息内容不能为空'));
            }

            var body = JSON.stringify({
                action: 'chat',
                stream: true,
                message: params.message.trim(),
                history: params.history || [],
                context_keyword: params.context_keyword || '',
                mode: params.mode || 'standard',
                source_path_id: params.source_path_id || 0,
                session_id: params.session_id || 0
            });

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

            return fetchStreamWithTimeout(
                AppConfig.API_BASE_URL + '/learning-path.php',
                {
                    method: 'POST',
                    body: body,
                    credentials: 'include',
                    headers: { 'Content-Type': 'application/json' },
                    signal: params.signal || null
                },
                handlers
            ).catch(function (err) {
                if (typeof params.onError === 'function' && (!err || err.code !== 'ABORTED')) {
                    try { params.onError(err); } catch (e) {}
                }
                throw err;
            });
        }

        /**
         * 确认学习路径方案（入库）
         *
         * @param {Object} params
         * @param {Object} params.path_data - AI 返回的完整路径数据
         * @param {string} [params.title] - 自定义标题
         * @param {string} [params.goal] - 学习目标
         * @returns {Promise<Object>} { path_id, path }
         */
        function confirmPath(params) {
            if (!params || !params.path_data) {
                return Promise.reject(createError('INVALID_PARAM', '缺少路径数据'));
            }

            var body = JSON.stringify({
                action: 'confirm',
                path_data: params.path_data,
                title: (params.title || '').trim(),
                goal: (params.goal || '').trim(),
                path_type: params.path_type || params.path_data.path_type || 'standard',
                parent_path_id: params.parent_path_id || params.path_data.parent_path_id || 0,
                session_id: params.session_id || 0
            });

            return fetchWithTimeout(
                AppConfig.API_BASE_URL + '/learning-path.php',
                { method: 'POST', body: body, credentials: 'include' }
            );
        }

        /**
         * 获取学习路径列表
         *
         * @param {number} [limit=20] - 条数上限
         * @param {number} [offset=0] - 偏移量
         * @returns {Promise<Object>} { paths[] }
         */
        function getPathList(limit, offset) {
            var url = AppConfig.API_BASE_URL + '/learning-path.php?list=1';
            url += '&limit=' + (limit || 20);
            url += '&offset=' + (offset || 0);

            return fetchWithTimeout(url, { credentials: 'include' });
        }

        /**
         * 获取单条学习路径详情
         *
         * @param {number} pathId - 路径 ID
         * @returns {Promise<Object>} 完整路径数据（含 items + learned_keywords）
         */
        function getPathDetail(pathId) {
            if (!pathId) {
                return Promise.reject(createError('INVALID_PARAM', '路径ID不能为空'));
            }
            return fetchWithTimeout(AppConfig.API_BASE_URL + '/learning-path.php?id=' + pathId, { credentials: 'include' });
        }

        /**
         * 删除一条学习路径
         *
         * @param {number} pathId - 路径 ID
         * @returns {Promise}
         */
        function deletePath(pathId) {
            if (!pathId) {
                return Promise.reject(createError('INVALID_PARAM', '路径ID不能为空'));
            }
            return fetchWithTimeout(
                AppConfig.API_BASE_URL + '/learning-path.php?id=' + pathId,
                { method: 'DELETE', credentials: 'include' }
            );
        }

        // ---- 学习规划草稿会话 ----

        /**
         * 列出当前用户的所有草稿对话
         * @returns {Promise<{drafts: Array}>}
         */
        function listPathDrafts() {
            return fetchWithTimeout(
                AppConfig.API_BASE_URL + '/learning-path.php',
                {
                    method: 'POST',
                    body: JSON.stringify({ action: 'list_drafts' }),
                    credentials: 'include'
                }
            );
        }

        /**
         * 获取单个草稿详情（含完整 messages 和 path_data）
         * @param {number} sessionId
         * @returns {Promise<{draft: Object}>}
         */
        function getPathDraft(sessionId) {
            if (!sessionId) {
                return Promise.reject(createError('INVALID_PARAM', '缺少 session_id'));
            }
            return fetchWithTimeout(
                AppConfig.API_BASE_URL + '/learning-path.php',
                {
                    method: 'POST',
                    body: JSON.stringify({ action: 'get_draft', session_id: sessionId }),
                    credentials: 'include'
                }
            );
        }

        /**
         * 删除一条草稿
         * @param {number} sessionId
         * @returns {Promise}
         */
        function deletePathDraft(sessionId) {
            if (!sessionId) {
                return Promise.reject(createError('INVALID_PARAM', '缺少 session_id'));
            }
            return fetchWithTimeout(
                AppConfig.API_BASE_URL + '/learning-path.php',
                {
                    method: 'POST',
                    body: JSON.stringify({ action: 'delete_draft', session_id: sessionId }),
                    credentials: 'include'
                }
            );
        }
})();
