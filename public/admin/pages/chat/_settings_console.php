<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/_tabs.php';

if (!ADMIN_IS_SUPER) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

$chatSettingsConsoleMode = $chatSettingsConsoleMode ?? 'overview';
$chatSettingsConsoleConfigs = [
    'overview' => [
        'title' => '聊天总览',
        'heading' => '聊天总览',
        'tab' => 'overview',
        'nav' => 'chat',
        'settings_title' => '后台入口',
        'save_label' => '保存设置',
        'sections' => ['stats', 'overview'],
    ],
    'models' => [
        'title' => '模型配置',
        'heading' => '模型配置',
        'tab' => 'models',
        'nav' => 'chat_models',
        'settings_title' => '模型职责分配',
        'save_label' => '保存模型职责',
        'sections' => ['stats', 'settings', 'models', 'providers'],
    ],
    'runtime' => [
        'title' => '运行设置',
        'heading' => '运行设置',
        'tab' => 'runtime',
        'nav' => 'chat_runtime',
        'settings_title' => '运行设置',
        'save_label' => '保存运行设置',
        'sections' => ['stats', 'settings', 'runtime'],
    ],
    'tools' => [
        'title' => '工具与联网',
        'heading' => '工具与联网',
        'tab' => 'tools',
        'nav' => 'chat_tools',
        'settings_title' => '工具与联网',
        'save_label' => '保存工具设置',
        'sections' => ['stats', 'settings', 'tools'],
    ],
];
$chatSettingsConsoleConfig = $chatSettingsConsoleConfigs[$chatSettingsConsoleMode] ?? $chatSettingsConsoleConfigs['overview'];

function chat_settings_console_show(string $sections): bool
{
    global $chatSettingsConsoleConfig;
    $visible = $chatSettingsConsoleConfig['sections'] ?? [];
    foreach (preg_split('/\s+/', trim($sections)) as $section) {
        if ($section !== '' && in_array($section, $visible, true)) {
            return true;
        }
    }
    return false;
}

function chat_settings_console_attrs(string $sections): string
{
    $escaped = htmlspecialchars($sections, ENT_QUOTES, 'UTF-8');
    $hidden = chat_settings_console_show($sections) ? '' : ' is-console-hidden';
    return ' data-console-section="' . $escaped . '" class="' . $hidden . '"';
}

function chat_settings_console_class(string $sections, string $className = ''): string
{
    $classes = trim($className . (chat_settings_console_show($sections) ? '' : ' is-console-hidden'));
    return $classes === '' ? '' : ' class="' . htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') . '"';
}

page_header($chatSettingsConsoleConfig['title'], $chatSettingsConsoleConfig['nav']);
?>

<div class="page-header">
    <h1><?php echo htmlspecialchars($chatSettingsConsoleConfig['heading'], ENT_QUOTES, 'UTF-8'); ?></h1>
    <div>
        <a class="btn btn-secondary" href="/chat/" target="_blank" rel="noopener">打开聊天前台</a>
    </div>
</div>

<?php chat_admin_tabs($chatSettingsConsoleConfig['tab']); ?>

