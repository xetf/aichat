<?php

return new class() {
    public function up(PDO $pdo): void {
        $cols = [];
        foreach ($pdo->query("PRAGMA table_info(chat_messages)")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $cols[] = (string)$row['name'];
        }

        if (!in_array('attachments', $cols, true)) {
            // 存 JSON 数组：[{ kind: 'image' | 'file', name, mime, size, data_url?, text_excerpt? }, ...]
            // - 图片：data_url 是完整 base64 data URI；缩略图渲染靠它，节省 LLM 调用时序列化开销
            // - 文件：text_excerpt 是已抽取的文本摘录（前端解析后回传），用于历史回看；
            //         发给 LLM 的完整文本由 stream.php 在当前轮次拼到 prompt
            $pdo->exec("ALTER TABLE chat_messages ADD COLUMN attachments TEXT NOT NULL DEFAULT '[]'");
        }
    }

    public function down(PDO $pdo): void {
        // SQLite 不便回滚 DROP COLUMN；保留数据，不实现 down。
    }
};
