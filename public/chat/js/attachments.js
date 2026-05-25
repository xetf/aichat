/**
 * 聊天附件模块：图片 / 文件上传、前端解析、预览 chips、随消息发送的载荷构造。
 * 暴露全局 ChatAttachments 单例。
 *
 * 状态结构：
 *   items: [{ id, kind: 'image' | 'file', name, mime, size, data_url?, text_excerpt?, status: 'ready' | 'parsing' | 'error' }]
 *
 * 每条消息发送后 clear()，不保留跨消息状态。
 */
(function () {
    'use strict';

    var PDF_JS_URL = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@4.6.82/build/pdf.min.mjs';
    var PDF_JS_WORKER_URL = 'https://cdn.jsdelivr.net/npm/pdfjs-dist@4.6.82/build/pdf.worker.min.mjs';
    var MAMMOTH_URL = 'https://cdn.jsdelivr.net/npm/mammoth@1.8.0/mammoth.browser.min.js';

    var TEXT_LIKE_EXT = /\.(txt|md|markdown|json|csv|tsv|log|xml|yml|yaml|toml|ini|html?|css|js|ts|tsx|jsx|py|rb|go|rs|java|c|h|cpp|hpp|cs|php|sh|bat|sql|conf|env)$/i;
    var TEXT_EXCERPT_LIMIT = 80000; // 字符上限，前端先裁，后端兜底
    var IMAGE_BASE64_LIMIT_BYTES = 5 * 1024 * 1024; // 5MB raw

    var nextId = 1;
    var items = [];
    var currentProvider = null; // { capabilities: {...} }
    var imageToolInputAllowed = false;
    var pdfJsPromise = null;
    var mammothPromise = null;

    function getCapabilities() {
        return (currentProvider && currentProvider.capabilities) || {};
    }

    function imageInputMode() {
        var input = getCapabilities().input || {};
        if (input.image) {
            return 'model';
        }
        if (imageToolInputAllowed && input.image_tool) {
            return 'tool';
        }
        return 'off';
    }

    function isImageInputAllowed() {
        return imageInputMode() !== 'off';
    }

    function isFileInputAllowed() {
        return !!(getCapabilities().input && getCapabilities().input.file_text);
    }

    function setProvider(provider) {
        currentProvider = provider || null;
        // Images may be consumed by the Agent image tool even when the current chat model has no vision input.
        if (!isImageInputAllowed()) {
            items = items.filter(function (it) { return it.kind !== 'image'; });
        }
        if (!isFileInputAllowed()) {
            items = items.filter(function (it) { return it.kind !== 'file'; });
        }
        applyMenuState();
        renderPreview();
    }

    function applyMenuState() {
        var imageBtn = document.getElementById('attach-image-btn');
        var fileBtn = document.getElementById('attach-file-btn');
        if (imageBtn) {
            var mode = imageInputMode();
            imageBtn.disabled = mode === 'off';
            imageBtn.title = mode === 'model'
                ? '上传图片'
                : (mode === 'tool' ? '上传图片（仅供 Agent 图片工具使用）' : '当前模型不允许图片输入，也未开启图片工具素材');
        }
        if (fileBtn) {
            fileBtn.disabled = !isFileInputAllowed();
            fileBtn.title = isFileInputAllowed() ? '上传文件' : '当前模型不支持文件输入';
        }
        // 整个 + 按钮：两个都不支持时灰掉
        var plus = document.getElementById('composer-plus-btn');
        if (plus) {
            plus.disabled = false;
            plus.title = '添加附件与工具选项';
        }
    }

    function getAll() {
        // 只返回已就绪的附件，过滤还在解析或错误状态的
        return items.filter(function (it) { return it.status === 'ready'; }).map(function (it) {
            if (it.kind === 'image') {
                return { kind: 'image', name: it.name, mime: it.mime, size: it.size, data_url: it.data_url };
            }
            return { kind: 'file', name: it.name, mime: it.mime, size: it.size, text_excerpt: it.text_excerpt };
        });
    }

    function clear() {
        items = [];
        renderPreview();
    }

    function remove(id) {
        items = items.filter(function (it) { return it.id !== id; });
        renderPreview();
    }

    function hasPending() {
        return items.some(function (it) { return it.status === 'parsing'; });
    }

    // ===== 文件入口 =====

    function handleImageFiles(fileList) {
        if (!fileList || !fileList.length) { return; }
        if (!isImageInputAllowed()) {
            announce('当前模型不允许图片输入，也没有开启图片工具素材上传。', 'error');
            return;
        }
        Array.prototype.forEach.call(fileList, function (file) {
            if (!file.type || file.type.indexOf('image/') !== 0) {
                announce('「' + file.name + '」不是图片，已跳过', 'error');
                return;
            }
            if (file.size > IMAGE_BASE64_LIMIT_BYTES) {
                announce('「' + file.name + '」超过 5MB，请压缩后再传', 'error');
                return;
            }
            var entry = {
                id: nextId++,
                kind: 'image',
                name: file.name,
                mime: file.type || 'image/png',
                size: file.size || 0,
                data_url: '',
                status: 'parsing',
            };
            items.push(entry);
            renderPreview();

            var reader = new FileReader();
            reader.onload = function (e) {
                entry.data_url = String(e.target.result || '');
                entry.status = 'ready';
                renderPreview();
            };
            reader.onerror = function () {
                entry.status = 'error';
                announce('「' + file.name + '」读取失败', 'error');
                items = items.filter(function (it) { return it !== entry; });
                renderPreview();
            };
            reader.readAsDataURL(file);
        });
    }

    function handleTextFiles(fileList) {
        if (!fileList || !fileList.length) { return; }
        if (!isFileInputAllowed()) {
            announce('当前模型不支持文件输入，请切换到带 📎 文件解析的模型。', 'error');
            return;
        }
        Array.prototype.forEach.call(fileList, function (file) {
            var entry = {
                id: nextId++,
                kind: 'file',
                name: file.name,
                mime: file.type || '',
                size: file.size || 0,
                text_excerpt: '',
                status: 'parsing',
            };
            items.push(entry);
            renderPreview();

            parseFileToText(file).then(function (text) {
                if (!text || !text.trim()) {
                    items = items.filter(function (it) { return it !== entry; });
                    renderPreview();
                    announce('「' + file.name + '」未能提取出文本（可能是扫描件）', 'error');
                    return;
                }
                entry.text_excerpt = text.length > TEXT_EXCERPT_LIMIT ? text.slice(0, TEXT_EXCERPT_LIMIT) + '\n\n...（已截断）' : text;
                entry.status = 'ready';
                renderPreview();
            }).catch(function (err) {
                items = items.filter(function (it) { return it !== entry; });
                renderPreview();
                announce('「' + file.name + '」解析失败：' + (err && err.message ? err.message : '未知错误'), 'error');
            });
        });
    }

    function parseFileToText(file) {
        var name = (file.name || '').toLowerCase();
        if (name.endsWith('.pdf') || file.type === 'application/pdf') {
            return parsePdf(file);
        }
        if (name.endsWith('.docx') || file.type === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document') {
            return parseDocx(file);
        }
        if (TEXT_LIKE_EXT.test(name) || (file.type && file.type.indexOf('text/') === 0) || file.type === 'application/json') {
            return readAsText(file);
        }
        // 兜底：尝试当文本读
        return readAsText(file);
    }

    function readAsText(file) {
        return new Promise(function (resolve, reject) {
            var reader = new FileReader();
            reader.onload = function (e) { resolve(String(e.target.result || '')); };
            reader.onerror = function () { reject(new Error('FileReader 读取失败')); };
            reader.readAsText(file, 'UTF-8');
        });
    }

    function loadPdfJs() {
        if (pdfJsPromise) { return pdfJsPromise; }
        pdfJsPromise = import(/* webpackIgnore: true */ PDF_JS_URL).then(function (mod) {
            // pdfjs-dist v4 ESM 导出形式
            var pdfjs = mod.default || mod;
            if (pdfjs.GlobalWorkerOptions) {
                pdfjs.GlobalWorkerOptions.workerSrc = PDF_JS_WORKER_URL;
            }
            return pdfjs;
        }).catch(function (err) {
            pdfJsPromise = null;
            throw new Error('加载 PDF 解析库失败：' + (err && err.message ? err.message : err));
        });
        return pdfJsPromise;
    }

    function parsePdf(file) {
        return file.arrayBuffer().then(function (buffer) {
            return loadPdfJs().then(function (pdfjs) {
                return pdfjs.getDocument({ data: buffer }).promise.then(function (pdf) {
                    var promises = [];
                    for (var i = 1; i <= pdf.numPages; i++) {
                        promises.push(pdf.getPage(i).then(function (page) {
                            return page.getTextContent().then(function (textContent) {
                                return textContent.items.map(function (it) { return it.str; }).join(' ');
                            });
                        }));
                    }
                    return Promise.all(promises).then(function (pages) {
                        return pages.join('\n\n').trim();
                    });
                });
            });
        });
    }

    function loadMammoth() {
        if (mammothPromise) { return mammothPromise; }
        mammothPromise = new Promise(function (resolve, reject) {
            if (window.mammoth) { resolve(window.mammoth); return; }
            var script = document.createElement('script');
            script.src = MAMMOTH_URL;
            script.async = true;
            script.onload = function () {
                if (window.mammoth) { resolve(window.mammoth); }
                else { reject(new Error('mammoth 加载完成但未注册到 window')); }
            };
            script.onerror = function () { reject(new Error('加载 docx 解析库失败')); };
            document.head.appendChild(script);
        });
        return mammothPromise;
    }

    function parseDocx(file) {
        return file.arrayBuffer().then(function (buffer) {
            return loadMammoth().then(function (mammoth) {
                return mammoth.extractRawText({ arrayBuffer: buffer }).then(function (result) {
                    return (result && result.value) ? String(result.value).trim() : '';
                });
            });
        });
    }

    // ===== UI =====

    function renderPreview() {
        var preview = document.getElementById('attachment-preview');
        if (!preview) { return; }
        if (!items.length) {
            preview.innerHTML = '';
            preview.hidden = true;
            return;
        }
        preview.hidden = false;
        preview.innerHTML = '';
        items.forEach(function (it) {
            var chip = document.createElement('div');
            chip.className = 'attachment-chip' + (it.status === 'parsing' ? ' is-loading' : '');
            chip.dataset.id = String(it.id);

            var thumb;
            if (it.kind === 'image' && it.data_url) {
                thumb = document.createElement('img');
                thumb.className = 'attachment-chip__thumb';
                thumb.src = it.data_url;
                thumb.alt = it.name;
            } else {
                thumb = document.createElement('span');
                thumb.className = 'attachment-chip__icon';
                thumb.textContent = it.kind === 'image' ? '🖼' : '📎';
            }
            chip.appendChild(thumb);

            var body = document.createElement('div');
            body.className = 'attachment-chip__body';
            var nameEl = document.createElement('span');
            nameEl.className = 'attachment-chip__name';
            nameEl.textContent = it.name;
            body.appendChild(nameEl);
            var sizeEl = document.createElement('span');
            sizeEl.className = 'attachment-chip__size';
            sizeEl.textContent = it.status === 'parsing' ? '解析中…' : (it.kind === 'image' ? formatSize(it.size) : (formatSize(it.size) + ' · ' + (it.text_excerpt ? Math.round(it.text_excerpt.length / 1000) + 'K 字符' : '')));
            body.appendChild(sizeEl);
            chip.appendChild(body);

            var removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'attachment-chip__remove';
            removeBtn.setAttribute('aria-label', '移除附件');
            removeBtn.textContent = '×';
            removeBtn.addEventListener('click', function () { remove(it.id); });
            chip.appendChild(removeBtn);

            preview.appendChild(chip);
        });
    }

    function formatSize(bytes) {
        bytes = parseInt(bytes, 10) || 0;
        if (bytes <= 0) { return ''; }
        if (bytes < 1024) { return bytes + 'B'; }
        if (bytes < 1024 * 1024) { return Math.round(bytes / 1024) + 'KB'; }
        return (bytes / 1024 / 1024).toFixed(1) + 'MB';
    }

    function announce(msg, type) {
        var line = document.getElementById('status-line');
        if (line) {
            line.textContent = msg;
            line.dataset.tone = type || '';
            setTimeout(function () {
                if (line.textContent === msg) {
                    line.textContent = 'Enter 发送，Shift + Enter 换行';
                    line.dataset.tone = '';
                }
            }, 4000);
        }
        if (window.console) { window.console.warn('[ChatAttachments]', msg); }
    }

    // ===== 绑定 =====

    function bindUI() {
        var plusBtn = document.getElementById('composer-plus-btn');
        var menu = document.getElementById('composer-plus-menu');
        var imageInput = document.getElementById('image-file-input');
        var textInput = document.getElementById('text-file-input');
        var imageBtn = document.getElementById('attach-image-btn');
        var fileBtn = document.getElementById('attach-file-btn');

        if (!plusBtn || !menu) { return; }

        plusBtn.addEventListener('click', function (e) {
            e.stopPropagation();
            if (plusBtn.disabled) { return; }
            var open = !menu.hidden;
            menu.hidden = open;
            plusBtn.setAttribute('aria-expanded', open ? 'false' : 'true');
        });

        document.addEventListener('click', function (e) {
            if (!menu.hidden && !menu.contains(e.target) && e.target !== plusBtn) {
                menu.hidden = true;
                plusBtn.setAttribute('aria-expanded', 'false');
            }
        });

        if (imageBtn && imageInput) {
            imageBtn.addEventListener('click', function () {
                if (imageBtn.disabled) { return; }
                imageInput.value = '';
                imageInput.click();
                menu.hidden = true;
                plusBtn.setAttribute('aria-expanded', 'false');
            });
            imageInput.addEventListener('change', function () {
                handleImageFiles(imageInput.files);
            });
        }
        if (fileBtn && textInput) {
            fileBtn.addEventListener('click', function () {
                if (fileBtn.disabled) { return; }
                textInput.value = '';
                textInput.click();
                menu.hidden = true;
                plusBtn.setAttribute('aria-expanded', 'false');
            });
            textInput.addEventListener('change', function () {
                handleTextFiles(textInput.files);
            });
        }

        // 拖拽上传 + 粘贴图片
        var composer = document.getElementById('composer-form');
        if (composer) {
            ['dragenter', 'dragover'].forEach(function (evt) {
                composer.addEventListener(evt, function (e) { e.preventDefault(); });
            });
            composer.addEventListener('drop', function (e) {
                if (!e.dataTransfer || !e.dataTransfer.files || !e.dataTransfer.files.length) { return; }
                e.preventDefault();
                var images = [];
                var files = [];
                Array.prototype.forEach.call(e.dataTransfer.files, function (f) {
                    if (f.type && f.type.indexOf('image/') === 0) { images.push(f); } else { files.push(f); }
                });
                if (images.length) { handleImageFiles(images); }
                if (files.length) { handleTextFiles(files); }
            });
        }
        var input = document.getElementById('message-input');
        if (input) {
            input.addEventListener('paste', function (e) {
                if (!e.clipboardData || !e.clipboardData.items) { return; }
                var pastedImages = [];
                Array.prototype.forEach.call(e.clipboardData.items, function (item) {
                    if (item.kind === 'file' && item.type && item.type.indexOf('image/') === 0) {
                        var f = item.getAsFile();
                        if (f) { pastedImages.push(f); }
                    }
                });
                if (pastedImages.length && isImageInputAllowed()) {
                    e.preventDefault();
                    handleImageFiles(pastedImages);
                }
            });
        }
    }

    window.ChatAttachments = {
        init: function () { bindUI(); applyMenuState(); renderPreview(); },
        setProvider: setProvider,
        setImageToolInputAllowed: function (enabled) {
            imageToolInputAllowed = !!enabled;
            applyMenuState();
        },
        getAll: getAll,
        clear: clear,
        hasPending: hasPending,
        count: function () { return items.length; },
    };
})();
