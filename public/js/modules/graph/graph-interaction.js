/**
 * @module GraphInteraction
 * @description 概念图谱节点交互：点击节点 → 在当前页面打开概念面板（与首页一致）。
 *
 *   架构变更（v3）：graph.php 已加载完整 panel 模块栈和 app.js，
 *   直接调 window.AppExplore.show(keyword) 即可在当前页弹出概念面板，无需跳页。
 *   仅当 AppExplore 不存在时（极端 fallback）才跳回首页。
 *
 * @author Marx-Nexus Team
 * @version 3.0.0
 * @dependencies echarts (chartInstance 由 graph-view 传入), AppExplore (来自 app.js)
 */
(function () {
    'use strict';

    var bound = false;
    var HOME_URL = '/';

    /**
     * 绑定交互到给定的 ECharts 实例
     * @param {Object} chartInstance
     */
    function bind(chartInstance) {
        if (!chartInstance || bound) return;
        bound = true;

        chartInstance.on('click', { dataType: 'node' }, function (params) {
            if (!params || !params.data || !params.data.name) return;
            var keyword = params.data.name;

            // 优先：当前页打开概念面板（无跳转）
            // source='node'：沿用首页星空节点点击语义——
            //   命中缓存直接展示；时空跃迁检测；当前路径内则正常推演
            if (window.AppExplore && typeof window.AppExplore.show === 'function') {
                window.AppExplore.show(keyword, 'node');
                return;
            }
            // Fallback：跳回首页
            window.location.href = HOME_URL + '?keyword=' + encodeURIComponent(keyword);
        });

        chartInstance.on('click', { dataType: 'edge' }, function () { /* 预留 */ });
    }

    function unbind(chartInstance) {
        if (!chartInstance || !bound) return;
        try {
            chartInstance.off('click');
        } catch (e) {}
        bound = false;
    }

    window.AppGraphInteraction = {
        bind: bind,
        unbind: unbind
    };
})();
