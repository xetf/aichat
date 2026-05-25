<?php
require_once __DIR__ . '/../../includes/bootstrap.php';
require_once __DIR__ . '/../../includes/layout.php';
require_once __DIR__ . '/../../includes/graph_tabs.php';
require_once ADMIN_ROOT . '/api/classes/AuthService.php';

// 预加载概念列表（供 datalist 补全）。总数 > 1000 时跳过，改为纯输入
$pdo = Database::getInstance()->getPDO();
$conceptCount = (int)$pdo->query("SELECT COUNT(*) FROM concept_nodes")->fetchColumn();
$conceptList = [];
if ($conceptCount > 0 && $conceptCount <= 1000) {
    $stmt = $pdo->query("SELECT keyword FROM concept_nodes ORDER BY keyword ASC");
    $conceptList = array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'keyword');
}

// 当前设置值（展示用）
$defaultMaxPer   = AuthService::getSettingInt('content.graph_max_relations_per_concept', 10);
$autoPublish     = AuthService::getSettingBool('content.auto_publish_ai_relations', false);
$autoApproveThr  = AuthService::getSettingFloat('content.graph_auto_approve_threshold', 0.9);

page_header('AI 关系分析', 'graph');
render_graph_tabs('analysis');
?>

<div class="page-header"><h1>AI 关系分析</h1></div>

<div class="flash-message flash-info" style="margin-bottom:20px;">
    <strong>说明：</strong>
    点击下面的按钮让 AI 分析概念之间的语义关系。AI 只能使用"关系类型字典"中<strong>启用</strong>的类型。
    当前系统设置：每概念上限 <strong><?php echo $defaultMaxPer; ?></strong> 条；
    生成后状态：<strong><?php echo $autoPublish ? '自动发布（全部）' : '默认待审核'; ?></strong>；
    <strong>高置信度阈值</strong> <code><?php echo number_format($autoApproveThr, 2); ?></code>
    <span style="color:#888;">(confidence 达阈自动发布，简化审批负担)</span>
    （可在<a href="/admin/pages/settings.php">系统设置</a>中修改）。
</div>

<!-- ===== 单点分析 ===== -->
<div class="card">
    <div class="card-header"><h2 style="margin:0;">① 单点分析</h2></div>
    <div class="card-body">
        <div class="form-row" style="align-items:flex-end;">
            <div class="form-group" style="flex:2;">
                <label>源概念 <span class="hint">(已有 <?php echo $conceptCount; ?> 个概念)</span></label>
                <input type="text"
                       id="single-source"
                       list="<?php echo !empty($conceptList) ? 'concept-list' : ''; ?>"
                       placeholder="输入要分析的概念关键词…">
                <?php if (!empty($conceptList)): ?>
                <datalist id="concept-list">
                    <?php foreach ($conceptList as $kw): ?>
                        <option value="<?php echo htmlspecialchars($kw); ?>"></option>
                    <?php endforeach; ?>
                </datalist>
                <?php endif; ?>
            </div>
            <div class="form-group" style="width:140px;">
                <label>候选数 <span class="hint">(最近N个)</span></label>
                <input type="number" id="single-candidate-limit" value="20" min="1" max="50">
            </div>
            <div class="form-group" style="width:140px;">
                <label>返回上限 <span class="hint">(AI 最多)</span></label>
                <input type="number" id="single-max-per" value="<?php echo $defaultMaxPer; ?>" min="1" max="30">
            </div>
            <div class="form-group" style="width:160px;">
                <button class="btn btn-primary" id="btn-single-run" style="width:100%;">开始分析</button>
            </div>
        </div>
        <div id="single-status" style="display:none; margin-top:12px;"></div>
        <div id="single-result" style="display:none; margin-top:16px;"></div>
    </div>
</div>

