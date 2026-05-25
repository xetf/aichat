<?php

function chat_admin_tabs(string $activeKey): void {
    $tabs = [
        ['key' => 'overview', 'label' => '聊天总览', 'href' => '/admin/pages/chat/index.php'],
        ['key' => 'models', 'label' => '模型配置', 'href' => '/admin/pages/chat/models.php'],
        ['key' => 'runtime', 'label' => '运行设置', 'href' => '/admin/pages/chat/runtime.php'],
        ['key' => 'memory', 'label' => '记忆管理', 'href' => '/admin/pages/chat/memory.php'],
        ['key' => 'context', 'label' => '上下文调试', 'href' => '/admin/pages/chat/context.php'],
        ['key' => 'tools', 'label' => '工具与联网', 'href' => '/admin/pages/chat/tools.php'],
        ['key' => 'diagnostics', 'label' => '运行诊断', 'href' => '/admin/pages/chat/diagnostics.php'],
        ['key' => 'usage', 'label' => '调用统计', 'href' => '/admin/pages/chat/usage.php'],
        ['key' => 'maintenance', 'label' => '维护工具', 'href' => '/admin/pages/chat/maintenance.php'],
        ['key' => 'skills', 'label' => '技能管理', 'href' => '/admin/pages/chat/skills.php'],
    ];

    echo '<div class="card" style="margin-bottom:16px;">';
    echo '<div class="card-body" style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">';
    foreach ($tabs as $tab) {
        $class = $tab['key'] === $activeKey ? 'btn btn-primary' : 'btn btn-secondary';
        echo '<a class="' . $class . '" href="' . htmlspecialchars($tab['href'], ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($tab['label'], ENT_QUOTES, 'UTF-8') . '</a>';
    }
    echo '</div></div>';
}
