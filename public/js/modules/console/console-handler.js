/**
 * @module ConsoleHandler
 * @description 控制台逻辑。回车事件、输入校验、触发概念探索。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies event-bus.js, console-view.js
 * 
 * @example
 * AppConsoleHandler.init();
 */
(function () {
    'use strict';

    /** @type {HTMLInputElement|null} 输入框DOM */
    var $inputElement = null;

    /**
     * 初始化控制台逻辑
     * 绑定回车事件到输入框
     */
    function init() {
        $inputElement = document.getElementById('console-input');
        if ($inputElement) {
            $inputElement.addEventListener('keydown', handleKeyDown);
        }
    }

    /**
     * 处理键盘按下事件
     * 仅在回车键时触发搜索
     * 
     * @param {KeyboardEvent} event - 键盘事件
     */
    function handleKeyDown(event) {
        if (event.key !== 'Enter') return;

        var keyword = AppConsoleView.getInputValue();

        if (!keyword) {
            showInputHint('请输入概念名称');
            return;
        }

        // 如果搜索下拉框可见，优先让它处理（避免重复发布 CONSOLE_SEARCH）
        // search-view 的 keydown 已 stopPropagation，走到这里说明下拉框不可见或未拦截
        if (window.SearchView) {
            SearchView.hideDropdown();
        }

        // 发布控制台搜索事件，由app层处理
        AppEventBus.publish('CONSOLE_SEARCH', { keyword: keyword });

        // 清空输入框
        AppConsoleView.clearInput();
    }

    /**
     * 显示输入框提示信息
     * 临时修改placeholder，2秒后恢复
     * 
     * @param {string} hint - 提示文字
     */
    function showInputHint(hint) {
        if (!$inputElement) return;

        var originalPlaceholder = $inputElement.placeholder;
        $inputElement.placeholder = hint;
        $inputElement.style.borderColor = 'var(--accent-danger)';

        setTimeout(function () {
            $inputElement.placeholder = AppConfig.DEFAULT_PLACEHOLDER;
            $inputElement.style.borderColor = '';
        }, 2000);
    }

    window.AppConsoleHandler = {
        init: init,
        handleKeyDown: handleKeyDown,
        showInputHint: showInputHint
    };

})();
