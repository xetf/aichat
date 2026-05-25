<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/_tabs.php';

if (!ADMIN_IS_SUPER) {
    http_response_code(403);
    echo '<p style="padding:40px;color:#ff4d4f;">权限不足，仅超级管理员可访问此页面。</p>';
    exit;
}

page_header('技能管理', 'chat_skills');
?>

<div class="page-header">
    <h1>技能管理</h1>
</div>

<?php chat_admin_tabs('skills'); ?>

<div class="card" style="margin-bottom:16px;">
    <div class="card-body">
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <button class="btn btn-primary" id="btn-new-skill">新增技能</button>
            <button class="btn btn-default" id="btn-refresh">刷新</button>
            <span id="skill-summary" style="font-size:13px;color:#888;margin-left:auto;"></span>
        </div>
        <div style="font-size:13px;color:#999;margin-top:10px;line-height:1.7;">
            技能以 markdown 文件存储在 <code>private/data/chat-skills/</code>，每个文件描述一个工作流：什么时候用、需要哪些工具、最终怎么产出。<br>
            内置技能可以编辑或禁用，新增的技能会立即出现在“可用技能”列表中。
        </div>
    </div>
</div>

<div class="card" style="margin-bottom:16px;display:none;" id="skill-result-card">
    <div class="card-body">
        <div id="skill-result"></div>
    </div>
</div>

<div class="card">
    <div class="card-body" id="skill-table-wrap">
        <p style="color:#aaa;text-align:center;padding:40px 0;">加载中...</p>
    </div>
</div>

<div class="modal" id="skill-modal" style="display:none;position:fixed;inset:0;z-index:100;background:rgba(15,23,42,0.42);align-items:flex-start;justify-content:center;padding:48px 16px;overflow:auto;">
    <div style="background:#fff;border-radius:14px;max-width:780px;width:100%;box-shadow:0 30px 60px rgba(0,0,0,0.2);">
        <div style="padding:16px 20px;border-bottom:1px solid #eef2f7;display:flex;align-items:center;gap:12px;">
            <strong id="skill-modal-title" style="font-size:15px;">新增技能</strong>
            <button type="button" class="btn btn-default" style="margin-left:auto;padding:4px 10px;" data-skill-action="cancel">关闭</button>
        </div>
        <div style="padding:18px 20px;display:flex;flex-direction:column;gap:14px;">
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
                <label style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
                    <span>技能 name <small style="color:#94a3b8;">英文/数字/下划线</small></span>
                    <input type="text" id="skill-name" autocomplete="off" placeholder="make_word_report" style="padding:8px 10px;border:1px solid #e2e8f0;border-radius:8px;">
                </label>
                <label style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
                    <span>显示标题</span>
                    <input type="text" id="skill-title" autocomplete="off" placeholder="生成 Word 报告" style="padding:8px 10px;border:1px solid #e2e8f0;border-radius:8px;">
                </label>
            </div>
            <label style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
                <span>简介 / 触发说明 <small style="color:#94a3b8;">告诉模型什么时候用这个技能</small></span>
                <textarea id="skill-description" rows="2" placeholder="当用户要求生成报告、方案、总结文档时使用" style="padding:8px 10px;border:1px solid #e2e8f0;border-radius:8px;resize:vertical;"></textarea>
            </label>
            <div style="display:grid;grid-template-columns:1fr 1fr;gap:14px;">
                <label style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
                    <span>所需工具 <small style="color:#94a3b8;">逗号分隔</small></span>
                    <input type="text" id="skill-tools" autocomplete="off" placeholder="create_markdown, create_html" style="padding:8px 10px;border:1px solid #e2e8f0;border-radius:8px;">
                </label>
                <label style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
                    <span>触发关键词 <small style="color:#94a3b8;">逗号分隔</small></span>
                    <input type="text" id="skill-triggers" autocomplete="off" placeholder="生成报告, 写文档" style="padding:8px 10px;border:1px solid #e2e8f0;border-radius:8px;">
                </label>
            </div>
            <label style="display:flex;align-items:center;gap:8px;font-size:13px;">
                <input type="checkbox" id="skill-enabled" checked> 启用此技能
            </label>
            <label style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
                <span>技能正文（Markdown）<small style="color:#94a3b8;">描述使用场景、流程、输出要求</small></span>
                <textarea id="skill-body" rows="14" placeholder="## 使用场景\n\n当用户...\n\n## 执行流程\n\n1. ...\n" style="padding:10px 12px;border:1px solid #e2e8f0;border-radius:10px;font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:12px;line-height:1.7;"></textarea>
            </label>
        </div>
        <div style="padding:14px 20px;border-top:1px solid #eef2f7;display:flex;align-items:center;gap:10px;">
            <span style="font-size:12px;color:#94a3b8;" id="skill-modal-hint"></span>
            <button type="button" class="btn btn-default" style="margin-left:auto;" data-skill-action="cancel">取消</button>
            <button type="button" class="btn btn-primary" id="skill-save-btn">保存</button>
        </div>
    </div>
