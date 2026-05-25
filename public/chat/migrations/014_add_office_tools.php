<?php

return new class() {
    public function up(PDO $pdo): void {
        $now = app_now();
        $stmt = $pdo->prepare("INSERT OR IGNORE INTO chat_tools
            (name, title, description, parameters_schema, executor_type, executor_config, result_type, is_async, timeout_seconds, enabled, permission_level, cost_level, rate_limit_json, version, metadata, created_at, updated_at)
            VALUES (:name, :title, :description, :parameters_schema, 'local', :executor_config, 'file', 0, 30, 1, 'user', 'free', '{}', 1, '{}', :created_at, :updated_at)");

        $schemaContent = [
            'type' => 'object',
            'properties' => [
                'filename' => ['type' => 'string'],
                'content'  => ['type' => 'string', 'description' => 'JSON 文档树字符串，由 ChatDocxBuilder/Xlsx/Pptx 渲染'],
            ],
            'required' => ['content'],
            'additionalProperties' => false,
        ];

        foreach ([
            [
                'name' => 'create_docx',
                'title' => '生成 Word 文档',
                'description' => '把 JSON 文档树编译成可下载的 Word (.docx) 文件，由后端 PhpWord 渲染。',
            ],
            [
                'name' => 'create_xlsx',
                'title' => '生成 Excel 表格',
                'description' => '把 JSON 工作簿树编译成可下载的 Excel (.xlsx) 文件，由后端 PhpSpreadsheet 渲染，含表头样式、数字格式、合计公式、冻结首行。',
            ],
            [
                'name' => 'create_pptx',
                'title' => '生成 PowerPoint 演示稿',
                'description' => '把 JSON 幻灯片树编译成可下载的 PowerPoint (.pptx) 文件，由后端 PhpPresentation 渲染，含 10 套主题色板、8 种版式。',
            ],
        ] as $tool) {
            $stmt->execute([
                ':name' => $tool['name'],
                ':title' => $tool['title'],
                ':description' => $tool['description'],
                ':parameters_schema' => json_encode($schemaContent, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':executor_config' => json_encode(['handler' => $tool['name']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ':created_at' => $now,
                ':updated_at' => $now,
            ]);
        }
    }

    public function down(PDO $pdo): void {
        $stmt = $pdo->prepare("DELETE FROM chat_tools WHERE name IN ('create_docx','create_xlsx','create_pptx')");
        $stmt->execute();
    }
};
