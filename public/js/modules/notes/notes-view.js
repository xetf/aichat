/**
 * @module NotesView
 * @description 学习笔记 UI 视图。负责面板内嵌笔记编辑器的 DOM 创建、渲染和交互绑定。
 *              布局在概念面板 body 底部，通过头部笔记按钮切换显隐。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies event-bus.js, notes-controller.js
 */
(function () {
    'use strict';

    /** @type {HTMLElement|null} 面板头部的笔记按钮 */
    var _noteBtn = null;

    /** @type {HTMLElement|null} 面板 body 内的笔记容器 */
    var _panelContainer = null;

    /** @type {HTMLTextAreaElement|null} 笔记编辑器文本域 */
    var _textarea = null;

    /** @type {HTMLElement|null} 字数统计元素 */
    var _charCountEl = null;

    /** @type {HTMLElement|null} 保存状态提示元素 */
    var _saveStatusEl = null;

    /** @type {boolean} 笔记面板是否处于展开状态 */
    var _isVisible = false;

    /** @type {boolean} 当前概念是否有笔记内容（用于按钮小圆点） */
    var _hasContent = false;

    /** @type {number|null} 保存防抖定时器 */
    var _saveDebounceTimer = null;

    /** @type {number} 保存防抖延迟（毫秒） */
    var SAVE_DEBOOUNCE_MS = 800;

    /** @type {number} 笔记内容最大字数 */
    var MAX_CHARS = 20000;

    /**
     * 初始化笔记视图。
     * 在面板 body 内创建笔记容器，绑定头部按钮事件
     */
    function init() {
        initButton();
        createPanelContainer();

        // 监听面板关闭 → 收起笔记
        AppEventBus.subscribe('PANEL_CLOSED', function () {
            collapse();
        });
    }

    /**
     * 初始化面板头部的笔记按钮
     */
    function initButton() {
        _noteBtn = document.getElementById('panel-note-btn');
        if (!_noteBtn) return;

        renderButtonText();

        _noteBtn.addEventListener('click', function () {
            toggle();
        });
    }

    /**
     * 在面板 body 内创建笔记容器（懒创建，仅一次）
     */
    function createPanelContainer() {
        var bodyEl = document.querySelector('.panel__body');

        if (!bodyEl || document.getElementById('notes-panel')) {
            return;
        }

        _panelContainer = document.createElement('div');
        _panelContainer.id = 'notes-panel';
        _panelContainer.className = 'notes-panel';
        _panelContainer.innerHTML =
            '<div class="notes-panel__header">' +
                '<div class="notes-panel__title">学习笔记</div>' +
                '<div class="notes-panel__actions">' +
                    '<span id="notes-save-status" class="notes-panel__save-status"></span>' +
                    '<button id="notes-delete-btn" class="notes-panel__action-btn notes-panel__action-btn--danger" type="button" title="删除笔记">清空</button>' +
                '</div>' +
            '</div>' +
            '<textarea id="notes-editor" class="notes-panel__editor" placeholder="在这里记录你对这个概念的理解、思考和疑问...&#10;&#10;支持最多 20000 字，手动点击保存或停止输入 0.8 秒后自动保存。"></textarea>' +
            '<div class="notes-panel__footer">' +
                '<span id="notes-char-count" class="notes-panel__char-count">0 / ' + MAX_CHARS + '</span>' +
                '<span class="notes-panel__hint">按 Ctrl+S 快速保存</span>' +
            '</div>';

        bodyEl.appendChild(_panelContainer);

        // 缓存 DOM 引用
        _textarea = document.getElementById('notes-editor');
        _charCountEl = document.getElementById('notes-char-count');
        _saveStatusEl = document.getElementById('notes-save-status');

        // 绑定事件
        bindEditorEvents();
    }

    /**
     * 绑定编辑器交互事件
     */
    function bindEditorEvents() {
        if (!_textarea) return;

        // 输入时：更新字数 + 防抖自动保存
        _textarea.addEventListener('input', function () {
            updateCharCount();
            triggerAutoSave();

            // 通知 controller 有修改
            if (window.NotesController) {
                NotesController.markDirty();
            }
        });

        // Ctrl+S 手动保存
        _textarea.addEventListener('keydown', function (e) {
            if ((e.ctrlKey || e.metaKey) && e.key === 's') {
                e.preventDefault();
                saveNow();
            }
        });

        // 清空按钮
        var deleteBtn = document.getElementById('notes-delete-btn');
        if (deleteBtn) {
            deleteBtn.addEventListener('click', function (e) {
                e.stopPropagation(); // 防止冒泡到面板
                if (window.NotesController) {
                    NotesController.deleteNote();
                }
            });
        }
    }

    // ---- 公开方法（供 Controller 调用） ----

    /**
     * 展开笔记面板
     */
    function expand() {
        if (!_panelContainer) return;
        _isVisible = true;
        _panelContainer.classList.add('notes-panel--visible');
        if (_noteBtn) _noteBtn.classList.add('panel__header__note--active');

        // 聚焦编辑器
        setTimeout(function () {
            if (_textarea) _textarea.focus();
        }, 300);
    }

    /**
     * 收起笔记面板
     */
    function collapse() {
        if (!_panelContainer) return;
        _isVisible = false;
        _panelContainer.classList.remove('notes-panel--visible');
        if (_noteBtn) _noteBtn.classList.remove('panel__header__note--active');

        // 收起前如果有修改，先保存
        if (window.NotesController && NotesController.isDirty()) {
            saveNow();
        }
    }

    /**
     * 切换展开/收起
     */
    function toggle() {
        // 如果面板容器还没创建，尝试再次创建
        if (!_panelContainer) {
            createPanelContainer();
        }

        if (_isVisible) {
            collapse();
        } else {
            expand();
        }
    }

    /**
     * 显示已有笔记内容
     *
     * @param {string} content - 笔记文本内容
     */
    function showNote(content) {
        if (!_panelContainer) createPanelContainer();
        if (!_textarea) return;

        _hasContent = true;
        updateButtonHasContent(true);

        _textarea.value = content || '';
        updateCharCount();
        clearSaveStatus();

        // 如果之前是展开的，保持展开；否则保持收起
    }

    /**
     * 显示空笔记占位
     */
    function showEmpty() {
        if (!_panelContainer) createPanelContainer();
        if (!_textarea) return;

        _hasContent = false;
        _textarea.value = '';
        updateCharCount();
        clearSaveStatus();
        updateButtonHasContent(false);

        // 如果是展开状态且没有内容，可以收起（可选，这里不强制收起）
    }

    /**
     * 设置加载中状态
     */
    function setLoading() {
        _hasContent = false;
        if (_textarea) {
            _textarea.value = '';
            _textarea.placeholder = '加载笔记中...';
        }
        updateButtonHasContent(false);
        clearSaveStatus();
    }

    /**
     * 设置错误状态
     *
     * @param {string} message - 错误消息
     */
    function setError(message) {
        if (_textarea) {
            _textarea.value = '';
            _textarea.placeholder = message || '加载失败';
        }
        setSaveStatus('error');
    }

    /**
     * 更新保存状态显示
     *
     * @param {string} status - 状态: 'saving' | 'saved' | 'error'
     */
    function setSaveStatus(status) {
        if (!_saveStatusEl) return;

        _saveStatusEl.className = 'notes-panel__save-status notes-panel__save-status--' + status;

        switch (status) {
            case 'saving':
                _saveStatusEl.textContent = '保存中...';
                break;
            case 'saved':
                _saveStatusEl.textContent = '已保存';
                // 2秒后清除提示
                setTimeout(clearSaveStatus, 2000);
                break;
            case 'error':
                _saveStatusEl.textContent = '保存失败';
                break;
            default:
                clearSaveStatus();
        }
    }

    /**
     * 清除保存状态显示
     */
    function clearSaveStatus() {
        if (!_saveStatusEl) return;
        _saveStatusEl.className = 'notes-panel__save-status';
        _saveStatusEl.textContent = '';
    }

    /**
     * 更新按钮"有内容"标记
     *
     * @param {boolean} hasContent - 是否有笔记内容
     */
    function updateButtonHasContent(hasContent) {
        _hasContent = hasContent;
        if (!_noteBtn) return;
        _noteBtn.classList.toggle('panel__header__note--has-content', hasContent);
        renderButtonText();
    }

    /**
     * 渲染按钮文字
     */
    function renderButtonText() {
        if (!_noteBtn) return;

        if (_hasContent) {
            _noteBtn.innerHTML = '<span class="panel__header__note__dot"></span>笔记';
        } else {
            _noteBtn.innerHTML = '<span class="panel__header__note__dot"></span>笔记';
        }
    }

    /**
     * 更新字数统计
     */
    function updateCharCount() {
        if (!_charCountEl || !_textarea) return;
        var len = _textarea.value.length;
        _charCountEl.textContent = len + ' / ' + MAX_CHARS;

        // 超出限制时变红
        if (len > MAX_CHARS) {
            _charCountEl.style.color = 'var(--accent-danger, #ef5350)';
        } else if (len > MAX_CHARS * 0.9) {
            _charCountEl.style.color = 'var(--accent-warm, #ffb74d)';
        } else {
            _charCountEl.style.color = '';
        }
    }

    // ---- 内部方法 ----

    /**
     * 触发防抖自动保存
     */
    function triggerAutoSave() {
        if (_saveDebounceTimer !== null) {
            clearTimeout(_saveDebounceTimer);
        }

        _saveDebounceTimer = setTimeout(function () {
            saveNow();
        }, SAVE_DEBOOUNCE_MS);
    }

    /**
     * 立即执行保存
     */
    function saveNow() {
        if (_saveDebounceTimer !== null) {
            clearTimeout(_saveDebounceTimer);
            _saveDebounceTimer = null;
        }

        if (!_textarea || !window.NotesController) return;

        var content = _textarea.value;

        // 空内容也可以保存（用户可能想清空笔记），但长度超限不保存
        if (content.length > MAX_CHARS) {
            setSaveStatus('error');
            if (_saveStatusEl) _saveStatusEl.textContent = '内容过长';
            return;
        }

        NotesController.saveNote(content);
    }

    window.NotesView = {
        init: init,
        expand: expand,
        collapse: collapse,
        toggle: toggle,
        showNote: showNote,
        showEmpty: showEmpty,
        setLoading: setLoading,
        setError: setError,
        setSaveStatus: setSaveStatus,
        updateButtonHasContent: updateButtonHasContent
    };
})();
