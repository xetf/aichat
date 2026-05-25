<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/graph_tabs.php';
require_once ADMIN_ROOT . '/api/classes/ConceptRelationRepository.php';

$repo = new ConceptRelationRepository();

// 启用的关系类型字典（select / 颜色映射）
$enabledTypes = $repo->listTypes(true);

// 状态计数（用于 badge 条）
$counts = $repo->countByStatus();

page_header('关系审核', 'graph');
render_graph_tabs('relations');
?>

<div class="page-header">
    <h1>关系审核</h1>
    <button class="btn btn-primary" id="btn-new-relation">
        <span style="font-size:16px; line-height:1;">+</span> 新建关系
    </button>
</div>

<!-- 状态计数条 -->
<div class="card" style="margin-bottom:16px;">
    <div class="card-body" style="display:flex; gap:12px; flex-wrap:wrap; align-items:center;">
        <strong style="margin-right:4px;">状态：</strong>
        <button class="status-tab active" data-status="">全部 <span class="cnt"><?php echo array_sum($counts); ?></span></button>
        <button class="status-tab" data-status="pending_review">待审核 <span class="cnt"><?php echo $counts[ConceptRelationRepository::STATUS_PENDING] ?? 0; ?></span></button>
        <button class="status-tab" data-status="published">已发布 <span class="cnt"><?php echo $counts[ConceptRelationRepository::STATUS_PUBLISHED] ?? 0; ?></span></button>
        <button class="status-tab" data-status="rejected">已驳回 <span class="cnt"><?php echo $counts[ConceptRelationRepository::STATUS_REJECTED] ?? 0; ?></span></button>
    </div>
</div>

<!-- 筛选条 -->
<div class="card" style="margin-bottom:16px;">
    <div class="card-body">
        <div class="form-row" style="align-items:flex-end;">
            <div class="form-group" style="flex:1; min-width:120px;">
                <label>关系类型</label>
                <select id="f-type">
                    <option value="">全部</option>
                    <?php foreach ($enabledTypes as $t): ?>
                        <option value="<?php echo htmlspecialchars($t['type_key']); ?>"><?php echo htmlspecialchars($t['label']); ?> (<?php echo htmlspecialchars($t['type_key']); ?>)</option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="form-group" style="width:120px;">
                <label>来源</label>
                <select id="f-source">
                    <option value="">全部</option>
                    <option value="ai">AI</option>
                    <option value="manual">人工</option>
                    <option value="imported">导入</option>
                </select>
            </div>
            <div class="form-group" style="flex:1; min-width:160px;">
                <label>概念关键词 <span class="hint">(source 或 target)</span></label>
                <input type="text" id="f-keyword" placeholder="精确匹配 keyword">
            </div>
            <div class="form-group" style="flex:1; min-width:160px;">
                <label>描述包含</label>
                <input type="text" id="f-search" placeholder="模糊搜索 description">
            </div>
            <div class="form-group" style="width:160px;">
                <button class="btn btn-primary" id="btn-apply" style="width:100%;">查询</button>
            </div>
            <div class="form-group" style="width:80px;">
                <button class="btn btn-secondary" id="btn-reset" style="width:100%;">重置</button>
            </div>
        </div>
    </div>
</div>

<!-- 批量操作栏 -->
<div class="card" id="bulk-bar" style="margin-bottom:0; display:none;">
    <div class="card-body" style="display:flex; gap:8px; align-items:center; padding:10px 16px;">
        <strong>已选 <span id="bulk-count">0</span> 条：</strong>
        <button class="btn btn-success" id="btn-bulk-approve">批量通过</button>
        <button class="btn btn-warning" id="btn-bulk-reject">批量驳回</button>
        <button class="btn btn-danger" id="btn-bulk-delete">批量删除</button>
        <button class="btn-link" id="btn-bulk-clear" style="margin-left:auto;">清空选择</button>
    </div>
</div>

