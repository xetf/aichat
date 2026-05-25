/**
 * @module StarfieldRenderer
 * @description 星空渲染器。ECharts实例创建、力导向图配置、节点数据渲染。
 *   持续漂浮：正弦波重力调制（节点呼吸感）+ CSS 浮动动画（镜头漂移）。
 * @author Marx-Nexus Team
 * @version 2.3.0
 * @dependencies config.js, event-bus.js
 *
 * @example
 * AppStarfieldRenderer.init();
 * AppStarfieldRenderer.renderNodes(['商品', '异化', '剩余价值']);
 */
(function () {
    'use strict';

    /** @type {Object|null} ECharts实例 */
    var chartInstance = null;

    /** @type {Object} 节点点击回调映射 */
    var nodeClickCallbacks = {};

    // ===== 正弦波重力调制 =====
    // gravity 在 [BASE-AMP, BASE+AMP] 间做正弦振荡，周期 8 秒。
    // 与旧微风引擎的方波 toggle 不同：正弦波导数连续，节点连续平滑流动，
    // 收缩(gravity↑) ↔ 扩散(gravity↓) 形成有界区域内的"呼吸"效果。

    var GRAVITY_BASE = 0.25;
    var GRAVITY_AMP = 0.03;          // ±12%，足够的呼吸幅度
    var OSCILLATION_PERIOD_MS = 8000; // 8 秒一个完整呼吸周期
    var TICK_MS = 500;               // 每 500ms 采样一次（16 点/周期）

    /** @type {number|null} 定时器 */
    var _ticker = null;

    /** @type {boolean} 是否暂停 */
    var _paused = false;

    /** @type {number} 启动时间戳 */
    var _startTime = 0;

    /**
     * 初始化ECharts星空画布
     */
    function init() {
        var el = document.getElementById('starfield-container');
        if (!el) {
            console.error('[StarfieldRenderer] 找不到 #starfield-container');
            return;
        }

        chartInstance = echarts.init(el);
        setupChartOptions();
        startGravityModulation();

        window.addEventListener('resize', function () {
            if (chartInstance) chartInstance.resize();
        });
    }

    /**
     * 设置ECharts力导向图配置
     * friction=0.02 → 衰减极慢，节点跟随重力波平滑流动
     */
    function setupChartOptions() {
        if (!chartInstance) return;

        chartInstance.setOption({
            tooltip: { show: false },
            animationDuration: 2000,
            animationEasingUpdate: 'quinticInOut',
            series: [{
                type: 'graph',
                layout: 'force',
                symbolSize: 1,
                roam: true,
                draggable: true,
                label: {
                    show: true,
                    fontSize: 16,
                    color: AppConfig.COLORS.NODE_DEFAULT,
                    fontFamily: 'Segoe UI, PingFang SC, Microsoft YaHei, sans-serif'
                },
                force: {
                    repulsion: 1000,
                    edgeLength: 100,
                    gravity: GRAVITY_BASE,
                    friction: 0.02,
                    layoutAnimation: true
                },
                emphasis: {
                    focus: 'adjacency',
                    scale: true,
                    label: {
                        show: true,
                        fontSize: 24,
                        color: AppConfig.COLORS.NODE_HOVER,
                        textShadowBlur: 28,
                        textShadowColor: AppConfig.COLORS.NODE_HOVER,
                        opacity: 1
                    }
                },
                blur: {
                    label: {
                        show: true,
                        opacity: 0.25,
                        color: '#4a5568',
                        textShadowBlur: 0
                    },
                    itemStyle: { opacity: 0 }
                },
                data: [],
                links: []
            }]
        });
    }

    /**
     * 渲染星空概念节点（全量替换）
     */
    function renderNodes(keywords) {
        if (!chartInstance) {
            console.warn('[StarfieldRenderer] ECharts未初始化');
            return;
        }

        var nodeData = keywords.map(function (kw) {
            var fs = getNodeFontSize(kw);
            return {
                name: kw,
                value: 1,
                symbolSize: 1,
                label: {
                    fontSize: fs,
                    color: AppConfig.COLORS.NODE_DEFAULT,
                    textShadowColor: AppConfig.COLORS.NODE_DEFAULT,
                    textShadowBlur: 15
                },
                itemStyle: { color: 'transparent' }
            };
        });

        chartInstance.setOption({ series: [{ data: nodeData, links: [] }] });
        console.log('[StarfieldRenderer] 渲染完成，共 ' + keywords.length + ' 个节点');
    }

    /**
     * 动态添加单个概念节点
     */
    function addNode(keyword) {
        if (!chartInstance) return;

        var fs = getNodeFontSize(keyword);
        var newNode = {
            name: keyword,
            value: 1,
            symbolSize: 1,
            label: {
                fontSize: fs,
                color: AppConfig.COLORS.NODE_HIGHLIGHT,
                textShadowColor: AppConfig.COLORS.NODE_HIGHLIGHT,
                textShadowBlur: 20
            },
            itemStyle: { color: 'transparent' }
        };

        try {
            var opt = chartInstance.getOption();
            var cur = (opt.series && opt.series[0] && opt.series[0].data) ? opt.series[0].data : [];
            var filtered = cur.filter(function (n) { return n.name !== keyword; });
            filtered.push(newNode);
            chartInstance.setOption({ series: [{ data: filtered, links: [] }] });
        } catch (e) {
            chartInstance.setOption({ series: [{ data: [newNode], links: [] }] });
        }
    }

    function focusCenter() {
        if (chartInstance) chartInstance.resize();
    }

    function getNodeFontSize(keyword) {
        var min = AppConfig.ECHARTS.nodeSizeRangeMin;
        var max = AppConfig.ECHARTS.nodeSizeRangeMax;
        var len = keyword.length;
        if (len <= 2) return max;
        if (len <= 4) return max - 4;
        if (len <= 6) return max - 8;
        return min;
    }

    function destroy() {
        stopGravityModulation();
        if (chartInstance) {
            chartInstance.dispose();
            chartInstance = null;
        }
    }

    function getChartInstance() {
        return chartInstance;
    }

    // ===== 正弦波重力调制引擎 =====

    function startGravityModulation() {
        if (_ticker !== null) return;
        _startTime = Date.now();

        _ticker = setInterval(function () {
            if (_paused || !chartInstance) return;

            var elapsed = Date.now() - _startTime;
            var phase = (elapsed % OSCILLATION_PERIOD_MS) / OSCILLATION_PERIOD_MS * 2 * Math.PI;
            var g = GRAVITY_BASE + Math.sin(phase) * GRAVITY_AMP;
            // 四舍五入到 4 位小数，避免浮点噪音
            g = Math.round(g * 10000) / 10000;

            try {
                chartInstance.setOption({
                    series: [{ force: { gravity: g } }]
                });
            } catch (e) { /* 防御 */ }
        }, TICK_MS);

        document.addEventListener('visibilitychange', onVisibility);
        AppEventBus.subscribe('PANEL_OPENED', pause);
        AppEventBus.subscribe('PANEL_CLOSED', resume);
    }

    function stopGravityModulation() {
        if (_ticker !== null) {
            clearInterval(_ticker);
            _ticker = null;
        }
        document.removeEventListener('visibilitychange', onVisibility);
        _paused = false;
    }

    function pause() { _paused = true; }
    function resume() { _paused = false; }

    function onVisibility() {
        _paused = !!document.hidden;
    }

    // ===== 公开 API =====

    window.AppStarfieldRenderer = {
        init: init,
        renderNodes: renderNodes,
        addNode: addNode,
        focusCenter: focusCenter,
        getNodeFontSize: getNodeFontSize,
        destroy: destroy,
        getChartInstance: getChartInstance,
        pauseDrift: pause,
        resumeDrift: resume
    };

})();
