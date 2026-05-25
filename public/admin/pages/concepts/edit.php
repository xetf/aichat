<?php
/**
 * @file admin/pages/concepts/edit.php
 * @brief 概念编辑/新建页 — JS fetch 调用 concept_save.php
 */

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once ADMIN_ROOT . '/api/classes/ConceptRepository.php';

$keyword = $_GET['keyword'] ?? '';
$isNew = ($keyword === '');
$concept = null;

if (!$isNew) {
    $conceptRepo = new ConceptRepository();
    $concept = $conceptRepo->getByKeyword($keyword);
    if (!$concept) {
        flash_set('error', '概念 "' . htmlspecialchars($keyword) . '" 不存在');
        header('Location: list.php');
        exit;
    }
}

$title = $isNew ? '新建概念' : '编辑: ' . htmlspecialchars($keyword);
page_header($title, 'concepts');
?>

<div class="page-header">
    <h1><?php echo $title; ?></h1>
    <a href="list.php" class="btn btn-secondary">← 返回列表</a>
</div>

<div class="card">
    <div class="card-body">
        <form id="concept-form">
            <?php echo csrf_field(); ?>

            <div class="form-section">
                <div class="form-group">
                    <label for="f-keyword">概念名称 <span class="hint">(必填，保存后不可修改)</span></label>
                    <input type="text" id="f-keyword" name="keyword"
                           value="<?php echo htmlspecialchars($concept['keyword'] ?? ''); ?>"
                           <?php echo $isNew ? '' : 'readonly'; ?> required>
                </div>
            </div>

            <div class="form-section">
                <div class="form-group">
                    <label for="f-base">基础解释 <span class="hint">(必填)</span></label>
                    <textarea id="f-base" name="base_explanation" required><?php
                        echo htmlspecialchars($concept['base_explanation'] ?? '');
                    ?></textarea>
                </div>
                <div class="form-group">
                    <label for="f-deep">深度解析</label>
                    <textarea id="f-deep" name="deep_explanation"><?php
                        echo htmlspecialchars($concept['deep_explanation'] ?? '');
                    ?></textarea>
                </div>
                <div class="form-group">
                    <label for="f-branches">分支 JSON</label>
                    <textarea id="f-branches" name="branches_json" rows="3"><?php
                        echo htmlspecialchars($concept['branches_json'] ?? '[]');
                    ?></textarea>
                </div>
            </div>

            <div class="form-section">
                <div class="form-row">
                    <div class="form-group">
                        <label for="f-status">状态</label>
                        <select id="f-status" name="status">
                            <option value="draft" <?php echo ($concept['status']??'draft')==='draft'?'selected':''; ?>>草稿</option>
                            <option value="pending_review" <?php echo ($concept['status']??'')==='pending_review'?'selected':''; ?>>待审核</option>
                            <option value="published" <?php echo ($concept['status']??'')==='published'?'selected':''; ?>>已发布</option>
                            <option value="archived" <?php echo ($concept['status']??'')==='archived'?'selected':''; ?>>归档</option>
                            <option value="rejected" <?php echo ($concept['status']??'')==='rejected'?'selected':''; ?>>驳回</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="f-source">来源</label>
                        <select id="f-source" name="source">
                            <option value="manual" <?php echo ($concept['source']??'manual')==='manual'?'selected':''; ?>>人工</option>
                            <option value="ai_realtime" <?php echo ($concept['source']??'')==='ai_realtime'?'selected':''; ?>>AI实时生成</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label for="f-difficulty">难度</label>
                        <select id="f-difficulty" name="difficulty">
                            <option value="">未设置</option>
                            <option value="beginner" <?php echo ($concept['difficulty']??'')==='beginner'?'selected':''; ?>>入门</option>
                            <option value="intermediate" <?php echo ($concept['difficulty']??'')==='intermediate'?'selected':''; ?>>进阶</option>
                            <option value="advanced" <?php echo ($concept['difficulty']??'')==='advanced'?'selected':''; ?>>高级</option>
                        </select>
                    </div>
                </div>
            </div>

            <div class="form-actions">
                <button type="submit" class="btn btn-primary" id="btn-save">保存</button>
                <a href="list.php" class="btn btn-secondary">取消</a>
                <?php if (!$isNew): ?>
                    <span style="margin-left:auto;font-size:12px;color:#aaa;">
                        创建于 <?php echo htmlspecialchars($concept['created_at'] ?? '-'); ?>
                    </span>
                <?php endif; ?>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    var form = document.getElementById('concept-form');
    var btn = document.getElementById('btn-save');

    form.addEventListener('submit', function (e) {
        e.preventDefault();

        var keyword = form.querySelector('[name="keyword"]').value.trim();
        var baseExplanation = form.querySelector('[name="base_explanation"]').value.trim();

        if (!keyword) { Admin.showToast('请输入概念名称', 'error'); return; }
        if (!baseExplanation) { Admin.showToast('请输入基础解释', 'error'); return; }

        var payload = {
            keyword: keyword,
            base_explanation: baseExplanation,
            deep_explanation: form.querySelector('[name="deep_explanation"]').value,
            branches_json: form.querySelector('[name="branches_json"]').value,
            status: form.querySelector('[name="status"]').value,
            source: form.querySelector('[name="source"]').value,
            difficulty: form.querySelector('[name="difficulty"]').value || null,
        };

        btn.disabled = true;
        btn.textContent = '保存中...';

        Admin.fetchJson('/api/admin/concept_save.php', { method: 'POST', body: payload })
            .then(function (data) {
                if (data.success) {
                    Admin.showToast('保存成功', 'success');
                    if (window.location.href.indexOf('keyword=') === -1) {
                        window.location.href = 'edit.php?keyword=' + encodeURIComponent(keyword);
                    }
                } else {
                    Admin.showToast(data.message || '保存失败', 'error');
                }
            })
            .catch(function (err) {
                Admin.showToast('网络错误: ' + err.message, 'error');
            })
            .finally(function () {
                btn.disabled = false;
                btn.textContent = '保存';
            });
    });
})();
</script>

<?php page_footer(); ?>
