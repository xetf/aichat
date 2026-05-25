/**
 * @module SearchView
 * @description 全文搜索 UI 视图。负责搜索下拉面板的 DOM 创建、结果渲染、高亮匹配、键盘导航。
 *              挂载于控制台输入框上方，输入时实时显示搜索建议。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies event-bus.js, api-client.js, console-view.js
 */
(function () {
    'use strict';

    /** @type {HTMLElement|null} 搜索下拉面板 */
    var _dropdown = null;

    /** @type {HTMLElement|null} 结果列表容器 */
    var _listEl = null;

    /** @type {HTMLElement|null} 头部统计区 */
    var _headerEl = null;

    /** @type {number|null} 防抖定时器 */
    var _debounceTimer = null;

    /** @type {number} 搜索防抖延迟（毫秒） */
    var DEBOUNCE_MS = 250;

    /** @type {number} 最小触发搜索的字符数 */
    var MIN_QUERY_LENGTH = 2;

    /** @type {Array} 当前搜索结果 */
    var _currentResults = [];

    /** @type {string} 当前搜索关键词 */
    var _currentQuery = '';

    /** @type {number} 当前键盘导航索引 (-1 表示无选中) */
    var _activeIndex = -1;

    /** @type {boolean} 是否正在加载 */
    var _isLoading = false;

    /**
     * 初始化搜索视图
     * 创建下拉面板并绑定事件
     */
    function init() {
        createDropdown();
        bindInputEvents();
        bindGlobalEvents();
    }

    /**
     * 创建搜索下拉面板 DOM
     * 直接挂载到 body 上，通过 JS 动态定位到输入框上方，避免与 fixed 定位的控制台冲突
     */
    function createDropdown() {
        var inputEl = document.getElementById('console-input');
        if (!inputEl) return;

        // 创建下拉面板（直接挂到 body）
        _dropdown = document.createElement('div');
        _dropdown.className = 'search-dropdown';
        _dropdown.id = 'search-dropdown';
        _dropdown.innerHTML =
            '<div class="search-dropdown__header">' +
                '<span class="search-dropdown__label">全文搜索</span>' +
                '<span id="search-count" class="search-dropdown__count">0 条</span>' +
            '</div>' +
            '<ul id="search-list" class="search-dropdown__list"></ul>';

        document.body.appendChild(_dropdown);

        _listEl = document.getElementById('search-list');
        _headerEl = document.querySelector('.search-dropdown__header');
    }

    /**
     * 定位下拉面板到输入框正上方
     */
    function positionDropdown() {
        var inputEl = document.getElementById('console-input');
        if (!_dropdown || !inputEl) return;

        var rect = inputEl.getBoundingClientRect();
        // 面板宽度与输入框对齐，但不小于 300px
        var panelWidth = Math.max(rect.width, 300);
        // 水平居中对齐输入框
        var left = rect.left + (rect.width - panelWidth) / 2;
        // 防止左溢出
        if (left < 8) left = 8;
        // 防止右溢出
        if (left + panelWidth > window.innerWidth - 8) {
            left = window.innerWidth - panelWidth - 8;
        }

        _dropdown.style.left = left + 'px';
        _dropdown.style.width = panelWidth + 'px';
        _dropdown.style.bottom = (window.innerHeight - rect.top + 8) + 'px';
    }

    /**
     * 绑定输入框事件：输入监听 + 键盘导航
     */
    function bindInputEvents() {
        var inputEl = document.getElementById('console-input');
        if (!inputEl) return;

        // 实时搜索（带防抖）
        inputEl.addEventListener('input', function (e) {
            var query = e.target.value.trim();

            if (query.length < MIN_QUERY_LENGTH) {
                hideDropdown();
                return;
            }

            performSearch(query);
        });

        // 键盘导航
        inputEl.addEventListener('keydown', function (e) {
            if (!_dropdown || !_dropdown.classList.contains('search-dropdown--visible')) return;

            switch (e.key) {
                case 'ArrowDown':
                    e.preventDefault();
                    e.stopPropagation();
                    navigateResult(1);
                    break;
                case 'ArrowUp':
                    e.preventDefault();
                    e.stopPropagation();
                    navigateResult(-1);
                    break;
                case 'Enter':
                    e.preventDefault();
                    e.stopPropagation();
                    selectActiveResult();
                    break;
                case 'Escape':
                    e.preventDefault();
                    hideDropdown();
                    break;
            }
        });
    }

    /**
     * 绑定全局点击事件：点击外部关闭下拉
     */
    function bindGlobalEvents() {
        document.addEventListener('click', function (e) {
            if (_dropdown && !_dropdown.contains(e.target)) {
                var inputEl = document.getElementById('console-input');
                if (inputEl && !inputEl.contains(e.target)) {
                    hideDropdown();
                }
            }
        });
    }

    /**
     * 执行搜索（带防抖）
     *
     * @param {string} query - 搜索关键词
     */
    function performSearch(query) {
        _currentQuery = query;
        _activeIndex = -1;

        // 清除之前的定时器
        if (_debounceTimer !== null) {
            clearTimeout(_debounceTimer);
            _debounceTimer = null;
        }

        // 显示加载状态
        showLoading();

        // 防抖执行
        _debounceTimer = setTimeout(function () {
            _debounceTimer = null;
            doSearch(query);
        }, DEBOUNCE_MS);
    }

    /**
     * 取消进行中的搜索（防抖定时器或加载请求）
     * 用于回车确认、下拉框关闭等场景，防止延迟回调复活面板
     */
    function cancelPendingSearch() {
        if (_debounceTimer !== null) {
            clearTimeout(_debounceTimer);
            _debounceTimer = null;
        }
        _isLoading = false;
    }

    /**
     * 执行实际搜索请求
     *
     * @param {string} query - 搜索关键词
     */
    function doSearch(query) {
        _isLoading = true;

        window.AppAPI.search(query).then(function (data) {
            _isLoading = false;
            
            if (!data || !data.results) {
                showEmpty('无结果');
                return;
            }

            _currentResults = data.results;
            renderResults(data);
        }).catch(function (err) {
            _isLoading = false;
            console.warn('[SearchView] 搜索失败:', err.message || err);
            showEmpty('搜索出错，请重试');
        });
    }

    /**
     * 渲染搜索结果列表
     *
     * @param {Object} data - 搜索响应数据
     */
    function renderResults(data) {
        if (!_listEl || !_dropdown) return;

        var results = data.results || [];
        var total = data.total || 0;

        // 更新头部计数
        var countEl = document.getElementById('search-count');
        if (countEl) {
            countEl.textContent = total + ' 条结果';
        }

        // 无结果
        if (results.length === 0) {
            showEmpty('未找到「' + escapeHtml(_currentQuery) + '」相关内容');
            return;
        }

        // 生成结果 HTML
        var html = '';
        for (var i = 0; i < results.length; i++) {
            var item = results[i];
            var tagsHtml = buildTagsHtml(item.matched_fields || []);
            var snippetHtml = item.snippet ? highlightKeyword(escapeHtml(item.snippet), _currentQuery) : '';

            html += '<li class="search-result-item" data-keyword="' + escapeHtml(item.keyword) + '" data-index="' + i + '">' +
                '<div class="search-result-item__keyword">' +
                    escapeHtml(item.keyword) +
                    tagsHtml +
                '</div>' +
                (snippetHtml ? '<div class="search-result-item__snippet">' + snippetHtml + '</div>' : '') +
            '</li>';
        }

        _listEl.innerHTML = html;

        // 绑定结果项点击事件
        bindResultClickEvents();

        // 显示面板
        showDropdown();
    }

    /**
     * 构建匹配类型标签 HTML
     *
     * @param {string[]} fields - 匹配的字段数组
     * @returns {string} 标签HTML
     */
    function buildTagsHtml(fields) {
        var tags = '';
        
        if (fields.indexOf('keyword') !== -1) {
            tags += '<span class="search-result-item__tag search-result-item__tag--keyword">名称</span>';
        }
        if (fields.indexOf('content') !== -1 || fields.indexOf('deep_content') !== -1) {
            tags += '<span class="search-result-item__tag search-result-item__tag--content">内容</span>';
        }

        return tags;
    }

    /**
     * 高亮关键词
     *
     * @param {string} text - 原始文本（已转义）
     * @param {string} keyword - 关键词
     * @returns {string} 带高亮标记的HTML
     */
    function highlightKeyword(text, keyword) {
        if (!text || !keyword) return text;

        // 转义特殊正则字符
        var escaped = keyword.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
        var regex = new RegExp('(' + escaped + ')', 'gi');

        return text.replace(regex, '<span class="search-highlight">$1</span>');
    }

    /**
     * HTML 转义
     *
     * @param {string} str - 原始字符串
     * @returns {string} 转义后字符串
     */
    function escapeHtml(str) {
        var div = document.createElement('div');
        div.appendChild(document.createTextNode(str));
        return div.innerHTML;
    }

    /**
     * 绑定结果项点击事件
     */
    function bindResultClickEvents() {
        if (!_listEl) return;

        var items = _listEl.querySelectorAll('.search-result-item');
        items.forEach(function (item) {
            item.addEventListener('click', function () {
                var keyword = this.getAttribute('data-keyword');
                if (keyword) {
                    selectResult(keyword);
                }
            });

            item.addEventListener('mouseenter', function () {
                setActiveItem(parseInt(this.getAttribute('data-index'), 10));
            });
        });
    }

    /**
     * 键盘导航
     *
     * @param {number} direction - 方向: 1(下) / -1(上)
     */
    function navigateResult(direction) {
        var totalItems = _currentResults.length;
        if (totalItems === 0) return;

        var newIndex = _activeIndex + direction;
        if (newIndex < -1) newIndex = totalItems - 1;
        if (newIndex >= totalItems) newIndex = -1;

        setActiveItem(newIndex);

        // 滚动到可见区域
        if (_listEl && newIndex >= 0) {
            var activeEl = _listEl.querySelector('.search-result-item--active');
            if (activeEl) {
                activeEl.scrollIntoView({ block: 'nearest' });
            }
        }
    }

    /**
     * 设置当前活动项
     *
     * @param {number} index - 索引
     */
    function setActiveItem(index) {
        _activeIndex = index;

        // 移除旧的 active 类
        if (_listEl) {
            var prevActive = _listEl.querySelector('.search-result-item--active');
            if (prevActive) prevActive.classList.remove('search-result-item--active');
        }

        // 添加新的 active 类
        if (index >= 0 && _listEl) {
            var newActive = _listEl.querySelector('[data-index="' + index + '"]');
            if (newActive) newActive.classList.add('search-result-item--active');
        }
    }

    /**
     * 选中当前活动结果
     */
    function selectActiveResult() {
        if (_activeIndex >= 0 && _currentResults[_activeIndex]) {
            selectResult(_currentResults[_activeIndex].keyword);
        } else if (_currentQuery) {
            // 如果没有选中的项目，直接用输入的关键词搜索概念
            selectResult(_currentQuery);
        }
    }

    /**
     * 选择某个搜索结果
     *
     * @param {string} keyword - 选中的概念名称
     */
    function selectResult(keyword) {
        hideDropdown();
        AppConsoleView.clearInput();

        // 发布搜索选择事件
        AppEventBus.publish('CONSOLE_SEARCH', { keyword: keyword });
    }

    // ---- 面板显示/隐藏控制 ----

    /**
     * 显示下拉面板
     */
    function showDropdown() {
        if (!_dropdown) return;
        positionDropdown();
        _dropdown.classList.add('search-dropdown--visible');
    }

    /**
     * 隐藏下拉面板
     * 同时取消进行中的搜索，防止防抖定时器延迟复活面板
     */
    function hideDropdown() {
        if (!_dropdown) return;
        cancelPendingSearch();
        _dropdown.classList.remove('search-dropdown--visible');
        _activeIndex = -1;
        _currentResults = [];
    }

    /**
     * 显示加载状态
     */
    function showLoading() {
        if (!_listEl || !_dropdown) return;

        _listEl.innerHTML =
            '<li class="search-dropdown__loading">正在搜索...</li>';

        var countEl = document.getElementById('search-count');
        if (countEl) countEl.textContent = '搜索中...';

        showDropdown();
    }

    /**
     * 显示空状态（无结果时显示引导按钮）
     *
     * @param {string} message - 提示信息
     */
    function showEmpty(message) {
        if (!_listEl || !_dropdown) return;

        var isNoResult = message && message.indexOf('未找到') !== -1;

        _listEl.innerHTML =
            '<li class="search-dropdown__empty">' +
                '<div class="search-dropdown__empty-icon">&#128269;</div>' +
                '<div class="search-dropdown__empty-msg">' + escapeHtml(message || '无搜索结果') + '</div>' +
                (isNoResult
                    ? '<button class="search-dropdown__deep-btn" id="search-deep-btn" type="button">' +
                        '<span class="search-dropdown__deep-btn-icon">&#128640;</span>' +
                        '进行深度搜索' +
                      '</button>'
                    : ''
                ) +
            '</li>';

        // 绑定深度搜索按钮事件
        if (isNoResult) {
            var deepBtn = document.getElementById('search-deep-btn');
            if (deepBtn) {
                deepBtn.addEventListener('click', function () {
                    handleDeepSearch();
                });
            }
        }

        var countEl = document.getElementById('search-count');
        if (countEl) countEl.textContent = '0 条';

        showDropdown();
    }

    /**
     * 处理深度搜索点击
     * 将搜索词填入概念输入框，关闭下拉面板，触发概念探索
     */
    function handleDeepSearch() {
        if (!_currentQuery) return;
        hideDropdown();

        var keyword = _currentQuery;

        // 填入底部输入框并触发搜索
        AppEventBus.publish('CONSOLE_SEARCH', { keyword: keyword });
    }

    window.SearchView = {
        init: init,
        showDropdown: showDropdown,
        hideDropdown: hideDropdown
    };

})();