<!-- ===== 批量分析 ===== -->
<div class="card" style="margin-top:20px;">
    <div class="card-header"><h2 style="margin:0;">② 批量分析</h2></div>
    <div class="card-body">
        <div class="form-row" style="align-items:flex-end;">
            <div class="form-group" style="flex:1;">
                <label>分析范围</label>
                <select id="batch-mode">
                    <option value="never">仅未分析过的（never）</option>
                    <option value="all">所有已发布概念（all）</option>
                </select>
            </div>
            <div class="form-group" style="width:140px;">
                <label>本批数量</label>
                <select id="batch-limit">
                    <option value="5" selected>5 个</option>
                    <option value="10">10 个</option>
                    <option value="20">20 个</option>
                </select>
            </div>
            <div class="form-group" style="width:140px;">
                <label>每源候选数</label>
                <input type="number" id="batch-candidate-limit" value="20" min="1" max="50">
            </div>
            <div class="form-group" style="width:160px;">
                <button class="btn btn-primary" id="btn-batch-run" style="width:100%;">开始批量</button>
            </div>
        </div>
        <div style="font-size:12px; color:#999; margin-top:4px;">
            批量处理是同步的——每个概念调用一次 AI（约 15~60 秒），一次请求总耗时 = 本批数量 × 单次耗时。
        </div>
        <div id="batch-status" style="display:none; margin-top:12px;"></div>
        <div id="batch-result" style="display:none; margin-top:16px;"></div>
    </div>
</div>

<!-- ===== 一键全库分析（M5） ===== -->
<div class="card" style="margin-top:20px;">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
        <h2 style="margin:0;">③ 一键全库分析</h2>
        <button class="btn btn-secondary" id="btn-refresh-full-stats">刷新统计</button>
    </div>
    <div class="card-body">
        <div style="display:flex; align-items:center; gap:24px; flex-wrap:wrap; margin-bottom:12px;">
            <div>
                未分析过：<strong id="full-unprocessed" style="color:#c4b5e0; font-size:18px;">-</strong>
                / 已发布概念总数：<strong id="full-total" style="color:#c4b5e0; font-size:18px;">-</strong>
            </div>
            <div class="form-group" style="width:140px; margin:0;">
                <label style="font-size:12px;">每源候选数</label>
                <input type="number" id="full-candidate-limit" value="20" min="1" max="50">
            </div>
            <div class="form-group" style="width:140px; margin:0;">
                <label style="font-size:12px;">返回上限</label>
                <input type="number" id="full-max-per" value="<?php echo $defaultMaxPer; ?>" min="1" max="30">
            </div>
            <div style="flex:1; text-align:right;">
                <button class="btn btn-primary" id="btn-full-run">开始一键全库</button>
                <button class="btn btn-secondary" id="btn-full-cancel" style="display:none;">请求取消</button>
            </div>
        </div>
        <div style="font-size:12px; color:#999;">
            前端串行逐个调用 AI（限于浏览器进程）。可随时取消（当前任务跳过后生效）。本过程中关闭页面会中断进度。
        </div>
        <div id="full-progress-wrap" style="display:none; margin-top:16px;">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:6px;">
                <div id="full-progress-text" style="font-weight:600;">准备中…</div>
                <div style="color:#888; font-size:12px;">
                    <span id="full-progress-counts">0 / 0</span>
                    · 成功 <span id="full-progress-success" style="color:#4caf50;">0</span>
                    · 失败 <span id="full-progress-failed" style="color:#c33;">0</span>
                    · 入库 <span id="full-progress-saved">0</span>
                    · 自动审批 <span id="full-progress-approved" style="color:#4fc3f7;">0</span>
                </div>
            </div>
            <div style="height:10px; background:rgba(255,255,255,0.06); border-radius:5px; overflow:hidden;">
                <div id="full-progress-fill" style="height:100%; width:0%; background:linear-gradient(90deg, #4fc3f7, #c4b5e0); transition:width .3s ease;"></div>
            </div>
            <div id="full-progress-log" style="margin-top:10px; max-height:240px; overflow:auto; font-family:monospace; font-size:12px; background:rgba(0,0,0,0.25); padding:8px; border-radius:4px;"></div>
        </div>
    </div>
</div>

