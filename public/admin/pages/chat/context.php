<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/_tabs.php';

if (!ADMIN_IS_SUPER) {
    http_response_code(403);
    echo '<p style="padding:40px;color:#ff4d4f;">权限不足，仅超级管理员可访问此页面。</p>';
    exit;
}

page_header('上下文调试', 'chat_context');
?>

<div class="page-header">
    <h1>上下文调试</h1>
    <div>
        <button class="btn btn-secondary" id="btn-refresh-context" title="重新加载用户、会话和助手回复列表；不会修改数据。">刷新列表</button>
    </div>
</div>

<?php chat_admin_tabs('context'); ?>

<style>
.ctx-help { display:inline-flex; align-items:center; justify-content:center; width:18px; height:18px; border-radius:50%; border:1px solid #d8d1ea; color:#5b21b6; background:#faf7ff; font-size:12px; cursor:help; margin-left:4px; }
.ctx-layout { display:grid; grid-template-columns:minmax(320px,0.9fr) minmax(0,1.35fr); gap:16px; align-items:start; }
.ctx-select-grid { display:grid; grid-template-columns:1fr; gap:12px; }
.ctx-inline { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.ctx-summary-grid { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:10px; }
.ctx-metric { border:1px solid #eef0f4; border-radius:8px; padding:10px 12px; background:#fafafa; min-width:0; }
.ctx-metric span { display:block; color:#8a8f9c; font-size:12px; margin-bottom:4px; }
.ctx-metric strong { display:block; color:#1f2937; font-size:18px; word-break:break-all; }
.ctx-note { color:#7b7288; font-size:13px; line-height:1.7; background:#faf7ff; border:1px solid #e9ddff; border-radius:8px; padding:10px 12px; }
.ctx-tabs { display:flex; align-items:center; gap:8px; flex-wrap:wrap; margin-bottom:12px; }
.ctx-tab { border:1px solid #d9d9d9; background:#fff; color:#555; border-radius:6px; padding:7px 12px; cursor:pointer; font-size:13px; }
.ctx-tab.active { background:#5b21b6; color:#fff; border-color:#5b21b6; }
.ctx-panel { display:none; }
.ctx-panel.active { display:block; }
.ctx-message-list { display:flex; flex-direction:column; gap:10px; }
.ctx-message { border:1px solid #edf0f5; border-radius:8px; overflow:hidden; background:#fff; }
.ctx-message-head { display:flex; align-items:center; gap:8px; justify-content:space-between; background:#fafafa; padding:8px 10px; border-bottom:1px solid #edf0f5; }
.ctx-message-title { display:flex; align-items:center; gap:8px; min-width:0; }
.ctx-role { display:inline-flex; align-items:center; padding:2px 8px; border-radius:999px; font-size:12px; background:#eef2ff; color:#3730a3; }
.ctx-role.system { background:#fff7e6; color:#ad6800; }
.ctx-role.user { background:#e6f7ff; color:#0958d9; }
.ctx-role.assistant { background:#f6ffed; color:#389e0d; }
.ctx-tokens { color:#999; font-size:12px; white-space:nowrap; }
.ctx-message-body { white-space:pre-wrap; word-break:break-word; font-family:ui-monospace,SFMono-Regular,Consolas,monospace; font-size:12px; line-height:1.65; color:#2f3542; padding:10px 12px; max-height:360px; overflow:auto; }
.ctx-json { white-space:pre-wrap; word-break:break-word; font-family:ui-monospace,SFMono-Regular,Consolas,monospace; font-size:12px; line-height:1.65; background:#0f172a; color:#e5e7eb; border-radius:8px; padding:14px; overflow:auto; max-height:640px; }
.ctx-empty { color:#aaa; text-align:center; padding:34px 12px; }
.ctx-status { color:#888; font-size:13px; margin-left:auto; }
@media (max-width: 1120px) { .ctx-layout { grid-template-columns:1fr; } .ctx-summary-grid { grid-template-columns:repeat(2,minmax(0,1fr)); } }
@media (max-width: 640px) { .ctx-summary-grid { grid-template-columns:1fr; } }
</style>

<div class="ctx-layout">
    <div class="card">
        <div class="card-header">选择调试对象</div>
        <div class="card-body">
            <div class="ctx-select-grid">
                <div class="form-group">
                    <label>用户 <span class="ctx-help" title="只列出有聊天会话的用户。选择用户后会加载该用户的会话。">?</span></label>
                    <select id="ctx-user"></select>
                    <div class="hint">先选用户，再选会话。</div>
                </div>
                <div class="form-group">
                    <label>会话 <span class="ctx-help" title="会话按更新时间倒序排列。摘要状态会显示在选项里，便于挑有压缩历史的会话。">?</span></label>
                    <select id="ctx-conversation" disabled></select>
                    <div class="hint">选择你想检查上下文拼装的会话。</div>
                </div>
                <div class="form-group">
                    <label>助手回复 <span class="ctx-help" title="选择一条助手回复，系统会找到它对应的上一条用户消息，并重建当时生成回复前的上下文。">?</span></label>
                    <select id="ctx-message" disabled></select>
                    <div class="hint">一般选择出问题的那条回复。</div>
                </div>
                <div class="form-group">
                    <label>请求时间 <span class="ctx-help" title="默认使用助手回复创建时间。你也可以填当前时间，观察相对时间和过期记忆在现在会如何变化。">?</span></label>
                    <input type="text" id="ctx-request-now" placeholder="留空 = 使用助手回复时间">
                    <div class="hint">格式示例：2026-05-20 22:30:00。</div>
                </div>
                <div class="ctx-inline">
                    <button class="btn btn-primary" id="btn-build-context" disabled title="只重建并展示上下文，不请求模型，也不执行工具。">生成上下文预览</button>
                    <span class="ctx-help" title="用于检查最终会发给模型的 system/user/assistant 消息、摘要、记忆和预算裁剪情况。">?</span>
                    <button class="btn btn-secondary" id="btn-copy-json" disabled title="复制当前预览的诊断数据，便于排查或发给开发者分析。">复制诊断 JSON</button>
                    <span class="ctx-help" title="诊断 JSON 包含重建结果、token 估算、摘要/记忆注入情况，以及历史 run 元数据对照。">?</span>
                    <span class="ctx-status" id="ctx-status">请选择用户</span>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">预览摘要</div>
        <div class="card-body">
            <div class="ctx-summary-grid">
                <div class="ctx-metric"><span>最终消息数</span><strong id="ctx-messages-count">-</strong></div>
                <div class="ctx-metric"><span>估算 Prompt Tokens</span><strong id="ctx-token-count">-</strong></div>
                <div class="ctx-metric"><span>记忆注入</span><strong id="ctx-memory-count">-</strong></div>
                <div class="ctx-metric"><span>摘要分块</span><strong id="ctx-chunk-count">-</strong></div>
            </div>
            <div style="margin-top:12px;color:#777;font-size:13px;line-height:1.7;" id="ctx-preview-meta">
                生成预览后，这里会显示模型、会话、用户消息、助手消息和预算裁剪状态。
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">上下文内容</div>
    <div class="card-body">
        <div class="ctx-tabs">
            <button class="ctx-tab active" data-ctx-tab="final">最终消息 <span class="ctx-help" title="系统提示合并后、真正最接近发给模型的一组消息。">?</span></button>
            <button class="ctx-tab" data-ctx-tab="pre">合并前消息 <span class="ctx-help" title="查看全局提示、会话提示、时间提示、摘要、记忆、近期对话在合并系统提示前的分块。">?</span></button>
            <button class="ctx-tab" data-ctx-tab="diag">诊断 JSON <span class="ctx-help" title="包含预算、摘要、记忆、近期上下文选择数量，以及历史 run 记录的元数据。">?</span></button>
        </div>
        <div class="ctx-panel active" data-ctx-panel="final"><div class="ctx-empty">还没有生成预览</div></div>
        <div class="ctx-panel" data-ctx-panel="pre"><div class="ctx-empty">还没有生成预览</div></div>
        <div class="ctx-panel" data-ctx-panel="diag"><div class="ctx-empty">还没有生成预览</div></div>
    </div>
</div>

<script>
(function () {
    var api = '/chat/api/admin/context_debug.php';
    var userEl = document.getElementById('ctx-user');
    var convEl = document.getElementById('ctx-conversation');
    var msgEl = document.getElementById('ctx-message');
    var requestNowEl = document.getElementById('ctx-request-now');
    var statusEl = document.getElementById('ctx-status');
    var buildBtn = document.getElementById('btn-build-context');
    var copyBtn = document.getElementById('btn-copy-json');
    var lastPreview = null;

    function setStatus(text) { statusEl.textContent = text; }

    function option(label, value) {
        var opt = document.createElement('option');
        opt.value = value;
        opt.textContent = label;
        return opt;
    }

    function loadUsers() {
        setStatus('加载用户中...');
        userEl.innerHTML = '';
        convEl.innerHTML = '';
        msgEl.innerHTML = '';
        convEl.disabled = true;
        msgEl.disabled = true;
        buildBtn.disabled = true;
        return Admin.fetchJson(api + '?action=users').then(function (json) {
            if (!json.success) throw new Error(json.message || '加载用户失败');
            var users = (json.data && json.data.users) || [];
            if (!users.length) {
                userEl.appendChild(option('暂无聊天用户', ''));
                setStatus('暂无聊天用户');
                return;
            }
            userEl.appendChild(option('请选择用户', ''));
            users.forEach(function (u) {
                var name = (u.display_name || u.username || ('用户 #' + u.user_id));
                userEl.appendChild(option(name + ' · #' + u.user_id + ' · ' + (u.conversations || 0) + ' 个会话', u.user_id));
            });
            setStatus('请选择用户');
        }).catch(function (err) {
            setStatus(err.message || '加载用户失败');
            Admin.showToast(statusEl.textContent, 'error');
        });
    }

    function loadConversations() {
        var userId = userEl.value;
        convEl.innerHTML = '';
        msgEl.innerHTML = '';
        convEl.disabled = true;
        msgEl.disabled = true;
        buildBtn.disabled = true;
        if (!userId) {
            setStatus('请选择用户');
            return;
        }
        setStatus('加载会话中...');
        Admin.fetchJson(api + '?action=conversations&user_id=' + encodeURIComponent(userId)).then(function (json) {
            if (!json.success) throw new Error(json.message || '加载会话失败');
            var conversations = (json.data && json.data.conversations) || [];
            if (!conversations.length) {
                convEl.appendChild(option('暂无会话', ''));
                setStatus('该用户暂无会话');
                return;
            }
            convEl.disabled = false;
            convEl.appendChild(option('请选择会话', ''));
            conversations.forEach(function (c) {
                var flags = [];
                if (c.has_summary) flags.push('有摘要');
                if (c.archived) flags.push('已归档');
                convEl.appendChild(option('#' + c.id + ' · ' + c.title + (flags.length ? ' · ' + flags.join('/') : '') + ' · ' + c.updated_at, c.id));
            });
            setStatus('请选择会话');
        }).catch(function (err) {
            setStatus(err.message || '加载会话失败');
            Admin.showToast(statusEl.textContent, 'error');
        });
    }

    function loadMessages() {
        var userId = userEl.value;
        var conversationId = convEl.value;
        msgEl.innerHTML = '';
        msgEl.disabled = true;
        buildBtn.disabled = true;
        if (!userId || !conversationId) {
            setStatus('请选择会话');
            return;
        }
        setStatus('加载助手回复中...');
        Admin.fetchJson(api + '?action=messages&user_id=' + encodeURIComponent(userId) + '&conversation_id=' + encodeURIComponent(conversationId)).then(function (json) {
            if (!json.success) throw new Error(json.message || '加载消息失败');
            var messages = (json.data && json.data.messages) || [];
            if (!messages.length) {
                msgEl.appendChild(option('暂无助手回复', ''));
                setStatus('该会话暂无助手回复');
                return;
            }
            msgEl.disabled = false;
            msgEl.appendChild(option('请选择助手回复', ''));
            messages.forEach(function (m) {
                var preview = m.preview || '(空回复)';
                msgEl.appendChild(option('#' + m.id + ' · ' + m.created_at + ' · ' + preview, m.id));
            });
            setStatus('请选择助手回复');
        }).catch(function (err) {
            setStatus(err.message || '加载助手回复失败');
            Admin.showToast(statusEl.textContent, 'error');
        });
    }

    function updateBuildState() {
        buildBtn.disabled = !(userEl.value && convEl.value && msgEl.value);
        if (!buildBtn.disabled) setStatus('可以生成预览');
    }

    function renderPreview(preview) {
        lastPreview = preview;
        copyBtn.disabled = false;
        var rebuilt = (preview.diagnostics && preview.diagnostics.rebuilt) || {};
        var memory = rebuilt.memory_context || {};
        var summary = rebuilt.summary_context || {};
        document.getElementById('ctx-messages-count').textContent = rebuilt.context_message_count_final || 0;
        document.getElementById('ctx-token-count').textContent = rebuilt.prompt_tokens_estimate_final || 0;
        document.getElementById('ctx-memory-count').textContent = memory.injected_count || 0;
        document.getElementById('ctx-chunk-count').textContent = summary.chunks_injected || 0;
        var meta = [];
        meta.push('会话 #' + preview.conversation.id + '：' + preview.conversation.title);
        meta.push('用户消息 #' + preview.user_message.id);
        meta.push('助手消息 #' + preview.assistant_message.id);
        meta.push('模型：' + ((preview.provider.name || '') + ' / ' + (preview.provider.model || '')).trim());
        meta.push('请求时间：' + preview.request_time);
        if (memory.skipped_reason) meta.push('记忆状态：' + memory.skipped_reason);
        if (rebuilt.recent_context && rebuilt.recent_context.dropped_by_budget) meta.push('近期消息预算丢弃：' + rebuilt.recent_context.dropped_by_budget);
        document.getElementById('ctx-preview-meta').textContent = meta.join('；');
        renderMessagePanel('final', preview.messages.final || []);
        renderMessagePanel('pre', preview.messages.pre_merge || []);
        renderJsonPanel(preview.diagnostics || {});
        setStatus('预览已生成');
    }

    function renderMessagePanel(name, messages) {
        var panel = document.querySelector('[data-ctx-panel="' + name + '"]');
        if (!messages.length) {
            panel.innerHTML = '<div class="ctx-empty">没有消息</div>';
            return;
        }
        var html = '<div class="ctx-message-list">';
        messages.forEach(function (m) {
            var role = Admin.escapeHtml(m.role || '');
            html += '<div class="ctx-message">';
            html += '<div class="ctx-message-head"><div class="ctx-message-title">';
            html += '<span class="ctx-role ' + role + '">' + role + '</span>';
            html += '<span class="ctx-tokens">#' + m.index + ' · ' + (m.content_type || 'text') + '</span>';
            html += '</div><span class="ctx-tokens">' + (m.tokens || 0) + ' tokens</span></div>';
            html += '<div class="ctx-message-body">' + Admin.escapeHtml(m.text || '') + '</div>';
            html += '</div>';
        });
        html += '</div>';
        panel.innerHTML = html;
    }

    function renderJsonPanel(data) {
        document.querySelector('[data-ctx-panel="diag"]').innerHTML =
            '<pre class="ctx-json">' + Admin.escapeHtml(JSON.stringify(data, null, 2)) + '</pre>';
    }

    function buildPreview() {
        if (buildBtn.disabled) return;
        setStatus('生成预览中...');
        buildBtn.disabled = true;
        Admin.fetchJson(api, {
            method: 'POST',
            body: {
                action: 'preview',
                user_id: userEl.value,
                conversation_id: convEl.value,
                assistant_message_id: msgEl.value,
                request_now: requestNowEl.value.trim()
            }
        }).then(function (json) {
            if (!json.success) throw new Error(json.message || '生成预览失败');
            renderPreview(json.data.preview);
        }).catch(function (err) {
            setStatus(err.message || '生成预览失败');
            Admin.showToast(statusEl.textContent, 'error');
        }).finally(function () {
            updateBuildState();
        });
    }

    document.querySelectorAll('[data-ctx-tab]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var tab = btn.dataset.ctxTab;
            document.querySelectorAll('[data-ctx-tab]').forEach(function (b) { b.classList.toggle('active', b === btn); });
            document.querySelectorAll('[data-ctx-panel]').forEach(function (p) { p.classList.toggle('active', p.dataset.ctxPanel === tab); });
        });
    });

    userEl.addEventListener('change', loadConversations);
    convEl.addEventListener('change', loadMessages);
    msgEl.addEventListener('change', updateBuildState);
    buildBtn.addEventListener('click', buildPreview);
    document.getElementById('btn-refresh-context').addEventListener('click', loadUsers);
    copyBtn.addEventListener('click', function () {
        if (!lastPreview) return;
        navigator.clipboard.writeText(JSON.stringify(lastPreview.diagnostics || {}, null, 2)).then(function () {
            Admin.showToast('诊断 JSON 已复制', 'success');
        }).catch(function () {
            Admin.showToast('复制失败，请手动选择文本', 'error');
        });
    });

    loadUsers();
})();
</script>

<?php page_footer(); ?>
