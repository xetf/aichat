/**
 * @module GraphDataAdapter
 * @description 把 /api/graph.php 响应转换为 echarts force layout 的 series 数据。
 *   - nodes:    [{ name, label, itemStyle, symbolSize, category, value: 度数 }]
 *   - links:    [{ source, target, lineStyle, symbol, value: type_label, label }]
 *   - categories: 由启用的关系类型生成（用于 legend，可选）
 *
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies 无（纯函数）
 */
(function () {
    'use strict';

    /**
     * 主转换函数
     *
     * @param {Object} data        API 返回 data 对象 { nodes, relations, types }
     * @param {Object} [options]   渲染选项 { hideEdgeLabel, prunedNodeKeywords }
     * @returns {{ nodes: Array, links: Array, categories: Array, typeMap: Object }}
     */
    function toEcharts(data, options) {
        options = options || {};
        var hideEdgeLabel = !!options.hideEdgeLabel;
        var prunedSet = options.prunedNodeKeywords ? new Set(options.prunedNodeKeywords) : null;

        var typeMap = {};
        (data.types || []).forEach(function (t) { typeMap[t.type_key] = t; });

        // ---- 度数统计（用于 symbolSize / 字号）----
        var degreeMap = {};
        (data.relations || []).forEach(function (r) {
            degreeMap[r.source] = (degreeMap[r.source] || 0) + 1;
            degreeMap[r.target] = (degreeMap[r.target] || 0) + 1;
        });

        // ---- 节点 ----
        var nodes = (data.nodes || []).map(function (n) {
            if (prunedSet && !prunedSet.has(n.keyword)) return null;
            var deg = degreeMap[n.keyword] || 0;
            var fontSize = nodeFontSize(deg);
            return {
                name: n.keyword,
                value: deg,
                symbolSize: 8 + Math.min(deg * 2, 28), // 8~36
                label: {
                    show: true,
                    fontSize: fontSize,
                    fontWeight: 600,
                    // 暖白主色 + 深色描边阴影，确保在蓝色节点周围/紫黑底色上都清晰可读
                    color: '#fff5d8',
                    textBorderColor: 'rgba(0, 0, 0, 0.85)',
                    textBorderWidth: 3,
                    textShadowColor: 'rgba(0, 0, 0, 0.6)',
                    textShadowBlur: 4,
                    fontFamily: 'Segoe UI, PingFang SC, Microsoft YaHei, sans-serif'
                },
                itemStyle: {
                    color: '#4fc3f7',
                    opacity: 0.75
                },
                emphasis: {
                    label: {
                        fontSize: fontSize + 4,
                        color: '#ffd766',
                        textBorderColor: 'rgba(0, 0, 0, 0.9)',
                        textBorderWidth: 3,
                        textShadowColor: '#ff9800',
                        textShadowBlur: 14
                    },
                    itemStyle: { color: '#ffb74d', opacity: 1 }
                },
                _explanation: n.explanation || ''
            };
        }).filter(Boolean);

        // ---- 边 ----
        var links = (data.relations || []).map(function (r) {
            if (prunedSet && (!prunedSet.has(r.source) || !prunedSet.has(r.target))) return null;
            var t = typeMap[r.type] || {};
            var directed = (typeof t.is_directed === 'number') ? t.is_directed === 1 : true;
            var color = t.color || '#888';
            var dash = lineStyleToDash(t.line_style);

            return {
                source: r.source,
                target: r.target,
                value: t.label || r.type,
                lineStyle: {
                    color: color,
                    type: dash,
                    width: 1 + (Number(r.confidence) || 0) * 1.5,  // 1~2.5
                    opacity: 0.6,
                    curveness: 0.1
                },
                label: {
                    show: !hideEdgeLabel,
                    formatter: t.label || r.type,
                    fontSize: 14,
                    fontWeight: 600,
                    color: '#f0e8d4',
                    backgroundColor: 'rgba(20, 20, 35, 0.88)',
                    borderColor: 'rgba(196, 181, 224, 0.35)',
                    borderWidth: 1,
                    padding: [4, 8],
                    borderRadius: 4
                },
                symbol: directed ? ['none', 'arrow'] : ['none', 'none'],
                symbolSize: directed ? [8, 8] : [0, 0],
                _meta: {
                    type:        r.type,
                    label:       t.label || r.type,
                    confidence:  r.confidence,
                    description: r.description || ''
                }
            };
        }).filter(Boolean);

        // ---- 分类（legend 用）----
        var categories = (data.types || []).map(function (t) {
            return {
                name: t.label,
                itemStyle: { color: t.color }
            };
        });

        return {
            nodes: nodes,
            links: links,
            categories: categories,
            typeMap: typeMap
        };
    }

    function nodeFontSize(degree) {
        if (degree >= 8) return 18;
        if (degree >= 4) return 15;
        if (degree >= 2) return 13;
        return 11;
    }

    function lineStyleToDash(style) {
        if (style === 'dashed') return 'dashed';
        if (style === 'dotted') return 'dotted';
        return 'solid';
    }

    window.AppGraphDataAdapter = {
        toEcharts: toEcharts
    };
})();
