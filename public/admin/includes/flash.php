<?php
/**
 * @file admin/includes/flash.php
 * @brief Flash 消息 — Session 存储，一次性读取后自动清除
 */

function flash_set(string $type, string $message): void
{
    if (!isset($_SESSION['_admin_flash'])) $_SESSION['_admin_flash'] = [];
    $_SESSION['_admin_flash'][] = ['type'=>$type, 'message'=>$message];
}

function flash_get(): array
{
    $messages = $_SESSION['_admin_flash'] ?? [];
    unset($_SESSION['_admin_flash']);
    return $messages;
}

function flash_render(): string
{
    $messages = flash_get();
    if (empty($messages)) return '';
    $icons = ['success'=>'&#10004;','error'=>'&#10008;','warning'=>'&#9888;','info'=>'&#8505;'];
    $html = '';
    foreach ($messages as $m) {
        $icon = $icons[$m['type']] ?? '';
        $html .= '<div class="flash-message flash-'.$m['type'].'">'
               . '<span class="flash-icon">'.$icon.'</span>'
               . '<span>'.htmlspecialchars($m['message']).'</span>'
               . '</div>';
    }
    return $html;
}
