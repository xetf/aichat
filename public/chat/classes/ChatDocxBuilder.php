<?php

declare(strict_types=1);

use PhpOffice\PhpWord\PhpWord;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\Element\Section;
use PhpOffice\PhpWord\SimpleType\Jc;
use PhpOffice\PhpWord\Style\Language;

/**
 * 将「JSON 文档树」翻译成 docx 二进制。
 *
 * 设计原则：
 * - 模型只负责输出内容结构（headings / paragraphs / lists / tables ...）
 * - 所有样式（字体、字号、间距、表格边框、列表 indent）全部由 builder 内置
 * - 模型无法把文档弄丑
 *
 * 输入 schema：
 * {
 *   "title": "可选：文档级大标题（封面式）",
 *   "blocks": [
 *     {"type": "heading", "level": 1|2|3, "text": "..."},
 *     {"type": "paragraph", "text": "...", "bold": false, "italic": false, "align": "left|center|right"},
 *     {"type": "list", "style": "bullet"|"number", "items": ["...", "..."]},
 *     {"type": "table", "header": ["列1","列2"], "rows": [["a","b"], ...]},
 *     {"type": "page_break"},
 *     {"type": "divider"},
 *     {"type": "quote", "text": "..."},
 *     {"type": "code", "text": "..."}
 *   ]
 * }
 */
class ChatDocxBuilder {

    /** A4 尺寸（DXA / twips，1 inch = 1440） */
    private const PAGE_W = 11906;
    private const PAGE_H = 16838;
    /** 1 英寸边距 */
    private const MARGIN = 1440;
    /** 内容宽度 = PAGE_W - 2 * MARGIN */
    private const CONTENT_W = 9026;

    /** 单个 block 最大数量，防止滥用 */
    private const MAX_BLOCKS = 400;
    /** 单段文本最大字符 */
    private const MAX_TEXT = 20000;

    /** 默认中英文字体（中文用微软雅黑，英文走主题字体） */
    private const FONT_CN = 'Microsoft YaHei';

    public function build(array $tree): string {
        if (empty($tree['blocks']) || !is_array($tree['blocks'])) {
            throw new InvalidArgumentException('docx 文档树缺少 blocks');
        }
        if (count($tree['blocks']) > self::MAX_BLOCKS) {
            throw new InvalidArgumentException('docx 文档块数超过限制 (' . self::MAX_BLOCKS . ')');
        }

        // PhpWord 1.3 在 PHP 8.5 上会刷 deprecated 警告，仅在生成时屏蔽，结束后恢复
        $prev = error_reporting();
        error_reporting($prev & ~E_DEPRECATED & ~E_USER_DEPRECATED);
        try {
            return $this->buildInternal($tree);
        } finally {
            error_reporting($prev);
        }
    }

    private function buildInternal(array $tree): string {
        $phpWord = new PhpWord();
        $phpWord->getSettings()->setThemeFontLang(new Language('zh-CN'));
        $phpWord->setDefaultFontName(self::FONT_CN);
        $phpWord->setDefaultFontSize(11);
        $phpWord->setDefaultParagraphStyle([
            'spaceAfter' => 120,
            'lineHeight' => 1.5,
        ]);

        $this->registerStyles($phpWord);

        $section = $phpWord->addSection([
            'pageSizeW' => self::PAGE_W,
            'pageSizeH' => self::PAGE_H,
            'marginLeft' => self::MARGIN,
            'marginRight' => self::MARGIN,
            'marginTop' => self::MARGIN,
            'marginBottom' => self::MARGIN,
        ]);

        // 文档级大标题（可选）
        if (!empty($tree['title'])) {
            $section->addText(
                $this->normalizeText((string)$tree['title']),
                'docTitle',
                'docTitlePara'
            );
        }

        foreach ($tree['blocks'] as $block) {
            if (!is_array($block)) {
                continue;
            }
            $this->renderBlock($section, $block);
        }

        $writer = IOFactory::createWriter($phpWord, 'Word2007');
        ob_start();
        $writer->save('php://output');
        $bin = ob_get_clean();
        if (!is_string($bin) || $bin === '') {
            throw new RuntimeException('docx 写出失败：内容为空');
        }
        return $bin;
    }

