/**
 * @module DeepParseView
 * @description 深度解析视图。[🔍]按钮、通俗释义展开/收起动画。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies event-bus.js, api-client.js
 * 
 * @example
 * AppDeepParseView.init();
 */
(function () {
    'use strict';

    /** @type {HTMLElement|null} 深度解析容器DOM */
    var $deepDiveElement = null;

    /** @type {HTMLElement|null} 深度解析按钮DOM */
    var $deepParseBtn = null;

    /** @type {boolean} 深度解析是否已展开 */
    var isExpanded = false;

    /** @type {number} 深度解析请求序号，用于隔离过期响应 */
    var requestSerial = 0;

    /** @type {{id:number, keyword:string}|null} 当前仍允许更新界面的请求 */
    var activeRequest = null;

    /** @type {boolean} 深度解析是否正在请求中（防暴击锁） */
    var isLoading = false;

    /**
     * 初始化深度解析模块
     * 获取DOM引用，绑定按钮点击事件
     */
    function init() {
        $deepDiveElement = document.querySelector('.panel__deep-dive');
        $deepParseBtn = document.getElementById('deep-parse-btn');

        if ($deepParseBtn) {
            $deepParseBtn.textContent = '🔍 深度解析';
            $deepParseBtn.addEventListener('click', handleDeepParseClick);
        }
    }

    /**
     * 处理深度解析按钮点击
     * 如果未展开则请求数据并展开，已展开则收起
     */
    function handleDeepParseClick() {
        // 防止并发请求（防暴击锁）
        if (isLoading) return;
        
        if (isExpanded) {
            collapse();
        } else {
            expand();
        }
    }

    /**
     * 展开深度解析区域
     * 向API请求当前概念的深度解析文本
     */
    function expand() {
        var currentKeyword = AppBreadcrumb.getCurrentKeyword();
        if (!currentKeyword) return;
        if (!$deepDiveElement) return;

        var requestId = beginRequest(currentKeyword);

        // 加锁
        isLoading = true;
        // 禁用按钮
        if ($deepParseBtn) {
            $deepParseBtn.disabled = true;
            $deepParseBtn.textContent = '🔍 加载中...';
        }

        // 先显示加载中
        renderLoading();
        isExpanded = true;
        $deepDiveElement.classList.add('panel__deep-dive--expanded');

        // 请求深度解析数据
        var currentData = getCurrentConceptData();
        var accumulatedText = '';
        var pendingStreamRenderTimer = null;
        var lastStreamRenderedText = '';
        function scheduleStreamRender() {
            if (pendingStreamRenderTimer) return;
            pendingStreamRenderTimer = setTimeout(function () {
                pendingStreamRenderTimer = null;
                if (!isActiveRequest(requestId, currentKeyword)) return;
                if (!accumulatedText || accumulatedText === lastStreamRenderedText) return;
                lastStreamRenderedText = accumulatedText;
                renderStreamingContent(accumulatedText);
            }, 120);
        }
        function cancelStreamRender() {
            if (pendingStreamRenderTimer) {
                clearTimeout(pendingStreamRenderTimer);
                pendingStreamRenderTimer = null;
            }
        }

        // 当前链路（前序节点；与 chain_signature 一致）
        var deepChain = (currentData && Array.isArray(currentData.chain)) ? currentData.chain.slice() : [];

        // 经过 AppStreamCache：同 key 30s 内的 in-flight 流会被复用，避免重新调用大模型
        // 缓存键含 chain，避免不同链路下的同名概念互相串味
        var cacheKey = (currentData && currentData.scope === 'learning_path')
            ? 'deep:lp:' + currentData.path_id + ':' + currentData.item_id
            : 'deep:' + currentKeyword + ':' + deepChain.join('>');

        var streamHandle = window.AppStreamCache.start(cacheKey, function (handlers) {
            // factory：真正的 LLM 请求；只在缓存未命中时触发
            return (currentData && currentData.scope === 'learning_path')
                ? AppAPI.deepParseLearningConceptStream(currentData.path_id, currentData.item_id, {
                    onDelta: function (text) { handlers.onDelta(text); }
                })
                : AppAPI.deepParseStream(currentKeyword, deepChain, {
                    onDelta: function (text) { handlers.onDelta(text); }
                });
        });

        // 复用：先把已累积文本灌进 DOM
        streamHandle.attach({
            onAccumulated: function (full) {
                accumulatedText = full;
                if (!isActiveRequest(requestId, currentKeyword)) return;
                renderStreamingContent(full);
                lastStreamRenderedText = full;
            },
            onDelta: function (_delta, full) {
                accumulatedText = full;
                if (!isActiveRequest(requestId, currentKeyword)) return;
                scheduleStreamRender();
            },
            onDone: function (response, full) {
                if (!isActiveRequest(requestId, currentKeyword)) return;
                cancelStreamRender();
                var explanationText = extractDeepParseText(response);
                if ((!explanationText || explanationText === '{}') && full) {
                    response = { deep_explanation: full };
                    explanationText = full;
                }
                renderContent(response);
                appendQNATrigger();
                AppEventBus.publish('DEEP_PARSE_LOADED', { keyword: currentKeyword, content: explanationText });
                finishRequest(requestId, currentKeyword);
            },
            onError: function (error) {
                if (!isActiveRequest(requestId, currentKeyword)) return;
                cancelStreamRender();
                renderError(error.message || '加载失败');
                finishRequest(requestId, currentKeyword);
            }
        });

        // 发布事件通知app层
        AppEventBus.publish('DEEP_PARSE_REQUESTED', { keyword: currentKeyword });
    }

    /**
     * 收起深度解析区域
     */
    function collapse() {
        invalidateActiveRequest();
        isExpanded = false;

        if ($deepDiveElement) {
            $deepDiveElement.classList.remove('panel__deep-dive--expanded');
            $deepDiveElement.innerHTML = '';
        }

        // 隐藏聊天对话框
        if (window.AppChatUI) {
            window.AppChatUI.hide();
        }
    }

    /**
     * 检查深度解析是否已展开
     * 
     * @returns {boolean} 展开状态
     */
    function getIsExpanded() {
        return isExpanded;
    }

    /**
     * 渲染加载提示
     */
    function renderLoading() {
        if (!$deepDiveElement) return;
        $deepDiveElement.innerHTML = '<div class="panel__deep-dive__content"><div class="panel__deep-dive__title">🔍 深度解析</div><div class="panel__deep-dive__text" style="color: var(--text-muted);">正在加载通俗释义...</div></div>';
    }

    /**
     * 渲染深度解析内容
     * 
     * @param {string|Object} content - 深度解析文本或API响应对象
     */
    function renderContent(content) {
        if (!$deepDiveElement) return;

        var textContent = extractDeepParseText(content);

        var renderedContent = window.AppMarkdown
            ? window.AppMarkdown.render(textContent)
            : escapeHtml(textContent).replace(/\n/g, '<br>');
        $deepDiveElement.innerHTML = '<div class="panel__deep-dive__content"><div class="panel__deep-dive__title">🔍 通俗释义</div><div class="panel__deep-dive__text markdown-body">' + renderedContent + '</div></div>';
    }

    function renderStreamingContent(textContent) {
        if (!$deepDiveElement) return;

        var textElement = $deepDiveElement.querySelector('.panel__deep-dive__text[data-streaming="1"]');
        if (!textElement) {
            $deepDiveElement.innerHTML = '<div class="panel__deep-dive__content"><div class="panel__deep-dive__title">🔍 通俗释义</div><div class="panel__deep-dive__text markdown-body" data-streaming="1"><div class="panel__deep-dive__stable"></div><div class="panel__deep-dive__tail"></div></div></div>';
            textElement = $deepDiveElement.querySelector('.panel__deep-dive__text[data-streaming="1"]');
        }
        if (!textElement) return;

        var stableEl = textElement.querySelector('.panel__deep-dive__stable');
        var tailEl = textElement.querySelector('.panel__deep-dive__tail');
        if (!stableEl || !tailEl) {
            textElement.style.whiteSpace = 'pre-wrap';
            textElement.textContent = textContent;
            return;
        }
        tailEl.style.whiteSpace = 'pre-wrap';

        var lastBoundary = textContent.lastIndexOf('\n\n');
        var stableText;
        var tailText;
        if (lastBoundary === -1) {
            stableText = '';
            tailText = textContent;
        } else {
            stableText = textContent.slice(0, lastBoundary);
            tailText = textContent.slice(lastBoundary + 2);
        }

        if (stableText !== textElement._lastStableText) {
            textElement._lastStableText = stableText;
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
    }

    /**
     * 渲染错误信息
     * 
     * @param {string} errorMessage - 错误描述
     */
    function renderError(errorMessage) {
        if (!$deepDiveElement) return;
        $deepDiveElement.innerHTML = '<div class="panel__deep-dive__content"><div class="panel__deep-dive__title">🔍 深度解析</div><div class="panel__deep-dive__text" style="color: var(--accent-danger);">加载失败: ' + escapeHtml(errorMessage) + '</div></div>';
    }

    /**
     * 添加追问触发按钮 + 历史查看按钮到深度解析区域末尾。
     *
     * - 💬 继续追问：点击打开追问对话框（原行为）。
     * - 📜 历史：点击展开/收起历史追问区，展示当前用户对该概念的全部历史对话。
     */
    function appendQNATrigger() {
        if (!$deepDiveElement) return;

        var contentArea = $deepDiveElement.querySelector('.panel__deep-dive__content');
        if (!contentArea) return;

        var actions = document.createElement('div');
        actions.className = 'panel__deep-dive__qna-actions';

        var triggerBtn = document.createElement('button');
        triggerBtn.className = 'panel__deep-dive__qna-trigger';
        triggerBtn.textContent = '💬 还是不懂？继续追问';
        triggerBtn.addEventListener('click', function () {
            if (window.AppChatUI) {
                AppChatUI.show();
            }
        });

        var historyBtn = document.createElement('button');
        historyBtn.className = 'panel__deep-dive__qna-history-btn';
        historyBtn.textContent = '📜 查看历史';
        historyBtn.addEventListener('click', function () {
            toggleHistory(contentArea, historyBtn);
        });

        actions.appendChild(triggerBtn);
        actions.appendChild(historyBtn);

        // 导出按钮：普通概念 / 学习路径概念都支持
        var exportBtn = document.createElement('button');
        exportBtn.className = 'panel__deep-dive__qna-export-btn';
        exportBtn.textContent = '⬇ 导出为 MD';
        exportBtn.title = '导出本概念的深度解析与追问历史为 Markdown 文件';
        exportBtn.addEventListener('click', function () {
            triggerExport();
        });
        actions.appendChild(exportBtn);

        contentArea.appendChild(actions);
    }

    /**
     * 触发浏览器下载当前概念的 Markdown 导出文件。
     * - 学习路径模式：URL 参数为 path_id + item_id
     * - 普通模式：URL 参数为 concept + chain
     */
    function triggerExport() {
        var currentData = getCurrentConceptData();
        var base = (window.AppConfig && AppConfig.API_BASE_URL) ? AppConfig.API_BASE_URL : '/api';
        var url;

        if (currentData && currentData.scope === 'learning_path' && currentData.path_id && currentData.item_id) {
            url = base + '/export-concept.php?path_id=' + encodeURIComponent(currentData.path_id) +
                '&item_id=' + encodeURIComponent(currentData.item_id);
        } else {
            var keyword = (typeof AppBreadcrumb !== 'undefined' && AppBreadcrumb.getCurrentKeyword)
                ? AppBreadcrumb.getCurrentKeyword() : '';
            if (!keyword) {
                alert('无法识别当前概念');
                return;
            }
            var chain = (currentData && Array.isArray(currentData.chain)) ? currentData.chain : [];
            url = base + '/export-concept.php?concept=' + encodeURIComponent(keyword);
            if (chain.length > 0) {
                url += '&chain=' + encodeURIComponent(chain.join(','));
            }
        }

        // 隐藏 a[download] 触发下载；同源 cookie 自动携带
        var a = document.createElement('a');
        a.href = url;
        a.rel = 'noopener';
        a.style.display = 'none';
        document.body.appendChild(a);
        a.click();
        setTimeout(function () {
            if (a.parentNode) a.parentNode.removeChild(a);
        }, 1000);
    }

    /**
     * 切换历史追问区域的展开/收起，第一次展开时拉取数据。
     *
     * @param {HTMLElement} contentArea - 深度解析内容容器
     * @param {HTMLButtonElement} historyBtn - 历史按钮（用于同步文案）
     */
    function toggleHistory(contentArea, historyBtn) {
        var existing = contentArea.querySelector('.panel__deep-dive__qna-history');
        if (existing) {
            existing.parentNode.removeChild(existing);
            historyBtn.textContent = '📜 查看历史';
            return;
        }

        var keyword = AppBreadcrumb.getCurrentKeyword();
        if (!keyword) return;

        var panel = document.createElement('div');
        panel.className = 'panel__deep-dive__qna-history';
        panel.innerHTML = '<div class="panel__deep-dive__qna-history__title">📜 历史追问</div>'
            + '<div class="panel__deep-dive__qna-history__body" style="color: var(--text-muted);">加载中...</div>';

        var actionsRow = contentArea.querySelector('.panel__deep-dive__qna-actions');
        if (actionsRow) {
            contentArea.insertBefore(panel, actionsRow);
        } else {
            contentArea.appendChild(panel);
        }
        historyBtn.textContent = '📜 收起历史';

        var currentData = getCurrentConceptData();
        var histChain = (currentData && Array.isArray(currentData.chain)) ? currentData.chain : [];
        var historyRequest = currentData && currentData.scope === 'learning_path'
            ? AppAPI.getLearningConceptQNAHistory(currentData.path_id, currentData.item_id)
            : AppAPI.getQNAHistory(keyword, histChain);

        historyRequest.then(function (data) {
            renderHistoryInto(panel, data && data.history ? data.history : []);
        }).catch(function (err) {
            var body = panel.querySelector('.panel__deep-dive__qna-history__body');
            if (body) {
                body.style.color = 'var(--accent-danger)';
                body.textContent = '加载失败：' + (err.message || '未知错误');
            }
        });
    }

    /**
     * 将历史消息数组渲染到容器里。空集合时显示占位文案。
     *
     * @param {HTMLElement} panel - 历史区容器
     * @param {Array<{role:string,content:string,created_at?:string}>} messages
     */
    function renderHistoryInto(panel, messages) {
        var body = panel.querySelector('.panel__deep-dive__qna-history__body');
        if (!body) return;

        if (!messages || messages.length === 0) {
            body.style.color = 'var(--text-muted)';
            body.textContent = '你还没对这个概念提过问。';
            return;
        }

        body.style.color = '';
        body.innerHTML = '';
        messages.forEach(function (msg) {
            var role = msg.role === 'assistant' ? 'assistant' : 'user';
            var bubble = document.createElement('div');
            bubble.className = 'panel__deep-dive__qna-history__msg panel__deep-dive__qna-history__msg--' + role;

            if (role === 'assistant' && window.AppMarkdown) {
                bubble.classList.add('markdown-body');
                bubble.innerHTML = window.AppMarkdown.render(msg.content || '');
            } else {
                bubble.textContent = msg.content || '';
            }

            body.appendChild(bubble);
        });
    }

    function beginRequest(keyword) {
        requestSerial++;
        activeRequest = {
            id: requestSerial,
            keyword: keyword
        };
        return requestSerial;
    }

    function invalidateActiveRequest() {
        requestSerial++;
        activeRequest = null;
        isLoading = false;
        restoreButton();
    }

    function finishRequest(requestId, keyword) {
        if (!isActiveRequest(requestId, keyword)) return;

        activeRequest = null;
        isLoading = false;
        restoreButton();
    }

    function isActiveRequest(requestId, keyword) {
        if (!activeRequest || activeRequest.id !== requestId || activeRequest.keyword !== keyword) {
            return false;
        }

        if (!window.AppBreadcrumb || typeof AppBreadcrumb.getCurrentKeyword !== 'function') {
            return false;
        }

        return AppBreadcrumb.getCurrentKeyword() === keyword;
    }

    function restoreButton() {
        if (!$deepParseBtn) return;
        $deepParseBtn.disabled = false;
        $deepParseBtn.textContent = '🔍 深度解析';
    }

    function extractDeepParseText(content) {
        if (typeof content === 'string') return content;

        if (content && typeof content === 'object') {
            if (content.data && content.data.deep_explanation) {
                return content.data.deep_explanation;
            }

            if (content.deep_explanation) {
                return content.deep_explanation;
            }

            try {
                return JSON.stringify(content);
            } catch (e) {
                return String(content);
            }
        }

        return content == null ? '' : String(content);
    }

    function getCurrentConceptData() {
        if (window.App && typeof App.getCurrentConceptData === 'function') {
            return App.getCurrentConceptData();
        }
        return null;
    }

    /**
     * HTML转义函数
     * 
     * @param {string} text - 原始文本
     * @returns {string} 转义后的文本
     */
    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    window.AppDeepParseView = {
        init: init,
        expand: expand,
        collapse: collapse,
        getIsExpanded: getIsExpanded
    };

})();
