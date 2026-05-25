/**
 * @module PanelContent
 * @description 面板内容渲染。概念名称、基础释义、分支按钮的DOM生成与更新。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies event-bus.js, panel-breadcrumb.js
 * 
 * @example
 * AppPanelContent.renderConcept(data);
 */
(function () {
    'use strict';

    /** @type {HTMLElement|null} 概念标题DOM */
    var $titleElement = null;

    /** @type {HTMLElement|null} 概念释义DOM */
    var $contentElement = null;

    /** @type {HTMLElement|null} 分支按钮容器DOM */
    var $branchesElement = null;

    /**
     * 初始化内容渲染模块
     * 获取所有DOM引用
     */
    function init() {
        $titleElement = document.querySelector('.panel__body__title');
        $contentElement = document.querySelector('.panel__body__content');
        $branchesElement = document.querySelector('.panel__footer__branches');
    }

    /**
     * 渲染概念面板内容
     * 包括标题、基础释义、分支按钮
     * 
     * @param {Object} conceptData - 概念数据对象
     * @param {string} conceptData.keyword - 概念名称
     * @param {string} conceptData.base_explanation - 基础释义
     * @param {Array<Object>} conceptData.branches - 分支方向数组
     * 
     * @example
     * AppPanelContent.renderConcept({ keyword: '商品', base_explanation: '...', branches: [...] });
     */
    function renderConcept(conceptData) {
        if (!conceptData) return;

        renderRestoredBanner(conceptData);
        renderTitle(conceptData.keyword);
        renderExplanation(conceptData.base_explanation);
        renderBranchButtons(conceptData.branches || []);
    }

    /**
     * 渲染"已恢复路径"banner。仅当后端响应 restored_chain=true 且 chain 非空时显示。
     * 重置按钮：清空当前路径、以 fresh=true 重新 explore 同一关键词，避免再次恢复。
     *
     * @param {Object} conceptData
     */
    function renderRestoredBanner(conceptData) {
        if (!$titleElement) return;
        var panelBody = $titleElement.parentNode;
        if (!panelBody) return;

        // 移除旧 banner
        var existing = panelBody.querySelector('.panel__body__restored-banner');
        if (existing) existing.parentNode.removeChild(existing);

        var restored = !!(conceptData && conceptData.restored_chain);
        var chain = (conceptData && Array.isArray(conceptData.chain)) ? conceptData.chain : [];
        if (!restored || chain.length === 0) return;

        var keyword = conceptData.keyword;
        var pathText = chain.concat([keyword]).join(' → ');

        var banner = document.createElement('div');
        banner.className = 'panel__body__restored-banner';
        banner.innerHTML =
            '<span class="panel__body__restored-banner__icon">↺</span>' +
            '<span class="panel__body__restored-banner__text">已恢复上次探索路径：' + escapeHtml(pathText) + '</span>' +
            '<button type="button" class="panel__body__restored-banner__reset">重置</button>';

        var resetBtn = banner.querySelector('.panel__body__restored-banner__reset');
        resetBtn.addEventListener('click', function () {
            if (window.AppBreadcrumb) {
                window.AppBreadcrumb.clear();
            }
            if (window.AppExplore && typeof window.AppExplore.show === 'function') {
                window.AppExplore.show(keyword, 'search', { fresh: true });
            }
        });

        // 插入到标题之前
        panelBody.insertBefore(banner, $titleElement);
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    /**
     * 渲染概念标题
     * 
     * @param {string} keyword - 概念名称
     */
    function renderTitle(keyword) {
        if ($titleElement) {
            $titleElement.textContent = keyword;
        }
    }

    /**
     * 渲染基础释义文字
     * 
     * @param {string} explanation - 释义文本
     */
    function renderExplanation(explanation) {
        if ($contentElement) {
            $contentElement.textContent = explanation || '暂无释义数据';
        }
    }

    /**
     * 渲染分支方向按钮
     * 每个分支生成一个药丸状按钮，包含方向名和简要原因
     * 
     * @param {Array<Object>} branches - 分支数据数组
     */
    function renderBranchButtons(branches) {
        if (!$branchesElement) return;

        // 强制清除所有残留的 tooltip（它们被 append 到 body，innerHTML='' 不会自动清理）
        var orphanedTooltips = document.querySelectorAll('.branch-tooltip');
        for (var t = 0; t < orphanedTooltips.length; t++) {
            orphanedTooltips[t].remove();
        }

        $branchesElement.innerHTML = '';

        if (branches.length === 0) {
            $branchesElement.innerHTML = '<span style="color: var(--text-muted); font-size: var(--font-size-sm);">暂无分支方向</span>';
            return;
        }

        for (var i = 0; i < branches.length; i++) {
            var branch = branches[i];
            var btn = createBranchButton(branch, i);
            $branchesElement.appendChild(btn);
        }
    }

    /**
     * 创建单个分支按钮DOM元素
     * 
     * @param {Object} branch - 分支数据
     * @param {number} index - 按钮索引
     * @returns {HTMLElement} 分支按钮DOM
     */
    function createBranchButton(branch, index) {
        var btn = document.createElement('button');
        btn.className = 'panel__branch-btn';
        btn.setAttribute('data-branch-index', index);

        // 方向名 + 箭头
        var directionSpan = document.createElement('span');
        directionSpan.innerHTML = '<span class="panel__branch-btn__arrow">&#10140;</span> ' + escapeHtml(branch.direction_name);
        btn.appendChild(directionSpan);

        // 原因简述
        if (branch.reason) {
            var reasonSpan = document.createElement('span');
            reasonSpan.className = 'panel__branch-btn__reason';
            reasonSpan.textContent = branch.reason;
            // 绑定 JS tooltip（脱离 .panel overflow:hidden 裁剪）
            bindReasonTooltip(reasonSpan, branch.reason);
            btn.appendChild(reasonSpan);
        }

        // 绑定点击事件
        btn.addEventListener('click', function () {
            // 学习路径专属分支：带 path_id + item_id，跳到下一步学习概念
            if (branch.scope === 'learning_path' && branch.path_id && branch.item_id) {
                AppEventBus.publish('LEARNING_CONCEPT_OPEN', {
                    keyword: branch.next_keyword,
                    path_id: branch.path_id,
                    item_id: branch.item_id
                });
                return;
            }

            AppEventBus.publish('BRANCH_CLICKED', {
                currentKeyword: AppBreadcrumb.getCurrentKeyword(),
                nextKeyword: branch.next_keyword,
                branch: branch
            });
        });

        return btn;
    }

    /**
     * 为分支原因文字绑定 hover tooltip
     * 使用 position:fixed 的 DOM 元素，脱离 .panel 的 overflow:hidden 裁剪
     *
     * @param {HTMLElement} el - 原因文字 span
     * @param {string} text - 完整说明文本
     */
    function bindReasonTooltip(el, text) {
        var tooltip = null;
        var targetEl = el;

        function getBtn() {
            // 延迟获取父按钮，因为 bindReasonTooltip 在 appendChild 之前调用
            return targetEl.closest('.panel__branch-btn');
        }

        function showTooltip() {
            if (tooltip) return;

            tooltip = document.createElement('div');
            tooltip.className = 'branch-tooltip';
            tooltip.textContent = text;
            document.body.appendChild(tooltip);

            // 计算位置：在文字上方居中
            var rect = targetEl.getBoundingClientRect();
            var tipW = tooltip.offsetWidth;
            var tipH = tooltip.offsetHeight;
            var left = rect.left + rect.width / 2 - tipW / 2;
            var top = rect.top - tipH - 10; // 上方 10px 间距

            // 边界保护：不超出视口左右
            left = Math.max(8, Math.min(left, window.innerWidth - tipW - 8));
            // 如果上方空间不够，放到下方
            if (top < 8) {
                top = rect.bottom + 10;
                tooltip.classList.add('branch-tooltip--below');
            }

            tooltip.style.left = left + 'px';
            tooltip.style.top = top + 'px';

            // 启动全局鼠标移动检测，作为 mouseleave 的兜底保险
            document.addEventListener('mousemove', onDocumentMouseMove);
        }

        function hideTooltip() {
            if (tooltip) {
                tooltip.remove();
                tooltip = null;
            }
            document.removeEventListener('mousemove', onDocumentMouseMove);
        }

        function onDocumentMouseMove(e) {
            if (!tooltip) return;
            // pointer-events:none 使 tooltip 穿透鼠标事件，
            // e.target 实际上是 tooltip 下方的元素
            var btn = getBtn();
            var inBtn = btn && btn.contains(e.target);
            if (!inBtn) {
                hideTooltip();
            }
        }

        // 绑定到原因文字上
        el.addEventListener('mouseenter', showTooltip);
        el.addEventListener('mouseleave', hideTooltip);

        // 同时绑定到父按钮（每次 mousemove 时重新查找，兼容延迟 append）
        // 用 capture 阶段确保在子元素之前触发
    }

    /**
     * HTML转义函数，防止XSS
     *
     * @param {string} text - 原始文本
     * @returns {string} 转义后的文本
     */
    function escapeHtml(text) {
        var div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    window.AppPanelContent = {
        init: init,
        renderConcept: renderConcept,
        renderTitle: renderTitle,
        renderExplanation: renderExplanation,
        renderBranchButtons: renderBranchButtons
    };

})();
