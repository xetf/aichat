<?php
/**
 * @file admin/includes/graph_tabs.php
 * @brief 概念图谱模块的子页面 tab 导航组件
 *
 * 用法：
 *   page_header('关系类型字典', 'graph');
 *   render_graph_tabs('types');
 */

function render_graph_tabs(string $activeTab = 'types'): void
{
    $tabs = [
        ['key' => 'types',     'label' => '关系类型字典', 'href' => '/admin/pages/graph/types.php'],
        ['key' => 'analysis',  'label' => 'AI 关系分析',  'href' => '/admin/pages/graph/analysis.php'],
        ['key' => 'relations', 'label' => '关系列表',     'href' => '/admin/pages/graph/relations.php'],
    ];
    echo '<div class="graph-tabs">';
    foreach ($tabs as $t) {
        $active = ($t['key'] === $activeTab) ? ' graph-tabs__item--active' : '';
        echo '<a class="graph-tabs__item' . $active . '" href="' . htmlspecialchars($t['href']) . '">'
           . htmlspecialchars($t['label']) . '</a>';
    }
    echo '</div>';
}
