<?php
/**
 * @file admin/pages/concepts/list.php
 * @brief 概念管理列表 — 筛选/分页/状态徽章/操作按钮
 */

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once ADMIN_ROOT . '/api/classes/ConceptRepository.php';

$conceptRepo = new ConceptRepository();

$filters = [
    'status' => $_GET['status'] ?? '',
    'source' => $_GET['source'] ?? '',
    'search' => trim($_GET['search'] ?? ''),
];
$page = max(1, (int)($_GET['page'] ?? 1));
$limit = 20;

$data = $conceptRepo->listConcepts($filters, $page, $limit);
$concepts = $data['concepts'];
$total = $data['total'];
$totalPages = max(1, (int)ceil($total / $limit));

page_header('概念管理', 'concepts');
?>

<div class="page-header">
    <h1>概念管理</h1>
    <a href="/admin/pages/concepts/edit.php" class="btn btn-primary">+ 新建概念</a>
</div>

<div class="card">
    <div class="card-body">
        <form class="filters-bar" method="get">
            <select name="status">
                <option value="">全部状态</option>
                <option value="draft" <?php echo $filters['status']==='draft'?'selected':''; ?>>草稿</option>
                <option value="pending_review" <?php echo $filters['status']==='pending_review'?'selected':''; ?>>待审核</option>
                <option value="published" <?php echo $filters['status']==='published'?'selected':''; ?>>已发布</option>
                <option value="archived" <?php echo $filters['status']==='archived'?'selected':''; ?>>已归档</option>
                <option value="rejected" <?php echo $filters['status']==='rejected'?'selected':''; ?>>已驳回</option>
            </select>
            <select name="source">
                <option value="">全部来源</option>
                <option value="manual" <?php echo $filters['source']==='manual'?'selected':''; ?>>人工</option>
                <option value="ai_realtime" <?php echo $filters['source']==='ai_realtime'?'selected':''; ?>>AI实时</option>
            </select>
            <input type="search" name="search" placeholder="搜索概念..." value="<?php echo htmlspecialchars($filters['search']); ?>">
            <button type="submit" class="btn btn-secondary btn-sm">筛选</button>
            <?php if ($filters['status'] || $filters['source'] || $filters['search']): ?>
                <a href="list.php" class="btn-link">清除</a>
            <?php endif; ?>
        </form>

        <div class="batch-bar" id="batch-bar" style="display:none;">
            <span id="batch-count">已选 0 项</span>
            <select id="batch-status">
                <option value="">批量改状态...</option>
                <option value="published">设为已发布</option>
                <option value="draft">设为草稿</option>
                <option value="pending_review">设为待审核</option>
                <option value="archived">设为已归档</option>
                <option value="rejected">设为已驳回</option>
            </select>
            <button class="btn btn-primary btn-sm" id="batch-status-btn">执行</button>
            <button class="btn btn-sm" style="background:#ff4d4f;color:#fff;border:none;" id="batch-delete-btn">批量删除</button>
            <button class="btn btn-secondary btn-sm" id="batch-cancel-btn">取消选择</button>
        </div>

        <table class="data-table">
            <thead>
                <tr>
                    <th style="width:36px;"><input type="checkbox" id="select-all" title="全选"></th>
                    <th>概念名称</th>
                    <th>状态</th>
                    <th>来源</th>
                    <th>第一发现者</th>
                    <th>难度</th>
                    <th>更新时间</th>
                    <th>操作</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($concepts)): ?>
                    <tr class="empty-row"><td colspan="8">暂无概念数据</td></tr>
                <?php else: ?>
                    <?php foreach ($concepts as $c): ?>
                        <tr>
                            <td><input type="checkbox" class="row-check" value="<?php echo htmlspecialchars($c['keyword']); ?>"></td>
                            <td><strong><?php echo htmlspecialchars($c['keyword']); ?></strong></td>
                            <td><span class="badge badge-<?php echo $c['status']; ?>"><?php echo $c['status']; ?></span></td>
                            <td><span class="badge badge-source-<?php echo $c['source']; ?>"><?php echo $c['source']; ?></span></td>
                            <td><?php echo htmlspecialchars($c['discoverer_name'] ?? ($c['discoverer_id'] ? '用户#' . $c['discoverer_id'] : '-')); ?></td>
                            <td><?php echo htmlspecialchars($c['difficulty'] ?? '-'); ?></td>
                            <td><?php echo htmlspecialchars($c['updated_at'] ?? '-'); ?></td>
                            <td>
                                <a href="edit.php?keyword=<?php echo urlencode($c['keyword']); ?>" class="btn-link">编辑</a>
                                <a href="/?keyword=<?php echo urlencode($c['keyword']); ?>" target="_blank" class="btn-link">预览</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>

        <?php if ($totalPages > 1): ?>
        <div class="pagination">
            <?php if ($page > 1): ?>
                <button onclick="location.href='?page=<?php echo $page-1; ?>&status=<?php echo urlencode($filters['status']); ?>&search=<?php echo urlencode($filters['search']); ?>'">上一页</button>
            <?php endif; ?>
            <span class="pagination-info">第 <?php echo $page; ?> / <?php echo $totalPages; ?> 页 (共 <?php echo $total; ?> 条)</span>
            <?php if ($page < $totalPages): ?>
                <button onclick="location.href='?page=<?php echo $page+1; ?>&status=<?php echo urlencode($filters['status']); ?>&search=<?php echo urlencode($filters['search']); ?>'">下一页</button>
            <?php endif; ?>
        </div>
        <?php endif; ?>
    </div>
