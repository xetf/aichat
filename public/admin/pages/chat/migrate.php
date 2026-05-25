<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/_tabs.php';

if (!ADMIN_IS_SUPER) {
    http_response_code(403);
    echo '<p style="padding:40px;color:#ff4d4f;">权限不足，仅超级管理员可访问此页面。</p>';
    exit;
}

page_header('聊天数据库迁移', 'chat_migrate');
?>

<div class="page-header">
    <h1>聊天数据库迁移</h1>
</div>

<?php chat_admin_tabs('migrate'); ?>

<div class="card" style="margin-bottom:16px;">
    <div class="card-body">
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <button class="btn btn-primary" id="btn-run-migrate">执行全部待执行</button>
            <button class="btn btn-secondary" id="btn-mark-all">全部标记为已完成</button>
            <button class="btn btn-danger" id="btn-rollback" style="background:#ff4d4f;border-color:#ff4d4f;">回滚最后一个</button>
            <button class="btn btn-default" id="btn-refresh">刷新</button>
            <label style="font-size:13px;color:#888;margin-left:auto;cursor:pointer;display:flex;align-items:center;gap:6px;">
                <input type="checkbox" id="toggle-show-all"> 显示已完成的迁移
            </label>
        </div>
        <div id="migrate-summary" style="font-size:13px;color:#888;margin-top:8px;"></div>
        <div style="font-size:13px;color:#999;margin-top:8px;line-height:1.7;">
            迁移目录：<code>public/chat/migrations/</code>；目标数据库：<code>private/data/chat.sqlite</code>。
        </div>
    </div>
</div>

<div class="card" style="margin-bottom:16px;display:none;" id="result-card">
    <div class="card-body">
        <div id="migrate-result"></div>
    </div>
</div>

<div class="card">
    <div class="card-body" id="migrate-table-wrap">
        <p style="color:#aaa;text-align:center;padding:40px 0;">加载中...</p>
    </div>
</div>

