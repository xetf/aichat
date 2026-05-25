<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/graph_tabs.php';
require_once ADMIN_ROOT . '/api/classes/ConceptRelationRepository.php';

$repo = new ConceptRelationRepository();
$types = $repo->listTypes(false);

page_header('关系类型字典', 'graph');
render_graph_tabs('types');
?>

<div class="page-header">
    <h1>关系类型字典</h1>
    <button class="btn btn-primary" id="btn-new-type">
        <span style="font-size:16px; line-height:1;">+</span> 新建类型
    </button>
</div>

<div class="flash-message flash-info" style="margin-bottom:20px;">
    <strong>说明：</strong>
    关系类型是概念图谱里"两概念之间关系"的分类标签。AI 在生成关系时只能从启用的类型中选择。
    禁用某类型后，AI 不会再生成此类关系，但已有关系不受影响。删除需先清除所有引用。
</div>

<div class="card">
    <table class="data-table">
        <thead>
            <tr>
                <th style="width:140px;">key</th>
                <th>名称</th>
                <th style="width:80px;">方向</th>
                <th style="width:140px;">颜色</th>
                <th style="width:100px;">线型</th>
                <th style="width:70px;">排序</th>
                <th style="width:80px;">启用</th>
                <th style="width:140px;">操作</th>
            </tr>
        </thead>
        <tbody id="types-tbody">
            <?php if (empty($types)): ?>
                <tr class="empty-row"><td colspan="8">暂无关系类型</td></tr>
            <?php else: ?>
                <?php foreach ($types as $t): ?>
                    <?php $isBuiltin = ConceptRelationRepository::isBuiltinType($t['type_key']); ?>
                    <tr data-type-key="<?php echo htmlspecialchars($t['type_key']); ?>">
                        <td><code><?php echo htmlspecialchars($t['type_key']); ?></code></td>
                        <td>
                            <strong><?php echo htmlspecialchars($t['label']); ?></strong>
                            <?php if ($isBuiltin): ?>
                                <span class="badge badge-role" style="margin-left:6px;" title="内置种子类型，不可删除">内置</span>
                            <?php endif; ?>
                            <?php if (!empty($t['description'])): ?>
                                <div style="font-size:12px; color:#999; margin-top:2px;"><?php echo htmlspecialchars($t['description']); ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ((int)$t['is_directed'] === 1): ?>
                                <span class="badge badge-source-manual">有向</span>
                            <?php else: ?>
                                <span class="badge badge-source-ai_realtime">无向</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="color-swatch-row">
                                <span class="color-swatch" style="background:<?php echo htmlspecialchars($t['color']); ?>"></span>
                                <?php echo htmlspecialchars($t['color']); ?>
                            </div>
                        </td>
                        <td>
                            <span class="line-preview line-preview--<?php echo htmlspecialchars($t['line_style']); ?>"></span>
                            <span style="font-size:12px; color:#888; margin-left:6px;"><?php echo htmlspecialchars($t['line_style']); ?></span>
                        </td>
                        <td><?php echo (int)$t['sort_order']; ?></td>
                        <td>
                            <label class="toggle-switch">
                                <input type="checkbox"
                                       class="toggle-enabled"
                                       data-type-key="<?php echo htmlspecialchars($t['type_key']); ?>"
                                       <?php echo ((int)$t['enabled'] === 1) ? 'checked' : ''; ?>>
                                <span class="toggle-slider"></span>
                            </label>
                        </td>
                        <td>
                            <button class="btn-link btn-edit"
                                    data-type='<?php echo htmlspecialchars(json_encode($t, JSON_UNESCAPED_UNICODE), ENT_QUOTES); ?>'>编辑</button>
                            <?php if ($isBuiltin): ?>
                                <button class="btn-link danger" disabled
                                        style="opacity:.4; cursor:not-allowed;"
                                        title="内置种子类型不可删除">删除</button>
                            <?php else: ?>
                                <button class="btn-link danger btn-delete"
                                        data-type-key="<?php echo htmlspecialchars($t['type_key']); ?>"
                                        data-type-label="<?php echo htmlspecialchars($t['label']); ?>">删除</button>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<!-- 编辑 / 新建 弹窗 -->
