<?php

declare(strict_types=1);

use PhpOffice\PhpPresentation\PhpPresentation;
use PhpOffice\PhpPresentation\DocumentLayout;
use PhpOffice\PhpPresentation\Slide;
use PhpOffice\PhpPresentation\Style\Color;
use PhpOffice\PhpPresentation\Style\Alignment;
use PhpOffice\PhpPresentation\Style\Fill;
use PhpOffice\PhpPresentation\Style\Bullet;
use PhpOffice\PhpPresentation\Shape\RichText\Paragraph;
use PhpOffice\PhpPresentation\IOFactory;

/**
 * 把「JSON 演示文稿树」翻译成 pptx 二进制。
 *
 * 输入 schema：
 * {
 *   "title": "可选：演示文稿名",
 *   "theme": "midnight|forest|coral|terracotta|ocean|charcoal|teal|berry|sage|cherry",
 *   "slides": [
 *     { "layout": "title",    "title": "...", "subtitle": "..." },
 *     { "layout": "section",  "title": "..." },
 *     { "layout": "content",  "title": "...", "body": ["要点1","要点2"] },
 *     { "layout": "two_column","title": "...", "left": [...], "right": [...] },
 *     { "layout": "stat",     "title": "...", "stats": [{"value":"120K","label":"DAU"}] },
 *     { "layout": "table",    "title": "...", "table": {"header":[...],"rows":[[...]]} },
 *     { "layout": "quote",    "text": "...", "author": "..." },
 *     { "layout": "closing",  "title": "...", "subtitle": "..." }
 *   ]
 * }
 *
 * 设计原则（参考 Claude pptx SKILL）：
 * - 每个主题有 5 个颜色变量，统一应用，文本对比度有保障
 * - title / section / closing 用深色背景，content 系用浅色背景，形成 sandwich 结构
 * - 标题用大字号粗体，正文左对齐
 * - 不画标题下划线（AI 生成痕迹）
 * - 字体配对：中文 Microsoft YaHei + 西文 Calibri
 */
class ChatPptxBuilder {

    private const MAX_SLIDES = 60;
    private const MAX_TEXT = 4000;

    /** 16:9 slide 在 PhpPresentation 中的像素尺寸（默认 96 DPI） */
    private const SLIDE_W = 960;
    private const SLIDE_H = 540;
    /** 左右上下边距 */
    private const MARGIN_X = 60;
    private const MARGIN_Y = 50;

    private const FONT_CN = 'Microsoft YaHei';
    private const FONT_EN_HEAD = 'Calibri';
    private const FONT_EN_BODY = 'Calibri Light';

    /** Claude pptx SKILL 的 10 个调色板 */
    private const PALETTES = [
        'midnight'   => ['primary'=>'1E2761','secondary'=>'CADCFC','accent'=>'FFFFFF','dark'=>'141B3F','light'=>'F7F9FE'],
        'forest'     => ['primary'=>'2C5F2D','secondary'=>'97BC62','accent'=>'F5F5F5','dark'=>'1F4220','light'=>'F8FAF5'],
        'coral'      => ['primary'=>'F96167','secondary'=>'F9E795','accent'=>'2F3C7E','dark'=>'2F3C7E','light'=>'FFF7F7'],
        'terracotta' => ['primary'=>'B85042','secondary'=>'E7E8D1','accent'=>'A7BEAE','dark'=>'7A3329','light'=>'FAF7F2'],
        'ocean'      => ['primary'=>'065A82','secondary'=>'1C7293','accent'=>'21295C','dark'=>'0B2545','light'=>'F0F6FA'],
        'charcoal'   => ['primary'=>'36454F','secondary'=>'F2F2F2','accent'=>'212121','dark'=>'212121','light'=>'F9F9F9'],
        'teal'       => ['primary'=>'028090','secondary'=>'00A896','accent'=>'02C39A','dark'=>'013D49','light'=>'F0FAF9'],
        'berry'      => ['primary'=>'6D2E46','secondary'=>'A26769','accent'=>'ECE2D0','dark'=>'42182B','light'=>'F9F4EE'],
        'sage'       => ['primary'=>'84B59F','secondary'=>'69A297','accent'=>'50808E','dark'=>'2F4A45','light'=>'F4F8F6'],
        'cherry'     => ['primary'=>'990011','secondary'=>'FCF6F5','accent'=>'2F3C7E','dark'=>'5A0009','light'=>'FFFAF9'],
    ];

