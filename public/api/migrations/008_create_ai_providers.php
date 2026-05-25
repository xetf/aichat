<?php
/**
 * @file 008_create_ai_providers.php
 * @brief 迁移008：ai_providers 表 — AI 提供商配置统一管理
 * @author Marx-Nexus Team
 * @version 1.0.0
 *
 * 将 AI 端点配置从纯 .env 迁移到数据库，支持多提供商切换。
 * 种子数据：当前 .env 中的 DeepSeek 配置自动导入为默认提供商。
 */

return new class() {
    public function up(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS ai_providers (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                provider_type TEXT NOT NULL DEFAULT 'deepseek',
                base_url TEXT NOT NULL,
                api_key TEXT NOT NULL DEFAULT '',
                model TEXT NOT NULL,
                extra_params TEXT DEFAULT '{}',
                extra_headers TEXT DEFAULT '{}',
                is_default INTEGER DEFAULT 0,
                is_active INTEGER DEFAULT 1,
                created_at TEXT DEFAULT CURRENT_TIMESTAMP,
                updated_at TEXT DEFAULT CURRENT_TIMESTAMP
            )
        ");

        // 种子：从 .env 导入当前 DeepSeek 配置
        $apiKey = AppConfig::get('DEEPSEEK_API_KEY', '');
        $baseUrl = AppConfig::get('DEEPSEEK_BASE_URL', 'https://api.deepseek.com/chat/completions');
        $model = AppConfig::get('DEEPSEEK_MODEL', 'deepseek-v4-flash');
        $thinking = AppConfig::get('DEEPSEEK_THINKING', 'disabled');

        $stmt = $pdo->prepare("
            INSERT OR IGNORE INTO ai_providers (name, provider_type, base_url, api_key, model, extra_params, is_default, is_active)
            VALUES (:name, :type, :url, :key, :model, :extra, 1, 1)
        ");
        $stmt->execute([
            ':name'  => 'DeepSeek 官方',
            ':type'  => 'deepseek',
            ':url'   => $baseUrl,
            ':key'   => $apiKey,
            ':model' => $model,
            ':extra' => json_encode(['thinking' => ['type' => $thinking]], JSON_UNESCAPED_UNICODE),
        ]);
    }

    public function down(PDO $pdo): void {
        $pdo->exec("DROP TABLE IF EXISTS ai_providers");
    }
};
