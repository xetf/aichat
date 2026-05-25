/**
 * @module PanelAnimation
 * @description 面板动画控制。内容左右滑入滑出、过渡效果编排。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies panel-content.js
 * 
 * @example
 * AppPanelAnimation.slideOut(function() {
 *     AppPanelContent.renderConcept(newData);
 *     AppPanelAnimation.slideIn();
 * });
 */
(function () {
    'use strict';

    /** @type {HTMLElement|null} 面板内容区DOM */
    var $bodyElement = null;

    /**
     * 初始化动画模块
     * 获取DOM引用
     */
    function init() {
        $bodyElement = document.querySelector('.panel__body');
    }

    /**
     * 内容向右滑出（左移出视野）
     * 用于当前内容离开时的动画
     * 
     * @param {Function} callback - 滑出完成后的回调函数
     * 
     * @example
     * AppPanelAnimation.slideOut(function() { updateContent(); });
     */
    function slideOut(callback) {
        if (!$bodyElement) {
            if (callback) callback();
            return;
        }

        $bodyElement.style.transition = 'transform 300ms ease, opacity 300ms ease';
        $bodyElement.style.transform = 'translateX(-100%)';
        $bodyElement.style.opacity = '0';

        // 等待动画完成后执行回调
        setTimeout(function () {
            if (callback) callback();
        }, 300);
    }

    /**
     * 内容从右侧滑入
     * 用于新概念内容进入时的动画
     * 
     * @example
     * AppPanelContent.renderConcept(newData);
     * AppPanelAnimation.slideIn();
     */
    function slideIn() {
        if (!$bodyElement) return;

        // 先将内容放在右侧（视窗外）
        $bodyElement.style.transition = 'none';
        $bodyElement.style.transform = 'translateX(100%)';
        $bodyElement.style.opacity = '0';

        // 强制浏览器重排，确保上面的样式立即生效
        $bodyElement.offsetHeight;

        // 然后滑入到正常位置
        $bodyElement.style.transition = 'transform 300ms ease, opacity 300ms ease';
        $bodyElement.style.transform = 'translateX(0)';
        $bodyElement.style.opacity = '1';
    }

    /**
     * 重置动画状态（无动画直接显示内容）
     * 用于面板首次打开或面包屑回退时
     */
    function resetAnimation() {
        if (!$bodyElement) return;

        $bodyElement.style.transition = 'none';
        $bodyElement.style.transform = 'translateX(0)';
        $bodyElement.style.opacity = '1';
    }

    window.AppPanelAnimation = {
        init: init,
        slideOut: slideOut,
        slideIn: slideIn,
        resetAnimation: resetAnimation
    };

})();
