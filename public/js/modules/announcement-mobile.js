/**
 * @module AnnouncementMobile
 * @description 移动端公告 — 仅在窄屏下展示，从底部滑入的 Sheet 样式
 *              只展示一次；有新公告（新 id）才再次弹出。
 */
(function () {
    'use strict';

    function init() {
        // 仅在移动端（宽度 < 768px）展示
        if (window.innerWidth >= 768) return;

        fetch(AppConfig.API_BASE_URL + '/announcements.php?platform=mobile', {
            credentials: 'include'
        })
        .then(function (r) { return r.json(); })
        .then(function (json) {
            if (!json.success) return;
            var ann = json.data.announcement;
            var viewed = json.data.viewed;
            if (!ann || viewed) return;
            showSheet(ann);
        })
        .catch(function () {});
    }

    function showSheet(ann) {
        if (document.getElementById('ann-mobile-overlay')) return;

        // 背景遮罩
        var overlay = document.createElement('div');
        overlay.id = 'ann-mobile-overlay';
        overlay.style.cssText = [
            'position:fixed;top:0;left:0;right:0;bottom:0;',
            'background:rgba(0,0,0,0.55);',
            'z-index:20000;',
            'display:flex;align-items:flex-end;justify-content:center;',
            'backdrop-filter:blur(3px);',
            'animation:annFadeIn .25s ease;',
        ].join('');

        // 底部 Sheet
        var sheet = document.createElement('div');
        sheet.style.cssText = [
            'width:100%;max-height:70vh;',
            'background:#1e1e30;',
            'border-top:1px solid rgba(196,181,224,0.2);',
            'border-radius:16px 16px 0 0;',
            'padding:20px 20px 32px;',
            'overflow-y:auto;',
            'box-sizing:border-box;',
            'animation:annSlideUp .3s ease;',
            'position:relative;',
        ].join('');

        // 把手指示器
        var handle = document.createElement('div');
        handle.style.cssText = 'width:40px;height:4px;background:rgba(196,181,224,0.3);border-radius:2px;margin:0 auto 16px;';

        // 标题
        var titleEl = document.createElement('div');
        titleEl.textContent = ann.title;
        titleEl.style.cssText = 'font-size:17px;font-weight:700;color:#c4b5e0;margin-bottom:12px;line-height:1.4;';

        // 正文
        var bodyEl = document.createElement('div');
        bodyEl.textContent = ann.content;
        bodyEl.style.cssText = 'font-size:14px;color:#d0d0d0;line-height:1.8;white-space:pre-wrap;margin-bottom:20px;';

        // 底部：时间 + 按钮
        var footer = document.createElement('div');
        footer.style.cssText = 'display:flex;justify-content:space-between;align-items:center;';

        var timeEl = document.createElement('span');
        timeEl.textContent = ann.created_at || '';
        timeEl.style.cssText = 'font-size:12px;color:#666;';

        var dismissBtn = document.createElement('button');
        dismissBtn.textContent = '知道了';
        dismissBtn.style.cssText = [
            'padding:9px 28px;',
            'background:rgba(196,181,224,0.15);',
            'border:1px solid rgba(196,181,224,0.3);',
            'border-radius:8px;',
            'color:#c4b5e0;',
            'font-size:15px;',
            'cursor:pointer;',
            '-webkit-tap-highlight-color:transparent;',
        ].join('');
        dismissBtn.addEventListener('touchstart', function () { this.style.background = 'rgba(196,181,224,0.28)'; });
        dismissBtn.addEventListener('touchend', function () { this.style.background = 'rgba(196,181,224,0.15)'; });
        dismissBtn.addEventListener('click', close);

        footer.appendChild(timeEl);
        footer.appendChild(dismissBtn);

        sheet.appendChild(handle);
        sheet.appendChild(titleEl);
        sheet.appendChild(bodyEl);
        sheet.appendChild(footer);
        overlay.appendChild(sheet);
        document.body.appendChild(overlay);

        // 注入动画 keyframes（只注入一次）
        if (!document.getElementById('ann-mobile-style')) {
            var style = document.createElement('style');
            style.id = 'ann-mobile-style';
            style.textContent = [
                '@keyframes annFadeIn{from{opacity:0}to{opacity:1}}',
                '@keyframes annSlideUp{from{transform:translateY(100%)}to{transform:translateY(0)}}',
            ].join('');
            document.head.appendChild(style);
        }

        overlay._annId = ann.id;
        // 点遮罩背景关闭
        overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
    }

    function close() {
        var overlay = document.getElementById('ann-mobile-overlay');
        if (!overlay) return;
        var annId = overlay._annId;
        overlay.remove();

        // 标记已读
        if (annId) {
            fetch(AppConfig.API_BASE_URL + '/announcements.php', {
                method: 'POST',
                credentials: 'include',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'view', announcement_id: annId })
            }).catch(function () {});
        }
    }

    // 延迟初始化，等 AuthState 完成
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { setTimeout(init, 600); });
    } else {
        setTimeout(init, 600);
    }
})();
