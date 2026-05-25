<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/_tabs.php';

if (!ADMIN_IS_SUPER) {
    http_response_code(403);
    echo '<p style="padding:40px;color:#ff4d4f;">权限不足，仅超级管理员可访问此页面。</p>';
    exit;
}

page_header('运行诊断', 'chat_diagnostics');
?>

<div class="page-header">
    <h1>运行诊断</h1>
    <div>
        <button class="btn btn-secondary" id="btn-refresh-all" title="刷新健康概览、错误日志和残留生成记录；不会修改数据。">刷新全部</button>
    </div>
</div>

<?php chat_admin_tabs('diagnostics'); ?>

<style>
.diag-help { display:inline-flex; align-items:center; justify-content:center; width:18px; height:18px; border-radius:50%; border:1px solid #d8d1ea; color:#5b21b6; background:#faf7ff; font-size:12px; cursor:help; margin-left:4px; }
.diag-note { color:#7b7288; font-size:13px; line-height:1.7; background:#faf7ff; border:1px solid #e9ddff; border-radius:8px; padding:10px 12px; }
.diag-status { color:#888; font-size:13px; margin-left:auto; }
.diag-empty { color:#aaa; text-align:center; padding:34px 12px; }
.diag-overview-grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:10px; }
.diag-health { border:1px solid #e5e7eb; border-radius:8px; padding:10px 12px; background:#fff; min-width:0; }
.diag-health-title { display:flex; align-items:center; justify-content:space-between; gap:8px; color:#374151; font-size:13px; font-weight:700; margin-bottom:8px; }
.diag-health-badge { display:inline-flex; align-items:center; border-radius:999px; padding:2px 8px; font-size:12px; background:#ecfdf5; color:#047857; white-space:nowrap; }
.diag-health-badge.warn { background:#fffbeb; color:#b45309; }
.diag-health-badge.danger { background:#fef2f2; color:#be123c; }
.diag-health-list { display:grid; gap:5px; color:#4b5563; font-size:12px; line-height:1.5; }
.diag-health-list div { display:flex; justify-content:space-between; gap:10px; }
.diag-health-list span { color:#8a8f9c; }
.diag-error-list, .diag-stuck-list { display:flex; flex-direction:column; gap:10px; }
.diag-error { border:1px solid #ffe1e1; background:#fffafa; border-radius:8px; padding:10px 12px; }
.diag-error-head, .diag-stuck-head { display:flex; gap:8px; align-items:center; justify-content:space-between; flex-wrap:wrap; font-size:13px; }
.diag-error-head { color:#9f1239; }
.diag-error-code { font-weight:700; color:#be123c; }
.diag-error-meta, .diag-stuck-meta { color:#8a8f9c; font-size:12px; }
.diag-error-message, .diag-stuck-body { margin-top:6px; color:#374151; font-size:13px; line-height:1.6; word-break:break-word; }
.diag-error-context { margin-top:8px; white-space:pre-wrap; word-break:break-word; font-family:ui-monospace,SFMono-Regular,Consolas,monospace; font-size:12px; line-height:1.55; color:#4b5563; background:#fff; border:1px solid #fee2e2; border-radius:6px; padding:8px; max-height:180px; overflow:auto; }
.diag-stuck { border:1px solid #fde68a; background:#fffbeb; border-radius:8px; padding:10px 12px; }
.diag-stuck-head { color:#92400e; }
.diag-stuck-code { font-weight:700; color:#b45309; }
.diag-agent-list { display:grid; gap:10px; }
.diag-agent { border:1px solid #e0e7ff; background:#fbfdff; border-radius:8px; padding:10px 12px; }
.diag-agent-head { display:flex; gap:8px; align-items:center; justify-content:space-between; flex-wrap:wrap; font-size:13px; color:#3730a3; }
.diag-agent-code { font-weight:700; color:#4338ca; }
.diag-agent-meta { color:#8a8f9c; font-size:12px; }
.diag-agent-body { margin-top:6px; color:#374151; font-size:13px; line-height:1.6; word-break:break-word; }
@media (max-width: 1120px) { .diag-overview-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
@media (max-width: 640px) { .diag-overview-grid { grid-template-columns:1fr; } }
</style>

<div class="card">
    <div class="card-body">
        <div class="diag-note">
            这里集中放运行健康、错误日志和残留生成修复。普通上下文预览已经移到「上下文调试」，避免调试页面混入危险维护操作。
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span>最近 Agent / Tool 记录</span>
        <button class="btn btn-secondary" id="btn-refresh-agent" title="读取最近 Agent Loop 和工具调用记录；只读，不会请求模型或修改数据。">刷新 Agent</button>
        <span class="diag-help" title="用于确认本轮是否进入 Agent Loop、模型是否请求了工具、工具是否成功、耗时和失败原因。">?</span>
    </div>
    <div class="card-body">
        <div class="diag-note" style="margin-bottom:12px;">这里只读数据库里的 Agent 运行和工具调用记录，适合排查“有没有搜、搜到哪一步、为什么失败”。</div>
        <div id="diag-agent-status" class="diag-status" style="margin:0 0 10px 0;">尚未加载 Agent 记录</div>
        <div id="diag-agent-list"><div class="diag-empty">点击“刷新 Agent”查看最近记录</div></div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span>上下文系统健康概览</span>
        <button class="btn btn-secondary" id="btn-refresh-overview" title="重新统计摘要、记忆、向量化、生成残留和错误日志状态；只读，不会修改数据。">刷新概览</button>
        <span class="diag-help" title="用于快速判断摘要时间覆盖、临时记忆过滤、同主题覆盖、向量化状态和生成残留是否正常。">?</span>
    </div>
    <div class="card-body">
        <div id="diag-overview-status" class="diag-status" style="margin:0 0 10px 0;">正在加载健康概览...</div>
        <div id="diag-overview-grid" class="diag-overview-grid">
            <div class="diag-empty">加载中...</div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span>最近上下文/记忆错误</span>
        <button class="btn btn-secondary" id="btn-refresh-errors" title="从应用日志中读取最近的聊天上下文、记忆、摘要相关错误；不会修改数据。">刷新错误</button>
        <span class="diag-help" title="用于快速定位 stream 500、记忆检索失败、摘要失败、表结构兜底失败等问题。正常情况下可以为空。">?</span>
    </div>
    <div class="card-body">
        <div class="diag-note" style="margin-bottom:12px;">这里只读取日志，不会请求模型、不执行工具、不改数据库。</div>
        <div id="diag-error-status" class="diag-status" style="margin:0 0 10px 0;">尚未加载错误记录</div>
        <div id="diag-error-list"><div class="diag-empty">点击“刷新错误”查看最近记录</div></div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <span>残留生成占位</span>
        <button class="btn btn-secondary" id="btn-refresh-stuck" title="查看超时 running/stopping 任务、超时 streaming 助手消息，以及 failed 助手消息；不会修改数据。">刷新残留</button>
        <button class="btn btn-danger" id="btn-repair-stuck" title="只修复超过 5 分钟的 running/stopping 任务和 streaming 助手消息：任务标为 stopped，消息标为 cancelled；不会删除用户消息。">修复超时残留</button>
        <span class="diag-help" title="危险操作：只处理超时残留，不删除用户消息。用于异常 500 后清掉卡住的生成占位。">?</span>
    </div>
    <div class="card-body">
        <div class="diag-note" style="margin-bottom:12px;">修复操作保守处理：只把超过 5 分钟仍在运行的任务停止，并把超时 streaming 助手消息标为 cancelled。</div>
        <div id="diag-stuck-status" class="diag-status" style="margin:0 0 10px 0;">尚未加载残留记录</div>
        <div id="diag-stuck-list"><div class="diag-empty">点击“刷新残留”查看最近记录</div></div>
    </div>
</div>

<script>
(function () {
    var api = '/chat/api/admin/context_debug.php';
    var overviewStatusEl = document.getElementById('diag-overview-status');
    var overviewGridEl = document.getElementById('diag-overview-grid');
    var errorStatusEl = document.getElementById('diag-error-status');
    var errorListEl = document.getElementById('diag-error-list');
    var agentStatusEl = document.getElementById('diag-agent-status');
    var agentListEl = document.getElementById('diag-agent-list');
    var stuckStatusEl = document.getElementById('diag-stuck-status');
    var stuckListEl = document.getElementById('diag-stuck-list');
    var repairStuckBtn = document.getElementById('btn-repair-stuck');

    function metricRow(label, value) {
        return '<div><span>' + Admin.escapeHtml(label) + '</span><strong>' + Admin.escapeHtml(String(value)) + '</strong></div>';
    }

    function healthBadge(level, text) {
        var cls = level === 'danger' ? ' danger' : (level === 'warn' ? ' warn' : '');
        return '<em class="diag-health-badge' + cls + '">' + Admin.escapeHtml(text) + '</em>';
    }

    function healthCard(title, level, badge, rows) {
        var html = '<div class="diag-health">';
        html += '<div class="diag-health-title"><span>' + Admin.escapeHtml(title) + '</span>' + healthBadge(level, badge) + '</div>';
        html += '<div class="diag-health-list">';
        rows.forEach(function (row) { html += metricRow(row[0], row[1]); });
        html += '</div></div>';
        return html;
    }

    function loadOverview() {
        overviewStatusEl.textContent = '正在统计健康概览...';
        overviewGridEl.innerHTML = '<div class="diag-empty">加载中...</div>';
        return Admin.fetchJson(api + '?action=overview').then(function (json) {
            if (!json.success) throw new Error(json.message || '加载健康概览失败');
            var overview = (json.data && json.data.overview) || {};
            var settings = overview.settings || {};
            var summary = overview.summary || {};
            var memory = overview.memory || {};
            var generation = overview.generation || {};
            var errors = overview.errors || {};
            var summaryIssue = (summary.missing_time_range || 0) + (summary.chunks_missing_time_range || 0);
            var memoryIssue = (memory.low_confidence_memories || 0) + (memory.expired_memories || 0) + (memory.superseded_memories || 0);
            var generationIssue = (generation.stale_runs || 0) + (generation.stale_streaming_messages || 0);
            var errorIssue = errors.recent_count || 0;
            var html = '';
            html += healthCard('摘要时间', summaryIssue ? 'warn' : 'ok', summaryIssue ? '需关注' : '正常', [
                ['会话摘要', summary.with_summary || 0],
                ['缺时间范围', summary.missing_time_range || 0],
                ['摘要分块', summary.chunk_count || 0],
                ['分块缺时间', summary.chunks_missing_time_range || 0]
            ]);
            html += healthCard('记忆治理', memoryIssue ? 'warn' : 'ok', memoryIssue ? '已过滤' : '正常', [
                ['可注入记忆', memory.injectable_memories || 0],
                ['未治理', memory.provisional_memories || 0],
                ['临时状态', memory.temporary_memories || 0],
                ['已覆盖', memory.superseded_memories || 0],
                ['已过期/低置信', (memory.expired_memories || 0) + '/' + (memory.low_confidence_memories || 0)]
            ]);
            html += healthCard('向量检索', settings.embedding_provider_configured ? 'ok' : 'warn', settings.embedding_provider_configured ? '已配置' : '未配置', [
                ['Embedding 模型', settings.embedding_model || '-'],
                ['待向量化', memory.missing_embedding === null ? '-' : memory.missing_embedding],
                ['记忆总数', memory.total_memories || 0],
                ['治理 key', memory.governed_memories || 0]
            ]);
            html += healthCard('生成/错误', generationIssue || errorIssue ? (generationIssue ? 'danger' : 'warn') : 'ok', generationIssue || errorIssue ? '需检查' : '正常', [
                ['运行中任务', generation.active_runs || 0],
                ['超时任务/消息', (generation.stale_runs || 0) + '/' + (generation.stale_streaming_messages || 0)],
                ['失败消息', generation.failed_messages || 0],
                ['近期错误', errors.recent_count || 0]
            ]);
            overviewGridEl.innerHTML = html;
            overviewStatusEl.textContent = '生成时间：' + (overview.generated_at || '-');
        }).catch(function (err) {
            overviewStatusEl.textContent = err.message || '加载健康概览失败';
            overviewGridEl.innerHTML = '<div class="diag-empty">加载失败</div>';
            Admin.showToast(overviewStatusEl.textContent, 'error');
        });
    }

    function loadRecentErrors() {
        errorStatusEl.textContent = '正在读取错误日志...';
        errorListEl.innerHTML = '<div class="diag-empty">加载中...</div>';
        return Admin.fetchJson(api + '?action=errors&limit=20').then(function (json) {
            if (!json.success) throw new Error(json.message || '加载错误日志失败');
            var payload = (json.data && json.data.errors) || {};
            var errors = payload.errors || [];
            if (!payload.exists) {
                errorStatusEl.textContent = '日志文件不存在：' + (payload.log_path || '');
                errorListEl.innerHTML = '<div class="diag-empty">暂无日志文件</div>';
                return;
            }
            errorStatusEl.textContent = '已扫描最近 ' + (payload.scanned_lines || 0) + ' 行日志，命中 ' + errors.length + ' 条相关错误';
            if (!errors.length) {
                errorListEl.innerHTML = '<div class="diag-empty">最近没有上下文、记忆或摘要相关错误</div>';
                return;
            }
            var html = '<div class="diag-error-list">';
            errors.forEach(function (item) {
                html += '<div class="diag-error">';
                html += '<div class="diag-error-head">';
                html += '<span class="diag-error-code">' + Admin.escapeHtml(item.code || '') + '</span>';
                html += '<span class="diag-error-meta">' + Admin.escapeHtml((item.level || '') + ' · ' + (item.time || '') + ' · ' + (item.path || '')) + '</span>';
                html += '</div>';
                html += '<div class="diag-error-message">' + Admin.escapeHtml(item.message || '') + '</div>';
                html += '<div class="diag-error-context">' + Admin.escapeHtml(JSON.stringify(item.context || {}, null, 2)) + '</div>';
                html += '</div>';
            });
            html += '</div>';
            errorListEl.innerHTML = html;
        }).catch(function (err) {
            errorStatusEl.textContent = err.message || '加载错误日志失败';
            errorListEl.innerHTML = '<div class="diag-empty">加载失败</div>';
            Admin.showToast(errorStatusEl.textContent, 'error');
        });
    }

    function renderAgentRun(run) {
        var html = '<div class="diag-agent">';
        html += '<div class="diag-agent-head">';
        html += '<span class="diag-agent-code">Agent ' + Admin.escapeHtml(run.status || '-') + '</span>';
        html += '<span class="diag-agent-meta">' + Admin.escapeHtml((run.updated_at || '') + ' · user #' + (run.user_id || 0) + ' · conv #' + (run.conversation_id || 0)) + '</span>';
        html += '</div>';
        html += '<div class="diag-agent-body">';
        html += 'run_id: ' + Admin.escapeHtml(run.run_id || '') + '<br>';
        html += 'assistant_message_id: ' + Admin.escapeHtml(String(run.assistant_message_id || 0)) + '<br>';
        html += 'tool rounds: ' + Admin.escapeHtml(String(run.tool_round_count || 0)) + ' / max ' + Admin.escapeHtml(String(run.max_tool_calls || 0));
        if (run.error_code || run.error_message) {
            html += '<br>error: ' + Admin.escapeHtml((run.error_code || '') + ' ' + (run.error_message || ''));
        }
        html += '</div></div>';
        return html;
    }

    function renderToolRun(tool) {
        var html = '<div class="diag-agent">';
        html += '<div class="diag-agent-head">';
        html += '<span class="diag-agent-code">Tool ' + Admin.escapeHtml(tool.status || '-') + ' · ' + Admin.escapeHtml(tool.tool_name || '-') + '</span>';
        html += '<span class="diag-agent-meta">' + Admin.escapeHtml((tool.updated_at || '') + ' · ' + (tool.duration_ms || 0) + 'ms · attempts ' + (tool.attempt_count || 0)) + '</span>';
        html += '</div>';
        html += '<div class="diag-agent-body">';
        html += 'agent_run_id: ' + Admin.escapeHtml(tool.agent_run_id || '') + '<br>';
        if (tool.error_code) {
            html += 'error_code: ' + Admin.escapeHtml(tool.error_code || '') + '<br>';
        }
        html += Admin.escapeHtml(tool.summary || '(empty)');
        html += '</div></div>';
        return html;
    }

    function loadAgentActivity() {
        agentStatusEl.textContent = '正在读取 Agent 记录...';
        agentListEl.innerHTML = '<div class="diag-empty">加载中...</div>';
        return Admin.fetchJson(api + '?action=agent_activity&limit=30').then(function (json) {
            if (!json.success) throw new Error(json.message || '加载 Agent 记录失败');
            var payload = (json.data && json.data.agent_activity) || {};
            var agents = payload.agents || [];
            var tools = payload.tools || [];
            if (!payload.tables_ready) {
                agentStatusEl.textContent = 'Agent 表尚未初始化';
                agentListEl.innerHTML = '<div class="diag-empty">暂无 Agent 表，运行一次迁移或触发一次 Agent 后再看</div>';
                return;
            }
            agentStatusEl.textContent = '生成时间：' + (payload.generated_at || '-') + '，Agent ' + agents.length + ' 条，工具 ' + tools.length + ' 条';
            if (!agents.length && !tools.length) {
                agentListEl.innerHTML = '<div class="diag-empty">暂无 Agent / Tool 记录</div>';
                return;
            }
            var html = '<div class="diag-agent-list">';
            if (agents.length) {
                html += '<div class="diag-note">最近 Agent Run</div>';
                agents.slice(0, 10).forEach(function (run) { html += renderAgentRun(run); });
            }
            if (tools.length) {
                html += '<div class="diag-note">最近 Tool Run</div>';
                tools.slice(0, 20).forEach(function (tool) { html += renderToolRun(tool); });
            }
            html += '</div>';
            agentListEl.innerHTML = html;
        }).catch(function (err) {
            agentStatusEl.textContent = err.message || '加载 Agent 记录失败';
            agentListEl.innerHTML = '<div class="diag-empty">加载失败</div>';
            Admin.showToast(agentStatusEl.textContent, 'error');
        });
    }

    function loadStuckArtifacts() {
        stuckStatusEl.textContent = '正在读取残留记录...';
        stuckListEl.innerHTML = '<div class="diag-empty">加载中...</div>';
        return Admin.fetchJson(api + '?action=stuck&limit=50&stale_seconds=300').then(function (json) {
            if (!json.success) throw new Error(json.message || '加载残留记录失败');
            var payload = (json.data && json.data.stuck) || {};
            var runs = payload.runs || [];
            var messages = payload.messages || [];
            stuckStatusEl.textContent = '超时线：' + (payload.cutoff || '-') + '，任务 ' + runs.length + ' 条，消息 ' + messages.length + ' 条';
            if (!runs.length && !messages.length) {
                stuckListEl.innerHTML = '<div class="diag-empty">没有需要处理的残留生成占位</div>';
                return;
            }
            var html = '<div class="diag-stuck-list">';
            runs.forEach(function (run) {
                html += '<div class="diag-stuck">';
                html += '<div class="diag-stuck-head"><span class="diag-stuck-code">run ' + Admin.escapeHtml(run.status || '') + '</span>';
                html += '<span class="diag-stuck-meta">' + Admin.escapeHtml((run.updated_at || '') + ' · conv #' + (run.conversation_id || 0) + ' · user #' + (run.user_id || 0)) + '</span></div>';
                html += '<div class="diag-stuck-body">run_id: ' + Admin.escapeHtml(run.run_id || '') + '<br>assistant_message_id: ' + Admin.escapeHtml(String(run.assistant_message_id || 0)) + '</div>';
                html += '</div>';
            });
            messages.forEach(function (message) {
                html += '<div class="diag-stuck">';
                html += '<div class="diag-stuck-head"><span class="diag-stuck-code">message ' + Admin.escapeHtml(message.status || '') + '</span>';
                html += '<span class="diag-stuck-meta">' + Admin.escapeHtml((message.updated_at || '') + ' · conv #' + (message.conversation_id || 0) + ' · user #' + (message.user_id || 0)) + '</span></div>';
                html += '<div class="diag-stuck-body">message_id: ' + Admin.escapeHtml(String(message.id || 0)) + '<br>' + Admin.escapeHtml(message.preview || '(空内容)') + '</div>';
                html += '</div>';
            });
            html += '</div>';
            stuckListEl.innerHTML = html;
        }).catch(function (err) {
            stuckStatusEl.textContent = err.message || '加载残留记录失败';
            stuckListEl.innerHTML = '<div class="diag-empty">加载失败</div>';
            Admin.showToast(stuckStatusEl.textContent, 'error');
        });
    }

    function repairStuckArtifacts() {
        repairStuckBtn.disabled = true;
        stuckStatusEl.textContent = '正在修复超时残留...';
        Admin.fetchJson(api, {
            method: 'POST',
            body: { action: 'repair_stuck', stale_seconds: 300 }
        }).then(function (json) {
            if (!json.success) throw new Error(json.message || '修复失败');
            var repair = (json.data && json.data.repair) || {};
            Admin.showToast('已停止任务 ' + (repair.runs_stopped || 0) + ' 条，取消消息 ' + (repair.messages_cancelled || 0) + ' 条', 'success');
            return loadStuckArtifacts();
        }).catch(function (err) {
            stuckStatusEl.textContent = err.message || '修复失败';
            Admin.showToast(stuckStatusEl.textContent, 'error');
        }).finally(function () {
            repairStuckBtn.disabled = false;
        });
    }

    function refreshAll() {
        loadOverview();
        loadRecentErrors();
        loadAgentActivity();
        loadStuckArtifacts();
    }

    document.getElementById('btn-refresh-all').addEventListener('click', refreshAll);
    document.getElementById('btn-refresh-overview').addEventListener('click', loadOverview);
    document.getElementById('btn-refresh-errors').addEventListener('click', loadRecentErrors);
    document.getElementById('btn-refresh-agent').addEventListener('click', loadAgentActivity);
    document.getElementById('btn-refresh-stuck').addEventListener('click', loadStuckArtifacts);
    repairStuckBtn.addEventListener('click', repairStuckArtifacts);

    refreshAll();
})();
</script>

<?php page_footer(); ?>
