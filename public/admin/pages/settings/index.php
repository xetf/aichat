<?php
/**
 * @file admin/pages/settings/index.php
 * @brief 系统配置页 — JS fetch 调用已有 api/admin/settings.php
 */

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';

page_header('系统配置', 'settings');
?>

<div class="page-header"><h1>系统配置</h1></div>

<div class="card">
    <div class="card-body" id="settings-body">
        <p style="color:#aaa;text-align:center;padding:40px 0;">加载中...</p>
    </div>
</div>

<script>
(function () {
    var container = document.getElementById('settings-body');

    var settingDefs = [
        { key: 'auth.registration_enabled',  label: '开放注册',        desc: '允许新用户自行注册账号', group: '注册与登录' },
        { key: 'ai.guest_usage_enabled',     label: '允许访客使用AI',   desc: '未登录用户是否可以使用AI功能', group: 'AI 设置' },
        { key: 'ai.realtime_generation_enabled', label: '允许实时AI生成', desc: '用户搜索无结果时是否允许AI实时生成内容', group: 'AI 设置' },
        { key: 'ai.daily_user_limit',        label: '每日AI调用限额',   desc: '每用户每日最大AI调用次数 (0=不限制)', group: 'AI 设置', type: 'number' },
        { key: 'content.auto_publish_ai_generated', label: 'AI内容自动发布', desc: 'AI生成的内容是否自动发布（关闭则需后台审核）', group: '内容发布' },
        { key: 'content.show_all_concepts',   label: '星图展示全库概念',   desc: '开启后首页星图展示所有人探索过的概念，关闭则仅展示本用户探索过的', group: '内容发布' },
        { key: 'content.graph_show_all',      label: '图谱展示全库关系',   desc: '开启后概念图谱（/graph.php）展示全库已发布关系；关闭则仅展示当前用户探索过概念之间的关系', group: '内容发布' },
        { key: 'site.maintenance_mode',      label: '维护模式',        desc: '开启后前台显示维护页面', group: '站点设置' },
    ];

    var currentSettings = {};

    function loadSettings() {
        Admin.fetchJson('/api/admin/settings.php')
            .then(function (data) {
                if (!data.success) { container.innerHTML = '<p style="color:#ff4d4f;">加载失败</p>'; return; }
                var list = data.data.settings || [];
                list.forEach(function (s) {
                    currentSettings[s.setting_key] = s.display_value !== undefined ? s.display_value : s.setting_value;
                });

                var groups = {};
                settingDefs.forEach(function (def) {
                    var g = def.group;
                    if (!groups[g]) groups[g] = [];
                    groups[g].push(def);
                });

                var html = '';
                for (var groupName in groups) {
                    html += '<div class="settings-group">';
                    html += '<div class="settings-group-title">' + Admin.escapeHtml(groupName) + '</div>';
                    groups[groupName].forEach(function (def) {
                        var val = currentSettings[def.key];
                        if (val === undefined) val = '';
                        html += '<div class="setting-row">';
                        html += '<div><div class="setting-label">' + Admin.escapeHtml(def.label) + '</div>';
                        html += '<div class="setting-desc">' + Admin.escapeHtml(def.desc) + '</div></div>';

                        if (def.type === 'number') {
                            html += '<input type="number" id="set-' + def.key + '" value="' + val
                                 + '" style="width:100px;padding:4px 8px;border:1px solid #d9d9d9;border-radius:4px;">';
                        } else {
                            var checked = (val === true || val === 'true' || val === '1') ? ' checked' : '';
                            html += '<label class="toggle-switch">'
                                 + '<input type="checkbox" id="set-' + def.key + '"' + checked + '>'
                                 + '<span class="toggle-slider"></span></label>';
                        }
                        html += '</div>';
                    });
                    html += '</div>';
                }

                html += '<div class="form-actions">';
                html += '<button class="btn btn-primary" id="btn-save-all">保存全部配置</button>';
                html += '<span id="save-status" style="margin-left:12px;font-size:13px;color:#888;"></span>';
                html += '</div>';

                container.innerHTML = html;

                document.getElementById('btn-save-all').addEventListener('click', saveAll);
            })
            .catch(function (err) {
                container.innerHTML = '<p style="color:#ff4d4f;">加载失败: ' + err.message + '</p>';
            });
    }

    function saveAll() {
        var updates = settingDefs.map(function (def) {
            var el = document.getElementById('set-' + def.key);
            var value;
            if (def.type === 'number') {
                value = el.value;
            } else {
                value = el.checked ? 'true' : 'false';
            }
            return { key: def.key, value: value };
        });

        var status = document.getElementById('save-status');
        status.textContent = '保存中...';

        Admin.fetchJson('/api/admin/settings.php', { method: 'POST', body: { settings: updates } })
            .then(function (data) {
                if (data.success) {
                    status.textContent = '已保存 ' + data.data.updated + ' 项配置';
                    status.style.color = '#389e0d';
                    Admin.showToast('配置已保存', 'success');
                } else {
                    status.textContent = data.message || '保存失败';
                    status.style.color = '#ff4d4f';
                }
            })
            .catch(function (err) {
                status.textContent = '网络错误';
                status.style.color = '#ff4d4f';
            });
    }

    loadSettings();
})();
</script>

<?php page_footer(); ?>
