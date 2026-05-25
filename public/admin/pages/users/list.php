<?php
/**
 * @file admin/pages/users/list.php
 * @brief 用户管理列表 — JS fetch 调用已有 api/admin/users.php，支持批量操作
 */

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

page_header('用户管理', 'users');
?>

<div class="page-header">
    <h1>用户管理</h1>
    <button class="btn btn-primary" id="btn-show-create-user">+ 添加用户</button>
</div>

<div class="card" id="create-user-card" style="display:none;">
    <div class="card-header">添加用户</div>
    <div class="card-body">
        <div class="form-row">
            <div class="form-group" style="flex:1;">
                <label>用户名 <span class="hint">必填，登录用</span></label>
                <input type="text" id="create-username" maxlength="50" autocomplete="off">
            </div>
            <div class="form-group" style="flex:1;">
                <label>昵称 <span class="hint">不填则使用用户名</span></label>
                <input type="text" id="create-display-name" maxlength="50" autocomplete="off">
            </div>
        </div>
        <div class="form-row">
            <div class="form-group" style="flex:1;">
                <label>邮箱 <span class="hint">可选</span></label>
                <input type="email" id="create-email" maxlength="120" autocomplete="off">
            </div>
            <div class="form-group" style="flex:1;">
                <label>角色</label>
                <select id="create-role">
                    <option value="user">普通用户</option>
                    <option value="content_admin">内容管理员</option>
                    <option value="super_admin">超级管理员</option>
                </select>
            </div>
        </div>
        <div class="form-group">
            <label>初始密码 <span class="hint">至少 8 位</span></label>
            <input type="password" id="create-password" autocomplete="new-password">
        </div>
        <div class="form-actions">
            <button class="btn btn-primary" id="btn-create-user">创建用户</button>
            <button class="btn btn-secondary" id="btn-cancel-create-user">取消</button>
            <span id="create-user-status" style="font-size:13px;color:#888;"></span>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-body">
        <div class="filters-bar">
            <select id="filter-role">
                <option value="">全部角色</option>
                <option value="user">普通用户</option>
                <option value="content_admin">内容管理员</option>
                <option value="super_admin">超级管理员</option>
            </select>
            <select id="filter-status">
                <option value="">全部状态</option>
                <option value="active">正常</option>
                <option value="disabled">已禁用</option>
            </select>
            <input type="search" id="filter-search" placeholder="搜索用户名/邮箱...">
            <button class="btn btn-secondary btn-sm" id="btn-filter">筛选</button>
        </div>

        <div id="batch-bar" style="display:none;justify-content:space-between;align-items:center;background:#f0f5ff;border:1px solid #adc6ff;border-radius:6px;padding:8px 16px;margin-bottom:12px;">
            <span style="font-size:13px;color:#1d39c4;">已选 <strong id="batch-count">0</strong> 项</span>
            <div style="display:flex;gap:8px;align-items:center;">
                <select id="batch-action" style="padding:4px 8px;font-size:13px;border:1px solid #d9d9d9;border-radius:4px;">
                    <option value="">-- 批量操作 --</option>
                    <option value="ban">封禁</option>
                    <option value="unban">启用</option>
                    <option value="rename">随机改名</option>
                    <option value="delete">删除</option>
                </select>
                <input type="text" id="batch-rename-prefix" placeholder="前缀（改名时需填）" style="display:none;padding:4px 8px;font-size:13px;border:1px solid #d9d9d9;border-radius:4px;width:160px;" maxlength="20">
                <button class="btn btn-primary btn-sm" id="batch-apply">执行</button>
            </div>
        </div>

        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:40px;"><input type="checkbox" id="select-all" title="全选"></th>
                    <th>ID</th>
                    <th>用户名</th>
                    <th>邮箱</th>
                    <th>角色</th>
                    <th>状态</th>
                    <th>在线</th>
                    <th>注册时间</th>
                    <th>最后登录</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody id="users-tbody">
                <tr class="empty-row"><td colspan="10">加载中...</td></tr>
            </tbody>
        </table>

        <div class="pagination" id="users-pagination"></div>
    </div>
</div>

