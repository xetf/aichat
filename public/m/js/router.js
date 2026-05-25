/**
 * 移动端路由器 - 管理 Tab 切换和 Push 页面栈
 */
(function () {
    'use strict';

    var _currentTab = 'starry';
    var _pushStack = [];  // 页面栈: [{id, params}]
    var _nav = null;
    var _header = null;

    function init() {
        _nav = document.getElementById('m-nav');
        _header = document.getElementById('m-header');

        // 底部 Tab 按钮事件
        var btns = _nav.querySelectorAll('.m-nav__btn');
        for (var i = 0; i < btns.length; i++) {
            btns[i].addEventListener('click', function () {
                switchTab(this.getAttribute('data-tab'));
            });
        }
    }

    function switchTab(tabName) {
        if (tabName === _currentTab && _pushStack.length === 0) return;

        // 关闭所有 push 页面
        _closeAllPush();

        // 隐藏所有 tab 页
        var pages = document.querySelectorAll('.m-page[data-tab]');
        for (var i = 0; i < pages.length; i++) {
            pages[i].classList.remove('m-page--active');
        }

        // 显示目标 tab
        var target = document.getElementById('page-' + tabName);
        if (target) target.classList.add('m-page--active');

        // 更新底部导航高亮
        var btns = _nav.querySelectorAll('.m-nav__btn');
        for (var j = 0; j < btns.length; j++) {
            btns[j].classList.toggle('m-nav__btn--active', btns[j].getAttribute('data-tab') === tabName);
        }

        // 恢复导航栏
        _nav.classList.remove('m-nav--hidden');
        _header.classList.remove('m-hidden');

        _currentTab = tabName;
    }

    function push(pageId, params) {
        var page = document.getElementById(pageId);
        if (!page) return;

        // 隐藏底部导航 + 全局header
        _nav.classList.add('m-nav--hidden');
        _header.classList.add('m-hidden');

        // 设置 main 区域占满
        document.getElementById('m-main').style.top = '0';
        document.getElementById('m-main').style.bottom = '0';

        // push 入栈
        _pushStack.push({ id: pageId, params: params || {} });

        // 动态 z-index：深度越深越高，确保新页面始终在旧页面上方
        page.style.zIndex = 100 + _pushStack.length;

        // 触发页面 onShow
        page.classList.add('m-page--active');
        requestAnimationFrame(function () {
            page.classList.add('m-page--active');
        });

        // 通知对应模块
        var evt = new CustomEvent('m-page-show', { detail: { pageId: pageId, params: params || {} } });
        window.dispatchEvent(evt);
    }

    function pop() {
        if (_pushStack.length === 0) return;

        var top = _pushStack.pop();
        var page = document.getElementById(top.id);
        if (page) {
            page.classList.remove('m-page--active');
            page.style.zIndex = '';
        }

        // 如果还有 push 页面在栈中，保持隐藏导航
        if (_pushStack.length === 0) {
            _nav.classList.remove('m-nav--hidden');
            _header.classList.remove('m-hidden');
            document.getElementById('m-main').style.top = '';
            document.getElementById('m-main').style.bottom = '';
        }
    }

    function _closeAllPush() {
        while (_pushStack.length > 0) {
            var item = _pushStack.pop();
            var page = document.getElementById(item.id);
            if (page) {
                page.classList.remove('m-page--active');
                page.style.zIndex = '';
            }
        }
        document.getElementById('m-main').style.top = '';
        document.getElementById('m-main').style.bottom = '';
    }

    function popToRoot() {
        _closeAllPush();
        _nav.classList.remove('m-nav--hidden');
        _header.classList.remove('m-hidden');
        document.getElementById('m-main').style.top = '';
        document.getElementById('m-main').style.bottom = '';
    }

    function getCurrentTab() { return _currentTab; }
    function getPushDepth() { return _pushStack.length; }

    window.MRouter = {
        init: init,
        switchTab: switchTab,
        push: push,
        pop: pop,
        popToRoot: popToRoot,
        getCurrentTab: getCurrentTab,
        getPushDepth: getPushDepth
    };
})();
