/**
 * @module App
 * @description 应用入口。模块初始化顺序编排、全局状态管理、跨模块事件订阅。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies 所有模块
 * 
 * @example
 * // 页面加载时自动执行
 * document.addEventListener('DOMContentLoaded', function() { App.init(); });
 */
(function () {
    'use strict';

    /** @type {Object} 全局状态 */
    var appState = {
        /** @property {Object|null} currentConceptData - 当前展示的概念数据 */
        currentConceptData: null,

        /** @property {Array} chatHistory - 当前概念的对话历史 */
        chatHistory: [],

        /** @property {boolean} isInitialized - 应用是否已完成初始化 */
        isInitialized: false,

        /** @property {number} qnaCount - 当前概念追问次数 */
        qnaCount: 0,

        /**
         * @property {string|null} lastActiveDrawer - 概念面板打开前最后活跃的侧边抽屉
         * 可选值: 'favorites' | 'progress' | 'history' | null
         * 用于概念面板关闭时自动返回上一级抽屉
         */
        lastActiveDrawer: null
    };

    /**
     * 应用初始化入口
     * 按依赖顺序初始化所有模块，然后注册事件监听
     */
    function init() {
        if (appState.isInitialized) return;

        // 第一阶段：初始化核心基础设施
        initializeCoreModules();

        // 第二阶段：初始化数据层
        initializeDataLayer();

        // 第三阶段：初始化业务模块
        initializeBusinessModules();

        // 第四阶段：注册事件总线监听
        registerEventListeners();

        // 第五阶段：仅在存在星空容器时加载初始概念
        // （graph.php 等纯面板页不需要拉星空）
        if (document.getElementById('starfield-container')) {
            loadInitialConcepts();
        } else {
            // 非首页（如 graph.php）：无星空但仍可能直接通过 AppExplore.show 展示概念
            // 此时 ?keyword=xxx 由调用方处理
            handleInitialKeywordParam();
        }

        appState.isInitialized = true;
    }

    // 暴露给图谱页等其它入口直接打开概念面板使用
    window.AppExplore = {
        show: function (keyword, source, opts) {
            exploreAndShowConcept(keyword, source || 'search', opts);
        }
    };

    /**
     * 初始化核心基础设施模块
     */
    function initializeCoreModules() {
        // config.js 无需初始化，加载即生效
        // event-bus.js 无需初始化，加载即生效
    }

    /**
     * 初始化数据层模块
     */
    function initializeDataLayer() {
        if (window.AppClientIdentity) {
            AppClientIdentity.init();
        }
        // mock-data.js 和 api-client.js 无需显式初始化
    }

    /**
     * 初始化业务功能模块
     * 严格按照依赖顺序初始化
     */
    function initializeBusinessModules() {
        // 星空渲染（无依赖）
        if (window.AppStarfieldRenderer) {
            AppStarfieldRenderer.init();
        }

        // 星空交互（依赖渲染器）
        if (window.AppStarfieldInteraction) {
            AppStarfieldInteraction.init();
        }

        // 面板核心（无依赖）
        if (window.AppPanelCore) {
            AppPanelCore.init();
        }

        // 面板内容（无依赖）
        if (window.AppPanelContent) {
            AppPanelContent.init();
        }

        if (window.AppPanelFavorite) {
            AppPanelFavorite.init();
        }

        // 面包屑导航（无依赖）
        if (window.AppBreadcrumb) {
            AppBreadcrumb.init();
        }

        // 面板动画（无依赖）
        if (window.AppPanelAnimation) {
            AppPanelAnimation.init();
        }

        // 深度解析（无依赖）
        if (window.AppDeepParseView) {
            AppDeepParseView.init();
        }

        // 聊天UI（无依赖）
        if (window.AppChatUI) {
            AppChatUI.init();
        }

        if (window.AppFavoritesView) {
            AppFavoritesView.init();
        }

        if (window.AppFavoritesController) {
            AppFavoritesController.init();
        }

        // 浏览历史
        if (window.HistoryController) {
            HistoryController.init();
        }
        if (window.HistoryView) {
            HistoryView.init();
        }

        // 学习笔记
        if (window.NotesController) {
            NotesController.init();
        }
        if (window.NotesView) {
            NotesView.init();
        }

        // 全文搜索
        if (window.SearchView) {
            SearchView.init();
        }

        // 学习进度
        if (window.ProgressView) {
            ProgressView.init();
        }

        // AI 学习路径
        if (window.PathController) {
            PathController.init();
        }

        // 控制台视图
        if (window.AppConsoleView) {
            AppConsoleView.init();
        }

        // 控制台逻辑
        if (window.AppConsoleHandler) {
            AppConsoleHandler.init();
        }

        // Auth 模块（用户菜单/登录状态）
        // 注意：AuthState.init() 是异步的（fetch me.php），需要等完成后 UserMenu 才能正确渲染
        if (window.AuthState && window.UserMenu) {
            UserMenu.init('#user-menu-anchor');
            // init() 内部会先渲染一次（未登录态），然后异步获取登录态后再触发 AUTH_STATE_CHANGED 更新
            AuthState.init();
        } else if (window.AuthState) {
            AuthState.init();
        } else if (window.UserMenu) {
            UserMenu.init('#user-menu-anchor');
        }

        // 顶栏视图切换控件（点击"概念图谱"会跳转到 graph.php）
        if (window.AppViewSwitcher) {
            AppViewSwitcher.init();
        }

        // 返回主页按钮绑定（关闭面板，回到星空总览）
        var homeBtn = document.getElementById('home-btn');
        if (homeBtn) {
            homeBtn.addEventListener('click', function () {
                if (window.AppPanelCore) AppPanelCore.closePanel();
                // 恢复所有节点亮度
                restoreAllNodeBrightness();
            });
        }

        // 概念面板内的"基于此规划路线"按钮
        var pathFromConceptBtn = document.getElementById('path-from-concept-btn');
        if (pathFromConceptBtn && window.PathController) {
            pathFromConceptBtn.addEventListener('click', function () {
                var anchorEl = this;
                var currentKeyword = '';
                var titleEl = document.querySelector('.panel__body__title');
                if (titleEl) currentKeyword = titleEl.textContent || '';
                if (currentKeyword) {
                    var shouldWaitForCollapse = window.AppDeepParseView &&
                        typeof AppDeepParseView.getIsExpanded === 'function' &&
                        AppDeepParseView.getIsExpanded();

                    if (window.AppDeepParseView && typeof AppDeepParseView.collapse === 'function') {
                        AppDeepParseView.collapse();
                    }

                    window.setTimeout(function () {
                        if (window.AppBreadcrumb &&
                            typeof AppBreadcrumb.getCurrentKeyword === 'function' &&
                            AppBreadcrumb.getCurrentKeyword() !== currentKeyword) {
                            return;
                        }

                        PathController.openFromConcept(currentKeyword, anchorEl);
                    }, shouldWaitForCollapse ? 180 : 0);
                }
            });
        }
    }

    /**
     * 注册所有事件总线监听
     * 这是模块间通信的核心枢纽
     */
    function registerEventListeners() {
        // 点击星空节点 → 打开面板展示概念
        // 【注意】星空直接点击需要时空跃迁检测：如果点击的节点不在当前路径中，视为全新话题
        AppEventBus.subscribe('NODE_CLICKED', function (data) {
            if (data && data.keyword) {
                exploreAndShowConcept(data.keyword, 'node');
            }
        });

        // 点击分支按钮 → 推演到下一个概念（写操作，可能产生历史分歧）
        // 【注意】分支按钮不需要时空跃迁检测——分支目标本来就是新概念，属于正常推演
        AppEventBus.subscribe('BRANCH_CLICKED', function (data) {
            if (data && data.nextKeyword) {
                exploreAndShowConcept(data.nextKeyword, 'branch');
            }
        });

        // 面包屑时光回望/跳回未来 → 只移动读头，不改动历史（只读操作）
        AppEventBus.subscribe('BREADCRUMB_PEEK', function (data) {
            if (data && data.keyword) {
                showExistingConcept(data.keyword, true); // true = 只读模式，不推入历史
            }
        });

        // 控制台搜索 → 探索新概念（写操作，重置路径）
        AppEventBus.subscribe('CONSOLE_SEARCH', function (data) {
            if (data && data.keyword) {
                exploreAndShowConcept(data.keyword);
            }
        });

        AppEventBus.subscribe('LEARNING_CONCEPT_OPEN', function (data) {
            if (data && data.path_id && data.item_id) {
                openLearningConcept(data.path_id, data.item_id);
            }
        });

        // 追问消息发送 → 调用API并展示回复
        AppEventBus.subscribe('QNA_MESSAGE_SENT', function (data) {
            if (data && data.message) {
                handleQNAMessage(data.keyword, data.message, !!data.reasoning);
            }
        });

        // 面板打开 → 显示返回主页按钮
        AppEventBus.subscribe('PANEL_OPENED', function () {
            var btn = document.getElementById('home-btn');
            if (btn) btn.style.display = 'flex';

            // 概念面板内显示"基于此规划路线"按钮（如果有 PathController 且已登录）
            var pathInPanelBtn = document.getElementById('path-from-concept-btn');
            if (pathInPanelBtn) {
                pathInPanelBtn.style.display = window.PathController ? 'flex' : 'none';
            }
        });

        // 面板关闭 → 重置状态，隐藏返回主页按钮，恢复上一级抽屉
        AppEventBus.subscribe('PANEL_CLOSED', function () {
            var btn = document.getElementById('home-btn');
            if (btn) btn.style.display = 'none';
            if (window.AppStarfieldInteraction && typeof AppStarfieldInteraction.restoreStarfield === 'function') {
                AppStarfieldInteraction.restoreStarfield();
            }

            // 如果是从收藏夹/进度/历史跳转过来的概念，关闭面板后返回上一级
            restoreLastActiveDrawer();
        });

        // 追问对话框打开 → 重置为全新状态（新会话的本地 chatHistory 清空）
        AppEventBus.subscribe('QNA_DIALOG_OPENED', function () {
            appState.qnaCount = 0;
            appState.chatHistory = [];
        });

        // 深度解析加载完成 → 后端已入库，追问上下文由后端提示词模块统一拼接
        AppEventBus.subscribe('DEEP_PARSE_LOADED', function (data) {
            if (data && data.content) {
                // 深度解析内容已由后端入库；追问上下文由后端提示词模块统一拼接。
                appState.chatHistory = [];
            }
        });
    }

    /**
     * 显示星空初始加载动画
     */
    function showStarfieldLoading() {
        var el = document.getElementById('starfield-loading');
        if (el) el.style.display = 'flex';
    }

    /**
     * 隐藏星空初始加载动画
     */
    function hideStarfieldLoading() {
        var el = document.getElementById('starfield-loading');
        if (el) el.style.display = 'none';
    }

    /**
     * 恢复所有节点到默认亮度（关闭面板/点击返回主页时调用）
     */
    function restoreAllNodeBrightness() {
        if (window.AppStarfieldInteraction) {
            AppStarfieldInteraction.restoreAllNodes();
        }
    }

    /**
     * 记录当前活跃的侧边抽屉，供概念面板关闭后返回使用。
     * 各抽屉模块在打开时应调用此方法记录自身身份。
     *
     * @param {string} drawerType - 抽屉标识: 'favorites' | 'progress' | 'history'
     */
    function recordActiveDrawer(drawerType) {
        appState.lastActiveDrawer = drawerType;
    }

    /**
     * 清除来源抽屉记录（用户主动关闭抽屉、或从星空直接打开面板时调用）
     */
    function clearActiveDrawer() {
        appState.lastActiveDrawer = null;
    }

    /**
     * 恢复上次活跃的侧边抽屉。
     * 在概念面板关闭（PANEL_CLOSED）时自动调用。
     * 恢复后立即清除记录，避免重复触发。
     */
    function restoreLastActiveDrawer() {
        var drawer = appState.lastActiveDrawer;

        if (!drawer) return;

        // 先清除，防止递归
        appState.lastActiveDrawer = null;

        // 延迟一帧执行，确保面板关闭动画先开始
        setTimeout(function () {
            switch (drawer) {
                case 'favorites':
                    if (window.AppFavoritesView && typeof AppFavoritesView.open === 'function') {
                        AppFavoritesView.open();
                    }
                    break;
                case 'progress':
                    if (window.ProgressView && typeof ProgressView.open === 'function') {
                        ProgressView.open();
                    }
                    break;
                case 'history':
                    if (window.HistoryView && typeof HistoryView.open === 'function') {
                        HistoryView.open();
                    }
                    break;
            }
        }, 50);
    }

    /**
     * 加载初始概念到星空
     * 流程：显示loading动画 → 从DB拉取全量概念 → 写入Mock仓库 → 全量渲染星空
     */
    function loadInitialConcepts() {
        // 纯Mock模式：直接使用本地数据
        if (AppConfig.USE_MOCK) {
            var mockKeywords = AppMockData.getAllKeywords();
            AppNodeManager.resetNodes(mockKeywords);
            return;
        }

        // 防御：无 #starfield-container 时不加载
        if (!document.getElementById('starfield-container')) return;

        // 正常模式：显示加载动画，异步拉取DB数据
        showStarfieldLoading();

        AppAPI.getAllConcepts().then(function (concepts) {
            try {
                hideStarfieldLoading();

                if (!concepts || !Array.isArray(concepts)) {
                    throw new Error('后端返回格式异常');
                }

                if (concepts.length === 0) {
                    console.log('[App] 数据库暂无概念数据，星空为空');
                    return;
                }

                console.log('[App] 从数据库加载了 ' + concepts.length + ' 个概念');

                // 写入Mock仓库（供后续面板展示等场景读取）
                concepts.forEach(function (conceptData) {
                    if (conceptData && conceptData.keyword) {
                        AppMockData.setConceptData(conceptData.keyword, conceptData);
                    }
                });

                // 提取关键词，全量渲染星空
                var dbKeywords = concepts
                    .filter(function (c) { return c && c.keyword; })
                    .map(function (c) { return c.keyword; });

                AppNodeManager.resetNodes(dbKeywords);

                // 处理 URL ?keyword=xxx 参数：从图谱页跳转回来时自动展开该概念
                handleInitialKeywordParam();

            } catch (innerError) {
                hideStarfieldLoading();
                console.error('[App] 处理概念数据时出错:', innerError);
            }
        }).catch(function (error) {
            hideStarfieldLoading();
            console.warn('[App] 概念列表请求失败:', error.message || error);
        });
    }

    /**
     * 解析 URL 中的 ?keyword=xxx 参数，若存在则自动 explore 该概念。
     * 用于从 graph.php 节点点击跳转回首页的场景。
     * 处理后清除 URL 参数，避免刷新时重复触发。
     */
    function handleInitialKeywordParam() {
        try {
            var params = new URLSearchParams(window.location.search);
            var keyword = params.get('keyword');
            if (!keyword) return;

            // 清除参数（保留其它参数）
            params.delete('keyword');
            var newUrl = window.location.pathname + (params.toString() ? ('?' + params.toString()) : '') + window.location.hash;
            window.history.replaceState({}, '', newUrl);

            // 触发探索（source='search' 语义：新开路径）
            exploreAndShowConcept(keyword, 'search');
        } catch (e) {
            console.warn('[App] handleInitialKeywordParam 解析失败:', e);
        }
    }

    /**
     * 探索并展示概念
     * 如果星空已有该节点则直接展示，否则先请求API再展示
     *
     * 【时空跃迁检测】仅对星空直接点击（source='node'）生效
     * 分支按钮推演（source='branch'）和搜索（source='search'）不触发时空跃迁
     *
     * @param {string} keyword - 概念名称
     * @param {string} [source] - 来源类型: 'node'(星空点击) | 'branch'(分支按钮) | 'search'(控制台搜索)
     */
    function exploreAndShowConcept(keyword, source, opts) {
        var hasNodeManager = !!window.AppNodeManager;
        var fresh = !!(opts && opts.fresh);

        // 同链路内 peek 的快路径：仅当 source='node' 且目标在当前路径中时
        // 此场景为"读头回望"历史节点，沿用本地数据展示快照
        if (!fresh && source === 'node' && hasNodeManager && AppNodeManager.hasNode(keyword)) {
            var pathHistory = AppBreadcrumb.getHistory();
            if (pathHistory.indexOf(keyword) !== -1) {
                var localData = AppMockData.getData(keyword);
                if (localData) {
                    showExistingConcept(keyword);
                    return;
                }
            }
        }

        // 决定本次 explore 的请求 chain（前序节点；不含末端自身）
        // - branch: 当前面包屑即前序
        // - search / node(外/重置): 空 chain，由后端决定是否触发自动恢复
        var requestChain = source === 'branch'
            ? AppBreadcrumb.getHistory().slice()
            : [];

        showAILoading();

        AppAPI.explore(keyword, requestChain, '', { fresh: fresh }).then(function (conceptData) {
            hideAILoading();

            // 后端把权威 chain / restored_chain 透传回来，下游（深度解析、追问）据此传 chain
            conceptData = conceptData || {};
            conceptData.chain = Array.isArray(conceptData.chain) ? conceptData.chain : [];
            conceptData.restored_chain = !!conceptData.restored_chain;

            AppMockData.setConceptData(keyword, conceptData);
            if (hasNodeManager) {
                AppNodeManager.addConceptNode(keyword);
            }

            // 面包屑策略
            if (source === 'branch') {
                // 分支推演：showConceptWithAnimation 会 push(keyword)，无需在此动手
            } else if (source === 'node') {
                AppBreadcrumb.resetWith(keyword);
            } else {
                // search / undefined：可能触发链路恢复
                if (conceptData.restored_chain && conceptData.chain.length > 0) {
                    AppBreadcrumb.restoreFromChain(conceptData.chain.concat([keyword]));
                } else {
                    AppBreadcrumb.resetWith(keyword);
                }
            }

            showConceptWithAnimation(conceptData);

        }).catch(function (error) {
            hideAILoading();
            console.error('[App] 概念探索失败:', error);
            var errMsg = (error && error.message) ? error.message : '未找到概念 "' + keyword + '" 的相关信息';
            alert(errMsg);
        });
    }

    function openLearningConcept(pathId, itemId) {
        showAILoading();
        AppAPI.getLearningConcept(pathId, itemId).then(function (conceptData) {
            hideAILoading();

            var hasPathItems = conceptData && Array.isArray(conceptData.path_items) && conceptData.path_items.length > 0;
            if (hasPathItems && AppBreadcrumb && typeof AppBreadcrumb.setLearningPath === 'function') {
                AppBreadcrumb.setLearningPath(
                    conceptData.path_id,
                    conceptData.path_items,
                    conceptData.item_id
                );
                // peek 模式：不要让 showConceptWithAnimation 再 push，面包屑已被学习路径模式接管
                showConceptWithAnimation(conceptData, true);
            } else {
                AppBreadcrumb.resetWith(conceptData.keyword);
                showConceptWithAnimation(conceptData);
            }
        }).catch(function (error) {
            hideAILoading();
            console.error('[App] 学习概念加载失败:', error);
            alert((error && error.message) ? error.message : '学习概念加载失败');
        });
    }

    /**
     * 显示AI加载提示
     */
    function showAILoading() {
        var loadingEl = document.getElementById('ai-loading');
        if (loadingEl) {
            loadingEl.style.display = 'flex';
        }
    }

    /**
     * 隐藏AI加载提示
     */
    function hideAILoading() {
        var loadingEl = document.getElementById('ai-loading');
        if (loadingEl) {
            loadingEl.style.display = 'none';
        }
    }

    /**
     * 展示已存在的概念（从本地数据）
     *
     * @param {string} keyword - 概念名称
     * @param {boolean} isPeekMode - 是否为只读回望模式（默认false）
     */
    function showExistingConcept(keyword, isPeekMode) {
        var conceptData = AppMockData.getData(keyword);
        if (!conceptData) return;

        showConceptWithAnimation(conceptData, isPeekMode);
    }

    /**
     * 展示概念并带动画效果
     * 打开面板、更新内容、重置计数器
     *
     * @param {Object} conceptData - 概念数据
     * @param {boolean} isPeekMode - 是否为只读回望模式（默认false）
     */
    function showConceptWithAnimation(conceptData, isPeekMode) {
        // 重置动画状态
        AppPanelAnimation.resetAnimation();

        // 更新面包屑
        if (isPeekMode) {
            // 只读模式：只重新渲染面包屑（读头已移动），不推入历史
            AppBreadcrumb.render();
        } else {
            // 写模式：推入新概念
            AppBreadcrumb.push(conceptData.keyword);
            AppBreadcrumb.render();
        }

        // 渲染面板内容
        AppPanelContent.renderConcept(conceptData);

        // 保存当前数据
        appState.currentConceptData = conceptData;
        if (conceptData.scope !== 'learning_path') {
            AppEventBus.publish('CONCEPT_VIEWED', {
                keyword: conceptData.keyword,
                conceptData: conceptData
            });
        }

        // 重置追问计数器和聊天状态
        appState.qnaCount = 0;
        appState.chatHistory = [];
        if (window.AppChatUI) {
            AppChatUI.clearMessages();
            AppChatUI.unlockInput();
        }
        // 新概念加载时重置深度解析区域（防止旧概念的深度解析内容残留）
        if (window.AppDeepParseView) {
            AppDeepParseView.collapse();
        }
        if (window.AppChatUI) {
            AppChatUI.hide();
        }

        // 打开面板
        AppPanelCore.openPanel();
    }

    /**
     * 处理追问消息
     * 将用户消息展示为气泡，调用API获取AI回复
     * 
     * @param {string} keyword - 概念名称
     * @param {string} message - 用户问题
     */
    function handleQNAMessage(keyword, message, reasoning) {
        // 追问计数仅用于本地统计，不再做拦截
        appState.qnaCount++;

        // 【修复】记录用户消息到对话历史（之前只记录了assistant的回复）
        appState.chatHistory.push({ role: 'user', content: message });

        // 流式输出 AI 回复
        var fullText = '';
        var finalizedByDone = false;
        if (window.AppChatUI && AppChatUI.beginAssistantStreaming) {
            AppChatUI.beginAssistantStreaming({ withThinking: !!reasoning });
        }

        var handlers = {
            onDelta: function (text) {
                fullText += text;
                if (window.AppChatUI && AppChatUI.appendAssistantDelta) {
                    AppChatUI.appendAssistantDelta(text);
                }
            },
            onThinking: function (text) {
                if (window.AppChatUI && AppChatUI.appendAssistantThinking) {
                    AppChatUI.appendAssistantThinking(text);
                }
            },
            onDone: function (payload) {
                var reply = (payload && payload.reply) ? payload.reply : fullText;
                fullText = reply;
                appState.chatHistory.push({ role: 'assistant', content: reply });
                if (window.AppChatUI && AppChatUI.finalizeAssistantMessage) {
                    AppChatUI.finalizeAssistantMessage(reply);
                }
                finalizedByDone = true;
                if (window.AppChatUI) AppChatUI.unlockSending();
            }
        };

        var streamOpts = { reasoning: !!reasoning };
        var qnaChain = (appState.currentConceptData && Array.isArray(appState.currentConceptData.chain))
            ? appState.currentConceptData.chain : [];
        var qnaStream = appState.currentConceptData && appState.currentConceptData.scope === 'learning_path'
            ? AppAPI.sendLearningConceptQNAStream(appState.currentConceptData.path_id, appState.currentConceptData.item_id, message, appState.chatHistory, handlers, streamOpts)
            : AppAPI.sendQNAStream(keyword, message, appState.chatHistory, handlers, qnaChain, streamOpts);

        qnaStream.catch(function (error) {
            // 兜底：done 已处理过则跳过
            if (finalizedByDone) return;

            var errorMessage = '抱歉，回复获取失败: ' + (error.message || '未知错误');
            // 优先把残留流式气泡 finalize 成错误文本，否则追加新一条
            if (window.AppChatUI && AppChatUI.finalizeAssistantMessage) {
                AppChatUI.finalizeAssistantMessage(errorMessage);
            } else if (window.AppChatUI) {
                AppChatUI.addMessage('assistant', errorMessage);
            }
            if (window.AppChatUI) AppChatUI.unlockSending();
        });
    }

    // 页面加载完成后自动初始化
    document.addEventListener('DOMContentLoaded', function () {
        init();
    });

    // 如果DOMContentLoaded已经触发（脚本延迟加载的情况），立即初始化
    if (document.readyState === 'complete' || document.readyState === 'interactive') {
        setTimeout(init, 0);
    }

    /**
     * 暴露公共 API 供其他模块调用
     * - recordActiveDrawer: 记录来源抽屉（收藏/进度/历史）
     * - clearActiveDrawer: 清除来源抽屉记录
     */
    window.App = {
        recordActiveDrawer: recordActiveDrawer,
        clearActiveDrawer: clearActiveDrawer,
        getCurrentConceptData: function () {
            return appState.currentConceptData;
        }
    };

})();
