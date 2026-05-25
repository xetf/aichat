<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/_tabs.php';

if (!ADMIN_IS_SUPER) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

page_header('模型配置', 'chat_models');
?>

<div class="page-header">
    <h1>模型配置</h1>
    <a class="btn btn-secondary" href="/chat/" target="_blank" rel="noopener">打开聊天前台</a>
</div>

<?php chat_admin_tabs('models'); ?>

<style>
.chat-model-toolbar { display:flex; align-items:center; gap:10px; flex-wrap:wrap; }
.chat-model-toolbar h3 { margin:0; font-size:16px; }
.chat-model-code { font-family:ui-monospace,SFMono-Regular,Consolas,monospace; font-size:12px; }
.vendor-grid { display:grid; grid-template-columns:1fr; gap:14px; }
.vendor-card { border:1px solid #edf0f5; border-radius:8px; background:#fff; overflow:hidden; }
.vendor-card__head { display:flex; justify-content:space-between; gap:12px; padding:14px 16px; background:#fafafa; border-bottom:1px solid #f0f0f0; }
.vendor-card__title { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.vendor-card__title strong { font-size:15px; color:#1f2937; }
.vendor-card__meta { margin-top:6px; color:#6b7280; font-size:12px; line-height:1.6; word-break:break-all; }
.vendor-card__body { padding:0; }
.vendor-actions { display:flex; align-items:center; gap:8px; flex-wrap:wrap; justify-content:flex-end; }
.cap-section { background:#fafafa; border:1px solid #f0f0f0; border-radius:8px; padding:14px 16px; margin-bottom:14px; }
.cap-section-title { display:flex; align-items:center; justify-content:space-between; font-weight:600; font-size:13px; color:#444; margin-bottom:10px; }
.cap-grid-clean { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:8px 18px; }
.cap-option { display:flex; align-items:flex-start; gap:10px; padding:10px 12px; background:#fff; border:1px solid #f0f0f0; border-radius:8px; cursor:pointer; }
.cap-option span { display:flex; flex-direction:column; gap:3px; line-height:1.35; }
.cap-option strong { font-size:13px; color:#333; }
.cap-option small { font-size:12px; color:#888; }
.cap-num-grid { display:grid; grid-template-columns:repeat(2,1fr); gap:10px 18px; }
.cap-num-grid .form-group { margin:0; }
.preset-row { display:flex; gap:8px; flex-wrap:wrap; padding-top:4px; }
.preset-chip { display:inline-flex; align-items:center; gap:6px; padding:5px 10px; background:#f0f4ff; border:1px solid #d0dffd; border-radius:16px; font-size:12px; cursor:pointer; transition:all .15s; }
.preset-chip:hover { background:#e0eaff; border-color:#9bb8f5; }
.detect-pill { display:inline-flex; align-items:center; gap:4px; padding:3px 10px; background:#e6f7e6; border:1px solid #b6e3b6; border-radius:12px; font-size:12px; color:#2d6a2d; margin-left:8px; }
.cap-badge { display:inline-block; padding:2px 7px; background:#eef2f7; border-radius:4px; font-size:11px; color:#555; margin-right:4px; margin-bottom:3px; }
.visibility-chip { display:inline-flex; align-items:center; gap:6px; padding:5px 9px; border-radius:14px; background:#f8fafc; border:1px solid #e2e8f0; font-size:12px; margin:0 6px 6px 0; }
.model-muted { color:#94a3b8; font-size:12px; }
.help-dot { display:inline-flex; align-items:center; justify-content:center; width:18px; height:18px; border-radius:50%; background:#eef2f7; color:#64748b; font-size:12px; cursor:help; margin-left:6px; }
.frontend-order-wrap { border:1px solid #edf0f5; border-radius:8px; overflow:hidden; }
.frontend-order-list { max-height:420px; overflow:auto; }
.frontend-order-list .data-table { margin:0; }
.frontend-order-list tr.is-muted { opacity:.58; }
.frontend-order-section + .frontend-order-section { border-top:1px solid #edf0f5; }
.frontend-order-section__head { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:10px 16px; background:#fafafa; color:#475569; font-size:13px; font-weight:600; }
.frontend-order-hidden { background:#fcfcfd; }
.order-rank { display:inline-flex; align-items:center; justify-content:center; min-width:30px; height:24px; border-radius:12px; background:#eef2ff; color:#344054; font-size:12px; font-weight:600; }
.allowlist-tools { display:flex; gap:8px; align-items:center; flex-wrap:wrap; margin-bottom:12px; }
.allowlist-user-list { border:1px solid #edf0f5; border-radius:8px; max-height:420px; overflow:auto; background:#fff; }
.allowlist-user-row { display:flex; align-items:center; gap:10px; padding:9px 12px; border-bottom:1px solid #f1f5f9; cursor:pointer; }
.allowlist-user-row:last-child { border-bottom:0; }
.allowlist-user-row:hover { background:#f8fafc; }
.allowlist-user-row small { color:#94a3b8; margin-left:auto; }
@media (max-width:900px) {
    .vendor-card__head { flex-direction:column; }
    .cap-grid-clean, .cap-num-grid { grid-template-columns:1fr; }
}
</style>

<div class="card" style="margin-bottom:16px;">
    <div class="card-header">
        <div class="chat-model-toolbar" style="justify-content:space-between;">
            <h3>模型职责分配</h3>
            <button type="button" class="btn btn-primary" id="btn-save-model-settings" title="保存标题、记忆、向量等专用模型选择">保存模型职责</button>
        </div>
    </div>
    <div class="card-body">
        <div class="form-row">
            <div class="form-group" style="flex:1;">
                <label>标题生成专用模型</label>
                <select id="chat-title-provider"><option value="0">跟当前聊天模型一致</option></select>
                <div class="hint">用于新对话自动生成短标题。建议用非推理、速度快、成本低的小模型。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label>记忆 / 摘要专用模型</label>
                <select id="chat-memory-provider"><option value="0">跟主默认模型一致</option></select>
                <div class="hint">用于会话摘要、文件提炼、记忆提取和治理重算。建议用长上下文模型。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label>Embedding 专用模型</label>
                <select id="chat-embedding-provider"><option value="0">不启用向量检索</option></select>
                <div class="hint">只列出勾选了 Embedding 能力的模型。向量用于记忆相关度排序。</div>
            </div>
        </div>
        <div class="form-row">
            <div class="form-group" style="flex:0 0 220px;">
                <label>Embedding top-K</label>
                <input type="number" id="chat-embedding-topk" min="1" max="50" step="1" value="8">
            </div>
            <div class="form-group" style="flex:1;">
                <div id="model-settings-status" class="hint"></div>
            </div>
        </div>
    </div>
</div>

<div class="card" style="margin-bottom:16px;">
    <div class="card-body">
        <div class="chat-model-toolbar" style="justify-content:space-between;align-items:flex-start;">
            <div style="min-width:260px;max-width:760px;">
                <h3>厂商分组模型</h3>
                <div class="hint" style="margin-top:6px;">同一 <code>base_url</code> 自动归为一组。厂商统一维护 URL / Key / 协议类型，模型只维护显示名、model id、推理强度和能力配置。</div>
            </div>
            <div class="chat-model-toolbar" style="justify-content:flex-end;">
                <input type="text" id="vendor-search" name="chat_vendor_filter_text" placeholder="搜索厂商或模型" autocomplete="off" autocapitalize="off" spellcheck="false" data-lpignore="true" style="min-width:220px;">
                <button type="button" class="btn btn-secondary" id="btn-clear-vendor-search" title="清空当前搜索过滤，显示全部厂商">清空筛选</button>
                <select id="visibility-user-select" style="min-width:190px;"><option value="0">选择用户</option></select>
                <button type="button" class="btn btn-secondary" id="btn-refresh-models" title="重新加载厂商、模型、用户可见性规则">刷新</button>
                <button type="button" class="btn btn-secondary" id="btn-vendor-add" title="新增一个共享 URL / Key 的厂商组">+ 厂商</button>
                <button type="button" class="btn btn-primary" id="btn-prov-add" title="在当前页面弹窗新增模型">+ 模型</button>
            </div>
        </div>
    </div>
</div>

<div class="card" style="margin-bottom:16px;">
    <div class="card-header">
        <div class="chat-model-toolbar" style="justify-content:space-between;">
            <h3>前台模型排序 <span class="help-dot" title="前台模型下拉按这里的全局顺序读取；停用、隐藏、用户可见性规则只负责过滤，不会单独改变排序。">?</span></h3>
            <span id="frontend-order-summary" class="hint"></span>
        </div>
    </div>
    <div class="card-body">
        <div class="hint" style="margin-bottom:10px;">这里是平铺顺序，不按厂商分组。点击上移 / 下移会改变前台真实模型下拉顺序；如果选中了用户，会标出该用户最终能看到哪些模型。</div>
        <div class="frontend-order-wrap">
            <div id="frontend-order-list" class="frontend-order-list">
                <p style="color:#aaa;text-align:center;padding:28px 0;">加载中...</p>
            </div>
        </div>
    </div>
</div>

<div class="card" style="margin-bottom:16px;">
    <div class="card-header">
        <div class="chat-model-toolbar" style="justify-content:space-between;">
            <h3>用户可见性</h3>
            <span id="visibility-summary" class="hint"></span>
        </div>
    </div>
    <div class="card-body">
        <div class="form-row">
            <div class="form-group" style="flex:1;">
                <label>当前用户</label>
                <select id="visibility-user-select-2"><option value="0">选择用户</option></select>
                <div class="hint">选中用户后，可在厂商或模型行里设置“隐藏 / 恢复”。未命中规则默认可见。</div>
            </div>
            <div class="form-group" style="flex:2;">
                <label>最终可见模型</label>
                <div id="visibility-effective" class="chat-model-code" style="min-height:40px;padding:10px 12px;background:#fafafa;border:1px solid #f0f0f0;border-radius:8px;">请选择一个用户。</div>
            </div>
        </div>
        <div id="visibility-rules" class="hint">暂无规则。</div>
    </div>
</div>

<div class="card">
    <div class="card-body" id="vendors-list">
        <p style="color:#aaa;text-align:center;padding:40px 0;">加载中...</p>
    </div>
</div>

<div class="modal" id="vendor-modal" style="display:none;position:fixed;inset:0;z-index:120;background:rgba(15,23,42,0.42);align-items:flex-start;justify-content:center;padding:48px 16px;overflow:auto;">
    <div class="modal-dialog" style="width:760px;max-width:96vw;">
        <div class="modal-dialog__header">
            <strong id="vendor-modal-title">新增厂商</strong>
            <button type="button" class="modal-dialog__close" data-vendor-action="cancel">&times;</button>
        </div>
        <div class="modal-dialog__body">
            <input type="hidden" id="vendor-id">
            <div class="form-row">
                <div class="form-group" style="flex:1;">
                    <label>厂商名称</label>
                    <input type="text" id="vendor-name" placeholder="例如：OpenAI / DeepSeek / OpenRouter">
                </div>
                <div class="form-group" style="flex:1;">
                    <label>协议类型</label>
                    <select id="vendor-type">
                        <option value="openai_compatible">OpenAI 兼容</option>
                        <option value="deepseek">DeepSeek</option>
                        <option value="openrouter">OpenRouter</option>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label>共享根地址（base_url）</label>
                <input type="text" id="vendor-url" placeholder="https://api.xxx.com 或 https://api.xxx.com/v1">
                <div class="hint">这里只填厂商根地址和可选版本目录，不再填 /chat/completions、/responses 或 /images/generations。</div>
                <div class="hint">同一厂商下的全部模型共用 URL / Key；真实调用路径由每个模型自己的“调用端点”决定。</div>
            </div>
            <div class="form-row">
                <div class="form-group" style="flex:1;">
                    <label>API Key <span class="hint">（编辑时留空 = 沿用旧值）</span></label>
                    <input type="password" id="vendor-key" autocomplete="off" placeholder="sk-xxx">
                    <div class="hint" id="vendor-key-mask"></div>
                </div>
                <div class="form-group" style="flex:1;">
                    <label>排序</label>
                    <input type="number" id="vendor-sort-order" min="0" step="1" value="0">
                </div>
            </div>
            <div class="form-group">
                <div style="display:flex;gap:18px;flex-wrap:wrap;">
                    <label><input type="checkbox" id="vendor-active" checked> 启用</label>
                    <label><input type="checkbox" id="vendor-visible" checked> 前台可见</label>
                </div>
            </div>
            <div class="hint">测试端点会用该厂商下第一个模型探测常见端点，结果只作参考，不会自动改配置。</div>
        </div>
        <div class="modal-dialog__footer">
            <span id="vendor-status" class="hint" style="margin-right:auto;"></span>
            <button type="button" class="btn btn-secondary" data-vendor-action="cancel">取消</button>
            <button type="button" class="btn btn-secondary" id="btn-vendor-test">测试连通性</button>
            <button type="button" class="btn btn-primary" id="btn-vendor-save">保存厂商</button>
        </div>
    </div>
</div>

<div class="modal" id="provider-form-card" style="display:none;position:fixed;inset:0;z-index:121;background:rgba(15,23,42,0.42);align-items:flex-start;justify-content:center;padding:40px 16px;overflow:auto;">
    <div class="modal-dialog" style="width:980px;max-width:98vw;">
        <div class="modal-dialog__header">
            <strong id="provider-form-title">新增模型</strong>
            <button type="button" class="modal-dialog__close" data-provider-action="cancel">&times;</button>
        </div>
        <div class="modal-dialog__body">
            <input type="hidden" id="prov-id">
            <div class="cap-section">
                <div class="cap-section-title">厂商与预设</div>
                <div class="form-row">
                    <div class="form-group" style="flex:1;">
                        <label>所属厂商</label>
                        <select id="prov-vendor-id"></select>
                        <div class="hint">URL / Key 由厂商统一管理。添加同厂商模型时不用重复填写连接信息。</div>
                    </div>
                    <div class="form-group" style="flex:1;">
                        <label>一键预设</label>
                        <div class="preset-row" id="preset-row"><span class="hint">加载中...</span></div>
                    </div>
                </div>
            </div>

            <div class="cap-section">
                <div class="cap-section-title">基础信息</div>
                <div class="form-row">
                    <div class="form-group" style="flex:1;">
                        <label>显示名</label>
                        <input type="text" id="prov-name" placeholder="例如：GPT-4o mini 国内线路">
                    </div>
                    <div class="form-group" style="flex:1;">
                        <label>模型 ID <span class="hint" id="detect-pill" style="display:none;"></span></label>
                        <div style="display:flex;gap:8px;">
                            <input type="text" id="prov-model" placeholder="gpt-4o-mini" style="flex:1;">
                            <button type="button" class="btn btn-secondary" id="btn-prov-detect" title="按模型名自动识别能力">自动识别</button>
                        </div>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group" style="flex:1;">
                        <label>推理强度</label>
                        <input type="text" id="prov-reasoning-effort" list="reasoning-effort-options" placeholder="none / low / medium / high / 留空">
                        <datalist id="reasoning-effort-options">
                            <option value="none"></option><option value="low"></option><option value="medium"></option>
                            <option value="high"></option><option value="xhigh"></option><option value="max"></option>
                        </datalist>
                        <div class="hint"><code>none</code> 会被当成非推理模型；其他值原样透传给后端调用。</div>
                    </div>
                    <div class="form-group" style="flex:1;">
                        <label>调用端点</label>
                        <select id="prov-endpoint-path">
                            <option value="/v1/chat/completions">/v1/chat/completions</option>
                            <option value="/chat/completions">/chat/completions</option>
                            <option value="/v1/responses">/v1/responses</option>
                            <option value="/responses">/responses</option>
                            <option value="/v1/images/generations">/v1/images/generations</option>
                            <option value="/images/generations">/images/generations</option>
                            <option value="/v1/images/edits">/v1/images/edits</option>
                            <option value="/images/edits">/images/edits</option>
                            <option value="/v1/embeddings">/v1/embeddings</option>
                            <option value="/embeddings">/embeddings</option>
                        </select>
                        <div class="hint">厂商填根 URL，模型在这里手动选择真实接口；测试只测这个端点。</div>
                    </div>
                </div>
                <div class="form-row">
                    <div class="form-group" style="flex:1;">
                        <label>图标 / 简介</label>
                        <input type="text" id="prov-icon" placeholder="图标或图片 URL">
                        <input type="text" id="prov-description" placeholder="一句话说明这个模型的用途" style="margin-top:8px;">
                    </div>
                </div>
            </div>

            <div class="cap-section">
                <div class="cap-section-title">能力配置</div>
                <div class="cap-grid-clean">
                    <label class="cap-option"><input type="checkbox" id="cap-in-image"><span><strong>图像输入</strong><small>允许图片直接进入当前聊天模型上下文。</small></span></label>
                    <label class="cap-option"><input type="checkbox" id="cap-in-image-tool"><span><strong>工具素材图片</strong><small>纯文本模型也可上传图片，但图片只交给 Agent 图片工具。</small></span></label>
                    <label class="cap-option"><input type="checkbox" id="cap-in-file"><span><strong>文件解析</strong><small>允许上传文本类文件并注入上下文。</small></span></label>
                    <label class="cap-option"><input type="checkbox" id="cap-out-image"><span><strong>图像生成</strong><small>允许走画图流程。</small></span></label>
                    <label class="cap-option"><input type="checkbox" id="cap-reasoning"><span><strong>推理能力</strong><small>打开后前台可用思考模式。</small></span></label>
                    <label class="cap-option"><input type="checkbox" id="cap-reasoning-status-only"><span><strong>仅思考状态</strong><small>只显示状态，不返回思考正文。</small></span></label>
                    <label class="cap-option"><input type="checkbox" id="cap-embedding"><span><strong>Embedding</strong><small>用于记忆相关度和向量检索。</small></span></label>
                </div>
                <div class="cap-num-grid" id="image-input-extra-row" style="margin-top:10px;display:none;">
                    <div class="form-group"><label>单次最多图片张数</label><input type="number" id="cap-max-img-input" min="0" step="1" value="0"></div>
                    <div class="form-group"><label>单张图片最大 MB</label><input type="number" id="cap-max-img-size" min="0" step="1" value="0"></div>
                </div>
                <div class="form-row" id="embedding-extra-row" style="margin-top:10px;display:none;">
                    <div class="form-group" style="flex:1;"><label>Embedding 模型名</label><input type="text" id="cap-embedding-model" placeholder="text-embedding-3-small / bge-m3 / gemini-embedding-001"></div>
                    <div class="form-group" style="flex:0 0 180px;"><label>向量维度</label><input type="number" id="cap-embedding-dim" min="0" step="1" value="0" readonly></div>
                </div>
            </div>

            <div class="cap-section">
                <div class="cap-section-title">限制与高级</div>
                <div class="cap-num-grid">
                    <div class="form-group"><label>上下文窗口</label><input type="number" id="prov-context-window" min="0" step="1024" value="0"></div>
                    <div class="form-group"><label>最大输出 tokens</label><input type="number" id="prov-max-output" min="0" step="256" value="0"></div>
                </div>
                <div class="form-row" style="margin-top:10px;">
                    <div class="form-group" style="flex:1;"><label>扩展参数 JSON</label><textarea class="chat-model-code" id="prov-extra-params" rows="3">{}</textarea></div>
                    <div class="form-group" style="flex:1;"><label>额外请求头 JSON</label><textarea class="chat-model-code" id="prov-extra-headers" rows="3">{}</textarea></div>
                </div>
                <div class="form-group">
                    <div style="display:flex;gap:18px;flex-wrap:wrap;">
                        <label><input type="checkbox" id="prov-active" checked> 启用</label>
                        <label><input type="checkbox" id="prov-visible" checked> 前台可见</label>
                        <label><input type="checkbox" id="prov-default"> 设为默认</label>
                    </div>
                </div>
            </div>
        </div>
        <div class="modal-dialog__footer">
            <span id="prov-status" class="hint" style="margin-right:auto;"></span>
            <button class="btn btn-secondary" id="btn-prov-cancel" type="button">取消</button>
            <button class="btn btn-secondary" id="btn-prov-test" type="button">测试连通性</button>
            <button class="btn btn-secondary" id="btn-prov-test-embedding" type="button" style="display:none;">测试 Embedding</button>
            <button class="btn btn-primary" id="btn-prov-save" type="button">保存模型</button>
        </div>
    </div>
</div>

<div class="modal" id="allowlist-modal" style="display:none;position:fixed;inset:0;z-index:122;background:rgba(15,23,42,0.42);align-items:flex-start;justify-content:center;padding:48px 16px;overflow:auto;">
    <div class="modal-dialog" style="width:760px;max-width:96vw;">
        <div class="modal-dialog__header">
            <strong id="allowlist-modal-title">管理开放名单</strong>
            <button type="button" class="modal-dialog__close" data-allowlist-action="cancel">&times;</button>
        </div>
        <div class="modal-dialog__body">
            <div class="hint" id="allowlist-modal-hint" style="margin-bottom:12px;">勾选后，该厂商/模型将进入“仅开放名单用户可见”模式；清空名单会恢复默认所有未隐藏用户可见。</div>
            <div class="allowlist-tools">
                <input type="text" id="allowlist-user-search" placeholder="搜索用户" autocomplete="off" style="min-width:220px;flex:1;">
                <button type="button" class="btn btn-secondary" id="btn-allowlist-check-all">全选</button>
                <button type="button" class="btn btn-secondary" id="btn-allowlist-clear">清空</button>
            </div>
            <div id="allowlist-user-list" class="allowlist-user-list">
                <p class="hint" style="padding:20px;text-align:center;">加载中...</p>
            </div>
        </div>
        <div class="modal-dialog__footer">
            <span id="allowlist-status" class="hint" style="margin-right:auto;"></span>
            <button type="button" class="btn btn-secondary" data-allowlist-action="cancel">取消</button>
            <button type="button" class="btn btn-primary" id="btn-allowlist-save">保存开放名单</button>
        </div>
    </div>
</div>

<script>
(function () {
    var api = '/chat/api/admin/providers.php';
    var settingsApi = '/chat/api/admin/settings.php';
    var listEl = document.getElementById('vendors-list');
    var frontendOrderEl = document.getElementById('frontend-order-list');
    var providerModal = document.getElementById('provider-form-card');
    var vendorModal = document.getElementById('vendor-modal');
    var allowlistModal = document.getElementById('allowlist-modal');
    var provStatus = document.getElementById('prov-status');
    var vendorStatus = document.getElementById('vendor-status');
    var allowlistStatus = document.getElementById('allowlist-status');
    var presetRow = document.getElementById('preset-row');
    var detectPill = document.getElementById('detect-pill');
    var modelSettingsStatus = document.getElementById('model-settings-status');
    var editingProviderId = null;
    var editingVendorId = null;
    var editingAllowlistScope = null;
    var editingAllowlistUserIds = [];
    var cachedProviders = [];
    var cachedVendors = [];
    var cachedPresets = [];
    var cachedUsers = [];
    var cachedRules = [];
    var cachedEffective = [];
    var roleSettings = {};
    var refreshRequestSeq = 0;
    var debugVersion = 'models-debug-2026-05-22-1';
    var vendorSearchTouched = false;
    var vendorSearchUserInteracted = false;
    var debugEnabled = (new URLSearchParams(window.location.search)).get('debug_models') === '1'
        || window.localStorage.getItem('chat.models.debug') === '1';

    function debugProviderSummary(p) {
        var caps = (p && p.capabilities) || {};
        return {
            id: p && p.id,
            vendor_id: p && p.vendor_id,
            vendor_name: p && p.vendor_name,
            name: p && p.name,
            model: p && p.model,
            endpoint_path: p && p.endpoint_path,
            is_active: p && p.is_active,
            is_visible: p && p.is_visible,
            model_is_active: p && p.model_is_active,
            model_is_visible: p && p.model_is_visible,
            is_default: p && p.is_default,
            embedding: !!(caps.features && caps.features.embedding)
        };
    }

    function debugVendorSummary(v) {
        return {
            id: v && v.id,
            name: v && v.name,
            provider_type: v && v.provider_type,
            base_url: v && v.base_url,
            is_active: v && v.is_active,
            is_visible: v && v.is_visible,
            sort_order: v && v.sort_order
        };
    }

    function debugSnapshot(extra) {
        var keywordEl = document.getElementById('vendor-search');
        var snapshot = {
            version: debugVersion,
            href: window.location.href,
            selected_user_id: selectedUserId(),
            search_keyword: keywordEl ? keywordEl.value : '',
            search_active_keyword: vendorSearchValue(),
            search_touched: vendorSearchTouched,
            search_user_interacted: vendorSearchUserInteracted,
            cached_vendors: cachedVendors.length,
            cached_providers: cachedProviders.length,
            cached_rules: cachedRules.length,
            cached_effective: cachedEffective.length,
            dom_vendor_cards: listEl ? listEl.querySelectorAll('.vendor-card').length : 0,
            dom_frontend_rows: frontendOrderEl ? frontendOrderEl.querySelectorAll('[data-provider-row]').length : 0,
            vendor_ids: cachedVendors.map(function (v) { return v.id; }),
            provider_ids: cachedProviders.map(function (p) { return p.id; }),
            provider_vendor_ids: cachedProviders.map(function (p) { return p.vendor_id; })
        };
        if (extra) {
            Object.keys(extra).forEach(function (key) { snapshot[key] = extra[key]; });
        }
        return snapshot;
    }

    function debugLog(label, data) {
        if (!debugEnabled) return;
        if (!window.console || !console.log) return;
        try {
            console.log('[chat-models]', label, data || debugSnapshot());
        } catch (e) {
        }
    }

    function debugTable(label, rows) {
        if (!debugEnabled) return;
        if (!window.console || !console.table) return;
        try {
            console.table(rows);
        } catch (e) {
            debugLog(label, rows);
        }
    }

    function bindClick(id, handler) {
        var el = document.getElementById(id);
        if (el) el.addEventListener('click', function (e) {
            e.preventDefault();
            handler(e);
        });
    }
    function bindChange(id, handler) {
        var el = document.getElementById(id);
        if (el) el.addEventListener('change', handler);
    }
    function selectedUserId() {
        return parseInt(document.getElementById('visibility-user-select').value || '0', 10) || 0;
    }
    function vendorSearchValue() {
        var input = document.getElementById('vendor-search');
        return input && vendorSearchTouched ? input.value : '';
    }
    function markVendorSearchUserInteracted() {
        vendorSearchTouched = true;
        vendorSearchUserInteracted = true;
    }
    function clearVendorSearch(reason) {
        var input = document.getElementById('vendor-search');
        if (input) input.value = '';
        vendorSearchTouched = false;
        vendorSearchUserInteracted = false;
        debugLog('search:cleared', debugSnapshot({ reason: reason || '' }));
        renderVendors();
    }
    function asJsonText(value) {
        if (!value) return '{}';
        if (typeof value === 'string') {
            var text = value.trim();
            if (!text) return '{}';
            try { return JSON.stringify(JSON.parse(text), null, 2); } catch (e) { return text; }
        }
        try { return JSON.stringify(value, null, 2); } catch (e) { return '{}'; }
    }
    function providerLabel(p) {
        var model = p && p.model ? ' · ' + p.model : '';
        var vendor = p && p.vendor_name ? p.vendor_name + ' / ' : '';
        return vendor + ((p && (p.name || p.model)) || ('#' + (p ? p.id : ''))) + model;
    }
    function providerEndpointText(p) {
        var endpoint = (p && p.endpoint_path) || '/v1/chat/completions';
        var url = (p && p.endpoint_url) || '';
        return endpoint + (url ? ' · ' + url : '');
    }

    function loadSettings() {
        debugLog('settings:load-start', debugSnapshot());
        return Admin.fetchJson(settingsApi).then(function (json) {
            if (!json.success) throw new Error(json.message || '加载设置失败');
            roleSettings = (json.data && json.data.settings) || {};
            debugLog('settings:loaded', {
                title_provider_id: roleSettings['chat.title_provider_id'] || 0,
                memory_provider_id: roleSettings['chat.memory_provider_id'] || 0,
                embedding_provider_id: roleSettings['chat.embedding_provider_id'] || 0,
                providers_len: json.data && Array.isArray(json.data.providers) ? json.data.providers.length : null,
                vendors_len: json.data && Array.isArray(json.data.vendors) ? json.data.vendors.length : null
            });
            renderRoleProviderOptions();
        }).catch(function (err) {
            debugLog('settings:error', { error: err.message || String(err) });
            modelSettingsStatus.textContent = err.message || '加载设置失败';
        });
    }

    function saveModelSettings() {
        modelSettingsStatus.textContent = '保存中...';
        Admin.fetchJson(settingsApi, {
            method: 'POST',
            body: {
                action: 'save',
                settings: {
                    'chat.title_provider_id': document.getElementById('chat-title-provider').value || 0,
                    'chat.memory_provider_id': document.getElementById('chat-memory-provider').value || 0,
                    'chat.embedding_provider_id': document.getElementById('chat-embedding-provider').value || 0,
                    'chat.embedding_top_k': document.getElementById('chat-embedding-topk').value || 8
                }
            }
        }).then(function (json) {
            if (!json.success) throw new Error(json.message || '保存失败');
            roleSettings = (json.data && json.data.settings) || roleSettings;
            modelSettingsStatus.textContent = '已保存';
            Admin.showToast('模型职责已保存', 'success');
        }).catch(function (err) {
            modelSettingsStatus.textContent = err.message || '保存失败';
            Admin.showToast(modelSettingsStatus.textContent, 'error');
        });
    }

    function refreshAll() {
        var uid = selectedUserId();
        var query = [];
        if (uid > 0) query.push('user_id=' + encodeURIComponent(uid));
        query.push('_=' + Date.now());
        var url = api + '?' + query.join('&');
        var requestSeq = ++refreshRequestSeq;
        debugLog('refresh:start', debugSnapshot({ request_seq: requestSeq, url: url }));
        return Admin.fetchJson(url, { cache: 'no-store' }).then(function (json) {
            if (!json.success) throw new Error(json.message || '加载模型失败');
            var data = json.data || {};
            debugLog('refresh:response', {
                request_seq: requestSeq,
                current_seq: refreshRequestSeq,
                stale: requestSeq !== refreshRequestSeq,
                vendors_len: Array.isArray(data.vendors) ? data.vendors.length : null,
                providers_len: Array.isArray(data.providers) ? data.providers.length : null,
                rules_len: Array.isArray(data.visibility_rules) ? data.visibility_rules.length : null,
                effective_len: Array.isArray(data.effective_providers) ? data.effective_providers.length : null,
                vendor_ids: Array.isArray(data.vendors) ? data.vendors.map(function (v) { return v.id; }) : null,
                provider_ids: Array.isArray(data.providers) ? data.providers.map(function (p) { return p.id; }) : null,
                provider_vendor_ids: Array.isArray(data.providers) ? data.providers.map(function (p) { return p.vendor_id; }) : null
            });
            if (Array.isArray(data.vendors)) debugTable('refresh:vendors', data.vendors.map(debugVendorSummary));
            if (Array.isArray(data.providers)) debugTable('refresh:providers', data.providers.map(debugProviderSummary));
            if (requestSeq !== refreshRequestSeq) {
                debugLog('refresh:ignored-stale', debugSnapshot({ request_seq: requestSeq, current_seq: refreshRequestSeq }));
                return;
            }
            cachedVendors = (json.data && json.data.vendors) || [];
            cachedProviders = (json.data && json.data.providers) || [];
            cachedRules = (json.data && json.data.visibility_rules) || [];
            cachedEffective = (json.data && json.data.effective_providers) || [];
            debugLog('refresh:cache-applied-before-render', debugSnapshot({ request_seq: requestSeq }));
            renderVendorOptions();
            renderRoleProviderOptions();
            renderFrontendOrder();
            renderVendors();
            renderVisibility();
            debugLog('refresh:rendered', debugSnapshot({ request_seq: requestSeq }));
        }).catch(function (err) {
            debugLog('refresh:error', debugSnapshot({ error: err.message || String(err) }));
            listEl.innerHTML = '<p style="color:#ff4d4f;">' + Admin.escapeHtml(err.message || '加载失败') + '</p>';
            throw err;
        });
    }

    function safeRefreshAll() {
        return refreshAll().catch(function (err) {
            Admin.showToast(err.message || '加载模型失败', 'error');
        });
    }

    function refreshAfterMutation(successMessage) {
        return refreshAll().then(function () {
            if (successMessage) Admin.showToast(successMessage, 'success');
        }).catch(function (err) {
            Admin.showToast((successMessage || '操作已完成') + '，但列表刷新失败：' + (err.message || '未知错误'), 'error');
        });
    }

    function loadUsers() {
        return Admin.fetchJson(api + '?action=users').then(function (json) {
            if (!json.success) return;
            cachedUsers = (json.data && json.data.users) || [];
            renderUserSelects();
        });
    }

    function loadPresets() {
        Admin.fetchJson(api + '?action=presets').then(function (json) {
            if (!json.success) return;
            cachedPresets = (json.data && json.data.presets) || [];
            renderPresetRow();
        });
    }

    function renderUserSelects() {
        var html = '<option value="0">选择用户</option>';
        cachedUsers.forEach(function (u) {
            var label = (u.display_name || u.username || ('用户 #' + u.user_id)) + ' (#' + u.user_id + ')';
            html += '<option value="' + u.user_id + '">' + Admin.escapeHtml(label) + '</option>';
        });
        ['visibility-user-select', 'visibility-user-select-2'].forEach(function (id) {
            var select = document.getElementById(id);
            var current = select.value || '0';
            select.innerHTML = html;
            select.value = current;
        });
    }

    function syncUserSelects(sourceId) {
        var value = document.getElementById(sourceId).value || '0';
        var other = sourceId === 'visibility-user-select' ? 'visibility-user-select-2' : 'visibility-user-select';
        document.getElementById(other).value = value;
        refreshAll();
    }

    function renderRoleProviderOptions() {
        renderBasicProviderOptions('chat-title-provider', '跟当前聊天模型一致', false);
        renderBasicProviderOptions('chat-memory-provider', '跟主默认模型一致', false);
        renderBasicProviderOptions('chat-embedding-provider', '不启用向量检索', true);
        document.getElementById('chat-embedding-topk').value = roleSettings['chat.embedding_top_k'] || 8;
        applySavedProviderValue('chat-title-provider', parseInt(roleSettings['chat.title_provider_id'] || 0, 10));
        applySavedProviderValue('chat-memory-provider', parseInt(roleSettings['chat.memory_provider_id'] || 0, 10));
        applySavedProviderValue('chat-embedding-provider', parseInt(roleSettings['chat.embedding_provider_id'] || 0, 10));
    }

    function renderBasicProviderOptions(selectId, emptyLabel, embeddingOnly) {
        var select = document.getElementById(selectId);
        if (!select) return;
        var current = select.value;
        var html = '<option value="0">' + Admin.escapeHtml(emptyLabel) + '</option>';
        var added = 0;
        cachedProviders.forEach(function (p) {
            if (parseInt(p.is_active, 10) !== 1) return;
            var caps = p.capabilities || {};
            if (embeddingOnly && (!caps.features || !caps.features.embedding)) return;
            added++;
            html += '<option value="' + p.id + '">' + Admin.escapeHtml(providerLabel(p)) + '</option>';
        });
        select.innerHTML = html;
        if (current) select.value = current;
        debugLog('role-options:render', {
            select_id: selectId,
            embedding_only: embeddingOnly,
            cached_providers: cachedProviders.length,
            added_options: added,
            current: current,
            final_value: select.value
        });
    }

    function applySavedProviderValue(selectId, saved) {
        var select = document.getElementById(selectId);
        if (!select) return;
        var matched = Array.prototype.some.call(select.options, function (opt) {
            return parseInt(opt.value, 10) === saved;
        });
        select.value = matched ? String(saved) : '0';
    }

    function renderVendorOptions() {
        var select = document.getElementById('prov-vendor-id');
        if (!select) return;
        var current = select.value;
        var html = '';
        cachedVendors.forEach(function (v) {
            html += '<option value="' + v.id + '">' + Admin.escapeHtml(v.name + ' · ' + v.base_url) + '</option>';
        });
        select.innerHTML = html || '<option value="0">请先新增厂商</option>';
        if (current) select.value = current;
        debugLog('vendor-options:render', {
            cached_vendors: cachedVendors.length,
            current: current,
            final_value: select.value,
            options: select.options.length
        });
    }

    function renderPresetRow() {
        if (!presetRow) return;
        if (!cachedPresets.length) {
            presetRow.innerHTML = '<span class="hint">暂无预设</span>';
            return;
        }
        presetRow.innerHTML = '';
        cachedPresets.forEach(function (p) {
            var chip = document.createElement('span');
            chip.className = 'preset-chip';
            chip.title = p.description || '';
            p.endpoint_path = p.endpoint_path || endpointForBaseUrl(p.base_url || '') || '/v1/chat/completions';
            chip.innerHTML = (p.icon ? Admin.escapeHtml(p.icon) + ' ' : '') + Admin.escapeHtml(p.label || p.key);
            chip.addEventListener('click', function () { applyPreset(p); });
            presetRow.appendChild(chip);
        });
    }

    function applyPreset(p) {
        if (!p) return;
        document.getElementById('prov-name').value = p.label || '';
        document.getElementById('prov-model').value = p.model || '';
        document.getElementById('prov-icon').value = p.icon || '';
        document.getElementById('prov-description').value = p.description || '';
        document.getElementById('prov-reasoning-effort').value = p.reasoning_effort || '';
        document.getElementById('prov-endpoint-path').value = p.endpoint_path || endpointForBaseUrl(p.base_url || '') || '/v1/chat/completions';
        document.getElementById('prov-extra-params').value = asJsonText(p.extra_params || {});
        document.getElementById('prov-extra-headers').value = asJsonText(p.extra_headers || {});
        applyCapabilitiesToForm(p.capabilities || {});

        if (!editingProviderId && cachedVendors.length) {
            var presetUrl = normalizeText(stripEndpointFromUrl(p.base_url || ''));
            var matched = cachedVendors.find(function (v) { return normalizeText(v.base_url || '') === presetUrl; });
            if (matched) document.getElementById('prov-vendor-id').value = matched.id;
        }
        provStatus.textContent = '已套用预设：' + (p.label || p.key);
    }

    function normalizeText(text) {
        return String(text || '').replace(/\/+$/, '').toLowerCase();
    }

    function endpointForBaseUrl(url) {
        var path = '';
        try { path = new URL(url).pathname.toLowerCase().replace(/\/+$/, ''); } catch (e) { path = String(url || '').toLowerCase().replace(/\/+$/, ''); }
        var endpoints = ['/v1/images/generations', '/images/generations', '/v1/chat/completions', '/chat/completions', '/v1/images/edits', '/images/edits', '/v1/responses', '/responses', '/v1/embeddings', '/embeddings'];
        for (var i = 0; i < endpoints.length; i++) {
            if (path.slice(-endpoints[i].length) === endpoints[i]) return endpoints[i];
        }
        return '';
    }
    function stripEndpointFromUrl(url) {
        var endpoint = endpointForBaseUrl(url);
        if (!endpoint) return url || '';
        return String(url || '').replace(new RegExp(endpoint.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + '/?$', 'i'), '').replace(/\/+$/, '');
    }

    function applyCapabilitiesToForm(caps) {
        caps = caps || {};
        var input = caps.input || {};
        var output = caps.output || {};
        var feat = caps.features || {};
        var lim = caps.limits || {};
        document.getElementById('cap-in-image').checked = !!input.image;
        document.getElementById('cap-in-image-tool').checked = !!input.image_tool;
        document.getElementById('cap-in-file').checked = !!input.file_text;
        document.getElementById('cap-out-image').checked = !!output.image;
        document.getElementById('cap-reasoning').checked = !!feat.reasoning;
        document.getElementById('cap-reasoning-status-only').checked = !!feat.reasoning_status_only;
        document.getElementById('cap-embedding').checked = !!feat.embedding;
        document.getElementById('cap-embedding-model').value = (caps.embedding && caps.embedding.model) || '';
        document.getElementById('cap-embedding-dim').value = (caps.embedding && parseInt(caps.embedding.dim, 10)) || 0;
        document.getElementById('prov-context-window').value = lim.context_window || 0;
        document.getElementById('prov-max-output').value = lim.max_output_tokens || 0;
        document.getElementById('cap-max-img-input').value = lim.max_image_input || 0;
        document.getElementById('cap-max-img-size').value = lim.max_image_size_mb || 0;
        toggleImageInputExtraRow();
        toggleEmbeddingExtraRow();
    }

    function collectCapabilitiesFromForm() {
        var embeddingOn = document.getElementById('cap-embedding').checked;
        var caps = {
            input: {
                text: true,
                image: document.getElementById('cap-in-image').checked,
                image_tool: document.getElementById('cap-in-image-tool').checked,
                file_text: document.getElementById('cap-in-file').checked,
                audio: false
            },
            output: {
                text: true,
                image: document.getElementById('cap-out-image').checked,
                audio: false
            },
            features: {
                streaming: true,
                function_calling: false,
                json_mode: false,
                reasoning: document.getElementById('cap-reasoning').checked,
                reasoning_status_only: document.getElementById('cap-reasoning-status-only').checked,
                web_search: false,
                prompt_caching: false,
                embedding: embeddingOn
            },
            limits: {
                context_window: parseInt(document.getElementById('prov-context-window').value, 10) || 0,
                max_output_tokens: parseInt(document.getElementById('prov-max-output').value, 10) || 0,
                max_image_input: parseInt(document.getElementById('cap-max-img-input').value, 10) || 0,
                max_image_size_mb: parseInt(document.getElementById('cap-max-img-size').value, 10) || 0
            }
        };
        if (embeddingOn) {
            caps.embedding = {
                model: document.getElementById('cap-embedding-model').value.trim(),
                dim: parseInt(document.getElementById('cap-embedding-dim').value, 10) || 0
            };
        }
        return caps;
    }

    function toggleEmbeddingExtraRow() {
        var on = document.getElementById('cap-embedding').checked;
        document.getElementById('embedding-extra-row').style.display = on ? '' : 'none';
        document.getElementById('btn-prov-test-embedding').style.display = on ? '' : 'none';
    }
    function toggleImageInputExtraRow() {
        var directImage = document.getElementById('cap-in-image').checked;
        var toolImage = document.getElementById('cap-in-image-tool').checked;
        document.getElementById('image-input-extra-row').style.display = (directImage || toolImage) ? '' : 'none';
    }

    function badge(text, cls) {
        return '<span class="badge ' + (cls || 'badge-source-manual') + '">' + Admin.escapeHtml(text) + '</span>';
    }

    function capabilityBadges(caps) {
        caps = caps || {};
        var badges = [];
        if (caps.input && caps.input.image) badges.push('<span class="cap-badge" title="图像输入">图像</span>');
        if (caps.input && caps.input.image_tool) badges.push('<span class="cap-badge" title="图片可作为 Agent 工具素材上传">工具图</span>');
        if (caps.input && caps.input.file_text) badges.push('<span class="cap-badge" title="文件解析">文件</span>');
        if (caps.output && caps.output.image) badges.push('<span class="cap-badge" title="图像生成">画图</span>');
        if (caps.features && caps.features.reasoning) badges.push('<span class="cap-badge" title="推理能力">推理</span>');
        if (caps.features && caps.features.reasoning_status_only) badges.push('<span class="cap-badge" title="仅思考状态">状态</span>');
        if (caps.features && caps.features.embedding) badges.push('<span class="cap-badge" title="Embedding">向量</span>');
        return badges.join('');
    }

    function formatContextWindow(n) {
        n = parseInt(n || 0, 10);
        if (!n) return '-';
        if (n >= 1000000) return (n / 1000000).toFixed(1).replace(/\.0$/, '') + 'M';
        if (n >= 1000) return Math.round(n / 1000) + 'K';
        return String(n);
    }

    function isHidden(scopeType, scopeId) {
        var item = visibilityScopeItem(scopeType, scopeId);
        if (item) return parseInt(item.current_user_denied || 0, 10) === 1;
        return cachedRules.some(function (r) {
            return r.scope_type === scopeType && parseInt(r.scope_id, 10) === parseInt(scopeId, 10) && r.visibility === 'deny';
        });
    }

    function isAllowed(scopeType, scopeId) {
        var item = visibilityScopeItem(scopeType, scopeId);
        if (item) return parseInt(item.current_user_allowed || 0, 10) === 1;
        return cachedRules.some(function (r) {
            return r.scope_type === scopeType && parseInt(r.scope_id, 10) === parseInt(scopeId, 10) && r.visibility === 'allow';
        });
    }

    function visibilityScopeItem(scopeType, scopeId) {
        scopeId = parseInt(scopeId, 10) || 0;
        if (scopeType === 'vendor') {
            return cachedVendors.find(function (v) { return parseInt(v.id, 10) === scopeId; }) || null;
        }
        return cachedProviders.find(function (p) { return parseInt(p.id, 10) === scopeId; }) || null;
    }

    function vendorForProvider(p) {
        return cachedVendors.find(function (v) { return parseInt(v.id, 10) === parseInt(p.vendor_id, 10); }) || null;
    }

    function allowCount(item) {
        return parseInt((item && item.visibility_allow_count) || 0, 10) || 0;
    }

    function denyCount(item) {
        return parseInt((item && item.visibility_deny_count) || 0, 10) || 0;
    }

    function visibilityRuleBadges(scopeType, item) {
        var badges = [];
        var allowed = allowCount(item);
        var denied = denyCount(item);
        if (allowed > 0) badges.push(badge('开放名单 ' + allowed + ' 人', 'badge-published'));
        if (denied > 0) badges.push(badge('隐藏 ' + denied + ' 人', 'badge-archived'));
        if (selectedUserId() > 0 && item) {
            if (parseInt(item.current_user_allowed || 0, 10) === 1) badges.push(badge('该用户开放', 'badge-published'));
            if (parseInt(item.current_user_denied || 0, 10) === 1) badges.push(badge('该用户隐藏', 'badge-archived'));
        }
        return badges.join(' ');
    }

    function isProviderFrontendVisible(p, uid) {
        if (parseInt(p.is_active, 10) !== 1 || parseInt(p.is_visible, 10) !== 1) return false;
        var vendor = vendorForProvider(p);
        if (uid > 0) {
            if ((vendor && parseInt(vendor.current_user_denied || 0, 10) === 1) || parseInt(p.current_user_denied || 0, 10) === 1) return false;
            if (vendor && allowCount(vendor) > 0 && parseInt(vendor.current_user_allowed || 0, 10) !== 1) return false;
            if (allowCount(p) > 0 && parseInt(p.current_user_allowed || 0, 10) !== 1) return false;
            return true;
        }
        if ((vendor && allowCount(vendor) > 0) || allowCount(p) > 0) return false;
        return true;
    }

    function frontendStateBadges(p, uid, frontVisible) {
        var states = [];
        var vendor = vendorForProvider(p);
        if (p.is_default == 1) states.push(badge('默认', 'badge-published'));
        states.push(frontVisible ? badge(uid > 0 ? '该用户可见' : '前台可见', 'badge-published') : badge('前台不显示', 'badge-archived'));
        if (p.model_is_active != 1) states.push(badge('模型停用', 'badge-archived'));
        if (p.model_is_visible != 1) states.push(badge('模型隐藏', 'badge-archived'));
        if (p.vendor && p.vendor.is_active != 1) states.push(badge('厂商停用', 'badge-archived'));
        if (p.vendor && p.vendor.is_visible != 1) states.push(badge('厂商隐藏', 'badge-archived'));
        if (uid > 0 && vendor && parseInt(vendor.current_user_denied || 0, 10) === 1) states.push(badge('该用户隐藏厂商', 'badge-archived'));
        if (uid > 0 && parseInt(p.current_user_denied || 0, 10) === 1) states.push(badge('该用户隐藏模型', 'badge-archived'));
        if (uid > 0 && vendor && allowCount(vendor) > 0 && parseInt(vendor.current_user_allowed || 0, 10) !== 1) states.push(badge('未在厂商开放名单', 'badge-archived'));
        if (uid > 0 && allowCount(p) > 0 && parseInt(p.current_user_allowed || 0, 10) !== 1) states.push(badge('未在模型开放名单', 'badge-archived'));
        if (uid <= 0 && ((vendor && allowCount(vendor) > 0) || allowCount(p) > 0)) states.push(badge('开放名单限制', 'badge-archived'));
        return states.join(' ');
    }

    function renderFrontendOrder() {
        if (!frontendOrderEl) return;
        var summary = document.getElementById('frontend-order-summary');
        var uid = selectedUserId();
        if (!cachedProviders.length) {
            frontendOrderEl.innerHTML = '<p style="color:#aaa;text-align:center;padding:28px 0;">暂无模型。</p>';
            if (summary) summary.textContent = '暂无模型';
            return;
        }

        var visibleProviders = [];
        var hiddenProviders = [];
        cachedProviders.forEach(function (p) {
            if (isProviderFrontendVisible(p, uid)) {
                visibleProviders.push(p);
            } else {
                hiddenProviders.push(p);
            }
        });

        var html = '<div class="frontend-order-section">'
            + '<div class="frontend-order-section__head"><span>正在前台显示</span><span class="hint">' + visibleProviders.length + ' 个</span></div>';
        if (!visibleProviders.length) {
            html += '<p style="color:#aaa;text-align:center;padding:28px 0;">当前没有会显示在前台的模型。</p>';
        } else {
            html += '<table class="data-table"><thead><tr>'
            + '<th style="width:86px;">前台序号</th>'
            + '<th>模型</th>'
            + '<th>厂商</th>'
            + '<th>状态</th>'
            + '<th style="width:140px;">排序</th>'
            + '</tr></thead><tbody>';

            visibleProviders.forEach(function (p, idx) {
            var caps = p.capabilities || {};
            var effort = (p.reasoning_effort || '').trim();
            var effortText = effort ? '<div class="hint">推理强度：' + Admin.escapeHtml(effort) + '</div>' : '';
            var globalIdx = cachedProviders.findIndex(function (item) { return parseInt(item.id, 10) === parseInt(p.id, 10); });
            var upTarget = idx > 0 ? visibleProviders[idx - 1].id : 0;
            var downTarget = idx < visibleProviders.length - 1 ? visibleProviders[idx + 1].id : 0;
            html += '<tr data-provider-row="' + p.id + '">'
                + '<td><span class="order-rank">' + (idx + 1) + '</span><div class="hint">全局 #' + (globalIdx + 1) + '</div></td>'
                + '<td><strong>' + (p.icon ? Admin.escapeHtml(p.icon) + ' ' : '') + Admin.escapeHtml(p.name || p.model || ('#' + p.id)) + '</strong>'
                + '<div><code>' + Admin.escapeHtml(p.model || '') + '</code></div>'
                + effortText
                + '<div>' + capabilityBadges(caps) + '</div>'
                + '</td>'
                + '<td><strong>' + Admin.escapeHtml(p.vendor_name || ('厂商 #' + (p.vendor_id || 0))) + '</strong><div class="hint chat-model-code">' + Admin.escapeHtml(providerEndpointText(p)) + '</div></td>'
                + '<td>' + frontendStateBadges(p, uid, true) + '</td>'
                + '<td style="white-space:nowrap;">'
                + '<button type="button" class="btn-link" data-action="frontend-move-up" data-id="' + p.id + '" data-target-id="' + upTarget + '" title="把这个模型在前台下拉顺序中上移一位"' + (idx === 0 ? ' disabled style="opacity:.35;cursor:not-allowed;"' : '') + '>上移</button>'
                + '<button type="button" class="btn-link" data-action="frontend-move-down" data-id="' + p.id + '" data-target-id="' + downTarget + '" title="把这个模型在前台下拉顺序中下移一位"' + (idx === visibleProviders.length - 1 ? ' disabled style="opacity:.35;cursor:not-allowed;"' : '') + '>下移</button>'
                + '</td></tr>';
            });
            html += '</tbody></table>';
        }
        html += '</div>';

        if (hiddenProviders.length) {
            html += '<div class="frontend-order-section frontend-order-hidden">'
                + '<div class="frontend-order-section__head"><span>未显示模型</span><span class="hint">' + hiddenProviders.length + ' 个，不参与上方排序</span></div>'
                + '<table class="data-table"><thead><tr>'
                + '<th style="width:86px;">全局序号</th><th>模型</th><th>厂商</th><th>未显示原因</th>'
                + '</tr></thead><tbody>';
            hiddenProviders.forEach(function (p) {
                var caps = p.capabilities || {};
                var globalIdx = cachedProviders.findIndex(function (item) { return parseInt(item.id, 10) === parseInt(p.id, 10); });
                html += '<tr class="is-muted" data-provider-row="' + p.id + '">'
                    + '<td><span class="order-rank">-</span><div class="hint">全局 #' + (globalIdx + 1) + '</div></td>'
                    + '<td><strong>' + (p.icon ? Admin.escapeHtml(p.icon) + ' ' : '') + Admin.escapeHtml(p.name || p.model || ('#' + p.id)) + '</strong>'
                    + '<div><code>' + Admin.escapeHtml(p.model || '') + '</code></div>'
                    + '<div>' + capabilityBadges(caps) + '</div></td>'
                    + '<td><strong>' + Admin.escapeHtml(p.vendor_name || ('厂商 #' + (p.vendor_id || 0))) + '</strong><div class="hint chat-model-code">' + Admin.escapeHtml(providerEndpointText(p)) + '</div></td>'
                    + '<td>' + frontendStateBadges(p, uid, false) + '<div class="hint">恢复显示后会重新出现在上方排序列表。</div></td>'
                    + '</tr>';
            });
            html += '</tbody></table></div>';
        }

        frontendOrderEl.innerHTML = html;
        if (summary) {
            summary.textContent = (uid > 0 ? ('用户 #' + uid + ' 可见 ') : '全局前台可见 ') + visibleProviders.length + ' / 未显示 ' + hiddenProviders.length + ' / 总模型 ' + cachedProviders.length;
        }
        debugLog('renderFrontendOrder:done', debugSnapshot({ visible_count: visibleProviders.length, hidden_count: hiddenProviders.length }));
    }

    function renderVendors() {
        debugLog('renderVendors:start', debugSnapshot());
        if (!cachedVendors.length) {
            listEl.innerHTML = '<p style="color:#aaa;text-align:center;padding:40px 0;">暂无厂商，请先新增厂商。</p>';
            debugLog('renderVendors:empty', debugSnapshot());
            return;
        }
        var rawKeyword = vendorSearchValue();
        var keyword = rawKeyword.trim().toLowerCase();
        var html = '<div class="vendor-grid">';
        var rendered = 0;
        var filtered = [];
        cachedVendors.forEach(function (v) {
            var models = cachedProviders.filter(function (p) { return parseInt(p.vendor_id, 10) === parseInt(v.id, 10); });
            var haystack = [v.name, v.base_url, v.provider_type].concat(models.map(function (p) { return (p.name || '') + ' ' + (p.model || '') + ' ' + (p.endpoint_path || ''); })).join(' ').toLowerCase();
            if (keyword && haystack.indexOf(keyword) === -1) {
                filtered.push({ id: v.id, name: v.name, reason: 'keyword', model_count: models.length });
                return;
            }
            rendered++;
            var vBadges = [];
            vBadges.push(v.is_active == 1 ? badge('启用') : badge('停用', 'badge-archived'));
            vBadges.push(v.is_visible == 1 ? badge('前台可见') : badge('全局隐藏', 'badge-archived'));
            var vendorRuleBadges = visibilityRuleBadges('vendor', v);
            if (vendorRuleBadges) vBadges.push(vendorRuleBadges);
            html += '<div class="vendor-card" data-vendor-id="' + v.id + '">'
                + '<div class="vendor-card__head">'
                + '<div><div class="vendor-card__title"><strong>' + Admin.escapeHtml(v.name || ('厂商 #' + v.id)) + '</strong>' + vBadges.join(' ') + '</div>'
                + '<div class="vendor-card__meta"><code>' + Admin.escapeHtml(v.base_url || '') + '</code><br>协议：' + Admin.escapeHtml(v.provider_type || '') + ' · API Key：' + Admin.escapeHtml(v.api_key_masked || '') + '</div></div>'
                + '<div class="vendor-actions">'
                + '<button type="button" class="btn-link" data-action="edit-vendor" data-vendor-id="' + v.id + '">编辑厂商</button>'
                + '<button type="button" class="btn-link" data-action="test-vendor" data-vendor-id="' + v.id + '">测试</button>'
                + '<button type="button" class="btn-link" data-action="manage-vendor-allowlist" data-vendor-id="' + v.id + '">开放名单</button>'
                + '<button type="button" class="btn-link" data-action="add-model" data-vendor-id="' + v.id + '">加模型</button>';
            if (selectedUserId() > 0) {
                html += '<button type="button" class="btn-link" data-action="toggle-vendor-user" data-vendor-id="' + v.id + '">' + (isHidden('vendor', v.id) ? '恢复隐藏' : '对该用户隐藏') + '</button>';
                html += '<button type="button" class="btn-link" data-action="toggle-vendor-allow" data-vendor-id="' + v.id + '">' + (isAllowed('vendor', v.id) ? '取消开放' : '对该用户开放') + '</button>';
            }
            if (!models.length) {
                html += '<button type="button" class="btn-link danger" data-action="delete-vendor" data-vendor-id="' + v.id + '">删除厂商</button>';
            }
            html += '</div></div><div class="vendor-card__body">';

            if (!models.length) {
                html += '<p class="hint" style="padding:18px 16px;">该厂商下暂无模型。</p>';
            } else {
                html += '<table class="data-table" style="margin:0;"><thead><tr>'
                    + '<th>模型</th><th>能力</th><th>上下文</th><th>状态</th><th>操作</th>'
                    + '</tr></thead><tbody>';
                models.forEach(function (p) {
                    var caps = p.capabilities || {};
                    var states = [];
                    if (p.is_default == 1) states.push(badge('默认', 'badge-published'));
                    states.push(p.model_is_active == 1 ? badge('启用') : badge('停用', 'badge-archived'));
                    states.push(p.model_is_visible == 1 ? badge('可见') : badge('隐藏', 'badge-archived'));
                    if (p.is_active != 1 || p.is_visible != 1) states.push('<span class="model-muted">厂商规则影响</span>');
                    var modelRuleBadges = visibilityRuleBadges('model', p);
                    if (modelRuleBadges) states.push(modelRuleBadges);
                    var effort = (p.reasoning_effort || '').trim();
                    var effortText = effort ? '<div class="hint">推理强度：' + Admin.escapeHtml(effort) + '</div>' : '';
                    html += '<tr>'
                        + '<td><strong>' + (p.icon ? Admin.escapeHtml(p.icon) + ' ' : '') + Admin.escapeHtml(p.name || p.model || ('#' + p.id)) + '</strong><div><code>' + Admin.escapeHtml(p.model || '') + '</code></div><div class="hint chat-model-code">' + Admin.escapeHtml(p.endpoint_path || '/v1/chat/completions') + '</div>' + effortText + (p.description ? '<div class="hint">' + Admin.escapeHtml(p.description) + '</div>' : '') + '<div class="hint">前台排序请在上方“前台模型排序”面板调整。</div></td>'
                        + '<td>' + capabilityBadges(caps) + '</td>'
                        + '<td>' + formatContextWindow(p.context_window || (caps.limits && caps.limits.context_window)) + '</td>'
                        + '<td>' + states.join(' ') + '</td>'
                        + '<td style="white-space:nowrap;">'
                        + '<button type="button" class="btn-link" data-action="edit" data-id="' + p.id + '">编辑</button>'
                        + '<button type="button" class="btn-link" data-action="test" data-id="' + p.id + '">测试</button>';
                    if (p.is_default != 1) html += '<button type="button" class="btn-link" data-action="set-default" data-id="' + p.id + '">设默认</button>';
                    if (selectedUserId() > 0) html += '<button type="button" class="btn-link" data-action="toggle-model-user" data-id="' + p.id + '">' + (isHidden('model', p.id) ? '恢复隐藏' : '对该用户隐藏') + '</button>';
                    if (selectedUserId() > 0) html += '<button type="button" class="btn-link" data-action="toggle-model-allow" data-id="' + p.id + '">' + (isAllowed('model', p.id) ? '取消开放' : '对该用户开放') + '</button>';
                    html += '<button type="button" class="btn-link" data-action="manage-model-allowlist" data-id="' + p.id + '">开放名单</button>';
                    html += '<button type="button" class="btn-link danger" data-action="delete" data-id="' + p.id + '">删除</button></td></tr>';
                });
                html += '</tbody></table>';
            }
            html += '</div></div>';
        });
        html += '</div>';
        if (!rendered) html = '<p style="color:#aaa;text-align:center;padding:40px 0;">没有匹配的厂商或模型。</p>';
        listEl.innerHTML = html;
        debugLog('renderVendors:done', debugSnapshot({
            rendered: rendered,
            filtered: filtered,
            html_length: html.length
        }));
    }

    function renderVisibility() {
        var uid = selectedUserId();
        var summary = document.getElementById('visibility-summary');
        var effective = document.getElementById('visibility-effective');
        var rules = document.getElementById('visibility-rules');
        if (uid <= 0) {
            summary.textContent = '未选择用户';
            effective.textContent = '请选择一个用户。';
            rules.textContent = '暂无规则。';
            return;
        }
        var allowRules = cachedRules.filter(function (r) { return r.visibility === 'allow'; }).length;
        var denyRules = cachedRules.filter(function (r) { return r.visibility === 'deny'; }).length;
        summary.textContent = '开放 ' + allowRules + ' 条 / 隐藏 ' + denyRules + ' 条';
        if (!cachedEffective.length) {
            effective.innerHTML = '<span style="color:#ff4d4f;">该用户当前没有可见模型。</span>';
        } else {
            effective.innerHTML = cachedEffective.map(function (p) {
                return '<span class="visibility-chip">' + Admin.escapeHtml(providerLabel(p)) + '</span>';
            }).join('');
        }
        if (!cachedRules.length) {
            rules.textContent = '未设置该用户的开放或隐藏规则，默认继承全局可见模型。';
            return;
        }
        rules.innerHTML = cachedRules.map(function (r) {
            var label = r.scope_type === 'vendor'
                ? '厂商 #' + r.scope_id
                : '模型 #' + r.scope_id;
            if (r.scope_type === 'vendor') {
                var v = cachedVendors.find(function (item) { return parseInt(item.id, 10) === parseInt(r.scope_id, 10); });
                if (v) label = '厂商：' + v.name;
            } else {
                var p = cachedProviders.find(function (item) { return parseInt(item.id, 10) === parseInt(r.scope_id, 10); });
                if (p) label = '模型：' + providerLabel(p);
            }
            return '<span class="visibility-chip">' + Admin.escapeHtml(label) + (r.visibility === 'allow' ? ' 已开放' : ' 已隐藏') + '</span>';
        }).join('');
    }

    function openVendorModal(vendor) {
        vendor = vendor || {};
        editingVendorId = vendor.id || null;
        document.getElementById('vendor-modal-title').textContent = editingVendorId ? '编辑厂商' : '新增厂商';
        document.getElementById('vendor-id').value = editingVendorId || '';
        document.getElementById('vendor-name').value = vendor.name || '';
        document.getElementById('vendor-type').value = vendor.provider_type || 'openai_compatible';
        document.getElementById('vendor-url').value = vendor.base_url || '';
        document.getElementById('vendor-key').value = '';
        document.getElementById('vendor-key-mask').textContent = vendor.api_key_masked ? '当前密钥：' + vendor.api_key_masked : '';
        document.getElementById('vendor-sort-order').value = vendor.sort_order || 0;
        document.getElementById('vendor-active').checked = String(vendor.is_active) !== '0';
        document.getElementById('vendor-visible').checked = String(vendor.is_visible) !== '0';
        vendorStatus.textContent = '';
        vendorModal.style.display = 'flex';
    }

    function closeVendorModal() {
        vendorModal.style.display = 'none';
        editingVendorId = null;
    }

    function collectVendorForm() {
        var payload = {
            id: editingVendorId || undefined,
            name: document.getElementById('vendor-name').value.trim(),
            provider_type: document.getElementById('vendor-type').value,
            base_url: document.getElementById('vendor-url').value.trim(),
            sort_order: parseInt(document.getElementById('vendor-sort-order').value, 10) || 0,
            is_active: document.getElementById('vendor-active').checked ? 1 : 0,
            is_visible: document.getElementById('vendor-visible').checked ? 1 : 0
        };
        var key = document.getElementById('vendor-key').value.trim();
        if (key) payload.api_key = key;
        return payload;
    }

    function saveVendor() {
        debugLog('action:save-vendor:start', debugSnapshot({ editing_vendor_id: editingVendorId }));
        vendorStatus.textContent = '保存中...';
        Admin.fetchJson(api + '?action=save_vendor', { method: 'POST', body: { vendor: collectVendorForm(), user_id: selectedUserId() } })
            .then(function (json) {
                debugLog('action:save-vendor:response', {
                    success: json.success,
                    vendors_len: json.data && Array.isArray(json.data.vendors) ? json.data.vendors.length : null,
                    providers_len: json.data && Array.isArray(json.data.providers) ? json.data.providers.length : null
                });
                if (!json.success) throw new Error(json.message || '保存失败');
                closeVendorModal();
                return refreshAfterMutation('厂商已保存');
            })
            .catch(function (err) {
                vendorStatus.textContent = err.message || '保存失败';
                Admin.showToast(vendorStatus.textContent, 'error');
            });
    }

    function testVendor(vendorId) {
        debugLog('action:test-vendor:start', debugSnapshot({ vendor_id: vendorId || editingVendorId || 0 }));
        var payload;
        if (vendorId) {
            payload = { vendor_id: vendorId };
        } else {
            payload = collectVendorForm();
            if (editingVendorId) payload.vendor_id = editingVendorId;
        }
        vendorStatus.textContent = '测试端点中...';
        Admin.fetchJson(api + '?action=probe_endpoints', { method: 'POST', body: { provider: payload } })
            .then(function (json) {
                if (!json.success) throw new Error(json.message || '测试失败');
                var results = (json.data && json.data.results) || [];
                var ok = results.filter(function (r) { return !!r.connectivity; });
                var first = ok[0] || results[0] || {};
                var msg = ok.length
                    ? ('可用端点：' + ok.map(function (r) { return r.endpoint_path; }).join('，'))
                    : (first.message || '没有探测到可用端点');
                if (first.tested_url) msg += '；最近请求：' + first.tested_url;
                vendorStatus.textContent = msg;
                Admin.showToast(msg, ok.length ? 'success' : 'error');
            })
            .catch(function (err) {
                vendorStatus.textContent = err.message || '测试失败';
                Admin.showToast(vendorStatus.textContent, 'error');
            });
    }

    function openProviderModal(provider, vendorId) {
        provider = provider || {};
        debugLog('modal:provider-open', debugSnapshot({
            provider: debugProviderSummary(provider),
            requested_vendor_id: vendorId || 0
        }));
        editingProviderId = provider.id || null;
        detectPill.style.display = 'none';
        document.getElementById('provider-form-title').textContent = editingProviderId ? '编辑模型' : '新增模型';
        document.getElementById('prov-id').value = editingProviderId || '';
        renderVendorOptions();
        document.getElementById('prov-vendor-id').value = provider.vendor_id || vendorId || (cachedVendors[0] ? cachedVendors[0].id : 0);
        document.getElementById('prov-name').value = provider.name || '';
        document.getElementById('prov-model').value = provider.model || '';
        document.getElementById('prov-icon').value = provider.icon || '';
        document.getElementById('prov-description').value = provider.description || '';
        document.getElementById('prov-reasoning-effort').value = provider.reasoning_effort || '';
        document.getElementById('prov-endpoint-path').value = provider.endpoint_path || endpointForBaseUrl(provider.base_url || '') || '/v1/chat/completions';
        document.getElementById('prov-extra-params').value = asJsonText(provider.extra_params || {});
        document.getElementById('prov-extra-headers').value = asJsonText(provider.extra_headers || {});
        document.getElementById('prov-active').checked = editingProviderId ? String(provider.model_is_active !== undefined ? provider.model_is_active : provider.is_active) !== '0' : true;
        document.getElementById('prov-visible').checked = editingProviderId ? String(provider.model_is_visible !== undefined ? provider.model_is_visible : provider.is_visible) !== '0' : true;
        document.getElementById('prov-default').checked = String(provider.is_default) === '1';
        applyCapabilitiesToForm(provider.capabilities || {});
        provStatus.textContent = '';
        providerModal.style.display = 'flex';
    }

    function closeProviderModal() {
        providerModal.style.display = 'none';
        editingProviderId = null;
    }

    function collectProviderForm() {
        var payload = {
            vendor_id: parseInt(document.getElementById('prov-vendor-id').value, 10) || 0,
            name: document.getElementById('prov-name').value.trim(),
            model: document.getElementById('prov-model').value.trim(),
            endpoint_path: document.getElementById('prov-endpoint-path').value || '/v1/chat/completions',
            icon: document.getElementById('prov-icon').value.trim(),
            description: document.getElementById('prov-description').value.trim(),
            reasoning_effort: document.getElementById('prov-reasoning-effort').value.trim(),
            extra_params: document.getElementById('prov-extra-params').value.trim() || '{}',
            extra_headers: document.getElementById('prov-extra-headers').value.trim() || '{}',
            context_window: parseInt(document.getElementById('prov-context-window').value, 10) || 0,
            max_output_tokens: parseInt(document.getElementById('prov-max-output').value, 10) || 0,
            capabilities: collectCapabilitiesFromForm(),
            is_active: document.getElementById('prov-active').checked ? 1 : 0,
            is_visible: document.getElementById('prov-visible').checked ? 1 : 0,
            is_default: document.getElementById('prov-default').checked ? 1 : 0,
            user_id: selectedUserId()
        };
        if (editingProviderId) payload.id = editingProviderId;
        return payload;
    }

    function saveProvider() {
        var payload = collectProviderForm();
        var method = editingProviderId ? 'PUT' : 'POST';
        debugLog('action:save-provider:start', debugSnapshot({
            method: method,
            editing_provider_id: editingProviderId,
            vendor_id: payload.vendor_id,
            model: payload.model
        }));
        provStatus.textContent = '保存中...';
        Admin.fetchJson(api, { method: method, body: payload })
            .then(function (json) {
                debugLog('action:save-provider:response', {
                    success: json.success,
                    vendors_len: json.data && Array.isArray(json.data.vendors) ? json.data.vendors.length : null,
                    providers_len: json.data && Array.isArray(json.data.providers) ? json.data.providers.length : null
                });
                if (!json.success) throw new Error(json.message || '保存失败');
                closeProviderModal();
                return refreshAfterMutation('模型已保存');
            })
            .catch(function (err) {
                provStatus.textContent = err.message || '保存失败';
                Admin.showToast(provStatus.textContent, 'error');
            });
    }

    function testProvider(idOverride) {
        debugLog('action:test-provider:start', debugSnapshot({ provider_id: idOverride || editingProviderId || 0 }));
        provStatus.textContent = '测试中...';
        var payload = idOverride ? { id: idOverride } : collectProviderForm();
        Admin.fetchJson(api + '?action=test', { method: 'POST', body: { provider: payload } })
            .then(function (json) {
                debugLog('action:test-provider:response', {
                    success: json.success,
                    result_status: json.data && json.data.result ? json.data.result.status : null,
                    connectivity: json.data && json.data.result ? json.data.result.connectivity : null,
                    snapshot: debugSnapshot({ provider_id: idOverride || editingProviderId || 0 })
                });
                if (!json.success) throw new Error(json.message || '测试失败');
                var result = (json.data && json.data.result) || {};
                var msg = result.message || (result.connectivity ? '连接成功' : '连接失败');
                if (result.tested_url && msg.indexOf(result.tested_url) === -1) msg += '；实际请求：' + result.tested_url;
                provStatus.textContent = msg;
                Admin.showToast(msg, result.connectivity ? 'success' : 'error');
            })
            .catch(function (err) {
                provStatus.textContent = err.message || '测试失败';
                Admin.showToast(provStatus.textContent, 'error');
            });
    }

    function testEmbeddingProvider() {
        provStatus.textContent = '测试 Embedding 中...';
        var payload = collectProviderForm();
        if (!/\/embeddings\/?$/i.test(payload.endpoint_path || '')) {
            payload.endpoint_path = payload.endpoint_path.indexOf('/v1/') === 0 ? '/v1/embeddings' : '/embeddings';
        }
        Admin.fetchJson(api + '?action=test_embedding', { method: 'POST', body: { provider: payload } })
            .then(function (json) {
                if (!json.success) throw new Error(json.message || '测试失败');
                var result = (json.data && json.data.result) || {};
                if (result.status === 'success') {
                    document.getElementById('cap-embedding-dim').value = result.dim || 0;
                    provStatus.textContent = 'Embedding OK：' + (result.model || '') + '，维度 ' + (result.dim || 0);
                    Admin.showToast('Embedding 测试成功', 'success');
                } else {
                    provStatus.textContent = result.message || 'Embedding 测试失败';
                    Admin.showToast(provStatus.textContent, 'error');
                }
            })
            .catch(function (err) {
                provStatus.textContent = err.message || '测试失败';
                Admin.showToast(provStatus.textContent, 'error');
            });
    }

    function detectByModelName() {
        var modelId = document.getElementById('prov-model').value.trim();
        if (!modelId) {
            Admin.showToast('请先填写模型 ID', 'error');
            return;
        }
        provStatus.textContent = '识别中...';
        Admin.fetchJson(api + '?action=detect&model=' + encodeURIComponent(modelId))
            .then(function (json) {
                if (!json.success) throw new Error(json.message || '识别失败');
                var data = json.data || {};
                detectPill.style.display = '';
                detectPill.className = 'detect-pill';
                if (data.matched) {
                    var preset = data.preset || {};
                    detectPill.textContent = '已识别：' + (preset.label || data.matched_preset);
                    applyCapabilitiesToForm(data.capabilities || {});
                    if (!document.getElementById('prov-endpoint-path').value || document.getElementById('prov-endpoint-path').value === '/v1/chat/completions') {
                        document.getElementById('prov-endpoint-path').value = preset.endpoint_path || endpointForBaseUrl(preset.base_url || '') || '/v1/chat/completions';
                    }
                    if (preset.icon && !document.getElementById('prov-icon').value) document.getElementById('prov-icon').value = preset.icon;
                    if (preset.description && !document.getElementById('prov-description').value) document.getElementById('prov-description').value = preset.description;
                    if (preset.reasoning_effort && !document.getElementById('prov-reasoning-effort').value) {
                        document.getElementById('prov-reasoning-effort').value = preset.reasoning_effort;
                    }
                    provStatus.textContent = '已自动识别能力，请检查后保存';
                } else {
                    detectPill.textContent = '未匹配，需手动配置';
                    provStatus.textContent = '未匹配到已知模型，请手动勾选能力';
                }
            })
            .catch(function (err) {
                provStatus.textContent = err.message || '识别失败';
                Admin.showToast(provStatus.textContent, 'error');
            });
    }

    function setDefault(id) {
        debugLog('action:set-default:confirm', debugSnapshot({ provider_id: id }));
        Admin.confirmDialog('设为全局默认模型？如果某个用户隐藏了它，运行时会自动回退到下一个可见模型。').then(function (ok) {
            debugLog('action:set-default:confirmed', { provider_id: id, ok: ok });
            if (!ok) return;
            Admin.fetchJson(api, { method: 'POST', body: { action: 'set-default', id: id, user_id: selectedUserId() } })
                .then(function (json) {
                    debugLog('action:set-default:response', {
                        success: json.success,
                        vendors_len: json.data && Array.isArray(json.data.vendors) ? json.data.vendors.length : null,
                        providers_len: json.data && Array.isArray(json.data.providers) ? json.data.providers.length : null
                    });
                    if (!json.success) throw new Error(json.message || '操作失败');
                    return refreshAfterMutation('已设为默认模型');
                })
                .catch(function (err) { Admin.showToast(err.message || '操作失败', 'error'); });
        });
    }

    function deleteProvider(id) {
        debugLog('action:delete-provider:confirm', debugSnapshot({ provider_id: id }));
        Admin.confirmDialog('确定删除此模型吗？此操作不可恢复。').then(function (ok) {
            debugLog('action:delete-provider:confirmed', { provider_id: id, ok: ok });
            if (!ok) return;
            Admin.fetchJson(api + '?id=' + id, { method: 'DELETE' })
                .then(function (json) {
                    if (!json.success) throw new Error(json.message || '删除失败');
                    return refreshAfterMutation('模型已删除');
                })
                .catch(function (err) { Admin.showToast(err.message || '删除失败', 'error'); });
        });
    }

    function deleteVendor(id) {
        debugLog('action:delete-vendor:confirm', debugSnapshot({ vendor_id: id }));
        Admin.confirmDialog('确定删除此厂商吗？只有空厂商允许删除。').then(function (ok) {
            debugLog('action:delete-vendor:confirmed', { vendor_id: id, ok: ok });
            if (!ok) return;
            Admin.fetchJson(api + '?action=delete_vendor', { method: 'POST', body: { id: id, user_id: selectedUserId() } })
                .then(function (json) {
                    if (!json.success) throw new Error(json.message || '删除失败');
                    return refreshAfterMutation('厂商已删除');
                })
                .catch(function (err) { Admin.showToast(err.message || '删除失败', 'error'); });
        });
    }

    function moveProvider(id, direction) {
        debugLog('action:move-provider:start', debugSnapshot({ provider_id: id, direction: direction }));
        Admin.fetchJson(api + '?action=reorder', { method: 'POST', body: { id: id, direction: direction, user_id: selectedUserId() } })
            .then(function (json) {
                debugLog('action:move-provider:response', {
                    success: json.success,
                    vendors_len: json.data && Array.isArray(json.data.vendors) ? json.data.vendors.length : null,
                    providers_len: json.data && Array.isArray(json.data.providers) ? json.data.providers.length : null
                });
                if (!json.success) throw new Error(json.message || '调整失败');
                return refreshAfterMutation('已调整顺序');
            })
            .catch(function (err) { Admin.showToast(err.message || '调整失败', 'error'); });
    }

    function moveProviderFrontend(id, direction) {
        debugLog('action:move-provider-frontend:start', debugSnapshot({ provider_id: id, direction: direction }));
        var row = frontendOrderEl ? frontendOrderEl.querySelector('[data-provider-row="' + id + '"]') : null;
        var targetId = 0;
        if (row) {
            var btn = direction === 'up'
                ? row.querySelector('[data-action="frontend-move-up"]')
                : row.querySelector('[data-action="frontend-move-down"]');
            targetId = btn ? parseInt(btn.getAttribute('data-target-id') || '0', 10) || 0 : 0;
        }
        Admin.fetchJson(api + '?action=reorder_frontend', { method: 'POST', body: { id: id, target_id: targetId, direction: direction, user_id: selectedUserId() } })
            .then(function (json) {
                debugLog('action:move-provider-frontend:response', {
                    success: json.success,
                    vendors_len: json.data && Array.isArray(json.data.vendors) ? json.data.vendors.length : null,
                    providers_len: json.data && Array.isArray(json.data.providers) ? json.data.providers.length : null
                });
                if (!json.success) throw new Error(json.message || '调整失败');
                return refreshAfterMutation('已调整前台模型排序');
            })
            .catch(function (err) { Admin.showToast(err.message || '调整失败', 'error'); });
    }

    function toggleVisibility(scopeType, scopeId) {
        debugLog('action:toggle-visibility:start', debugSnapshot({ scope_type: scopeType, scope_id: scopeId }));
        var uid = selectedUserId();
        if (uid <= 0) {
            Admin.showToast('请先选择用户', 'error');
            return;
        }
        var hidden = !isHidden(scopeType, scopeId);
        Admin.fetchJson(api + '?action=set_visibility', {
            method: 'POST',
            body: {
                user_id: uid,
                scope_type: scopeType,
                scope_id: scopeId,
                hidden: hidden
            }
        }).then(function (json) {
            debugLog('action:toggle-visibility:response', {
                success: json.success,
                vendors_len: json.data && Array.isArray(json.data.vendors) ? json.data.vendors.length : null,
                providers_len: json.data && Array.isArray(json.data.providers) ? json.data.providers.length : null,
                rules_len: json.data && Array.isArray(json.data.visibility_rules) ? json.data.visibility_rules.length : null,
                effective_len: json.data && Array.isArray(json.data.effective_providers) ? json.data.effective_providers.length : null
            });
            if (!json.success) throw new Error(json.message || '操作失败');
            return refreshAfterMutation(hidden ? '已隐藏' : '已恢复可见');
        }).catch(function (err) {
            Admin.showToast(err.message || '操作失败', 'error');
        });
    }

    function toggleAllow(scopeType, scopeId) {
        var uid = selectedUserId();
        if (uid <= 0) {
            Admin.showToast('请先选择用户', 'error');
            return;
        }
        var item = visibilityScopeItem(scopeType, scopeId);
        var allowed = !isAllowed(scopeType, scopeId);
        var run = function () {
            Admin.fetchJson(api + '?action=set_visibility', {
                method: 'POST',
                body: {
                    user_id: uid,
                    scope_type: scopeType,
                    scope_id: scopeId,
                    visibility: 'allow',
                    allowed: allowed
                }
            }).then(function (json) {
                if (!json.success) throw new Error(json.message || '操作失败');
                return refreshAfterMutation(allowed ? '已加入开放名单' : '已移出开放名单');
            }).catch(function (err) {
                Admin.showToast(err.message || '操作失败', 'error');
            });
        };
        if (allowed && item && allowCount(item) === 0) {
            Admin.confirmDialog('这会把该' + (scopeType === 'vendor' ? '厂商' : '模型') + '切换为“仅开放名单用户可见”，其他用户将自动不可见。确定继续吗？').then(function (ok) {
                if (ok) run();
            });
            return;
        }
        run();
    }

    function allowlistScopeLabel(scopeType, scopeId) {
        var item = visibilityScopeItem(scopeType, scopeId);
        if (!item) return (scopeType === 'vendor' ? '厂商' : '模型') + ' #' + scopeId;
        if (scopeType === 'vendor') return '厂商：' + (item.name || ('#' + scopeId));
        return '模型：' + providerLabel(item);
    }

    function openAllowlistModal(scopeType, scopeId) {
        editingAllowlistScope = { scopeType: scopeType, scopeId: scopeId };
        editingAllowlistUserIds = [];
        document.getElementById('allowlist-modal-title').textContent = '管理开放名单 - ' + allowlistScopeLabel(scopeType, scopeId);
        document.getElementById('allowlist-user-search').value = '';
        allowlistStatus.textContent = '加载中...';
        document.getElementById('allowlist-user-list').innerHTML = '<p class="hint" style="padding:20px;text-align:center;">加载中...</p>';
        allowlistModal.style.display = 'flex';
        var loadUsersPromise = cachedUsers.length ? Promise.resolve() : loadUsers();
        Promise.all([
            loadUsersPromise,
            Admin.fetchJson(api + '?action=allowlist&scope_type=' + encodeURIComponent(scopeType) + '&scope_id=' + encodeURIComponent(scopeId))
        ])
            .then(function (results) {
                var json = results[1];
                if (!json.success) throw new Error(json.message || '加载开放名单失败');
                editingAllowlistUserIds = (json.data && json.data.user_ids) || [];
                allowlistStatus.textContent = editingAllowlistUserIds.length ? ('当前开放 ' + editingAllowlistUserIds.length + ' 人') : '当前无开放名单，默认所有未隐藏用户可见。';
                renderAllowlistUsers();
            })
            .catch(function (err) {
                allowlistStatus.textContent = err.message || '加载失败';
                Admin.showToast(allowlistStatus.textContent, 'error');
            });
    }

    function closeAllowlistModal() {
        allowlistModal.style.display = 'none';
        editingAllowlistScope = null;
        editingAllowlistUserIds = [];
    }

    function renderAllowlistUsers() {
        var list = document.getElementById('allowlist-user-list');
        var keyword = (document.getElementById('allowlist-user-search').value || '').trim().toLowerCase();
        var selected = {};
        editingAllowlistUserIds.forEach(function (id) { selected[parseInt(id, 10)] = true; });
        var users = cachedUsers.filter(function (u) {
            var label = ((u.display_name || '') + ' ' + (u.username || '') + ' ' + u.user_id).toLowerCase();
            return !keyword || label.indexOf(keyword) !== -1;
        });
        if (!users.length) {
            list.innerHTML = '<p class="hint" style="padding:20px;text-align:center;">没有匹配的用户。</p>';
            return;
        }
        list.innerHTML = users.map(function (u) {
            var id = parseInt(u.user_id, 10);
            var label = u.display_name || u.username || ('用户 #' + id);
            return '<label class="allowlist-user-row">'
                + '<input type="checkbox" data-allow-user-id="' + id + '"' + (selected[id] ? ' checked' : '') + '>'
                + '<span>' + Admin.escapeHtml(label) + '</span>'
                + '<small>#' + id + (u.username ? ' · ' + Admin.escapeHtml(u.username) : '') + '</small>'
                + '</label>';
        }).join('');
    }

    function updateAllowlistSelection(userId, checked) {
        userId = parseInt(userId, 10) || 0;
        if (userId <= 0) return;
        var map = {};
        editingAllowlistUserIds.forEach(function (id) { map[parseInt(id, 10)] = true; });
        if (checked) {
            map[userId] = true;
        } else {
            delete map[userId];
        }
        editingAllowlistUserIds = Object.keys(map).map(function (id) { return parseInt(id, 10); }).sort(function (a, b) { return a - b; });
    }

    function saveAllowlist() {
        if (!editingAllowlistScope) return;
        Admin.fetchJson(api + '?action=set_allowlist', {
            method: 'POST',
            body: {
                user_id: selectedUserId(),
                scope_type: editingAllowlistScope.scopeType,
                scope_id: editingAllowlistScope.scopeId,
                user_ids: editingAllowlistUserIds
            }
        }).then(function (json) {
            if (!json.success) throw new Error(json.message || '保存失败');
            closeAllowlistModal();
            return refreshAfterMutation(editingAllowlistUserIds.length ? '开放名单已保存' : '开放名单已清空');
        }).catch(function (err) {
            allowlistStatus.textContent = err.message || '保存失败';
            Admin.showToast(allowlistStatus.textContent, 'error');
        });
    }

    if (frontendOrderEl) {
        frontendOrderEl.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-action]');
            if (!btn) return;
            e.preventDefault();
            e.stopPropagation();
            if (btn.disabled) return;
            var action = btn.getAttribute('data-action');
            var id = parseInt(btn.getAttribute('data-id'), 10);
            var targetId = parseInt(btn.getAttribute('data-target-id'), 10) || 0;
            if (action === 'frontend-move-up') {
                moveProviderFrontend(id, 'up', targetId);
            } else if (action === 'frontend-move-down') {
                moveProviderFrontend(id, 'down', targetId);
            }
        });
    }

    if (listEl) {
        listEl.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-action]');
            if (!btn) return;
            e.preventDefault();
            e.stopPropagation();
            if (btn.disabled) return;
            var action = btn.getAttribute('data-action');
            var id = parseInt(btn.getAttribute('data-id'), 10);
            var vendorId = parseInt(btn.getAttribute('data-vendor-id'), 10);
            debugLog('click:list-action', debugSnapshot({
                action: action,
                id: id,
                vendor_id: vendorId,
                target_tag: e.target && e.target.tagName
            }));
            if (action === 'edit') {
                var found = cachedProviders.find(function (p) { return parseInt(p.id, 10) === id; });
                if (found) openProviderModal(found);
            } else if (action === 'test') {
                testProvider(id);
            } else if (action === 'set-default') {
                setDefault(id);
            } else if (action === 'delete') {
                deleteProvider(id);
            } else if (action === 'move-up') {
                moveProvider(id, 'up');
            } else if (action === 'move-down') {
                moveProvider(id, 'down');
            } else if (action === 'edit-vendor') {
                var v = cachedVendors.find(function (item) { return parseInt(item.id, 10) === vendorId; });
                if (v) openVendorModal(v);
            } else if (action === 'test-vendor') {
                testVendor(vendorId);
            } else if (action === 'toggle-vendor-allow') {
                toggleAllow('vendor', vendorId);
            } else if (action === 'manage-vendor-allowlist') {
                openAllowlistModal('vendor', vendorId);
            } else if (action === 'add-model') {
                openProviderModal(null, vendorId);
            } else if (action === 'delete-vendor') {
                deleteVendor(vendorId);
            } else if (action === 'toggle-vendor-user') {
                toggleVisibility('vendor', vendorId);
            } else if (action === 'toggle-model-allow') {
                toggleAllow('model', id);
            } else if (action === 'manage-model-allowlist') {
                openAllowlistModal('model', id);
            } else if (action === 'toggle-model-user') {
                toggleVisibility('model', id);
            }
        });
    }

    vendorModal.addEventListener('click', function (e) {
        if (e.target === vendorModal || e.target.closest('[data-vendor-action="cancel"]')) closeVendorModal();
    });
    providerModal.addEventListener('click', function (e) {
        if (e.target === providerModal || e.target.closest('[data-provider-action="cancel"]')) closeProviderModal();
    });
    allowlistModal.addEventListener('click', function (e) {
        if (e.target === allowlistModal || e.target.closest('[data-allowlist-action="cancel"]')) closeAllowlistModal();
    });
    document.getElementById('allowlist-user-list').addEventListener('change', function (e) {
        var input = e.target.closest('[data-allow-user-id]');
        if (!input) return;
        updateAllowlistSelection(input.getAttribute('data-allow-user-id'), input.checked);
        allowlistStatus.textContent = editingAllowlistUserIds.length ? ('当前已选 ' + editingAllowlistUserIds.length + ' 人') : '当前未选择任何用户。';
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeVendorModal();
            closeProviderModal();
            closeAllowlistModal();
        }
    });

    bindClick('btn-save-model-settings', saveModelSettings);
    bindClick('btn-refresh-models', safeRefreshAll);
    bindClick('btn-vendor-add', function () { openVendorModal(null); });
    bindClick('btn-vendor-save', saveVendor);
    bindClick('btn-vendor-test', function () { testVendor(null); });
    bindClick('btn-prov-add', function () { openProviderModal(null); });
    bindClick('btn-prov-cancel', closeProviderModal);
    bindClick('btn-prov-save', saveProvider);
    bindClick('btn-prov-test', function () { testProvider(null); });
    bindClick('btn-prov-test-embedding', testEmbeddingProvider);
    bindClick('btn-prov-detect', detectByModelName);
    bindChange('cap-embedding', toggleEmbeddingExtraRow);
    bindChange('cap-in-image', toggleImageInputExtraRow);
    bindChange('cap-in-image-tool', toggleImageInputExtraRow);
    bindChange('visibility-user-select', function () { syncUserSelects('visibility-user-select'); });
    bindChange('visibility-user-select-2', function () { syncUserSelects('visibility-user-select-2'); });
    bindClick('btn-allowlist-save', saveAllowlist);
    bindClick('btn-allowlist-check-all', function () {
        editingAllowlistUserIds = cachedUsers.map(function (u) { return parseInt(u.user_id, 10); }).filter(function (id) { return id > 0; });
        renderAllowlistUsers();
    });
    bindClick('btn-allowlist-clear', function () {
        editingAllowlistUserIds = [];
        renderAllowlistUsers();
    });
    bindClick('btn-clear-vendor-search', function () { clearVendorSearch('button'); });
    document.getElementById('allowlist-user-search').addEventListener('input', renderAllowlistUsers);
    ['keydown', 'pointerdown', 'mousedown', 'touchstart'].forEach(function (eventName) {
        document.getElementById('vendor-search').addEventListener(eventName, markVendorSearchUserInteracted);
    });
    document.getElementById('vendor-search').addEventListener('input', function (e) {
        if (!vendorSearchUserInteracted) {
            debugLog('search:ignored-autofill-input', debugSnapshot({
                input_type: e && e.inputType ? e.inputType : '',
                is_trusted: e ? e.isTrusted : null
            }));
            clearVendorSearch('autofill-input');
            return;
        }
        vendorSearchTouched = true;
        debugLog('search:input', debugSnapshot({
            input_type: e && e.inputType ? e.inputType : '',
            is_trusted: e ? e.isTrusted : null
        }));
        renderVendors();
    });
    setTimeout(function () {
        var input = document.getElementById('vendor-search');
        if (input && input.value && !vendorSearchTouched) {
            debugLog('search:autofill-cleared', debugSnapshot({ value: input.value }));
            input.value = '';
        }
    }, 200);

    window.ChatModelDebug = {
        version: debugVersion,
        snapshot: debugSnapshot,
        vendors: function () { return cachedVendors.map(debugVendorSummary); },
        providers: function () { return cachedProviders.map(debugProviderSummary); },
        refresh: safeRefreshAll,
        dump: function () {
            var snap = debugSnapshot();
            debugLog('manual:dump', snap);
            debugTable('manual:vendors', cachedVendors.map(debugVendorSummary));
            debugTable('manual:providers', cachedProviders.map(debugProviderSummary));
            return snap;
        }
    };
    debugLog('boot', debugSnapshot());
    Promise.all([loadSettings(), loadUsers()]).then(function () {
        safeRefreshAll();
    });
    loadPresets();
})();
</script>

<?php page_footer(); ?>
