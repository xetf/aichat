<?php

class ChatTitleService {
    private ChatConversationRepository $conversationRepo;
    private ChatAIClient $client;

    public function __construct(ChatConversationRepository $conversationRepo, ChatAIClient $client) {
        $this->conversationRepo = $conversationRepo;
        $this->client = $client;
    }

    public function maybeGenerate(int $conversationId, int $userId, string $userContent, string $assistantContent): ?array {
        $conversation = $this->conversationRepo->findForUser($conversationId, $userId);
        if ($conversation === null) {
            return null;
        }

        $currentTitle = trim((string)($conversation['title'] ?? ''));
        $fallbackTitle = ChatConversationRepository::makeTitleFromContent($userContent);
        if ($currentTitle !== '' && $currentTitle !== '新对话' && $currentTitle !== $fallbackTitle) {
            return null;
        }

        $messages = [
            [
                'role' => 'system',
                'content' => '你是聊天会话标题生成器。请根据用户第一条消息和助手回复，为这段对话生成一个像文章标题/会话标题的中文短标题。只输出标题本身，不要引号、冒号、编号、解释、句号、问号或 Markdown。不要写成问句，不要用“如何、是否、该不该、能不能、为什么”等提问式开头。优先输出名词短语或议题名，例如“理性消费观”“金钱与自由”“省钱边界”。标题尽量 5 到 10 个汉字，最多 12 个字符。',
            ],
            [
                'role' => 'user',
                'content' => "用户第一条消息：\n" . $this->clip($userContent, 1200) . "\n\n助手回复：\n" . $this->clip($assistantContent, 1200),
            ],
        ];

        $result = $this->client->completeMessages($messages, [
            'temperature' => 0.2,
            'max_tokens' => 128,
            'timeout_seconds' => 15,
            'disable_reasoning' => true,
        ]);
        if (!is_array($result) || ($result['status'] ?? '') !== 'success') {
            AppLogger::warning('CHAT_TITLE_GENERATION_FAILED', [
                'message' => is_array($result) ? (string)($result['message'] ?? '标题生成失败') : '标题生成返回格式异常',
                'conversation_id' => $conversationId,
                'user_id' => $userId,
            ]);
            return null;
        }

        $title = $this->sanitizeTitle((string)($result['data'] ?? ''));
        if ($title === '') {
            return null;
        }

        $latest = $this->conversationRepo->findForUser($conversationId, $userId);
        if ($latest === null) {
            return null;
        }
        $latestTitle = trim((string)($latest['title'] ?? ''));
        if ($latestTitle !== '' && $latestTitle !== '新对话' && $latestTitle !== $fallbackTitle) {
            return null;
        }

        return $this->conversationRepo->update($conversationId, $userId, ['title' => $title]);
    }

    private function sanitizeTitle(string $raw): string {
        $text = trim($raw);
        $text = preg_replace('/^```[a-zA-Z0-9_-]*\s*/u', '', $text) ?? $text;
        $text = preg_replace('/```$/u', '', $text) ?? $text;
        $lines = preg_split('/\R/u', $text) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line !== '') {
                $text = $line;
                break;
            }
        }
        $text = preg_replace('/^[\-\*\d\.、\)\s]+/u', '', $text) ?? $text;
        $text = preg_replace('/^(标题|会话标题|title)\s*[:：]\s*/iu', '', $text) ?? $text;
        $text = preg_replace('/^[\p{P}\p{S}\s]+|[\p{P}\p{S}\s]+$/u', '', $text) ?? $text;
        $text = preg_replace('/[?？]+$/u', '', $text) ?? $text;
        $text = preg_replace('/(吗|呢|么)$/u', '', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, 12, 'UTF-8');
        }
        return substr($text, 0, 36);
    }

    private function clip(string $text, int $limit): string {
        $text = trim($text);
        if ($text === '') {
            return '';
        }
        if (function_exists('mb_strlen') && function_exists('mb_substr')) {
            if (mb_strlen($text, 'UTF-8') <= $limit) {
                return $text;
            }
            return mb_substr($text, 0, $limit, 'UTF-8');
        }
        if (strlen($text) <= $limit) {
            return $text;
        }
        return substr($text, 0, $limit);
    }
}
