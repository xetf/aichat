/**
 * @module AppStreamCache
 * @description 流式请求 in-flight 复用缓存。同一 key 的请求第一次发起会真实调用 LLM；
 *              在请求未完成或 done 后短时间内（30s），同 key 的"再次发起"会复用：
 *                - streaming 期间：把已累积文本灌给新订阅者，并继续把后续 delta 分发给它
 *                - done 期间：直接同步触发 onDone（带最终 response）
 *              典型用途：用户在流式输出中关闭面板，再次打开时不希望重新请求大模型。
 *
 * @example
 *   var handle = AppStreamCache.start('deep:剩余价值', function (handlers) {
 *       return AppAPI.deepParseStream(keyword, { onDelta: handlers.onDelta });
 *   });
 *   handle.attach({
 *       onAccumulated: function (text) { renderStreaming(text); },
 *       onDelta:       function (delta, full) { renderStreaming(full); },
 *       onDone:        function (response, full) { renderFinal(extract(response) || full); },
 *       onError:       function (err) { showError(err); }
 *   });
 */
(function () {
    'use strict';

    var entries = {}; // key -> entry
    var DONE_KEEP_MS = 30000;
    var ERROR_KEEP_MS = 5000;

    function attachListeners(entry, listeners) {
        listeners = listeners || {};
        if (entry.status === 'done') {
            try { listeners.onAccumulated && entry.accumulated && listeners.onAccumulated(entry.accumulated); } catch (e) {}
            try { listeners.onThinkingAccumulated && entry.thinkingAccumulated && listeners.onThinkingAccumulated(entry.thinkingAccumulated); } catch (e) {}
            try { listeners.onDone && listeners.onDone(entry.finalResponse, entry.accumulated); } catch (e) {}
            return;
        }
        if (entry.status === 'error') {
            try { listeners.onError && listeners.onError(entry.error); } catch (e) {}
            return;
        }
        // streaming：先把已累积的灌给新订阅者，再追加它进 listener 列表
        if (entry.accumulated && listeners.onAccumulated) {
            try { listeners.onAccumulated(entry.accumulated); } catch (e) {}
        }
        if (entry.thinkingAccumulated && listeners.onThinkingAccumulated) {
            try { listeners.onThinkingAccumulated(entry.thinkingAccumulated); } catch (e) {}
        }
        entry.listeners.push(listeners);
    }

    /**
     * 发起或复用一个流式请求
     *
     * @param {string}   key            - 唯一标识（如 "deep:keyword" 或 "deep:lp:pathId:itemId"）
     * @param {Function} startFnFactory - function(handlers): Promise<finalResponse>
     *                                    handlers.onDelta 是 cache 注入的累积回调，调用方应转发 SSE delta 给它
     * @returns {{reuse: boolean, status: string, accumulated: string, finalResponse: any, error: any, attach: Function, promise: Promise}}
     */
    function start(key, startFnFactory) {
        var existing = entries[key];
        if (existing && (existing.status === 'streaming' ||
            (existing.status === 'done' && Date.now() - existing.doneAt < DONE_KEEP_MS))) {
            return makeHandle(existing, true);
        }

        var entry = {
            status: 'streaming',
            accumulated: '',
            thinkingAccumulated: '',
            listeners: [],
            finalResponse: null,
            error: null,
            promise: null,
            doneAt: 0
        };
        entries[key] = entry;

        var injectedHandlers = {
            onDelta: function (text) {
                entry.accumulated += text;
                for (var i = 0; i < entry.listeners.length; i++) {
                    var l = entry.listeners[i];
                    try { l.onDelta && l.onDelta(text, entry.accumulated); } catch (e) {}
                }
            },
            onThinking: function (text) {
                entry.thinkingAccumulated += text;
                for (var i = 0; i < entry.listeners.length; i++) {
                    var l = entry.listeners[i];
                    try { l.onThinking && l.onThinking(text, entry.thinkingAccumulated); } catch (e) {}
                }
            }
        };

        entry.promise = Promise.resolve()
            .then(function () { return startFnFactory(injectedHandlers); })
            .then(function (response) {
                entry.status = 'done';
                entry.finalResponse = response;
                entry.doneAt = Date.now();
                for (var i = 0; i < entry.listeners.length; i++) {
                    var l = entry.listeners[i];
                    try { l.onDone && l.onDone(response, entry.accumulated); } catch (e) {}
                }
                entry.listeners.length = 0;
                setTimeout(function () { if (entries[key] === entry) delete entries[key]; }, DONE_KEEP_MS);
                return response;
            })
            .catch(function (err) {
                entry.status = 'error';
                entry.error = err;
                entry.doneAt = Date.now();
                for (var i = 0; i < entry.listeners.length; i++) {
                    var l = entry.listeners[i];
                    try { l.onError && l.onError(err); } catch (e) {}
                }
                entry.listeners.length = 0;
                setTimeout(function () { if (entries[key] === entry) delete entries[key]; }, ERROR_KEEP_MS);
                throw err;
            });

        return makeHandle(entry, false);
    }

    function makeHandle(entry, reused) {
        return {
            reuse: reused,
            status: entry.status,
            accumulated: entry.accumulated,
            finalResponse: entry.finalResponse,
            error: entry.error,
            promise: entry.promise,
            attach: function (listeners) { attachListeners(entry, listeners); }
        };
    }

    function getEntry(key) { return entries[key] || null; }

    /** 主动丢弃 cache（极少需要；用户明确要求重新生成时） */
    function invalidate(key) { delete entries[key]; }

    window.AppStreamCache = {
        start: start,
        getEntry: getEntry,
        invalidate: invalidate
    };
})();