</div>

<script>
(function () {
    var selectAll = document.getElementById('select-all');
    var batchBar = document.getElementById('batch-bar');
    var batchCount = document.getElementById('batch-count');
    var checks = document.querySelectorAll('.row-check');

    function getSelected() {
        var selected = [];
        checks.forEach(function (cb) { if (cb.checked) selected.push(cb.value); });
        return selected;
    }

    function updateBar() {
        var sel = getSelected();
        if (sel.length > 0) {
            batchBar.style.display = 'flex';
            batchCount.textContent = '已选 ' + sel.length + ' 项';
        } else {
            batchBar.style.display = 'none';
        }
        selectAll.checked = checks.length > 0 && sel.length === checks.length;
    }

    selectAll.addEventListener('change', function () {
        checks.forEach(function (cb) { cb.checked = selectAll.checked; });
        updateBar();
    });

    checks.forEach(function (cb) {
        cb.addEventListener('change', updateBar);
    });

    document.getElementById('batch-cancel-btn').addEventListener('click', function () {
        selectAll.checked = false;
        checks.forEach(function (cb) { cb.checked = false; });
        updateBar();
    });

    document.getElementById('batch-status-btn').addEventListener('click', function () {
        var status = document.getElementById('batch-status').value;
        if (!status) { Admin.showToast('请先选择目标状态', 'error'); return; }
        var keywords = getSelected();
        if (!keywords.length) return;

        Admin.confirmDialog('将 ' + keywords.length + ' 个概念设为「' + status + '」？').then(function (ok) {
            if (!ok) return;
            Admin.fetchJson('/api/admin/concepts_batch.php', {
                method: 'POST',
                body: { action: 'change_status', keywords: keywords, target_status: status }
            }).then(function (resp) {
                if (resp.success) {
                    Admin.showToast(resp.message || '操作完成', 'success');
                    location.reload();
                } else {
                    Admin.showToast(resp.message || '操作失败', 'error');
                }
            }).catch(function () { Admin.showToast('网络错误', 'error'); });
        });
    });

    document.getElementById('batch-delete-btn').addEventListener('click', function () {
        var keywords = getSelected();
        if (!keywords.length) return;

        Admin.confirmDialog('确定删除 ' + keywords.length + ' 个概念？此操作不可恢复！').then(function (ok) {
            if (!ok) return;
            Admin.fetchJson('/api/admin/concepts_batch.php', {
                method: 'POST',
                body: { action: 'delete', keywords: keywords }
            }).then(function (resp) {
                if (resp.success) {
                    Admin.showToast(resp.message || '删除完成', 'success');
                    location.reload();
                } else {
                    Admin.showToast(resp.message || '删除失败', 'error');
                }
            }).catch(function () { Admin.showToast('网络错误', 'error'); });
        });
    });
})();
</script>

<?php page_footer(); ?>
