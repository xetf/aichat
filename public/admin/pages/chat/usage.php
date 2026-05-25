<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/_tabs.php';

if (!ADMIN_IS_SUPER) {
    http_response_code(403);
    echo '<p style="padding:40px;color:#ff4d4f;">权限不足，仅超级管理员可访问此页面。</p>';
    exit;
}

page_header('调用统计', 'chat_usage');
?>

<div class="page-header">
    <h1>调用统计</h1>
    <div>
        <button class="btn btn-secondary" id="btn-refresh-usage">刷新数据</button>
    </div>
</div>

<?php chat_admin_tabs('usage'); ?>

<style>
.chat-usage-stats { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:12px; margin-bottom:16px; }
.chat-usage-stat { background:#fff; border:1px solid #eef0f4; border-radius:10px; padding:16px 18px; box-shadow:0 1px 4px rgba(0,0,0,0.03); }
.chat-usage-stat strong { display:block; color:#1a1a2e; font-size:26px; line-height:1.2; margin-bottom:6px; word-break:break-all; }
.chat-usage-stat span { color:#888; font-size:12px; }
.chat-usage-note { display:none; margin-bottom:16px; padding:12px 14px; border:1px solid #ffe3a3; border-radius:8px; background:#fff9e8; color:#8a5a00; font-size:13px; line-height:1.7; }
.chat-usage-note.show { display:block; }
.chat-usage-grid { display:grid; grid-template-columns:minmax(0,1.45fr) minmax(360px,0.8fr); gap:16px; }
.chat-usage-toolbar { display:flex; align-items:center; justify-content:space-between; gap:12px; }
.chat-usage-muted { color:#999; font-size:12px; }
.chat-usage-table-wrap { overflow:auto; }
.chat-usage-pill { display:inline-flex; align-items:center; padding:3px 8px; border-radius:999px; background:#eef2ff; color:#3730a3; font-size:12px; white-space:nowrap; }
.chat-usage-pill.warn { background:#fff1f2; color:#be123c; }
.chat-usage-pill.gray { background:#f3f4f6; color:#6b7280; }
.chat-usage-model { font-family:ui-monospace,SFMono-Regular,Consolas,monospace; font-size:12px; color:#333; word-break:break-all; }
.chat-usage-progress { width:120px; height:8px; border-radius:999px; background:#f0f2f5; overflow:hidden; }
.chat-usage-progress span { display:block; height:100%; width:0; background:linear-gradient(90deg,#5b21b6,#2563eb); border-radius:inherit; }
.chat-usage-empty { text-align:center; color:#aaa; padding:28px 12px; }
.chat-usage-pager { display:flex; align-items:center; justify-content:space-between; gap:10px; margin-top:12px; color:#888; font-size:12px; }
.chat-usage-pager-actions { display:flex; align-items:center; gap:8px; }
@media (max-width: 1100px) { .chat-usage-stats { grid-template-columns:repeat(2,minmax(0,1fr)); } .chat-usage-grid { grid-template-columns:1fr; } }
@media (max-width: 640px) { .chat-usage-stats { grid-template-columns:1fr; } }
</style>

<div class="chat-usage-note" id="historical-note">
    历史汇总数据只包含调用次数，模型/提供商维度从本次升级后的新调用开始记录，因此早期调用可能只出现在总次数里。
</div>

<div class="chat-usage-stats">
    <div class="chat-usage-stat"><strong id="usage-today-calls">-</strong><span>今日调用</span></div>
    <div class="chat-usage-stat"><strong id="usage-today-users">-</strong><span>今日用户</span></div>
    <div class="chat-usage-stat"><strong id="usage-total-calls">-</strong><span>累计调用</span></div>
    <div class="chat-usage-stat"><strong id="usage-top-model">-</strong><span>最常用模型</span></div>
</div>

<div class="card" style="margin-bottom:16px;">
    <div class="card-body">
        <div class="chat-usage-note show" style="display:block;">
            记忆诊断已经移到「运行诊断」页，这里只保留调用统计、模型分布和最近调用。
        </div>
    </div>
</div>

<div class="card" style="margin-bottom:16px;">
    <div class="card-header">
        <div class="chat-usage-toolbar">
            <span>用户调用情况</span>
            <span class="chat-usage-muted" id="usage-date">-</span>
        </div>
    </div>
    <div class="card-body">
        <div class="chat-usage-table-wrap">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>用户</th>
                        <th>用户ID</th>
                        <th>今日调用</th>
                        <th>累计调用</th>
                        <th>日限额</th>
                        <th>最近模型</th>
                        <th>最近调用</th>
                    </tr>
                </thead>
                <tbody id="usage-users-body"><tr class="empty-row"><td colspan="7">加载中…</td></tr></tbody>
            </table>
        </div>
    </div>
</div>

<div class="chat-usage-grid">
    <div class="card">
        <div class="card-header">模型分布</div>
        <div class="card-body">
            <div class="chat-usage-table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>模型</th>
                            <th>类型</th>
                            <th>今日</th>
                            <th>累计</th>
                            <th>用户数</th>
                        </tr>
                    </thead>
                    <tbody id="usage-models-body"><tr class="empty-row"><td colspan="5">加载中…</td></tr></tbody>
                </table>
            </div>
        </div>
    </div>
    <div class="card">
        <div class="card-header">最近调用</div>
        <div class="card-body">
            <div class="chat-usage-table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>时间</th>
                            <th>用户</th>
                            <th>模型</th>
                            <th>状态</th>
                        </tr>
                    </thead>
                    <tbody id="usage-events-body"><tr class="empty-row"><td colspan="4">加载中…</td></tr></tbody>
                </table>
            </div>
            <div class="chat-usage-pager">
                <span id="usage-events-page-info">-</span>
                <div class="chat-usage-pager-actions">
                    <button class="btn btn-secondary" type="button" id="usage-events-prev">上一页</button>
                    <button class="btn btn-secondary" type="button" id="usage-events-next">下一页</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    'use strict';

    var eventsPage = 1;
    var eventsTotalPages = 1;
    function esc(value) {
        return Admin.escapeHtml(String(value == null ? '' : value));
    }

    function setText(id, value) {
        var node = document.getElementById(id);
        if (node) node.textContent = value;
    }

    function fmt(value) {
        var n = Number(value || 0);
        return n.toLocaleString('zh-CN');
    }

    function shortModel(model) {
        model = String(model || '未记录');
        return model.length > 34 ? model.slice(0, 34) + '…' : model;
    }

    function renderUsers(rows) {
        var body = document.getElementById('usage-users-body');
        if (!body) return;
        if (!rows || !rows.length) {
            body.innerHTML = '<tr class="empty-row"><td colspan="7">暂无调用数据</td></tr>';
            return;
        }
        body.innerHTML = rows.map(function (row) {
            var limitText = row.daily_limit > 0 ? fmt(row.today_calls) + ' / ' + fmt(row.daily_limit) : '不限';
            var percent = Math.max(0, Math.min(100, Number(row.daily_limit_percent || 0)));
            var model = row.last_model ? '<span class="chat-usage-model" title="' + esc(row.last_model) + '">' + esc(shortModel(row.last_model)) + '</span>' : '<span class="chat-usage-pill gray">历史数据</span>';
            var displayName = row.display_name ? '<div class="chat-usage-muted">' + esc(row.display_name) + '</div>' : '';
            return '<tr>' +
                '<td><strong>' + esc(row.username) + '</strong>' + displayName + '</td>' +
                '<td>' + esc(row.user_id) + '</td>' +
                '<td><span class="chat-usage-pill">' + fmt(row.today_calls) + '</span></td>' +
                '<td>' + fmt(row.total_calls) + '</td>' +
                '<td><div style="display:flex;align-items:center;gap:8px;"><div class="chat-usage-progress"><span style="width:' + percent + '%"></span></div><span class="chat-usage-muted">' + esc(limitText) + '</span></div></td>' +
                '<td>' + model + '</td>' +
                '<td><span class="chat-usage-muted">' + esc(row.last_call_at || '-') + '</span></td>' +
            '</tr>';
        }).join('');
    }

    function renderModels(rows) {
        var body = document.getElementById('usage-models-body');
        if (!body) return;
        if (!rows || !rows.length) {
            body.innerHTML = '<tr class="empty-row"><td colspan="5">暂无模型明细，新调用后会开始记录</td></tr>';
            return;
        }
        body.innerHTML = rows.map(function (row) {
            var model = row.model || '未记录模型';
            var provider = row.provider_name ? '<div class="chat-usage-muted">' + esc(row.provider_name) + '</div>' : '';
            return '<tr>' +
                '<td><span class="chat-usage-model" title="' + esc(model) + '">' + esc(shortModel(model)) + '</span>' + provider + '</td>' +
                '<td><span class="chat-usage-pill gray">' + esc(row.call_type || 'chat') + '</span></td>' +
                '<td>' + fmt(row.today_calls) + '</td>' +
                '<td>' + fmt(row.total_calls) + '</td>' +
                '<td>' + fmt(row.user_count) + '</td>' +
            '</tr>';
        }).join('');
    }

    function renderEvents(rows) {
        var body = document.getElementById('usage-events-body');
        if (!body) return;
        if (!rows || !rows.length) {
            body.innerHTML = '<tr class="empty-row"><td colspan="4">暂无最近调用明细</td></tr>';
            return;
        }
        body.innerHTML = rows.map(function (row) {
            var statusClass = row.status === 'completed' ? '' : ' warn';
            return '<tr>' +
                '<td><span class="chat-usage-muted">' + esc(row.created_at || '-') + '</span></td>' +
                '<td>' + esc(row.username || ('用户 #' + row.user_id)) + '</td>' +
                '<td><span class="chat-usage-model" title="' + esc(row.model || '') + '">' + esc(shortModel(row.model)) + '</span></td>' +
                '<td><span class="chat-usage-pill' + statusClass + '">' + esc(row.status || '-') + '</span></td>' +
            '</tr>';
        }).join('');
    }

    function renderEventsPagination(pagination) {
        pagination = pagination || {};
        eventsPage = Number(pagination.page || 1);
        eventsTotalPages = Math.max(1, Number(pagination.total_pages || 1));
        var info = document.getElementById('usage-events-page-info');
        var prev = document.getElementById('usage-events-prev');
        var next = document.getElementById('usage-events-next');
        if (info) {
            info.textContent = '最近调用日志：第 ' + eventsPage + ' / ' + eventsTotalPages + ' 页，共保留最新 ' + fmt(pagination.total || 0) + ' 条';
        }
        if (prev) {
            prev.disabled = eventsPage <= 1;
        }
        if (next) {
            next.disabled = eventsPage >= eventsTotalPages;
        }
    }

    function loadUsage() {
        Admin.fetchJson('/chat/api/admin/usage.php?events_page=' + encodeURIComponent(eventsPage)).then(function (res) {
            if (!res || !res.success) {
                throw new Error((res && res.message) || '加载失败');
            }
            var data = res.data || {};
            var summary = data.summary || {};
            setText('usage-today-calls', fmt(summary.today_calls));
            setText('usage-today-users', fmt(summary.today_users));
            setText('usage-total-calls', fmt(summary.total_calls));
            setText('usage-top-model', summary.most_used_model ? shortModel(summary.most_used_model) : '-');
            setText('usage-date', '统计日期：' + (summary.stat_date || '-'));
            var note = document.getElementById('historical-note');
            if (note) note.classList.toggle('show', !!data.historical_notice);
            renderUsers(data.users || []);
            renderModels(data.models || []);
            renderEvents(data.recent_events || []);
            renderEventsPagination(data.recent_events_pagination || {});
        }).catch(function (err) {
            Admin.showToast(err.message || '调用监控加载失败', 'error');
            renderUsers([]);
            renderModels([]);
            renderEvents([]);
            renderEventsPagination({ page: 1, total_pages: 1, total: 0 });
        });
    }

    document.getElementById('btn-refresh-usage').addEventListener('click', loadUsage);
    document.getElementById('usage-events-prev').addEventListener('click', function () {
        if (eventsPage <= 1) return;
        eventsPage -= 1;
        loadUsage();
    });
    document.getElementById('usage-events-next').addEventListener('click', function () {
        if (eventsPage >= eventsTotalPages) return;
        eventsPage += 1;
        loadUsage();
    });
    loadUsage();
})();
</script>

<?php page_footer(); ?>