    private function registerStyles(PhpWord $phpWord): void {
        // 文档大标题
        $phpWord->addFontStyle('docTitle', [
            'name' => self::FONT_CN, 'size' => 22, 'bold' => true, 'color' => '111827',
        ]);
        $phpWord->addParagraphStyle('docTitlePara', [
            'alignment' => Jc::CENTER, 'spaceBefore' => 240, 'spaceAfter' => 480,
        ]);

        // 三级标题
        $phpWord->addTitleStyle(1,
            ['name' => self::FONT_CN, 'size' => 18, 'bold' => true, 'color' => '111827'],
            ['spaceBefore' => 360, 'spaceAfter' => 180, 'outlineLevel' => 0]
        );
        $phpWord->addTitleStyle(2,
            ['name' => self::FONT_CN, 'size' => 15, 'bold' => true, 'color' => '111827'],
            ['spaceBefore' => 280, 'spaceAfter' => 140, 'outlineLevel' => 1]
        );
        $phpWord->addTitleStyle(3,
            ['name' => self::FONT_CN, 'size' => 13, 'bold' => true, 'color' => '374151'],
            ['spaceBefore' => 220, 'spaceAfter' => 100, 'outlineLevel' => 2]
        );

        // 引用
        $phpWord->addParagraphStyle('quotePara', [
            'spaceBefore' => 120, 'spaceAfter' => 120,
            'indentation' => ['left' => 480],
            'borderLeftSize' => 18, 'borderLeftColor' => 'cbd5e1',
        ]);
        $phpWord->addFontStyle('quoteText', [
            'name' => self::FONT_CN, 'size' => 11, 'italic' => true, 'color' => '475569',
        ]);

        // 代码
        $phpWord->addFontStyle('codeText', [
            'name' => 'Consolas', 'size' => 10, 'color' => '1f2937',
        ]);
        $phpWord->addParagraphStyle('codePara', [
            'spaceBefore' => 80, 'spaceAfter' => 80,
            'indentation' => ['left' => 240],
        ]);

        // 列表（参考 Claude SKILL: 永远用 numbering，不用 unicode bullet）
        $phpWord->addNumberingStyle('bulletList', [
            'type' => 'multilevel',
            'levels' => [
                ['format' => 'bullet', 'text' => '•', 'alignment' => Jc::LEFT,
                 'left' => 720, 'hanging' => 360, 'tabPos' => 720],
                ['format' => 'bullet', 'text' => '◦', 'alignment' => Jc::LEFT,
                 'left' => 1440, 'hanging' => 360, 'tabPos' => 1440],
            ],
        ]);
        $phpWord->addNumberingStyle('numberList', [
            'type' => 'multilevel',
            'levels' => [
                ['format' => 'decimal', 'text' => '%1.', 'alignment' => Jc::LEFT,
                 'left' => 720, 'hanging' => 360, 'tabPos' => 720],
                ['format' => 'lowerLetter', 'text' => '%2.', 'alignment' => Jc::LEFT,
                 'left' => 1440, 'hanging' => 360, 'tabPos' => 1440],
            ],
        ]);

        // 表格基础样式（参考 Claude SKILL: 浅灰边框 + cell padding + 表头底色）
        $phpWord->addTableStyle('houseTable', [
            'borderTopSize' => 6, 'borderTopColor' => 'cbd5e1',
            'borderBottomSize' => 6, 'borderBottomColor' => 'cbd5e1',
            'borderLeftSize' => 6, 'borderLeftColor' => 'cbd5e1',
            'borderRightSize' => 6, 'borderRightColor' => 'cbd5e1',
            'borderInsideHSize' => 6, 'borderInsideHColor' => 'e2e8f0',
            'borderInsideVSize' => 6, 'borderInsideVColor' => 'e2e8f0',
            'cellMargin' => 100,
            'unit' => 'dxa',
            'width' => self::CONTENT_W,
        ]);
    }

    private function renderBlock(Section $section, array $block): void {
        $type = (string)($block['type'] ?? '');
        switch ($type) {
            case 'heading':
                $this->renderHeading($section, $block);
                break;
            case 'paragraph':
                $this->renderParagraph($section, $block);
                break;
            case 'list':
                $this->renderList($section, $block);
                break;
            case 'table':
                $this->renderTable($section, $block);
                break;
            case 'page_break':
                $section->addPageBreak();
                break;
            case 'divider':
                $this->renderDivider($section);
                break;
            case 'quote':
                $section->addText(
                    $this->normalizeText((string)($block['text'] ?? '')),
                    'quoteText', 'quotePara'
                );
                break;
            case 'code':
                $this->renderCode($section, $block);
                break;
            case 'title':
                // 兼容：把 title 也当文档大标题处理
                $section->addText(
                    $this->normalizeText((string)($block['text'] ?? '')),
                    'docTitle', 'docTitlePara'
                );
                break;
            default:
                // 未知 type 兜底：如果有 text 字段就当段落
                if (isset($block['text'])) {
                    $section->addText($this->normalizeText((string)$block['text']));
                }
                break;
        }
    }