    public function build(array $tree): string {
        $slides = $tree['slides'] ?? [];
        if (!is_array($slides) || !$slides) {
            throw new InvalidArgumentException('pptx 文档树缺少 slides');
        }
        if (count($slides) > self::MAX_SLIDES) {
            throw new InvalidArgumentException('pptx 幻灯片数超过限制 (' . self::MAX_SLIDES . ')');
        }

        $prev = error_reporting();
        error_reporting($prev & ~E_DEPRECATED & ~E_USER_DEPRECATED);
        try {
            return $this->buildInternal($tree);
        } finally {
            error_reporting($prev);
        }
    }

    private function buildInternal(array $tree): string {
        $pres = new PhpPresentation();
        $pres->getLayout()->setDocumentLayout(DocumentLayout::LAYOUT_SCREEN_16X9);

        $title = (string)($tree['title'] ?? '');
        if ($title !== '') {
            $pres->getDocumentProperties()->setTitle($this->normalizeText($title));
        }
        $pres->getDocumentProperties()->setCreator('Chat Assistant');

        $themeKey = strtolower((string)($tree['theme'] ?? 'midnight'));
        if (!isset(self::PALETTES[$themeKey])) {
            $themeKey = 'midnight';
        }
        $palette = self::PALETTES[$themeKey];

        // PhpPresentation 默认创建 1 张空 slide，先删除再统一新建
        if ($pres->getSlideCount() > 0) {
            $pres->removeSlideByIndex(0);
        }

        foreach ($tree['slides'] as $slideDef) {
            if (!is_array($slideDef)) {
                continue;
            }
            $slide = $pres->createSlide();
            $this->renderSlide($slide, $slideDef, $palette);
        }

        if ($pres->getSlideCount() === 0) {
            $slide = $pres->createSlide();
            $this->renderTitleSlide($slide, ['title' => '(空演示文稿)'], $palette, false);
        }

        $writer = IOFactory::createWriter($pres, 'PowerPoint2007');
        ob_start();
        $writer->save('php://output');
        $bin = ob_get_clean();
        if (!is_string($bin) || $bin === '') {
            throw new RuntimeException('pptx 写出失败：内容为空');
        }
        return $bin;
    }

    private function renderSlide(Slide $slide, array $def, array $palette): void {
        $layout = (string)($def['layout'] ?? 'content');
        switch ($layout) {
            case 'title':
                $this->renderTitleSlide($slide, $def, $palette, false);
                break;
            case 'closing':
                $this->renderTitleSlide($slide, $def, $palette, true);
                break;
            case 'section':
                $this->renderSectionSlide($slide, $def, $palette);
                break;
            case 'two_column':
                $this->renderTwoColumnSlide($slide, $def, $palette);
                break;
            case 'stat':
                $this->renderStatSlide($slide, $def, $palette);
                break;
            case 'table':
                $this->renderTableSlide($slide, $def, $palette);
                break;
            case 'quote':
                $this->renderQuoteSlide($slide, $def, $palette);
                break;
            case 'content':
            default:
                $this->renderContentSlide($slide, $def, $palette);
                break;
        }
    }

    // -----------------------------------------------------------
    // 各种 layout
    // -----------------------------------------------------------