<div id="type-modal" style="display:none;"></div>

<script>
(function () {
    'use strict';

    var API_URL = '/api/admin/relation_types.php';
    var LINE_STYLES = ['solid', 'dashed', 'dotted'];

    document.getElementById('btn-new-type').addEventListener('click', function () {
        openModal(null);
    });

    // 编辑按钮
    document.querySelectorAll('.btn-edit').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var data = JSON.parse(this.getAttribute('data-type'));
            openModal(data);
        });
    });

    // 删除按钮
    document.querySelectorAll('.btn-delete').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var key = this.getAttribute('data-type-key');
            var label = this.getAttribute('data-type-label');
            Admin.confirmDialog('确定要删除关系类型「' + label + '」吗？若已有关系引用此类型，删除会失败。').then(function (ok) {
                if (!ok) return;
                Admin.fetchJson(API_URL, {
                    method: 'POST',
                    body: { action: 'delete', type_key: key }
                }).then(function (r) {
                    if (r && r.success) {
                        Admin.showToast('已删除');
                        setTimeout(function () { location.reload(); }, 400);
                    } else {
                        Admin.showToast(r && r.message ? r.message : '删除失败', 'error');
                    }
                }).catch(function () {
                    Admin.showToast('网络错误', 'error');
                });
            });
        });
    });

    // 启用/禁用 toggle
    document.querySelectorAll('.toggle-enabled').forEach(function (input) {
        input.addEventListener('change', function () {
            var key = this.getAttribute('data-type-key');
            var checkbox = this;
            Admin.fetchJson(API_URL, {
                method: 'POST',
                body: { action: 'toggle', type_key: key }
            }).then(function (r) {
                if (r && r.success) {
                    Admin.showToast(r.message || '已更新');
                } else {
                    checkbox.checked = !checkbox.checked; // 回滚 UI
                    Admin.showToast(r && r.message ? r.message : '切换失败', 'error');
                }
            }).catch(function () {
                checkbox.checked = !checkbox.checked;
                Admin.showToast('网络错误', 'error');
            });
        });
    });

    function openModal(existing) {
        var isEdit = existing !== null;
        var modal = document.getElementById('type-modal');
        modal.style.display = 'block';

        var keyField = isEdit
            ? '<input type="text" id="f-type_key" value="' + Admin.escapeHtml(existing.type_key) + '" readonly>'
            : '<input type="text" id="f-type_key" placeholder="英文下划线，字母开头，如 evolves_to" required>';

        modal.innerHTML =
            '<div class="modal-overlay" id="modal-overlay">' +
                '<div class="modal-dialog">' +
                    '<div class="modal-dialog__header">' +
                        '<span>' + (isEdit ? '编辑关系类型' : '新建关系类型') + '</span>' +
                        '<button class="modal-dialog__close" id="modal-close">&times;</button>' +
                    '</div>' +
                    '<div class="modal-dialog__body">' +
                        '<div class="form-group">' +
                            '<label>type_key <span class="hint">(必填，主键，创建后不可改)</span></label>' +
                            keyField +
                        '</div>' +
                        '<div class="form-group">' +
                            '<label>显示名称 <span class="hint">(中文，如 "发展为")</span></label>' +
                            '<input type="text" id="f-label" value="' + Admin.escapeHtml(existing ? existing.label : '') + '" required>' +
                        '</div>' +
                        '<div class="form-group">' +
                            '<label>描述 <span class="hint">(可选，供管理员参考和 AI prompt 使用)</span></label>' +
                            '<textarea id="f-description" rows="2">' + Admin.escapeHtml(existing ? (existing.description || '') : '') + '</textarea>' +
                        '</div>' +
                        '<div class="form-row">' +
                            '<div class="form-group" style="flex:1;">' +
                                '<label>方向</label>' +
                                '<select id="f-is_directed">' +
                                    '<option value="1"' + (existing && +existing.is_directed === 1 ? ' selected' : '') + '>有向 (A→B)</option>' +
                                    '<option value="0"' + (existing && +existing.is_directed === 0 ? ' selected' : '') + '>无向 (A↔B)</option>' +
                                '</select>' +
                            '</div>' +
                            '<div class="form-group" style="width:140px;">' +
                                '<label>排序</label>' +
                                '<input type="number" id="f-sort_order" value="' + (existing ? +existing.sort_order : 100) + '">' +
                            '</div>' +
                        '</div>' +
                        '<div class="form-row">' +
                            '<div class="form-group" style="flex:1;">' +
                                '<label>颜色（#RRGGBB）</label>' +
                                '<input type="text" id="f-color" value="' + Admin.escapeHtml(existing ? existing.color : '#999999') + '">' +
                            '</div>' +
                            '<div class="form-group" style="flex:1;">' +
                                '<label>线型</label>' +
                                '<select id="f-line_style">' +
                                    LINE_STYLES.map(function (s) {
                                        var sel = (existing && existing.line_style === s) || (!existing && s === 'solid') ? ' selected' : '';
                                        return '<option value="' + s + '"' + sel + '>' + s + '</option>';
                                    }).join('') +
                                '</select>' +
                            '</div>' +
                        '</div>' +
                        '<div class="form-group">' +
                            '<label>' +
                                '<input type="checkbox" id="f-enabled" ' + (!existing || +existing.enabled === 1 ? 'checked' : '') + '> ' +
                                '启用此类型' +
                            '</label>' +
                        '</div>' +
                    '</div>' +
                    '<div class="modal-dialog__footer">' +
                        '<button class="btn btn-secondary" id="modal-cancel">取消</button>' +
                        '<button class="btn btn-primary" id="modal-save">保存</button>' +
                    '</div>' +
                '</div>' +
            '</div>';

        document.getElementById('modal-close').addEventListener('click', closeModal);
        document.getElementById('modal-cancel').addEventListener('click', closeModal);
        document.getElementById('modal-overlay').addEventListener('click', function (e) {
            if (e.target.id === 'modal-overlay') closeModal();
        });
        document.getElementById('modal-save').addEventListener('click', function () { saveType(isEdit); });
    }

    function closeModal() {
        var modal = document.getElementById('type-modal');
        modal.innerHTML = '';
        modal.style.display = 'none';
    }

    function saveType(isEdit) {
        var payload = {
            action: 'save',
            type_key: document.getElementById('f-type_key').value.trim(),
            label: document.getElementById('f-label').value.trim(),
            description: document.getElementById('f-description').value.trim(),
            is_directed: document.getElementById('f-is_directed').value === '1',
            color: document.getElementById('f-color').value.trim(),
            line_style: document.getElementById('f-line_style').value,
            sort_order: parseInt(document.getElementById('f-sort_order').value, 10) || 0,
            enabled: document.getElementById('f-enabled').checked
        };

        if (!payload.type_key) { Admin.showToast('type_key 不能为空', 'error'); return; }
        if (!payload.label) { Admin.showToast('显示名称不能为空', 'error'); return; }

        Admin.fetchJson(API_URL, { method: 'POST', body: payload }).then(function (r) {
            if (r && r.success) {
                Admin.showToast(isEdit ? '已更新' : '已创建');
                setTimeout(function () { location.reload(); }, 400);
            } else {
                Admin.showToast(r && r.message ? r.message : '保存失败', 'error');
            }
        }).catch(function () {
            Admin.showToast('网络错误', 'error');
        });
    }
})();
</script>

<?php page_footer(); ?>