<script>
(function () {
    var tbody = document.getElementById('users-tbody');
    var pagination = document.getElementById('users-pagination');
    var currentPage = 1;
    var createCard = document.getElementById('create-user-card');
    var createStatus = document.getElementById('create-user-status');

    function relativeTime(ts) {
        if (!ts) return '-';
        var diff = Date.now() - new Date(ts.replace(' ', 'T')).getTime();
        var s = Math.floor(diff / 1000);
        if (s < 60) return '刚刚';
        var m = Math.floor(s / 60);
        if (m < 60) return m + '分钟前';
        var h = Math.floor(m / 60);
        if (h < 24) return h + '小时前';
        var d = Math.floor(h / 24);
        if (d < 30) return d + '天前';
        return ts.slice(0, 10);
    }

    function loadUsers(page) {
        page = page || 1;
        currentPage = page;
        tbody.innerHTML = '<tr class="empty-row"><td colspan="10">加载中...</td></tr>';

        var params = new URLSearchParams({
            page: page,
            limit: 20,
            role: document.getElementById('filter-role').value,
            status: document.getElementById('filter-status').value,
            search: document.getElementById('filter-search').value.trim(),
        });

        Admin.fetchJson('/api/admin/users.php?' + params.toString())
            .then(function (data) {
                if (!data.success) { Admin.showToast(data.message, 'error'); return; }
                var d = data.data;
                var users = d.users || [];
                if (users.length === 0) {
                    tbody.innerHTML = '<tr class="empty-row"><td colspan="10">暂无用户</td></tr>';
                } else {
                    tbody.innerHTML = users.map(function (u) {
                        var roleBadge = (u.role === 'super_admin')
                            ? '<span class="badge badge-role-super_admin">' + Admin.escapeHtml(u.role) + '</span>'
                            : '<span class="badge badge-role">' + Admin.escapeHtml(u.role) + '</span>';
                        var statusBadge = u.status === 'active'
                            ? '<span style="color:#389e0d;">正常</span>'
                            : '<span style="color:#ff4d4f;">已禁用</span>';
                        var onlineHtml = u.is_online == 1
                            ? '<span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#389e0d;margin-right:4px;"></span>'
                            : '<span style="display:inline-block;width:8px;height:8px;border-radius:50%;background:#d9d9d9;margin-right:4px;"></span>';
                        onlineHtml += '<span style="font-size:12px;">' + relativeTime(u.last_heartbeat_at) + '</span>';
                        return '<tr>' +
                            '<td><input type="checkbox" class="row-check" value="' + u.id + '"></td>' +
                            '<td>' + u.id + '</td>' +
                            '<td><strong>' + Admin.escapeHtml(u.display_name || u.username) + '</strong><br><span style="font-size:11px;color:#888;">@' + Admin.escapeHtml(u.username) + '</span></td>' +
                            '<td>' + Admin.escapeHtml(u.email || '-') + '</td>' +
                            '<td>' + roleBadge + '</td>' +
                            '<td>' + statusBadge + '</td>' +
                            '<td>' + onlineHtml + '</td>' +
                            '<td style="font-size:12px;">' + (u.created_at || '-') + '</td>' +
                            '<td style="font-size:12px;">' + (u.last_login_at || '-') + '</td>' +
                            '<td><a href="edit.php?id=' + u.id + '" class="btn-link">管理</a></td>' +
                            '</tr>';
                    }).join('');
                }

                var totalPages = Math.ceil(d.total / d.limit) || 1;
                var html = '';
                if (currentPage > 1) {
                    html += '<button onclick="window._loadUsers(' + (currentPage - 1) + ')">上一页</button>';
                }
                html += '<span class="pagination-info">第 ' + currentPage + ' / ' + totalPages + ' 页 (共 ' + d.total + ' 条)</span>';
                if (currentPage < totalPages) {
                    html += '<button onclick="window._loadUsers(' + (currentPage + 1) + ')">下一页</button>';
                }
                pagination.innerHTML = html;
            })
            .catch(function (err) {
                tbody.innerHTML = '<tr class="empty-row"><td colspan="10">加载失败: ' + err.message + '</td></tr>';
            });
    }

    window._loadUsers = loadUsers;

    function setCreateStatus(text, ok) {
        createStatus.textContent = text || '';
        createStatus.style.color = ok ? '#389e0d' : '#ff4d4f';
    }

    function clearCreateForm() {
        document.getElementById('create-username').value = '';
        document.getElementById('create-display-name').value = '';
        document.getElementById('create-email').value = '';
        document.getElementById('create-role').value = 'user';
        document.getElementById('create-password').value = '';
        setCreateStatus('', true);
    }

    function createUser() {
        var payload = {
            username: document.getElementById('create-username').value.trim(),
            display_name: document.getElementById('create-display-name').value.trim(),
            email: document.getElementById('create-email').value.trim(),
            role: document.getElementById('create-role').value,
            password: document.getElementById('create-password').value
        };

        if (!payload.username) { setCreateStatus('请输入用户名', false); return; }
        if (!payload.password || payload.password.length < 8) { setCreateStatus('初始密码至少 8 位', false); return; }

        setCreateStatus('创建中...', true);
        Admin.fetchJson('/api/admin/users.php', { method: 'POST', body: payload })
            .then(function (resp) {
                if (resp.success) {
                    Admin.showToast('用户创建成功', 'success');
                    clearCreateForm();
                    createCard.style.display = 'none';
                    loadUsers(1);
                } else {
                    setCreateStatus(resp.message || '创建失败', false);
                }
            })
            .catch(function () {
                setCreateStatus('网络错误', false);
            });
    }

    // ===== 批量操作逻辑 =====
    var selectAll = document.getElementById('select-all');
    var batchBar = document.getElementById('batch-bar');
    var batchCount = document.getElementById('batch-count');
    var batchApply = document.getElementById('batch-apply');
    var batchAction = document.getElementById('batch-action');
    var renamePrefix = document.getElementById('batch-rename-prefix');

    function getChecked() { return document.querySelectorAll('.row-check:checked'); }
    function isAllChecked() {
        var all = document.querySelectorAll('.row-check');
        var checked = getChecked();
        return all.length > 0 && checked.length === all.length;
    }
    function updateBatchBar() {
        var n = getChecked().length;
        batchBar.style.display = n > 0 ? 'flex' : 'none';
        batchCount.textContent = n;
        selectAll.indeterminate = n > 0 && !isAllChecked();
        var a = batchAction.value;
        renamePrefix.style.display = (a === 'rename') ? '' : 'none';
    }

    selectAll.addEventListener('change', function () {
        document.querySelectorAll('.row-check').forEach(function (cb) { cb.checked = selectAll.checked; });
        updateBatchBar();
    });

    tbody.addEventListener('change', function (e) {
        if (e.target.classList.contains('row-check')) {
            selectAll.checked = isAllChecked();
            updateBatchBar();
        }
    });

    batchAction.addEventListener('change', function () {
        renamePrefix.style.display = this.value === 'rename' ? '' : 'none';
    });

    batchApply.addEventListener('click', function () {
        var actionVal = batchAction.value;
        if (!actionVal) { Admin.showToast('请选择要执行的操作', 'error'); return; }

        var checked = getChecked();
        if (checked.length === 0) { Admin.showToast('请先勾选用户', 'error'); return; }

        var userIds = [];
        checked.forEach(function (cb) { userIds.push(parseInt(cb.value)); });

        var body = { action: actionVal, user_ids: userIds };

        if (actionVal === 'rename') {
            var prefix = renamePrefix.value.trim();
            if (!prefix) { Admin.showToast('请输入改名前缀', 'error'); return; }
            body.prefix = prefix;
        }

        var labels = {
            ban: '确定封禁 ' + userIds.length + ' 个用户？',
            unban: '确定启用 ' + userIds.length + ' 个用户？',
            delete: '确定删除 ' + userIds.length + ' 个用户及其所有关联数据？此操作不可恢复。',
            rename: '确定将 ' + userIds.length + ' 个用户的昵称改为「' + (body.prefix || '') + '_随机码」？'
        };

        Admin.confirmDialog(labels[actionVal] || '确定执行此操作？').then(function (ok) {
            if (!ok) return;
            Admin.fetchJson('/api/admin/users_batch.php', { method: 'POST', body: body })
                .then(function (resp) {
                    if (resp.success) {
                        Admin.showToast(resp.message, 'success');
                        setTimeout(function () { loadUsers(currentPage); }, 600);
                    } else {
                        Admin.showToast(resp.message || '操作失败', 'error');
                    }
                }).catch(function () { Admin.showToast('网络错误', 'error'); });
        });
    });

    updateBatchBar();

    document.getElementById('btn-show-create-user').addEventListener('click', function () {
        createCard.style.display = createCard.style.display === 'none' ? '' : 'none';
        if (createCard.style.display !== 'none') {
            document.getElementById('create-username').focus();
        }
    });
    document.getElementById('btn-cancel-create-user').addEventListener('click', function () {
        clearCreateForm();
        createCard.style.display = 'none';
    });
    document.getElementById('btn-create-user').addEventListener('click', createUser);
    document.getElementById('btn-filter').addEventListener('click', function () { loadUsers(1); });
    loadUsers(1);
})();
</script>

<?php page_footer(); ?>
