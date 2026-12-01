(function () {
    'use strict';
    if (!window.GNC_IMAGE_FRAMING_CONFIG?.admin) return;
    const maxBytes = 5 * 1024 * 1024;
    const targetMaxEdge = 1920;
    const highResMaxEdge = 2560;
    const highResMaxPixels = 4000000;
    const highResProbeBytes = 64 * 1024;
    const optimizationTimeoutMs = 60000;
    const nativeFetch = window.fetch.bind(window);
    const prepared = new WeakMap();
    let pending = 0;
    let notice;
    function status() {
        if (!notice) {
            notice = document.createElement('div');
            notice.setAttribute('role', 'status');
            notice.style.cssText = 'position:fixed;bottom:20px;left:20px;z-index:2147483647;background:#094024;color:white;padding:12px 18px;border-radius:8px;font:14px system-ui;box-shadow:0 3px 15px #0003';
            document.body.appendChild(notice);
        }
        notice.hidden = pending === 0;
        notice.textContent = 'Optimizing photos to 5 MB…';
    }
    function isRasterImage(file) {
        return !!file && (/^image\/(jpe?g|png|webp|gif)$/i.test(file.type) || /\.(jpe?g|png|webp|gif)$/i.test(file.name || ''));
    }
    function isLargeImage(file) {
        return file.size > maxBytes && (/^image\//i.test(file.type) || /\.(jpe?g|png|webp|gif|svg)$/i.test(file.name));
    }
    function shouldInspectImage(file) {
        return isLargeImage(file) || (isRasterImage(file) && file.size > highResProbeBytes);
    }
    async function readImageDimensions(file) {
        try {
            const slice = file.slice(0, Math.min(file.size, 262144));
            const bytes = new Uint8Array(await slice.arrayBuffer());
            if (bytes.length < 24) return null;
            // PNG IHDR
            if (bytes[0] === 137 && bytes[1] === 80 && bytes[2] === 78 && bytes[3] === 71) {
                const view = new DataView(bytes.buffer, bytes.byteOffset, bytes.byteLength);
                return { width: view.getUint32(16), height: view.getUint32(20) };
            }
            // WebP VP8X / VP8 / VP8L
            if (bytes[0] === 82 && bytes[1] === 73 && bytes[2] === 70 && bytes[3] === 70
                && bytes[8] === 87 && bytes[9] === 69 && bytes[10] === 66 && bytes[11] === 80) {
                const chunk = String.fromCharCode(bytes[12], bytes[13], bytes[14], bytes[15]);
                if (chunk === 'VP8X' && bytes.length >= 30) {
                    if (bytes[20] & 2) return null; // Animated WebP
                    return {
                        width: 1 + (bytes[24] | (bytes[25] << 8) | (bytes[26] << 16)),
                        height: 1 + (bytes[27] | (bytes[28] << 8) | (bytes[29] << 16))
                    };
                }
                if (chunk === 'VP8 ' && bytes.length >= 30 && bytes[23] === 0x9d && bytes[24] === 0x01 && bytes[25] === 0x2a) {
                    return {
                        width: (bytes[26] | (bytes[27] << 8)) & 0x3fff,
                        height: (bytes[28] | (bytes[29] << 8)) & 0x3fff
                    };
                }
                if (chunk === 'VP8L' && bytes.length >= 25 && bytes[20] === 0x2f) {
                    const bits = bytes[21] | (bytes[22] << 8) | (bytes[23] << 16) | (bytes[24] << 24);
                    return { width: (bits & 0x3fff) + 1, height: ((bits >> 14) & 0x3fff) + 1 };
                }
                return null;
            }
            // JPEG SOF markers
            if (bytes[0] === 0xff && bytes[1] === 0xd8) {
                let offset = 2;
                while (offset + 4 <= bytes.length) {
                    if (bytes[offset] !== 0xff) { offset++; continue; }
                    while (offset < bytes.length && bytes[offset] === 0xff) offset++;
                    if (offset >= bytes.length) break;
                    const marker = bytes[offset++];
                    if (marker === 0xd9 || marker === 0xda) break;
                    if (marker === 0x01 || (marker >= 0xd0 && marker <= 0xd8)) continue;
                    if (offset + 2 > bytes.length) break;
                    const len = (bytes[offset] << 8) | bytes[offset + 1];
                    if (len < 2 || offset + len > bytes.length) break;
                    if ((marker >= 0xc0 && marker <= 0xc3) || (marker >= 0xc5 && marker <= 0xc7)
                        || (marker >= 0xc9 && marker <= 0xcb) || (marker >= 0xcd && marker <= 0xcf)) {
                        if (offset + 7 <= bytes.length) {
                            return {
                                height: (bytes[offset + 3] << 8) | bytes[offset + 4],
                                width: (bytes[offset + 5] << 8) | bytes[offset + 6]
                            };
                        }
                        break;
                    }
                    offset += len;
                }
            }
        } catch (_) {}
        return null;
    }
    async function needsOptimization(file) {
        if (isLargeImage(file)) return true;
        if (!isRasterImage(file) || file.size <= highResProbeBytes) return false;
        const dims = await readImageDimensions(file);
        if (!dims || !dims.width || !dims.height) return false;
        return Math.max(dims.width, dims.height) > highResMaxEdge || (dims.width * dims.height) > highResMaxPixels;
    }
    async function decodeForOptimization(blob, maxEdge) {
        if (typeof createImageBitmap === 'function') {
            try {
                const bitmap = await createImageBitmap(blob);
                return {source:bitmap, width:bitmap.width, height:bitmap.height, release:()=>bitmap.close()};
            } catch (_) { /* Try the browser's normal image decoder next. */ }
        }
        const url = URL.createObjectURL(blob), image = new Image();
        try {
            await new Promise((resolve, reject) => {
                image.onload = resolve;
                image.onerror = () => reject(new Error('This photo could not be read. Please choose a valid JPG, PNG or WebP image.'));
                image.src = url;
            });
            return {source:image, width:image.naturalWidth, height:image.naturalHeight, release:()=>URL.revokeObjectURL(url)};
        } catch (error) { URL.revokeObjectURL(url); throw error; }
    }
    async function optimizeInBrowser(file) {
        // Inspect signatures rather than trusting the file extension. Animated
        // formats keep the server path so canvas never silently flattens them.
        const bytes = new Uint8Array(await file.arrayBuffer());
        let mime;
        if (bytes[0] === 255 && bytes[1] === 216 && bytes[2] === 255) mime = 'image/jpeg';
        else if (bytes[0] === 137 && String.fromCharCode(...bytes.slice(1, 4)) === 'PNG') {
            mime = 'image/png';
            const view = new DataView(bytes.buffer);
            for (let offset = 8; offset + 12 <= bytes.length;) {
                const length = view.getUint32(offset);
                const type = String.fromCharCode(...bytes.slice(offset + 4, offset + 8));
                if (type === 'acTL') return null;
                if (type === 'IEND') break;
                if (length > bytes.length - offset - 12) break;
                offset += length + 12;
            }
        } else if (String.fromCharCode(...bytes.slice(0, 4)) === 'RIFF' && String.fromCharCode(...bytes.slice(8, 12)) === 'WEBP') {
            if (String.fromCharCode(...bytes.slice(12, 16)) === 'VP8X' && (bytes[20] & 2)) return null;
            mime = 'image/webp';
        } else return null;
        const bitmap = await decodeForOptimization(new Blob([bytes], {type: mime}), targetMaxEdge);
        const canvas = document.createElement('canvas');
        try {
            if (bitmap.width * bitmap.height > 100000000 || Math.max(bitmap.width, bitmap.height) > 20000) throw new Error('This image is too large to optimize. Please use a smaller photo.');
            let scale = Math.min(1, targetMaxEdge / Math.max(bitmap.width, bitmap.height));
            for (let attempt = 0; attempt < 10; attempt++) {
                canvas.width = Math.max(1, Math.round(bitmap.width * scale));
                canvas.height = Math.max(1, Math.round(bitmap.height * scale));
                const context = canvas.getContext('2d');
                if (!context) return null;
                context.drawImage(bitmap.source, 0, 0, canvas.width, canvas.height);
                const blob = await new Promise(resolve => canvas.toBlob(resolve, mime, Math.max(.6, .88 - attempt * .04)));
                // Keep the original image format and alpha; unsupported encoders
                // fall back to the existing server optimizer.
                if (!blob || blob.type !== mime) return null;
                if (blob.size > 0 && blob.size <= maxBytes) return new File([blob], file.name, {type: mime, lastModified: file.lastModified});
                scale *= Math.max(.25, Math.min(.8, Math.sqrt(maxBytes * .85 / blob.size)));
            }
            return null;
        } finally { bitmap.release(); canvas.width = canvas.height = 0; }
    }
    async function optimize(file) {
        if (!(await needsOptimization(file))) return file;
        if (prepared.has(file)) return prepared.get(file);
        const task = (async () => {
            pending++; status();
            const controller = new AbortController();
            const timeout = setTimeout(() => controller.abort(), optimizationTimeoutMs);
            try {
                const local = await optimizeInBrowser(file);
                if (local) return local;
                if (file.size <= maxBytes) return file;
                const form = new FormData();
                form.set('image', file);
                form.set('csrf_token', window.GNC_IMAGE_FRAMING_CONFIG.csrf || '');
                const response = await nativeFetch('/admin/action/optimize-image.php', { method: 'POST', body: form, credentials: 'same-origin', signal: controller.signal });
                if (!response.ok) {
                    const result = await response.json().catch(() => ({}));
                    throw new Error(result.error || 'Could not optimize this photo. The maximum saved image size is 5 MB. Please choose a smaller image.');
                }
                const blob = await response.blob();
                if (!blob.size || blob.size > maxBytes || !/^image\//.test(blob.type)) throw new Error('The photo could not be optimized to 5 MB.');
                return new File([blob], file.name, { type: blob.type, lastModified: file.lastModified });
            } catch (error) {
                if (error.name === 'AbortError') throw new Error('Photo optimization timed out. Please try again or choose a smaller image.');
                throw error;
            } finally { clearTimeout(timeout); pending--; status(); }
        })();
        prepared.set(file, task);
        try { return await task; } catch (error) { prepared.delete(file); throw error; }
    }
    async function optimizeFiles(files) {
        const result = [];
        for (const file of files) result.push(await optimize(file));
        return result;
    }
    function report(error) {
        const message = /5\s*MB/i.test(error.message) ? error.message : error.message + ' The maximum saved image size is 5 MB. Please choose a smaller image.';
        if (window.AdminDialogs) window.AdminDialogs.alert(message, { title: 'Photo upload' });
        else window.alert(message);
    }
    function validateSelection(input, files, event) {
        if (!input || input._gncInternalChange || event?._gncValidatedSelection) return true;
        if (typeof input._gncBeforeProcessFiles === 'function') {
            if (!input._gncBeforeProcessFiles(files, event)) return false;
            if (event) event._gncValidatedSelection = true;
            return true;
        }
        const maxFiles = parseInt(input.dataset?.maxFiles || '', 10);
        if (Number.isFinite(maxFiles) && maxFiles > 0) {
            const existingSelector = input.dataset?.existingCountSelector || '';
            const existingCount = existingSelector ? document.querySelectorAll(existingSelector).length : 0;
            if (files.length > maxFiles || (existingCount + files.length) > maxFiles) {
                input.value = '';
                const msg = input.dataset?.maxFilesMessage || ('You can only upload a maximum of ' + maxFiles + ' images. Please reduce your selection and try again.');
                if (window.AdminDialogs) window.AdminDialogs.alert(msg, { title: 'Maximum Image Limit Exceeded', danger: true });
                else window.alert(msg);
                return false;
            }
        }
        if (event) event._gncValidatedSelection = true;
        return true;
    }
    // Run before framing, photo checks and each form's existing size validation.
    document.addEventListener('change', async event => {
        const input = event.target;
        if (input.tagName !== 'INPUT' || input.type !== 'file') return;
        if (input._gncInternalChange) return;
        const files = Array.from(input.files || []);
        if (!validateSelection(input, files, event)) {
            event.stopImmediatePropagation();
            return;
        }
        if (!files.some(shouldInspectImage)) return;
        event.stopImmediatePropagation();
        input.disabled = true;
        try {
            const transfer = new DataTransfer();
            for (const file of await optimizeFiles(files)) transfer.items.add(file);
            input.files = transfer.files;
            input.disabled = false;
            input._gncInternalChange = true;
            try {
                input.dispatchEvent(new Event('change', { bubbles: true }));
            } finally {
                input._gncInternalChange = false;
            }
        } catch (error) { input.value = ''; report(error); }
        finally { input.disabled = false; }
    }, true);
    document.addEventListener('drop', async event => {
        const files = Array.from(event.dataTransfer?.files || []);
        const input = event.target?.tagName === 'INPUT' && event.target.type === 'file' ? event.target : null;
        if (input && !validateSelection(input, files, event)) {
            event.preventDefault();
            event.stopImmediatePropagation();
            return;
        }
        if (!files.some(shouldInspectImage)) return;
        event.preventDefault(); event.stopImmediatePropagation();
        try {
            const transfer = new DataTransfer();
            for (const file of await optimizeFiles(files)) transfer.items.add(file);
            event.target.dispatchEvent(new DragEvent('drop', { bubbles: true, cancelable: true, dataTransfer: transfer }));
        } catch (error) { report(error); }
    }, true);
    document.addEventListener('submit', event => {
        if (!pending) return;
        event.preventDefault(); event.stopImmediatePropagation();
        report(new Error('Please wait for your photos to finish optimizing, then save again.'));
    }, true);
    function hints() {
        document.querySelectorAll('input[type="file"][accept*="image"]').forEach(input => {
            if (input.hidden || input.style.display === 'none' || input.dataset.imageUploadHint) return;
            input.dataset.imageUploadHint = 'true';
            const hint = document.createElement('small');
            hint.className = 'form-text';
            hint.textContent = '5 MB maximum per image. Larger photos are optimized automatically.';
            input.insertAdjacentElement('afterend', hint);
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', hints, { once: true });
    else hints();
    new MutationObserver(hints).observe(document.documentElement, { childList: true, subtree: true });
    window.GNCImageUpload = { optimize, optimizeFiles, maxBytes };
})();
