<?php
/**
 * @file admin/pages/settings/ai.php
 * @brief AI 提供商管理页 — JS fetch 调用 /api/admin/ai_providers.php
 *        内置 DeepSeek / OpenRouter 预设模板，一键填入默认配置
 */

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

page_header('AI 提供商', 'ai_providers');
?>

<div class="page-header">
    <h1>AI 提供商</h1>
    <button class="btn btn-primary" id="btn-add">+ 新增提供商</button>
</div>

<div class="card" id="form-card" style="display:none;">
    <div class="card-header" id="form-title">新增 AI 提供商</div>
    <div class="card-body">
        <input type="hidden" id="prov-id">
        <div class="form-row">
            <div class="form-group" style="flex:1;">
                <label>名称</label>
                <input type="text" id="prov-name" placeholder="例如：我的 DeepSeek">
            </div>
            <div class="form-group" style="flex:1;">
                <label>提供商类型</label>
                <select id="prov-type">
                    <option value="openai_compatible">OpenAI 兼容（自动适配，推荐）</option>
                    <option value="deepseek">DeepSeek（预设）</option>
                    <option value="openrouter">OpenRouter（预设）</option>
                </select>
                <div class="hint" id="template-desc" style="margin-top:4px;"></div>
            </div>
        </div>
        <div class="form-group">
            <label>接口地址 <span class="hint">（OpenAI 兼容自动适配：可只填到 host 或 /v1，测试连通性会自动探测正确端点）</span></label>
            <input type="text" id="prov-url" placeholder="例如 https://api.openai.com 或 https://your-gateway.com/v1">
            <div class="hint" id="url-suggest" style="display:none;margin-top:6px;padding:6px 10px;border:1px dashed #faad14;border-radius:4px;background:#fffbe6;">
                <span id="url-suggest-text" style="color:#d46b08;"></span>
                <button type="button" class="btn-link" id="url-suggest-apply" style="margin-left:8px;color:#1890ff;cursor:pointer;">应用此 URL</button>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group" style="flex:1;">
                <label>API Key <span class="hint">（必填）</span></label>
                <input type="password" id="prov-key" placeholder="sk-xxx" autocomplete="off">
            </div>
            <div class="form-group" style="flex:1;">
                <label>模型名称</label>
                <input type="text" id="prov-model" placeholder="deepseek-v4-flash">
            </div>
        </div>
        <div class="form-group">
            <label>推理强度（深度思考） <span class="hint">（决定追问开关默认状态与传给模型的 reasoning_effort 值）</span></label>
            <input type="text" id="prov-reasoning-effort" list="reasoning-effort-options" placeholder="留空 = 未设置（开关默认关，可手动开启）" autocomplete="off">
            <datalist id="reasoning-effort-options">
                <option value="none" label="非推理模型（前端开关置灰禁用）"></option>
                <option value="low" label="低强度"></option>
                <option value="medium" label="中等强度"></option>
                <option value="high" label="高强度"></option>
                <option value="xhigh" label="超高（部分模型私有档位）"></option>
                <option value="max" label="最高（部分模型私有档位）"></option>
            </datalist>
            <div class="hint" style="margin-top:4px;line-height:1.6;">
                <strong>取值说明</strong>：<br>
                · <code>none</code> → 标记为非推理模型，<strong>前端追问的"思考模式"开关将置灰不可用</strong>。<br>
                · <code>low</code> / <code>medium</code> / <code>high</code> → OpenAI 标准枚举。<br>
                · <code>xhigh</code> / <code>max</code> / 自定义字符串 → 部分中转/魔改模型支持的私有档位，按字面值传给模型。<br>
                · 留空 → 不主动配置，前端开关默认关闭，开启时不会向 API 注入 reasoning_effort 字段。
            </div>
        </div>
        <div id="advanced-section" style="display:none;">
            <div class="form-row">
                <div class="form-group" style="flex:1;">
                    <label>扩展参数 <span class="hint">（JSON）</span></label>
                    <textarea id="prov-extra-params" rows="3" style="font-family:monospace;font-size:12px;">{}</textarea>
                </div>
                <div class="form-group" style="flex:1;">
                    <label>额外请求头 <span class="hint">（JSON）</span></label>
                    <textarea id="prov-extra-headers" rows="3" style="font-family:monospace;font-size:12px;">{}</textarea>
                </div>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group" style="flex:0 0 auto;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="prov-active" checked> 启用
                </label>
            </div>
        </div>
        <div class="form-actions">
            <button class="btn btn-primary" id="btn-save">保存</button>
            <button class="btn btn-secondary" id="btn-test-provider">测试连通性</button>
            <span id="form-status" style="font-size:13px;color:#888;"></span>
            <button class="btn btn-link" id="btn-cancel" style="margin-left:auto;">取消</button>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-body" id="list-body">
        <p style="color:#aaa;text-align:center;padding:40px 0;">加载中...</p>
    </div>