<!-- 列表 -->
<div class="card">
    <div class="card-body" style="padding:0;">
        <table class="data-table" style="margin:0;">
            <thead>
                <tr>
                    <th style="width:36px;"><input type="checkbox" id="check-all"></th>
                    <th style="width:60px;">ID</th>
                    <th>关系</th>
                    <th>描述</th>
                    <th style="width:80px;">置信</th>
                    <th style="width:90px;">状态</th>
                    <th style="width:70px;">来源</th>
                    <th style="width:140px;">时间</th>
                    <th style="width:200px;">操作</th>
                </tr>
            </thead>
            <tbody id="rel-tbody">
                <tr><td colspan="9" style="text-align:center; padding:24px; color:#999;">加载中…</td></tr>
            </tbody>
        </table>
    </div>
</div>

<!-- 分页 -->
<div id="pagination" style="margin:16px 0; display:flex; gap:8px; justify-content:center; align-items:center;"></div>

<!-- Modal 容器 -->
<div id="rel-modal" style="display:none;"></div>

<script>
(function () {
    'use strict';

    var API_URL = '/api/admin/relations.php';
    var PAGE_SIZE = 50;
    var TYPES = <?php echo json_encode(array_map(function ($t) {
        return [
            'type_key'    => $t['type_key'],
            'label'       => $t['label'],
            'is_directed' => (int)$t['is_directed'],
            'color'       => $t['color'],
        ];
    }, $enabledTypes), JSON_UNESCAPED_UNICODE); ?>;
    var TYPE_MAP = {};
    TYPES.forEach(function (t) { TYPE_MAP[t.type_key] = t; });

    var state = {
        status:        '',
        relation_type: '',
        source:        '',
        keyword:       '',
        search:        '',
        page:          1,
        items:         [],
        total:         0,
        selected:      {},  // id -> true
    };

    // ---- 状态 tab 切换 ----
    document.querySelectorAll('.status-tab').forEach(function (b) {
        b.addEventListener('click', function () {
            document.querySelectorAll('.status-tab').forEach(function (x) { x.classList.remove('active'); });
            this.classList.add('active');
            state.status = this.getAttribute('data-status') || '';
            state.page = 1;
            state.selected = {};
            load();
        });
    });

    // ---- 筛选 ----
    document.getElementById('btn-apply').addEventListener('click', function () {
        state.relation_type = document.getElementById('f-type').value;
        state.source        = document.getElementById('f-source').value;
        state.keyword       = document.getElementById('f-keyword').value.trim();
        state.search        = document.getElementById('f-search').value.trim();
        state.page          = 1;
        state.selected      = {};
        load();
    });
    document.getElementById('btn-reset').addEventListener('click', function () {
        document.getElementById('f-type').value = '';
        document.getElementById('f-source').value = '';
        document.getElementById('f-keyword').value = '';
        document.getElementById('f-search').value = '';
        state.relation_type = state.source = state.keyword = state.search = '';
        state.page = 1;
        state.selected = {};
        load();
    });

    // ---- 全选 ----
    document.getElementById('check-all').addEventListener('change', function () {
        var checked = this.checked;
        state.items.forEach(function (r) {
            if (checked) state.selected[r.id] = true;
            else delete state.selected[r.id];
        });
        renderRows();
        renderBulkBar();
    });

    // ---- 批量按钮 ----
    document.getElementById('btn-bulk-approve').addEventListener('click', function () { bulkAction('approve'); });
    document.getElementById('btn-bulk-reject').addEventListener('click',  function () { bulkAction('reject');  });
    document.getElementById('btn-bulk-delete').addEventListener('click',  function () { bulkAction('delete');  });
    document.getElementById('btn-bulk-clear').addEventListener('click',   function () {
        state.selected = {};
        renderRows();
        renderBulkBar();
    });

    function bulkAction(action) {
        var ids = Object.keys(state.selected).map(function (k) { return parseInt(k, 10); });
        if (!ids.length) { Admin.showToast('请先勾选', 'error'); return; }
        var verb = action === 'approve' ? '通过' : (action === 'reject' ? '驳回' : '删除');
        Admin.confirmDialog('确定要' + verb + '勾选的 ' + ids.length + ' 条关系吗？' + (action === 'delete' ? '（物理删除不可恢复）' : '')).then(function (ok) {
            if (!ok) return;
            Admin.fetchJson(API_URL, { method: 'POST', body: { action: action, ids: ids } }).then(function (r) {
                if (r && r.success) {
                    Admin.showToast(r.message || (verb + '成功'));
                    state.selected = {};
                    load();
                } else {
                    Admin.showToast(r && r.message ? r.message : '操作失败', 'error');
                }
            }).catch(function () { Admin.showToast('网络错误', 'error'); });
        });
    }

    // ---- 新建 ----
    document.getElementById('btn-new-relation').addEventListener('click', function () { openEditModal(null); });

    // ---- 加载 ----
    function load() {
        var qs = [];
        if (state.status)        qs.push('status=' + encodeURIComponent(state.status));
        if (state.relation_type) qs.push('relation_type=' + encodeURIComponent(state.relation_type));
        if (state.source)        qs.push('source=' + encodeURIComponent(state.source));
        if (state.keyword)       qs.push('keyword=' + encodeURIComponent(state.keyword));
        if (state.search)        qs.push('search=' + encodeURIComponent(state.search));
        qs.push('page=' + state.page);
        qs.push('limit=' + PAGE_SIZE);

        var tbody = document.getElementById('rel-tbody');
        tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:24px; color:#999;">加载中…</td></tr>';

        Admin.fetchJson(API_URL + '?' + qs.join('&'), { method: 'GET' }).then(function (r) {
            if (r && r.success && r.data) {
                state.items = r.data.relations || [];
                state.total = r.data.total || 0;
                if (r.data.counts) updateCountBadges(r.data.counts);
                renderRows();
                renderPagination();
                renderBulkBar();
            } else {
                tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:24px; color:#c33;">加载失败</td></tr>';
            }
        }).catch(function () {
            tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:24px; color:#c33;">网络错误</td></tr>';
        });
    }

    function updateCountBadges(counts) {
        var total = (counts.pending_review || 0) + (counts.published || 0) + (counts.rejected || 0);
        var map = { '': total, 'pending_review': counts.pending_review || 0, 'published': counts.published || 0, 'rejected': counts.rejected || 0 };
        document.querySelectorAll('.status-tab').forEach(function (b) {
            var k = b.getAttribute('data-status') || '';
            var cnt = b.querySelector('.cnt');
            if (cnt) cnt.textContent = map[k];
        });
    }

    function renderRows() {
        var tbody = document.getElementById('rel-tbody');
        if (!state.items.length) {
            tbody.innerHTML = '<tr><td colspan="9" style="text-align:center; padding:32px; color:#999;">暂无匹配记录</td></tr>';
            document.getElementById('check-all').checked = false;
            return;
        }
        tbody.innerHTML = state.items.map(rowHtml).join('');

        tbody.querySelectorAll('input.row-check').forEach(function (cb) {
            cb.addEventListener('change', function () {
                var id = parseInt(this.getAttribute('data-id'), 10);
                if (this.checked) state.selected[id] = true;
                else delete state.selected[id];
                renderBulkBar();
                syncCheckAll();
            });
        });
        tbody.querySelectorAll('.btn-edit').forEach(function (b) {
            b.addEventListener('click', function () {
                var id = parseInt(this.getAttribute('data-id'), 10);
                var item = state.items.find(function (x) { return x.id === id; });
                if (item) openEditModal(item);
            });
        });
        tbody.querySelectorAll('.btn-row-act').forEach(function (b) {
            b.addEventListener('click', function () {
                var id  = parseInt(this.getAttribute('data-id'), 10);
                var act = this.getAttribute('data-act');
                var item = state.items.find(function (x) { return x.id === id; });
                rowAction(item, act);
            });
        });
        syncCheckAll();
    }

    function syncCheckAll() {
        var all = state.items.length > 0 && state.items.every(function (r) { return state.selected[r.id]; });
        document.getElementById('check-all').checked = all;
    }

    function rowHtml(r) {
        var dirArrow = (TYPE_MAP[r.relation_type] && TYPE_MAP[r.relation_type].is_directed === 0) ? '↔' : '→';
        var typeBadge = '<span class="badge" style="background:' + (r.color || '#999') + '; color:#fff;">'
            + Admin.escapeHtml(r.type_label || r.relation_type) + '</span>';

        var statusBadge = (r.status === 'published')      ? '<span class="badge badge-published">已发布</span>'
                        : (r.status === 'pending_review') ? '<span class="badge badge-pending_review">待审</span>'
                        : (r.status === 'rejected')       ? '<span class="badge badge-rejected">已驳回</span>'
                        : '<span class="badge">' + Admin.escapeHtml(r.status) + '</span>';

        var srcBadge = (r.source === 'ai')      ? '<span class="badge badge-source-ai_realtime">AI</span>'
                     : (r.source === 'manual')  ? '<span class="badge badge-source-manual">人工</span>'
                     : '<span class="badge">' + Admin.escapeHtml(r.source) + '</span>';

        var actBtns = '';
        if (r.status !== 'published') actBtns += '<button class="btn-link btn-row-act" data-id="' + r.id + '" data-act="approve">通过</button> ';
        if (r.status !== 'rejected')  actBtns += '<button class="btn-link btn-row-act" data-id="' + r.id + '" data-act="reject">驳回</button> ';
        actBtns += '<button class="btn-link btn-edit" data-id="' + r.id + '">编辑</button> ';
        actBtns += '<button class="btn-link danger btn-row-act" data-id="' + r.id + '" data-act="delete">删除</button>';

        return '<tr>' +
            '<td><input type="checkbox" class="row-check" data-id="' + r.id + '"' + (state.selected[r.id] ? ' checked' : '') + '></td>' +
            '<td>' + r.id + '</td>' +
            '<td><code>' + Admin.escapeHtml(r.source_keyword) + '</code> ' + dirArrow + ' <code>' + Admin.escapeHtml(r.target_keyword) + '</code> ' + typeBadge + '</td>' +
            '<td style="font-size:13px; color:#555;">' + Admin.escapeHtml(r.description || '') + '</td>' +
            '<td>' + (r.confidence != null ? Number(r.confidence).toFixed(2) : '-') + '</td>' +
            '<td>' + statusBadge + '</td>' +
            '<td>' + srcBadge + '</td>' +
            '<td style="font-size:12px;">' + Admin.escapeHtml(r.created_at || '') + '</td>' +
            '<td>' + actBtns + '</td>' +
        '</tr>';
    }

    function renderBulkBar() {
        var n = Object.keys(state.selected).length;
        var bar = document.getElementById('bulk-bar');
        if (n > 0) {
            bar.style.display = 'block';
            document.getElementById('bulk-count').textContent = n;
        } else {
            bar.style.display = 'none';
        }
    }

    function renderPagination() {
        var totalPages = Math.max(1, Math.ceil(state.total / PAGE_SIZE));
        var html = '';
        html += '<button class="btn btn-secondary"' + (state.page <= 1 ? ' disabled' : '') + ' id="pg-prev">‹ 上一页</button>';
        html += '<span style="color:#666;">第 <strong>' + state.page + '</strong> / ' + totalPages + ' 页 · 共 ' + state.total + ' 条</span>';
        html += '<button class="btn btn-secondary"' + (state.page >= totalPages ? ' disabled' : '') + ' id="pg-next">下一页 ›</button>';
        var pg = document.getElementById('pagination');
        pg.innerHTML = html;
        var prev = document.getElementById('pg-prev');
        var next = document.getElementById('pg-next');
        if (prev) prev.addEventListener('click', function () { if (state.page > 1) { state.page--; load(); } });
        if (next) next.addEventListener('click', function () { if (state.page < totalPages) { state.page++; load(); } });
    }

    // ---- 单条行内动作 ----
    function rowAction(item, action) {
        if (!item) return;
        var verb = action === 'approve' ? '通过' : (action === 'reject' ? '驳回' : '删除');
        Admin.confirmDialog('确定' + verb + '关系 #' + item.id + ' 吗？' + (action === 'delete' ? '（物理删除不可恢复）' : '')).then(function (ok) {
            if (!ok) return;
            Admin.fetchJson(API_URL, { method: 'POST', body: { action: action, ids: [item.id] } }).then(function (r) {
                if (r && r.success) {
                    Admin.showToast(r.message || (verb + '成功'));
                    load();
                } else {
                    Admin.showToast(r && r.message ? r.message : '操作失败', 'error');
                }
            }).catch(function () { Admin.showToast('网络错误', 'error'); });
        });
    }

    // ---- Modal: 编辑 / 新建 ----
    function openEditModal(item) {
        var isNew = item === null;
        var modal = document.getElementById('rel-modal');
        modal.style.display = 'block';

        var typeOpts = TYPES.map(function (t) {
            var sel = (item && item.relation_type === t.type_key) ? ' selected' : '';
            return '<option value="' + t.type_key + '"' + sel + '>' + Admin.escapeHtml(t.label) + ' (' + t.type_key + ')</option>';
        }).join('');

        var statusOpts = '';
        if (!isNew) {
            ['pending_review', 'published', 'rejected'].forEach(function (s) {
                var label = s === 'pending_review' ? '待审核' : (s === 'published' ? '已发布' : '已驳回');
                var sel = (item.status === s) ? ' selected' : '';
                statusOpts += '<option value="' + s + '"' + sel + '>' + label + '</option>';
            });
        }

        modal.innerHTML =
            '<div class="modal-overlay" id="modal-overlay">' +
                '<div class="modal-dialog">' +
                    '<div class="modal-dialog__header">' +
                        '<span>' + (isNew ? '新建关系' : '编辑关系 #' + item.id) + '</span>' +
                        '<button class="modal-dialog__close" id="modal-close">&times;</button>' +
                    '</div>' +
                    '<div class="modal-dialog__body">' +
                        (isNew ? '' :
                            '<div class="flash-message flash-info" style="margin-bottom:12px;">' +
                                '<code>' + Admin.escapeHtml(item.source_keyword) + '</code> → <code>' + Admin.escapeHtml(item.target_keyword) + '</code> · 来源: ' + Admin.escapeHtml(item.source) +
                            '</div>'
                        ) +
                        (isNew ?
                            '<div class="form-row">' +
                                '<div class="form-group" style="flex:1;">' +
                                    '<label>源概念 keyword</label>' +
                                    '<input type="text" id="f-sk" required placeholder="必须已存在">' +
                                '</div>' +
                                '<div class="form-group" style="flex:1;">' +
                                    '<label>目标概念 keyword</label>' +
                                    '<input type="text" id="f-tk" required placeholder="必须已存在">' +
                                '</div>' +
                            '</div>'
                        : '') +
                        '<div class="form-group">' +
                            '<label>关系类型</label>' +
                            '<select id="f-rt">' + typeOpts + '</select>' +
                        '</div>' +
                        '<div class="form-group">' +
                            '<label>描述</label>' +
                            '<textarea id="f-desc" rows="3">' + Admin.escapeHtml(isNew ? '' : (item.description || '')) + '</textarea>' +
                        '</div>' +
                        '<div class="form-row">' +
                            '<div class="form-group" style="flex:1;">' +
                                '<label>置信度（0~1）</label>' +
                                '<input type="number" step="0.01" min="0" max="1" id="f-conf" value="' + (isNew ? '1.00' : Number(item.confidence || 0).toFixed(2)) + '">' +
                            '</div>' +
                            (isNew ?
                                '<div class="form-group" style="flex:1;">' +
                                    '<label>状态</label>' +
                                    '<input type="text" value="published（人工新建默认发布）" disabled>' +
                                '</div>'
                            :
                                '<div class="form-group" style="flex:1;">' +
                                    '<label>状态</label>' +
                                    '<select id="f-status">' + statusOpts + '</select>' +
                                '</div>'
                            ) +
                        '</div>' +
                    '</div>' +
                    '<div class="modal-dialog__footer">' +
                        '<button class="btn btn-secondary" id="modal-cancel">取消</button>' +
                        '<button class="btn btn-primary" id="modal-save">' + (isNew ? '创建' : '保存') + '</button>' +
                    '</div>' +
                '</div>' +
            '</div>';

        document.getElementById('modal-close').addEventListener('click', closeModal);
        document.getElementById('modal-cancel').addEventListener('click', closeModal);
        document.getElementById('modal-overlay').addEventListener('click', function (e) {
            if (e.target.id === 'modal-overlay') closeModal();
        });
        document.getElementById('modal-save').addEventListener('click', function () {
            isNew ? saveCreate() : saveUpdate(item.id);
        });
    }

    function closeModal() {
        var modal = document.getElementById('rel-modal');
        modal.innerHTML = '';
        modal.style.display = 'none';
    }

    function saveCreate() {
        var payload = {
            action: 'create',
            fields: {
                source_keyword: document.getElementById('f-sk').value.trim(),
                target_keyword: document.getElementById('f-tk').value.trim(),
                relation_type:  document.getElementById('f-rt').value,
                description:    document.getElementById('f-desc').value.trim(),
                confidence:     parseFloat(document.getElementById('f-conf').value) || 0,
            }
        };
        if (!payload.fields.source_keyword || !payload.fields.target_keyword) {
            Admin.showToast('源/目标概念不能为空', 'error'); return;
        }
        Admin.fetchJson(API_URL, { method: 'POST', body: payload }).then(function (r) {
            if (r && r.success) {
                Admin.showToast(r.message || '已创建');
                closeModal(); load();
            } else {
                Admin.showToast(r && r.message ? r.message : '创建失败', 'error');
            }
        }).catch(function () { Admin.showToast('网络错误', 'error'); });
    }

    function saveUpdate(id) {
        var payload = {
            action: 'update',
            id: id,
            fields: {
                relation_type: document.getElementById('f-rt').value,
                description:   document.getElementById('f-desc').value.trim(),
                confidence:    parseFloat(document.getElementById('f-conf').value) || 0,
                status:        document.getElementById('f-status').value
            }
        };
        Admin.fetchJson(API_URL, { method: 'POST', body: payload }).then(function (r) {
            if (r && r.success) {
                Admin.showToast(r.message || '已保存');
                closeModal(); load();
            } else {
                Admin.showToast(r && r.message ? r.message : '保存失败', 'error');
            }
        }).catch(function () { Admin.showToast('网络错误', 'error'); });
    }

    // ---- 启动 ----
    load();
})();
</script>

<style>
.status-tab {
    border: 1px solid #d0d7de;
    background: #f6f8fa;
    border-radius: 16px;
    padding: 4px 12px;
    cursor: pointer;
    font-size: 13px;
    color: #444;
}
.status-tab.active {
    background: #1f6feb;
    color: #fff;
    border-color: #1f6feb;
}
.status-tab .cnt {
    display: inline-block;
    background: rgba(0,0,0,.08);
    border-radius: 10px;
    padding: 0 6px;
    margin-left: 4px;
    font-size: 12px;
}
.status-tab.active .cnt { background: rgba(255,255,255,.2); }

.btn-success { background:#2da44e; color:#fff; border:1px solid #2da44e; }
.btn-success:hover { background:#218739; }
.btn-warning { background:#bf8700; color:#fff; border:1px solid #bf8700; }
.btn-warning:hover { background:#9a6d00; }
.btn-danger  { background:#cf222e; color:#fff; border:1px solid #cf222e; }
.btn-danger:hover  { background:#a40e26; }
</style>

<?php page_footer(); ?>
