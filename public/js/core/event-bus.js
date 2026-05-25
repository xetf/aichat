/**
 * @module EventBus
 * @description 事件总线模块。实现发布/订阅模式，模块间解耦通信。
 * @author Marx-Nexus Team
 * @version 1.0.0
 * @dependencies 无
 * 
 * @example
 * AppEventBus.subscribe('NODE_CLICKED', function(data) { console.log(data.keyword); });
 * AppEventBus.publish('NODE_CLICKED', { keyword: '商品' });
 */
(function () {
    'use strict';

    /** @type {Object<string, Function[]>} 存储各事件的所有回调函数 */
    var eventListeners = {};

    /**
     * 订阅指定事件
     * 当指定事件被发布时，回调函数将被调用
     * 
     * @param {string} eventName - 事件名称（如 'NODE_CLICKED'）
     * @param {Function} callback - 回调函数，接收事件数据作为参数
     * 
     * @example
     * AppEventBus.subscribe('PANEL_CLOSED', function() { starfield.resume(); });
     */
    function subscribe(eventName, callback) {
        if (typeof eventName !== 'string' || typeof callback !== 'function') {
            console.warn('[EventBus] 订阅参数类型错误');
            return;
        }
        if (!eventListeners[eventName]) {
            eventListeners[eventName] = [];
        }
        eventListeners[eventName].push(callback);
    }

    /**
     * 发布指定事件，触发所有已订阅的回调函数
     * 
     * @param {string} eventName - 事件名称
     * @param {*} [data] - 可选的事件携带数据，将传递给回调函数
     * 
     * @example
     * AppEventBus.publish('CONCEPT_EXPLORED', { keyword: '商品', data: {...} });
     */
    function publish(eventName, data) {
        if (!eventListeners[eventName]) {
            return;
        }
        var listeners = eventListeners[eventName];
        for (var i = 0; i < listeners.length; i++) {
            try {
                listeners[i](data);
            } catch (error) {
                console.error('[EventBus] 回调执行失败 [' + eventName + ']:', error);
            }
        }
    }

    /**
     * 取消订阅指定事件的所有回调
     * 
     * @param {string} eventName - 事件名称
     * 
     * @example
     * AppEventBus.unsubscribe('TEMP_EVENT');
     */
    function unsubscribe(eventName) {
        delete eventListeners[eventName];
    }

    // 将事件总线暴露到全局
    window.AppEventBus = {
        subscribe: subscribe,
        publish: publish,
        unsubscribe: unsubscribe
    };

})();
