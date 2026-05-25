/**
 * @module AppConfig
 * @description 全局配置中心。定义API地址、Mock开关、ECharts参数等。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies 无
 *
 * @example
 * const useMock = AppConfig.USE_MOCK;
 */
(function () {
    'use strict';

    /**
     * 全局配置对象
     * @constant {Object} AppConfig
     */
    window.AppConfig = {
        /** @property {boolean} USE_MOCK - 是否使用Mock数据（true=Mock, false=真实后端） */
        USE_MOCK: false,

        /** @property {string} API_BASE_URL - 后端API基础路径 */
        API_BASE_URL: '/api',

        /** @property {number} MOCK_DELAY_MS - Mock数据模拟网络延迟（毫秒） */
        MOCK_DELAY_MS: 200,

        /** @property {number} API_TIMEOUT_MS - API请求超时时间（毫秒） */
        API_TIMEOUT_MS: 300000,

        /** @property {Object} ECHARTS - ECharts力导向图配置参数 */
        ECHARTS: {
            /** @property {number} repulsion - 节点间斥力值 */
            repulsion: 1000,

            /** @property {number} edgeLength - 边的长度 */
            edgeLength: 100,

            /** @property {number} gravity - 向心重力值 */
            gravity: 0.25,

            /** @property {number} friction - 摩擦系数（越低运动越持久） */
            friction: 0.02,

            /** @property {boolean} layoutAnimation - 是否启用布局动画 */
            layoutAnimation: true,

            /** @property {number} nodeSizeRangeMin - 节点最小字号 */
            nodeSizeRangeMin: 14,

            /** @property {number} nodeSizeRangeMax - 节点最大字号 */
            nodeSizeRangeMax: 28
        },

        /** @property {Object} COLORS - 颜色常量 */
        COLORS: {
            /** @property {string} NODE_DEFAULT - 节点默认发光色 */
            NODE_DEFAULT: '#4fc3f7',

            /** @property {string} NODE_HOVER - 节点悬停发光色 */
            NODE_HOVER: '#81d4fa',

            /** @property {string} NODE_HIGHLIGHT - 节点高亮发光色 */
            NODE_HIGHLIGHT: '#ffb74d',

            /** @property {string} BRANCH_BTN - 分支按钮背景色 */
            BRANCH_BTN: 'rgba(79, 195, 247, 0.15)',

            /** @property {string} BRANCH_BTN_HOVER - 分支按钮悬停背景色 */
            BRANCH_BTN_HOVER: 'rgba(79, 195, 247, 0.3)'
        },

        /** @property {string} DEFAULT_PLACEHOLDER - 控制台输入框占位文字 */
        DEFAULT_PLACEHOLDER: '输入你想深挖的概念...'
    };

})();
