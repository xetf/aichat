<?php
/**
 * @file admin/pages/users/edit.php
 * @brief 用户详情管理 — 查看/禁用/启用/改角色/重置密码
 */

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

$userId = (int)($_GET['id'] ?? 0);
if ($userId <= 0) {
    flash_set('error', '无效的用户 ID');
    header('Location: list.php');
    exit;
}

page_header('用户管理', 'users');
?>

<div class="page-header">
    <h1>用户详情 #<?php echo $userId; ?></h1>
    <a href="list.php" class="btn btn-secondary">← 返回列表</a>
</div>

<div class="card" id="user-info-card">
    <div class="card-body" id="user-info-body">
        <p style="color:#aaa;text-align:center;padding:40px 0;">加载中...</p>
    </div>
</div>

<div class="card" style="margin-top:16px;">
    <div class="card-header">触发生成的词条</div>
    <div class="card-body" id="triggered-concepts">
        <p style="color:#aaa;">加载中...</p>
    </div>
</div>

<div class="card" style="margin-top:16px;">
    <div class="card-header" style="display:flex;justify-content:space-between;align-items:center;">
        <span>该用户探索过的词条</span>
        <span style="font-size:12px;color:#888;font-weight:normal;">浏览历史去重，按最近时间排序</span>
    </div>
    <div class="card-body" id="explored-concepts">
        <p style="color:#aaa;">加载中...</p>
    </div>
</div>

<div class="card">
    <div class="card-header">操作</div>
    <div class="card-body" id="user-actions-body">
        <div style="display:flex;gap:12px;flex-wrap:wrap;">
            <button class="btn btn-danger btn-sm" id="btn-disable">禁用用户</button>
            <button class="btn btn-secondary btn-sm" id="btn-enable" style="display:none;">启用用户</button>
            <select id="sel-role" style="display:none;">
                <option value="user">普通用户</option>
                <option value="content_admin">内容管理员</option>
                <?php if (ADMIN_IS_SUPER): ?>
                    <option value="super_admin">超级管理员</option>
                <?php endif; ?>
            </select>
            <button class="btn btn-secondary btn-sm" id="btn-change-role" style="display:none;">更改角色</button>
            <input type="password" id="inp-new-password" placeholder="新密码（至少8位）" style="display:none;padding:4px 8px;border:1px solid #d9d9d9;border-radius:4px;width:180px;">
            <button class="btn btn-secondary btn-sm" id="btn-reset-password" style="display:none;">重置密码</button>
        </div>
    </div>
</div>

