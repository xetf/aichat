<?php
/**
 * @file public/admin/pages/chat/deploy.php
 * @brief 后台「一键部署」UI：执行 1Panel 部署 SOP
 */

require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/_tabs.php';

if (!ADMIN_IS_SUPER) {
    http_response_code(403);
    echo '<p style="padding:40px;color:#ff4d4f;">权限不足，仅超级管理员可访问此页面。</p>';
    exit;
}

page_header('一键部署', 'chat_deploy');
?>

<div class="page-header">
    <h1>一键部署</h1>
</div>

<?php chat_admin_tabs('deploy'); ?>

<div class="card" style="margin-bottom:16px;">
    <div class="card-body">
        <div style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">
            <button class="btn btn-primary" id="btn-run-all" style="font-weight:600;">🚀 一键执行完整部署 SOP</button>
            <button class="btn btn-default" id="btn-refresh-status">刷新环境</button>
        </div>
        <div style="font-size:13px;color:#999;margin-top:10px;line-height:1.7;">
            后台会按你服务器上实测成功的流程执行：写入 <code>deploy/.deploy.env</code> → <code>bash deploy/1panel-deploy.sh</code> → 三件套类加载检测 → Office 端到端 smoke → 重启 PHP 容器。<br>
            整个过程可能需要 30 秒到 2 分钟，执行时不要重复点击；最后一步会重启 PHP 容器，页面可能短暂断开。
        </div>
    </div>
</div>

<div class="card" style="margin-bottom:16px;">
    <div class="card-body">
        <h3 style="margin:0 0 12px 0;font-size:14px;color:#333;">部署参数</h3>
        <div style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px;">
            <label style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
                <span>PHP 容器名</span>
                <input type="text" id="deploy-container" value="xzmustudy" style="padding:8px 10px;border:1px solid #ddd;border-radius:6px;">
            </label>
            <label style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
                <span>容器内项目路径</span>
                <input type="text" id="deploy-project-path" value="/www/sites/test/index" style="padding:8px 10px;border:1px solid #ddd;border-radius:6px;">
            </label>
            <label style="display:flex;flex-direction:column;gap:6px;font-size:13px;">
                <span>Composer 镜像</span>
                <input type="text" id="deploy-composer-mirror" value="https://mirrors.aliyun.com/composer/" style="padding:8px 10px;border:1px solid #ddd;border-radius:6px;">
            </label>
        </div>
    </div>
</div>

<div class="card" style="margin-bottom:16px;">
    <div class="card-body">
        <h3 style="margin:0 0 12px 0;font-size:14px;color:#333;">环境状态</h3>
        <div id="env-status" style="font-size:13px;line-height:1.9;color:#666;">加载中…</div>
    </div>
</div>

<div class="card" style="display:none;" id="result-card">
    <div class="card-body">
        <h3 style="margin:0 0 12px 0;font-size:14px;color:#333;">执行结果</h3>
        <div id="result-wrap"></div>
    </div>
</div>