    private function renderHeading(Section $section, array $block): void {
        $level = (int)($block['level'] ?? 1);
        if ($level < 1) { $level = 1; }
        if ($level > 3) { $level = 3; }
        $text = $this->normalizeText((string)($block['text'] ?? ''));
        if ($text === '') {
            return;
        }
        $section->addTitle($text, $level);
    }

    private function renderParagraph(Section $section, array $block): void {
        $text = $this->normalizeText((string)($block['text'] ?? ''));
        if ($text === '') {
            $section->addTextBreak();
            return;
        }
        $font = [];
        if (!empty($block['bold'])) { $font['bold'] = true; }
        if (!empty($block['italic'])) { $font['italic'] = true; }
        $para = [];
        $align = (string)($block['align'] ?? '');
        if ($align === 'center') { $para['alignment'] = Jc::CENTER; }
        elseif ($align === 'right') { $para['alignment'] = Jc::END; }
        $section->addText($text, $font ?: null, $para ?: null);
    }

    private function renderList(Section $section, array $block): void {
        $items = $block['items'] ?? [];
        if (!is_array($items) || !$items) {
            return;
        }
        $style = ((string)($block['style'] ?? 'bullet')) === 'number' ? 'numberList' : 'bulletList';
        foreach ($items as $item) {
            if (is_array($item)) {
                $item = (string)($item['text'] ?? '');
            }
            $text = $this->normalizeText((string)$item);
            if ($text === '') { continue; }
            $section->addListItem($text, 0, null, $style);
        }
    }

    private function renderTable(Section $section, array $block): void {
        $header = isset($block['header']) && is_array($block['header']) ? $block['header'] : [];
        $rows = isset($block['rows']) && is_array($block['rows']) ? $block['rows'] : [];
        if (!$header && !$rows) {
            return;
        }

        $headerCols = count($header);
        $rowCols = 0;
        foreach ($rows as $r) {
            if (is_array($r) && count($r) > $rowCols) {
                $rowCols = count($r);
            }
        }
        $colCount = max($headerCols, $rowCols);
        if ($colCount === 0) {
            return;
        }
        if ($colCount > 12) {
            $colCount = 12;
        }
        $colWidth = (int)floor(self::CONTENT_W / $colCount);

        $table = $section->addTable('houseTable');

        // 表头
        if ($header) {
            $table->addRow(null, ['tblHeader' => true, 'cantSplit' => true]);
            for ($i = 0; $i < $colCount; $i++) {
                $cell = $table->addCell($colWidth, [
                    'bgColor' => 'f1f5f9',
                    'valign' => 'center',
                ]);
                $cell->addText(
                    $this->normalizeText((string)($header[$i] ?? '')),
                    ['name' => self::FONT_CN, 'size' => 11, 'bold' => true, 'color' => '111827']
                );
            }
        }

        // 数据行
        foreach ($rows as $row) {
            $table->addRow();
            $cells = is_array($row) ? $row : [];
            for ($i = 0; $i < $colCount; $i++) {
                $cell = $table->addCell($colWidth, ['valign' => 'center']);
                $cellText = $this->normalizeText((string)($cells[$i] ?? ''));
                $cell->addText($cellText);
            }
        }
    }

    private function renderDivider(Section $section): void {
        // 用一个带底边框的空段落作分隔线，比 addLine 更稳
        $section->addText('', null, [
            'spaceBefore' => 120,
            'spaceAfter' => 240,
            'borderBottomSize' => 6,
            'borderBottomColor' => 'cbd5e1',
        ]);
    }

    private function renderCode(Section $section, array $block): void {
        $text = (string)($block['text'] ?? '');
        if ($text === '') {
            return;
        }
        // 多行代码逐行加段落，保持等宽字体与缩进
        $lines = preg_split("/\r\n|\r|\n/", $text) ?: [];
        foreach ($lines as $line) {
            $line = $this->normalizeText($line);
            // 给空行也保留行高
            $section->addText($line === '' ? ' ' : $line, 'codeText', 'codePara');
        }
    }

    private function normalizeText(string $text): string {
        $text = (string)$text;
        if ($text === '') {
            return '';
        }
        // 去掉控制字符（保留 \n \r \t）
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > self::MAX_TEXT) {
            $text = mb_substr($text, 0, self::MAX_TEXT, 'UTF-8') . '…';
        }
        return $text;
    }
}