</div>

<script>
(function () {
    var container = document.getElementById('list-body');
    var formCard = document.getElementById('form-card');
    var editingId = null;

    // ===== 预设模板 =====
    var TEMPLATES = {
        deepseek: {
            name: 'DeepSeek 官方',
            base_url: 'https://api.deepseek.com/chat/completions',
            model: 'deepseek-v4-flash',
            extra_params: '{"thinking":{"type":"disabled"}}',
            extra_headers: '{}',
            desc: 'DeepSeek 官方 API 直连。自动附带 thinking 参数（可在扩展参数中改为 enabled 开启思考模式）。'
        },
        openrouter: {
            name: 'OpenRouter',
            base_url: 'https://openrouter.ai/api/v1/chat/completions',
            model: 'deepseek/deepseek-chat',
            extra_params: '{}',
            extra_headers: '{"X-Title":"Marx Nexus"}',
            desc: 'OpenRouter 聚合网关。模型名格式为 提供商/模型名，如 deepseek/deepseek-chat。如需添加 HTTP-Referer 可在扩展请求头中手动配置。'
        },
        openai_compatible: {
            name: '',
            base_url: '',
            model: '',
            extra_params: '{}',
            extra_headers: '{}',
            desc: 'OpenAI 兼容接口（含中转网关）。只需填密钥、模型名、URL；URL 可只到 host 或 /v1，保存与测试时会自动补 /chat/completions。'
        }
    };

    function applyTemplate(type) {
        var t = TEMPLATES[type];
        if (!t) return;

        document.getElementById('prov-name').value = t.name;
        document.getElementById('prov-url').value = t.base_url;
        document.getElementById('prov-model').value = t.model;
        document.getElementById('prov-extra-params').value = t.extra_params;
        document.getElementById('prov-extra-headers').value = t.extra_headers;
        document.getElementById('template-desc').textContent = t.desc;

        // 预设模板隐藏高级选项，自定义模式显示
        var isCustom = (type === 'openai_compatible');
        document.getElementById('advanced-section').style.display = isCustom ? '' : 'none';
    }

    // 提供商类型切换事件
    document.getElementById('prov-type').addEventListener('change', function () {
        if (!editingId) {
            applyTemplate(this.value);
        }
    });

    // ===== 列表加载 =====
    function loadList() {
        Admin.fetchJson('/api/admin/ai_providers.php')
            .then(function (data) {
                if (!data.success) { container.innerHTML = '<p style="color:#ff4d4f;">加载失败</p>'; return; }
                var list = data.data.providers || [];
                if (list.length === 0) {
                    container.innerHTML = '<p style="color:#aaa;text-align:center;padding:40px 0;">暂无提供商，请点击上方按钮新增。</p>';
                    return;
                }
                var html = '<table class="data-table"><thead><tr>'
                    + '<th>名称</th><th>类型</th><th>模型</th><th>接口地址</th><th>状态</th><th>操作</th>'
                    + '</tr></thead><tbody>';
                list.forEach(function (p) {
                    var badges = [];
                    if (p.is_default == 1) badges.push('<span class="badge badge-published">默认</span>');
                    if (p.is_active == 1) badges.push('<span class="badge badge-source-manual">启用</span>');
                    else badges.push('<span class="badge badge-archived">停用</span>');
                    var typeLabel = {deepseek:'DeepSeek',openrouter:'OpenRouter',openai_compatible:'OpenAI兼容'}[p.provider_type] || p.provider_type;

                    // 推理强度小标签
                    var effort = (p.reasoning_effort || '').trim();
                    var effortBadge = '';
                    if (effort.toLowerCase() === 'none') {
                        effortBadge = ' <span class="badge badge-archived" title="标记为非推理模型，前端开关将置灰">非推理</span>';
                    } else if (effort !== '') {
                        effortBadge = ' <span class="badge badge-published" title="reasoning_effort = ' + Admin.escapeHtml(effort) + '">💡 ' + Admin.escapeHtml(effort) + '</span>';
                    }

                    html += '<tr>'
                        + '<td><strong>' + Admin.escapeHtml(p.name) + '</strong>' + effortBadge + '</td>'
                        + '<td>' + Admin.escapeHtml(typeLabel) + '</td>'
                        + '<td><code style="font-size:12px;">' + Admin.escapeHtml(p.model) + '</code></td>'
                        + '<td style="font-size:12px;color:#888;max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="' + Admin.escapeHtml(p.base_url) + '">' + Admin.escapeHtml(p.base_url) + '</td>'
                        + '<td>' + badges.join(' ') + '</td>'
                        + '<td style="white-space:nowrap;">'
                        + '<button class="btn-link" data-action="edit" data-id="' + p.id + '">编辑</button>'
                        + '<button class="btn-link" data-action="test" data-id="' + p.id + '">测试</button>';
                    if (p.is_default != 1) {
                        html += '<button class="btn-link" data-action="set-default" data-id="' + p.id + '">设为默认</button>';
                    }
                    html += '<button class="btn-link danger" data-action="delete" data-id="' + p.id + '">删除</button>'
                        + '</td></tr>';
                });
                html += '</tbody></table>';
                container.innerHTML = html;
            })
            .catch(function (err) {
                container.innerHTML = '<p style="color:#ff4d4f;">加载失败: ' + err.message + '</p>';
            });
    }

    // ===== 表单显示/隐藏 =====
    function showForm(data) {
        data = data || {};
        editingId = data.id || null;
        var type = data.provider_type || 'openai_compatible';
        var isEdit = !!editingId;
        hideUrlSuggest();

        document.getElementById('form-title').textContent = isEdit ? '编辑 AI 提供商' : '新增 AI 提供商';
        document.getElementById('prov-id').value = editingId || '';
        document.getElementById('prov-type').value = type;
        document.getElementById('prov-key').value = data.api_key || '';
        document.getElementById('prov-active').checked = isEdit ? (data.is_active != 0) : true;
        document.getElementById('form-status').textContent = '';

        if (isEdit) {
            // 编辑模式：保留数据库中的值
            document.getElementById('prov-name').value = data.name || '';
            document.getElementById('prov-url').value = data.base_url || '';
            document.getElementById('prov-model').value = data.model || '';
            document.getElementById('prov-extra-params').value = data.extra_params || '{}';
            document.getElementById('prov-extra-headers').value = data.extra_headers || '{}';
            document.getElementById('prov-reasoning-effort').value = data.reasoning_effort || '';
            var t = TEMPLATES[type];
            document.getElementById('template-desc').textContent = t ? t.desc : '';
            document.getElementById('advanced-section').style.display = (type === 'openai_compatible') ? '' : 'none';
        } else {
            // 新增模式：应用模板预设
            applyTemplate(type);
            document.getElementById('prov-reasoning-effort').value = '';
        }

        formCard.style.display = '';
        formCard.scrollIntoView({ behavior: 'smooth' });
    }

    function hideForm() {
        formCard.style.display = 'none';
        editingId = null;
    }

    function collectForm() {
        return {
            id: editingId || undefined,
            name: document.getElementById('prov-name').value.trim(),
            provider_type: document.getElementById('prov-type').value,
            base_url: document.getElementById('prov-url').value.trim(),
            api_key: document.getElementById('prov-key').value.trim(),
            model: document.getElementById('prov-model').value.trim(),
            extra_params: document.getElementById('prov-extra-params').value.trim(),
            extra_headers: document.getElementById('prov-extra-headers').value.trim(),
            reasoning_effort: document.getElementById('prov-reasoning-effort').value.trim(),
            is_active: document.getElementById('prov-active').checked ? 1 : 0,
            is_default: editingId ? undefined : 0
        };
    }

    // ===== 保存 =====
    function saveProvider() {
        var payload = collectForm();
        var isNew = !editingId;
        var method = isNew ? 'POST' : 'PUT';
        var status = document.getElementById('form-status');
        status.textContent = '保存中...';

        Admin.fetchJson('/api/admin/ai_providers.php', { method: method, body: payload })
            .then(function (data) {
                if (data.success) {
                    status.textContent = data.message || '保存成功';
                    status.style.color = '#389e0d';
                    hideForm();
                    loadList();
                    Admin.showToast(data.message || '保存成功', 'success');
                } else {
                    status.textContent = data.message || '保存失败';
                    status.style.color = '#ff4d4f';
                }
            })
            .catch(function (err) {
                status.textContent = '网络错误';
                status.style.color = '#ff4d4f';
            });
    }

    // ===== 连通性测试 =====
    function testProvider(id) {
        var status = document.getElementById('form-status');
        status.textContent = '测试中（自动尝试多个 URL 候选...）';
        status.style.color = '#888';
        hideUrlSuggest();

        var body = id ? { id: id } : collectForm();

        Admin.fetchJson('/api/admin/ai_providers.php?action=test', { method: 'POST', body: body })
            .then(function (data) {
                if (!data.success) { status.textContent = '测试失败'; status.style.color = '#ff4d4f'; return; }
                var result = data.data;
                if (result.connectivity) {
                    status.textContent = result.message;
                    status.style.color = '#389e0d';
                    Admin.showToast('连接成功', 'success');
                    // 若成功的 URL 与表单当前不一致，提示用户一键应用
                    if (result.suggested_url && document.getElementById('prov-url').value.trim() !== result.suggested_url) {
                        showUrlSuggest(result.suggested_url, '探测到工作 URL：' + result.suggested_url);
                    }
                } else {
                    status.textContent = result.message;
                    status.style.color = '#d46b08';
                }
            })
            .catch(function (err) {
                status.textContent = '测试请求失败: ' + err.message;
                status.style.color = '#ff4d4f';
            });
    }

    // ===== URL 建议小条 =====
    function showUrlSuggest(url, text) {
        var box = document.getElementById('url-suggest');
        var msg = document.getElementById('url-suggest-text');
        var apply = document.getElementById('url-suggest-apply');
        if (!box || !msg || !apply) return;
        msg.textContent = text;
        apply.onclick = function () {
            document.getElementById('prov-url').value = url;
            hideUrlSuggest();
            Admin.showToast('已应用建议 URL，记得保存', 'success');
        };
        box.style.display = '';
    }
    function hideUrlSuggest() {
        var box = document.getElementById('url-suggest');
        if (box) box.style.display = 'none';
    }

    // ===== 删除 =====
    function deleteProvider(id) {
        Admin.confirmDialog('确定删除此提供商吗？此操作不可恢复。').then(function (ok) {
            if (!ok) return;
            Admin.fetchJson('/api/admin/ai_providers.php?id=' + id, { method: 'DELETE' })
                .then(function (data) {
                    if (data.success) { Admin.showToast('已删除', 'success'); loadList(); }
                    else { Admin.showToast(data.message || '删除失败', 'error'); }
                });
        });
    }

    // ===== 设为默认 =====
    function setDefault(id) {
        Admin.confirmDialog('设为默认提供商？').then(function (ok) {
            if (!ok) return;
            Admin.fetchJson('/api/admin/ai_providers.php?action=set-default', {
                method: 'POST', body: { id: id }
            }).then(function (resp) {
                if (resp.success) { Admin.showToast('已设为默认提供商', 'success'); loadList(); }
            });
        });
    }

    // ===== 表格操作事件委托 =====
    container.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-action]');
        if (!btn) return;
        var action = btn.getAttribute('data-action');
        var id = parseInt(btn.getAttribute('data-id'));

        if (action === 'edit') {
            Admin.fetchJson('/api/admin/ai_providers.php')
                .then(function (data) {
                    var list = (data.data && data.data.providers) || [];
                    var found = list.find(function (p) { return p.id == id; });
                    if (found) showForm(found);
                });
        } else if (action === 'test') {
            testProvider(id === editingId ? null : id);
        } else if (action === 'delete') {
            deleteProvider(id);
        } else if (action === 'set-default') {
            setDefault(id);
        }
    });

    // ===== 按钮事件绑定 =====
    document.getElementById('btn-add').addEventListener('click', function () { showForm(); });
    document.getElementById('btn-cancel').addEventListener('click', hideForm);
    document.getElementById('btn-save').addEventListener('click', saveProvider);
    document.getElementById('btn-test-provider').addEventListener('click', function () { testProvider(null); });

    loadList();
})();
</script>

<?php page_footer(); ?>
