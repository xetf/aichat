/**
 * Image lightbox: click to enlarge + download
 * 暴露为 window.ChatLightbox
 *
 * 使用：
 *   ChatLightbox.open(src, filename?);
 *   ChatLightbox.close();
 *
 * 事件委托 attached to .message-list 上，捕获 .message-content__image
 * 的点击（assistant 的 markdown 图片由 innerHTML 写入，无法逐个绑定）。
 */
(function () {
    'use strict';

    var lightbox = null;
    var imgEl = null;
    var closeBtn = null;
    var downloadBtn = null;
    var currentSrc = '';
    var currentName = '';

    function ensureRefs() {
        if (lightbox) { return; }
        lightbox = document.getElementById('image-lightbox');
        if (!lightbox) { return; }
        imgEl = lightbox.querySelector('.image-lightbox__img');
        closeBtn = lightbox.querySelector('.image-lightbox__close');
        downloadBtn = lightbox.querySelector('.image-lightbox__download');

        // 点遮罩关闭；点图片本身不关
        lightbox.addEventListener('click', function (event) {
            if (event.target === lightbox) {
                close();
            }
        });
        closeBtn.addEventListener('click', function (event) {
            event.stopPropagation();
            close();
        });
        downloadBtn.addEventListener('click', function (event) {
            event.stopPropagation();
            triggerDownload();
        });
        document.addEventListener('keydown', function (event) {
            if (lightbox.hidden) { return; }
            if (event.key === 'Escape') {
                close();
            }
        });

        // 全局事件委托：助手 markdown 图（由 innerHTML 写入）
        document.addEventListener('click', function (event) {
            var target = event.target;
            if (!target || target.tagName !== 'IMG') { return; }
            if (!target.classList.contains('message-content__image')) { return; }
            event.preventDefault();
            event.stopPropagation();
            open(target.src, target.alt || 'image');
        });
    }

    function open(src, name) {
        ensureRefs();
        if (!lightbox || !src) { return; }
        currentSrc = src;
        currentName = name || 'image';
        imgEl.src = src;
        imgEl.alt = currentName;
        lightbox.hidden = false;
        document.body.style.overflow = 'hidden';
    }

    function close() {
        if (!lightbox) { return; }
        lightbox.hidden = true;
        imgEl.src = '';
        currentSrc = '';
        currentName = '';
        document.body.style.overflow = '';
    }

    function inferFilename(src, fallback) {
        var name = String(fallback || 'image');
        try {
            if (src.indexOf('data:') === 0) {
                // data:image/png;base64,...
                var match = /^data:image\/([a-zA-Z0-9+]+)/.exec(src);
                var ext = match ? match[1].replace('+xml', '').toLowerCase() : 'png';
                if (!/\./.test(name)) { name = name + '.' + ext; }
                return name;
            }
            var url = new URL(src, window.location.href);
            var pathname = url.pathname || '';
            var last = pathname.split('/').pop() || '';
            if (last && /\.(png|jpe?g|gif|webp|bmp|svg)$/i.test(last)) {
                return decodeURIComponent(last);
            }
            if (!/\.[a-z0-9]+$/i.test(name)) { name = name + '.png'; }
            return name;
        } catch (e) {
            return name;
        }
    }

    function triggerDownload() {
        if (!currentSrc) { return; }
        var filename = inferFilename(currentSrc, currentName);
        var origLabel = downloadBtn.querySelector('span');
        var origText = origLabel ? origLabel.textContent : '下载';
        if (origLabel) { origLabel.textContent = '下载中…'; }
        downloadBtn.disabled = true;

        // data: URL → 直接 a[download]
        if (currentSrc.indexOf('data:') === 0) {
            saveBlobLikeUrl(currentSrc, filename);
            restore();
            return;
        }

        // 跨域 fetch → blob → a[download]
        // 失败则降级到「直接打开新页签」
        fetch(currentSrc, getDownloadFetchOptions(currentSrc))
            .then(function (r) {
                if (!r.ok) { throw new Error('HTTP ' + r.status); }
                return r.blob();
            })
            .then(function (blob) {
                var blobUrl = URL.createObjectURL(blob);
                saveBlobLikeUrl(blobUrl, filename);
                setTimeout(function () { URL.revokeObjectURL(blobUrl); }, 1500);
                restore();
            })
            .catch(function () {
                // CORS 不允许，浏览器无法读 blob → 退到新页签
                window.open(currentSrc, '_blank', 'noopener');
                restore();
            });

        function restore() {
            if (origLabel) { origLabel.textContent = origText; }
            downloadBtn.disabled = false;
        }
    }

    function saveBlobLikeUrl(href, filename) {
        var a = document.createElement('a');
        a.href = href;
        a.download = filename;
        a.rel = 'noopener';
        document.body.appendChild(a);
        a.click();
        document.body.removeChild(a);
    }

    function getDownloadFetchOptions(src) {
        try {
            var url = new URL(src, window.location.href);
            if (url.origin === window.location.origin) {
                return { mode: 'same-origin', credentials: 'include' };
            }
        } catch (e) {}
        return { mode: 'cors', credentials: 'omit' };
    }

    document.addEventListener('DOMContentLoaded', ensureRefs);

    window.ChatLightbox = {
        open: open,
        close: close
    };
})();
