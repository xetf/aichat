<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/_tabs.php';

if (!ADMIN_IS_SUPER) {
    http_response_code(403);
    echo 'Forbidden';
    exit;
}

page_header('记忆管理', 'chat_memory');
?>

<div class="page-header">
    <h1>记忆管理</h1>
    <div>
        <button class="btn btn-secondary" id="btn-refresh-memory">刷新</button>
    </div>
</div>

<?php chat_admin_tabs('memory'); ?>

<style>
.mem-note { color:#5f6573; font-size:13px; line-height:1.7; background:#f8fbff; border:1px solid #e3eefc; border-radius:8px; padding:10px 12px; }
.mem-layout { display:grid; grid-template-columns:minmax(260px,0.75fr) minmax(0,1.5fr); gap:16px; align-items:start; }
.mem-toolbar { display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; }
.mem-inline { display:flex; align-items:center; gap:8px; flex-wrap:wrap; }
.mem-status { color:#6b7280; font-size:13px; }
.mem-metrics { display:grid; grid-template-columns:repeat(6,minmax(0,1fr)); gap:10px; }
.mem-metric { border:1px solid #eef0f4; border-radius:8px; padding:10px 12px; background:#fafafa; min-width:0; }
.mem-metric span { display:block; color:#8a8f9c; font-size:12px; margin-bottom:4px; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
.mem-metric strong { display:block; color:#1f2937; font-size:20px; word-break:break-all; }
.mem-user-list { display:flex; flex-direction:column; gap:8px; max-height:520px; overflow:auto; }
.mem-user { display:block; width:100%; text-align:left; border:1px solid #edf0f5; border-radius:8px; background:#fff; padding:10px 12px; cursor:pointer; color:#374151; }
.mem-user:hover { border-color:#c9b8f2; background:#faf7ff; }
.mem-user.active { border-color:#5b21b6; background:#f5f0ff; color:#4c1d95; }
.mem-user-title { display:flex; justify-content:space-between; gap:8px; font-weight:600; font-size:13px; }
.mem-user-meta { margin-top:5px; color:#8a8f9c; font-size:12px; line-height:1.45; }
.mem-tabs { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px; }
.mem-tab { border:1px solid #e5e7eb; background:#fff; color:#374151; border-radius:8px; padding:7px 12px; cursor:pointer; }
.mem-tab.active { border-color:#5b21b6; color:#4c1d95; background:#f5f0ff; }
.mem-tabbar { display:flex; align-items:flex-start; justify-content:space-between; gap:10px; flex-wrap:wrap; margin-bottom:12px; }
.mem-tabs { margin-bottom:0; }
.mem-entry-pair { display:inline-flex; align-items:center; gap:6px; }
.mem-entry-cleanup { white-space:nowrap; }
.mem-bulk-toolbar { display:flex; align-items:center; justify-content:space-between; gap:10px; flex-wrap:wrap; margin-bottom:10px; padding:9px 10px; border:1px solid #edf0f5; border-radius:8px; background:#fbfcff; }
.mem-bulk-toolbar[hidden] { display:none; }
.mem-checkline { display:inline-flex; align-items:center; gap:6px; color:#4b5563; font-size:13px; cursor:pointer; user-select:none; }
.mem-list { display:flex; flex-direction:column; gap:10px; }
.mem-item { border:1px solid #edf0f5; border-radius:8px; background:#fff; overflow:hidden; }
.mem-item-head { display:flex; align-items:center; justify-content:space-between; gap:10px; padding:10px 12px; background:#fafafa; border-bottom:1px solid #edf0f5; }
.mem-item-meta { display:flex; align-items:center; gap:6px; flex-wrap:wrap; min-width:0; }
.mem-item-check { display:inline-flex; align-items:center; justify-content:center; width:22px; height:22px; margin-right:2px; cursor:pointer; }
.mem-content { padding:12px; color:#2f3542; line-height:1.65; white-space:pre-wrap; word-break:break-word; }
.mem-suggestion-source { margin:0 12px 12px; border:1px solid #edf0f5; border-radius:8px; background:#fbfcff; overflow:hidden; }
.mem-suggestion-source summary { cursor:pointer; padding:8px 10px; color:#4b5563; font-size:13px; }
.mem-suggestion-source-row { padding:8px 10px; border-top:1px solid #edf0f5; color:#374151; font-size:13px; line-height:1.55; white-space:pre-wrap; word-break:break-word; }
.mem-suggestion-source-row strong { color:#4c1d95; }
.mem-detail { display:grid; grid-template-columns:repeat(4,minmax(0,1fr)); gap:8px; padding:0 12px 12px; color:#6b7280; font-size:12px; }
.mem-detail div { min-width:0; overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
.mem-empty { color:#aaa; text-align:center; padding:34px 12px; border:1px dashed #e5e7eb; border-radius:8px; background:#fafafa; }
.mem-badge { display:inline-flex; align-items:center; border-radius:999px; padding:2px 8px; font-size:12px; border:1px solid #e5e7eb; background:#fff; color:#6b7280; white-space:nowrap; }
.mem-badge.good { background:#ecfdf5; color:#047857; border-color:#bbf7d0; }
.mem-badge.warn { background:#fffbeb; color:#b45309; border-color:#fde68a; }
.mem-badge.bad { background:#fef2f2; color:#be123c; border-color:#fecdd3; }
.mem-badge.info { background:#eff6ff; color:#1d4ed8; border-color:#bfdbfe; }
.mem-progress { height:10px; border-radius:999px; background:#eef2f7; overflow:hidden; }
.mem-progress span { display:block; height:100%; width:0; background:linear-gradient(90deg,#5b21b6,#2563eb); transition:width .25s ease; }
.mem-action-progress { width:100%; min-width:220px; display:grid; gap:6px; color:#6b7280; font-size:12px; }
.mem-action-progress[hidden] { display:none; }
.mem-action-progress .mem-progress { height:8px; }
.mem-action-progress.success .mem-progress span { background:linear-gradient(90deg,#059669,#22c55e); }
.mem-action-progress.error .mem-progress span { background:linear-gradient(90deg,#be123c,#ef4444); }
.mem-suggestion-action { padding:0 12px 12px; }
.mem-cleanup-grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(130px,1fr)); gap:10px; margin-top:10px; }
.mem-cleanup-box { border:1px solid #edf0f5; border-radius:8px; padding:10px 12px; background:#fff; }
.mem-cleanup-box span { display:block; color:#8a8f9c; font-size:12px; margin-bottom:4px; }
.mem-cleanup-box strong { font-size:18px; color:#1f2937; }
.mem-cleanup-note { margin-top:10px; color:#6b7280; font-size:12px; line-height:1.65; }
.mem-cleanup-note div { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
@media (max-width: 1180px) { .mem-layout { grid-template-columns:1fr; } .mem-metrics { grid-template-columns:repeat(3,minmax(0,1fr)); } }
@media (max-width: 680px) { .mem-metrics, .mem-detail, .mem-cleanup-grid { grid-template-columns:1fr; } }
</style>

<div class="card">
    <div class="card-body">
        <div class="mem-note">
            这里已经切到 Memory V2。active 表示可调用记忆，会参与对话检索；待审核只看变更建议；批量停用会归档记忆，硬删除只在迁移待处理和已停用入口中二次确认后执行。数据清洗按当前用户和入口范围执行，不需要先勾选记忆；列表勾选只用于当前页的批量启用、停用和硬删除。旧的治理状态、临时状态、过期标签和 subject_key 不再作为主要操作入口。
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="mem-toolbar">
            <span>维护状态</span>
            <span class="mem-status" id="mem-overview-status">正在加载...</span>
        </div>
    </div>
    <div class="card-body">
        <div class="mem-metrics" id="mem-metrics"><div class="mem-empty">加载中...</div></div>
    </div>
</div>

<div class="card">
    <div class="card-header">
        <div class="mem-toolbar">
            <span>一键清洗</span>
            <div class="mem-inline">
                <button class="btn btn-secondary btn-sm" id="btn-recompute-embeddings">补全向量</button>
                <button class="btn btn-primary btn-sm" id="btn-cleanup-start">开始清洗当前用户</button>
                <button class="btn btn-secondary btn-sm" id="btn-cleanup-step">继续/重试</button>
                <button class="btn btn-secondary btn-sm" id="btn-cleanup-cancel">取消</button>
            </div>
        </div>
    </div>
    <div class="card-body">
        <div class="mem-status" id="mem-cleanup-status">请选择用户后开始。</div>
        <div class="mem-progress" style="margin-top:10px;"><span id="mem-cleanup-progress"></span></div>
        <div class="mem-cleanup-grid" id="mem-cleanup-metrics"></div>
    </div>
</div>

<div class="mem-layout">
    <div class="card">
        <div class="card-header">
            <div class="mem-toolbar">
                <span>用户</span>
                <button class="btn btn-secondary btn-sm" id="btn-refresh-users">刷新用户</button>
            </div>
        </div>
        <div class="card-body">
            <div id="mem-user-status" class="mem-status" style="margin-bottom:10px;">正在加载用户...</div>
            <div id="mem-user-list" class="mem-user-list"></div>
        </div>
    </div>

    <div class="card">
        <div class="card-header">
            <div class="mem-toolbar">
                <span>记忆中心</span>
                <div class="mem-inline">
                    <input type="text" id="mem-filter-keyword" placeholder="搜索记忆" style="width:220px;padding:7px 10px;border:1px solid #d9d9d9;border-radius:6px;">
                    <select id="mem-page-size" style="padding:7px 9px;border:1px solid #d9d9d9;border-radius:6px;">
                        <option value="20">20</option>
                        <option value="50" selected>50</option>
                        <option value="100">100</option>
                        <option value="200">200</option>
                    </select>
                    <button class="btn btn-secondary btn-sm" id="btn-load-memories">刷新列表</button>
                </div>
            </div>
        </div>
        <div class="card-body">
            <div class="mem-tabbar">
                <div class="mem-tabs">
                    <button class="mem-tab active" data-tab="active">长期记忆</button>
                    <span class="mem-entry-pair">
                        <button class="mem-tab" data-tab="migration_pending">迁移待处理</button>
                        <button class="btn btn-secondary btn-sm mem-entry-cleanup" type="button" data-cleanup-entry="migration_pending">数据清洗</button>
                    </span>
                    <span class="mem-entry-pair">
                        <button class="mem-tab" data-tab="disabled">已停用</button>
                        <button class="btn btn-secondary btn-sm mem-entry-cleanup" type="button" data-cleanup-entry="disabled">数据清洗</button>
                    </span>
                    <button class="mem-tab" data-tab="suggestions">待审核</button>
                    <button class="mem-tab" data-tab="embedding">待向量化</button>
                </div>
            </div>
            <div id="mem-list-status" class="mem-status" style="margin-bottom:10px;">请选择用户。</div>
            <div id="mem-bulk-toolbar" class="mem-bulk-toolbar" hidden>
                <div class="mem-inline">
                    <label class="mem-checkline"><input type="checkbox" id="mem-select-page"> 本页全选</label>
                    <span id="mem-selected-count" class="mem-status">已选 0 条</span>
                </div>
                <div class="mem-inline">
                    <button class="btn btn-secondary btn-sm" id="btn-memory-clear-selection">清空选择</button>
                    <button class="btn btn-secondary btn-sm" id="btn-memory-bulk-enable" hidden>批量启用</button>
                    <button class="btn btn-secondary btn-sm" id="btn-memory-bulk-archive">批量停用</button>
                    <button class="btn btn-danger btn-sm" id="btn-memory-bulk-hard-delete" hidden>批量硬删除</button>
                    <button class="btn btn-primary btn-sm" id="btn-suggestion-bulk-apply" hidden>批量接受/合并</button>
                    <button class="btn btn-secondary btn-sm" id="btn-suggestion-bulk-reject" hidden>批量拒绝</button>
                </div>
                <div id="mem-bulk-progress" class="mem-action-progress" hidden>
                    <div class="mem-progress"><span id="mem-bulk-progress-fill"></span></div>
                    <span id="mem-bulk-progress-text">等待操作。</span>
                </div>
            </div>
            <div id="mem-list" class="mem-list"><div class="mem-empty">请选择左侧用户查看记忆。</div></div>
            <div class="mem-toolbar" style="margin-top:12px;">
                <span id="mem-page-info" class="mem-status">暂无分页信息。</span>
                <div class="mem-inline">
                    <button class="btn btn-secondary btn-sm" id="btn-memory-prev">上一页</button>
                    <button class="btn btn-secondary btn-sm" id="btn-memory-next">下一页</button>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    var api = '/chat/api/admin/memory.php';
    var selectedUserId = 0;
    var activeTab = 'active';
    var memoryOffset = 0;
    var memoryLimit = 50;
    var memoryTotal = 0;
    var cleanupJobId = 0;
    var cleanupTimer = null;
    var cleanupStartBusy = false;
    var selectedMemoryIds = new Set();
    var selectedSuggestionIds = new Set();
    var suggestionActionById = {};
    var suggestionBusy = false;

    var metricsEl = document.getElementById('mem-metrics');
    var overviewStatusEl = document.getElementById('mem-overview-status');
    var userStatusEl = document.getElementById('mem-user-status');
    var userListEl = document.getElementById('mem-user-list');
    var listStatusEl = document.getElementById('mem-list-status');
    var listEl = document.getElementById('mem-list');
    var pageInfoEl = document.getElementById('mem-page-info');
    var keywordEl = document.getElementById('mem-filter-keyword');
    var pageSizeEl = document.getElementById('mem-page-size');
    var cleanupStatusEl = document.getElementById('mem-cleanup-status');
    var cleanupProgressEl = document.getElementById('mem-cleanup-progress');
    var cleanupMetricsEl = document.getElementById('mem-cleanup-metrics');
    var bulkToolbarEl = document.getElementById('mem-bulk-toolbar');
    var selectPageEl = document.getElementById('mem-select-page');
    var selectedCountEl = document.getElementById('mem-selected-count');
    var bulkEnableBtn = document.getElementById('btn-memory-bulk-enable');
    var bulkArchiveBtn = document.getElementById('btn-memory-bulk-archive');
    var bulkHardDeleteBtn = document.getElementById('btn-memory-bulk-hard-delete');
    var bulkSuggestionApplyBtn = document.getElementById('btn-suggestion-bulk-apply');
    var bulkSuggestionRejectBtn = document.getElementById('btn-suggestion-bulk-reject');
    var bulkProgressEl = document.getElementById('mem-bulk-progress');
    var bulkProgressFillEl = document.getElementById('mem-bulk-progress-fill');
    var bulkProgressTextEl = document.getElementById('mem-bulk-progress-text');
    var clearSelectionBtn = document.getElementById('btn-memory-clear-selection');

    function esc(value) {
        return Admin.escapeHtml(String(value == null ? '' : value));
    }

    function metric(label, value, title) {
        return '<div class="mem-metric" title="' + esc(title || label) + '"><span>' + esc(label) + '</span><strong>' + esc(value) + '</strong></div>';
    }

    function badge(text, type, title) {
        return '<span class="mem-badge ' + esc(type || '') + '" title="' + esc(title || text) + '">' + esc(text) + '</span>';
    }

    function formatMaybeNumber(value, digits) {
        if (value === null || value === undefined || value === '') return '-';
        var num = Number(value);
        if (!isFinite(num)) return '-';
        return typeof digits === 'number' ? num.toFixed(digits) : String(num);
    }

    function changeBadgeType(action) {
        action = String(action || '').toLowerCase();
        if (action.indexOf('hard_delete') !== -1) return 'bad';
        if (action.indexOf('cleanup') !== -1) return 'info';
        if (action.indexOf('suggestion') !== -1) return 'warn';
        if (action.indexOf('manual') !== -1) return 'warn';
        if (action.indexOf('archive') !== -1) return 'warn';
        return 'info';
    }

    function memorySourceBadge(item) {
        var source = String(item.source || '').toLowerCase();
        var origin = String(item.origin || '').toLowerCase();
        var metadata = item.metadata || {};
        var metadataSource = String(metadata.source || '').toLowerCase();
        var createdBy = String(item.created_by || '').toLowerCase();
        var isAutoSummary = source === 'auto_memory_v2'
            || source === 'auto_memory'
            || source === 'auto'
            || source === 'system'
            || source === 'extractor'
            || origin.indexOf('auto:') === 0
            || metadataSource === 'auto_memory'
            || createdBy === 'system';
        if (isAutoSummary) {
            return badge('系统自动摘要', 'info', '由对话自动提炼/摘要生成的记忆');
        }
        if (source === 'manual' || source === 'memory_center' || createdBy === 'user') {
            return badge('手动记忆', '', '用户或管理员手动创建/编辑的记忆');
        }
        if (source === 'imported' || origin.indexOf('import:') === 0) {
            return badge('导入记忆', '', '从文件或文本导入的记忆');
        }
        return '';
    }

    function suggestionSourceHtml(item) {
        var payload = item.payload || {};
        var rows = Array.isArray(payload.cluster_items) ? payload.cluster_items : [];
        if (!rows.length) return '';
        var html = '<details class="mem-suggestion-source"><summary>查看相似记忆 ' + rows.length + ' 条</summary>';
        rows.forEach(function (row) {
            html += '<div class="mem-suggestion-source-row"><strong>#' + esc(row.id || '-') + '</strong> ' + esc(row.status || '') + ' · ' + esc(row.kind || 'other') + '<br>' + esc(row.content || '') + '</div>';
        });
        html += '</details>';
        return html;
    }

    function userLabel(user) {
        return user.display_name || user.username || ('用户 #' + user.user_id);
    }

    function currentListLabel() {
        if (activeTab === 'embedding') return '待向量化记忆';
        if (activeTab === 'suggestions') return '待审核建议';
        if (activeTab === 'migration_pending') return '迁移待处理';
        if (activeTab === 'disabled') return '已停用记忆';
        return '长期记忆';
    }

    function isSpecialMemoryTab() {
        return activeTab === 'migration_pending' || activeTab === 'disabled';
    }

    function memoryStatusForTab() {
        if (activeTab === 'migration_pending') return 'pending';
        if (activeTab === 'disabled') return 'archived';
        return 'active';
    }

    function currentSelectionSet() {
        return activeTab === 'suggestions' ? selectedSuggestionIds : selectedMemoryIds;
    }

    function clearSelection() {
        selectedMemoryIds.clear();
        selectedSuggestionIds.clear();
        hideBulkProgress();
        syncSelectionControls();
    }

    function syncSelectionControls() {
        var checks = Array.prototype.slice.call(listEl.querySelectorAll('.mem-row-check'));
        var pageIds = checks.map(function (input) { return Number(input.getAttribute('data-id') || 0); }).filter(Boolean);
        var selectedSet = currentSelectionSet();
        checks.forEach(function (input) {
            input.checked = selectedSet.has(Number(input.getAttribute('data-id') || 0));
        });
        var selectedOnPage = pageIds.filter(function (id) { return selectedSet.has(id); }).length;
        if (selectPageEl) {
            selectPageEl.checked = pageIds.length > 0 && selectedOnPage === pageIds.length;
            selectPageEl.indeterminate = selectedOnPage > 0 && selectedOnPage < pageIds.length;
            selectPageEl.disabled = pageIds.length === 0;
        }
        if (selectedCountEl) {
            selectedCountEl.textContent = '已选 ' + selectedSet.size + ' 条';
        }
        if (bulkEnableBtn) {
            bulkEnableBtn.hidden = !isSpecialMemoryTab();
            bulkEnableBtn.disabled = selectedMemoryIds.size === 0 || suggestionBusy;
        }
        if (bulkArchiveBtn) {
            bulkArchiveBtn.hidden = activeTab === 'suggestions' || activeTab === 'disabled';
            bulkArchiveBtn.disabled = selectedMemoryIds.size === 0 || suggestionBusy;
        }
        if (bulkHardDeleteBtn) {
            bulkHardDeleteBtn.hidden = !isSpecialMemoryTab();
            bulkHardDeleteBtn.disabled = selectedMemoryIds.size === 0 || suggestionBusy;
        }
        if (bulkSuggestionApplyBtn) {
            bulkSuggestionApplyBtn.hidden = activeTab !== 'suggestions';
            bulkSuggestionApplyBtn.disabled = selectedSuggestionIds.size === 0 || suggestionBusy;
        }
        if (bulkSuggestionRejectBtn) {
            bulkSuggestionRejectBtn.hidden = activeTab !== 'suggestions';
            bulkSuggestionRejectBtn.disabled = selectedSuggestionIds.size === 0 || suggestionBusy;
        }
        if (clearSelectionBtn) {
            clearSelectionBtn.disabled = selectedSet.size === 0 || suggestionBusy;
        }
        if (bulkToolbarEl) {
            bulkToolbarEl.hidden = !selectedUserId;
        }
    }

    function loadOverview() {
        overviewStatusEl.textContent = '正在加载...';
        return Admin.fetchJson(api + '?action=overview').then(function (json) {
            if (!json.success) throw new Error(json.message || '加载失败');
            var data = json.data || {};
            var v2 = data.v2 || {};
            var stats = v2.stats || {};
            var settings = v2.settings || {};
            metricsEl.innerHTML =
                metric('可调用记忆', stats.active || 0, '会进入长期记忆召回的 active 记忆') +
                metric('待审核建议', stats.pending_suggestions || 0, '需要管理员确认的记忆变更建议') +
                metric('已停用', stats.archived || 0, '已归档但未硬删的记忆') +
                metric('迁移待处理', stats.pending || 0, '历史迁移留下的待处理记忆，不参与对话召回') +
                metric('审核阈值', settings.review_threshold == null ? '-' : settings.review_threshold, '建议最低置信度') +
                metric('自动通过', settings.auto_apply_threshold == null ? '-' : settings.auto_apply_threshold, '安全动作自动应用阈值');
            overviewStatusEl.textContent = v2.enabled ? 'Memory V2 已启用' : 'Memory V2 未启用';
            renderCleanupJob(v2.latest_cleanup_job || null);
        }).catch(function (err) {
            overviewStatusEl.textContent = err.message || '加载失败';
            Admin.showToast(overviewStatusEl.textContent, 'error');
        });
    }

    function renderUsers(users) {
        if (!users.length) {
            userListEl.innerHTML = '<div class="mem-empty">暂无记忆用户。</div>';
            userStatusEl.textContent = '没有找到用户。';
            selectedUserId = 0;
            return;
        }
        if (!users.some(function (user) { return Number(user.user_id) === Number(selectedUserId); })) {
            selectedUserId = Number(users[0].user_id || 0);
        }
        var html = '';
        users.forEach(function (user) {
            var active = Number(user.user_id) === Number(selectedUserId) ? ' active' : '';
            var reviewCount = Number(user.pending_suggestions || 0);
            var legacyPending = Number(user.provisional || user.pending || 0);
            html += '<button type="button" class="mem-user' + active + '" data-user-id="' + esc(user.user_id) + '">';
            html += '<div class="mem-user-title"><span>' + esc(userLabel(user)) + '</span><span>#' + esc(user.user_id) + '</span></div>';
            html += '<div class="mem-user-meta">可调用 ' + esc(user.enabled || user.active || 0) + '，待审核 ' + esc(reviewCount) + (legacyPending > 0 ? '，迁移待处理 ' + esc(legacyPending) : '') + '，已停用 ' + esc(user.archived || 0) + '<br>最近更新 ' + esc(user.last_memory_at || '-') + '</div>';
            html += '</button>';
        });
        userListEl.innerHTML = html;
        userStatusEl.textContent = '共 ' + users.length + ' 个用户。';
        loadMemories({ resetOffset: true });
    }

    function loadUsers() {
        userStatusEl.textContent = '正在加载用户...';
        return Admin.fetchJson(api + '?action=users').then(function (json) {
            if (!json.success) throw new Error(json.message || '加载用户失败');
            renderUsers((json.data && json.data.users) || []);
        }).catch(function (err) {
            userStatusEl.textContent = err.message || '加载用户失败';
            Admin.showToast(userStatusEl.textContent, 'error');
        });
    }

    function renderMemories(data) {
        var memories = data.memories || [];
        memoryTotal = Number(data.total || 0);
        memoryLimit = Number(data.limit || memoryLimit || 50);
        memoryOffset = Number(data.offset || 0);
        var from = memoryTotal === 0 ? 0 : memoryOffset + 1;
        var to = Math.min(memoryOffset + memoryLimit, memoryTotal);
        var counts = data.status_counts || {};
        var statusText = '可调用 ' + memoryTotal + ' 条';
        if (activeTab === 'embedding') {
            statusText = '待向量化 ' + memoryTotal + ' 条';
        } else if (activeTab === 'migration_pending') {
            statusText = '迁移待处理 ' + memoryTotal + ' 条';
        } else if (activeTab === 'disabled') {
            statusText = '已停用 ' + memoryTotal + ' 条';
        }
        listStatusEl.textContent = currentListLabel() + '：' + statusText + '。用户状态：可调用 ' + (counts.active || 0) + '，迁移待处理 ' + (counts.pending || 0) + '，待审核建议 ' + (counts.pending_suggestions || 0) + '，已停用 ' + (counts.archived || 0) + '。';
        pageInfoEl.textContent = '第 ' + from + '-' + to + ' 条 / 共 ' + memoryTotal + ' 条';
        document.getElementById('btn-memory-prev').disabled = memoryOffset <= 0;
        document.getElementById('btn-memory-next').disabled = !data.has_more;
        if (!memories.length) {
            listEl.innerHTML = '<div class="mem-empty">当前没有记忆。</div>';
            syncSelectionControls();
            return;
        }
        var html = '';
        memories.forEach(function (item) {
            html += '<div class="mem-item" data-memory-id="' + esc(item.id) + '">';
            html += '<div class="mem-item-head"><div class="mem-item-meta">';
            html += '<label class="mem-item-check" title="选择这条记忆"><input type="checkbox" class="mem-row-check" data-id="' + esc(item.id) + '"></label>';
            html += badge('#' + item.id, 'info', 'memory_id');
            html += badge(item.status || (item.enabled ? 'active' : 'archived'), item.enabled ? 'good' : 'warn', '状态');
            if (item.last_change_label) {
                html += badge(item.last_change_label, changeBadgeType(item.last_change_action), '最近变更' + (item.last_change_at ? ' · ' + item.last_change_at : ''));
            }
            html += memorySourceBadge(item);
            html += badge(item.memory_type || item.kind || 'other', '', '类型');
            if (item.embedding_status) html += badge('embedding: ' + item.embedding_status, item.embedding_status === 'ready' ? 'good' : 'warn', '向量状态');
            html += '</div><div class="mem-item-meta">' + badge('置信 ' + Number(item.confidence || 0).toFixed(2), Number(item.confidence || 0) >= 0.5 ? 'good' : 'warn', '置信度') + '</div></div>';
            html += '<div class="mem-content">' + esc(item.content) + '</div>';
            html += '<div class="mem-detail">';
            html += '<div title="' + esc(item.source || '-') + '">来源：' + esc(item.source || '-') + '</div>';
            html += '<div title="' + esc(item.weight || item.importance || 0) + '">权重：' + esc(item.weight || item.importance || 0) + '</div>';
            html += '<div title="' + esc(item.created_at || '-') + '">创建：' + esc(item.created_at || '-') + '</div>';
            html += '<div title="' + esc(item.updated_at || '-') + '">更新：' + esc(item.updated_at || '-') + '</div>';
            html += '</div></div>';
        });
        listEl.innerHTML = html;
        syncSelectionControls();
    }

    function renderSuggestions(data) {
        var suggestions = data.suggestions || [];
        suggestionActionById = {};
        listStatusEl.textContent = '待审核建议 ' + (data.pending_count || suggestions.length || 0) + ' 条。';
        pageInfoEl.textContent = '待审核列表不分页。';
        document.getElementById('btn-memory-prev').disabled = true;
        document.getElementById('btn-memory-next').disabled = true;
        clearSelection();
        if (!suggestions.length) {
            listEl.innerHTML = '<div class="mem-empty">没有待审核建议。</div>';
            return;
        }
        var html = '';
        suggestions.forEach(function (item) {
            var id = Number(item.id || 0);
            suggestionActionById[id] = item.action || 'create';
            html += '<div class="mem-item" data-suggestion-id="' + esc(id) + '">';
            html += '<div class="mem-item-head"><div class="mem-item-meta">';
            html += '<label class="mem-item-check" title="选择这条建议"><input type="checkbox" class="mem-row-check" data-id="' + esc(id) + '"></label>';
            html += badge('#' + item.id, 'info', 'suggestion_id');
            html += badge(item.action || 'create', 'warn', '动作');
            html += badge('置信 ' + Number(item.confidence || 0).toFixed(2), Number(item.confidence || 0) >= 0.88 ? 'good' : 'warn', '置信度');
            if (item.target_memory_id) html += badge('目标 #' + item.target_memory_id, 'info', '目标记忆');
            html += '</div><div class="mem-inline">';
            html += '<button class="btn btn-primary btn-sm mem-suggestion-accept" data-id="' + esc(item.id) + '">' + (item.action === 'merge' ? '合并' : '接受') + '</button>';
            html += '<button class="btn btn-secondary btn-sm mem-suggestion-reject" data-id="' + esc(item.id) + '">拒绝</button>';
            html += '</div></div>';
            html += '<div class="mem-content">' + esc(item.action === 'merge' ? ('建议合并为：' + (item.content || '(无内容)')) : (item.content || '(无内容)')) + '</div>';
            html += suggestionSourceHtml(item);
            html += '<div class="mem-suggestion-action"><div class="mem-action-progress" data-suggestion-progress="' + esc(id) + '" hidden><div class="mem-progress"><span></span></div><span>等待操作。</span></div></div>';
            html += '<div class="mem-detail"><div title="' + esc(item.reason || '-') + '">原因：' + esc(item.reason || '-') + '</div><div>来源：' + esc(item.source || '-') + '</div><div>状态：' + esc(item.status || '-') + '</div><div>创建：' + esc(item.created_at || '-') + '</div></div>';
            html += '</div>';
        });
        listEl.innerHTML = html;
        syncSelectionControls();
    }

    function loadMemories(options) {
        options = options || {};
        if (!selectedUserId) {
            listStatusEl.textContent = '请选择用户。';
            listEl.innerHTML = '<div class="mem-empty">请选择左侧用户查看记忆。</div>';
            clearSelection();
            return Promise.resolve();
        }
        if (options.resetOffset) {
            memoryOffset = 0;
            clearSelection();
        }
        if (activeTab === 'suggestions') {
            listStatusEl.textContent = '正在加载待审核建议...';
            return Admin.fetchJson(api + '?action=memory_v2_suggestions&user_id=' + encodeURIComponent(selectedUserId) + '&limit=500').then(function (json) {
                if (!json.success) throw new Error(json.message || '加载待审核失败');
                renderSuggestions(json.data || {});
            }).catch(function (err) {
                listStatusEl.textContent = err.message || '加载待审核失败';
                Admin.showToast(listStatusEl.textContent, 'error');
            });
        }
        listStatusEl.textContent = '正在加载记忆...';
        memoryLimit = Number(pageSizeEl.value || 50);
        var status = '&status=' + encodeURIComponent(memoryStatusForTab());
        if (activeTab === 'embedding') {
            status += '&embedding_status=pending';
        }
        var keyword = keywordEl.value.trim();
        var url = api + '?action=memories&user_id=' + encodeURIComponent(selectedUserId) + '&limit=' + encodeURIComponent(memoryLimit) + '&offset=' + encodeURIComponent(memoryOffset) + status;
        if (keyword) url += '&keyword=' + encodeURIComponent(keyword);
        return Admin.fetchJson(url).then(function (json) {
            if (!json.success) throw new Error(json.message || '加载记忆失败');
            renderMemories(json.data || {});
        }).catch(function (err) {
            listStatusEl.textContent = err.message || '加载记忆失败';
            Admin.showToast(listStatusEl.textContent, 'error');
        });
    }

    function renderCleanupJob(job) {
        job = job || {};
        cleanupJobId = Number(job.id || cleanupJobId || 0);
        var result = job.result || {};
        var diagnostics = result.diagnostics || {};
        var status = job.status || 'idle';
        var progress = Number(result.progress || (status === 'completed' ? 100 : 0));
        var scopeLabel = result.scope_label || '当前用户';
        var totalClusters = Number(result.total_clusters || 0);
        var totalMemories = Number(result.total_memories || 0);
        var diagnosticEntries = diagnostics && Object.keys(diagnostics).length ? diagnostics : null;
        var maxSimilarity = diagnostics.max_similarity == null ? '-' : formatMaybeNumber(diagnostics.max_similarity, 4);
        var embeddingCoverage = diagnostics.embedding_coverage == null ? '-' : formatMaybeNumber(diagnostics.embedding_coverage, 1) + '%';
        cleanupProgressEl.style.width = Math.max(0, Math.min(100, progress)) + '%';
        if (cleanupJobId) {
            if (status === 'completed' && totalClusters <= 0) {
                var reason = totalMemories > 0 ? '没有发现可清洗相似簇' : '该范围没有记忆';
                if (diagnosticEntries) {
                    if (Number(diagnostics.with_embeddings || 0) <= 1 && totalMemories > 0) {
                        reason = '可比向量不足，先补全向量再清洗会更准确';
                    } else if (diagnostics.max_similarity != null) {
                        reason = '最高相似度 ' + maxSimilarity + '，低于阈值 ' + formatMaybeNumber(diagnostics.medium_threshold, 2);
                    }
                }
                cleanupStatusEl.textContent = '任务 #' + cleanupJobId + ' · completed · ' + scopeLabel + ' · 扫描 ' + totalMemories + ' 条，' + reason + ' · 100%';
            } else {
                cleanupStatusEl.textContent = '任务 #' + cleanupJobId + ' · ' + status + ' · ' + scopeLabel + ' · 第 ' + (result.round || 0) + ' 轮 · ' + progress + '%';
            }
        } else {
            cleanupStatusEl.textContent = '请选择用户后开始。';
        }
        cleanupMetricsEl.innerHTML =
            '<div class="mem-cleanup-box"><span>清洗范围</span><strong>' + esc(scopeLabel) + '</strong></div>' +
            '<div class="mem-cleanup-box"><span>簇进度</span><strong>' + esc(result.processed_clusters || 0) + ' / ' + esc(result.total_clusters || 0) + '</strong></div>' +
            '<div class="mem-cleanup-box"><span>累计处理</span><strong>' + esc((result.total_processed_clusters || 0) + (result.processed_clusters || 0)) + '</strong></div>' +
            '<div class="mem-cleanup-box"><span>本轮扫描记忆</span><strong>' + esc(result.total_memories || 0) + '</strong></div>' +
            '<div class="mem-cleanup-box"><span>生成建议</span><strong>' + esc(result.suggestions_created || 0) + '</strong></div>' +
            '<div class="mem-cleanup-box"><span>自动应用</span><strong>' + esc(result.auto_applied || result.total_auto_applied || 0) + '</strong></div>' +
            '<div class="mem-cleanup-box"><span>待审核</span><strong>' + esc(result.pending_review || result.total_pending_review || 0) + '</strong></div>' +
            '<div class="mem-cleanup-box"><span>跳过</span><strong>' + esc(result.skipped || result.total_skipped || 0) + '</strong></div>' +
            '<div class="mem-cleanup-box"><span>失败</span><strong>' + esc(result.failed || result.total_failed || 0) + '</strong></div>';
        if (diagnosticEntries) {
            cleanupMetricsEl.innerHTML +=
                '<div class="mem-cleanup-box"><span>向量覆盖</span><strong>' + esc(embeddingCoverage) + '</strong></div>' +
                '<div class="mem-cleanup-box"><span>精确重复组</span><strong>' + esc(diagnostics.exact_duplicate_groups || 0) + '</strong></div>' +
                '<div class="mem-cleanup-box"><span>精确重复条目</span><strong>' + esc(diagnostics.exact_duplicate_rows || 0) + '</strong></div>' +
                '<div class="mem-cleanup-box"><span>相似对</span><strong>' + esc((diagnostics.semantic_pairs_medium || 0) + ' / ' + (diagnostics.semantic_pairs_strong || 0)) + '</strong></div>' +
                '<div class="mem-cleanup-box"><span>最高相似</span><strong>' + esc(maxSimilarity) + '</strong></div>' +
                '<div class="mem-cleanup-box"><span>阈值</span><strong>' + esc(formatMaybeNumber(diagnostics.medium_threshold, 2) + ' / ' + formatMaybeNumber(diagnostics.strong_threshold, 2)) + '</strong></div>';
        }
        var notes = [];
        (result.recent_skips || []).slice(-3).forEach(function (item) {
            notes.push('跳过：' + (item.code || '-') + ' · ' + (item.message || '-') + (item.memory_ids && item.memory_ids.length ? ' · #' + item.memory_ids.join(', #') : ''));
        });
        (result.recent_errors || []).slice(-2).forEach(function (item) {
            notes.push('错误：' + (item.message || item.code || '-'));
        });
        if (notes.length) {
            cleanupMetricsEl.innerHTML += '<div class="mem-cleanup-note" style="grid-column:1/-1;">' + notes.map(function (line) { return '<div title="' + esc(line) + '">' + esc(line) + '</div>'; }).join('') + '</div>';
        }
        if (status === 'running') {
            startCleanupPolling();
        } else if (cleanupTimer) {
            clearInterval(cleanupTimer);
            cleanupTimer = null;
        }
    }

    function cleanupPost(action, body) {
        body = Object.assign({ action: action }, body || {});
        return Admin.fetchJson(api, { method: 'POST', body: body }).then(function (json) {
            if (!json.success) throw new Error(json.message || '操作失败');
            renderCleanupJob((json.data || {}).job || null);
            return json.data || {};
        });
    }

    function setCleanupStartBusy(busy) {
        cleanupStartBusy = !!busy;
        var startBtn = document.getElementById('btn-cleanup-start');
        if (startBtn) startBtn.disabled = cleanupStartBusy;
        document.querySelectorAll('[data-cleanup-entry]').forEach(function (btn) {
            btn.disabled = cleanupStartBusy;
        });
    }

    function cleanupEntryLabel(entry) {
        if (entry === 'migration_pending') return '迁移待处理';
        if (entry === 'disabled') return '已停用';
        return '当前用户';
    }

    function cleanupEntryScope(entry) {
        if (entry === 'migration_pending') return 'migration_pending';
        if (entry === 'disabled') return 'disabled';
        return 'active';
    }

    function startCleanup(entry) {
        if (!selectedUserId || cleanupStartBusy) {
            if (!selectedUserId) {
                Admin.showToast('请先选择用户', 'error');
            }
            return;
        }
        var label = cleanupEntryLabel(entry);
        Admin.confirmDialog('开始' + label + '的数据清洗？无需勾选记忆，只按当前用户执行；将沿用现有 V2 清洗逻辑，不会硬删除。').then(function (ok) {
            if (!ok) return;
            setCleanupStartBusy(true);
            cleanupStatusEl.textContent = '正在启动' + label + '数据清洗...';
            cleanupProgressEl.style.width = '6%';
            cleanupPost('memory_v2_cleanup_start', {
                user_id: selectedUserId,
                step_limit: 8,
                options: { scope: cleanupEntryScope(entry) }
            }).then(function (data) {
                var job = data.job || {};
                if (['completed', 'failed', 'cancelled'].indexOf(job.status || '') !== -1) {
                    loadOverview();
                    loadUsers();
                    loadMemories({ resetOffset: true });
                }
            }).catch(function (err) {
                cleanupStatusEl.textContent = err.message || '启动清洗失败';
                cleanupProgressEl.style.width = '0%';
                Admin.showToast(err.message || '启动清洗失败', 'error');
            }).finally(function () {
                setCleanupStartBusy(false);
            });
        });
    }

    function setBulkProgress(percent, text, type) {
        if (!bulkProgressEl || !bulkProgressFillEl || !bulkProgressTextEl) return;
        bulkProgressEl.hidden = false;
        bulkProgressEl.classList.toggle('success', type === 'success');
        bulkProgressEl.classList.toggle('error', type === 'error');
        bulkProgressFillEl.style.width = Math.max(0, Math.min(100, percent)) + '%';
        bulkProgressTextEl.textContent = text || '';
    }

    function hideBulkProgress() {
        if (!bulkProgressEl || suggestionBusy) return;
        bulkProgressEl.hidden = true;
        bulkProgressEl.classList.remove('success', 'error');
        if (bulkProgressFillEl) bulkProgressFillEl.style.width = '0%';
        if (bulkProgressTextEl) bulkProgressTextEl.textContent = '等待操作。';
    }

    function setSuggestionProgress(id, percent, text, type) {
        var el = listEl.querySelector('[data-suggestion-progress="' + id + '"]');
        if (!el) return;
        var fill = el.querySelector('.mem-progress span');
        var label = el.querySelector('span:last-child');
        el.hidden = false;
        el.classList.toggle('success', type === 'success');
        el.classList.toggle('error', type === 'error');
        if (fill) fill.style.width = Math.max(0, Math.min(100, percent)) + '%';
        if (label) label.textContent = text || '';
    }

    function setSuggestionButtonsBusy(id, busy) {
        var item = listEl.querySelector('[data-suggestion-id="' + id + '"]');
        if (!item) return;
        item.querySelectorAll('button, input[type="checkbox"]').forEach(function (el) {
            el.disabled = !!busy;
        });
    }

    function suggestionProgressStartText(id, accept) {
        if (!accept) return '正在拒绝建议...';
        return suggestionActionById[id] === 'merge'
            ? '已发送给记忆模型，正在合并...'
            : '正在应用建议...';
    }

    function suggestionProgressDoneText(id, accept, result) {
        if (!accept) return '已拒绝建议。';
        var status = result && result.status ? result.status : 'applied';
        if (status === 'applied') {
            return suggestionActionById[id] === 'merge' ? '合并成功。' : '接受成功。';
        }
        if (status === 'skipped') return '已跳过：' + ((result && result.message) || '无需变更');
        if (status === 'pending_review') return '仍需审核：' + ((result && result.message) || '未达到自动应用条件');
        return (result && result.message) || '操作完成。';
    }

    function postSuggestionAction(id, accept, progressText) {
        setSuggestionButtonsBusy(id, true);
        setSuggestionProgress(id, 50, progressText || suggestionProgressStartText(id, accept), '');
        return Admin.fetchJson(api, {
            method: 'POST',
            body: {
                action: accept ? 'memory_v2_apply_suggestion' : 'memory_v2_reject_suggestion',
                user_id: selectedUserId,
                suggestion_id: id,
                force: !!accept
            }
        }).then(function (json) {
            if (!json.success) throw new Error(json.message || '操作失败');
            var result = accept ? ((json.data || {}).result || {}) : ((json.data || {}).suggestion || {});
            setSuggestionProgress(id, 100, suggestionProgressDoneText(id, accept, result), 'success');
            return result;
        }).catch(function (err) {
            setSuggestionProgress(id, 100, err.message || '操作失败', 'error');
            throw err;
        }).finally(function () {
            setSuggestionButtonsBusy(id, false);
        });
    }

    async function runBatchSuggestionAction(accept) {
        if (!selectedUserId || selectedSuggestionIds.size === 0 || suggestionBusy) return;
        var ids = Array.from(selectedSuggestionIds);
        var confirmText = accept
            ? '确认逐条接受/合并已选 ' + ids.length + ' 条建议？'
            : '确认逐条拒绝已选 ' + ids.length + ' 条建议？';
        var ok = await Admin.confirmDialog(confirmText);
        if (!ok) return;
        suggestionBusy = true;
        syncSelectionControls();
        var success = 0;
        var failed = 0;
        var skipped = 0;
        for (var i = 0; i < ids.length; i++) {
            var id = ids[i];
            var startPercent = ((i + 0.5) / ids.length) * 100;
            var donePercent = ((i + 1) / ids.length) * 100;
            var startText = (accept ? '正在处理' : '正在拒绝') + '第 ' + (i + 1) + '/' + ids.length + ' 条...';
            if (accept && suggestionActionById[id] === 'merge') {
                startText = '正在合并第 ' + (i + 1) + '/' + ids.length + ' 条，已发送给记忆模型...';
            }
            setBulkProgress(startPercent, startText, '');
            try {
                var result = await postSuggestionAction(id, accept, startText);
                if ((result.status || '') === 'skipped' || (result.status || '') === 'pending_review') {
                    skipped++;
                } else {
                    success++;
                }
                setBulkProgress(donePercent, '已完成 ' + (i + 1) + '/' + ids.length + ' 条，成功 ' + success + '，跳过/待审 ' + skipped + '，失败 ' + failed, '');
            } catch (err) {
                failed++;
                setBulkProgress(donePercent, '已完成 ' + (i + 1) + '/' + ids.length + ' 条，成功 ' + success + '，跳过/待审 ' + skipped + '，失败 ' + failed, failed ? 'error' : '');
            }
        }
        suggestionBusy = false;
        selectedSuggestionIds.clear();
        syncSelectionControls();
        setBulkProgress(100, '批量完成：成功 ' + success + '，跳过/待审 ' + skipped + '，失败 ' + failed, failed ? 'error' : 'success');
        Admin.showToast('批量完成：成功 ' + success + '，跳过/待审 ' + skipped + '，失败 ' + failed, failed ? 'error' : 'success');
        setTimeout(function () {
            loadOverview();
            loadMemories();
        }, 800);
    }

    function bulkActionLabel(operation) {
        if (operation === 'activate') return '启用';
        if (operation === 'hard_delete') return '硬删除';
        return '停用';
    }

    function runMemoryBulkAction(operation) {
        if (!selectedUserId || selectedMemoryIds.size === 0 || suggestionBusy) return;
        var ids = Array.from(selectedMemoryIds);
        var label = bulkActionLabel(operation);
        var message = operation === 'hard_delete'
            ? '确认硬删除已选 ' + ids.length + ' 条记忆？这会永久删除记忆和向量，不能恢复。'
            : '确认' + label + '已选 ' + ids.length + ' 条记忆？';
        Admin.confirmDialog(message).then(function (ok) {
            if (!ok) return;
            Admin.fetchJson(api, {
                method: 'POST',
                body: {
                    action: 'memory_v2_bulk_update',
                    user_id: selectedUserId,
                    operation: operation,
                    ids: ids,
                    confirmed: operation === 'hard_delete'
                }
            }).then(function (json) {
                if (!json.success) throw new Error(json.message || '批量' + label + '失败');
                var data = json.data || {};
                var done = operation === 'hard_delete' ? (data.deleted || 0) : (data.updated || 0);
                Admin.showToast('已' + label + ' ' + done + ' 条，跳过 ' + (data.skipped || 0) + ' 条', 'success');
                clearSelection();
                loadOverview();
                loadUsers();
                loadMemories({ resetOffset: true });
            }).catch(function (err) {
                Admin.showToast(err.message || '批量' + label + '失败', 'error');
            });
        });
    }

    function startCleanupPolling() {
        if (cleanupTimer) return;
        cleanupTimer = setInterval(function () {
            if (!cleanupJobId) return;
            cleanupPost('memory_v2_cleanup_step', { job_id: cleanupJobId, step_limit: 8 }).then(function (data) {
                var job = data.job || {};
                if (['completed', 'failed', 'cancelled'].indexOf(job.status || '') !== -1) {
                    clearInterval(cleanupTimer);
                    cleanupTimer = null;
                    loadOverview();
                    loadMemories();
                }
            }).catch(function (err) {
                clearInterval(cleanupTimer);
                cleanupTimer = null;
                Admin.showToast(err.message || '清洗轮询失败', 'error');
            });
        }, 1200);
    }

    userListEl.addEventListener('click', function (event) {
        var btn = event.target.closest('[data-user-id]');
        if (!btn) return;
        selectedUserId = Number(btn.getAttribute('data-user-id') || 0);
        userListEl.querySelectorAll('.mem-user').forEach(function (item) {
            item.classList.toggle('active', item === btn);
        });
        memoryOffset = 0;
        clearSelection();
        loadMemories({ resetOffset: true });
    });

    listEl.addEventListener('change', function (event) {
        var input = event.target.closest('.mem-row-check');
        if (!input) return;
        var id = Number(input.getAttribute('data-id') || 0);
        if (!id) return;
        var selectedSet = currentSelectionSet();
        if (input.checked) {
            selectedSet.add(id);
        } else {
            selectedSet.delete(id);
        }
        syncSelectionControls();
    });

    listEl.addEventListener('click', function (event) {
        var accept = event.target.closest('.mem-suggestion-accept');
        var reject = event.target.closest('.mem-suggestion-reject');
        if (!accept && !reject) return;
        var id = Number((accept || reject).getAttribute('data-id') || 0);
        if (!id || !selectedUserId) return;
        postSuggestionAction(id, !!accept).then(function () {
            Admin.showToast(accept ? '建议处理完成' : '已拒绝建议', 'success');
            setTimeout(function () {
                loadOverview();
                loadMemories();
            }, 600);
        }).catch(function (err) {
            Admin.showToast(err.message || '操作失败', 'error');
        });
    });

    document.querySelectorAll('.mem-tab').forEach(function (tab) {
        tab.addEventListener('click', function () {
            document.querySelectorAll('.mem-tab').forEach(function (item) { item.classList.remove('active'); });
            tab.classList.add('active');
            activeTab = tab.getAttribute('data-tab') || 'active';
            memoryOffset = 0;
            clearSelection();
            loadMemories({ resetOffset: true });
        });
    });

    selectPageEl.addEventListener('change', function () {
        var checks = Array.prototype.slice.call(listEl.querySelectorAll('.mem-row-check'));
        var selectedSet = currentSelectionSet();
        checks.forEach(function (input) {
            var id = Number(input.getAttribute('data-id') || 0);
            if (!id) return;
            if (selectPageEl.checked) {
                selectedSet.add(id);
            } else {
                selectedSet.delete(id);
            }
        });
        syncSelectionControls();
    });

    clearSelectionBtn.addEventListener('click', clearSelection);

    bulkEnableBtn.addEventListener('click', function () {
        runMemoryBulkAction('activate');
    });

    bulkArchiveBtn.addEventListener('click', function () {
        runMemoryBulkAction('archive');
    });

    bulkHardDeleteBtn.addEventListener('click', function () {
        runMemoryBulkAction('hard_delete');
    });

    bulkSuggestionApplyBtn.addEventListener('click', function () {
        runBatchSuggestionAction(true);
    });

    bulkSuggestionRejectBtn.addEventListener('click', function () {
        runBatchSuggestionAction(false);
    });

    document.getElementById('btn-refresh-memory').addEventListener('click', function () {
        loadOverview();
        loadUsers();
    });
    document.getElementById('btn-refresh-users').addEventListener('click', loadUsers);
    document.getElementById('btn-load-memories').addEventListener('click', function () { loadMemories({ resetOffset: true }); });
    keywordEl.addEventListener('keydown', function (event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            loadMemories({ resetOffset: true });
        }
    });
    pageSizeEl.addEventListener('change', function () { loadMemories({ resetOffset: true }); });
    document.getElementById('btn-memory-prev').addEventListener('click', function () {
        memoryOffset = Math.max(0, memoryOffset - memoryLimit);
        loadMemories();
    });
    document.getElementById('btn-memory-next').addEventListener('click', function () {
        if (memoryOffset + memoryLimit < memoryTotal) {
            memoryOffset += memoryLimit;
            loadMemories();
        }
    });
    document.getElementById('btn-recompute-embeddings').addEventListener('click', function () {
        if (!selectedUserId) {
            Admin.showToast('请先选择用户', 'error');
            return;
        }
        cleanupStatusEl.textContent = '正在补全向量...';
        Admin.fetchJson(api, {
            method: 'POST',
            body: { action: 'memory_v2_recompute_embeddings', user_id: selectedUserId, batch_size: 120 }
        }).then(function (json) {
            if (!json.success) throw new Error(json.message || '补全向量失败');
            var result = (json.data || {}).result || {};
            cleanupStatusEl.textContent = '向量补全：成功 ' + (result.success || 0) + '，失败 ' + (result.failed || 0) + '，剩余 ' + (result.remaining_after || 0);
            Admin.showToast(cleanupStatusEl.textContent, 'success');
            loadOverview();
            loadMemories();
        }).catch(function (err) {
            cleanupStatusEl.textContent = err.message || '补全向量失败';
            Admin.showToast(cleanupStatusEl.textContent, 'error');
        });
    });
    document.getElementById('btn-cleanup-start').addEventListener('click', function () {
        startCleanup('current');
    });
    document.querySelectorAll('[data-cleanup-entry]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            startCleanup(btn.getAttribute('data-cleanup-entry') || 'current');
        });
    });
    document.getElementById('btn-cleanup-step').addEventListener('click', function () {
        if (!cleanupJobId) {
            Admin.showToast('没有可继续的清洗任务', 'error');
            return;
        }
        cleanupPost('memory_v2_cleanup_step', { job_id: cleanupJobId, step_limit: 8 }).then(function () {}).catch(function (err) {
            Admin.showToast(err.message || '继续清洗失败', 'error');
        });
    });
    document.getElementById('btn-cleanup-cancel').addEventListener('click', function () {
        if (!cleanupJobId) return;
        cleanupPost('memory_v2_cleanup_cancel', { job_id: cleanupJobId }).catch(function (err) {
            Admin.showToast(err.message || '取消失败', 'error');
        }).finally(function () {
            if (cleanupTimer) {
                clearInterval(cleanupTimer);
                cleanupTimer = null;
            }
        });
    });

    loadOverview();
    loadUsers();
})();
</script>

<?php page_footer(); ?>