    private function renderTitleSlide(Slide $slide, array $def, array $palette, bool $isClosing): void {
        $this->setBackground($slide, $palette['dark']);

        $title = $this->normalizeText((string)($def['title'] ?? ($isClosing ? '感谢观看' : '')));
        $subtitle = $this->normalizeText((string)($def['subtitle'] ?? ''));

        // 主标题：居中，大号白字
        $titleShape = $slide->createRichTextShape();
        $titleShape->setWidth(self::SLIDE_W - 2 * self::MARGIN_X)
            ->setHeight(120)
            ->setOffsetX(self::MARGIN_X)
            ->setOffsetY(180);
        $this->setShapeAlignment($titleShape, Alignment::HORIZONTAL_CENTER);
        $titleRun = $titleShape->createTextRun($title);
        $this->setFont($titleRun, 44, true, 'FFFFFF');

        if ($subtitle !== '') {
            $subShape = $slide->createRichTextShape();
            $subShape->setWidth(self::SLIDE_W - 2 * self::MARGIN_X)
                ->setHeight(60)
                ->setOffsetX(self::MARGIN_X)
                ->setOffsetY(320);
            $this->setShapeAlignment($subShape, Alignment::HORIZONTAL_CENTER);
            $subRun = $subShape->createTextRun($subtitle);
            $this->setFont($subRun, 20, false, $palette['secondary']);
        }
    }

    private function renderSectionSlide(Slide $slide, array $def, array $palette): void {
        $this->setBackground($slide, $palette['primary']);
        $title = $this->normalizeText((string)($def['title'] ?? ''));

        $shape = $slide->createRichTextShape();
        $shape->setWidth(self::SLIDE_W - 2 * self::MARGIN_X)
            ->setHeight(120)
            ->setOffsetX(self::MARGIN_X)
            ->setOffsetY(210);
        $this->setShapeAlignment($shape, Alignment::HORIZONTAL_CENTER);
        $run = $shape->createTextRun($title);
        $this->setFont($run, 40, true, 'FFFFFF');
    }

    private function renderContentSlide(Slide $slide, array $def, array $palette): void {
        $this->setBackground($slide, $palette['light']);
        $this->renderTitleBar($slide, (string)($def['title'] ?? ''), $palette);

        $body = isset($def['body']) && is_array($def['body']) ? $def['body'] : [];
        if (!$body && !empty($def['text'])) {
            // 兼容 text 字段当单段
            $body = [(string)$def['text']];
        }
        if (!$body) {
            return;
        }
        $this->renderBulletList(
            $slide,
            $body,
            self::MARGIN_X,
            140,
            self::SLIDE_W - 2 * self::MARGIN_X,
            self::SLIDE_H - 140 - self::MARGIN_Y,
            $palette
        );
    }

    private function renderTwoColumnSlide(Slide $slide, array $def, array $palette): void {
        $this->setBackground($slide, $palette['light']);
        $this->renderTitleBar($slide, (string)($def['title'] ?? ''), $palette);

        $left = isset($def['left']) && is_array($def['left']) ? $def['left'] : [];
        $right = isset($def['right']) && is_array($def['right']) ? $def['right'] : [];

        $colW = (self::SLIDE_W - 3 * self::MARGIN_X) / 2;
        $bodyY = 140;
        $bodyH = self::SLIDE_H - $bodyY - self::MARGIN_Y;

        if ($left) {
            $this->renderBulletList($slide, $left, self::MARGIN_X, $bodyY, (int)$colW, $bodyH, $palette);
        }
        if ($right) {
            $rightX = (int)(self::MARGIN_X + $colW + self::MARGIN_X);
            $this->renderBulletList($slide, $right, $rightX, $bodyY, (int)$colW, $bodyH, $palette);
        }
    }

