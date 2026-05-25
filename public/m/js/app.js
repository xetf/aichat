/**
 * 移动端主入口 - 初始化 + 全局工具
 */
(function () {
    'use strict';

    // ============ App Settings ============
    // 追问上限和路径规划轮次限制已全部移除；此对象保留为空壳以兼容旧代码读取。
    window.MAppSettings = {};

    // ============ Toast ============
    var _toastTimer = null;
    window.MToast = {
        show: function (msg, type) {
            var el = document.getElementById('m-toast');
            if (!el) return;
            clearTimeout(_toastTimer);
            el.textContent = msg;
            el.className = 'm-toast m-toast--visible' + (type === 'error' ? ' m-toast--error' : '');
            _toastTimer = setTimeout(function () {
                el.classList.remove('m-toast--visible');
            }, 3000);
        }
    };

    // ============ Dialog ============
    var _dialogOverlay = null;
    window.MDialog = {
        confirm: function (title, message, onConfirm) {
            if (!_dialogOverlay) {
                _dialogOverlay = document.createElement('div');
                _dialogOverlay.className = 'm-dialog-overlay';
                document.body.appendChild(_dialogOverlay);
            }
            _dialogOverlay.innerHTML =
                '<div class="m-dialog">' +
                    '<div class="m-dialog__title">' + _esc(title) + '</div>' +
                    '<div class="m-dialog__msg">' + _esc(message) + '</div>' +
                    '<div class="m-dialog__actions">' +
                        '<button class="m-dialog__btn" id="dialog-cancel">取消</button>' +
                        '<button class="m-dialog__btn m-dialog__btn--danger" id="dialog-confirm">确定</button>' +
                    '</div>' +
                '</div>';
            _dialogOverlay.classList.add('m-dialog-overlay--visible');

            document.getElementById('dialog-cancel').addEventListener('click', function () {
                _dialogOverlay.classList.remove('m-dialog-overlay--visible');
            });
            document.getElementById('dialog-confirm').addEventListener('click', function () {
                _dialogOverlay.classList.remove('m-dialog-overlay--visible');
                if (onConfirm) onConfirm();
            });
        }
    };

    // ============ Init ============
    document.addEventListener('DOMContentLoaded', function () {
        // 1. 初始化路由
        MRouter.init();

        // 2. 初始化认证
        MAuth.init().then(function () {
            // 3. 初始化各模块
            MStarry.init();
            MConceptPanel.init();
            MMy.init();
            MFavorites.init();
            MHistory.init();
            MProgress.init();
            MPath.init();
            MPathCreate.init();
            MProfile.init();
        });
    });

    function _esc(str) {
        if (!str) return '';
        var div = document.createElement('div');
        div.textContent = str;
        return div.innerHTML;
    }
})();