<style>
.chat-admin-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; margin-bottom: 20px; }
.chat-admin-stat { background: #fafafa; border: 1px solid #f0f0f0; border-radius: 8px; padding: 14px 16px; }
.chat-admin-stat strong { display: block; font-size: 24px; color: #1a1a2e; margin-bottom: 4px; }
.chat-admin-stat span { color: #888; font-size: 12px; }
.chat-admin-note { color: #888; line-height: 1.8; font-size: 13px; }
.chat-admin-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }
.chat-admin-code { font-family: ui-monospace, SFMono-Regular, Consolas, monospace; font-size: 12px; }
.chat-admin-toolbar { display:flex; align-items:center; gap:10px; }
.chat-admin-toolbar h3 { margin:0; font-size:16px; }
.cap-section { background:#fafafa; border:1px solid #f0f0f0; border-radius:8px; padding:14px 16px; margin-bottom:14px; }
.cap-section-title { display:flex; align-items:center; justify-content:space-between; font-weight:600; font-size:13px; color:#444; margin-bottom:10px; }
.cap-grid { display:grid; grid-template-columns: repeat(3, 1fr); gap:8px 18px; }
.cap-grid label { display:flex; align-items:center; gap:6px; font-weight:400; cursor:pointer; }
.cap-grid-clean { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.cap-option { align-items:flex-start !important; gap:10px !important; padding:10px 12px; background:#fff; border:1px solid #f0f0f0; border-radius:8px; }
.cap-option span { display:flex; flex-direction:column; gap:3px; line-height:1.35; }
.cap-option strong { font-size:13px; color:#333; }
.cap-option small { font-size:12px; color:#888; }
.cap-num-grid { display:grid; grid-template-columns: repeat(2, 1fr); gap:10px 18px; }
.cap-num-grid .form-group { margin:0; }
.preset-row { display:flex; gap:8px; flex-wrap:wrap; padding:6px 0 12px; }
.preset-chip { display:inline-flex; align-items:center; gap:6px; padding:6px 12px; background:#f0f4ff; border:1px solid #d0dffd; border-radius:16px; font-size:13px; cursor:pointer; transition:all 0.15s; }
.preset-chip:hover { background:#e0eaff; border-color:#9bb8f5; }
.detect-pill { display:inline-flex; align-items:center; gap:4px; padding:3px 10px; background:#e6f7e6; border:1px solid #b6e3b6; border-radius:12px; font-size:12px; color:#2d6a2d; margin-left:8px; }
.cap-badge { display:inline-block; padding:2px 7px; background:#eef2f7; border-radius:4px; font-size:11px; color:#555; margin-right:4px; }
.chat-overview-grid { display:grid; grid-template-columns:repeat(3,minmax(0,1fr)); gap:14px; margin-bottom:20px; }
.chat-overview-card { display:block; border:1px solid #edf0f5; background:#fff; border-radius:8px; padding:16px; color:#2f3542; text-decoration:none; min-height:104px; }
.chat-overview-card:hover { border-color:#c9b8f2; background:#faf7ff; }
.chat-overview-card strong { display:block; font-size:16px; margin-bottom:8px; color:#1f2937; }
.chat-overview-card span { display:block; color:#6b7280; font-size:13px; line-height:1.6; }
.is-console-hidden { display:none !important; }
@media (max-width: 900px) { .chat-overview-grid { grid-template-columns:1fr; } }
</style>

<div class="chat-admin-stats">
    <div class="chat-admin-stat"><strong id="stat-today-calls">-</strong><span>今日调用</span></div>
    <div class="chat-admin-stat"><strong id="stat-total-calls">-</strong><span>累计调用</span></div>
    <div class="chat-admin-stat"><strong id="stat-today-users">-</strong><span>今日用户</span></div>
</div>

<div<?php echo chat_settings_console_class('overview'); ?> data-console-section="overview">
    <div class="chat-overview-grid">
        <a class="chat-overview-card" href="/admin/pages/chat/models.php" title="配置聊天模型提供商、默认模型、模型能力和专用模型职责。">
            <strong>模型配置</strong>
            <span>管理 provider、测试连通性、配置标题/记忆/向量专用模型。</span>
        </a>
        <a class="chat-overview-card" href="/admin/pages/chat/runtime.php" title="配置聊天入口、每日限额、摘要、自动记忆等运行参数。">
            <strong>运行设置</strong>
            <span>控制聊天是否可用、上下文条数、摘要阈值和自动记忆阈值。</span>
        </a>
        <a class="chat-overview-card" href="/admin/pages/chat/memory.php" title="查看和治理长期记忆，支持筛选、分页、批量处理和模型重算。">
            <strong>记忆管理</strong>
            <span>处理长期记忆、治理状态、类型、主题键、向量状态和批量操作。</span>
        </a>
        <a class="chat-overview-card" href="/admin/pages/chat/context.php" title="重建并预览某次回答前最终发送给模型的上下文。">
            <strong>上下文调试</strong>
            <span>排查摘要、记忆注入、token 预算和最终消息内容。</span>
        </a>
        <a class="chat-overview-card" href="/admin/pages/chat/tools.php" title="配置工具调用、联网搜索和搜索适配器。">
            <strong>工具与联网</strong>
            <span>管理工具规划器、web search 服务、API key、adapter 生成和测试。</span>
        </a>
        <a class="chat-overview-card" href="/admin/pages/chat/diagnostics.php" title="查看运行健康、错误日志和残留生成修复工具。">
            <strong>运行诊断</strong>
            <span>集中处理健康概览、上下文错误、残留 streaming 占位和修复操作。</span>
        </a>
    </div>
</div>

<!-- 运行设置 -->
<div<?php echo chat_settings_console_class('settings', 'card'); ?> data-console-section="settings" style="margin-bottom:20px;">
    <div class="card-header">
        <div class="chat-admin-toolbar" style="justify-content:space-between;">
            <h3><?php echo htmlspecialchars($chatSettingsConsoleConfig['settings_title'], ENT_QUOTES, 'UTF-8'); ?></h3>
            <button class="btn btn-primary" id="btn-save-settings" title="保存本页可见设置；隐藏设置会保持当前已加载值。"><?php echo htmlspecialchars($chatSettingsConsoleConfig['save_label'], ENT_QUOTES, 'UTF-8'); ?></button>
        </div>
    </div>
    <div class="card-body">
        <div<?php echo chat_settings_console_class('runtime', 'form-row'); ?> data-console-section="runtime">
            <div class="form-group" style="flex:1;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-enabled" checked> 开启聊天前台
                </label>
                <div class="hint">关闭后，用户无法继续发送消息，但历史会话仍保留。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-entry-visible" checked> 在主站个人中心显示「BT」入口
                </label>
                <div class="hint">关闭后，用户登录后的下拉菜单不再显示 BT 项；直接访问 <code>/chat/</code> 仍可进入（除非也关了上面的「开启聊天前台」）。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label>每用户每日聊天调用上限</label>
                <input type="number" id="chat-daily-limit" min="0" step="1" value="50">
                <div class="hint">0 表示不限。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label>最近上下文条数</label>
                <input type="number" id="chat-context-limit" min="1" max="50" step="1" value="20">
                <div class="hint">发送给模型的最近对话消息数量。</div>
            </div>
        </div>
        <div<?php echo chat_settings_console_class('runtime', 'form-row'); ?> data-console-section="runtime">
            <div class="form-group" style="flex:1;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-summary-enabled" checked> 开启摘要记忆
                </label>
            </div>
            <div class="form-group" style="flex:1;">
                <label>摘要触发消息数</label>
                <input type="number" id="chat-summary-trigger" min="2" max="200" step="1" value="30">
                <div class="hint">条数 / token 任一满足即触发摘要。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label>摘要触发 token 数</label>
                <input type="number" id="chat-summary-trigger-tokens" min="1000" max="200000" step="500" value="8000">
                <div class="hint">未摘消息累计估算 token 超过此值即触发。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label>摘要分块注入数</label>
                <input type="number" id="chat-summary-chunk-limit" min="0" max="10" step="1" value="3">
                <div class="hint">每次上下文额外带最近 N 个历史摘要分块；0 表示只带滚动摘要。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label>长期记忆注入条数</label>
                <input type="number" id="chat-memory-limit" min="1" max="50" step="1" value="20">
            </div>
        </div>
        <div<?php echo chat_settings_console_class('models', 'form-row'); ?> data-console-section="models">
            <div class="form-group" style="flex:1;">
                <label>标题生成专用提供商</label>
                <select id="chat-title-provider">
                    <option value="0">跟当前聊天模型一致</option>
                </select>
                <div class="hint">用于新对话自动生成 5-10 字短标题。建议配置非推理、速度快、成本低的小模型。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label>记忆 / 摘要专用提供商</label>
                <select id="chat-memory-provider">
                    <option value="0">跟主默认提供商一致</option>
                </select>
                <div class="hint">用于会话摘要、文件导入提炼、从对话提炼记忆。建议挑长上下文便宜模型（gemini-1.5-pro / gpt-4o-mini / claude-3.5-haiku-200k）。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label>Embedding（向量检索）专用提供商</label>
                <select id="chat-embedding-provider">
                    <option value="0">未启用（注入按权重 + 时间排序）</option>
                </select>
                <div class="hint">勾选 provider「⚡ embedding 能力」并填 embedding 模型名后，注入会按当前消息相关度优先选 top-K 条记忆。仅会列出已勾选 embedding 的提供商。</div>
            </div>
        </div>
        <div<?php echo chat_settings_console_class('runtime', 'form-row'); ?> data-console-section="runtime">
            <div class="form-group" style="flex:0 0 auto;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-memory-enabled" checked> 开启长期记忆
                </label>
                <div class="hint">影响上下文注入和自动记忆入口。</div>
            </div>
            <div class="form-group" style="flex:1;">
                <label>记忆提炼最大字符数</label>
                <div class="form-row" style="gap:12px;margin:0 0 12px 0;">
                    <div class="form-group" style="flex:0 0 auto;">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                            <input type="checkbox" id="chat-memory-v2-enabled"> Memory V2
                        </label>
                        <div class="hint">启用独立记忆库 chat_memory.sqlite。</div>
                    </div>
                    <div class="form-group" style="flex:0 0 auto;">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                            <input type="checkbox" id="chat-memory-v2-read-enabled"> V2 读取
                        </label>
                        <div class="hint">聊天上下文只读取 V2 active 记忆。</div>
                    </div>
                    <div class="form-group" style="flex:0 0 auto;">
                        <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                            <input type="checkbox" id="chat-memory-v2-write-enabled"> V2 写入
                        </label>
                        <div class="hint">允许 Agent 写记忆建议；旧自动记忆抽取会跳过。</div>
                    </div>
                </div>
                <div class="form-row" style="gap:12px;margin:8px 0 12px 0;flex-wrap:wrap;">
                    <div class="form-group" style="flex:0 0 160px;">
                        <label>审核阈值</label>
                        <input type="number" id="chat-memory-v2-review-threshold" min="0" max="1" step="0.01" value="0.5">
                    </div>
                    <div class="form-group" style="flex:0 0 160px;">
                        <label>自动通过阈值</label>
                        <input type="number" id="chat-memory-v2-auto-apply-threshold" min="0" max="1" step="0.01" value="0.88">
                    </div>
                    <div class="form-group" style="flex:0 0 160px;">
                        <label>清洗轮数</label>
                        <input type="number" id="chat-memory-v2-cleanup-max-rounds" min="1" max="10" step="1" value="3">
                    </div>
                    <div class="form-group" style="flex:0 0 160px;">
                        <label>强相似阈值</label>
                        <input type="number" id="chat-memory-v2-cleanup-strong-threshold" min="0" max="1" step="0.01" value="0.92">
                    </div>
                    <div class="form-group" style="flex:0 0 160px;">
                        <label>中相似阈值</label>
                        <input type="number" id="chat-memory-v2-cleanup-medium-threshold" min="0" max="1" step="0.01" value="0.82">
                    </div>
                    <div class="form-group" style="flex:0 0 160px;">
                        <label>簇内上限</label>
                        <input type="number" id="chat-memory-v2-cleanup-cluster-limit" min="2" max="20" step="1" value="8">
                    </div>
                </div>
                <input type="number" id="chat-memory-max-chars" min="50000" max="2000000" step="50000" value="200000">
                <div class="hint">单次提炼喂给模型的最大字符数。<strong>&gt; 500k 时单次调用可能数分钟</strong>，需所选记忆模型支持长上下文（gemini 1.5+ / claude 3.5 / 部分 gpt-4o-200k）。</div>
            </div>
            <div class="form-group" style="flex:0 0 200px;">
                <label>Embedding top-K</label>
                <input type="number" id="chat-embedding-topk" min="1" max="50" step="1" value="8">
                <div class="hint">每次注入按相似度选最相关的 K 条。</div>
            </div>
        </div>

        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools" style="border-top:1px dashed #e5e7eb;padding-top:14px;margin-top:14px;">
            <div class="form-group" style="flex:1;min-width:220px;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-tools-enabled" checked> 开启工具调用
                </label>
                <div class="hint">服务端总开关。关闭后，前台即使开启工具调用也不会执行时间、网页读取、联网搜索等工具。</div>
            </div>
            <div class="form-group" style="flex:1;min-width:240px;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-tool-planner-enabled" checked> 启用工具规划器
                </label>
                <div class="hint">开启后，模型会按问题判断是否需要调用工具；关闭后只保留关键词规则和前台「网页搜索」强制调用。</div>
            </div>
            <div class="form-group" style="flex:0 0 180px;">
                <label>单次最多工具调用数</label>
                <input type="number" id="chat-tool-planner-max-calls" min="1" max="5" step="1" value="3">
                <div class="hint">建议 1-3；越大越慢。</div>
            </div>
        </div>

        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools" style="border-top:1px dashed #e5e7eb;padding-top:14px;margin-top:14px;">
            <div class="form-group" style="flex:1;min-width:220px;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-agent-enabled"> 启用 Agent Loop
                </label>
                <div class="hint">开启后由主模型原生 tool calling 自主决定是否调用工具；关闭时继续使用旧的规则/规划器链路。</div>
            </div>
            <div class="form-group" style="flex:0 0 170px;">
                <label>最大工具调用次数</label>
                <input type="number" id="chat-agent-max-tool-calls" min="3" max="10" step="1" value="6">
                <div class="hint">单轮最多调用几次工具，默认 6，防止循环。</div>
            </div>
            <div class="form-group" style="flex:0 0 170px;">
                <label>总超时秒数</label>
                <input type="number" id="chat-agent-total-timeout" min="15" max="300" step="5" value="90">
                <div class="hint">一次对话中 Agent 决策和工具调用的总时间上限。</div>
            </div>
            <div class="form-group" style="flex:0 0 170px;">
                <label>单工具超时秒数</label>
                <input type="number" id="chat-agent-single-tool-timeout" min="3" max="60" step="1" value="10">
                <div class="hint">单次工具执行的基础超时，HTTP 工具也会受安全设置限制。</div>
            </div>
        </div>

        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools">
            <div class="form-group" style="flex:0 0 180px;">
                <label>重复调用阈值</label>
                <input type="number" id="chat-agent-duplicate-limit" min="1" max="5" step="1" value="1">
                <div class="hint">同一工具 + 相同参数最多允许几次，默认 1 即不重复。</div>
            </div>
            <div class="form-group" style="flex:0 0 180px;">
                <label>失败重试次数</label>
                <input type="number" id="chat-agent-retry-count" min="0" max="3" step="1" value="1">
                <div class="hint">仅网络超时、搜索空结果等临时失败会重试。</div>
            </div>
            <div class="form-group" style="flex:0 0 220px;">
                <label>工具结果注入字符数</label>
                <input type="number" id="chat-agent-tool-context-chars" min="300" max="12000" step="100" value="2000">
                <div class="hint">完整结果入库，这里只控制注入模型的摘要长度。</div>
            </div>
        </div>

        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools" style="border-top:1px dashed #e5e7eb;padding-top:14px;margin-top:14px;">
            <div class="form-group" style="flex:1;min-width:220px;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-image-tool-enabled"> 开启 Agent 图像工具
                </label>
                <div class="hint">开启后，主聊天模型可以自行决定调用画图/改图工具；主模型会先润色提示词，再交给下方图像模型执行。</div>
            </div>
            <div class="form-group" style="flex:1;min-width:220px;">
                <label>图片理解模型</label>
                <select id="chat-image-tool-analyze-provider">
                    <option value="0">未配置</option>
                </select>
                <div class="hint">用于 analyze_image：当用户引用图片并询问内容、评价、识别文字等，由主模型自行决定调用这个视觉模型；不用于改图。</div>
            </div>
            <div class="form-group" style="flex:1;min-width:220px;">
                <label>文生图模型</label>
                <select id="chat-image-tool-generate-provider">
                    <option value="0">未配置</option>
                </select>
                <div class="hint">这里允许选择任意已启用模型：支持 /images/generations、/images/edits、/responses 或聊天式返回图片的兼容模型都可以放这里。未配置时不会暴露 generate_image 工具。</div>
            </div>
            <div class="form-group" style="flex:1;min-width:220px;">
                <label>图片编辑模型</label>
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;margin-bottom:8px;">
                    <input type="checkbox" id="chat-image-tool-reference-separate"> 单独指定参考图 / 改图模型
                </label>
                <select id="chat-image-tool-edit-provider">
                    <option value="0">未配置</option>
                </select>
                <div class="hint">可选择专用改图模型，也可选择“使用文生图模型（参考图模式）”。参考图模式会把原图直接交给文生图模型；如果该端点不支持图片输入，会返回明确错误。</div>
            </div>
        </div>

        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools">
            <div class="form-group" style="flex:0 0 170px;">
                <label>默认尺寸</label>
                <input type="text" id="chat-image-tool-default-size" value="1024x1024" placeholder="1024x1024">
                <div class="hint">留给图像工具的默认尺寸；模型不支持时会被忽略。</div>
            </div>
            <div class="form-group" style="flex:0 0 170px;">
                <label>默认质量</label>
                <select id="chat-image-tool-default-quality">
                    <option value="standard">standard</option>
                    <option value="hd">hd</option>
                    <option value="high">high</option>
                    <option value="medium">medium</option>
                    <option value="low">low</option>
                    <option value="auto">auto</option>
                </select>
                <div class="hint">发送给图像模型的 quality 参数。</div>
            </div>
            <div class="form-group" style="flex:0 0 160px;">
                <label>最大张数</label>
                <input type="number" id="chat-image-tool-max-count" min="1" max="8" step="1" value="1">
                <div class="hint">限制单次工具调用最多生成几张图。</div>
            </div>
            <div class="form-group" style="flex:0 0 170px;">
                <label>图像超时秒数</label>
                <input type="number" id="chat-image-tool-timeout" min="30" max="1800" step="10" value="120">
                <div class="hint">图像生成通常比文字慢，建议 120 秒以上。</div>
            </div>
        </div>

        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools" style="border-top:1px dashed #e5e7eb;padding-top:14px;margin-top:14px;">
            <div class="form-group" style="flex:1;min-width:220px;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-http-tool-block-private-ips" checked> HTTP 工具禁止内网 IP
                </label>
                <div class="hint">默认拦截 localhost、内网、链路本地和保留地址，避免 SSRF 打到服务器内网。</div>
            </div>
            <div class="form-group" style="flex:0 0 180px;">
                <label>允许端口</label>
                <input type="text" id="chat-http-tool-port-allowlist" value="80,443">
                <div class="hint">逗号分隔，默认只允许 80/443。</div>
            </div>
            <div class="form-group" style="flex:0 0 160px;">
                <label>HTTP 超时秒数</label>
                <input type="number" id="chat-http-tool-timeout" min="1" max="60" step="1" value="10">
            </div>
            <div class="form-group" style="flex:0 0 190px;">
                <label>响应上限字节</label>
                <input type="number" id="chat-http-tool-max-response-bytes" min="1024" max="20971520" step="1024" value="5242880">
            </div>
        </div>

        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools">
            <div class="form-group" style="flex:1;min-width:220px;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-http-tool-allow-redirects"> HTTP 工具允许重定向
                </label>
                <div class="hint">默认不跟随重定向；开启后仍会对跳转后的地址做安全校验。</div>
            </div>
            <div class="form-group" style="flex:0 0 170px;">
                <label>最大重定向次数</label>
                <input type="number" id="chat-http-tool-max-redirects" min="0" max="5" step="1" value="0">
            </div>
        </div>

        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools" style="border-top:1px dashed #e5e7eb;padding-top:14px;margin-top:14px;">
            <div class="form-group" style="flex:1;min-width:180px;">
                <label>联网搜索服务</label>
                <select id="chat-web-search-provider">
                    <option value="">使用 .env 配置</option>
                    <option value="bocha">博查 Bocha（国内）</option>
                    <option value="brave">Brave Search</option>
                    <option value="tavily">Tavily</option>
                    <option value="serper">Serper</option>
                    <option value="custom">自定义搜索 API</option>
                </select>
                <div class="hint">国内推荐「博查 Bocha」：默认 <code>https://api.bocha.cn/v1/web-search</code>，可留空 endpoint。</div>
            </div>
            <div class="form-group" style="flex:1;min-width:220px;">
                <label>搜索 API Key <span class="hint">（留空 = 不修改）</span></label>
                <input type="password" id="chat-web-search-api-key" autocomplete="off" placeholder="搜索服务密钥">
                <div class="hint" id="chat-web-search-key-mask"></div>
            </div>
            <div class="form-group" style="flex:2;min-width:260px;">
                <label>搜索接口地址</label>
                <input type="text" id="chat-web-search-endpoint" placeholder="自定义 API 地址；Brave/Tavily/Serper 可留空">
                <div class="hint">自定义接口当前按 POST JSON：<code>{"query":"...","count":5}</code> 调用，使用 <code>Authorization: Bearer Key</code>。如需更复杂的适配，请使用下方「搜索适配器」。</div>
            </div>
            <div class="form-group" style="flex:0 0 120px;">
                <label>结果数</label>
                <input type="number" id="chat-web-search-count" min="1" max="10" step="1" value="5">
            </div>
            <div class="form-group" style="flex:0 0 140px;">
                <label>超时秒数</label>
                <input type="number" id="chat-web-search-timeout" min="5" max="60" step="1" value="20">
            </div>
        </div>

        <!-- 搜索适配器 -->
        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools" style="border-top:1px dashed #e5e7eb;padding-top:14px;margin-top:14px;">
            <div class="form-group" style="flex:1;min-width:300px;">
                <label>搜索适配器（JSON）<span class="hint">仅当「联网搜索服务」选 custom 时生效</span></label>
                <textarea class="chat-admin-code" id="chat-web-search-adapter" rows="6" placeholder="点击「生成适配器」自动填充，或手动粘贴 JSON">{}</textarea>
                <div class="hint">为空或 <code>{}</code> 时走旧版 custom 逻辑（POST + Bearer）。</div>
            </div>
            <div class="form-group" style="flex:1;min-width:300px;">
                <label>粘贴示例 / 文档 / curl / 响应样例 <span class="hint">（不会保存，仅用于生成适配器）</span></label>
                <textarea class="chat-admin-code" id="chat-web-search-sample" rows="6" placeholder="粘贴搜索 API 的 curl 命令、接口文档或 JSON 响应示例..."></textarea>
            </div>
        </div>
        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools" style="align-items:flex-end;">
            <div class="form-group" style="flex:1;min-width:200px;">
                <label>生成适配器所用模型</label>
                <select id="chat-web-search-adapter-provider">
                    <option value="0">自动选择</option>
                </select>
                <div class="hint">优先用「标题生成专用提供商」→「记忆专用提供商」→「默认提供商」。</div>
            </div>
            <div class="form-group" style="flex:1;min-width:200px;">
                <label>测试关键词</label>
                <input type="text" id="chat-web-search-test-query" value="OpenAI news" placeholder="测试搜索用的关键词">
            </div>
            <div class="form-group" style="flex:0 0 auto;">
                <button type="button" class="btn btn-secondary" id="btn-generate-search-adapter">生成适配器</button>
                <button type="button" class="btn btn-secondary" id="btn-test-search-adapter">测试适配器</button>
            </div>
        </div>
        <div<?php echo chat_settings_console_class('tools', 'form-row'); ?> data-console-section="tools">
            <div class="form-group" style="flex:1;">
                <div id="chat-web-search-adapter-status" class="hint"></div>
                <pre id="chat-web-search-adapter-result" class="chat-admin-code" style="display:none;margin-top:8px;background:#f8f9fa;padding:10px;border-radius:6px;max-height:300px;overflow:auto;"></pre>
            </div>
        </div>

        <!-- 自动记忆（类 ChatGPT 跨会话长期记忆） -->
        <div<?php echo chat_settings_console_class('runtime', 'form-row'); ?> data-console-section="runtime" style="border-top:1px dashed #e5e7eb;padding-top:14px;margin-top:14px;">
            <div class="form-group" style="flex:0 0 auto;">
                <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                    <input type="checkbox" id="chat-auto-memory-enabled" checked> 🧠 自动记忆（每轮 assistant 完成后异步扫）
                </label>
                <div class="hint" style="margin-top:6px;">
                    每对话每累计 N 条新消息后异步调「记忆专用提供商」提炼一次稳定信息（偏好 / 人物 / 项目），存到长期记忆并按相关度跨会话注入。<br>
                    完全不影响主聊天流程：失败仅打日志，重复内容自动去重。
                </div>
            </div>
            <div class="form-group" style="flex:1;min-width:180px;">
                <label>触发阈值（每对话累计 N 条新消息）</label>
                <input type="number" id="chat-auto-memory-min" min="2" max="100" step="1" value="6">
                <div class="hint">默认 6：每 6 条用户+助手消息扫一次。调小更灵敏但更费 token，调大更克制。</div>
            </div>
            <div class="form-group" style="flex:1;min-width:180px;">
                <label>单次最多新增条数</label>
                <input type="number" id="chat-auto-memory-max-items" min="1" max="20" step="1" value="5">
                <div class="hint">提炼模型一次最多新增 N 条（去重前）。建议 3-8。</div>
            </div>
            <div class="form-group" style="flex:1;min-width:180px;">
                <label>安静期（秒）</label>
                <input type="number" id="chat-auto-memory-quiet" min="0" max="3600" step="10" value="0">
                <div class="hint">assistant 完成后必须等 N 秒才扫；0 = 立即。设 60 可让用户连续追问几次后再扫，减少噪音。</div>
            </div>
        </div>

        <div id="settings-status" class="hint"></div>
    </div>
</div>

<!-- 提供商表单 -->
<div<?php echo chat_settings_console_class('providers', 'card'); ?> id="provider-form-card" data-console-section="providers" style="display:none;margin-bottom:20px;">
    <div class="card-header" id="provider-form-title">新增聊天提供商</div>
    <div class="card-body">
        <input type="hidden" id="prov-id">

        <div class="cap-section">
            <div class="cap-section-title">⚡ 一键预设（点击自动填充）</div>
            <div class="preset-row" id="preset-row">
                <span class="hint">加载中...</span>
            </div>
            <div class="hint">中转站（NewAPI 等）通常都是 OpenAI 兼容协议，选最接近的预设后再改 base_url 和 API Key 即可。</div>
        </div>

        <div class="cap-section">
            <div class="cap-section-title">🔑 基础信息</div>
            <div class="form-row">
                <div class="form-group" style="flex:1;">
                    <label>名称</label>
                    <input type="text" id="prov-name" placeholder="例如：DeepSeek 主线">
                </div>
                <div class="form-group" style="flex:1;">
                    <label>协议类型</label>
                    <select id="prov-type">
                        <option value="openai_compatible">OpenAI 兼容（中转站默认）</option>
                        <option value="deepseek">DeepSeek 官方</option>
                        <option value="openrouter">OpenRouter</option>
                    </select>
                </div>
            </div>
            <div class="form-group">
                <label>接口地址（base_url）</label>
                <input type="text" id="prov-url" placeholder="https://your-newapi.com/v1/chat/completions">
                <div class="hint">Chat Completions 模式下 URL 可只到 host 或 /v1，保存时自动补 /chat/completions；图片端点请按真实接口填写 /images/generations、/images/edits 或 /responses。</div>
            </div>
            <div class="form-row">
                <div class="form-group" style="flex:1;">
                    <label>API Key <span class="hint">（编辑时留空 = 沿用旧值）</span></label>
                    <input type="password" id="prov-key" placeholder="sk-xxx" autocomplete="off">
                    <div class="hint" id="prov-key-mask"></div>
                </div>
                <div class="form-group" style="flex:1;">
                    <label>模型名称
                        <span class="hint" id="detect-pill" style="display:none;"></span>
                    </label>
                    <div style="display:flex;gap:8px;">
                        <input type="text" id="prov-model" placeholder="gpt-4o-mini" style="flex:1;">
                        <button type="button" class="btn btn-secondary" id="btn-prov-detect" title="按模型名自动识别能力">🪄 自动识别</button>
                    </div>
                </div>
            </div>
        </div>

        <div class="cap-section">
            <div class="cap-section-title">🎨 展示</div>
            <div class="form-row">
                <div class="form-group" style="flex:0 0 120px;">
                    <label>图标</label>
                    <input type="text" id="prov-icon" placeholder="🟢 或 URL" maxlength="64">
                    <div class="hint">表情或图片 URL。</div>
                </div>
                <div class="form-group" style="flex:1;">
                    <label>简介（一行话）</label>
                    <input type="text" id="prov-description" placeholder="例如：OpenAI 旗舰多模态">
                </div>
            </div>
        </div>

        <div class="cap-section">
            <div class="cap-section-title">🧩 会影响功能的能力</div>
            <div class="cap-grid cap-grid-clean">
                <label class="cap-option">
                    <input type="checkbox" id="cap-in-image">
                    <span><strong>图片视觉输入</strong><small>开启后前台允许上传/引用图片；关闭会拦截图片附件。</small></span>
                </label>
                <label class="cap-option">
                    <input type="checkbox" id="cap-in-file">
                    <span><strong>文件解析输入</strong><small>开启后前台允许上传 txt / pdf / docx 等文本类文件并注入上下文。</small></span>
                </label>
                <label class="cap-option">
                    <input type="checkbox" id="cap-out-image">
                    <span><strong>图像生成</strong><small>开启后前台显示画图参数，并按接口模式走聊天画图或图片生成接口。</small></span>
                </label>
                <label class="cap-option">
                    <input type="checkbox" id="cap-reasoning">
                    <span><strong>推理思考</strong><small>开启后前台「思考一下」可用；关闭后用户无法打开思考。</small></span>
                </label>
                <label class="cap-option">
                    <input type="checkbox" id="cap-reasoning-status-only">
                    <span><strong>仅显示思考状态</strong><small>适合不返回思考正文的模型，只显示「正在思考 / 已思考」。</small></span>
                </label>
                <label class="cap-option">
                    <input type="checkbox" id="cap-embedding">
                    <span><strong>Embedding 向量化</strong><small>用于长期记忆相关度检索；勾选后可作为 Embedding 专用提供商。</small></span>
                </label>
            </div>
            <div class="cap-num-grid" id="image-input-extra-row" style="margin-top:10px;display:none;">
                <div class="form-group">
                    <label>单次最多图片张数</label>
                    <input type="number" id="cap-max-img-input" min="0" step="1" value="0">
                    <div class="hint">0 = 不限制；超过会在发送前拦截。</div>
                </div>
                <div class="form-group">
                    <label>单张图片最大 MB</label>
                    <input type="number" id="cap-max-img-size" min="0" step="1" value="0">
                    <div class="hint">0 = 不限制；仅限制用户上传图片。</div>
                </div>
            </div>
            <div class="form-row" id="image-api-row" style="margin-top:10px;display:none;">
                <div class="form-group" style="flex:1;">
                    <label>图像接口模式</label>
                    <select id="cap-image-api">
                        <option value="chat_completions">Chat Completions（中转站聊天式画图）</option>
                        <option value="images_generations">Images Generations（OpenAI 风格文生图）</option>
                        <option value="images_edits">Images Edits（OpenAI 风格改图）</option>
                        <option value="responses">Responses image_generation（OpenAI 新接口）</option>
                    </select>
                    <div class="hint">聊天式画图选 Chat Completions；官方文生图端点选 Images Generations；官方改图端点选 Images Edits；Responses 模型自带图片生成工具时选 Responses。接口地址按真实端点填写。</div>
                </div>
            </div>
            <div class="form-row" id="embedding-extra-row" style="margin-top:10px;display:none;">
                <div class="form-group" style="flex:1;">
                    <label>Embedding 模型名 <span class="hint">（不同于上面的「模型 ID / chat model」）</span></label>
                    <input type="text" id="cap-embedding-model" placeholder="text-embedding-3-small / bge-m3 / gemini-embedding-001 ...">
                    <div class="hint">
                        系统会把上面「接口地址」的 <code>/chat/completions</code> 自动替换成 <code>/embeddings</code> 来调用此模型。<br>
                        ✅ <b>推荐用法</b>：单建一个 <i>Embedding 专用 provider</i>，「接口地址」照常填 chat 端点（如 <code>https://api.xxx/v1/chat/completions</code>），上面的「模型 ID」可随便填占位，下面这里填真正的向量模型；保存后点 <b>「⚡ 测试 Embedding」</b> 按钮验证。<br>
                        ⚠️ 注意：上面的「测试连通性」按钮永远走 chat 接口，纯 embedding provider 用它会报「不是对话模型」，请改用「⚡ 测试 Embedding」。
                    </div>
                </div>
                <div class="form-group" style="flex:0 0 200px;">
                    <label>向量维度 <span class="hint">（自动）</span></label>
                    <input type="number" id="cap-embedding-dim" min="0" step="1" value="0" readonly>
                    <div class="hint">首次写入记忆向量后自动回填。</div>
                </div>
            </div>
        </div>

        <div class="cap-section">
            <div class="cap-section-title">📏 限制</div>
            <div class="cap-num-grid">
                <div class="form-group">
                    <label>上下文窗口（tokens）</label>
                    <input type="number" id="prov-context-window" min="0" step="1024" value="0">
                    <div class="hint">0 = 不限/未知。</div>
                </div>
                <div class="form-group">
                    <label>最大输出（tokens）</label>
                    <input type="number" id="prov-max-output" min="0" step="256" value="0">
                </div>
            </div>
        </div>

        <div class="cap-section">
            <div class="cap-section-title">🔧 高级</div>
            <div class="form-group">
                <label>推理强度</label>
                <input type="text" id="prov-reasoning-effort" list="reasoning-effort-options" placeholder="none / low / medium / high / 留空">
                <datalist id="reasoning-effort-options">
                    <option value="none"></option><option value="low"></option><option value="medium"></option>
                    <option value="high"></option><option value="xhigh"></option><option value="max"></option>
                </datalist>
                <div class="hint">设置为 <code>none</code> 可强制关闭前端推理开关；不影响 capabilities.features.reasoning。</div>
            </div>
            <div class="form-row">
                <div class="form-group" style="flex:1;">
                    <label>扩展参数 JSON</label>
                    <textarea class="chat-admin-code" id="prov-extra-params" rows="3">{}</textarea>
                </div>
                <div class="form-group" style="flex:1;">
                    <label>额外请求头 JSON</label>
                    <textarea class="chat-admin-code" id="prov-extra-headers" rows="3">{}</textarea>
                </div>
            </div>
            <div class="form-group">
                <div style="display:flex;gap:18px;flex-wrap:wrap;">
                    <label><input type="checkbox" id="prov-active" checked> 启用</label>
                    <label><input type="checkbox" id="prov-visible" checked> 前端下拉显示</label>
                    <label><input type="checkbox" id="prov-default"> 设为默认</label>
                </div>
            </div>
        </div>

        <div class="form-actions chat-admin-actions">
            <button class="btn btn-primary" id="btn-prov-save">保存</button>
            <button class="btn btn-secondary" id="btn-prov-test">测试连通性（chat）</button>
            <button class="btn btn-secondary" id="btn-prov-test-embedding" style="display:none;">⚡ 测试 Embedding</button>
            <span id="prov-status" class="hint"></span>
            <button class="btn btn-link" id="btn-prov-cancel" style="margin-left:auto;">取消</button>
        </div>
    </div>
</div>

<!-- 提供商列表 -->
<div<?php echo chat_settings_console_class('providers', 'card'); ?> data-console-section="providers">
    <div class="card-header">
        <div class="chat-admin-toolbar" style="justify-content:space-between;">
            <h3>聊天提供商列表</h3>
            <button class="btn btn-primary" id="btn-prov-add">+ 新增提供商</button>
        </div>
    </div>
    <div class="card-body" id="providers-list">
        <p style="color:#aaa;text-align:center;padding:40px 0;">加载中...</p>
    </div>
</div>

<script>
(function () {
    var settingsStatus = document.getElementById('settings-status');
    var provStatus = document.getElementById('prov-status');
    var formCard = document.getElementById('provider-form-card');
    var listEl = document.getElementById('providers-list');
    var presetRow = document.getElementById('preset-row');
    var detectPill = document.getElementById('detect-pill');
    var editingId = null;
    var cachedProviders = [];
    var cachedPresets = [];

    function bindClick(id, handler) {
        var el = document.getElementById(id);
        if (el) el.addEventListener('click', handler);
    }

    function bindChange(id, handler) {
        var el = document.getElementById(id);
        if (el) el.addEventListener('change', handler);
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

    // ===== 运行设置 =====
    function loadSettings() {
        Admin.fetchJson('/chat/api/admin/settings.php').then(function (json) {
            if (!json.success) throw new Error(json.message || '加载失败');
            var data = json.data || {};
            var settings = data.settings || {};
            var usage = data.usage || {};
            document.getElementById('stat-today-calls').textContent = usage.today_calls || 0;
            document.getElementById('stat-total-calls').textContent = usage.total_calls || 0;
            document.getElementById('stat-today-users').textContent = usage.today_users || 0;
            document.getElementById('chat-enabled').checked = settings['chat.enabled'] !== false;
            document.getElementById('chat-entry-visible').checked = settings['chat.entry_visible'] !== false;
            document.getElementById('chat-daily-limit').value = settings['chat.daily_user_limit'] || 50;
            document.getElementById('chat-context-limit').value = settings['chat.recent_context_limit'] || 20;
            document.getElementById('chat-summary-enabled').checked = settings['chat.summary_enabled'] !== false;
            document.getElementById('chat-summary-trigger').value = settings['chat.summary_trigger_messages'] || 30;
            document.getElementById('chat-summary-trigger-tokens').value = settings['chat.summary_trigger_tokens'] || 8000;
            document.getElementById('chat-summary-chunk-limit').value =
                Object.prototype.hasOwnProperty.call(settings, 'chat.summary_chunk_context_limit')
                    ? settings['chat.summary_chunk_context_limit']
                    : 3;
            document.getElementById('chat-memory-enabled').checked = settings['chat.memory_enabled'] !== false;
            document.getElementById('chat-memory-v2-enabled').checked = settings['chat.memory_v2_enabled'] === true;
            document.getElementById('chat-memory-v2-read-enabled').checked = settings['chat.memory_v2_read_enabled'] === true;
            document.getElementById('chat-memory-v2-write-enabled').checked = settings['chat.memory_v2_write_enabled'] === true;
            document.getElementById('chat-memory-v2-review-threshold').value = settings['chat.memory_v2_review_threshold'] || 0.5;
            document.getElementById('chat-memory-v2-auto-apply-threshold').value = settings['chat.memory_v2_auto_apply_threshold'] || 0.88;
            document.getElementById('chat-memory-v2-cleanup-max-rounds').value = settings['chat.memory_v2_cleanup_max_rounds'] || 3;
            document.getElementById('chat-memory-v2-cleanup-strong-threshold').value = settings['chat.memory_v2_cleanup_strong_threshold'] || 0.92;
            document.getElementById('chat-memory-v2-cleanup-medium-threshold').value = settings['chat.memory_v2_cleanup_medium_threshold'] || 0.82;
            document.getElementById('chat-memory-v2-cleanup-cluster-limit').value = settings['chat.memory_v2_cleanup_cluster_limit'] || 8;
            document.getElementById('chat-memory-limit').value = settings['chat.memory_limit'] || 20;
            document.getElementById('chat-memory-max-chars').value = settings['chat.memory_extractor_max_chars'] || 200000;
            document.getElementById('chat-embedding-topk').value = settings['chat.embedding_top_k'] || 8;
            document.getElementById('chat-tools-enabled').checked = settings['chat.tools_enabled'] !== false;
            document.getElementById('chat-tool-planner-enabled').checked = settings['chat.tool_planner_enabled'] !== false;
            document.getElementById('chat-tool-planner-max-calls').value = settings['chat.tool_planner_max_calls'] || 3;
            document.getElementById('chat-agent-enabled').checked = settings['chat.agent_enabled'] === true;
            document.getElementById('chat-agent-max-tool-calls').value = settings['chat.agent_max_tool_calls'] || 6;
            document.getElementById('chat-agent-total-timeout').value = settings['chat.agent_total_timeout_seconds'] || 90;
            document.getElementById('chat-agent-single-tool-timeout').value = settings['chat.agent_single_tool_timeout_seconds'] || 10;
            document.getElementById('chat-agent-duplicate-limit').value = settings['chat.agent_duplicate_call_limit'] || 1;
            document.getElementById('chat-agent-retry-count').value = settings['chat.agent_retry_count'] || 1;
            document.getElementById('chat-agent-tool-context-chars').value = settings['chat.agent_tool_context_chars'] || 2000;
            document.getElementById('chat-image-tool-enabled').checked = settings['chat.image_tool_enabled'] === true;
            document.getElementById('chat-image-tool-default-size').value = settings['chat.image_tool_default_size'] || '1024x1024';
            document.getElementById('chat-image-tool-default-quality').value = settings['chat.image_tool_default_quality'] || 'standard';
            document.getElementById('chat-image-tool-max-count').value = settings['chat.image_tool_max_count'] || 1;
            document.getElementById('chat-image-tool-timeout').value = settings['chat.image_tool_timeout_seconds'] || 120;
            document.getElementById('chat-http-tool-block-private-ips').checked = settings['chat.http_tool_block_private_ips'] !== false;
            document.getElementById('chat-http-tool-port-allowlist').value = settings['chat.http_tool_port_allowlist'] || '80,443';
            document.getElementById('chat-http-tool-timeout').value = settings['chat.http_tool_timeout_seconds'] || 10;
            document.getElementById('chat-http-tool-max-response-bytes').value = settings['chat.http_tool_max_response_bytes'] || 5242880;
            document.getElementById('chat-http-tool-allow-redirects').checked = settings['chat.http_tool_allow_redirects'] === true;
            document.getElementById('chat-http-tool-max-redirects').value = settings['chat.http_tool_max_redirects'] || 0;
            // 自动记忆 4 个设置：默认开 + 默认 6/5/0
            document.getElementById('chat-auto-memory-enabled').checked = settings['chat.auto_memory_enabled'] !== false;
            document.getElementById('chat-auto-memory-min').value = settings['chat.auto_memory_min_new_messages'] || 6;
            document.getElementById('chat-auto-memory-max-items').value = settings['chat.auto_memory_max_items_per_run'] || 5;
            document.getElementById('chat-auto-memory-quiet').value = settings['chat.auto_memory_quiet_seconds'] || 0;
            document.getElementById('chat-web-search-provider').value = settings['chat.web_search_provider'] || '';
            document.getElementById('chat-web-search-endpoint').value = settings['chat.web_search_endpoint'] || '';
            document.getElementById('chat-web-search-count').value = settings['chat.web_search_count'] || 5;
            document.getElementById('chat-web-search-timeout').value = settings['chat.web_search_timeout'] || 20;
            document.getElementById('chat-web-search-api-key').value = '';
            document.getElementById('chat-web-search-key-mask').textContent = settings['chat.web_search_api_key'] ? '当前密钥：' + settings['chat.web_search_api_key'] : '未配置搜索密钥';
            var adapterVal = settings['chat.web_search_adapter'];
            document.getElementById('chat-web-search-adapter').value = (adapterVal && adapterVal !== '{}') ? adapterVal : '{}';

            // 专用提供商：值在 loadProviders 拉到列表后再 select；先记下来
            window.__chatTitleProviderId = parseInt(settings['chat.title_provider_id'] || 0, 10);
            window.__chatMemoryProviderId = parseInt(settings['chat.memory_provider_id'] || 0, 10);
            window.__chatEmbeddingProviderId = parseInt(settings['chat.embedding_provider_id'] || 0, 10);
            window.__chatImageAnalyzeProviderId = parseInt(settings['chat.image_tool_analyze_provider_id'] || 0, 10);
            window.__chatImageGenerateProviderId = parseInt(settings['chat.image_tool_generate_provider_id'] || 0, 10);
            window.__chatImageEditProviderId = parseInt(settings['chat.image_tool_edit_provider_id'] || 0, 10);
            window.__chatImageEditProviderMode = settings['chat.image_tool_edit_provider_mode'] || 'generate';
            if (data.providers && data.providers.length) {
                cachedProviders = data.providers;
                renderTitleProviderOptions(cachedProviders);
                renderMemoryProviderOptions(cachedProviders);
                renderEmbeddingProviderOptions(cachedProviders);
                renderAdapterProviderOptions(cachedProviders);
                renderImageToolProviderOptions(cachedProviders);
            }
            applyTitleProviderValue();
            applyMemoryProviderValue();
            applyEmbeddingProviderValue();
            applyImageToolProviderValue();
        }).catch(function (err) {
            settingsStatus.textContent = err.message || '加载失败';
            Admin.showToast(settingsStatus.textContent, 'error');
        });
    }

    function saveSettings() {
        settingsStatus.textContent = '保存中...';
        Admin.fetchJson('/chat/api/admin/settings.php', {
            method: 'POST',
            body: {
                action: 'save',
                settings: {
                    'chat.enabled': document.getElementById('chat-enabled').checked,
                    'chat.entry_visible': document.getElementById('chat-entry-visible').checked,
                    'chat.daily_user_limit': document.getElementById('chat-daily-limit').value,
                    'chat.recent_context_limit': document.getElementById('chat-context-limit').value,
                    'chat.summary_enabled': document.getElementById('chat-summary-enabled').checked,
                    'chat.summary_trigger_messages': document.getElementById('chat-summary-trigger').value,
                    'chat.summary_trigger_tokens': document.getElementById('chat-summary-trigger-tokens').value,
                    'chat.summary_chunk_context_limit': document.getElementById('chat-summary-chunk-limit').value,
                    'chat.memory_enabled': document.getElementById('chat-memory-enabled').checked,
                    'chat.memory_v2_enabled': document.getElementById('chat-memory-v2-enabled').checked,
                    'chat.memory_v2_read_enabled': document.getElementById('chat-memory-v2-read-enabled').checked,
                    'chat.memory_v2_write_enabled': document.getElementById('chat-memory-v2-write-enabled').checked,
                    'chat.memory_v2_review_threshold': document.getElementById('chat-memory-v2-review-threshold').value,
                    'chat.memory_v2_auto_apply_threshold': document.getElementById('chat-memory-v2-auto-apply-threshold').value,
                    'chat.memory_v2_cleanup_max_rounds': document.getElementById('chat-memory-v2-cleanup-max-rounds').value,
                    'chat.memory_v2_cleanup_strong_threshold': document.getElementById('chat-memory-v2-cleanup-strong-threshold').value,
                    'chat.memory_v2_cleanup_medium_threshold': document.getElementById('chat-memory-v2-cleanup-medium-threshold').value,
                    'chat.memory_v2_cleanup_cluster_limit': document.getElementById('chat-memory-v2-cleanup-cluster-limit').value,
                    'chat.memory_limit': document.getElementById('chat-memory-limit').value,
                    'chat.title_provider_id': document.getElementById('chat-title-provider').value || 0,
                    'chat.memory_provider_id': document.getElementById('chat-memory-provider').value || 0,
                    'chat.memory_extractor_max_chars': document.getElementById('chat-memory-max-chars').value,
                    'chat.embedding_provider_id': document.getElementById('chat-embedding-provider').value || 0,
                    'chat.embedding_top_k': document.getElementById('chat-embedding-topk').value,
                    'chat.tools_enabled': document.getElementById('chat-tools-enabled').checked,
                    'chat.tools_max_rounds': document.getElementById('chat-tool-planner-max-calls').value,
                    'chat.tool_planner_enabled': document.getElementById('chat-tool-planner-enabled').checked,
                    'chat.tool_planner_max_calls': document.getElementById('chat-tool-planner-max-calls').value,
                    'chat.agent_enabled': document.getElementById('chat-agent-enabled').checked,
                    'chat.agent_max_tool_calls': document.getElementById('chat-agent-max-tool-calls').value,
                    'chat.agent_total_timeout_seconds': document.getElementById('chat-agent-total-timeout').value,
                    'chat.agent_single_tool_timeout_seconds': document.getElementById('chat-agent-single-tool-timeout').value,
                    'chat.agent_duplicate_call_limit': document.getElementById('chat-agent-duplicate-limit').value,
                    'chat.agent_retry_count': document.getElementById('chat-agent-retry-count').value,
                    'chat.agent_tool_context_chars': document.getElementById('chat-agent-tool-context-chars').value,
                    'chat.image_tool_enabled': document.getElementById('chat-image-tool-enabled').checked,
                    'chat.image_tool_analyze_provider_id': document.getElementById('chat-image-tool-analyze-provider').value || 0,
                    'chat.image_tool_generate_provider_id': document.getElementById('chat-image-tool-generate-provider').value || 0,
                    'chat.image_tool_edit_provider_mode': document.getElementById('chat-image-tool-reference-separate').checked ? 'provider' : 'generate',
                    'chat.image_tool_edit_provider_id': document.getElementById('chat-image-tool-edit-provider').value || 0,
                    'chat.image_tool_default_size': document.getElementById('chat-image-tool-default-size').value.trim(),
                    'chat.image_tool_default_quality': document.getElementById('chat-image-tool-default-quality').value,
                    'chat.image_tool_max_count': document.getElementById('chat-image-tool-max-count').value,
                    'chat.image_tool_timeout_seconds': document.getElementById('chat-image-tool-timeout').value,
                    'chat.http_tool_block_private_ips': document.getElementById('chat-http-tool-block-private-ips').checked,
                    'chat.http_tool_port_allowlist': document.getElementById('chat-http-tool-port-allowlist').value.trim(),
                    'chat.http_tool_timeout_seconds': document.getElementById('chat-http-tool-timeout').value,
                    'chat.http_tool_max_response_bytes': document.getElementById('chat-http-tool-max-response-bytes').value,
                    'chat.http_tool_allow_redirects': document.getElementById('chat-http-tool-allow-redirects').checked,
                    'chat.http_tool_max_redirects': document.getElementById('chat-http-tool-max-redirects').value,
                    'chat.auto_memory_enabled': document.getElementById('chat-auto-memory-enabled').checked,
                    'chat.auto_memory_min_new_messages': document.getElementById('chat-auto-memory-min').value,
                    'chat.auto_memory_max_items_per_run': document.getElementById('chat-auto-memory-max-items').value,
                    'chat.auto_memory_quiet_seconds': document.getElementById('chat-auto-memory-quiet').value,
                    'chat.web_search_provider': document.getElementById('chat-web-search-provider').value,
                    'chat.web_search_api_key': document.getElementById('chat-web-search-api-key').value.trim(),
                    'chat.web_search_endpoint': document.getElementById('chat-web-search-endpoint').value.trim(),
                    'chat.web_search_count': document.getElementById('chat-web-search-count').value,
                    'chat.web_search_timeout': document.getElementById('chat-web-search-timeout').value,
                    'chat.web_search_adapter': document.getElementById('chat-web-search-adapter').value.trim()
                }
            }
        }).then(function (json) {
            if (!json.success) throw new Error(json.message || '保存失败');
            settingsStatus.textContent = '已保存';
            Admin.showToast('运行设置已保存', 'success');
        }).catch(function (err) {
            settingsStatus.textContent = err.message || '保存失败';
            Admin.showToast(settingsStatus.textContent, 'error');
        });
    }

    // ===== 搜索适配器生成 / 测试 =====
    function generateSearchAdapter() {
        var sampleEl = document.getElementById('chat-web-search-sample');
        var source = sampleEl.value.trim();
        if (!source) {
            Admin.showToast('请先粘贴搜索 API 的示例、文档或 curl 命令', 'error');
            return;
        }
        var providerId = parseInt(document.getElementById('chat-web-search-adapter-provider').value, 10) || 0;
        var statusEl = document.getElementById('chat-web-search-adapter-status');
        var resultEl = document.getElementById('chat-web-search-adapter-result');
        var btn = document.getElementById('btn-generate-search-adapter');
        statusEl.textContent = '正在生成适配器，请稍候...';
        resultEl.style.display = 'none';
        btn.disabled = true;
        Admin.fetchJson('/chat/api/admin/settings.php', {
            method: 'POST',
            body: {
                action: 'generate_search_adapter',
                source: source,
                provider_id: providerId
            }
        }).then(function (json) {
            btn.disabled = false;
            if (!json.success) {
                statusEl.textContent = json.message || '生成失败';
                Admin.showToast(statusEl.textContent, 'error');
                return;
            }
            var adapterJson = (json.data && json.data.adapter_json) || '{}';
            document.getElementById('chat-web-search-adapter').value = adapterJson;
            document.getElementById('chat-web-search-provider').value = 'custom';
            statusEl.textContent = '适配器已生成，已自动切换为「自定义搜索 API」';
            resultEl.textContent = adapterJson;
            resultEl.style.display = '';
            Admin.showToast('适配器生成成功', 'success');
        }).catch(function (err) {
            btn.disabled = false;
            statusEl.textContent = err.message || '生成失败';
            Admin.showToast(statusEl.textContent, 'error');
        });
    }

    function testSearchAdapter() {
        var adapterJson = document.getElementById('chat-web-search-adapter').value.trim();
        if (!adapterJson || adapterJson === '{}') {
            Admin.showToast('适配器内容为空，请先生成或填写适配器 JSON', 'error');
            return;
        }
        var apiKey = document.getElementById('chat-web-search-api-key').value.trim();
        var query = document.getElementById('chat-web-search-test-query').value.trim() || 'OpenAI news';
        var count = parseInt(document.getElementById('chat-web-search-count').value, 10) || 3;
        var timeout = parseInt(document.getElementById('chat-web-search-timeout').value, 10) || 20;
        var endpoint = document.getElementById('chat-web-search-endpoint').value.trim();
        var statusEl = document.getElementById('chat-web-search-adapter-status');
        var resultEl = document.getElementById('chat-web-search-adapter-result');
        var btn = document.getElementById('btn-test-search-adapter');
        statusEl.textContent = '正在测试搜索适配器...';
        resultEl.style.display = 'none';
        btn.disabled = true;
        Admin.fetchJson('/chat/api/admin/settings.php', {
            method: 'POST',
            body: {
                action: 'test_search_adapter',
                adapter: adapterJson,
                api_key: apiKey,
                endpoint: endpoint,
                query: query,
                count: count,
                timeout: timeout
            }
        }).then(function (json) {
            btn.disabled = false;
            if (!json.success) {
                statusEl.textContent = json.message || '测试失败';
                Admin.showToast(statusEl.textContent, 'error');
                return;
            }
            var result = (json.data && json.data.result) || {};
            if (result.status === 'completed') {
                var items = (result.data && result.data.items) || [];
                var lines = ['测试成功 ✅'];
                lines.push('关键词：' + ((result.data && result.data.query) || ''));
                lines.push('提供商：' + ((result.data && result.data.provider) || ''));
                lines.push('结果数：' + items.length);
                lines.push('');
                items.slice(0, 3).forEach(function (item, idx) {
                    lines.push('[' + (idx + 1) + '] ' + (item.title || '无标题'));
                    lines.push(item.url || '');
                    lines.push(item.snippet || '');
                    lines.push('');
                });
                resultEl.textContent = lines.join('\n');
                statusEl.textContent = '测试成功，返回 ' + items.length + ' 条结果';
                Admin.showToast('测试成功', 'success');
            } else {
                var err = result.error || result.message || '未知错误';
                var code = result.error_code || '';
                resultEl.textContent = '测试失败 ❌\n错误码：' + code + '\n' + err;
                statusEl.textContent = '测试失败：' + err;
                Admin.showToast(statusEl.textContent, 'error');
            }
            resultEl.style.display = '';
        }).catch(function (err) {
            btn.disabled = false;
            statusEl.textContent = err.message || '测试失败';
            Admin.showToast(statusEl.textContent, 'error');
        });
    }

    // ===== 预设 =====
    function loadPresets() {
        Admin.fetchJson('/chat/api/admin/providers.php?action=presets').then(function (json) {
            if (!json.success) return;
            cachedPresets = (json.data && json.data.presets) || [];
            renderPresetRow();
        });
    }

    function renderPresetRow() {
        if (!cachedPresets.length) {
            presetRow.innerHTML = '<span class="hint">无可用预设</span>';
            return;
        }
        presetRow.innerHTML = '';
        cachedPresets.forEach(function (p) {
            var chip = document.createElement('span');
            chip.className = 'preset-chip';
            chip.dataset.key = p.key;
            chip.title = p.description || '';
            chip.innerHTML = (p.icon ? Admin.escapeHtml(p.icon) + ' ' : '') + Admin.escapeHtml(p.label);
            chip.addEventListener('click', function () { applyPreset(p); });
            presetRow.appendChild(chip);
        });
    }

    function applyPreset(p) {
        if (!p) return;
        document.getElementById('prov-name').value = p.label || '';
        document.getElementById('prov-type').value = p.provider_type || 'openai_compatible';
        document.getElementById('prov-url').value = p.base_url || '';
        document.getElementById('prov-model').value = p.model || '';
        document.getElementById('prov-icon').value = p.icon || '';
        document.getElementById('prov-description').value = p.description || '';
        document.getElementById('prov-reasoning-effort').value = p.reasoning_effort || '';
        document.getElementById('prov-extra-params').value = asJsonText(p.extra_params || {});
        document.getElementById('prov-extra-headers').value = asJsonText(p.extra_headers || {});
        applyCapabilitiesToForm(p.capabilities || {});
        provStatus.textContent = '已套用预设：' + (p.label || p.key);
    }

    // ===== 自动识别 =====
    function detectByModelName() {
        var modelId = document.getElementById('prov-model').value.trim();
        if (!modelId) {
            Admin.showToast('请先填写模型名', 'error');
            return;
        }
        provStatus.textContent = '识别中...';
        Admin.fetchJson('/chat/api/admin/providers.php?action=detect&model=' + encodeURIComponent(modelId))
            .then(function (json) {
                if (!json.success) throw new Error(json.message || '识别失败');
                var data = json.data || {};
                if (data.matched) {
                    var preset = data.preset || {};
                    detectPill.style.display = '';
                    detectPill.className = 'detect-pill';
                    detectPill.textContent = '✓ 识别为：' + (preset.label || data.matched_preset);
                    applyCapabilitiesToForm(data.capabilities || {});
                    if (preset.icon && !document.getElementById('prov-icon').value) document.getElementById('prov-icon').value = preset.icon;
                    if (preset.description && !document.getElementById('prov-description').value) document.getElementById('prov-description').value = preset.description;
                    if (preset.reasoning_effort && !document.getElementById('prov-reasoning-effort').value) {
                        document.getElementById('prov-reasoning-effort').value = preset.reasoning_effort;
                    }
                    provStatus.textContent = '已自动识别能力，请检查后保存';
                    Admin.showToast(detectPill.textContent, 'success');
                } else {
                    detectPill.style.display = '';
                    detectPill.className = 'detect-pill';
                    detectPill.style.background = '#fff3e0';
                    detectPill.style.borderColor = '#ffd5a3';
                    detectPill.style.color = '#a26b1c';
                    detectPill.textContent = '? 未识别，请手动设置';
                    provStatus.textContent = '未匹配到已知模型，请手动勾选能力';
                }
            })
            .catch(function (err) {
                provStatus.textContent = err.message || '识别失败';
                Admin.showToast(provStatus.textContent, 'error');
            });
    }

    // ===== 能力 ←→ 表单 同步 =====
    function applyCapabilitiesToForm(caps) {
        caps = caps || {};
        var input = caps.input || {};
        var output = caps.output || {};
        var feat = caps.features || {};
        var lim = caps.limits || {};

        document.getElementById('cap-in-image').checked = !!input.image;
        document.getElementById('cap-in-file').checked = !!input.file_text;
        document.getElementById('cap-out-image').checked = !!output.image;
        document.getElementById('cap-image-api').value = output.image_api || 'chat_completions';
        toggleImageApiRow();
        toggleImageInputExtraRow();

        document.getElementById('cap-reasoning').checked = !!feat.reasoning;
        document.getElementById('cap-reasoning-status-only').checked = !!feat.reasoning_status_only;
        document.getElementById('cap-embedding').checked = !!feat.embedding;
        document.getElementById('cap-embedding-model').value = (caps.embedding && caps.embedding.model) || '';
        document.getElementById('cap-embedding-dim').value = (caps.embedding && parseInt(caps.embedding.dim, 10)) || 0;
        toggleEmbeddingExtraRow();

        document.getElementById('prov-context-window').value = lim.context_window || 0;
        document.getElementById('prov-max-output').value = lim.max_output_tokens || 0;
        document.getElementById('cap-max-img-input').value = lim.max_image_input || 0;
        document.getElementById('cap-max-img-size').value = lim.max_image_size_mb || 0;
    }

    function toggleEmbeddingExtraRow() {
        var on = document.getElementById('cap-embedding').checked;
        var row = document.getElementById('embedding-extra-row');
        if (row) row.style.display = on ? '' : 'none';
        var btn = document.getElementById('btn-prov-test-embedding');
        if (btn) btn.style.display = on ? '' : 'none';
    }

    function toggleImageApiRow() {
        var on = document.getElementById('cap-out-image').checked;
        var row = document.getElementById('image-api-row');
        if (row) row.style.display = on ? '' : 'none';
    }

    function toggleImageInputExtraRow() {
        var on = document.getElementById('cap-in-image').checked;
        var row = document.getElementById('image-input-extra-row');
        if (row) row.style.display = on ? '' : 'none';
    }

    function collectCapabilitiesFromForm() {
        var embeddingOn = document.getElementById('cap-embedding').checked;
        var caps = {
            input: {
                text: true,
                image: document.getElementById('cap-in-image').checked,
                file_text: document.getElementById('cap-in-file').checked,
                audio: false
            },
            output: {
                text: true,
                image: document.getElementById('cap-out-image').checked,
                image_api: document.getElementById('cap-image-api').value || 'chat_completions',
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

    // ===== 表单显隐 =====
    function showProviderForm(data) {
        data = data || {};
        editingId = data.id || null;
        detectPill.style.display = 'none';
        document.getElementById('provider-form-title').textContent = editingId ? '编辑聊天提供商' : '新增聊天提供商';
        document.getElementById('prov-id').value = editingId || '';
        document.getElementById('prov-type').value = data.provider_type || 'openai_compatible';

        if (editingId) {
            document.getElementById('prov-name').value = data.name || '';
            document.getElementById('prov-url').value = data.base_url || '';
            document.getElementById('prov-model').value = data.model || '';
            document.getElementById('prov-icon').value = data.icon || '';
            document.getElementById('prov-description').value = data.description || '';
            document.getElementById('prov-reasoning-effort').value = data.reasoning_effort || '';
            document.getElementById('prov-extra-params').value = asJsonText(data.extra_params);
            document.getElementById('prov-extra-headers').value = asJsonText(data.extra_headers);
            document.getElementById('prov-active').checked = String(data.is_active) !== '0';
            document.getElementById('prov-visible').checked = String(data.is_visible) !== '0';
            document.getElementById('prov-default').checked = String(data.is_default) === '1';
            document.getElementById('prov-key').value = '';
            document.getElementById('prov-key-mask').textContent = data.api_key_masked ? '当前密钥：' + data.api_key_masked : '尚未配置密钥';
            applyCapabilitiesToForm(data.capabilities || {});
        } else {
            document.getElementById('prov-name').value = '';
            document.getElementById('prov-url').value = '';
            document.getElementById('prov-model').value = '';
            document.getElementById('prov-icon').value = '';
            document.getElementById('prov-description').value = '';
            document.getElementById('prov-reasoning-effort').value = '';
            document.getElementById('prov-extra-params').value = '{}';
            document.getElementById('prov-extra-headers').value = '{}';
            document.getElementById('prov-active').checked = true;
            document.getElementById('prov-visible').checked = true;
            document.getElementById('prov-default').checked = false;
            document.getElementById('prov-key').value = '';
            document.getElementById('prov-key-mask').textContent = '';
            applyCapabilitiesToForm({});
        }
        provStatus.textContent = '';
        formCard.style.display = '';
        formCard.scrollIntoView({ behavior: 'smooth' });
    }

    function hideProviderForm() {
        formCard.style.display = 'none';
        editingId = null;
    }

    function collectProviderForm() {
        var key = document.getElementById('prov-key').value.trim();
        var payload = {
            name: document.getElementById('prov-name').value.trim(),
            provider_type: document.getElementById('prov-type').value,
            base_url: document.getElementById('prov-url').value.trim(),
            model: document.getElementById('prov-model').value.trim(),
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
            is_default: document.getElementById('prov-default').checked ? 1 : 0
        };
        if (key) payload.api_key = key;
        if (editingId) payload.id = editingId;
        return payload;
    }

    function saveProvider() {
        var payload = collectProviderForm();
        var method = editingId ? 'PUT' : 'POST';
        provStatus.textContent = '保存中...';
        Admin.fetchJson('/chat/api/admin/providers.php', { method: method, body: payload })
            .then(function (json) {
                if (!json.success) throw new Error(json.message || '保存失败');
                provStatus.textContent = json.message || '已保存';
                Admin.showToast(provStatus.textContent, 'success');
                hideProviderForm();
                cachedProviders = (json.data && json.data.providers) || cachedProviders;
                renderProviderList(cachedProviders);
                renderTitleProviderOptions(cachedProviders);
                renderMemoryProviderOptions(cachedProviders);
                renderEmbeddingProviderOptions(cachedProviders);
                renderImageToolProviderOptions(cachedProviders);
                applyTitleProviderValue();
                applyMemoryProviderValue();
                applyEmbeddingProviderValue();
                applyImageToolProviderValue();
            })
            .catch(function (err) {
                provStatus.textContent = err.message || '保存失败';
                Admin.showToast(provStatus.textContent, 'error');
            });
    }

    function testProvider(idOverride) {
        provStatus.textContent = '测试中...';
        var payload;
        if (idOverride && idOverride !== editingId) {
            payload = { id: idOverride };
        } else {
            payload = collectProviderForm();
            if (editingId) payload.id = editingId;
        }
        Admin.fetchJson('/chat/api/admin/providers.php?action=test', { method: 'POST', body: { provider: payload } })
            .then(function (json) {
                if (!json.success) {
                    provStatus.textContent = json.message || '测试失败';
                    Admin.showToast(provStatus.textContent, 'error');
                    return;
                }
                var result = (json.data && json.data.result) || {};
                provStatus.textContent = result.message || (result.connectivity ? '连接成功' : '连接失败');
                Admin.showToast(provStatus.textContent, result.connectivity ? 'success' : 'error');
            })
            .catch(function (err) {
                provStatus.textContent = err.message || '测试失败';
                Admin.showToast(provStatus.textContent, 'error');
            });
    }

    function testEmbeddingProvider() {
        provStatus.textContent = '正在测试 Embedding 端点...';
        var payload = collectProviderForm();
        if (editingId) payload.id = editingId;
        Admin.fetchJson('/chat/api/admin/providers.php?action=test_embedding', { method: 'POST', body: { provider: payload } })
            .then(function (json) {
                if (!json.success) {
                    provStatus.textContent = json.message || '测试失败';
                    Admin.showToast(provStatus.textContent, 'error');
                    return;
                }
                var result = (json.data && json.data.result) || {};
                if (result.status === 'success') {
                    var msg = '✅ Embedding OK｜端点 ' + (result.endpoint || '') + '｜模型 ' + (result.model || '') + '｜维度 ' + (result.dim || 0);
                    provStatus.textContent = msg;
                    Admin.showToast('Embedding 测试成功，向量维度 ' + (result.dim || 0), 'success');
                    // 自动回填维度
                    if (result.dim) {
                        document.getElementById('cap-embedding-dim').value = result.dim;
                    }
                } else {
                    provStatus.textContent = '❌ ' + (result.message || '失败');
                    Admin.showToast(result.message || 'Embedding 测试失败', 'error');
                }
            })
            .catch(function (err) {
                provStatus.textContent = err.message || '测试失败';
                Admin.showToast(provStatus.textContent, 'error');
            });
    }

    function setDefault(id) {
        Admin.confirmDialog('设为默认提供商？').then(function (ok) {
            if (!ok) return;
            Admin.fetchJson('/chat/api/admin/providers.php', { method: 'POST', body: { action: 'set-default', id: id } })
                .then(function (json) {
                    if (!json.success) throw new Error(json.message || '操作失败');
                    Admin.showToast('已设为默认', 'success');
                    cachedProviders = (json.data && json.data.providers) || cachedProviders;
                    renderProviderList(cachedProviders);
                    renderTitleProviderOptions(cachedProviders);
                    renderMemoryProviderOptions(cachedProviders);
                    renderEmbeddingProviderOptions(cachedProviders);
                    renderImageToolProviderOptions(cachedProviders);
                    applyTitleProviderValue();
                    applyMemoryProviderValue();
                    applyEmbeddingProviderValue();
                    applyImageToolProviderValue();
                })
                .catch(function (err) { Admin.showToast(err.message || '操作失败', 'error'); });
        });
    }

    function deleteProvider(id) {
        Admin.confirmDialog('确定删除此提供商吗？此操作不可恢复。').then(function (ok) {
            if (!ok) return;
            Admin.fetchJson('/chat/api/admin/providers.php?id=' + id, { method: 'DELETE' })
                .then(function (json) {
                    if (!json.success) throw new Error(json.message || '删除失败');
                    Admin.showToast('已删除', 'success');
                    cachedProviders = (json.data && json.data.providers) || cachedProviders;
                    renderProviderList(cachedProviders);
                    renderTitleProviderOptions(cachedProviders);
                    renderMemoryProviderOptions(cachedProviders);
                    renderEmbeddingProviderOptions(cachedProviders);
                    renderImageToolProviderOptions(cachedProviders);
                    applyTitleProviderValue();
                    applyMemoryProviderValue();
                    applyEmbeddingProviderValue();
                    applyImageToolProviderValue();
                })
                .catch(function (err) { Admin.showToast(err.message || '删除失败', 'error'); });
        });
    }

    function renderBasicProviderOptions(selectId, providers, emptyLabel) {
        var select = document.getElementById(selectId);
        if (!select) return;
        var current = select.value;
        var options = ['<option value="0">' + Admin.escapeHtml(emptyLabel) + '</option>'];
        (providers || []).forEach(function (p) {
            if (parseInt(p.is_active, 10) !== 1) return;
            var label = (p.name || p.model || ('#' + p.id));
            var modelHint = p.model ? ' · ' + p.model : '';
            options.push('<option value="' + p.id + '">' + Admin.escapeHtml(label + modelHint) + '</option>');
        });
        select.innerHTML = options.join('');
        var reuseOption = select.querySelector('option[value="generate"]');
        if (reuseOption) reuseOption.remove();
        if (current) select.value = current;
    }

    function renderTitleProviderOptions(providers) {
        renderBasicProviderOptions('chat-title-provider', providers, '跟当前聊天模型一致');
    }

    function renderMemoryProviderOptions(providers) {
        renderBasicProviderOptions('chat-memory-provider', providers, '跟主默认提供商一致');
    }

    // embedding 提供商下拉：仅列出 capabilities.features.embedding=true 的 provider
    function renderEmbeddingProviderOptions(providers) {
        var select = document.getElementById('chat-embedding-provider');
        if (!select) return;
        var current = select.value;
        var options = ['<option value="0">未启用（注入按权重 + 时间排序）</option>'];
        (providers || []).forEach(function (p) {
            if (parseInt(p.is_active, 10) !== 1) return;
            var caps = p.capabilities || {};
            if (!caps.features || !caps.features.embedding) return;
            var label = (p.name || p.model || ('#' + p.id));
            var emb = (caps.embedding && caps.embedding.model) ? caps.embedding.model : (p.model || '');
            var hint = emb ? ' · ' + emb : '';
            options.push('<option value="' + p.id + '">' + Admin.escapeHtml(label + hint) + '</option>');
        });
        select.innerHTML = options.join('');
        if (current) select.value = current;
    }

    function applySavedProviderValue(selectId, savedValue) {
        var select = document.getElementById(selectId);
        if (!select) return;
        if (savedValue === undefined || savedValue === null) return;
        var match = false;
        for (var i = 0; i < select.options.length; i++) {
            if (parseInt(select.options[i].value, 10) === savedValue) { match = true; break; }
        }
        select.value = match ? String(savedValue) : '0';
    }

    function applyTitleProviderValue() {
        applySavedProviderValue('chat-title-provider', window.__chatTitleProviderId);
    }

    function applyMemoryProviderValue() {
        applySavedProviderValue('chat-memory-provider', window.__chatMemoryProviderId);
    }

    function applyEmbeddingProviderValue() {
        var select = document.getElementById('chat-embedding-provider');
        if (!select) return;
        var saved = window.__chatEmbeddingProviderId;
        if (saved === undefined || saved === null) return;
        var match = false;
        for (var i = 0; i < select.options.length; i++) {
            if (parseInt(select.options[i].value, 10) === saved) { match = true; break; }
        }
        select.value = match ? String(saved) : '0';
    }

    function renderImageToolProviderOptions(providers) {
        renderBasicProviderOptions('chat-image-tool-analyze-provider', providers, '未配置');
        renderBasicProviderOptions('chat-image-tool-generate-provider', providers, '未配置');
        var select = document.getElementById('chat-image-tool-edit-provider');
        if (!select) return;
        var current = select.value;
        var options = [
            '<option value="0">未配置</option>',
            '<option value="generate">使用文生图模型（参考图模式）</option>'
        ];
        (providers || []).forEach(function (p) {
            if (parseInt(p.is_active, 10) !== 1) return;
            var label = (p.name || p.model || ('#' + p.id));
            var modelHint = p.model ? ' · ' + p.model : '';
            options.push('<option value="' + p.id + '">' + Admin.escapeHtml(label + modelHint) + '</option>');
        });
        select.innerHTML = options.join('');
        if (current) select.value = current;
    }

    function applyImageToolProviderValue() {
        applySavedProviderValue('chat-image-tool-analyze-provider', window.__chatImageAnalyzeProviderId);
        applySavedProviderValue('chat-image-tool-generate-provider', window.__chatImageGenerateProviderId);
        var editSelect = document.getElementById('chat-image-tool-edit-provider');
        var separateToggle = document.getElementById('chat-image-tool-reference-separate');
        if (!editSelect) return;
        if (separateToggle) {
            separateToggle.checked = window.__chatImageEditProviderMode !== 'generate';
        }
        if (window.__chatImageEditProviderMode === 'generate') {
            editSelect.value = String(window.__chatImageEditProviderId || 0);
            updateImageReferenceProviderState();
            return;
        }
        applySavedProviderValue('chat-image-tool-edit-provider', window.__chatImageEditProviderId);
        updateImageReferenceProviderState();
    }

    function updateImageReferenceProviderState() {
        var separateToggle = document.getElementById('chat-image-tool-reference-separate');
        var editSelect = document.getElementById('chat-image-tool-edit-provider');
        if (!separateToggle || !editSelect) return;
        editSelect.disabled = !separateToggle.checked;
    }

    function renderAdapterProviderOptions(providers) {
        var select = document.getElementById('chat-web-search-adapter-provider');
        if (!select) return;
        var current = select.value;
        var options = ['<option value="0">自动选择</option>'];
        (providers || []).forEach(function (p) {
            if (parseInt(p.is_active, 10) !== 1) return;
            var label = (p.name || p.model || ('#' + p.id));
            var modelHint = p.model ? ' · ' + p.model : '';
            options.push('<option value="' + p.id + '">' + Admin.escapeHtml(label + modelHint) + '</option>');
        });
        select.innerHTML = options.join('');
        if (current) select.value = current;
    }

    // ===== 列表 =====
    function loadProviders() {
        if (!listEl) return Promise.resolve();
        Admin.fetchJson('/chat/api/admin/providers.php')
            .then(function (json) {
                if (!json.success) throw new Error(json.message || '加载失败');
                cachedProviders = (json.data && json.data.providers) || [];
                renderProviderList(cachedProviders);
                renderTitleProviderOptions(cachedProviders);
                renderMemoryProviderOptions(cachedProviders);
                renderEmbeddingProviderOptions(cachedProviders);
                renderAdapterProviderOptions(cachedProviders);
                renderImageToolProviderOptions(cachedProviders);
                applyTitleProviderValue();
                applyMemoryProviderValue();
                applyEmbeddingProviderValue();
                applyImageToolProviderValue();
            })
            .catch(function (err) {
                listEl.innerHTML = '<p style="color:#ff4d4f;">' + Admin.escapeHtml(err.message || '加载失败') + '</p>';
            });
    }

    function capabilityBadges(caps) {
        caps = caps || {};
        var badges = [];
        if (caps.input && caps.input.image) badges.push('<span class="cap-badge" title="视觉输入">👁</span>');
        if (caps.input && caps.input.file_text) badges.push('<span class="cap-badge" title="文件解析">📎</span>');
        if (caps.output && caps.output.image) {
            var imageApiMap = { chat_completions: 'Chat Completions', images_generations: 'Images Generations', images_edits: 'Images Edits', responses: 'Responses' };
            var imageApi = imageApiMap[caps.output.image_api] || 'Chat Completions';
            badges.push('<span class="cap-badge" title="图像生成：' + imageApi + '">🎨</span>');
        }
        if (caps.features && caps.features.reasoning) badges.push('<span class="cap-badge" title="推理思考">🧠</span>');
        if (caps.features && caps.features.reasoning_status_only) badges.push('<span class="cap-badge" title="仅显示思考状态">🧠✓</span>');
        if (caps.features && caps.features.embedding) badges.push('<span class="cap-badge" title="Embedding 向量化">⚡</span>');
        return badges.join('');
    }

    function formatContextWindow(n) {
        if (!n || n <= 0) return '—';
        if (n >= 1000000) return (n / 1000000).toFixed(1).replace(/\.0$/, '') + 'M';
        if (n >= 1000) return Math.round(n / 1000) + 'K';
        return String(n);
    }

    function renderProviderList(list) {
        if (!list.length) {
            listEl.innerHTML = '<p style="color:#aaa;text-align:center;padding:40px 0;">暂无提供商，请点击右上角新增。</p>';
            return;
        }
        var html = '<table class="data-table"><thead><tr>'
            + '<th style="width:60px;">顺序</th><th>名称</th><th>模型</th><th>能力</th><th>上下文</th><th>状态</th><th>操作</th>'
            + '</tr></thead><tbody>';
        list.forEach(function (p, idx) {
            var stateBadges = [];
            if (p.is_default == 1) stateBadges.push('<span class="badge badge-published">默认</span>');
            if (p.is_active == 1) stateBadges.push('<span class="badge badge-source-manual">启用</span>');
            else stateBadges.push('<span class="badge badge-archived">停用</span>');
            if (p.is_visible == 1) stateBadges.push('<span class="badge badge-source-manual">可见</span>');
            else stateBadges.push('<span class="badge badge-archived">隐藏</span>');

            // 上下移按钮：第一行禁用↑，最后一行禁用↓
            var isFirst = (idx === 0);
            var isLast = (idx === list.length - 1);
            var upBtn = '<button class="btn-link" data-action="move-up" data-id="' + p.id + '" title="上移"' + (isFirst ? ' disabled style="opacity:0.3;cursor:not-allowed;"' : '') + '>↑</button>';
            var downBtn = '<button class="btn-link" data-action="move-down" data-id="' + p.id + '" title="下移"' + (isLast ? ' disabled style="opacity:0.3;cursor:not-allowed;"' : '') + '>↓</button>';

            html += '<tr>'
                + '<td style="white-space:nowrap;">' + upBtn + downBtn + '</td>'
                + '<td><strong>' + (p.icon ? Admin.escapeHtml(p.icon) + ' ' : '') + Admin.escapeHtml(p.name) + '</strong>'
                + (p.description ? '<div class="hint" style="margin-top:2px;">' + Admin.escapeHtml(p.description) + '</div>' : '')
                + '</td>'
                + '<td><code style="font-size:12px;">' + Admin.escapeHtml(p.model) + '</code></td>'
                + '<td>' + capabilityBadges(p.capabilities) + '</td>'
                + '<td>' + formatContextWindow(p.context_window || (p.capabilities && p.capabilities.limits && p.capabilities.limits.context_window)) + '</td>'
                + '<td>' + stateBadges.join(' ') + '</td>'
                + '<td style="white-space:nowrap;">'
                + '<button class="btn-link" data-action="edit" data-id="' + p.id + '">编辑</button>'
                + '<button class="btn-link" data-action="test" data-id="' + p.id + '">测试</button>';
            if (p.is_default != 1) {
                html += '<button class="btn-link" data-action="set-default" data-id="' + p.id + '">设默认</button>';
            }
            html += '<button class="btn-link danger" data-action="delete" data-id="' + p.id + '">删除</button>'
                + '</td></tr>';
        });
        html += '</tbody></table>';
        html += '<p class="hint" style="margin-top:8px;color:#888;">提示：调整顺序后，前台模型下拉菜单会按当前顺序显示。</p>';
        listEl.innerHTML = html;
    }

    function moveProvider(id, direction) {
        Admin.fetchJson('/chat/api/admin/providers.php?action=reorder', {
            method: 'POST',
            body: { id: id, direction: direction }
        }).then(function (json) {
            if (!json.success) throw new Error(json.message || '调整顺序失败');
            cachedProviders = (json.data && json.data.providers) || cachedProviders;
            renderProviderList(cachedProviders);
            renderTitleProviderOptions(cachedProviders);
            renderMemoryProviderOptions(cachedProviders);
            renderEmbeddingProviderOptions(cachedProviders);
            renderImageToolProviderOptions(cachedProviders);
            applyImageToolProviderValue();
        }).catch(function (err) {
            Admin.showToast(err.message || '调整顺序失败', 'error');
        });
    }

    // ===== 事件绑定 =====
    if (listEl) {
        listEl.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-action]');
            if (!btn) return;
            var action = btn.getAttribute('data-action');
            var id = parseInt(btn.getAttribute('data-id'), 10);
            if (action === 'edit') {
                var found = cachedProviders.find(function (p) { return parseInt(p.id, 10) === id; });
                if (found) showProviderForm(found);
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
            }
        });
    }

    bindClick('btn-save-settings', saveSettings);
    bindClick('btn-generate-search-adapter', generateSearchAdapter);
    bindClick('btn-test-search-adapter', testSearchAdapter);
    bindClick('btn-prov-add', function () { showProviderForm(null); });
    bindClick('btn-prov-cancel', hideProviderForm);
    bindClick('btn-prov-save', saveProvider);
    bindClick('btn-prov-test', function () { testProvider(null); });
    bindClick('btn-prov-test-embedding', testEmbeddingProvider);
    bindClick('btn-prov-detect', detectByModelName);
    bindChange('cap-embedding', toggleEmbeddingExtraRow);
    bindChange('cap-out-image', toggleImageApiRow);
    bindChange('cap-in-image', toggleImageInputExtraRow);
    bindChange('chat-image-tool-reference-separate', updateImageReferenceProviderState);

    loadSettings();
    loadProviders();
    loadPresets();
})();
</script>

<?php page_footer(); ?>
