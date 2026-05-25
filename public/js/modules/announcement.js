/**
 * @module Announcement
 * @description 公告弹窗 — 登录后检查未读公告，全屏遮罩 + 暗色弹窗
 */
(function () {
    'use strict';

    function init() {
        fetch(AppConfig.API_BASE_URL + '/announcements.php?platform=pc', {
            credentials: 'include'
        })
        .then(function (r) { return r.json(); })
        .then(function (json) {
            if (!json.success) return;
            var ann = json.data.announcement;
            var viewed = json.data.viewed;
            if (!ann || viewed) return;
            showModal(ann);
        })
        .catch(function () {});
    }

    function showModal(ann) {
        if (document.getElementById('announcement-overlay')) return;

        var overlay = document.createElement('div');
        overlay.id = 'announcement-overlay';
        overlay._annId = ann.id;
        overlay.style.cssText = 'position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.6);z-index:20000;display:flex;align-items:center;justify-content:center;backdrop-filter:blur(4px);';

        var card = document.createElement('div');
        card.style.cssText = 'background:#1e1e30;border:1px solid rgba(196,181,224,0.25);border-radius:12px;padding:32px 36px 28px;width:480px;max-width:92vw;max-height:80vh;overflow-y:auto;box-shadow:0 8px 48px rgba(0,0,0,0.5),0 0 0 1px rgba(196,181,224,0.08);position:relative;';

        var closeBtn = document.createElement('button');
        closeBtn.textContent = '×';
        closeBtn.style.cssText = 'position:absolute;top:12px;right:16px;background:none;border:none;font-size:22px;cursor:pointer;color:#888;line-height:1;';
        closeBtn.addEventListener('click', close);

        var title = document.createElement('div');
        title.textContent = ann.title;
        title.style.cssText = 'font-size:18px;font-weight:700;color:#c4b5e0;margin-bottom:16px;padding-right:24px;';

        var body = document.createElement('div');
        body.textContent = ann.content;
        body.style.cssText = 'font-size:14px;color:#d0d0d0;line-height:1.8;white-space:pre-wrap;margin-bottom:20px;';

        var footer = document.createElement('div');
        footer.style.cssText = 'display:flex;justify-content:flex-end;';

        var time = document.createElement('span');
        time.textContent = ann.created_at || '';
        time.style.cssText = 'font-size:12px;color:#666;line-height:32px;';

        var dismissBtn = document.createElement('button');
        dismissBtn.textContent = '知道了';
        dismissBtn.style.cssText = 'margin-left:16px;padding:6px 24px;background:rgba(196,181,224,0.15);border:1px solid rgba(196,181,224,0.3);border-radius:6px;color:#c4b5e0;font-size:14px;cursor:pointer;';
        dismissBtn.addEventListener('mouseenter', function () { this.style.background = 'rgba(196,181,224,0.25)'; });
        dismissBtn.addEventListener('mouseleave', function () { this.style.background = 'rgba(196,181,224,0.15)'; });
        dismissBtn.addEventListener('click', close);

        footer.appendChild(time);
        footer.appendChild(dismissBtn);
        card.appendChild(closeBtn);
        card.appendChild(title);
        card.appendChild(body);
        card.appendChild(footer);
        overlay.appendChild(card);
        document.body.appendChild(overlay);

        overlay.addEventListener('click', function (e) { if (e.target === overlay) close(); });
        document.addEventListener('keydown', function onEsc(e) { if (e.key === 'Escape') { close(); document.removeEventListener('keydown', onEsc); } });
    }

    function close() {
        var overlay = document.getElementById('announcement-overlay');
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
        document.addEventListener('DOMContentLoaded', function () { setTimeout(init, 500); });
    } else {
        setTimeout(init, 500);
    }
})();
