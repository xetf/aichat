<?php
/**
 * @file admin/pages/settings/prompts.php
 * @brief AI 提示词管理页。
 */

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

page_header('AI 提示词', 'ai_prompts');
?>

<div class="page-header">
    <div>
        <h1>AI 提示词</h1>
        <p style="color:#888;font-size:13px;margin-top:6px;">集中管理前台 AI 生成、深度解析、继续追问和学习规划使用的提示词。</p>
    </div>
    <div style="display:flex;gap:8px;">
        <button class="btn btn-primary" id="btn-apply-all">↓ 全部应用代码最新默认值</button>
        <button class="btn btn-secondary" id="btn-restore-all">全部恢复默认</button>
    </div>
</div>

<div class="card">
    <div class="card-body" id="prompts-body">
        <p style="color:#aaa;text-align:center;padding:40px 0;">加载中...</p>
    </div>
</div>

<script>
(function () {
    var container = document.getElementById('prompts-body');
    var promptMap = {};

    function promptId(key) {
        return 'prompt-' + key.replace(/[^a-z0-9_-]/gi, '-');
    }

    function loadPrompts() {
        Admin.fetchJson('/api/admin/prompts.php')
            .then(function (resp) {
                if (!resp.success) {
                    container.innerHTML = '<p style="color:#ff4d4f;">加载失败</p>';
                    return;
                }

                var prompts = (resp.data && resp.data.prompts) || [];
                promptMap = {};
                prompts.forEach(function (item) { promptMap[item.key] = item; });
                renderPrompts(prompts);
            })
            .catch(function (err) {
                container.innerHTML = '<p style="color:#ff4d4f;">加载失败: ' + Admin.escapeHtml(err.message) + '</p>';
            });
    }

    function renderPrompts(prompts) {
        if (!prompts.length) {
            container.innerHTML = '<p style="color:#aaa;text-align:center;padding:40px 0;">暂无提示词定义。</p>';
            return;
        }

        var groups = {};
        prompts.forEach(function (item) {
            if (!groups[item.group]) groups[item.group] = [];
            groups[item.group].push(item);
        });

        var html = '';
        Object.keys(groups).forEach(function (groupName) {
            html += '<div class="settings-group">';
            html += '<div class="settings-group-title">' + Admin.escapeHtml(groupName) + '</div>';
            groups[groupName].forEach(function (item) {
                var id = promptId(item.key);
                var placeholders = (item.placeholders || []).map(function (p) {
                    return '<code>{' + Admin.escapeHtml(p) + '}</code>';
                }).join(' ');

                html += '<div class="prompt-editor" data-key="' + Admin.escapeHtml(item.key) + '">';
                html += '<div class="prompt-editor__head">';
                html += '<div><strong>' + Admin.escapeHtml(item.title) + '</strong>';
                html += item.is_custom ? ' <span class="badge badge-source-ai_realtime">已自定义</span>' : ' <span class="badge badge-draft">默认</span>';
                html += '<div class="setting-desc">' + Admin.escapeHtml(item.description) + '</div>';
                if (placeholders) {
                    html += '<div class="setting-desc">可用占位符：' + placeholders + '</div>';
                }
                html += '</div>';
                html += '<div style="font-size:12px;color:#aaa;">' + Admin.escapeHtml(item.key) + '</div>';
                html += '</div>';
                html += '<textarea id="' + id + '" class="prompt-editor__textarea">' + Admin.escapeHtml(item.content || '') + '</textarea>';
                html += '<div class="prompt-editor__actions" style="margin-top:8px;">';
                html += '<select class="form-control" style="max-width:260px;height:32px;" data-template-select="' + Admin.escapeHtml(item.key) + '">';
                html += '<option value="">代码默认模板</option>';
                (item.templates || []).forEach(function (tpl) {
                    html += '<option value="' + tpl.id + '"' + (tpl.is_active ? ' selected' : '') + '>' + Admin.escapeHtml((tpl.is_active ? '✓ ' : '') + tpl.name) + '</option>';
                });
                html += '</select>';
                html += '<button class="btn btn-sm" data-action="activate-template" data-key="' + Admin.escapeHtml(item.key) + '">使用所选模板</button>';
                html += '<button class="btn btn-sm" data-action="save-template" data-key="' + Admin.escapeHtml(item.key) + '">保存当前为模板</button>';
                html += '</div>';
                html += '<div class="prompt-editor__actions">';
                html += '<button class="btn btn-primary btn-sm" data-action="save" data-key="' + Admin.escapeHtml(item.key) + '">保存</button>';
                html += '<button class="btn btn-sm" style="background:#e6f4ff;color:#1677ff;border:1px solid #91caff;" data-action="apply-default" data-key="' + Admin.escapeHtml(item.key) + '">↓ 应用代码默认值</button>';
                html += '<button class="btn btn-secondary btn-sm" data-action="restore" data-key="' + Admin.escapeHtml(item.key) + '">恢复默认</button>';
                html += '<span class="prompt-editor__status" id="' + id + '-status"></span>';
                html += '</div>';
                html += '</div>';
            });
            html += '</div>';
        });

        container.innerHTML = html;
    }

    function setStatus(key, text, ok) {
        var el = document.getElementById(promptId(key) + '-status');
        if (!el) return;
        el.textContent = text;
        el.style.color = ok ? '#389e0d' : '#ff4d4f';
    }

    function savePrompt(key) {
        var textarea = document.getElementById(promptId(key));
        if (!textarea) return;

        setStatus(key, '保存中...', true);
        Admin.fetchJson('/api/admin/prompts.php', {
            method: 'POST',
            body: { key: key, content: textarea.value }
        }).then(function (resp) {
            if (resp.success) {
                Admin.showToast('提示词已保存', 'success');
                loadPrompts();
            } else {
                setStatus(key, resp.message || '保存失败', false);
            }
        }).catch(function () {
            setStatus(key, '网络错误', false);
        });
    }

    function restorePrompt(key) {
        Admin.confirmDialog('确定将这个提示词恢复为默认版本吗？').then(function (ok) {
            if (!ok) return;

            Admin.fetchJson('/api/admin/prompts.php?action=restore', {
                method: 'POST',
                body: { key: key }
            }).then(function (resp) {
                if (resp.success) {
                    Admin.showToast('已恢复默认', 'success');
                    loadPrompts();
                } else {
                    setStatus(key, resp.message || '恢复失败', false);
                }
            }).catch(function () {
                setStatus(key, '网络错误', false);
            });
        });
    }

    container.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-action]');
        if (!btn) return;

        var key = btn.getAttribute('data-key');
        if (btn.getAttribute('data-action') === 'save') {
            savePrompt(key);
        } else if (btn.getAttribute('data-action') === 'restore') {
            restorePrompt(key);
        } else if (btn.getAttribute('data-action') === 'apply-default') {
            applyDefault(key);
        } else if (btn.getAttribute('data-action') === 'save-template') {
            saveTemplate(key);
        } else if (btn.getAttribute('data-action') === 'activate-template') {
            activateTemplate(key);
        }
    });

    function applyDefault(key) {
        Admin.confirmDialog('将「' + key + '」的内容替换为代码中最新的默认值？替换后可继续编辑再保存。').then(function (ok) {
            if (!ok) return;
            setStatus(key, '写入中...', true);
            Admin.fetchJson('/api/admin/prompts.php?action=apply-default', {
                method: 'POST',
                body: { key: key }
            }).then(function (resp) {
                if (resp.success) {
                    Admin.showToast('已写入代码默认值', 'success');
                    loadPrompts();
                } else {
                    setStatus(key, resp.message || '写入失败', false);
                }
            }).catch(function () {
                setStatus(key, '网络错误', false);
            });
        });
    }

    function saveTemplate(key) {
        var textarea = document.getElementById(promptId(key));
        if (!textarea) return;
        var name = window.prompt('请输入模板名称：');
        if (!name) return;

        setStatus(key, '保存模板中...', true);
        Admin.fetchJson('/api/admin/prompts.php?action=save-template', {
            method: 'POST',
            body: { key: key, name: name, content: textarea.value }
        }).then(function (resp) {
            if (resp.success) {
                Admin.showToast('模板已保存', 'success');
                loadPrompts();
            } else {
                setStatus(key, resp.message || '保存模板失败', false);
            }
        }).catch(function () {
            setStatus(key, '网络错误', false);
        });
    }

    function activateTemplate(key) {
        var select = container.querySelector('[data-template-select="' + key + '"]');
        var templateId = select ? select.value : '';
        var action = templateId ? 'activate-template' : 'use-default-template';
        var body = templateId ? { key: key, template_id: templateId } : { key: key };

        setStatus(key, '切换模板中...', true);
        Admin.fetchJson('/api/admin/prompts.php?action=' + action, {
            method: 'POST',
            body: body
        }).then(function (resp) {
            if (resp.success) {
                Admin.showToast(templateId ? '模板已启用' : '已使用默认模板', 'success');
                loadPrompts();
            } else {
                setStatus(key, resp.message || '切换失败', false);
            }
        }).catch(function () {
            setStatus(key, '网络错误', false);
        });
    }

    document.getElementById('btn-apply-all').addEventListener('click', function () {
        Admin.confirmDialog('将全部提示词替换为代码中最新的默认值？替换后可逐个继续编辑再保存。').then(function (ok) {
            if (!ok) return;
            Admin.fetchJson('/api/admin/prompts.php?action=apply-all-defaults', {
                method: 'POST',
                body: {}
            }).then(function (resp) {
                if (resp.success) {
                    Admin.showToast('全部提示词已写入代码默认值', 'success');
                    loadPrompts();
                } else {
                    Admin.showToast(resp.message || '写入失败', 'error');
                }
            }).catch(function () {
                Admin.showToast('网络错误', 'error');
            });
        });
    });

    document.getElementById('btn-restore-all').addEventListener('click', function () {
        Admin.confirmDialog('确定将全部提示词恢复为默认版本吗？').then(function (ok) {
            if (!ok) return;

            Admin.fetchJson('/api/admin/prompts.php?action=restore-all', {
                method: 'POST',
                body: {}
            }).then(function (resp) {
                if (resp.success) {
                    Admin.showToast('全部提示词已恢复默认', 'success');
                    loadPrompts();
                } else {
                    Admin.showToast(resp.message || '恢复失败', 'error');
                }
            }).catch(function () {
                Admin.showToast('网络错误', 'error');
            });
        });
    });

    loadPrompts();
})();
</script>

<?php page_footer(); ?>
