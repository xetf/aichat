/**
 * @module GraphView
 * @description 概念图谱视图主控（独立页面 graph.php 入口）。
 *   - DOMContentLoaded 时直接 init ECharts、调用 /api/graph.php、渲染
 *   - 接受 GraphFilters 的回调进行 reload
 *   - D5 性能剪枝：节点>200 取 top-degree 200;边>500 隐藏 label
 *
 *   架构变更（v2）：从原"单页内 VIEW_CHANGED 事件切换"改为"独立页面"，
 *   彻底规避 ECharts 在 visibility:hidden 父级里的渲染状态机异常。
 *
 * @author Marx-Nexus Team
 * @version 2.0.0
 * @dependencies echarts, graph-data-adapter, graph-interaction, graph-filters
 */
(function () {
    'use strict';

    var GRAPH_API = (window.AppConfig && window.AppConfig.API_BASE_URL ? AppConfig.API_BASE_URL : '/api') + '/graph.php';

    /** 性能阈值（与 SPEC §D5 对齐） */
    var PRUNE_NODE_LIMIT = 200;
    var HIDE_LABEL_EDGE_LIMIT = 500;

    var chart = null;
    var loaded = false;
    var loading = false;
    var statsEl = null;

    /**
     * 初始化：仅在 graph.php 页面调用。
     * 直接启动数据加载与渲染，不再依赖事件总线。
     */
    function init() {
        var el = document.getElementById('graph-container');
        if (!el) return; // 非 graph 页则跳过
        loadAndRender(null);
    }

    // -----------------------------------------------------------------
    // 数据加载 + 渲染
    // -----------------------------------------------------------------

    function loadAndRender(filters) {
        if (loading) return;
        loading = true;
        showLoading();
        removeOverlay('graph-empty');
        removeOverlay('graph-error');

        var url = buildUrl(filters);
        fetch(url, {
            method: 'GET',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json' }
        }).then(function (resp) {
            return resp.json().then(function (json) { return { ok: resp.ok, json: json }; });
        }).then(function (res) {
            loading = false;
            hideLoading();
            if (!res.ok || !res.json || !res.json.success) {
                var msg = res.json && res.json.message ? res.json.message : '加载图谱失败';
                showError(msg);
                return;
            }
            var data = res.json.data || {};
            if (!Array.isArray(data.relations) || data.relations.length === 0) {
                renderStats(data.stats || {});
                showEmpty();
                ensureChart();
                chart.setOption({ series: [{ data: [], links: [] }] }, { notMerge: true });
                if (!filters) initFiltersOnce(data);
                loaded = true;
                return;
            }

            // ---- D5 性能剪枝 ----
            var pruning = computePruning(data);
            var hideEdgeLabel = data.relations.length > HIDE_LABEL_EDGE_LIMIT;

            var ec = AppGraphDataAdapter.toEcharts(data, {
                hideEdgeLabel:        hideEdgeLabel,
                prunedNodeKeywords:   pruning.keptKeywords
            });

            ensureChart();
            chart.setOption({
                series: [{
                    type: 'graph',
                    layout: 'force',
                    roam: true,
                    draggable: true,
                    label: { show: true },
                    force: {
                        repulsion: 360,
                        edgeLength: [60, 140],
                        gravity: 0.08,
                        friction: 0.12,
                        layoutAnimation: true
                    },
                    edgeSymbol: ['none', 'arrow'],
                    edgeSymbolSize: 8,
                    emphasis: {
                        focus: 'adjacency',
                        lineStyle: { width: 3, opacity: 1 }
                    },
                    blur: {
                        itemStyle: { opacity: 0.1 },
                        label:    { opacity: 0.1 },
                        lineStyle: { opacity: 0.05 }
                    },
                    data:  ec.nodes,
                    links: ec.links
                }]
            }, { notMerge: true });

            AppGraphInteraction.bind(chart);

            // 强制一帧后 resize：ECharts 首次 setOption 可能因容器尺寸未稳定而画布为空。
            // 即使 visibility 已 visible，某些浏览器也需要一次 resize 触发才真正绘制。
            requestAnimationFrame(function () {
                if (chart) chart.resize();
            });

            renderStats({
                node_count:       ec.nodes.length,
                relation_count:   ec.links.length,
                pruned_from:      pruning.totalNodeCount,
                hide_label:       hideEdgeLabel,
                isolated_by_user: data.stats && data.stats.isolated_by_user
            });

            if (!filters) {
                initFiltersOnce(data);
            } else if (window.AppGraphFilters && data.stats && data.stats.relation_count_by_type) {
                AppGraphFilters.updateTypeCounts(data.stats.relation_count_by_type);
            }
            loaded = true;
        }).catch(function (err) {
            loading = false;
            hideLoading();
            showError(err && err.message ? err.message : '网络错误');
        });
    }

    function buildUrl(filters) {
        var qs = [];
        if (filters && typeof filters.min_confidence === 'number') {
            qs.push('min_confidence=' + encodeURIComponent(filters.min_confidence));
        }
        if (filters && Array.isArray(filters.types) && filters.types.length > 0) {
            qs.push('types=' + encodeURIComponent(filters.types.join(',')));
        }
        return GRAPH_API + (qs.length ? '?' + qs.join('&') : '');
    }

    function initFiltersOnce(data) {
        if (!window.AppGraphFilters) return;
        AppGraphFilters.init({
            types:         data.types || [],
            typeCounts:    (data.stats && data.stats.relation_count_by_type) || {},
            minConfidence: (data.stats && typeof data.stats.min_confidence === 'number') ? data.stats.min_confidence : 0.5,
            onApply: function (f) {
                loadAndRender(f);
            }
        });
    }

    // -----------------------------------------------------------------
    // 图表实例
    // -----------------------------------------------------------------

    function ensureChart() {
        if (chart) return chart;
        var el = document.getElementById('graph-container');
        if (!el || typeof echarts === 'undefined') return null;
        chart = echarts.init(el);

        // 容器尺寸变化自动重绘（visibility / layout / 缩放等场景）
        // 这是解决"ECharts init 后画布不显示，需要 DevTools 选中才出现"的关键：
        // visibility 切换不会触发 window resize，但 ResizeObserver 会响应。
        if (typeof ResizeObserver !== 'undefined') {
            var ro = new ResizeObserver(function () {
                if (chart) chart.resize();
            });
            ro.observe(el);
        }

        chart.setOption({
            tooltip: {
                show: true,
                confine: true,
                backgroundColor: 'rgba(20,20,35,0.9)',
                borderColor: 'rgba(196,181,224,0.3)',
                textStyle: { color: '#c4b5e0', fontSize: 12 },
                formatter: function (params) {
                    if (params.dataType === 'node') {
                        var d = params.data || {};
                        var exp = d._explanation ? '<div style="max-width:240px; color:#888; font-size:11px; margin-top:4px;">' + escapeHtml(d._explanation).slice(0, 100) + '…</div>' : '';
                        return '<strong>' + escapeHtml(d.name) + '</strong>' +
                               '<div style="font-size:11px; color:#888;">度数 ' + (d.value || 0) + '</div>' + exp;
                    }
                    if (params.dataType === 'edge') {
                        var m = (params.data && params.data._meta) || {};
                        return '<strong>' + escapeHtml(params.data.source) + ' → ' + escapeHtml(params.data.target) + '</strong>' +
                               '<div>类型：' + escapeHtml(m.label || '') + '</div>' +
                               '<div>置信：' + (m.confidence != null ? Number(m.confidence).toFixed(2) : '-') + '</div>' +
                               (m.description ? '<div style="max-width:240px; color:#888; font-size:11px; margin-top:4px;">' + escapeHtml(m.description) + '</div>' : '');
                    }
                    return '';
                }
            },
            animationDuration: 1500,
            series: [{ type: 'graph', layout: 'force', data: [], links: [] }]
        });
        window.addEventListener('resize', function () {
            if (chart) chart.resize();
        });
        return chart;
    }

    // -----------------------------------------------------------------
    // D5 · 性能剪枝
    // -----------------------------------------------------------------

    /**
     * 当节点数 > PRUNE_NODE_LIMIT 时，按"度数"取 top N。否则不剪枝。
     */
    function computePruning(data) {
        var totalNodeCount = (data.nodes || []).length;
        if (totalNodeCount <= PRUNE_NODE_LIMIT) {
            return { keptKeywords: null, totalNodeCount: totalNodeCount };
        }
        var deg = {};
        (data.relations || []).forEach(function (r) {
            deg[r.source] = (deg[r.source] || 0) + 1;
            deg[r.target] = (deg[r.target] || 0) + 1;
        });
        var sorted = Object.keys(deg).sort(function (a, b) { return deg[b] - deg[a]; });
        return {
            keptKeywords:   sorted.slice(0, PRUNE_NODE_LIMIT),
            totalNodeCount: totalNodeCount
        };
    }

    // -----------------------------------------------------------------
    // 浮层（loading / empty / error / stats）
    // -----------------------------------------------------------------

    function showLoading() {
        addOverlay('graph-loading', 'graph-loading', '正在加载概念图谱…');
    }
    function hideLoading() {
        removeOverlay('graph-loading');
    }
    function showEmpty() {
        addOverlay('graph-empty', 'graph-empty',
            '<div class="graph-empty__icon">�</div>' +
            '<div class="graph-empty__title">当前探索较少，尚未生成节点</div>' +
            '<div style="color:#aaa;">请多多探索吧～<br>探索过的概念越多，AI 生成的关系就会在这里逐渐成图。</div>'
        );
    }
    function showError(msg) {
        addOverlay('graph-error', 'graph-empty',
            '<div class="graph-empty__icon">⚠️</div>' +
            '<div class="graph-empty__title">加载失败</div>' +
            '<div>' + escapeHtml(msg) + '</div>'
        );
    }

    function addOverlay(id, cls, html) {
        removeOverlay(id);
        var el = document.createElement('div');
        el.id = id;
        el.className = cls;
        el.innerHTML = html;
        document.body.appendChild(el);
    }
    function removeOverlay(id) {
        var el = document.getElementById(id);
        if (el && el.parentNode) el.parentNode.removeChild(el);
    }
    function removeOverlays() {
        ['graph-loading', 'graph-empty', 'graph-error'].forEach(removeOverlay);
        if (statsEl && statsEl.parentNode) {
            statsEl.parentNode.removeChild(statsEl);
            statsEl = null;
        }
    }

    function renderStats(stats) {
        if (!statsEl) {
            statsEl = document.createElement('div');
            statsEl.className = 'graph-stats';
            statsEl.id = 'graph-stats';
            document.body.appendChild(statsEl);
        }
        var parts = [];
        if (stats.isolated_by_user) {
            parts.push('<span title="仅显示你探索过的概念之间的关系" style="color:#4caf50;">我的图谱</span>');
        } else {
            parts.push('<span title="显示全库所有已发布关系" style="color:#ffb74d;">全库</span>');
        }
        parts.push('<strong>' + (stats.node_count || 0) + '</strong> 节点');
        parts.push('<strong>' + (stats.relation_count || 0) + '</strong> 关系');
        if (stats.pruned_from && stats.pruned_from > stats.node_count) {
            parts.push('<span title="原始节点数">(剪枝自 ' + stats.pruned_from + ')</span>');
        }
        if (stats.hide_label) {
            parts.push('<span title="边数过多，已隐藏类型 label">label 隐藏</span>');
        }
        statsEl.innerHTML = parts.join(' · ');
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    // -----------------------------------------------------------------
    // 公开 API
    // -----------------------------------------------------------------

    window.AppGraphView = {
        init: init,
        reload: function () { loaded = false; loadAndRender(null); },
        getChart: function () { return chart; }
    };
})();
