/**
 * @module MobileAnnouncement
 * @description 移动端公告 — 底部 Sheet 弹窗，仅展示未读公告
 */
(function () {
    'use strict';

    var API = '/api';

    function init() {
        fetch(API + '/announcements.php?platform=mobile', {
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

        // 全屏遮罩 — 浅色半透明
        var overlay = document.createElement('div');
        overlay.id = 'ann-mobile-overlay';
        overlay.style.cssText = [
            'position:fixed;top:0;left:0;right:0;bottom:0;',
            'background:rgba(26,28,30,0.35);',
            'z-index:20000;',
            'display:flex;align-items:flex-start;justify-content:center;',
            'padding:0 20px;',
            'box-sizing:border-box;',
            'backdrop-filter:blur(4px);',
            '-webkit-backdrop-filter:blur(4px);',
            'animation:annFadeIn .22s ease;',
        ].join('');

        // 居中卡片 — 白底 + 大圆角，纵向位于上 1/3
        var card = document.createElement('div');
        card.style.cssText = [
            'width:100%;max-width:420px;',
            'margin-top:18vh;',
            'background:#FFFFFF;',
            'border:1px solid #E8E9EB;',
            'border-radius:24px;',
            'padding:24px 22px 20px;',
            'box-shadow:0 16px 48px rgba(0,0,0,0.16),0 4px 16px rgba(0,0,0,0.08);',
            'box-sizing:border-box;',
            'animation:annPop .28s cubic-bezier(.22,1.2,.36,1);',
            'position:relative;',
            'max-height:64vh;overflow-y:auto;',
        ].join('');

        // 顶部标记小圆点（纯装饰）
        var badge = document.createElement('div');
        badge.style.cssText = 'display:inline-flex;align-items:center;gap:6px;padding:4px 10px;background:rgba(37,99,235,0.08);border-radius:999px;margin-bottom:12px;';
        var dot = document.createElement('span');
        dot.style.cssText = 'width:6px;height:6px;border-radius:50%;background:#2563EB;';
        var badgeText = document.createElement('span');
        badgeText.textContent = '公告';
        badgeText.style.cssText = 'font-size:12px;color:#2563EB;font-weight:600;letter-spacing:0.3px;';
        badge.appendChild(dot);
        badge.appendChild(badgeText);

        // 标题
        var titleEl = document.createElement('div');
        titleEl.textContent = ann.title;
        titleEl.style.cssText = 'font-size:18px;font-weight:700;color:#1A1C1E;margin-bottom:12px;line-height:1.4;';

        // 正文
        var bodyEl = document.createElement('div');
        bodyEl.textContent = ann.content;
        bodyEl.style.cssText = 'font-size:14px;color:#70777F;line-height:1.75;white-space:pre-wrap;margin-bottom:20px;';

        // 底部：时间 + 按钮
        var footer = document.createElement('div');
        footer.style.cssText = 'display:flex;justify-content:space-between;align-items:center;gap:12px;';

        var timeEl = document.createElement('span');
        timeEl.textContent = ann.created_at || '';
        timeEl.style.cssText = 'font-size:12px;color:#A0A5AB;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;';

        var dismissBtn = document.createElement('button');
        dismissBtn.textContent = '知道了';
        dismissBtn.style.cssText = [
            'padding:10px 24px;',
            'background:#2563EB;',
            'border:none;',
            'border-radius:12px;',
            'color:#FFFFFF;',
            'font-size:15px;font-weight:600;',
            'cursor:pointer;',
            'transition:background .15s,transform .1s;',
            '-webkit-tap-highlight-color:transparent;',
            'flex-shrink:0;',
        ].join('');
        dismissBtn.addEventListener('touchstart', function () { this.style.background = '#1D4ED8'; this.style.transform = 'scale(0.97)'; });
        dismissBtn.addEventListener('touchend', function () { this.style.background = '#2563EB'; this.style.transform = ''; });
        dismissBtn.addEventListener('click', close);

        footer.appendChild(timeEl);
        footer.appendChild(dismissBtn);

        card.appendChild(badge);
        card.appendChild(titleEl);
        card.appendChild(bodyEl);
        card.appendChild(footer);
        overlay.appendChild(card);
        document.body.appendChild(overlay);

        // 注入动画 keyframes（只注入一次）
        if (!document.getElementById('ann-mobile-style')) {
            var style = document.createElement('style');
            style.id = 'ann-mobile-style';
            style.textContent = [
                '@keyframes annFadeIn{from{opacity:0}to{opacity:1}}',
                '@keyframes annPop{from{opacity:0;transform:translateY(-12px) scale(0.96)}to{opacity:1;transform:translateY(0) scale(1)}}',
            ].join('');
            document.head.appendChild(style);
        }

        overlay._annId = ann.id;
        overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
    }

    function close() {
        var overlay = document.getElementById('ann-mobile-overlay');
        if (!overlay) return;
        var annId = overlay._annId;
        overlay.remove();

        if (annId) {
            fetch(API + '/announcements.php', {
                method: 'POST',
                credentials: 'include',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ action: 'view', announcement_id: annId })
            }).catch(function () {});
        }
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', function () { setTimeout(init, 600); });
    } else {
        setTimeout(init, 600);
    }
})();
