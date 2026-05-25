<?php

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/_tabs.php';

if (!ADMIN_IS_SUPER) {
    http_response_code(403);
    echo '<p style="padding:40px;color:#ff4d4f;">权限不足，仅超级管理员可访问此页面。</p>';
    exit;
}

page_header('维护工具', 'chat_maintenance');
?>

<div class="page-header">
    <h1>维护工具</h1>
</div>

<?php chat_admin_tabs('maintenance'); ?>

<style>
.maint-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:14px; }
.maint-card { display:block; border:1px solid #edf0f5; background:#fff; border-radius:8px; padding:16px; color:#2f3542; text-decoration:none; min-height:118px; }
.maint-card:hover { border-color:#c9b8f2; background:#faf7ff; }
.maint-card strong { display:block; font-size:16px; margin-bottom:8px; color:#1f2937; }
.maint-card span { display:block; color:#6b7280; font-size:13px; line-height:1.7; }
.maint-note { color:#7b7288; font-size:13px; line-height:1.7; background:#faf7ff; border:1px solid #e9ddff; border-radius:8px; padding:10px 12px; margin-bottom:16px; }
@media (max-width: 760px) { .maint-grid { grid-template-columns:1fr; } }
</style>

<div class="card">
    <div class="card-body">
        <div class="maint-note">
            这里放聊天后台的维护类入口。数据库迁移和部署仍使用原来的页面与接口，只是从主菜单里收口到这个二级页面，避免和普通设置混在一起。
        </div>
        <div class="maint-grid">
            <a class="maint-card" href="/admin/pages/chat/migrate.php" title="查看聊天数据库迁移状态，执行待执行迁移，或在确认后回滚最后一个迁移。">
                <strong>数据库迁移</strong>
                <span>执行聊天数据库迁移、标记迁移状态、查看待执行迁移。涉及数据库结构，操作前应确认环境和备份。</span>
            </a>
            <a class="maint-card" href="/admin/pages/chat/deploy.php" title="执行 1Panel 部署 SOP，包含部署脚本、smoke 检查和容器重启。">
                <strong>一键部署</strong>
                <span>运行服务器部署流程、环境检查、Office smoke、PHP 容器重启等维护操作。</span>
            </a>
            <a class="maint-card" href="/admin/pages/chat/diagnostics.php" title="查看运行诊断和残留生成修复。">
                <strong>运行诊断</strong>
                <span>查看健康概览、最近错误和残留生成占位，必要时修复超时任务。</span>
            </a>
            <a class="maint-card" href="/admin/pages/chat/memory.php" title="前往记忆管理页处理旧数据、记忆分类和向量状态。">
                <strong>记忆管理</strong>
                <span>处理旧记忆、批量调整、模型重算、向量状态和可注入状态。</span>
            </a>
        </div>
    </div>
</div>

<?php page_footer(); ?>