    private function renderStatSlide(Slide $slide, array $def, array $palette): void {
        $this->setBackground($slide, $palette['light']);
        $this->renderTitleBar($slide, (string)($def['title'] ?? ''), $palette);

        $stats = isset($def['stats']) && is_array($def['stats']) ? array_slice($def['stats'], 0, 4) : [];
        if (!$stats) {
            return;
        }
        $count = count($stats);
        $contentWidth = self::SLIDE_W - 2 * self::MARGIN_X;
        $gap = 24;
        $cellW = (int)(($contentWidth - ($count - 1) * $gap) / $count);
        $valueY = 200;
        $labelY = 320;

        $x = self::MARGIN_X;
        foreach ($stats as $stat) {
            if (!is_array($stat)) { $x += $cellW + $gap; continue; }
            $valueShape = $slide->createRichTextShape();
            $valueShape->setWidth($cellW)->setHeight(110)
                ->setOffsetX($x)->setOffsetY($valueY);
            $this->setShapeAlignment($valueShape, Alignment::HORIZONTAL_CENTER);
            $valueRun = $valueShape->createTextRun($this->normalizeText((string)($stat['value'] ?? '')));
            $this->setFont($valueRun, 60, true, $palette['primary']);

            $labelShape = $slide->createRichTextShape();
            $labelShape->setWidth($cellW)->setHeight(40)
                ->setOffsetX($x)->setOffsetY($labelY);
            $this->setShapeAlignment($labelShape, Alignment::HORIZONTAL_CENTER);
            $labelRun = $labelShape->createTextRun($this->normalizeText((string)($stat['label'] ?? '')));
            $this->setFont($labelRun, 16, false, $palette['dark']);

            $x += $cellW + $gap;
        }
    }

    private function renderTableSlide(Slide $slide, array $def, array $palette): void {
        $this->setBackground($slide, $palette['light']);
        $this->renderTitleBar($slide, (string)($def['title'] ?? ''), $palette);

        $tableDef = isset($def['table']) && is_array($def['table']) ? $def['table'] : [];
        $header = isset($tableDef['header']) && is_array($tableDef['header']) ? $tableDef['header'] : [];
        $rows = isset($tableDef['rows']) && is_array($tableDef['rows']) ? $tableDef['rows'] : [];

        $headerCols = count($header);
        $maxRowCols = 0;
        foreach ($rows as $r) {
            if (is_array($r) && count($r) > $maxRowCols) {
                $maxRowCols = count($r);
            }
        }
        $colCount = max($headerCols, $maxRowCols);
        if ($colCount <= 0) {
            return;
        }
        if ($colCount > 8) { $colCount = 8; }

        $shape = $slide->createTableShape($colCount);
        $shape->setWidth(self::SLIDE_W - 2 * self::MARGIN_X)
            ->setHeight(280)
            ->setOffsetX(self::MARGIN_X)
            ->setOffsetY(150);

        // 表头
        if ($header) {
            $row = $shape->createRow();
            $row->setHeight(36);
            for ($i = 0; $i < $colCount; $i++) {
                $cell = $row->nextCell();
                $cell->getFill()->setFillType(Fill::FILL_SOLID)
                    ->setStartColor(new Color('FF' . $palette['primary']));
                $para = $cell->createParagraph();
                $para->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
                $run = $para->createTextRun($this->normalizeText((string)($header[$i] ?? '')));
                $this->setFont($run, 14, true, 'FFFFFF');
            }
        }

        // 数据行
        foreach ($rows as $rowIndex => $rowData) {
            $row = $shape->createRow();
            $row->setHeight(30);
            $cells = is_array($rowData) ? $rowData : [];
            for ($i = 0; $i < $colCount; $i++) {
                $cell = $row->nextCell();
                // 斑马纹
                if ($rowIndex % 2 === 0) {
                    $cell->getFill()->setFillType(Fill::FILL_SOLID)
                        ->setStartColor(new Color('FFFAFBFC'));
                }
                $para = $cell->createParagraph();
                $run = $para->createTextRun($this->normalizeText((string)($cells[$i] ?? '')));
                $this->setFont($run, 12, false, $palette['dark']);
            }
        }
    }

