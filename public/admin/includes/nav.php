<?php
/**
 * @file admin/includes/nav.php
 * @brief 后台导航 — 根据角色过滤可见项
 */

function render_nav(string $activeKey = 'dashboard'): string
{
    $items = [
        ['key'=>'dashboard', 'label'=>'仪表盘',   'href'=>'/admin/pages/dashboard.php'],
        ['key'=>'analytics', 'label'=>'数据仪表盘', 'href'=>'/admin/pages/analytics.php', 'role'=>'super_admin'],
        ['key'=>'concepts',  'label'=>'概念管理', 'href'=>'/admin/pages/concepts/list.php'],
        ['key'=>'graph',     'label'=>'概念图谱', 'href'=>'/admin/pages/graph/types.php'],
        ['key'=>'announcements', 'label'=>'公告管理', 'href'=>'/admin/pages/announcements.php'],
        [
            'key'=>'chat',
            'label'=>'聊天',
            'href'=>'/admin/pages/chat/index.php',
            'role'=>'super_admin',
            'children'=>[
                ['key'=>'chat', 'label'=>'聊天总览', 'href'=>'/admin/pages/chat/index.php'],
                ['key'=>'chat_models', 'label'=>'模型配置', 'href'=>'/admin/pages/chat/models.php'],
                ['key'=>'chat_runtime', 'label'=>'运行设置', 'href'=>'/admin/pages/chat/runtime.php'],
                ['key'=>'chat_memory', 'label'=>'记忆管理', 'href'=>'/admin/pages/chat/memory.php'],
                ['key'=>'chat_context', 'label'=>'上下文调试', 'href'=>'/admin/pages/chat/context.php'],
                ['key'=>'chat_tools', 'label'=>'工具与联网', 'href'=>'/admin/pages/chat/tools.php'],
                ['key'=>'chat_diagnostics', 'label'=>'运行诊断', 'href'=>'/admin/pages/chat/diagnostics.php'],
                ['key'=>'chat_usage', 'label'=>'调用统计', 'href'=>'/admin/pages/chat/usage.php'],
                ['key'=>'chat_maintenance', 'label'=>'维护工具', 'href'=>'/admin/pages/chat/maintenance.php'],
                ['key'=>'chat_skills', 'label'=>'技能管理', 'href'=>'/admin/pages/chat/skills.php'],
            ],
        ],
        ['key'=>'users',     'label'=>'用户管理', 'href'=>'/admin/pages/users/list.php',    'role'=>'super_admin'],
        ['key'=>'settings',  'label'=>'系统配置', 'href'=>'/admin/pages/settings/index.php', 'role'=>'super_admin'],
        ['key'=>'ai_providers', 'label'=>'AI 提供商', 'href'=>'/admin/pages/settings/ai.php', 'role'=>'super_admin'],
        ['key'=>'ai_prompts', 'label'=>'AI 提示词', 'href'=>'/admin/pages/settings/prompts.php', 'role'=>'super_admin'],
        ['key'=>'db_migrate', 'label'=>'数据库迁移', 'href'=>'/admin/pages/settings/migrate.php', 'role'=>'super_admin'],
    ];

    $html = '<nav class="admin-nav"><ul>';
    foreach ($items as $item) {
        if (isset($item['role']) && !ADMIN_IS_SUPER) continue;
        $childActive = false;
        foreach (($item['children'] ?? []) as $child) {
            if (($child['key'] ?? '') === $activeKey) {
                $childActive = true;
                break;
            }
        }
        $active = ($item['key'] === $activeKey || $childActive) ? ' active' : '';
        $html .= '<li><a href="'.$item['href'].'" class="nav-item'.$active.'">'.$item['label'].'</a></li>';
        if (!empty($item['children']) && is_array($item['children'])) {
            $html .= '<li class="nav-sublist"><ul>';
            foreach ($item['children'] as $child) {
                $childActiveClass = (($child['key'] ?? '') === $activeKey) ? ' active' : '';
                $html .= '<li><a href="'.$child['href'].'" class="nav-subitem'.$childActiveClass.'">'.$child['label'].'</a></li>';
            }
            $html .= '</ul></li>';
        }
    }
    $html .= '</ul></nav>';
    return $html;
}