<script>
(function () {
    var userId = <?php echo $userId; ?>;
    var isSuperAdmin = <?php echo ADMIN_IS_SUPER ? 'true' : 'false'; ?>;
    var userData = null;

    function loadUser() {
        Admin.fetchJson('/api/admin/users.php?id=' + userId)
            .then(function (data) {
                if (!data.success || !data.data.users || data.data.users.length === 0) {
                    document.getElementById('user-info-body').innerHTML = '<p style="color:#ff4d4f;text-align:center;">用户不存在</p>';
                    return;
                }
                userData = data.data.users[0];
                var u = userData;
                var concepts = data.data.triggered_concepts || [];
                var conceptsHtml = concepts.length === 0
                    ? '<p style="color:#aaa;">该用户尚未触发生成过词条</p>'
                    : '<table class="data-table"><thead><tr><th>词条</th><th>触发时间</th><th>触发关键词</th></tr></thead><tbody>' +
                      concepts.map(function (c) {
                          return '<tr><td><strong>' + Admin.escapeHtml(c.keyword) + '</strong></td>' +
                              '<td>' + (c.discovered_at || '-') + '</td>' +
                              '<td>' + Admin.escapeHtml(c.trigger_keyword || '-') + '</td></tr>';
                      }).join('') + '</tbody></table>';
                var infoHtml = '<table class="data-table">' +
                    '<tr><th style="width:120px;">ID</th><td>' + u.id + '</td></tr>' +
                    '<tr><th>用户名</th><td><span id="disp-username">' + Admin.escapeHtml(u.username) + '</span> <a href="#" class="btn-link inline-edit" data-field="username" style="font-size:12px;">编辑</a></td></tr>' +
                    '<tr><th>昵称</th><td><span id="disp-display_name">' + Admin.escapeHtml(u.display_name || '-') + '</span> <a href="#" class="btn-link inline-edit" data-field="display_name" style="font-size:12px;">编辑</a></td></tr>' +
                    '<tr><th>邮箱</th><td><span id="disp-email">' + Admin.escapeHtml(u.email || '-') + '</span> <a href="#" class="btn-link inline-edit" data-field="email" style="font-size:12px;">编辑</a></td></tr>' +
                    '<tr><th>角色</th><td>' + Admin.escapeHtml(u.role) + '</td></tr>' +
                    '<tr><th>状态</th><td>' + (u.status === 'active' ? '<span style="color:#389e0d;">正常</span>' : '<span style="color:#ff4d4f;">已禁用</span>') + '</td></tr>' +
                    '<tr><th>注册时间</th><td>' + (u.created_at || '-') + '</td></tr>' +
                    '<tr><th>最后登录</th><td>' + (u.last_login_at || '-') + '</td></tr>' +
                    '<tr><th>最后心跳</th><td>' + (u.last_heartbeat_at || '-') + '</td></tr>' +
                    '<tr><th>在线状态</th><td>' + (u.is_online == 1
                        ? '<span style="color:#389e0d;">● 在线</span>'
                        : '<span style="color:#d9d9d9;">● 离线</span>') + '</td></tr>' +
                    '</table>';
                document.getElementById('user-info-body').innerHTML = infoHtml;

                document.getElementById('triggered-concepts').innerHTML = conceptsHtml;
                document.getElementById('btn-disable').style.display = u.status === 'active' ? '' : 'none';
                document.getElementById('btn-enable').style.display = u.status === 'disabled' ? '' : 'none';
                var roleSel = document.getElementById('sel-role');
                roleSel.style.display = '';
                roleSel.value = u.role;
                document.getElementById('btn-change-role').style.display = '';
                document.getElementById('inp-new-password').style.display = '';
                document.getElementById('btn-reset-password').style.display = '';
            })
            .catch(function (err) {
                document.getElementById('user-info-body').innerHTML = '<p style="color:#ff4d4f;">加载失败</p>';
            });
    }

    function doAction(action, extra) {
        var body = { user_id: userId, action: action };
        if (extra) Object.assign(body, extra);
        Admin.fetchJson('/api/admin/user_update.php', { method: 'POST', body: body })
            .then(function (data) {
                if (data.success) { Admin.showToast(data.message, 'success'); loadUser(); }
                else { Admin.showToast(data.message || '操作失败', 'error'); }
            })
            .catch(function (err) { Admin.showToast('网络错误', 'error'); });
    }

    // ===== 行内编辑逻辑 =====
    document.getElementById('user-info-body').addEventListener('click', function (e) {
        var link = e.target.closest('.inline-edit');
        if (!link) return;
        e.preventDefault();
        var field = link.getAttribute('data-field');
        var span = document.getElementById('disp-' + field);
        if (!span) return;
        var oldVal = span.textContent;
        if (oldVal === '-') oldVal = '';
        var isEmail = field === 'email';

        var input = document.createElement('input');
        input.type = isEmail ? 'email' : 'text';
        input.value = oldVal;
        input.style.cssText = 'padding:4px 8px;border:1px solid #1677ff;border-radius:4px;font-size:13px;width:200px;';
        input.placeholder = isEmail ? '留空表示清空' : (field === 'username' ? '2-30个字符' : '昵称');

        var saveBtn = document.createElement('button');
        saveBtn.textContent = '保存';
        saveBtn.style.cssText = 'margin-left:6px;padding:4px 10px;font-size:12px;';
        saveBtn.className = 'btn btn-primary btn-sm';

        var cancelBtn = document.createElement('button');
        cancelBtn.textContent = '取消';
        cancelBtn.style.cssText = 'margin-left:4px;padding:4px 10px;font-size:12px;';
        cancelBtn.className = 'btn btn-secondary btn-sm';

        var statusSpan = document.createElement('span');
        statusSpan.style.cssText = 'margin-left:8px;font-size:12px;';

        span.replaceWith(input);
        link.replaceWith(saveBtn);
        saveBtn.after(cancelBtn, statusSpan);

        function restore() {
            input.replaceWith(span);
            saveBtn.replaceWith(link);
            cancelBtn.remove();
            statusSpan.remove();
        }

        cancelBtn.addEventListener('click', restore);

        function doSave() {
            var val = input.value.trim();
            statusSpan.textContent = '保存中...';
            statusSpan.style.color = '#888';

            var body = { user_id: userId, action: 'update_profile' };
            body[field] = val;

            Admin.fetchJson('/api/admin/user_update.php', { method: 'POST', body: body })
                .then(function (data) {
                    if (data.success) {
                        statusSpan.textContent = '已保存';
                        statusSpan.style.color = '#389e0d';
                        span.textContent = val || '-';
                        input.replaceWith(span);
                        saveBtn.replaceWith(link);
                        cancelBtn.remove();
                        setTimeout(function () { statusSpan.remove(); }, 2000);
                    } else {
                        statusSpan.textContent = data.message || '保存失败';
                        statusSpan.style.color = '#ff4d4f';
                    }
                })
                .catch(function () {
                    statusSpan.textContent = '网络错误';
                    statusSpan.style.color = '#ff4d4f';
                });
        }

        saveBtn.addEventListener('click', doSave);
        input.addEventListener('keydown', function (e) { if (e.key === 'Enter') doSave(); if (e.key === 'Escape') restore(); });
        input.focus();
        input.select();
    });

    document.getElementById('btn-disable').addEventListener('click', function () {
        Admin.confirmDialog('确定要禁用该用户吗？').then(function (ok) { if (ok) doAction('disable'); });
    });
    document.getElementById('btn-enable').addEventListener('click', function () {
        doAction('enable');
    });
    document.getElementById('btn-change-role').addEventListener('click', function () {
        var newRole = document.getElementById('sel-role').value;
        Admin.confirmDialog('确定要更改角色为 ' + newRole + ' 吗？').then(function (ok) {
            if (ok) doAction('change_role', { role: newRole });
        });
    });
    document.getElementById('btn-reset-password').addEventListener('click', function () {
        var pwd = document.getElementById('inp-new-password').value;
        if (pwd.length < 8) { Admin.showToast('密码至少8位', 'error'); return; }
        Admin.confirmDialog('确定要重置该用户的密码吗？').then(function (ok) {
            if (ok) { doAction('reset_password', { new_password: pwd }); }
        });
    });

    // ===== 该用户探索过的词条 =====
    function loadExplored() {
        var box = document.getElementById('explored-concepts');
        Admin.fetchJson('/api/admin/user_concepts.php?user_id=' + userId)
            .then(function (data) {
                if (!data.success) {
                    box.innerHTML = '<p style="color:#ff4d4f;">加载失败：' + Admin.escapeHtml(data.message || '') + '</p>';
                    return;
                }
                var list = data.data.concepts || [];
                if (list.length === 0) {
                    box.innerHTML = '<p style="color:#aaa;">该用户尚未探索过任何词条</p>';
                    return;
                }
                var rows = list.map(function (c) {
                    var statusBadge = c.exists_in_nodes
                        ? '<span style="color:#389e0d;">' + Admin.escapeHtml(c.status) + '</span>'
                        : '<span style="color:#ff4d4f;">已删除</span>';
                    var editBtn = c.exists_in_nodes
                        ? '<a href="../concepts/edit.php?keyword=' + encodeURIComponent(c.keyword) + '" class="btn btn-secondary btn-sm" target="_blank">编辑</a>'
                        : '';
                    var deleteBtn = (isSuperAdmin && c.exists_in_nodes)
                        ? '<button class="btn btn-danger btn-sm" data-act="delete_concept" data-kw="' + Admin.escapeHtml(c.keyword) + '">删除</button>'
                        : '';
                    return '<tr>' +
                        '<td style="width:32px;text-align:center;"><input type="checkbox" class="exp-chk" data-kw="' + Admin.escapeHtml(c.keyword) + '" data-exists="' + c.exists_in_nodes + '"></td>' +
                        '<td><strong>' + Admin.escapeHtml(c.keyword) + '</strong></td>' +
                        '<td>' + c.view_count + '</td>' +
                        '<td>' + (c.last_viewed_at || '-') + '</td>' +
                        '<td>' + statusBadge + '</td>' +
                        '<td style="white-space:nowrap;">' +
                            '<button class="btn btn-secondary btn-sm" data-act="remove_history" data-kw="' + Admin.escapeHtml(c.keyword) + '">解除</button> ' +
                            editBtn + ' ' + deleteBtn +
                        '</td></tr>';
                }).join('');

                box.innerHTML =
                    '<p style="margin:0 0 8px;color:#888;font-size:12px;">' +
                    '共 <strong>' + list.length + '</strong> 个词条。' +
                    '<span style="color:#1677ff;">解除关联</span>仅清除该用户的浏览历史；' +
                    (isSuperAdmin ? '<span style="color:#ff4d4f;">彻底删除</span>从全库移除（仅超管）。' : '') + '</p>' +
                    // 批量操作栏
                    '<div id="exp-batch-bar" style="display:none;margin-bottom:8px;padding:8px 12px;background:rgba(22,119,255,0.08);border:1px solid rgba(22,119,255,0.2);border-radius:6px;display:none;align-items:center;gap:10px;flex-wrap:wrap;">' +
                        '<span id="exp-sel-count" style="font-size:13px;color:#1677ff;min-width:60px;"></span>' +
                        '<button class="btn btn-secondary btn-sm" id="exp-btn-batch-remove">批量解除关联</button>' +
                        (isSuperAdmin ? '<button class="btn btn-danger btn-sm" id="exp-btn-batch-delete">批量彻底删除</button>' : '') +
                        '<button class="btn btn-secondary btn-sm" id="exp-btn-deselect" style="margin-left:auto;">取消选择</button>' +
                    '</div>' +
                    '<table class="data-table">' +
                    '<thead><tr>' +
                        '<th style="width:32px;text-align:center;"><input type="checkbox" id="exp-chk-all" title="全选/取消"></th>' +
                        '<th>词条</th><th style="width:70px;">浏览次数</th><th style="width:150px;">最后访问</th><th style="width:90px;">状态</th><th style="width:200px;">操作</th>' +
                    '</tr></thead>' +
                    '<tbody>' + rows + '</tbody></table>';

                // 全选联动
                var chkAll = document.getElementById('exp-chk-all');
                var batchBar = document.getElementById('exp-batch-bar');
                var selCount = document.getElementById('exp-sel-count');

                function updateBatchBar() {
                    var checked = box.querySelectorAll('.exp-chk:checked');
                    if (checked.length > 0) {
                        batchBar.style.display = 'flex';
                        selCount.textContent = '已选 ' + checked.length + ' 个';
                    } else {
                        batchBar.style.display = 'none';
                    }
                    var all = box.querySelectorAll('.exp-chk');
                    chkAll.indeterminate = checked.length > 0 && checked.length < all.length;
                    chkAll.checked = all.length > 0 && checked.length === all.length;
                }

                chkAll.addEventListener('change', function () {
                    box.querySelectorAll('.exp-chk').forEach(function (c) { c.checked = chkAll.checked; });
                    updateBatchBar();
                });
                box.addEventListener('change', function (e) {
                    if (e.target.classList.contains('exp-chk')) updateBatchBar();
                });

                document.getElementById('exp-btn-deselect').addEventListener('click', function () {
                    box.querySelectorAll('.exp-chk').forEach(function (c) { c.checked = false; });
                    chkAll.checked = false;
                    chkAll.indeterminate = false;
                    updateBatchBar();
                });

                function getSelectedKeywords() {
                    return Array.from(box.querySelectorAll('.exp-chk:checked')).map(function (c) { return c.getAttribute('data-kw'); });
                }

                function doBatchAction(action) {
                    var kws = getSelectedKeywords();
                    if (!kws.length) return;
                    var msg = action === 'remove_history'
                        ? '确定批量解除这 ' + kws.length + ' 个词条与该用户的关联吗？\n（仅清浏览历史，概念本体保留）'
                        : '⚠️ 确定从全库彻底删除这 ' + kws.length + ' 个概念吗？\n（影响所有用户，不可恢复）';
                    Admin.confirmDialog(msg).then(function (ok) {
                        if (!ok) return;
                        Admin.fetchJson('/api/admin/user_concepts.php', {
                            method: 'POST',
                            body: { user_id: userId, action: action, keywords: kws }
                        }).then(function (data) {
                            if (data.success) { Admin.showToast(data.message, 'success'); loadExplored(); }
                            else { Admin.showToast(data.message || '操作失败', 'error'); }
                        }).catch(function () { Admin.showToast('网络错误', 'error'); });
                    });
                }

                document.getElementById('exp-btn-batch-remove').addEventListener('click', function () { doBatchAction('remove_history'); });
                if (isSuperAdmin) {
                    document.getElementById('exp-btn-batch-delete').addEventListener('click', function () { doBatchAction('delete_concept'); });
                }
            })
            .catch(function () {
                box.innerHTML = '<p style="color:#ff4d4f;">网络错误</p>';
            });
    }

    document.getElementById('explored-concepts').addEventListener('click', function (e) {
        var btn = e.target.closest('button[data-act]');
        if (!btn) return;
        var action = btn.getAttribute('data-act');
        var kw = btn.getAttribute('data-kw');
        if (!kw) return;

        var msg = action === 'remove_history'
            ? '确定要解除「' + kw + '」与该用户的关联吗？\n（仅清浏览历史，概念本体保留）'
            : '⚠️ 确定要从全库彻底删除概念「' + kw + '」吗？\n（影响所有用户，不可恢复）';

        Admin.confirmDialog(msg).then(function (ok) {
            if (!ok) return;
            Admin.fetchJson('/api/admin/user_concepts.php', {
                method: 'POST',
                body: { user_id: userId, action: action, keywords: [kw] }
            }).then(function (data) {
                if (data.success) {
                    Admin.showToast(data.message, 'success');
                    loadExplored();
                } else {
                    Admin.showToast(data.message || '操作失败', 'error');
                }
            }).catch(function () {
                Admin.showToast('网络错误', 'error');
            });
        });
    });

    loadUser();
    loadExplored();
})();
</script>

<?php page_footer(); ?>