    private function renderQuoteSlide(Slide $slide, array $def, array $palette): void {
        $this->setBackground($slide, $palette['light']);
        $text = $this->normalizeText((string)($def['text'] ?? ''));
        $author = $this->normalizeText((string)($def['author'] ?? ''));

        $quoteShape = $slide->createRichTextShape();
        $quoteShape->setWidth(self::SLIDE_W - 2 * self::MARGIN_X)
            ->setHeight(280)
            ->setOffsetX(self::MARGIN_X)
            ->setOffsetY(120);
        $this->setShapeAlignment($quoteShape, Alignment::HORIZONTAL_CENTER);
        $quoteRun = $quoteShape->createTextRun('「' . $text . '」');
        $this->setFont($quoteRun, 30, false, $palette['primary']);
        $this->italicize($quoteRun);

        if ($author !== '') {
            $authShape = $slide->createRichTextShape();
            $authShape->setWidth(self::SLIDE_W - 2 * self::MARGIN_X)
                ->setHeight(40)
                ->setOffsetX(self::MARGIN_X)
                ->setOffsetY(420);
            $this->setShapeAlignment($authShape, Alignment::HORIZONTAL_CENTER);
            $authRun = $authShape->createTextRun('—— ' . $author);
            $this->setFont($authRun, 16, false, $palette['dark']);
        }
    }

    // -----------------------------------------------------------
    // 工具函数
    // -----------------------------------------------------------

    private function renderTitleBar(Slide $slide, string $title, array $palette): void {
        $title = $this->normalizeText($title);
        if ($title === '') {
            return;
        }
        $shape = $slide->createRichTextShape();
        $shape->setWidth(self::SLIDE_W - 2 * self::MARGIN_X)
            ->setHeight(70)
            ->setOffsetX(self::MARGIN_X)
            ->setOffsetY(40);
        $this->setShapeAlignment($shape, Alignment::HORIZONTAL_LEFT);
        $run = $shape->createTextRun($title);
        $this->setFont($run, 28, true, $palette['dark']);
    }

    private function renderBulletList(
        Slide $slide,
        array $items,
        int $x, int $y, int $w, int $h,
        array $palette
    ): void {
        $shape = $slide->createRichTextShape();
        $shape->setWidth($w)->setHeight($h)
            ->setOffsetX($x)->setOffsetY($y);

        $first = true;
        foreach ($items as $item) {
            $text = is_array($item) ? (string)($item['text'] ?? '') : (string)$item;
            $text = $this->normalizeText($text);
            if ($text === '') { continue; }

            if ($first) {
                $para = $shape->getActiveParagraph();
                $first = false;
            } else {
                $para = $shape->createParagraph();
            }
            $para->getAlignment()->setHorizontal(Alignment::HORIZONTAL_LEFT);
            $para->getAlignment()->setIndent(-30);
            $para->getAlignment()->setMarginLeft(36);

            // 项目符号
            $bullet = $para->getBulletStyle();
            $bullet->setBulletType(Bullet::TYPE_BULLET);
            $bullet->setBulletChar('•');
            $bullet->setBulletColor(new Color('FF' . $palette['primary']));

            $run = $para->createTextRun($text);
            $this->setFont($run, 18, false, $palette['dark']);
        }
    }

    private function setBackground(Slide $slide, string $hexRGB): void {
        $bg = new \PhpOffice\PhpPresentation\Slide\Background\Color();
        $bg->setColor(new Color('FF' . ltrim($hexRGB, '#')));
        $slide->setBackground($bg);
    }

    private function setShapeAlignment(\PhpOffice\PhpPresentation\Shape\RichText $shape, string $align): void {
        $shape->getActiveParagraph()->getAlignment()->setHorizontal($align);
    }

    private function setFont(\PhpOffice\PhpPresentation\Shape\RichText\TextElement $run, int $size, bool $bold, string $hexRGB): void {
        $font = $run->getFont();
        $font->setName(self::FONT_CN);
        $font->setSize($size);
        $font->setBold($bold);
        $font->setColor(new Color('FF' . ltrim($hexRGB, '#')));
    }

    private function italicize(\PhpOffice\PhpPresentation\Shape\RichText\TextElement $run): void {
        $run->getFont()->setItalic(true);
    }

    private function normalizeText(string $text): string {
        if ($text === '') {
            return '';
        }
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text) ?? $text;
        if (function_exists('mb_strlen') && mb_strlen($text, 'UTF-8') > self::MAX_TEXT) {
            $text = mb_substr($text, 0, self::MAX_TEXT, 'UTF-8') . '…';
        }
        return $text;
    }
}
