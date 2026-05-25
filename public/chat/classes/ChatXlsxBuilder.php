<?php

declare(strict_types=1);

use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;

/**
 * 把「JSON 工作簿树」翻译成 xlsx 二进制。
 *
 * 输入 schema：
 * {
 *   "title": "可选：工作簿名（用于文件名兜底）",
 *   "sheets": [
 *     {
 *       "name": "工作表1",
 *       "frozen_header": true,
 *       "columns": [
 *         {"header": "日期", "key": "date", "width": 14, "format": "date"},
 *         {"header": "收入(¥)", "key": "revenue", "width": 14, "format": "currency"},
 *         {"header": "增长率", "key": "growth", "width": 10, "format": "percent"},
 *         {"header": "备注", "key": "note", "width": 30}
 *       ],
 *       "rows": [
 *         {"date": "2026-01-01", "revenue": 12000, "growth": 0.15, "note": "..."},
 *         ...
 *       ],
 *       "summary": {
 *         "label": "合计",
 *         "formulas": {"revenue": "SUM", "growth": "AVERAGE"}
 *       }
 *     }
 *   ]
 * }
 *
 * 支持的 format（参考 Claude xlsx SKILL 的格式标准）：
 * - text         纯文本（@）
 * - integer      千分位整数
 * - decimal      千分位 2 位小数
 * - currency     人民币（红负，零为 -）
 * - currency_usd 美元（红负，零为 -）
 * - percent      百分比 1 位小数
 * - date         yyyy-mm-dd
 * - datetime     yyyy-mm-dd hh:mm
 * - time         hh:mm
 *
 * summary.formulas 的值是聚合函数名：SUM / AVERAGE / MAX / MIN / COUNT / MEDIAN。
 */
class ChatXlsxBuilder {

    private const MAX_SHEETS = 20;
    private const MAX_ROWS_PER_SHEET = 5000;
    private const MAX_COLS_PER_SHEET = 50;
    private const MAX_TEXT = 32000;

    private const FONT_CN = 'Microsoft YaHei';
    private const FONT_EN = 'Arial';

    /** 表头底色：浅灰蓝 */
    private const HEADER_BG = 'F1F5F9';
    /** 表头描边：中灰 */
    private const HEADER_TEXT = '111827';
    /** 普通边框：浅灰 */
    private const BORDER_COLOR = 'E2E8F0';
    /** 合计行底色：更浅的灰 */
    private const SUMMARY_BG = 'F8FAFC';

    /** format key → Excel format string */
    private const FORMATS = [
        'text' => '@',
        'integer' => '#,##0;[Red](#,##0);-',
        'decimal' => '#,##0.00;[Red](#,##0.00);-',
        'currency' => '"¥"#,##0;[Red]("¥"#,##0);-',
        'currency_usd' => '"$"#,##0;[Red]("$"#,##0);-',
        'percent' => '0.0%;[Red]-0.0%;-',
        'date' => 'yyyy-mm-dd',
        'datetime' => 'yyyy-mm-dd hh:mm',
        'time' => 'hh:mm',
    ];

    public function build(array $tree): string {
        $sheets = $tree['sheets'] ?? [];
        if (!is_array($sheets) || !$sheets) {
            throw new InvalidArgumentException('xlsx 文档树缺少 sheets');
        }
        if (count($sheets) > self::MAX_SHEETS) {
            throw new InvalidArgumentException('xlsx 工作表数超过限制 (' . self::MAX_SHEETS . ')');
        }

        // PHP 8.5 上 PhpSpreadsheet 1.30 有 deprecated 噪音，包住屏蔽
        $prev = error_reporting();
        error_reporting($prev & ~E_DEPRECATED & ~E_USER_DEPRECATED);
        try {
            return $this->buildInternal($tree);
        } finally {
            error_reporting($prev);
        }
    }

