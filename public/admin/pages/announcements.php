<?php
/**
 * @file admin/pages/announcements.php
 * @brief 公告管理 — 新增/编辑/删除系统公告
 */

require_once dirname(__DIR__) . '/includes/bootstrap.php';
require_once dirname(__DIR__) . '/includes/layout.php';

page_header('公告管理', 'announcements');
?>

<div class="page-header">
    <h1>公告管理</h1>
    <button class="btn btn-primary" id="btn-add">+ 新建公告</button>
</div>

<!-- Tab 切换 -->
<div style="display:flex;gap:0;margin-bottom:16px;border-bottom:2px solid #303050;">
    <button class="ann-tab" data-platform="pc"
        style="padding:8px 24px;background:none;border:none;border-bottom:2px solid #1677ff;margin-bottom:-2px;color:#1677ff;font-size:14px;cursor:pointer;font-weight:600;">
        🖥 桌面端公告
    </button>
    <button class="ann-tab" data-platform="mobile"
        style="padding:8px 24px;background:none;border:none;border-bottom:2px solid transparent;margin-bottom:-2px;color:#888;font-size:14px;cursor:pointer;">
        📱 移动端公告
    </button>
</div>

<div class="card" id="form-card" style="display:none;">
    <div class="card-header" id="form-title">新建公告</div>
    <div class="card-body">
        <input type="hidden" id="ann-id">
        <input type="hidden" id="ann-platform" value="pc">
        <div class="form-group">
            <label>标题</label>
            <input type="text" id="ann-title" placeholder="公告标题" maxlength="100">
        </div>
        <div class="form-group">
            <label>正文</label>
            <textarea id="ann-content" rows="5" placeholder="公告正文（支持换行）" style="width:100%;resize:vertical;" maxlength="2000"></textarea>
            <div class="hint" style="font-size:12px;color:#888;"><span id="char-count">0</span> / 2000</div>
        </div>
        <div class="form-group">
            <label style="display:flex;align-items:center;gap:8px;cursor:pointer;font-weight:400;">
                <input type="checkbox" id="ann-active" checked> 发布（取消勾选则保存为草稿）
            </label>
        </div>
        <div class="form-actions">
            <button class="btn btn-primary" id="btn-save">保存</button>
            <button class="btn btn-secondary" id="btn-cancel">取消</button>
            <span id="form-status" style="font-size:13px;color:#888;margin-left:8px;"></span>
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
    var currentPlatform = 'pc';

    // Tab 切换
    document.querySelectorAll('.ann-tab').forEach(function (tab) {
        tab.addEventListener('click', function () {
            document.querySelectorAll('.ann-tab').forEach(function (t) {
                t.style.borderBottomColor = 'transparent';
                t.style.color = '#888';
                t.style.fontWeight = '400';
            });
            this.style.borderBottomColor = '#1677ff';
            this.style.color = '#1677ff';
            this.style.fontWeight = '600';
            currentPlatform = this.getAttribute('data-platform');
            hideForm();
            loadList();
        });
    });

    function loadList() {
        Admin.fetchJson('/api/admin/announcements.php?platform=' + currentPlatform)
            .then(function (data) {
                if (!data.success) { container.innerHTML = '<p style="color:#ff4d4f;">加载失败</p>'; return; }
                var list = data.data.announcements || [];
                var label = currentPlatform === 'mobile' ? '移动端' : '桌面端';
                if (list.length === 0) {
                    container.innerHTML = '<p style="color:#aaa;text-align:center;padding:40px 0;">暂无' + label + '公告，点击上方按钮创建。</p>';
                    return;
                }
                var html = '<table class="data-table"><thead><tr><th>标题</th><th>状态</th><th>创建时间</th><th>更新时间</th><th>操作</th></tr></thead><tbody>';
                list.forEach(function (a) {
                    var badge = a.is_active == 1
                        ? '<span class="badge badge-published">发布中</span>'
                        : '<span class="badge badge-archived">草稿</span>';
                    html += '<tr>' +
                        '<td><strong>' + Admin.escapeHtml(a.title) + '</strong></td>' +
                        '<td>' + badge + '</td>' +
                        '<td style="font-size:12px;color:#888;">' + (a.created_at || '-') + '</td>' +
                        '<td style="font-size:12px;color:#888;">' + (a.updated_at || '-') + '</td>' +
                        '<td style="white-space:nowrap;">' +
                        '<button class="btn-link" data-action="edit" data-id="' + a.id + '">编辑</button>' +
                        '<button class="btn-link danger" data-action="delete" data-id="' + a.id + '">删除</button>' +
                        '</td></tr>';
                });
                html += '</tbody></table>';
                container.innerHTML = html;
            });
    }

    function showForm(data) {
        data = data || {};
        editingId = data.id || null;
        document.getElementById('form-title').textContent = editingId ? '编辑公告' : '新建' + (currentPlatform === 'mobile' ? '移动端' : '桌面端') + '公告';
        document.getElementById('ann-id').value = editingId || '';
        document.getElementById('ann-platform').value = data.platform || currentPlatform;
        document.getElementById('ann-title').value = data.title || '';
        document.getElementById('ann-content').value = data.content || '';
        document.getElementById('ann-active').checked = editingId ? (data.is_active != 0) : true;
        document.getElementById('form-status').textContent = '';
        document.getElementById('char-count').textContent = (data.content || '').length;
        formCard.style.display = '';
        formCard.scrollIntoView({ behavior: 'smooth' });
    }

    function hideForm() {
        formCard.style.display = 'none';
        editingId = null;
    }

    document.getElementById('ann-content').addEventListener('input', function () {
        document.getElementById('char-count').textContent = this.value.length;
    });

    document.getElementById('btn-add').addEventListener('click', function () { showForm(); });
    document.getElementById('btn-cancel').addEventListener('click', hideForm);

    document.getElementById('btn-save').addEventListener('click', function () {
        var payload = {
            title: document.getElementById('ann-title').value.trim(),
            content: document.getElementById('ann-content').value.trim(),
            is_active: document.getElementById('ann-active').checked ? 1 : 0,
            platform: document.getElementById('ann-platform').value || currentPlatform,
        };
        if (!payload.title) { Admin.showToast('标题不能为空', 'error'); return; }

        var status = document.getElementById('form-status');
        status.textContent = '保存中...';
        status.style.color = '#888';

        var method = editingId ? 'PUT' : 'POST';
        if (editingId) payload.id = editingId;

        Admin.fetchJson('/api/admin/announcements.php', { method: method, body: payload })
            .then(function (resp) {
                if (resp.success) {
                    status.textContent = resp.message || '保存成功';
                    status.style.color = '#389e0d';
                    hideForm();
                    loadList();
                    Admin.showToast(resp.message || '保存成功', 'success');
                } else {
                    status.textContent = resp.message || '保存失败';
                    status.style.color = '#ff4d4f';
                }
            })
            .catch(function () { status.textContent = '网络错误'; status.style.color = '#ff4d4f'; });
    });

    container.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-action]');
        if (!btn) return;
        var action = btn.getAttribute('data-action');
        var id = parseInt(btn.getAttribute('data-id'));

        if (action === 'edit') {
            Admin.fetchJson('/api/admin/announcements.php?platform=' + currentPlatform)
                .then(function (data) {
                    if (!data.success) return;
                    var found = (data.data.announcements || []).find(function (a) { return a.id == id; });
                    if (found) showForm(found);
                });
        } else if (action === 'delete') {
            Admin.confirmDialog('确定删除此公告？').then(function (ok) {
                if (!ok) return;
                Admin.fetchJson('/api/admin/announcements.php?id=' + id, { method: 'DELETE' })
                    .then(function (resp) {
                        if (resp.success) { Admin.showToast('已删除', 'success'); loadList(); }
                        else { Admin.showToast(resp.message || '删除失败', 'error'); }
                    });
            });
        }
    });

    loadList();
})();
</script>

<?php page_footer(); ?>
