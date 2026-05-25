/**
 * @module ViewSwitcher
 * @description 顶栏视图切换：[思想星空] / [概念图谱]
 *   架构：两个视图是独立页面（index.php / graph.php），切换 = 页面跳转。
 *   原因：ECharts 在 visibility:hidden 父级里渲染状态机异常，且两视图性质本就不同，
 *   独立页面更稳定且符合关注点分离。
 *
 * @author Marx-Nexus Team
 * @version 2.0.0
 * @dependencies 无
 */
(function () {
    'use strict';

    var VIEW_GALAXY = 'galaxy';
    var VIEW_GRAPH  = 'graph';

    var GALAXY_URL = '/';
    var GRAPH_URL  = '/graph.php';

    /**
     * 初始化：根据当前页面 URL 决定 active 按钮，绑定点击 → 跳转。
     */
    function init() {
        var current = decideCurrentView();

        var buttons = document.querySelectorAll('.view-switcher__btn');
        buttons.forEach(function (btn) {
            btn.addEventListener('click', function () {
                var target = btn.getAttribute('data-view');
                if (!target || target === current) return;
                navigateTo(target);
            });
        });

        applyButtonState(current);
    }

    /** 通过 location.pathname 判断当前在哪个视图 */
    function decideCurrentView() {
        var path = (window.location.pathname || '').toLowerCase();
        if (path.indexOf('graph.php') !== -1) return VIEW_GRAPH;
        return VIEW_GALAXY;
    }

    function navigateTo(view) {
        var url = (view === VIEW_GRAPH) ? GRAPH_URL : GALAXY_URL;
        window.location.href = url;
    }

    function applyButtonState(view) {
        var buttons = document.querySelectorAll('.view-switcher__btn');
        buttons.forEach(function (btn) {
            if (btn.getAttribute('data-view') === view) {
                btn.classList.add('active');
            } else {
                btn.classList.remove('active');
            }
        });
    }

    window.AppViewSwitcher = {
        init: init,
        getCurrentView: decideCurrentView,
        VIEW_GALAXY: VIEW_GALAXY,
        VIEW_GRAPH:  VIEW_GRAPH
    };
})();