    private function buildInternal(array $tree): string {
        $spreadsheet = new Spreadsheet();
        // 移除默认 sheet，后面统一新建
        $spreadsheet->removeSheetByIndex(0);

        // 文档属性
        $title = (string)($tree['title'] ?? '');
        if ($title !== '') {
            $spreadsheet->getProperties()->setTitle($this->normalizeText($title));
        }
        $spreadsheet->getProperties()->setCreator('Chat Assistant');

        $usedNames = [];
        $sheetIndex = 0;
        foreach ($tree['sheets'] as $sheetDef) {
            if (!is_array($sheetDef)) {
                continue;
            }
            $name = $this->normalizeSheetName(
                (string)($sheetDef['name'] ?? ''),
                $sheetIndex + 1,
                $usedNames
            );
            $worksheet = $spreadsheet->createSheet($sheetIndex);
            $worksheet->setTitle($name);
            $this->renderSheet($worksheet, $sheetDef);
            $sheetIndex++;
        }

        // 没生成任何 sheet：补一个空 sheet 避免 0 sheet 异常
        if ($spreadsheet->getSheetCount() === 0) {
            $worksheet = $spreadsheet->createSheet(0);
            $worksheet->setTitle('Sheet1');
            $worksheet->setCellValue('A1', '(无数据)');
        }

        $spreadsheet->setActiveSheetIndex(0);

        $writer = new XlsxWriter($spreadsheet);
        ob_start();
        $writer->save('php://output');
        $bin = ob_get_clean();
        if (!is_string($bin) || $bin === '') {
            throw new RuntimeException('xlsx 写出失败：内容为空');
        }
        // 释放内存
        $spreadsheet->disconnectWorksheets();
        unset($spreadsheet);
        return $bin;
    }

