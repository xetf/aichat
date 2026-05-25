/**
 * @module GraphFilters
 * @description 概念图谱过滤面板：关系类型 checkbox + 置信度 slider + 应用按钮。
 *   动态注入 DOM 到 #graph-container 旁，监听用户操作并通过回调回传当前 filters。
 *
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies 无
 */
(function () {
    'use strict';

    var rootEl = null;
    var toggleEl = null;
    var collapsed = false;

    var state = {
        types: [],          // [{ type_key, label, color, ... }]
        selectedTypes: {},  // { type_key: true }
        typeCounts: {},     // { type_key: 数量 } - 用于绘点指示器
        minConfidence: 0.5
    };

    var onApplyCallback = null;

    /**
     * 初始化过滤面板（首次调用时注入 DOM）
     *
     * @param {Object}   opts
     * @param {Array}    opts.types          关系类型字典（来自 /api/graph.php 的 types）
     * @param {Object}   opts.typeCounts     { type_key: 数量 } （可选，用于绘/灰点指示）
     * @param {Number}   opts.minConfidence  初始 min_confidence
     * @param {Function} opts.onApply        点击"应用"的回调： function(filters) {}
     */
    function init(opts) {
        opts = opts || {};
        state.types = opts.types || [];
        state.typeCounts = opts.typeCounts || {};
        state.minConfidence = (typeof opts.minConfidence === 'number') ? opts.minConfidence : 0.5;
        onApplyCallback = typeof opts.onApply === 'function' ? opts.onApply : null;

        // 默认全选所有类型
        state.selectedTypes = {};
        state.types.forEach(function (t) { state.selectedTypes[t.type_key] = true; });

        if (!rootEl) {
            mountDom();
        } else {
            renderInner();
        }

        show();
    }

    function mountDom() {
        rootEl = document.createElement('div');
        rootEl.className = 'graph-filters';
        rootEl.id = 'graph-filters';
        rootEl.innerHTML = '';
        document.body.appendChild(rootEl);

        toggleEl = document.createElement('button');
        toggleEl.className = 'graph-filters-toggle';
        toggleEl.id = 'graph-filters-toggle';
        toggleEl.title = '展开过滤面板';
        toggleEl.innerHTML = '⇆';
        toggleEl.addEventListener('click', expand);
        document.body.appendChild(toggleEl);

        renderInner();
    }

    function renderInner() {
        if (!rootEl) return;

        var html = '';
        html += '<div class="graph-filters__header">';
        html += '<span class="graph-filters__title">过滤</span>';
        html += '<button class="graph-filters__close" id="graph-filters-close" title="收起">×</button>';
        html += '</div>';

        html += '<div class="graph-filters__section">';
        html += '<label class="graph-filters__label">置信度下限</label>';
        html += '<div class="graph-filters__slider">';
        html += '<input type="range" min="0" max="1" step="0.05" value="' + state.minConfidence.toFixed(2) + '" id="graph-filters-conf">';
        html += '<span class="val" id="graph-filters-conf-val">' + state.minConfidence.toFixed(2) + '</span>';
        html += '</div>';
        html += '</div>';

        html += '<div class="graph-filters__section">';
        html += '<div class="graph-filters__type-head">';
        html += '<label class="graph-filters__label" style="margin:0;">关系类型 (' + state.types.length + ')</label>';
        html += '<div class="graph-filters__type-actions">';
        html += '<button type="button" class="graph-filters__type-action" data-act="all">全选</button>';
        html += '<button type="button" class="graph-filters__type-action" data-act="none">全不选</button>';
        html += '</div>';
        html += '</div>';
        html += '<div class="graph-filters__types">';
        state.types.forEach(function (t) {
            var checked = state.selectedTypes[t.type_key] ? ' checked' : '';
            var count = state.typeCounts[t.type_key] || 0;
            var dotClass = count > 0 ? 'has-data' : 'no-data';
            var dotTitle = count > 0 ? ('当前范围内有 ' + count + ' 条关系') : '当前范围内无此类型关系';
            html += '<label class="graph-filters__type-item">';
            html += '<input type="checkbox" data-tk="' + t.type_key + '"' + checked + '>';
            html += '<span class="swatch" style="background:' + (t.color || '#888') + '"></span>';
            html += '<span class="graph-filters__type-label">' + escapeHtml(t.label) + '</span>';
            html += '<span class="graph-filters__type-dot ' + dotClass + '" title="' + dotTitle + '"></span>';
            html += '</label>';
        });
        html += '</div>';
        html += '</div>';

        html += '<button class="graph-filters__apply" id="graph-filters-apply">应用筛选</button>';

        rootEl.innerHTML = html;

        // 绑定
        document.getElementById('graph-filters-close').addEventListener('click', collapse);
        document.getElementById('graph-filters-conf').addEventListener('input', function () {
            var v = parseFloat(this.value);
            state.minConfidence = isNaN(v) ? 0 : v;
            document.getElementById('graph-filters-conf-val').textContent = state.minConfidence.toFixed(2);
        });
        rootEl.querySelectorAll('.graph-filters__type-item input[type="checkbox"]').forEach(function (cb) {
            cb.addEventListener('change', function () {
                var tk = this.getAttribute('data-tk');
                state.selectedTypes[tk] = this.checked;
            });
        });
        rootEl.querySelectorAll('.graph-filters__type-action').forEach(function (btn) {
            btn.addEventListener('click', function () {
                var act = this.getAttribute('data-act');
                var checked = (act === 'all');
                state.types.forEach(function (t) { state.selectedTypes[t.type_key] = checked; });
                rootEl.querySelectorAll('.graph-filters__type-item input[type="checkbox"]').forEach(function (cb) {
                    cb.checked = checked;
                });
            });
        });
        document.getElementById('graph-filters-apply').addEventListener('click', function () {
            if (onApplyCallback) onApplyCallback(getFilters());
        });
    }

    /**
     * 更新类型计数（供 view 在 reload 后同步调用）。不重绘整个面板，
     * 只更新点的 class，避免丢失用户未应用的勾选状态。
     */
    function updateTypeCounts(counts) {
        state.typeCounts = counts || {};
        if (!rootEl) return;
        rootEl.querySelectorAll('.graph-filters__type-item').forEach(function (item) {
            var cb = item.querySelector('input[type="checkbox"]');
            if (!cb) return;
            var tk = cb.getAttribute('data-tk');
            var count = state.typeCounts[tk] || 0;
            var dot = item.querySelector('.graph-filters__type-dot');
            if (!dot) return;
            dot.classList.toggle('has-data', count > 0);
            dot.classList.toggle('no-data', count === 0);
            dot.title = count > 0 ? ('当前范围内有 ' + count + ' 条关系') : '当前范围内无此类型关系';
        });
    }

    function getFilters() {
        var selectedTypeKeys = [];
        Object.keys(state.selectedTypes).forEach(function (k) {
            if (state.selectedTypes[k]) selectedTypeKeys.push(k);
        });
        return {
            min_confidence: state.minConfidence,
            types: selectedTypeKeys
        };
    }

    function show() {
        if (rootEl) {
            collapsed = false;
            rootEl.classList.remove('collapsed');
        }
        if (toggleEl) toggleEl.classList.remove('visible');
    }

    function hide() {
        if (rootEl) rootEl.classList.add('collapsed');
        if (toggleEl) toggleEl.classList.remove('visible');
    }

    function collapse() {
        if (rootEl) rootEl.classList.add('collapsed');
        if (toggleEl) toggleEl.classList.add('visible');
        collapsed = true;
    }

    function expand() {
        if (rootEl) rootEl.classList.remove('collapsed');
        if (toggleEl) toggleEl.classList.remove('visible');
        collapsed = false;
    }

    function destroy() {
        if (rootEl && rootEl.parentNode) rootEl.parentNode.removeChild(rootEl);
        if (toggleEl && toggleEl.parentNode) toggleEl.parentNode.removeChild(toggleEl);
        rootEl = null;
        toggleEl = null;
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    window.AppGraphFilters = {
        init: init,
        show: show,
        hide: hide,
        getFilters: getFilters,
        updateTypeCounts: updateTypeCounts,
        destroy: destroy
    };
})();
