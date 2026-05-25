/**
 * @module PanelCore
 * @description 面板核心逻辑。面板打开/关闭、遮罩控制、CSS类切换。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies config.js, event-bus.js
 * 
 * @example
 * AppPanelCore.openPanel();
 * AppPanelCore.closePanel();
 */
(function () {
    'use strict';

    /** @type {HTMLElement|null} 面板DOM元素 */
    var $panelElement = null;

    /** @type {HTMLElement|null} 遮罩层DOM元素 */
    var $overlayElement = null;

    /** @type {boolean} 面板是否已打开 */
    var isPanelOpen = false;

    /**
     * 初始化面板模块，获取DOM引用并绑定关闭事件
     * 
     * @example
     * AppPanelCore.init();
     */
    function init() {
        $panelElement = document.getElementById('panel-container');
        $overlayElement = document.getElementById('panel-overlay');

        if (!$panelElement || !$overlayElement) {
            console.error('[PanelCore] 找不到面板或遮罩DOM元素');
            return;
        }

        bindOverlayClick();
        bindCloseButton();
    }

    /**
     * 打开面板
     * 显示遮罩层、面板元素，使星空背景模糊
     * 
     * @example
     * AppPanelCore.openPanel();
     */
    function openPanel() {
        if (isPanelOpen) return;

        isPanelOpen = true;
        $overlayElement.classList.add('panel-overlay--visible');
        $panelElement.classList.add('panel--visible');

        // 使星空背景模糊（仅首页；graph.php 等无星空页跳过）
        if (window.AppStarfieldInteraction && typeof AppStarfieldInteraction.blurStarfield === 'function') {
            AppStarfieldInteraction.blurStarfield();
        }

        // 发布面板打开事件（供返回主页按钮等监听）
        AppEventBus.publish('PANEL_OPENED');
    }

    /**
     * 关闭面板
     * 隐藏遮罩层、面板元素，恢复星空背景清晰
     * 
     * @example
     * AppPanelCore.closePanel();
     */
    function closePanel() {
        if (!isPanelOpen) return;

        isPanelOpen = false;
        $overlayElement.classList.remove('panel-overlay--visible');
        $panelElement.classList.remove('panel--visible');

        // 恢复星空背景清晰（仅首页；graph.php 等无星空页跳过）
        if (window.AppStarfieldInteraction && typeof AppStarfieldInteraction.restoreStarfield === 'function') {
            AppStarfieldInteraction.restoreStarfield();
        }

        // 发布面板关闭事件
        AppEventBus.publish('PANEL_CLOSED');
    }

    /**
     * 检查面板是否已打开
     * 
     * @returns {boolean} 面板打开状态
     */
    function getIsPanelOpen() {
        return isPanelOpen;
    }

    /**
     * 绑定遮罩层点击关闭事件
     * 点击面板外黑色区域关闭面板
     */
    function bindOverlayClick() {
        $overlayElement.addEventListener('click', function () {
            closePanel();
        });
    }

    /**
     * 绑定关闭按钮点击事件
     */
    function bindCloseButton() {
        var $closeBtn = document.getElementById('panel-close-btn');
        if ($closeBtn) {
            $closeBtn.addEventListener('click', function () {
                closePanel();
            });
        }
    }

    /**
     * 获取面板DOM元素引用
     * 
     * @returns {HTMLElement|null} 面板DOM元素
     */
    function getPanelElement() {
        return $panelElement;
    }

    window.AppPanelCore = {
        init: init,
        openPanel: openPanel,
        closePanel: closePanel,
        getIsPanelOpen: getIsPanelOpen,
        getPanelElement: getPanelElement
    };

})();
