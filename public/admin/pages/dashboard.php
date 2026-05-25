<?php
require_once __DIR__ . '/../includes/bootstrap.php';
require_once __DIR__ . '/../includes/layout.php';
require_once ADMIN_ROOT . '/api/classes/ConceptRepository.php';

$conceptRepo = new ConceptRepository();
$counts = $conceptRepo->countByStatus();

$pdo = Database::getInstance()->getPDO();
$userCount = (int) $pdo->query("SELECT COUNT(*) FROM users")->fetchColumn();

$pending = $pdo->query("
    SELECT cn.keyword, cm.updated_at
    FROM concept_nodes cn
    INNER JOIN concept_metadata cm ON cn.keyword = cm.keyword
    WHERE cm.status = 'pending_review'
    ORDER BY cm.updated_at DESC LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC);

$recent = $pdo->query("
    SELECT cn.keyword, COALESCE(cm.status, 'published') AS status
    FROM concept_nodes cn
    LEFT JOIN concept_metadata cm ON cn.keyword = cm.keyword
    ORDER BY cn.id DESC LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC);

page_header('仪表盘', 'dashboard');
?>

<div class="page-header"><h1>仪表盘</h1></div>

<div class="metrics-grid">
    <div class="metric-card" onclick="location.href='/admin/pages/concepts/list.php'">
        <div class="metric-label">概念总数</div>
        <div class="metric-value"><?php echo $counts['total']; ?></div>
    </div>
    <div class="metric-card" onclick="location.href='/admin/pages/concepts/list.php?status=published'">
        <div class="metric-label">已发布概念</div>
        <div class="metric-value green"><?php echo $counts['published']; ?></div>
    </div>
    <div class="metric-card" onclick="location.href='/admin/pages/concepts/list.php?status=pending_review'">
        <div class="metric-label">待审核草稿</div>
        <div class="metric-value orange"><?php echo $counts['pending_review']; ?></div>
    </div>
    <div class="metric-card" onclick="location.href='/admin/pages/users/list.php'">
        <div class="metric-label">用户总数</div>
        <div class="metric-value blue"><?php echo $userCount; ?></div>
    </div>
</div>

<div class="split-grid">
    <div class="card">
        <div class="card-header">待审核草稿</div>
        <div class="card-body">
            <?php if (empty($pending)): ?>
                <p style="color:#aaa;text-align:center;padding:20px 0;">暂无待审核内容</p>
            <?php else: ?>
                <ul class="mini-list">
                    <?php foreach ($pending as $item): ?>
                        <li>
                            <span class="list-keyword">
                                <a href="/admin/pages/concepts/edit.php?keyword=<?php echo urlencode($item['keyword']); ?>">
                                    <?php echo htmlspecialchars($item['keyword']); ?>
                                </a>
                            </span>
                            <span class="list-meta"><?php echo htmlspecialchars($item['updated_at'] ?? '-'); ?></span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>

    <div class="card">
        <div class="card-header">最近概念</div>
        <div class="card-body">
            <?php if (empty($recent)): ?>
                <p style="color:#aaa;text-align:center;padding:20px 0;">暂无概念</p>
            <?php else: ?>
                <ul class="mini-list">
                    <?php foreach ($recent as $item): ?>
                        <li>
                            <span class="list-keyword"><?php echo htmlspecialchars($item['keyword']); ?></span>
                            <span class="list-meta">
                                <span class="badge badge-<?php echo $item['status']; ?>">
                                    <?php echo htmlspecialchars($item['status']); ?>
                                </span>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </div>
    </div>
</div>

<?php page_footer(); ?>