</div>

<script>
(function () {
    var resultCard = document.getElementById('skill-result-card');
    var resultDiv = document.getElementById('skill-result');
    var summary = document.getElementById('skill-summary');
    var tableWrap = document.getElementById('skill-table-wrap');
    var modal = document.getElementById('skill-modal');
    var modalTitle = document.getElementById('skill-modal-title');
    var modalHint = document.getElementById('skill-modal-hint');
    var btnSave = document.getElementById('skill-save-btn');
    var skills = [];
    var editingOriginalName = null;

    function showResult(html, isError) {
        resultCard.style.display = '';
        resultDiv.innerHTML = '<div style="padding:12px 16px;border-radius:8px;font-size:13px;line-height:1.8;'
            + (isError
                ? 'background:rgba(255,77,79,0.08);border:1px solid rgba(255,77,79,0.3);color:#ff7875;'
                : 'background:rgba(56,158,13,0.08);border:1px solid rgba(56,158,13,0.3);color:#389e0d;')
            + '">' + html + '</div>';
    }

    function callApi(body, method) {
        var options = { method: method || 'POST' };
        if (body) {
            options.body = body;
        }
        return Admin.fetchJson('/chat/api/admin/skills.php', options);
    }

    function loadSkills() {
        tableWrap.innerHTML = '<p style="color:#aaa;text-align:center;padding:40px 0;">加载中...</p>';
        summary.textContent = '';
        Admin.fetchJson('/chat/api/admin/skills.php')
            .then(function (data) {
                if (!data.success) {
                    tableWrap.innerHTML = '<p style="color:#ff4d4f;padding:20px;">加载失败：' + Admin.escapeHtml(data.message || '未知错误') + '</p>';
                    return;
                }
                skills = (data.data && data.data.skills) || [];
                renderTable();
            })
            .catch(function (err) {
                tableWrap.innerHTML = '<p style="color:#ff4d4f;padding:20px;">加载失败：' + Admin.escapeHtml(err.message) + '</p>';
            });
    }

    function renderTable() {
        var total = skills.length;
        var enabledCount = skills.filter(function (s) { return s.enabled; }).length;
        summary.textContent = '共 ' + total + ' 个技能，启用 ' + enabledCount + ' 个';

        if (!total) {
            tableWrap.innerHTML = '<p style="color:#94a3b8;text-align:center;padding:40px 0;">还没有技能，点击「新增技能」创建第一个。</p>';
            return;
        }

        var html = '<table style="width:100%;border-collapse:collapse;font-size:13px;">';
        html += '<thead><tr style="border-bottom:1px solid #e8e8e8;">';
        html += '<th style="text-align:left;padding:10px 12px;color:#666;font-weight:600;width:170px;">name</th>';
        html += '<th style="text-align:left;padding:10px 12px;color:#666;font-weight:600;">标题 / 描述</th>';
        html += '<th style="text-align:left;padding:10px 12px;color:#666;font-weight:600;width:180px;">所需工具</th>';
        html += '<th style="text-align:center;padding:10px 12px;color:#666;font-weight:600;width:90px;">状态</th>';
        html += '<th style="text-align:center;padding:10px 12px;color:#666;font-weight:600;width:220px;">操作</th>';
        html += '</tr></thead><tbody>';

        skills.forEach(function (s) {
            html += '<tr style="border-bottom:1px solid #f0f0f0;">';
            html += '<td style="padding:10px 12px;font-family:monospace;font-size:12px;">' + Admin.escapeHtml(s.name) + '</td>';
            html += '<td style="padding:10px 12px;">'
                + '<div style="font-weight:600;">' + Admin.escapeHtml(s.title || s.name) + '</div>'
                + (s.description ? '<div style="color:#94a3b8;font-size:12px;margin-top:2px;">' + Admin.escapeHtml(s.description) + '</div>' : '')
                + '</td>';
            html += '<td style="padding:10px 12px;color:#475569;font-size:12px;">'
                + (Array.isArray(s.tools) && s.tools.length ? s.tools.map(Admin.escapeHtml).join(', ') : '—')
                + '</td>';
            html += '<td style="padding:10px 12px;text-align:center;">'
                + (s.enabled
                    ? '<span style="display:inline-block;padding:2px 10px;border-radius:10px;font-size:11px;background:rgba(56,158,13,0.1);color:#52c41a;border:1px solid rgba(56,158,13,0.2);">已启用</span>'
                    : '<span style="display:inline-block;padding:2px 10px;border-radius:10px;font-size:11px;background:rgba(148,163,184,0.15);color:#94a3b8;border:1px solid rgba(148,163,184,0.3);">已禁用</span>')
                + '</td>';
            html += '<td style="padding:10px 12px;text-align:center;">'
                + '<button class="btn-link" data-action="edit" data-name="' + Admin.escapeHtml(s.name) + '">编辑</button>'
                + '<button class="btn-link" data-action="toggle" data-name="' + Admin.escapeHtml(s.name) + '">' + (s.enabled ? '禁用' : '启用') + '</button>'
                + '<button class="btn-link" style="color:#ff7875;" data-action="delete" data-name="' + Admin.escapeHtml(s.name) + '">删除</button>'
                + '</td>';
            html += '</tr>';
        });

        html += '</tbody></table>';
        tableWrap.innerHTML = html;
    }

    function openModal(skill) {
        editingOriginalName = skill ? skill.name : null;
        modalTitle.textContent = skill ? '编辑技能：' + skill.name : '新增技能';
        modalHint.textContent = skill ? '保存后会更新 ' + skill.file : '保存后会生成 markdown 文件';
        document.getElementById('skill-name').value = skill ? skill.name : '';
        document.getElementById('skill-title').value = skill ? (skill.title || '') : '';
        document.getElementById('skill-description').value = skill ? (skill.description || '') : '';
        document.getElementById('skill-tools').value = skill && Array.isArray(skill.tools) ? skill.tools.join(', ') : '';
        document.getElementById('skill-triggers').value = skill && Array.isArray(skill.triggers) ? skill.triggers.join(', ') : '';
        document.getElementById('skill-enabled').checked = skill ? !!skill.enabled : true;
        document.getElementById('skill-body').value = skill ? (skill.body || '') : '## 使用场景\n\n当用户...\n\n## 执行流程\n\n1. ...';
        modal.style.display = 'flex';
    }

    function closeModal() {
        modal.style.display = 'none';
        editingOriginalName = null;
    }

    function parseList(value) {
        return String(value || '')
            .split(/[,，]+/)
            .map(function (item) { return item.trim(); })
            .filter(function (item) { return item !== ''; });
    }

    function saveSkill() {
        var payload = {
            action: 'save',
            original_name: editingOriginalName,
            skill: {
                name: document.getElementById('skill-name').value.trim(),
                title: document.getElementById('skill-title').value.trim(),
                description: document.getElementById('skill-description').value.trim(),
                tools: parseList(document.getElementById('skill-tools').value),
                triggers: parseList(document.getElementById('skill-triggers').value),
                enabled: document.getElementById('skill-enabled').checked,
                body: document.getElementById('skill-body').value
            }
        };
        btnSave.disabled = true;
        btnSave.textContent = '保存中…';
        callApi(payload).then(function (data) {
            btnSave.disabled = false;
            btnSave.textContent = '保存';
            if (!data.success) {
                showResult('保存失败：' + Admin.escapeHtml(data.message || '未知错误'), true);
                return;
            }
            showResult('已保存：' + Admin.escapeHtml(payload.skill.name), false);
            closeModal();
            loadSkills();
        }).catch(function (err) {
            btnSave.disabled = false;
            btnSave.textContent = '保存';
            showResult('请求失败：' + Admin.escapeHtml(err.message), true);
        });
    }

    tableWrap.addEventListener('click', function (event) {
        var btn = event.target.closest('button[data-action]');
        if (!btn) return;
        var action = btn.dataset.action;
        var name = btn.dataset.name;
        var skill = skills.find(function (s) { return s.name === name; });
        if (!skill) return;
        if (action === 'edit') {
            openModal(skill);
        } else if (action === 'toggle') {
            callApi({ action: 'toggle', name: name, enabled: !skill.enabled }).then(function (data) {
                if (!data.success) showResult('操作失败：' + Admin.escapeHtml(data.message || '未知错误'), true);
                else showResult('已' + (skill.enabled ? '禁用' : '启用') + '：' + Admin.escapeHtml(name), false);
                loadSkills();
            }).catch(function (err) { showResult('请求失败：' + Admin.escapeHtml(err.message), true); });
        } else if (action === 'delete') {
            Admin.confirmDialog('确定删除技能「' + name + '」？此操作会删除对应的 markdown 文件。').then(function (ok) {
                if (!ok) return;
                callApi({ action: 'delete', name: name }).then(function (data) {
                    if (!data.success) showResult('删除失败：' + Admin.escapeHtml(data.message || '未知错误'), true);
                    else showResult('已删除：' + Admin.escapeHtml(name), false);
                    loadSkills();
                }).catch(function (err) { showResult('请求失败：' + Admin.escapeHtml(err.message), true); });
            });
        }
    });

    modal.addEventListener('click', function (event) {
        var target = event.target;
        if (target === modal) {
            closeModal();
            return;
        }
        var cancelBtn = target.closest('[data-skill-action="cancel"]');
        if (cancelBtn) {
            closeModal();
        }
    });

    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape' && modal.style.display !== 'none') {
            closeModal();
        }
    });

    document.getElementById('btn-new-skill').addEventListener('click', function () { openModal(null); });
    document.getElementById('btn-refresh').addEventListener('click', function () {
        resultCard.style.display = 'none';
        loadSkills();
    });
    btnSave.addEventListener('click', saveSkill);

    loadSkills();
})();
</script>

<?php page_footer(); ?>