    private function renderSheet(\PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet, array $def): void {
        $columns = isset($def['columns']) && is_array($def['columns']) ? $def['columns'] : [];
        $rows = isset($def['rows']) && is_array($def['rows']) ? $def['rows'] : [];
        if (!$columns) {
            $sheet->setCellValue('A1', '(无列定义)');
            return;
        }
        $columns = array_slice($columns, 0, self::MAX_COLS_PER_SHEET);
        $rows = array_slice($rows, 0, self::MAX_ROWS_PER_SHEET);

        // ===== 1. 表头 =====
        $col = 1;
        foreach ($columns as $columnDef) {
            $header = $this->normalizeText((string)($columnDef['header'] ?? ''));
            $sheet->setCellValueByColumnAndRow($col, 1, $header);
            // 列宽
            $width = (float)($columnDef['width'] ?? 0);
            if ($width <= 0) {
                $width = max(10, min(40, mb_strlen($header, 'UTF-8') * 2.2 + 4));
            }
            $sheet->getColumnDimensionByColumn($col)->setWidth($width);
            $col++;
        }
        // 表头样式
        $lastColLetter = Coordinate::stringFromColumnIndex(count($columns));
        $headerRange = "A1:{$lastColLetter}1";
        $sheet->getStyle($headerRange)->applyFromArray([
            'font' => [
                'name' => self::FONT_CN,
                'size' => 11,
                'bold' => true,
                'color' => ['rgb' => self::HEADER_TEXT],
            ],
            'fill' => [
                'fillType' => Fill::FILL_SOLID,
                'startColor' => ['rgb' => self::HEADER_BG],
            ],
            'alignment' => [
                'horizontal' => Alignment::HORIZONTAL_CENTER,
                'vertical' => Alignment::VERTICAL_CENTER,
                'wrapText' => true,
            ],
            'borders' => [
                'allBorders' => [
                    'borderStyle' => Border::BORDER_THIN,
                    'color' => ['rgb' => self::BORDER_COLOR],
                ],
            ],
        ]);
        $sheet->getRowDimension(1)->setRowHeight(26);

        // ===== 2. 数据行 =====
        $rowNumber = 2;
        foreach ($rows as $rowData) {
            $col = 1;
            foreach ($columns as $columnDef) {
                $key = (string)($columnDef['key'] ?? '');
                $format = (string)($columnDef['format'] ?? 'text');
                $rawValue = null;
                if ($key !== '' && is_array($rowData) && array_key_exists($key, $rowData)) {
                    $rawValue = $rowData[$key];
                }
                $this->writeCell($sheet, $col, $rowNumber, $rawValue, $format);
                $col++;
            }
            // 行底色斑马纹（偶数行）
            if (($rowNumber % 2) === 1) {
                $sheet->getStyle("A{$rowNumber}:{$lastColLetter}{$rowNumber}")->applyFromArray([
                    'fill' => [
                        'fillType' => Fill::FILL_SOLID,
                        'startColor' => ['rgb' => 'FAFBFC'],
                    ],
                ]);
            }
            $rowNumber++;
        }

        $lastDataRow = $rowNumber - 1;

        // 列格式 + 边框（覆盖整列数据区）
        if ($lastDataRow >= 2) {
            $col = 1;
            foreach ($columns as $columnDef) {
                $format = (string)($columnDef['format'] ?? 'text');
                $colLetter = Coordinate::stringFromColumnIndex($col);
                $range = "{$colLetter}2:{$colLetter}{$lastDataRow}";
                $excelFormat = self::FORMATS[$format] ?? '@';
                $align = $this->alignmentFor($format);
                $sheet->getStyle($range)->applyFromArray([
                    'font' => [
                        'name' => self::FONT_CN,
                        'size' => 11,
                    ],
                    'numberFormat' => [
                        'formatCode' => $excelFormat,
                    ],
                    'alignment' => [
                        'horizontal' => $align,
                        'vertical' => Alignment::VERTICAL_CENTER,
                        'wrapText' => false,
                    ],
                    'borders' => [
                        'allBorders' => [
                            'borderStyle' => Border::BORDER_THIN,
                            'color' => ['rgb' => self::BORDER_COLOR],
                        ],
                    ],
                ]);
                $col++;
            }
        }

        // ===== 3. 合计行（可选） =====
        $summary = isset($def['summary']) && is_array($def['summary']) ? $def['summary'] : null;
        if ($summary && $lastDataRow >= 2) {
            $summaryRow = $rowNumber;
            $col = 1;
            $firstColLabelKey = (string)($columns[0]['key'] ?? '');
            foreach ($columns as $i => $columnDef) {
                $key = (string)($columnDef['key'] ?? '');
                $format = (string)($columnDef['format'] ?? 'text');
                $colLetter = Coordinate::stringFromColumnIndex($col);
                if ($i === 0) {
                    // 第一列写标签
                    $label = $this->normalizeText((string)($summary['label'] ?? '合计'));
                    $sheet->setCellValue("{$colLetter}{$summaryRow}", $label);
                } elseif (isset($summary['formulas'][$key])) {
                    $func = strtoupper((string)$summary['formulas'][$key]);
                    if (!in_array($func, ['SUM', 'AVERAGE', 'MAX', 'MIN', 'COUNT', 'MEDIAN'], true)) {
                        $func = 'SUM';
                    }
                    $formula = "={$func}({$colLetter}2:{$colLetter}{$lastDataRow})";
                    $sheet->setCellValueExplicit("{$colLetter}{$summaryRow}", $formula, DataType::TYPE_FORMULA);
                    $sheet->getStyle("{$colLetter}{$summaryRow}")->getNumberFormat()
                        ->setFormatCode(self::FORMATS[$format] ?? '@');
                }
                $col++;
            }
            $sheet->getStyle("A{$summaryRow}:{$lastColLetter}{$summaryRow}")->applyFromArray([
                'font' => [
                    'name' => self::FONT_CN,
                    'size' => 11,
                    'bold' => true,
                ],
                'fill' => [
                    'fillType' => Fill::FILL_SOLID,
                    'startColor' => ['rgb' => self::SUMMARY_BG],
                ],
                'alignment' => [
                    'vertical' => Alignment::VERTICAL_CENTER,
                ],
                'borders' => [
                    'top' => [
                        'borderStyle' => Border::BORDER_MEDIUM,
                        'color' => ['rgb' => '94A3B8'],
                    ],
                    'allBorders' => [
                        'borderStyle' => Border::BORDER_THIN,
                        'color' => ['rgb' => self::BORDER_COLOR],
                    ],
                ],
            ]);
        }

        // ===== 4. 冻结表头 =====
        if (!isset($def['frozen_header']) || $def['frozen_header']) {
            $sheet->freezePane('A2');
        }

        // 默认行高
        $sheet->getDefaultRowDimension()->setRowHeight(20);
    }

