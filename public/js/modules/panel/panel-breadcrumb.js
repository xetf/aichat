/**
 * @module PanelBreadcrumb
 * @description 面包屑导航 —— "时光游标"路径导航。
 * 核心设计：
 *   - breadcrumbHistory: 完整历史路径（不变）
 *   - cursorIndex: 当前"读头"位置（用户正在查看的节点）
 *   - committedIndex: 最后"写操作"确认的位置（历史终点）
 *
 * 三种节点状态：
 *   - 历史节点 (index < cursorIndex): 正常显示，可点击回望
 *   - 当前节点 (index === cursorIndex): 高亮显示
 *   - 预见节点 (index > cursorIndex && index <= committedIndex): 半透明/灰色，可点击跳回未来
 *
 * @author Marx-Nexus Team
 * @version 2.0.0
 * @dependencies event-bus.js
 */
(function () {
    'use strict';

    /** @type {Array<string>} 概念导航历史栈（完整路径，不变） */
    var breadcrumbHistory = [];

    /** @type {number} 当前读头位置（用户正在查看的节点索引） */
    var cursorIndex = -1;

    /** @type {number} 已确认的历史终点索引（最后写操作的位置） */
    var committedIndex = -1;

    /** @type {HTMLElement|null} 面包屑容器DOM */
    var $breadcrumbElement = null;

    /** @type {number|null} 渲染防抖定时器 */
    var renderDebounceTimer = null;

    /** @type {number} 渲染防抖延迟（毫秒） */
    var RENDER_DEBOUNCE_MS = 16; // 约一帧，合并同一事件循环内的多次调用

    /** @type {boolean} 是否处于学习路径模式 */
    var learningPathMode = false;

    /** @type {number|null} 当前学习路径 ID */
    var learningPathId = null;

    /** @type {Array<{id:number, keyword:string, order_index:number}>} 路径所有步骤 */
    var learningPathItems = [];

    /**
     * 初始化面包屑导航
     * 获取DOM引用
     */
    function init() {
        $breadcrumbElement = document.querySelector('.panel__header__breadcrumb');
    }

    /**
     * 【写操作】向导航栈推入新概念
     * 场景：点击分支按钮、点击星空新节点、控制台搜索
     *
     * 逻辑：
     * 1. 如果读头在历史中间（cursorIndex < committedIndex），截断后续预见节点
     * 2. 追加新概念，读头和确认点同步前移
     *
     * @param {string} keyword - 概念名称
     */
    function push(keyword) {
        if (!keyword || typeof keyword !== 'string') return;

        // 任何普通推演都应返回全局模式
        exitLearningPathMode();

        var trimmedKeyword = keyword.trim();

        // 【去重保护】如果末尾元素与待推入的相同，跳过（防止重复显示）
        if (breadcrumbHistory.length > 0 && breadcrumbHistory[breadcrumbHistory.length - 1] === trimmedKeyword) {
            return;
        }

        // 如果读头在历史中间，截断后续预见节点（产生历史分歧）
        if (cursorIndex < committedIndex) {
            breadcrumbHistory = breadcrumbHistory.slice(0, cursorIndex + 1);
        }

        // 追加新概念
        breadcrumbHistory.push(trimmedKeyword);
        cursorIndex = breadcrumbHistory.length - 1;
        committedIndex = cursorIndex;

        // 推入新概念时，关闭已展开的深度解析区域
        if (window.AppDeepParseView) {
            window.AppDeepParseView.collapse();
        }
        if (window.AppChatUI) {
            window.AppChatUI.hide();
        }
    }

    /**
     * 【只读操作】移动读头到指定历史节点
     * 场景：点击面包屑上的历史节点进行"时光回望"
     *
     * 逻辑：只移动 cursorIndex，不改动 breadcrumbHistory
     *
     * @param {number} targetIndex - 目标层级的索引
     */
    function peekToIndex(targetIndex) {
        if (targetIndex < 0 || targetIndex > committedIndex) {
            return;
        }
        if (targetIndex === cursorIndex) {
            return;
        }

        cursorIndex = targetIndex;
        var targetKeyword = breadcrumbHistory[targetIndex];

        // 触发该概念的内容展示（只读，不修改历史）
        AppEventBus.publish('BREADCRUMB_PEEK', { keyword: targetKeyword, index: targetIndex });
    }

    /**
     * 【只读操作】从预见节点跳回未来
     * 场景：点击灰色的预见节点，恢复之前的推演路径
     *
     * @param {number} targetIndex - 目标预见节点的索引
     */
    function jumpToFuture(targetIndex) {
        if (targetIndex <= cursorIndex || targetIndex > committedIndex) return;

        cursorIndex = targetIndex;
        var targetKeyword = breadcrumbHistory[targetIndex];

        AppEventBus.publish('BREADCRUMB_PEEK', { keyword: targetKeyword, index: targetIndex });
    }

    /**
     * 渲染面包屑导航
     * 三种视觉状态：历史节点、当前节点、预见节点
     * 【防抖保护】短时间内多次调用合并为一次，避免重复渲染
     */
    function render() {
        if (!$breadcrumbElement) return;

        // 清除上一次未执行的定时器
        if (renderDebounceTimer !== null) {
            clearTimeout(renderDebounceTimer);
        }

        // 延迟一帧执行，合并同一事件循环中的多次 render 调用
        renderDebounceTimer = setTimeout(function () {
            renderDebounceTimer = null;
            renderImmediate();
        }, RENDER_DEBOUNCE_MS);
    }

    /**
     * 立即渲染面包屑（内部实际渲染函数）
     */
    function renderImmediate() {
        if (!$breadcrumbElement) return;

        $breadcrumbElement.innerHTML = '';
        $breadcrumbElement.classList.toggle('panel__header__breadcrumb--path', learningPathMode);

        if (learningPathMode) {
            renderLearningPathBreadcrumb();
            return;
        }

        // 渲染"主页"链接
        var homeSpan = document.createElement('span');
        homeSpan.className = 'panel__breadcrumb__item';
        homeSpan.textContent = '主页';
        homeSpan.addEventListener('click', function () {
            AppPanelCore.closePanel();
        });
        $breadcrumbElement.appendChild(homeSpan);

        // 没有历史路径时只显示主页
        if (breadcrumbHistory.length === 0) {
            return;
        }

        // 渲染每个概念层级
        for (var i = 0; i < breadcrumbHistory.length; i++) {
            // 分隔符
            var separatorSpan = document.createElement('span');
            separatorSpan.className = 'panel__breadcrumb__separator';
            separatorSpan.textContent = ' > ';
            $breadcrumbElement.appendChild(separatorSpan);

            // 概念名
            var keyword = breadcrumbHistory[i];
            var keywordSpan = document.createElement('span');

            // 判断节点状态
            var isCurrent = (i === cursorIndex);
            var isForeseen = (i > cursorIndex && i <= committedIndex);

            var className = 'panel__breadcrumb__item';
            if (isCurrent) {
                className += ' panel__breadcrumb__item--current';
            } else if (isForeseen) {
                className += ' panel__breadcrumb__item--foreseen';
            }
            keywordSpan.className = className;
            keywordSpan.textContent = keyword;

            // 绑定点击事件
            if (isCurrent) {
                // 当前节点：不可点击
                keywordSpan.style.cursor = 'default';
            } else if (learningPathMode) {
                // 学习路径模式：点击任意一步跳转到对应步骤的学习概念
                keywordSpan.addEventListener('click', (function (index) {
                    return function () {
                        var item = learningPathItems[index];
                        if (item && learningPathId) {
                            AppEventBus.publish('LEARNING_CONCEPT_OPEN', {
                                keyword: item.keyword,
                                path_id: learningPathId,
                                item_id: item.id
                            });
                        }
                    };
                })(i));
            } else if (i < cursorIndex) {
                // 历史节点：点击进行时光回望
                keywordSpan.addEventListener('click', (function (index) {
                    return function () {
                        peekToIndex(index);
                    };
                })(i));
            } else if (isForeseen) {
                // 预见节点：点击跳回未来
                keywordSpan.addEventListener('click', (function (index) {
                    return function () {
                        jumpToFuture(index);
                    };
                })(i));
            }

            $breadcrumbElement.appendChild(keywordSpan);
        }
    }

    function renderLearningPathBreadcrumb() {
        var labelSpan = document.createElement('span');
        labelSpan.className = 'panel__breadcrumb__path-label';
        labelSpan.textContent = '学习路径';
        $breadcrumbElement.appendChild(labelSpan);

        for (var i = 0; i < learningPathItems.length; i++) {
            var item = learningPathItems[i];
            var isCurrent = (i === cursorIndex);
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'panel__breadcrumb__step' + (isCurrent ? ' panel__breadcrumb__step--current' : '');
            btn.title = item.keyword;
            if (isCurrent) {
                btn.setAttribute('aria-current', 'step');
                btn.disabled = true;
            }

            var indexSpan = document.createElement('span');
            indexSpan.className = 'panel__breadcrumb__step-index';
            indexSpan.textContent = String(i + 1);
            btn.appendChild(indexSpan);

            var textSpan = document.createElement('span');
            textSpan.className = 'panel__breadcrumb__step-text';
            textSpan.textContent = item.keyword;
            btn.appendChild(textSpan);

            if (!isCurrent) {
                btn.addEventListener('click', (function (pathItem) {
                    return function () {
                        AppEventBus.publish('LEARNING_CONCEPT_OPEN', {
                            keyword: pathItem.keyword,
                            path_id: learningPathId,
                            item_id: pathItem.id
                        });
                    };
                })(item));
            }

            $breadcrumbElement.appendChild(btn);
        }

        setTimeout(function () {
            var current = $breadcrumbElement.querySelector('.panel__breadcrumb__step--current');
            if (current && typeof current.scrollIntoView === 'function') {
                current.scrollIntoView({ block: 'nearest', inline: 'center' });
            }
        }, 0);
    }

    /**
     * 获取当前读头指向的概念
     *
     * @returns {string|null} 当前概念名称
     */
    function getCurrentKeyword() {
        if (cursorIndex < 0 || cursorIndex >= breadcrumbHistory.length) return null;
        return breadcrumbHistory[cursorIndex];
    }

    /**
     * 获取完整历史路径（用于调试或外部读取）
     *
     * @returns {Array<string>} 历史路径数组
     */
    function getHistory() {
        return breadcrumbHistory.slice();
    }

    /**
     * 获取当前读头位置
     *
     * @returns {number} 读头索引
     */
    function getCursorIndex() {
        return cursorIndex;
    }

    /**
     * 获取已确认的历史终点
     *
     * @returns {number} 确认点索引
     */
    function getCommittedIndex() {
        return committedIndex;
    }

    /**
     * 清空导航栈（时空跃迁/重置）
     */
    function clear() {
        exitLearningPathMode();
        breadcrumbHistory = [];
        cursorIndex = -1;
        committedIndex = -1;
        render();
    }

    /**
     * 进入学习路径模式：一次性铺出整条路径。
     * 这是只读导航模式，点击任意一步都是 LEARNING_CONCEPT_OPEN，
     * 不会往 history 栈里 push。
     *
     * @param {number} pathId - 路径 ID
     * @param {Array<{id:number, keyword:string, order_index:number}>} items - 步骤数组
     * @param {number} currentItemId - 当前高亮步骤的 item id
     */
    function setLearningPath(pathId, items, currentItemId) {
        if (!pathId || !Array.isArray(items) || items.length === 0) return;

        learningPathMode = true;
        learningPathId = pathId;
        learningPathItems = items.slice();

        breadcrumbHistory = items.map(function (it) { return it.keyword; });
        committedIndex = items.length - 1;

        cursorIndex = 0;
        for (var i = 0; i < items.length; i++) {
            if (parseInt(items[i].id, 10) === parseInt(currentItemId, 10)) {
                cursorIndex = i;
                break;
            }
        }

        if (window.AppDeepParseView) {
            window.AppDeepParseView.collapse();
        }
        if (window.AppChatUI) {
            window.AppChatUI.hide();
        }
        render();
    }

    function exitLearningPathMode() {
        learningPathMode = false;
        learningPathId = null;
        learningPathItems = [];
    }

    function isLearningPathMode() {
        return learningPathMode;
    }

    /**
     * 用一条完整链路还原面包屑（含末端 keyword）。
     * 与 resetWith 不同：resetWith 把面包屑重置为单节点；本方法一次性铺出整条历史。
     * 用于：用户从外部入口（搜索/分享链接）直接进入某概念，但后端检测到他之前在某条链路下访问过它，
     *      返回 restored_chain=true，前端需要把历史"还原"为那条链路。
     *
     * @param {Array<string>} chainWithCurrent - 完整链路（含末端自身），按时间顺序
     */
    function restoreFromChain(chainWithCurrent) {
        if (!Array.isArray(chainWithCurrent) || chainWithCurrent.length === 0) return;
        exitLearningPathMode();
        breadcrumbHistory = chainWithCurrent.slice();
        cursorIndex = breadcrumbHistory.length - 1;
        committedIndex = cursorIndex;
        if (window.AppDeepParseView) {
            window.AppDeepParseView.collapse();
        }
        if (window.AppChatUI) {
            window.AppChatUI.hide();
        }
        render();
    }

    /**
     * 重置并设置初始路径（时空跃迁后）
     *
     * @param {string} keyword - 新概念名称
     */
    function resetWith(keyword) {
        if (!keyword || typeof keyword !== 'string') return;
        exitLearningPathMode();
        breadcrumbHistory = [keyword.trim()];
        cursorIndex = 0;
        committedIndex = 0;
        // 重置面包屑时关闭深度解析和追问面板（旧概念内容不应残留到新概念）
        if (window.AppDeepParseView) {
            window.AppDeepParseView.collapse();
        }
        if (window.AppChatUI) {
            window.AppChatUI.hide();
        }
        render();
    }

    window.AppBreadcrumb = {
        init: init,
        push: push,
        peekToIndex: peekToIndex,
        jumpToFuture: jumpToFuture,
        render: render,
        getCurrentKeyword: getCurrentKeyword,
        getHistory: getHistory,
        getCursorIndex: getCursorIndex,
        getCommittedIndex: getCommittedIndex,
        clear: clear,
        resetWith: resetWith,
        restoreFromChain: restoreFromChain,
        setLearningPath: setLearningPath,
        isLearningPathMode: isLearningPathMode
    };

})();