<!-- ===== 最近任务 ===== -->
<div class="card" style="margin-top:20px;">
    <div class="card-header" style="display:flex; justify-content:space-between; align-items:center;">
        <h2 style="margin:0;">④ 最近任务</h2>
        <button class="btn btn-secondary" id="btn-refresh-jobs">刷新</button>
    </div>
    <div class="card-body" style="padding:0;">
        <table class="data-table" style="margin:0;">
            <thead>
                <tr>
                    <th style="width:60px;">ID</th>
                    <th style="width:90px;">状态</th>
                    <th>源概念</th>
                    <th style="width:90px;">生成/入库</th>
                    <th style="width:80px;">耗时</th>
                    <th style="width:100px;">触发人</th>
                    <th style="width:160px;">时间</th>
                    <th>错误</th>
                </tr>
            </thead>
            <tbody id="jobs-tbody">
                <tr class="empty-row"><td colspan="8" style="text-align:center; padding:24px; color:#999;">加载中…</td></tr>
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
    'use strict';

    var API_SINGLE       = '/api/admin/relation_generate.php';
    var API_BATCH        = '/api/admin/relation_generate_batch.php';
    var API_JOBS         = '/api/admin/relation_jobs.php';
    var API_UNPROCESSED  = '/api/admin/relation_unprocessed.php';

    // ===== 单点分析 =====
    var btnSingle = document.getElementById('btn-single-run');
    btnSingle.addEventListener('click', function () {
        var source = document.getElementById('single-source').value.trim();
        if (!source) { Admin.showToast('请输入源概念', 'error'); return; }
        var candLim = parseInt(document.getElementById('single-candidate-limit').value, 10) || 20;
        var maxPer  = parseInt(document.getElementById('single-max-per').value, 10) || 10;

        var statusEl = document.getElementById('single-status');
        var resultEl = document.getElementById('single-result');
        resultEl.style.display = 'none';
        statusEl.style.display = 'block';
        statusEl.innerHTML = '<div class="flash-message flash-info">正在调用 AI 分析「' + Admin.escapeHtml(source) + '」… 约 15~60 秒，请勿关闭页面</div>';
        btnSingle.disabled = true;

        Admin.fetchJson(API_SINGLE, {
            method: 'POST',
            body: {
                source_keyword: source,
                candidate_limit: candLim,
                max_per_source: maxPer
            }
        }).then(function (r) {
            btnSingle.disabled = false;
            if (r && r.success && r.data) {
                statusEl.innerHTML = '<div class="flash-message flash-success">' + Admin.escapeHtml(r.message || '生成成功') + '</div>';
                resultEl.style.display = 'block';
                resultEl.innerHTML = renderSingleResult(r.data);
                loadJobs();
            } else {
                statusEl.innerHTML = '<div class="flash-message flash-error">' + Admin.escapeHtml((r && r.message) || '生成失败') + '</div>';
            }
        }).catch(function (err) {
            btnSingle.disabled = false;
            statusEl.innerHTML = '<div class="flash-message flash-error">网络或服务异常：' + Admin.escapeHtml(String(err && err.message || err)) + '</div>';
        });
    });

    // ===== 批量分析 =====
    var btnBatch = document.getElementById('btn-batch-run');
    btnBatch.addEventListener('click', function () {
        var mode = document.getElementById('batch-mode').value;
        var limit = parseInt(document.getElementById('batch-limit').value, 10) || 5;
        var candLim = parseInt(document.getElementById('batch-candidate-limit').value, 10) || 20;

        Admin.confirmDialog('即将对 ' + limit + ' 个概念批量调用 AI，预计耗时 ' + (limit * 30) + ' 秒以上，是否继续？').then(function (ok) {
            if (!ok) return;
            var statusEl = document.getElementById('batch-status');
            var resultEl = document.getElementById('batch-result');
            resultEl.style.display = 'none';
            statusEl.style.display = 'block';
            statusEl.innerHTML = '<div class="flash-message flash-info">正在批量分析… 请勿关闭页面（可在"最近任务"看增量进度，但本请求完成前不会刷新聚合统计）</div>';
            btnBatch.disabled = true;

            Admin.fetchJson(API_BATCH, {
                method: 'POST',
                body: { mode: mode, limit: limit, candidate_limit: candLim }
            }).then(function (r) {
                btnBatch.disabled = false;
                if (r && r.success && r.data) {
                    statusEl.innerHTML = '<div class="flash-message flash-success">' + Admin.escapeHtml(r.message || '批量完成') + '</div>';
                    resultEl.style.display = 'block';
                    resultEl.innerHTML = renderBatchResult(r.data);
                    loadJobs();
                } else {
                    statusEl.innerHTML = '<div class="flash-message flash-error">' + Admin.escapeHtml((r && r.message) || '批量失败') + '</div>';
                }
            }).catch(function (err) {
                btnBatch.disabled = false;
                statusEl.innerHTML = '<div class="flash-message flash-error">网络或服务异常：' + Admin.escapeHtml(String(err && err.message || err)) + '</div>';
            });
        });
    });

    // ===== 任务列表 =====
    document.getElementById('btn-refresh-jobs').addEventListener('click', loadJobs);

    function loadJobs() {
        var tbody = document.getElementById('jobs-tbody');
        tbody.innerHTML = '<tr class="empty-row"><td colspan="8" style="text-align:center; padding:24px; color:#999;">加载中…</td></tr>';
        Admin.fetchJson(API_JOBS + '?limit=30', { method: 'GET' }).then(function (r) {
            if (r && r.success && r.data && Array.isArray(r.data.jobs)) {
                renderJobs(r.data.jobs);
            } else {
                tbody.innerHTML = '<tr class="empty-row"><td colspan="8" style="text-align:center; padding:24px; color:#c33;">加载失败</td></tr>';
            }
        }).catch(function () {
            tbody.innerHTML = '<tr class="empty-row"><td colspan="8" style="text-align:center; padding:24px; color:#c33;">网络错误</td></tr>';
        });
    }

    function renderJobs(jobs) {
        var tbody = document.getElementById('jobs-tbody');
        if (!jobs.length) {
            tbody.innerHTML = '<tr class="empty-row"><td colspan="8" style="text-align:center; padding:24px; color:#999;">尚无任务记录</td></tr>';
            return;
        }
        tbody.innerHTML = jobs.map(function (j) {
            var statusBadge;
            if (j.status === 'success')      statusBadge = '<span class="badge badge-published">成功</span>';
            else if (j.status === 'failed')  statusBadge = '<span class="badge badge-rejected">失败</span>';
            else if (j.status === 'running') statusBadge = '<span class="badge badge-source-ai_realtime">运行中</span>';
            else                              statusBadge = '<span class="badge">' + Admin.escapeHtml(j.status) + '</span>';

            var saved = (j.relations_saved != null ? j.relations_saved : '-');
            var total = (j.relations_count != null ? j.relations_count : '-');
            var dur   = (j.duration_sec != null ? j.duration_sec + 's' : '-');
            var who   = j.triggered_display_name || j.triggered_username || ('uid#' + (j.triggered_by || '?'));
            var err   = j.error_message ? Admin.escapeHtml(j.error_message) : '';

            return '<tr>' +
                '<td>' + j.id + '</td>' +
                '<td>' + statusBadge + '</td>' +
                '<td><code>' + Admin.escapeHtml(j.source_keyword || '') + '</code></td>' +
                '<td>' + total + ' / ' + saved + '</td>' +
                '<td>' + dur + '</td>' +
                '<td>' + Admin.escapeHtml(who) + '</td>' +
                '<td style="font-size:12px;">' + Admin.escapeHtml(j.triggered_at || '') + '</td>' +
                '<td style="font-size:12px; color:#c33;">' + err + '</td>' +
            '</tr>';
        }).join('');
    }

    // ===== 渲染结果 =====
    function renderSingleResult(d) {
        var rows = (d.preview || []).map(function (p) {
            return '<tr>' +
                '<td><code>' + Admin.escapeHtml(p.target_keyword) + '</code></td>' +
                '<td><code>' + Admin.escapeHtml(p.relation_type) + '</code></td>' +
                '<td>' + Number(p.confidence).toFixed(2) + '</td>' +
                '<td style="font-size:12px;">' + Admin.escapeHtml(p.description || '') + '</td>' +
            '</tr>';
        }).join('');
        if (!rows) rows = '<tr><td colspan="4" style="text-align:center; color:#999;">AI 返回空</td></tr>';

        var rejInfo = '';
        var schemaRej = (d.schema_rejected || []).length;
        var repoRej = (d.repo_rejected || []).length;
        if (schemaRej + repoRej > 0) {
            rejInfo = '<details style="margin-top:8px;"><summary style="cursor:pointer; color:#888;">被拒明细（schema ' + schemaRej + ' / repo ' + repoRej + '）</summary>' +
                '<pre style="font-size:12px; background:#fafafa; padding:8px; border-radius:4px; max-height:200px; overflow:auto;">' +
                Admin.escapeHtml(JSON.stringify({ schema: d.schema_rejected, repo: d.repo_rejected }, null, 2)) +
                '</pre></details>';
        }

        return '<div><strong>Job #' + d.job_id + '</strong> · 候选 ' + d.candidate_count +
               ' · AI 返回 ' + d.ai_returned + ' · 入库 <strong>' + d.saved + '</strong>' +
               ' · 状态 <code>' + Admin.escapeHtml(d.final_status) + '</code>' +
               (d.auto_published ? ' (自动发布)' : '') + '</div>' +
               '<table class="data-table" style="margin-top:8px;">' +
                   '<thead><tr><th>目标</th><th>类型</th><th style="width:70px;">置信</th><th>描述</th></tr></thead>' +
                   '<tbody>' + rows + '</tbody>' +
               '</table>' + rejInfo;
    }

    function renderBatchResult(d) {
        var rows = (d.results || []).map(function (r) {
            var badge = r.status === 'success'
                ? '<span class="badge badge-published">成功</span>'
                : '<span class="badge badge-rejected">失败</span>';
            return '<tr>' +
                '<td>#' + (r.job_id || '-') + '</td>' +
                '<td>' + badge + '</td>' +
                '<td><code>' + Admin.escapeHtml(r.source_keyword || '') + '</code></td>' +
                '<td>' + (r.ai_returned || 0) + ' / ' + (r.saved || 0) + '</td>' +
                '<td style="font-size:12px; color:#c33;">' + Admin.escapeHtml(r.error || '') + '</td>' +
            '</tr>';
        }).join('');
        return '<div>共处理 <strong>' + d.processed + '</strong> · 成功 ' +
               d.success_count + ' · 失败 ' + d.failed_count +
               ' · 累计入库 <strong>' + d.total_saved + '</strong> 条</div>' +
               '<table class="data-table" style="margin-top:8px;">' +
                   '<thead><tr><th>Job</th><th>状态</th><th>源概念</th><th>返回/入库</th><th>错误</th></tr></thead>' +
                   '<tbody>' + rows + '</tbody>' +
               '</table>';
    }

    // ===== 一键全库分析（M5） =====
    var fullState = {
        keywords: [], total: 0, processed: 0,
        success: 0, failed: 0, saved: 0, autoApproved: 0,
        cancelled: false, running: false
    };

    function refreshFullStats() {
        return Admin.fetchJson(API_UNPROCESSED, { method: 'GET' }).then(function (r) {
            if (r && r.success && r.data) {
                document.getElementById('full-unprocessed').textContent = r.data.unprocessed_count;
                document.getElementById('full-total').textContent = r.data.total;
                return r.data;
            }
            return null;
        });
    }

    document.getElementById('btn-refresh-full-stats').addEventListener('click', refreshFullStats);

    function fullProgressUpdate(text) {
        document.getElementById('full-progress-text').textContent = text || ('进度 ' + fullState.processed + ' / ' + fullState.total);
        document.getElementById('full-progress-counts').textContent = fullState.processed + ' / ' + fullState.total;
        document.getElementById('full-progress-success').textContent = fullState.success;
        document.getElementById('full-progress-failed').textContent = fullState.failed;
        document.getElementById('full-progress-saved').textContent = fullState.saved;
        document.getElementById('full-progress-approved').textContent = fullState.autoApproved;
        var pct = fullState.total > 0 ? (fullState.processed / fullState.total * 100) : 0;
        document.getElementById('full-progress-fill').style.width = pct.toFixed(1) + '%';
    }

    function fullProgressLog(kw, kind, msg) {
        var color = kind === 'ok' ? '#4caf50' : (kind === 'fail' ? '#c33' : '#888');
        var line = document.createElement('div');
        line.innerHTML = '<span style="color:' + color + ';">[' + kind.toUpperCase() + ']</span> ' +
                         Admin.escapeHtml(kw) + ' — ' + Admin.escapeHtml(msg);
        var wrap = document.getElementById('full-progress-log');
        wrap.appendChild(line);
        wrap.scrollTop = wrap.scrollHeight;
    }

    function fullDone() {
        fullState.running = false;
        var btnRun = document.getElementById('btn-full-run');
        var btnCancel = document.getElementById('btn-full-cancel');
        btnRun.disabled = false;
        btnRun.style.display = 'inline-block';
        btnCancel.style.display = 'none';
        var summary = '全部完成。成功 ' + fullState.success + ' · 失败 ' + fullState.failed +
                      ' · 入库 ' + fullState.saved + ' 条 · 自动审批 ' + fullState.autoApproved + ' 条';
        if (fullState.cancelled) summary = '已取消。' + summary;
        fullProgressUpdate(summary);
        loadJobs();
        refreshFullStats();
    }

    function fullProcessNext(candLim, maxPer) {
        if (!fullState.running) return;
        if (fullState.cancelled || fullState.processed >= fullState.total) {
            fullDone();
            return;
        }
        var kw = fullState.keywords[fullState.processed];
        fullProgressUpdate('正在分析「' + kw + '」…');

        Admin.fetchJson(API_SINGLE, {
            method: 'POST',
            body: { source_keyword: kw, candidate_limit: candLim, max_per_source: maxPer }
        }).then(function (r) {
            fullState.processed++;
            if (r && r.success && r.data) {
                fullState.success++;
                fullState.saved += (r.data.saved || 0);
                fullState.autoApproved += (r.data.auto_approved_count || 0);
                fullProgressLog(kw, 'ok',
                    '入库 ' + (r.data.saved || 0) +
                    '、自动审批 ' + (r.data.auto_approved_count || 0) +
                    '、AI 返回 ' + (r.data.ai_returned || 0));
            } else {
                fullState.failed++;
                fullProgressLog(kw, 'fail', (r && r.message) || '未知失败');
            }
            fullProgressUpdate();
            setTimeout(function () { fullProcessNext(candLim, maxPer); }, 80);
        }).catch(function (err) {
            fullState.processed++;
            fullState.failed++;
            fullProgressLog(kw, 'fail', String((err && err.message) || err));
            fullProgressUpdate();
            setTimeout(function () { fullProcessNext(candLim, maxPer); }, 80);
        });
    }

    document.getElementById('btn-full-run').addEventListener('click', function () {
        if (fullState.running) return;
        var candLim = parseInt(document.getElementById('full-candidate-limit').value, 10) || 20;
        var maxPer  = parseInt(document.getElementById('full-max-per').value, 10) || 10;

        Admin.fetchJson(API_UNPROCESSED, { method: 'GET' }).then(function (r) {
            if (!r || !r.success || !r.data) {
                Admin.showToast('获取未分析列表失败', 'error');
                return;
            }
            var kws = r.data.keywords || [];
            if (kws.length === 0) {
                Admin.showToast('所有概念都已分析过', 'info');
                return;
            }
            Admin.confirmDialog(
                '即将顺序分析 ' + kws.length + ' 个未分析过的概念，预计耗时 ' +
                Math.ceil(kws.length * 30 / 60) + ' 分钟以上。可随时取消。是否继续？'
            ).then(function (ok) {
                if (!ok) return;
                fullState = {
                    keywords: kws, total: kws.length, processed: 0,
                    success: 0, failed: 0, saved: 0, autoApproved: 0,
                    cancelled: false, running: true
                };
                document.getElementById('full-progress-wrap').style.display = 'block';
                document.getElementById('full-progress-log').innerHTML = '';
                document.getElementById('btn-full-run').style.display = 'none';
                document.getElementById('btn-full-cancel').style.display = 'inline-block';
                fullProgressUpdate('开始…');
                fullProcessNext(candLim, maxPer);
            });
        });
    });

    document.getElementById('btn-full-cancel').addEventListener('click', function () {
        if (!fullState.running) return;
        fullState.cancelled = true;
        fullProgressUpdate('已请求取消，等待当前任务结束…');
        this.disabled = true;
    });

    // 初始加载
    loadJobs();
    refreshFullStats();
})();
</script>

<?php page_footer(); ?>
