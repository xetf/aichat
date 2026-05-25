<?php

class ChatSkillRepository {
    private string $baseDir;

    public function __construct(?string $baseDir = null) {
        $this->baseDir = $baseDir ?: APP_PRIVATE_ROOT . '/data/chat-skills';
        if (!is_dir($this->baseDir)) {
            mkdir($this->baseDir, 0755, true);
        }
        $this->ensureBuiltinSkills();
    }

    public function listAll(): array {
        $skills = [];
        foreach ($this->files() as $file) {
            $skill = $this->loadFile($file);
            if ($skill !== null) {
                $skills[] = $skill;
            }
        }
        usort($skills, function (array $a, array $b): int {
            return strcmp((string)$a['name'], (string)$b['name']);
        });
        return $skills;
    }

    public function listEnabled(): array {
        return array_values(array_filter($this->listAll(), function (array $skill): bool {
            return !empty($skill['enabled']);
        }));
    }

    public function find(string $name): ?array {
        $name = $this->sanitizeName($name);
        if ($name === '') {
            return null;
        }
        $file = $this->baseDir . DIRECTORY_SEPARATOR . $name . '.md';
        if (!is_file($file)) {
            return null;
        }
        return $this->loadFile($file);
    }

    public function save(array $data, ?string $originalName = null): array {
        $name = $this->sanitizeName((string)($data['name'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('技能 name 必填，仅允许字母、数字、下划线');
        }
        $title = trim((string)($data['title'] ?? $name));
        $description = trim((string)($data['description'] ?? ''));
        $tools = $this->normalizeList($data['tools'] ?? []);
        $triggers = $this->normalizeList($data['triggers'] ?? []);
        $enabled = !empty($data['enabled']);
        $body = trim((string)($data['body'] ?? ''));
        if ($body === '') {
            throw new InvalidArgumentException('技能正文不能为空');
        }
        $original = $originalName !== null ? $this->sanitizeName($originalName) : '';
        if ($original !== '' && $original !== $name) {
            $oldFile = $this->baseDir . DIRECTORY_SEPARATOR . $original . '.md';
            if (is_file($oldFile)) {
                @unlink($oldFile);
            }
        }
        $file = $this->baseDir . DIRECTORY_SEPARATOR . $name . '.md';
        $content = $this->buildMarkdown([
            'name' => $name,
            'title' => $title,
            'description' => $description,
            'enabled' => $enabled,
            'tools' => $tools,
            'triggers' => $triggers,
        ], $body);
        if (file_put_contents($file, $content, LOCK_EX) === false) {
            throw new RuntimeException('技能文件写入失败');
        }
        return $this->find($name) ?? [];
    }

    public function setEnabled(string $name, bool $enabled): ?array {
        $skill = $this->find($name);
        if ($skill === null) {
            return null;
        }
        $skill['enabled'] = $enabled;
        return $this->save($skill);
    }

    public function delete(string $name): bool {
        $name = $this->sanitizeName($name);
        if ($name === '') {
            return false;
        }
        $file = $this->baseDir . DIRECTORY_SEPARATOR . $name . '.md';
        if (!is_file($file)) {
            return false;
        }
        return @unlink($file);
    }

    private function ensureBuiltinSkills(): void {
        foreach ($this->builtinSkills() as $skill) {
            $name = $this->sanitizeName($skill['name']);
            if ($name === '') {
                continue;
            }
            $file = $this->baseDir . DIRECTORY_SEPARATOR . $name . '.md';
            if (is_file($file)) {
                $this->maybeUpgradeBuiltinSkillFile($file, $skill);
                continue;
            }
            $content = $this->buildMarkdown([
                'name' => $name,
                'title' => $skill['title'],
                'description' => $skill['description'],
                'enabled' => true,
                'tools' => $skill['tools'],
                'triggers' => $skill['triggers'],
            ], $skill['body']);
            @file_put_contents($file, $content, LOCK_EX);
        }
    }

    private function maybeUpgradeBuiltinSkillFile(string $file, array $skill): void {
        if (($skill['name'] ?? '') !== 'image_generation_agent') {
            return;
        }
        $current = @file_get_contents($file);
        if (!is_string($current) || $current === '') {
            return;
        }
        if (strpos($current, "rewrite the user's rough request into a polished final prompt") === false
            && strpos($current, 'analyze_image') !== false
            && strpos($current, 'do not call `analyze_image` first') !== false) {
            return;
        }
        $loaded = $this->loadFile($file) ?: [];
        $content = $this->buildMarkdown([
            'name' => (string)$skill['name'],
            'title' => (string)$skill['title'],
            'description' => (string)$skill['description'],
            'enabled' => array_key_exists('enabled', $loaded) ? !empty($loaded['enabled']) : true,
            'tools' => $skill['tools'],
            'triggers' => $skill['triggers'],
        ], (string)$skill['body']);
        @file_put_contents($file, $content, LOCK_EX);
    }

    private function builtinSkills(): array {
        return [
            [
                'name' => 'image_generation_agent',
                'title' => 'Agent image generation and editing',
                'description' => 'Use when the user wants to create an image or revise a previous image in the current conversation.',
                'tools' => ['analyze_image', 'generate_image', 'edit_image'],
                'triggers' => ['画图', '生成图片', '做一张图', '改一下刚才那张图', '修改图片', '换背景', '海报', '头像'],
                'body' => "## When to use\n\nUse `analyze_image` only when the user asks what is in a referenced/uploaded image, asks for visual analysis, critique, comparison, or reading visible text. Use `generate_image` when the user asks to create, draw, render, design, or make a new image. Use `edit_image` when the user asks to modify a previous, referenced, or uploaded image.\n\n## Decision rule\n\nDo not use hard keyword routing. Decide from the user's intent. If the user is asking a question about the picture, analyze it. If the user asks to change the picture, edit it. If the user asks for a new picture inspired by a reference, call `generate_image` with `source_image_id` when available so the reference image is sent directly to the image model.\n\nIf a referenced or uploaded image exists and the user expects a new or modified image output, do not call `analyze_image` first. `analyze_image` is not a preprocessing step for image generation. For edit/restyle/redraw/background/color/object changes, call `edit_image` with `source_image_id`. For image-to-image or reference-based new generation, call `generate_image` with `source_image_id`. If the user explicitly asks to inspect the image before changing it, you may analyze first, but the final image tool call must still include `source_image_id`.\n\n## Prompt workflow\n\nPreserve the user's intent. If the user request is already clear, pass it through naturally. You may lightly clean up wording, but do not add style, scene, lighting, camera, background, size, quality, or image count unless the user explicitly asked for those details. If the user asks you to optimize, expand, or stylize the prompt, keep the expansion faithful and do not change the subject or purpose.\n\nFor analysis, pass the user's actual question to `analyze_image` and use its result to answer. For editing or image-to-image generation, the source image is passed directly to the image model. If you have not actually seen the image, do not claim visual details about it before analyzing it. Use the recent/current image context and pass the correct `source_image_id`; if the user clearly means the latest image, you may omit `source_image_id` for `edit_image` and let the tool pick the most recent one. Describe only the requested change and what should remain unchanged.\n\nOnly pass `size`, `quality`, or `n` when the user explicitly requested dimensions/aspect ratio, quality, or image count. Otherwise leave them out; backend defaults will be used.\n\n## Output workflow\n\nAfter an image generation or edit tool succeeds, reply briefly in natural language. Do not show JSON, tool arguments, or a prompt object to the user. The system will attach the image card automatically.",
            ],
            [
                'name' => 'make_txt_note',
                'title' => '生成 TXT 文本文件',
                'description' => '当用户要求把整理结果保存为 TXT 文件时使用，最终回复将作为文件正文保存。',
                'tools' => ['create_txt'],
                'triggers' => ['生成 txt', '导出 txt', '保存为 txt', '存成 txt', '做一个 txt 文件'],
                'body' => "## 使用场景\n\n用户希望把回答整理成纯文本文件，例如笔记、清单、要点摘抄。\n\n## 执行流程\n\n1. 如果主题不明确，先简短追问主题、字数、风格。\n2. 直接输出文件正文，不要寒暄、不要解释、不要 Markdown 语法。\n3. 系统会自动把本轮回复保存为 .txt 文件并提供下载链接。\n",
            ],
            [
                'name' => 'make_markdown_doc',
                'title' => '生成 Markdown 文档',
                'description' => '当用户要求生成 .md 文件、Markdown 文档、技术笔记、文档草稿时使用。',
                'tools' => ['create_markdown'],
                'triggers' => ['生成 md', '导出 markdown', '写成 markdown', '保存为 md', '做一个 md 文档'],
                'body' => "## 使用场景\n\n用户希望得到一份结构化 Markdown 文档，可能是技术笔记、教程、说明书、会议纪要。\n\n## 执行流程\n\n1. 如果用途、目标读者、章节结构不明确，先简短追问。\n2. 输出规范 Markdown，包含标题层级、列表、表格、代码块、引用等。\n3. 不要输出寒暄、下载链接、代码围栏外层等额外内容。\n",
            ],
            [
                'name' => 'make_html_page',
                'title' => '生成 HTML 页面',
                'description' => '当用户要求生成 HTML 页面、单文件网页、可预览页面时使用。',
                'tools' => ['create_html'],
                'triggers' => ['生成 html', '做一个网页', '生成 html 页面', '导出 html', '保存为 html'],
                'body' => "## 使用场景\n\n用户希望得到一份可独立打开的 HTML 文件，例如简介页、表格页、报告页。\n\n## 执行流程\n\n1. 如果主题、风格、内容范围不明确，先简短追问。\n2. 输出完整 HTML 文档，含 `<!doctype html>`、`<html>`、`<head>`、`<title>` 与 `<body>`。\n3. 样式建议内联 `<style>`，保持简洁可读，避免引用外网资源。\n4. 不要输出寒暄、解释、Markdown 包裹、下载链接等额外内容。\n",
            ],
            [
                'name' => 'make_docx_report',
                'title' => '生成 Word 文档（docx）',
                'description' => '当用户要求生成 Word 文档、docx、报告、备忘录、信函等正式文档时使用。模型输出 JSON 文档树，由后端用 PhpWord 渲染。',
                'tools' => ['create_docx'],
                'triggers' => ['生成 word', '做一份 word', '导出 docx', '生成 docx', 'word 报告', '写一份 word', '帮我做 word'],
                'body' => "## 使用场景\n\n用户希望得到一份排版规范的 Word 文档：周报、季度报告、备忘录、信函、说明书、读书笔记等。\n\n## 排版约束（参考 Claude docx skill）\n\n- 字体、字号、行距、表格边框、列表缩进**全部由后端样式表统一应用**，你只决定**内容结构**。\n- 不要在文本里写 `• `、`- `、`1. ` 当列表，要用 `list` block。\n- 不要在文本里写 `\\n` 强制换行，要拆成多个 `paragraph`。\n- 标题层级仅允许 `level: 1|2|3`，从 1 开始用，不要跳级。\n- 表格 `rows` 每行列数尽量与 `header` 一致。\n- 整篇 `blocks` 数量 ≤ 400；单段文本 ≤ 20000 字符。\n\n## 输出格式\n\n严格按以下顺序：\n\n1. 一句 ≤ 60 字的自然语言告知用户做了什么（例如「报告已生成，分了 4 节并附了一张数据表」）。\n2. 接着输出：\n\n```\n<file type=\"docx\" name=\"建议的文件名.docx\">\n{...合法 JSON 文档树...}\n</file>\n```\n\n## JSON Schema\n\n```json\n{\n  \"title\": \"封面大标题（可选）\",\n  \"blocks\": [\n    {\"type\": \"heading\", \"level\": 1, \"text\": \"一级章节\"},\n    {\"type\": \"paragraph\", \"text\": \"段落正文。\"},\n    {\"type\": \"list\", \"style\": \"bullet\", \"items\": [\"要点一\", \"要点二\"]},\n    {\"type\": \"table\", \"header\": [\"列A\", \"列B\"], \"rows\": [[\"a1\", \"b1\"]]},\n    {\"type\": \"quote\", \"text\": \"重要引用\"},\n    {\"type\": \"code\", \"text\": \"代码片段\"},\n    {\"type\": \"divider\"},\n    {\"type\": \"page_break\"}\n  ]\n}\n```\n\n## 执行流程\n\n1. 主题、用途、目标读者、章节结构不明确时先简短追问。\n2. 按主题组织好提纲，再用 JSON 文档树输出。\n3. 不要输出 `\\`\\`\\`` 代码围栏包住 `<file>`，下载链接由系统提供。\n",
            ],
            [
                'name' => 'make_xlsx_table',
                'title' => '生成 Excel 表格（xlsx）',
                'description' => '当用户要求生成 Excel、数据表、明细表、统计表、汇总表时使用。模型输出 JSON 工作簿树，由后端用 PhpSpreadsheet 渲染。',
                'tools' => ['create_xlsx'],
                'triggers' => ['生成 excel', '导出 xlsx', '做一个表格', '生成 xlsx', 'excel 表', '电子表格', '写成 excel'],
                'body' => "## 使用场景\n\n用户希望得到一份排版规范、含正确数字格式的 Excel 表格：经营数据、对账明细、考勤表、预算表、KPI 看板等。\n\n## 排版约束（参考 Claude xlsx skill）\n\n- 表头底色、字体、边框、列宽、冻结首行、合计行加粗，全部由后端样式表统一应用，你**只决定列定义、行数据、合计公式**。\n- 数字字段（`integer/decimal/currency/percent`）必须给纯数字，不要带千分位、不要带 `¥` / `$` / `%` 符号。\n  - `percent`：`0.225` 表示 22.5%。\n  - `currency`：`12000`，不要写 `\"¥12,000\"`。\n- 日期字段用 ISO 8601 字符串：`2026-01-07` / `2026-01-07 09:30` / `09:30`。\n- 同一列的所有 `rows` 用相同的 `key`；模型用什么字段名（如 `revenue`、`date`），系统就读什么字段名。\n- 用 `summary.formulas` 让后端写 `SUM/AVERAGE/MAX/MIN/COUNT/MEDIAN` 公式，**不要**自己算好结果再塞进去。\n- 单 sheet ≤ 5000 行 / 50 列；工作表数 ≤ 20。\n\n## 输出格式\n\n```\n短自然语言说明（≤ 60 字）。\n<file type=\"xlsx\" name=\"建议文件名.xlsx\">\n{...合法 JSON 工作簿树...}\n</file>\n```\n\n## JSON Schema\n\n```json\n{\n  \"title\": \"工作簿名（可选）\",\n  \"sheets\": [\n    {\n      \"name\": \"工作表名\",\n      \"frozen_header\": true,\n      \"columns\": [\n        {\"header\": \"日期\", \"key\": \"date\", \"width\": 14, \"format\": \"date\"},\n        {\"header\": \"收入(¥)\", \"key\": \"revenue\", \"width\": 14, \"format\": \"currency\"},\n        {\"header\": \"增长率\", \"key\": \"growth\", \"width\": 12, \"format\": \"percent\"}\n      ],\n      \"rows\": [\n        {\"date\": \"2026-01-07\", \"revenue\": 12000, \"growth\": 0.15}\n      ],\n      \"summary\": {\n        \"label\": \"合计\",\n        \"formulas\": {\"revenue\": \"SUM\", \"growth\": \"AVERAGE\"}\n      }\n    }\n  ]\n}\n```\n\n## 执行流程\n\n1. 维度、指标、口径、时间范围不明确时先简短追问。\n2. 把数据组织成 `columns` + `rows` 长表（一行一条记录），别整宽表。\n3. 涉及汇总就加 `summary`，让后端算公式。\n",
            ],
            [
                'name' => 'make_pptx_deck',
                'title' => '生成 PowerPoint 演示稿（pptx）',
                'description' => '当用户要求生成 PPT、演示文稿、幻灯片、汇报材料、复盘 deck 时使用。模型输出 JSON 幻灯片树，由后端用 PhpPresentation 渲染，主题色和版式由后端统一应用。',
                'tools' => ['create_pptx'],
                'triggers' => ['生成 ppt', '做一份 ppt', '导出 pptx', '生成 pptx', '演示文稿', '幻灯片', '汇报材料', 'deck'],
                'body' => "## 使用场景\n\n用户希望得到一份排版规范、节奏清晰的演示稿：季度复盘、产品发布、培训课件、提案、年终汇报等。\n\n## 排版约束（参考 Claude pptx skill）\n\n- 颜色、字体、间距、版式坐标、项目符号，全部由后端样式表统一应用，你**只决定每页的 layout、标题、正文**。\n- 8 种 layout：`title` / `section` / `content` / `two_column` / `stat` / `table` / `quote` / `closing`。\n- 主题色 `theme` 共 10 种：`midnight` / `forest` / `coral` / `terracotta` / `ocean` / `charcoal` / `teal` / `berry` / `sage` / `cherry`。根据主题选合适的：ocean=数据/科技，forest=可持续，coral=营销，terracotta=人文，charcoal=商务正式，cherry=隆重。\n- 每页 `body` / `left` / `right` 是短句（≤ 30 字），不要塞整段。\n- `stat` 数据块 ≤ 4 个，`value` 要短（如 120K / 38% / ¥3.2M）。\n- `table` 列数 ≤ 8，单页表格行数 ≤ 8（多了拆页）。\n- 不要在文本里写 `• ` / `1. `，系统会自动加项目符号。\n- 幻灯片总数 ≤ 60。\n\n## 节奏（很关键）\n\n- 第 1 张必须是 `title`，最后 1 张用 `closing`。\n- 长 deck 在每个章节起头插 `section` 作分隔。\n- 数据密集场景用 `stat` + `table` 交替，不要全是 `content` 列表。\n- 复盘 / 引言 / 金句用 `quote`。\n\n## 输出格式\n\n```\n短自然语言说明（≤ 60 字）。\n<file type=\"pptx\" name=\"建议文件名.pptx\">\n{...合法 JSON 幻灯片树...}\n</file>\n```\n\n## JSON Schema\n\n```json\n{\n  \"title\": \"演示文稿名\",\n  \"theme\": \"ocean\",\n  \"slides\": [\n    {\"layout\": \"title\",     \"title\": \"2026 Q1 复盘\", \"subtitle\": \"产品 · 增长 · 团队\"},\n    {\"layout\": \"stat\",      \"title\": \"核心数据\", \"stats\": [{\"value\":\"120K\",\"label\":\"DAU\"},{\"value\":\"38%\",\"label\":\"留存\"}]},\n    {\"layout\": \"content\",   \"title\": \"里程碑\", \"body\": [\"v3.0 改版上线\",\"峰值 DAU 15万\"]},\n    {\"layout\": \"two_column\",\"title\": \"做得好 / 待改进\", \"left\": [\"留存 +8pp\"], \"right\": [\"获客成本 +35%\"]},\n    {\"layout\": \"table\",     \"title\": \"渠道效率\", \"table\": {\"header\": [\"渠道\",\"CTR\",\"CPA\"], \"rows\": [[\"小红书\",\"3.4%\",\"¥45\"]]}},\n    {\"layout\": \"quote\",     \"text\": \"用户体验是产品的灵魂\", \"author\": \"团队复盘语录\"},\n    {\"layout\": \"closing\",   \"title\": \"谢谢观看\", \"subtitle\": \"下季度，继续把简单做到极致\"}\n  ]\n}\n```\n\n## 执行流程\n\n1. 主题、受众、汇报场合、目标时长不明确时先简短追问。\n2. 先列大纲（一句话一页），再确定每页的 layout。\n3. 根据主题选主题色：数据 → ocean / teal，复盘 → midnight / charcoal，产品/营销 → coral / berry。\n",
            ],
        ];
    }

    private function loadFile(string $file): ?array {
        $content = @file_get_contents($file);
        if (!is_string($content) || $content === '') {
            return null;
        }
        $front = $this->extractFrontmatter($content);
        $name = pathinfo($file, PATHINFO_FILENAME);
        return [
            'name' => $name,
            'title' => (string)($front['meta']['title'] ?? $name),
            'description' => (string)($front['meta']['description'] ?? ''),
            'enabled' => $this->boolValue($front['meta']['enabled'] ?? true),
            'tools' => $this->normalizeList($front['meta']['tools'] ?? []),
            'triggers' => $this->normalizeList($front['meta']['triggers'] ?? []),
            'body' => $front['body'],
            'updated_at' => date('c', (int)@filemtime($file)),
            'file' => basename($file),
        ];
    }

    private function extractFrontmatter(string $content): array {
        $content = preg_replace("/^\xEF\xBB\xBF/", '', $content) ?? $content;
        if (strpos($content, '---') !== 0) {
            return ['meta' => [], 'body' => trim($content)];
        }
        $lines = preg_split('/\r?\n/', $content) ?: [];
        array_shift($lines); // remove leading ---
        $metaLines = [];
        $bodyStart = -1;
        foreach ($lines as $index => $line) {
            if (trim($line) === '---') {
                $bodyStart = $index + 1;
                break;
            }
            $metaLines[] = $line;
        }
        $meta = $this->parseFrontmatterLines($metaLines);
        $body = $bodyStart >= 0 ? implode("\n", array_slice($lines, $bodyStart)) : '';
        return ['meta' => $meta, 'body' => trim($body)];
    }

    private function parseFrontmatterLines(array $lines): array {
        $meta = [];
        $currentKey = null;
        $currentList = null;
        foreach ($lines as $rawLine) {
            $line = rtrim($rawLine);
            if ($line === '' || preg_match('/^\s*#/', $line)) {
                continue;
            }
            if (preg_match('/^\s+-\s+(.*)$/u', $line, $m) && $currentList !== null) {
                $currentList[] = $this->parseScalar($m[1]);
                $meta[$currentKey] = $currentList;
                continue;
            }
            if (preg_match('/^([A-Za-z0-9_\-]+)\s*:\s*(.*)$/u', $line, $m)) {
                $key = $m[1];
                $value = trim($m[2]);
                if ($value === '') {
                    $currentKey = $key;
                    $currentList = [];
                    $meta[$key] = [];
                    continue;
                }
                $currentKey = $key;
                $currentList = null;
                $meta[$key] = $this->parseScalar($value);
            }
        }
        return $meta;
    }

    private function parseScalar(string $raw) {
        $value = trim($raw);
        if ($value === '') {
            return '';
        }
        if (preg_match('/^"(.*)"$/u', $value, $m) || preg_match("/^'(.*)'$/u", $value, $m)) {
            return $m[1];
        }
        $lower = strtolower($value);
        if ($lower === 'true' || $lower === 'false') {
            return $lower === 'true';
        }
        if (preg_match('/^-?\d+$/', $value)) {
            return (int)$value;
        }
        return $value;
    }

    private function buildMarkdown(array $meta, string $body): string {
        $lines = ['---'];
        $lines[] = 'name: ' . $this->scalarLine($meta['name']);
        $lines[] = 'title: ' . $this->scalarLine((string)$meta['title']);
        $lines[] = 'enabled: ' . ($meta['enabled'] ? 'true' : 'false');
        $lines[] = 'description: ' . $this->scalarLine((string)$meta['description']);
        $lines[] = 'tools:';
        foreach ((array)($meta['tools'] ?? []) as $tool) {
            $tool = trim((string)$tool);
            if ($tool === '') {
                continue;
            }
            $lines[] = '  - ' . $this->scalarLine($tool);
        }
        $lines[] = 'triggers:';
        foreach ((array)($meta['triggers'] ?? []) as $trigger) {
            $trigger = trim((string)$trigger);
            if ($trigger === '') {
                continue;
            }
            $lines[] = '  - ' . $this->scalarLine($trigger);
        }
        $lines[] = '---';
        $lines[] = '';
        $lines[] = trim($body);
        $lines[] = '';
        return implode("\n", $lines);
    }

    private function scalarLine(string $value): string {
        $value = (string)$value;
        if ($value === '') {
            return '""';
        }
        if (preg_match('/[:#\-?\[\]{}&*!|>%@`,"\']/u', $value) || preg_match('/^\s|\s$/u', $value)) {
            return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"';
        }
        return $value;
    }

    private function normalizeList($input): array {
        if (is_string($input)) {
            $parts = preg_split('/[,，\s]+/u', $input) ?: [];
        } elseif (is_array($input)) {
            $parts = $input;
        } else {
            return [];
        }
        $out = [];
        foreach ($parts as $part) {
            $part = trim((string)$part);
            if ($part !== '' && !in_array($part, $out, true)) {
                $out[] = $part;
            }
        }
        return $out;
    }

    private function boolValue($value): bool {
        if (is_bool($value)) {
            return $value;
        }
        if (is_string($value)) {
            $lower = strtolower(trim($value));
            return in_array($lower, ['true', '1', 'yes', 'on', 'enabled'], true);
        }
        return (bool)$value;
    }

    private function sanitizeName(string $name): string {
        $name = preg_replace('/[^A-Za-z0-9_\-]/', '', $name) ?? '';
        return strtolower(trim($name, '_-'));
    }

    private function files(): array {
        $files = glob($this->baseDir . '/*.md') ?: [];
        sort($files);
        return $files;
    }
}
