/**
 * @module StarfieldNodeManager
 * @description 节点管理器。动态新增/删除/更新星空节点，节点坐标计算。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies config.js, event-bus.js, starfield-renderer.js
 * 
 * @example
 * AppNodeManager.addConceptNode('资本');
 */
(function () {
    'use strict';

    /** @type {Set<string>} 已渲染的概念节点集合，防止重复添加 */
    var renderedNodes = new Set();

    /**
     * 添加概念节点到星空
     * 如果节点已存在则跳过，避免重复
     * 
     * @param {string} keyword - 概念名称
     * 
     * @example
     * AppNodeManager.addConceptNode('资本');
     */
    function addConceptNode(keyword) {
        if (!keyword || typeof keyword !== 'string') return;

        var trimmedKeyword = keyword.trim();
        if (renderedNodes.has(trimmedKeyword)) {
            return;
        }

        renderedNodes.add(trimmedKeyword);
        AppStarfieldRenderer.addNode(trimmedKeyword);
    }

    /**
     * 批量添加概念节点到星空
     * 
     * @param {Array<string>} keywords - 概念名称数组
     * 
     * @example
     * AppNodeManager.addMultipleConceptNodes(['资本', '货币', '劳动']);
     */
    function addMultipleConceptNodes(keywords) {
        if (!Array.isArray(keywords)) return;

        keywords.forEach(function (keyword) {
            addConceptNode(keyword);
        });
    }

    /**
     * 重置星空中的所有节点（全量替换）
     * 清空已渲染节点集合，重新渲染指定列表，然后聚焦到视口中心
     * 【核心修复】这是解决"DB数据不显示"问题的关键方法
     * 
     * @param {Array<string>} keywords - 新概念完整列表
     */
    function resetNodes(keywords) {
        // 完全清空去重集合
        renderedNodes.clear();

        // 重新填充新关键词（自动去重）
        if (Array.isArray(keywords)) {
            keywords.forEach(function (keyword) {
                if (keyword && typeof keyword === 'string') {
                    renderedNodes.add(keyword.trim());
                }
            });
        }

        // 全量重绘ECharts图表（使用 notMerge 策略清除旧数据）
        AppStarfieldRenderer.renderNodes(renderedNodesArray());

        // 力导向布局完成后将所有节点归位到视口中心
        setTimeout(function () {
            AppStarfieldRenderer.focusCenter();
        }, 300);
    }

    /**
     * 获取已渲染节点集合的数组形式
     * 
     * @returns {string[]} 已渲染概念名称数组
     */
    function renderedNodesArray() {
        return Array.from(renderedNodes);
    }

    /**
     * 检查指定概念是否已在星空中
     * 
     * @param {string} keyword - 概念名称
     * @returns {boolean} 是否已渲染
     */
    function hasNode(keyword) {
        return renderedNodes.has(keyword);
    }

    /**
     * 获取已渲染节点数量
     * 
     * @returns {number} 节点数量
     */
    function getNodeCount() {
        return renderedNodes.size;
    }

    window.AppNodeManager = {
        addConceptNode: addConceptNode,
        addMultipleConceptNodes: addMultipleConceptNodes,
        resetNodes: resetNodes,
        hasNode: hasNode,
        getNodeCount: getNodeCount,
        renderedNodesArray: renderedNodesArray
    };

})();
