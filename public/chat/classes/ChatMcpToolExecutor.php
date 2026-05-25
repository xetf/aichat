<?php

/**
 * ChatMcpToolExecutor
 *
 * MCP（Model Context Protocol）工具执行器骨架。
 * 当前仅作为占位：所有 executor_type=mcp 的工具会被路由到这里，
 * 立即返回结构化的 failed 结果，避免影响其他工具或聊天主流程。
 *
 * 后续实现路径：
 *  - 在 chat_tools.executor_config 中保存 mcp_server_id / tool_name / arguments_template
 *  - 加 ChatMcpServerRepository 管理 MCP 服务器列表与凭据
 *  - 用现有 ChatHttpToolExecutor 思路：通过 stdio 或 HTTP/SSE 调用对应 MCP 服务器
 *  - 把 MCP 工具元数据自动同步进 chat_tools，供工具规划器选用
 */
class ChatMcpToolExecutor implements ChatToolExecutorInterface {
    public function execute(array $tool, array $arguments, array $context = []): array {
        $name = (string)($tool['name'] ?? 'mcp_tool');
        return [
            'status' => 'failed',
            'type' => 'text',
            'error_code' => 'MCP_NOT_CONFIGURED',
            'error' => 'MCP 工具「' . $name . '」尚未接入，请等待后续版本启用 MCP 服务器配置。',
            'metadata' => [
                'executor' => 'mcp',
                'placeholder' => true,
            ],
        ];
    }
}
