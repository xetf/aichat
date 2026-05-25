/**
 * @module ConsoleView
 * @description 控制台视图。底部输入框DOM渲染、占位文字。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies config.js
 * 
 * @example
 * AppConsoleView.init();
 */
(function () {
    'use strict';

    /**
     * 初始化控制台视图
     * 设置输入框占位文字
     */
    function init() {
        var $consoleInput = document.getElementById('console-input');
        if ($consoleInput) {
            $consoleInput.placeholder = AppConfig.DEFAULT_PLACEHOLDER;
        }
    }

    /**
     * 获取控制台输入框DOM元素
     * 
     * @returns {HTMLInputElement|null} 输入框DOM
     */
    function getInputElement() {
        return document.getElementById('console-input');
    }

    /**
     * 清空输入框内容
     */
    function clearInput() {
        var $input = getInputElement();
        if ($input) {
            $input.value = '';
        }
    }

    /**
     * 获取输入框内容
     * 
     * @returns {string} 输入框中的文字
     */
    function getInputValue() {
        var $input = getInputElement();
        return $input ? $input.value.trim() : '';
    }

    window.AppConsoleView = {
        init: init,
        getInputElement: getInputElement,
        clearInput: clearInput,
        getInputValue: getInputValue
    };

})();
