<?php
/**
 * @file admin/pages/analytics.php
 * @brief 数据仪表盘 — AI 调用统计 / 概念来源分布 / 在线用户 / 最近词条
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/layout.php';

page_header('数据仪表盘', 'analytics');
?>

<div class="page-header">
    <h1>数据仪表盘</h1>
</div>

<div class="stats-cards" id="stats-cards" style="display:flex;gap:16px;margin-bottom:24px;flex-wrap:wrap;">
    <div class="stat-card" style="flex:1;min-width:180px;background:#fff;border-radius:8px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,0.08);">
        <div style="font-size:13px;color:#888;">AI 总调用次数</div>
        <div style="font-size:32px;font-weight:700;color:#1a1a2e;" id="val-total-calls">-</div>
    </div>
    <div class="stat-card" style="flex:1;min-width:180px;background:#fff;border-radius:8px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,0.08);">
        <div style="font-size:13px;color:#888;">当前在线用户</div>
        <div style="font-size:32px;font-weight:700;color:#389e0d;" id="val-online">-</div>
    </div>
    <div class="stat-card" style="flex:1;min-width:180px;background:#fff;border-radius:8px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,0.08);">
        <div style="font-size:13px;color:#888;">词条总数</div>
        <div style="font-size:32px;font-weight:700;color:#1a1a2e;" id="val-concepts">-</div>
    </div>
    <div class="stat-card" style="flex:1;min-width:180px;background:#fff;border-radius:8px;padding:20px;box-shadow:0 1px 3px rgba(0,0,0,0.08);">
        <div style="font-size:13px;color:#888;">用户总数</div>
        <div style="font-size:32px;font-weight:700;color:#1a1a2e;" id="val-users">-</div>
    </div>
</div>

<div style="display:flex;gap:24px;flex-wrap:wrap;margin-bottom:24px;">
    <div class="card" style="flex:1;min-width:360px;">
        <div class="card-header">AI 调用趋势（近 7 天）</div>
        <div class="card-body">
            <canvas id="chart-trend" style="max-height:260px;"></canvas>
        </div>
    </div>
    <div class="card" style="flex:1;min-width:300px;max-width:400px;">
        <div class="card-header">概念来源分布</div>
        <div class="card-body">
            <canvas id="chart-source" style="max-height:260px;"></canvas>
        </div>
    </div>
</div>

<div style="display:flex;gap:24px;flex-wrap:wrap;margin-bottom:24px;">
    <div class="card" style="flex:1;min-width:300px;">
        <div class="card-header">按类型 AI 调用分布</div>
        <div class="card-body">
            <canvas id="chart-type" style="max-height:240px;"></canvas>
        </div>
    </div>
    <div class="card" style="flex:2;min-width:400px;">
        <div class="card-header">最近触发生成的词条</div>
        <div class="card-body" id="recent-concepts" style="max-height:260px;overflow-y:auto;">
            <p style="color:#aaa;text-align:center;">加载中...</p>
        </div>
    </div>
</div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js"></script>
<script>
(function () {
    var chartTrend = null;
    var chartSource = null;
    var chartType = null;

    function loadData() {
        Admin.fetchJson('/api/admin/ai_stats.php')
            .then(function (resp) {
                if (!resp.success) return;
                var d = resp.data;
                var stats = d.ai_stats || {};

                // 卡片数据
                document.getElementById('val-total-calls').textContent = (stats.global_total || 0).toLocaleString();
                document.getElementById('val-online').textContent = d.online_count || 0;
                document.getElementById('val-users').textContent = (d.user_total || 0).toLocaleString();
                document.getElementById('val-concepts').textContent = (d.concept_total || 0).toLocaleString();

                // 趋势图
                var trendLabels = [];
                var trendData = [];
                if (stats.daily_trend) {
                    Object.keys(stats.daily_trend).sort().forEach(function (date) {
                        trendLabels.push(date.slice(5)); // MM-DD
                        trendData.push(stats.daily_trend[date]);
                    });
                }
                renderChart('chart-trend', 'line', trendLabels, trendData, '调用次数', '#1677ff', chartTrend, function (c) { chartTrend = c; });

                // 来源分布饼图
                var sourceLabels = [];
                var sourceData = [];
                var sourceMap = d.source_dist || {};
                var sourceColors = [];
                var colorMap = {ai_realtime:'#1677ff', manual:'#52c41a', unknown:'#d9d9d9'};
                Object.keys(sourceMap).forEach(function (k) {
                    sourceLabels.push({ai_realtime:'AI 实时', manual:'人工创建', unknown:'未知'}[k] || k);
                    sourceData.push(sourceMap[k]);
                    sourceColors.push(colorMap[k] || '#faad14');
                });
                renderPieChart('chart-source', sourceLabels, sourceData, sourceColors, chartSource, function (c) { chartSource = c; });

                // 按类型分布
                var typeMap = stats.by_type || {};
                var typeLabels = [];
                var typeData = [];
                var typeLabelMap = {concept_gen:'概念生成', deep_parse:'深度解析', qna:'追问', learning_path:'学习路径'};
                Object.keys(typeMap).forEach(function (k) {
                    typeLabels.push(typeLabelMap[k] || k);
                    typeData.push(typeMap[k]);
                });
                renderChart('chart-type', 'bar', typeLabels, typeData, '调用次数', '#722ed1', chartType, function (c) { chartType = c; });

                // 最近词条
                var rc = d.recent_concepts || [];
                if (rc.length === 0) {
                    document.getElementById('recent-concepts').innerHTML = '<p style="color:#aaa;text-align:center;">暂无数据</p>';
                } else {
                    var rows = rc.map(function (r) {
                        return '<tr><td><strong>' + Admin.escapeHtml(r.keyword) + '</strong></td>' +
                            '<td>' + Admin.escapeHtml(r.discoverer_name || ('用户#' + r.discoverer_id)) + '</td>' +
                            '<td>' + Admin.escapeHtml(r.trigger_keyword || '-') + '</td>' +
                            '<td style="font-size:12px;color:#888;">' + (r.discovered_at || '-') + '</td></tr>';
                    }).join('');
                    document.getElementById('recent-concepts').innerHTML =
                        '<table class="data-table"><thead><tr><th>词条</th><th>发现者</th><th>触发关键词</th><th>时间</th></tr></thead><tbody>' + rows + '</tbody></table>';
                }
            })
            .catch(function () {});
    }

    function renderChart(canvasId, type, labels, data, label, color, oldChart, saveRef) {
        var canvas = document.getElementById(canvasId);
        if (!canvas) return;
        var ctx = canvas.getContext('2d');
        if (oldChart) oldChart.destroy();
        var c = new Chart(ctx, {
            type: type,
            data: {
                labels: labels.length ? labels : ['暂无数据'],
                datasets: [{
                    label: label,
                    data: data.length ? data : [0],
                    borderColor: color,
                    backgroundColor: type === 'bar'
                        ? data.map(function () { return color + '99'; })
                        : color + '22',
                    borderWidth: 2,
                    fill: type === 'line',
                    tension: 0.3,
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: { legend: { display: false } },
                scales: type !== 'pie' ? {
                    y: { beginAtZero: true, ticks: { stepSize: 1 } }
                } : {},
            }
        });
        if (saveRef) saveRef(c);
    }

    function renderPieChart(canvasId, labels, data, colors, oldChart, saveRef) {
        var canvas = document.getElementById(canvasId);
        if (!canvas) return;
        var ctx = canvas.getContext('2d');
        if (oldChart) oldChart.destroy();
        var c = new Chart(ctx, {
            type: 'pie',
            data: {
                labels: labels.length ? labels : ['暂无数据'],
                datasets: [{
                    data: data.length ? data : [1],
                    backgroundColor: colors.length ? colors : ['#d9d9d9'],
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { position: 'bottom', labels: { boxWidth: 12, padding: 12, font: { size: 12 } } }
                }
            }
        });
        if (saveRef) saveRef(c);
    }

    loadData();
})();
</script>

<?php page_footer(); ?>