    private function writeCell(
        \PhpOffice\PhpSpreadsheet\Worksheet\Worksheet $sheet,
        int $col,
        int $row,
        $rawValue,
        string $format
    ): void {
        $colLetter = Coordinate::stringFromColumnIndex($col);
        $coord = "{$colLetter}{$row}";

        if ($rawValue === null || $rawValue === '') {
            $sheet->setCellValueExplicit($coord, '', DataType::TYPE_NULL);
            return;
        }

        // 字符串里如果以 = 开头当作公式（让模型可以写自定义 formula）
        if (is_string($rawValue) && strlen($rawValue) > 1 && $rawValue[0] === '=') {
            $sheet->setCellValueExplicit($coord, $rawValue, DataType::TYPE_FORMULA);
            return;
        }

        switch ($format) {
            case 'integer':
            case 'decimal':
            case 'currency':
            case 'currency_usd':
            case 'percent':
                if (is_numeric($rawValue)) {
                    $sheet->setCellValueExplicit($coord, (float)$rawValue, DataType::TYPE_NUMERIC);
                } else {
                    $sheet->setCellValue($coord, $this->normalizeText((string)$rawValue));
                }
                break;
            case 'date':
            case 'datetime':
            case 'time':
                $excelSerial = $this->toExcelDate((string)$rawValue, $format);
                if ($excelSerial !== null) {
                    $sheet->setCellValueExplicit($coord, $excelSerial, DataType::TYPE_NUMERIC);
                } else {
                    $sheet->setCellValue($coord, $this->normalizeText((string)$rawValue));
                }
                break;
            case 'text':
            default:
                $text = $this->normalizeText((string)$rawValue);
                $sheet->setCellValueExplicit($coord, $text, DataType::TYPE_STRING);
                break;
        }
    }

    private function toExcelDate(string $value, string $kind): ?float {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        try {
            $dt = new DateTime($value);
        } catch (Throwable $ignored) {
            return null;
        }
        // PhpSpreadsheet 提供的辅助：DateTime → Excel serial
        return (float)\PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel($dt);
    }

    private function alignmentFor(string $format): string {
        switch ($format) {
            case 'integer':
            case 'decimal':
            case 'currency':
            case 'currency_usd':
            case 'percent':
                return Alignment::HORIZONTAL_RIGHT;
            case 'date':
            case 'datetime':
            case 'time':
                return Alignment::HORIZONTAL_CENTER;
            default:
                return Alignment::HORIZONTAL_LEFT;
        }
    }

    private function normalizeSheetName(string $name, int $fallbackIndex, array &$used): string {
        $name = trim($name);
        if ($name === '') {
            $name = '工作表' . $fallbackIndex;
        }
        // Excel sheet 名称非法字符
        $name = str_replace(['\\', '/', '?', '*', '[', ']', ':'], '-', $name);
        if (function_exists('mb_substr')) {
            $name = mb_substr($name, 0, 31, 'UTF-8');
        } else {
            $name = substr($name, 0, 31);
        }
        // 去重
        $base = $name;
        $i = 2;
        while (in_array($name, $used, true)) {
            $name = mb_substr($base, 0, 28, 'UTF-8') . '(' . $i . ')';
            $i++;
            if ($i > 99) { break; }
        }
        $used[] = $name;
        return $name;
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
