/**
 * @module NotesController
 * @description 学习笔记业务控制器。监听概念切换事件，管理笔记的加载与保存。
 *              与 NotesView 配合完成面板内嵌笔记功能。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies api-client.js, event-bus.js
 */
(function () {
    'use strict';

    /** @type {boolean} 是否已初始化 */
    var _initialized = false;

    /** @type {string|null} 当前正在查看的概念关键字 */
    var _currentKeyword = null;

    /** @type {Object|null} 当前加载到的笔记数据 */
    var _currentNote = null;

    /** @type {boolean} 是否有未保存的修改 */
    var _isDirty = false;

    /** @type {boolean} 是否正在保存中 */
    var _isSaving = false;

    /**
     * 初始化笔记控制器
     * 订阅 CONCEPT_VIEWED 事件，在概念切换时自动加载对应笔记
     */
    function init() {
        if (_initialized) return;

        // 概念切换时自动加载笔记
        AppEventBus.subscribe('CONCEPT_VIEWED', function (data) {
            if (data && data.keyword) {
                loadNoteForConcept(data.keyword);
            }
        });

        _initialized = true;
    }

    /**
     * 为指定概念加载笔记并通知视图更新
     *
     * @param {string} keyword - 概念名称
     */
    function loadNoteForConcept(keyword) {
        // 标记为当前概念
        _currentKeyword = keyword;
        _currentNote = null;
        _isDirty = false;

        // 通知视图进入加载态
        if (window.NotesView) {
            NotesView.setLoading();
        }

        // 调用 API 获取笔记
        if (!window.AppAPI || typeof AppAPI.getNote !== 'function') {
            NotesView.setError('笔记功能暂不可用');
            return;
        }

        AppAPI.getNote(keyword)
            .then(function (res) {
                // api-client.js 已解包 data 层，res 直接是后端返回的数据对象
                if (res && res.has_note && res.note) {
                    _currentNote = res.note;
                    NotesView.showNote(res.note.note_content || '');
                } else {
                    _currentNote = null;
                    NotesView.showEmpty();
                }
            })
            .catch(function (err) {
                console.warn('[NotesController] 加载笔记失败:', err);
                NotesView.setError('加载失败');
            });
    }

    /**
     * 保存当前笔记（由视图调用）
     *
     * @param {string} content - 笔记内容
     */
    function saveNote(content) {
        if (!_currentKeyword || _isSaving) return;

        _isSaving = true;
        NotesView.setSaveStatus('saving');

        if (!window.AppAPI || typeof AppAPI.saveNote !== 'function') {
            _isSaving = false;
            NotesView.setSaveStatus('error');
            return;
        }

        AppAPI.saveNote(_currentKeyword, content)
            .then(function (res) {
                _isSaving = false;
                _isDirty = false;

                if (res && res.note) {
                    _currentNote = res.note;
                }
                NotesView.setSaveStatus('saved');
            })
            .catch(function (err) {
                _isSaving = false;
                console.warn('[NotesController] 保存笔记失败:', err);
                NotesView.setSaveStatus('error');
            });
    }

    /**
     * 删除当前概念的笔记（由视图调用）
     */
    function deleteNote() {
        if (!_currentKeyword || _isSaving) return;

        if (!confirm('确定要删除这条笔记吗？此操作不可恢复。')) return;

        _isSaving = true;

        if (!window.AppAPI || typeof AppAPI.deleteNote !== 'function') {
            _isSaving = false;
            return;
        }

        AppAPI.deleteNote(_currentKeyword)
            .then(function () {
                _isSaving = false;
                _currentNote = null;
                _isDirty = false;
                NotesView.showEmpty();
                NotesView.updateButtonHasContent(false);
            })
            .catch(function (err) {
                _isSaving = false;
                console.warn('[NotesController] 删除笔记失败:', err);
                alert('删除失败，请稍后重试');
            });
    }

    /**
     * 标记笔记已被修改（视图编辑时调用）
     */
    function markDirty() {
        _isDirty = true;
    }

    /**
     * 获取当前是否有未保存的修改（用于切换概念时提示）
     *
     * @returns {boolean}
     */
    function isDirty() {
        return _isDirty;
    }

    window.NotesController = {
        init: init,
        saveNote: saveNote,
        deleteNote: deleteNote,
        markDirty: markDirty,
        isDirty: isDirty
    };
})();