<script>
(function () {
    var summary = document.getElementById('migrate-summary');
    var tableWrap = document.getElementById('migrate-table-wrap');
    var resultCard = document.getElementById('result-card');
    var resultDiv = document.getElementById('migrate-result');
    var showAllCb = document.getElementById('toggle-show-all');
    var allMigrations = [];

    function showResult(html, isError) {
        resultCard.style.display = '';
        resultDiv.innerHTML = '<div style="padding:12px 16px;border-radius:8px;font-size:13px;line-height:1.8;'
            + (isError
                ? 'background:rgba(255,77,79,0.08);border:1px solid rgba(255,77,79,0.3);color:#ff7875;'
                : 'background:rgba(56,158,13,0.08);border:1px solid rgba(56,158,13,0.3);color:#389e0d;')
            + '">' + html + '</div>';
    }

    function migrateAction(action, name) {
        return Admin.fetchJson('/chat/api/admin/migrate.php', {
            method: 'POST',
            body: name ? { action: action, name: name } : { action: action }
        });
    }

    function renderTable() {
        var showAll = showAllCb.checked;
        var list = showAll ? allMigrations : allMigrations.filter(function (m) {
            return !m.executed && m.name !== '001_create_chat_schema';
        });
        var pendingCount = allMigrations.filter(function (m) {
            return !m.executed && m.name !== '001_create_chat_schema';
        }).length;

        summary.textContent = '共 ' + allMigrations.length + ' 个聊天迁移，待执行 ' + pendingCount + ' 个';

        if (list.length === 0) {
            tableWrap.innerHTML = '<p style="color:#52c41a;text-align:center;padding:40px 0;">聊天数据库迁移已是最新状态</p>';
            return;
        }

        var html = '<table style="width:100%;border-collapse:collapse;font-size:13px;">';
        html += '<thead><tr style="border-bottom:1px solid #e8e8e8;">';
        html += '<th style="text-align:left;padding:10px 12px;color:#666;font-weight:600;">迁移名称</th>';
        html += '<th style="text-align:center;padding:10px 12px;color:#666;font-weight:600;width:90px;">状态</th>';
        html += '<th style="text-align:left;padding:10px 12px;color:#666;font-weight:600;width:180px;">执行时间</th>';
        html += '<th style="text-align:center;padding:10px 12px;color:#666;font-weight:600;width:200px;">操作</th>';
        html += '</tr></thead><tbody>';

        list.forEach(function (m) {
            var isExec = m.executed;
            var isBase = m.name === '001_create_chat_schema';
            html += '<tr style="border-bottom:1px solid #f0f0f0;' + (!isExec && !isBase ? 'background:rgba(250,173,20,0.04);' : '') + '">';
            html += '<td style="padding:10px 12px;font-family:monospace;font-size:12px;">' + Admin.escapeHtml(m.name) + '</td>';
            html += '<td style="padding:10px 12px;text-align:center;">'
                + (isExec
                    ? '<span style="display:inline-block;padding:2px 10px;border-radius:10px;font-size:11px;background:rgba(56,158,13,0.1);color:#52c41a;border:1px solid rgba(56,158,13,0.2);">已执行</span>'
                    : '<span style="display:inline-block;padding:2px 10px;border-radius:10px;font-size:11px;background:rgba(250,173,20,0.1);color:#faad14;border:1px solid rgba(250,173,20,0.3);">待执行</span>')
                + '</td>';
            html += '<td style="padding:10px 12px;color:#999;font-size:12px;">' + (m.executed_at ? Admin.escapeHtml(m.executed_at) : '—') + '</td>';
            html += '<td style="padding:10px 12px;text-align:center;">';
            if (!isExec && !isBase) {
                html += '<button class="btn-link" data-action="run" data-name="' + Admin.escapeHtml(m.name) + '">执行</button>';
                html += '<button class="btn-link" style="color:#888;" data-action="mark" data-name="' + Admin.escapeHtml(m.name) + '">标记已完成</button>';
            } else {
                html += '<span style="color:#ccc;font-size:12px;">—</span>';
            }
            html += '</td></tr>';
        });

        html += '</tbody></table>';
        tableWrap.innerHTML = html;
    }

    function loadStatus() {
        tableWrap.innerHTML = '<p style="color:#aaa;text-align:center;padding:40px 0;">加载中...</p>';
        summary.textContent = '';
        Admin.fetchJson('/chat/api/admin/migrate.php')
            .then(function (data) {
                if (!data.success) {
                    tableWrap.innerHTML = '<p style="color:#ff4d4f;padding:20px;">加载失败: ' + Admin.escapeHtml(data.message || '未知错误') + '</p>';
                    return;
                }
                allMigrations = data.data.migrations || [];
                renderTable();
            })
            .catch(function (err) {
                tableWrap.innerHTML = '<p style="color:#ff4d4f;padding:20px;">加载失败: ' + Admin.escapeHtml(err.message) + '</p>';
            });
    }

    tableWrap.addEventListener('click', function (event) {
        var button = event.target.closest('button[data-action]');
        if (!button) return;
        var action = button.dataset.action;
        var name = button.dataset.name;
        var message = action === 'run' ? '确定要执行聊天迁移「' + name + '」？' : '将聊天迁移「' + name + '」标记为已完成？';
        Admin.confirmDialog(message).then(function (ok) {
            if (!ok) return;
            migrateAction(action === 'run' ? 'run_single' : 'mark_executed', name)
                .then(function (data) {
                    if (!data.success) showResult('操作失败：' + Admin.escapeHtml(data.message || '未知错误'), true);
                    else showResult('操作完成：' + Admin.escapeHtml(name), false);
                    loadStatus();
                })
                .catch(function (err) { showResult('请求失败：' + Admin.escapeHtml(err.message), true); });
        });
    });

    showAllCb.addEventListener('change', renderTable);

    document.getElementById('btn-run-migrate').addEventListener('click', function () {
        var btn = this;
        Admin.confirmDialog('确定执行所有待执行聊天迁移？').then(function (ok) {
            if (!ok) return;
            btn.disabled = true; btn.textContent = '执行中...';
            resultCard.style.display = 'none';
            migrateAction('run').then(function (data) {
                btn.disabled = false; btn.textContent = '执行全部待执行';
                if (!data.success) {
                    showResult('执行失败：' + Admin.escapeHtml(data.message || '未知错误'), true);
                    return;
                }
                var d = data.data || {};
                if (!d.count) showResult(Admin.escapeHtml(d.message || '所有聊天迁移已是最新状态'), false);
                else showResult('成功执行 ' + d.count + ' 个聊天迁移：<br>' + (d.executed || []).map(Admin.escapeHtml).join('<br>'), false);
                loadStatus();
            }).catch(function (err) {
                btn.disabled = false; btn.textContent = '执行全部待执行';
                showResult('请求失败：' + Admin.escapeHtml(err.message), true);
            });
        });
    });

    document.getElementById('btn-mark-all').addEventListener('click', function () {
        Admin.confirmDialog('将所有待执行聊天迁移标记为已完成？\n\n这不会实际执行迁移代码。').then(function (ok) {
            if (!ok) return;
            migrateAction('mark_all_executed').then(function (data) {
                if (!data.success) showResult('标记失败：' + Admin.escapeHtml(data.message || '未知错误'), true);
                else showResult('已标记 ' + ((data.data && data.data.count) || 0) + ' 个聊天迁移为已完成', false);
                loadStatus();
            }).catch(function (err) { showResult('请求失败：' + Admin.escapeHtml(err.message), true); });
        });
    });

    document.getElementById('btn-rollback').addEventListener('click', function () {
        Admin.confirmDialog('确定要回滚最后一个聊天迁移？\n\n此操作可能修改聊天数据库，请确认已备份。').then(function (ok) {
            if (!ok) return;
            migrateAction('rollback').then(function (data) {
                if (!data.success) showResult('回滚失败：' + Admin.escapeHtml(data.message || '未知错误'), true);
                else showResult('已回滚：' + Admin.escapeHtml(data.data.rolled_back), false);
                loadStatus();
            }).catch(function (err) { showResult('请求失败：' + Admin.escapeHtml(err.message), true); });
        });
    });

    document.getElementById('btn-refresh').addEventListener('click', function () {
        resultCard.style.display = 'none';
        loadStatus();
    });

    loadStatus();
})();
</script>

<?php page_footer(); ?>