<script>
(function () {
    var envStatus = document.getElementById('env-status');
    var resultCard = document.getElementById('result-card');
    var resultWrap = document.getElementById('result-wrap');
    var inputContainer = document.getElementById('deploy-container');
    var inputProjectPath = document.getElementById('deploy-project-path');
    var inputComposerMirror = document.getElementById('deploy-composer-mirror');

    function escapeHtml(s) { return Admin.escapeHtml(String(s == null ? '' : s)); }

    function renderEnv(data) {
        function dot(ok, label) {
            var color = ok ? '#52c41a' : '#ff4d4f';
            var icon = ok ? '✅' : '❌';
            return '<span style="display:inline-block;margin-right:14px;">' + icon + ' <span style="color:' + color + ';">' + escapeHtml(label) + '</span></span>';
        }
        function row(label, value) {
            return '<div style="margin-bottom:4px;"><span style="color:#888;display:inline-block;min-width:160px;">' + escapeHtml(label) + '：</span><code style="font-size:12px;">' + escapeHtml(value) + '</code></div>';
        }
        var html = '';
        html += '<div style="margin-bottom:10px;">';
        html += dot(data.exec_available, 'PHP exec 可用');
        html += dot(data.bash_available, 'bash 可用');
        html += dot(data.docker_available, 'docker 可用');
        html += dot(data.script_exists, 'deploy 脚本存在');
        html += '</div>';
        html += row('项目根路径', data.app_root);
        html += row('deploy 脚本', data.script_path);
        html += row('.deploy.env', data.env_path + (data.env_exists ? '（已存在）' : '（未创建，将自动写入）'));
        html += row('PHP 版本', data.php_version);
        html += row('服务器当前时间', data.now);
        inputContainer.value = data.php_container || inputContainer.value;
        inputProjectPath.value = data.project_path_in_container || inputProjectPath.value;
        inputComposerMirror.value = data.composer_mirror || inputComposerMirror.value;

        var notes = [];
        if (!data.exec_available) notes.push('PHP exec() 不可用，后台无法执行 shell 命令。');
        if (!data.bash_available) notes.push('当前环境找不到 bash，无法执行 deploy/1panel-deploy.sh。');
        if (!data.docker_available) notes.push('当前环境找不到 docker，说明 PHP 进程可能不在宿主机环境，后台部署按钮无法直接 docker restart。');
        if (!data.script_exists) notes.push('deploy/1panel-deploy.sh 不存在，请先 git pull 最新代码。');
        if (notes.length) {
            html += '<div style="margin-top:10px;padding:8px 12px;background:rgba(250,173,20,0.08);border:1px solid rgba(250,173,20,0.3);border-radius:6px;color:#d48806;font-size:12px;line-height:1.7;">';
            notes.forEach(function (n) { html += '⚠️ ' + escapeHtml(n) + '<br>'; });
            html += '</div>';
        }

        envStatus.innerHTML = html;
    }

    function loadStatus() {
        envStatus.innerHTML = '加载中…';
        Admin.fetchJson('/chat/api/admin/deploy.php')
            .then(function (resp) {
                if (!resp.success) {
                    envStatus.innerHTML = '<span style="color:#ff4d4f;">加载失败：' + escapeHtml(resp.message || '') + '</span>';
                    return;
                }
                renderEnv(resp.data || {});
            })
            .catch(function (err) {
                envStatus.innerHTML = '<span style="color:#ff4d4f;">网络错误：' + escapeHtml(err.message) + '</span>';
            });
    }

    function renderSteps(steps, overallSuccess) {
        var html = '';
        var hasSkipped = (steps || []).some(function (step) { return !!step.skipped; });
        var bannerBg = overallSuccess ? (hasSkipped ? 'rgba(250,173,20,0.08)' : 'rgba(56,158,13,0.08)') : 'rgba(255,77,79,0.08)';
        var bannerBorder = overallSuccess ? (hasSkipped ? 'rgba(250,173,20,0.3)' : 'rgba(56,158,13,0.3)') : 'rgba(255,77,79,0.3)';
        var bannerColor = overallSuccess ? (hasSkipped ? '#d48806' : '#389e0d') : '#cf1322';
        var bannerText = overallSuccess ? (hasSkipped ? '⚠️ 可执行步骤已完成，部分宿主机步骤已跳过' : '✅ 所有步骤成功完成') : '⚠️ 存在失败的步骤，详见下方输出';
        html += '<div style="padding:10px 14px;border-radius:8px;font-size:13px;font-weight:600;margin-bottom:12px;background:' + bannerBg + ';border:1px solid ' + bannerBorder + ';color:' + bannerColor + ';">' + bannerText + '</div>';

        (steps || []).forEach(function (step) {
            var ok = !!step.success;
            var skipped = !!step.skipped;
            var icon = skipped ? '⚠️' : (ok ? '✅' : '❌');
            var titleColor = skipped ? '#d48806' : (ok ? '#389e0d' : '#cf1322');
            var dur = step.duration_ms != null ? ('（' + step.duration_ms + 'ms）') : '';
            html += '<div style="margin-bottom:14px;border:1px solid #e8e8e8;border-radius:8px;overflow:hidden;">';
            html += '<div style="padding:8px 12px;background:#fafafa;font-size:13px;font-weight:600;color:' + titleColor + ';border-bottom:1px solid #f0f0f0;">';
            html += icon + ' ' + escapeHtml(step.label || step.command || '') + dur;
            if (skipped) {
                html += ' <span style="color:#d48806;font-weight:400;font-size:12px;">skipped</span>';
            }
            if (step.exit_code != null) {
                html += ' <span style="color:#999;font-weight:400;font-size:12px;">exit=' + escapeHtml(step.exit_code) + '</span>';
            }
            html += '</div>';
            html += '<pre style="margin:0;padding:10px 12px;font-size:12px;line-height:1.6;background:#0f172a;color:#e2e8f0;max-height:320px;overflow:auto;white-space:pre-wrap;word-break:break-word;">';
            html += escapeHtml(step.output || '(无输出)');
            html += '</pre>';
            html += '</div>';
        });
        resultWrap.innerHTML = html;
        resultCard.style.display = '';
    }

    function runDeploy(btn) {
        var originalText = btn.textContent;
        btn.disabled = true;
        btn.textContent = '🚀 部署中… (请等待)';
        var allBtns = document.querySelectorAll('button.btn');
        allBtns.forEach(function (b) { b.disabled = true; });
        resultCard.style.display = 'none';

        Admin.fetchJson('/chat/api/admin/deploy.php', {
            method: 'POST',
            body: {
                action: 'run_all',
                php_container: inputContainer.value.trim(),
                project_path_in_container: inputProjectPath.value.trim(),
                composer_mirror: inputComposerMirror.value.trim()
            }
        }).then(function (resp) {
            if (!resp.success) {
                renderSteps([{
                    label: '一键部署',
                    success: false,
                    output: resp.message || '未知错误',
                }], false);
                return;
            }
            var data = resp.data || {};
            var steps = data.steps || [];
            renderSteps(steps, !!data.success);
            loadStatus();
        }).catch(function (err) {
            renderSteps([{
                label: '一键部署',
                success: false,
                output: '网络错误：' + (err.message || err),
            }], false);
        }).finally(function () {
            btn.textContent = originalText;
            allBtns.forEach(function (b) { b.disabled = false; });
        });
    }

    document.getElementById('btn-refresh-status').addEventListener('click', loadStatus);

    document.getElementById('btn-run-all').addEventListener('click', function () {
        var btn = this;
        Admin.confirmDialog('即将执行完整部署 SOP：\n\n1. 写入 deploy/.deploy.env\n2. bash deploy/1panel-deploy.sh\n3. 三件套类加载检测\n4. Office 端到端 smoke\n5. 后台重启 PHP 容器并检查状态\n\n如果当前后台环境没有 docker，会自动跳过宿主机步骤并执行 OPcache reset 兜底。确认继续？').then(function (ok) {
            if (!ok) return;
            runDeploy(btn);
        });
    });

    loadStatus();
})();
</script>

<?php page_footer(); ?>
