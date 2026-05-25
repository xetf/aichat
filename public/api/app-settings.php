<?php
/**
 * @file app-settings.php
 * @brief 公开配置端点 - 向前端暴露非敏感的系统设置（无需登录）
 *
 * 当前下发：
 *   ai_reasoning: {
 *     supported:     bool  // 当前激活提供商是否支持深度思考（reasoning_effort != 'none'）
 *     has_default:   bool  // 是否设置了默认推理强度（用作开关初始态）
 *     effort_label:  string // 给用户看的强度标签（如 'high'/'max'）；'none' 表示非推理模型
 *   }
 */

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');

$reasoningInfo = [
    'supported'    => true,
    'has_default'  => false,
    'effort_label' => '',
];
try {
    $provider = getActiveProvider();
    $effort = isset($provider['reasoning_effort']) ? trim((string)$provider['reasoning_effort']) : '';
    if (strcasecmp($effort, 'none') === 0) {
        // 明确标记为非推理模型 → 前端开关 disabled
        $reasoningInfo['supported']    = false;
        $reasoningInfo['has_default']  = false;
        $reasoningInfo['effort_label'] = 'none';
    } elseif ($effort !== '') {
        $reasoningInfo['supported']    = true;
        $reasoningInfo['has_default']  = true;
        $reasoningInfo['effort_label'] = $effort;
    }
} catch (Throwable $e) {
    // 静默：保持默认 supported=true / 无 default
}

Response::success([
    'ai_reasoning' => $reasoningInfo,
], '获取成功');
