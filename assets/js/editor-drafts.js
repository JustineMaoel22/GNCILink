/* Private Content Editor checkpoints. Publishing stays with the existing handlers. */
(function () {
    'use strict';
    var blocked = ['__proto__', 'constructor', 'prototype'];
    var resources = new Map();
    function trackUrl(url, file) { if (typeof WeakRef !== 'undefined') resources.set(url, new WeakRef(file)); }
    function plain(value, binary) {
        if (value == null || typeof value !== 'object') return typeof value === 'function' ? undefined : value;
        if (value.nodeType || value === window || value instanceof WeakMap || value instanceof Map) return undefined;
        if (value instanceof Blob) return binary(value);
        if (Array.isArray(value)) return value.map(function (item) { return plain(item, binary); });
        var out = {};
        Object.keys(value).forEach(function (key) { if (blocked.indexOf(key) < 0) { var item = plain(value[key], binary); if (item !== undefined) out[key] = item; } });
        return out;
    }
    async function encode(snapshot) {
        var files = [], identities = new Map(), urls = {};
        function binary(blob) {
            if (!identities.has(blob)) { identities.set(blob, files.length); files.push(blob); }
            return { $draftFile: identities.get(blob) };
        }
        var packed = plain(snapshot, binary);
        var matches = JSON.stringify(packed).match(/blob:https?:\/\/[^"'()\s\\]+/g) || [];
        for (var url of new Set(matches)) {
            var blob = resources.has(url) && resources.get(url).deref();
            if (!blob) blob = await (await fetch(url)).blob();
            urls[url] = binary(blob).$draftFile;
        }
        packed.files = await Promise.all(files.map(function (blob) {
            return new Promise(function (resolve, reject) {
                var reader = new FileReader();
                reader.onerror = function () { reject(Error('Could not read draft media. Choose the file again.')); };
                reader.onload = function () { resolve({ name: blob.name || 'draft-media', type: blob.type, modified: blob.lastModified || 0, data: reader.result.split(',')[1] }); };
                reader.readAsDataURL(blob);
            });
        }));
        packed.urls = urls;
        return JSON.stringify(packed);
    }
    function decode(snapshot) {
        var files = (snapshot.files || []).map(function (file) {
            var bytes = atob(file.data), array = new Uint8Array(bytes.length);
            for (var i = 0; i < bytes.length; i++) array[i] = bytes.charCodeAt(i);
            return new File([array], file.name, {type:file.type, lastModified:file.modified});
        });
        var urls = {};
        Object.keys(snapshot.urls || {}).forEach(function (old) { if (files[snapshot.urls[old]]) { urls[old] = URL.createObjectURL(files[snapshot.urls[old]]); trackUrl(urls[old], files[snapshot.urls[old]]); } });
        function visit(value) {
            if (typeof value === 'string') return value.replace(/blob:https?:\/\/[^"'()\s\\]+/g, function (url) { return urls[url] || ''; });
            if (!value || typeof value !== 'object') return value;
            if (Object.keys(value).length === 1 && Number.isInteger(value.$draftFile)) return files[value.$draftFile] || null;
            if (Array.isArray(value)) return value.map(visit);
            var result = {};
            Object.keys(value).forEach(function (key) { if (blocked.indexOf(key) < 0) result[key] = visit(value[key]); });
            return result;
        }
        return {state:visit(snapshot.state), preview:visit(snapshot.preview)};
    }
    function selector(el) {
        var parts = [], doc = el.ownerDocument;
        while (el && el !== doc.body) {
            if (el.id && doc.querySelectorAll('#' + CSS.escape(el.id)).length === 1) { parts.unshift('#' + CSS.escape(el.id)); break; }
            var identity = Array.from(el.attributes).find(function (attr) {
                return /^data-ve-(section|key|slide|achievement-id|org-card|sport|team|facility|program-card|department-card|admission-category|person|office|id|item)$/.test(attr.name) && attr.value;
            });
            var part = el.tagName.toLowerCase();
            if (identity) part += '[' + identity.name + '="' + CSS.escape(identity.value) + '"]';
            else part += ':nth-of-type(' + (Array.from(el.parentNode.children).filter(function (node) { return node.tagName === el.tagName; }).indexOf(el) + 1) + ')';
            // Administration name/position spans share a person ID and parent.
            // Keep both fields distinct when the preview is restored.
            if (/^person-(name|role)$/.test(el.getAttribute('data-ve-field') || '')) part += '[data-ve-field="' + el.getAttribute('data-ve-field') + '"]';
            parts.unshift(part);
            if (doc.querySelectorAll(parts.join(' > ')).length === 1) break;
            el = el.parentElement;
        }
        return parts.join(' > ');
    }
    function preview(doc, clean) {
        var result = {fields:[], media:[], icons:[], orders:[], links:[]};
        doc.querySelectorAll('[data-ve-field], [data-ve-section], [data-ve-pick="prog-name"], [data-office-name], [data-office-address], [data-ve-org-assign-category]').forEach(function (el) {
            result.fields.push({selector:selector(el), rich:el.hasAttribute('data-ve-rich') || el.hasAttribute('data-ve-overview') || (el.hasAttribute('data-ve-section') && !el.hasAttribute('data-ve-plain-section') && !el.hasAttribute('data-ve-admission-label')), text:el.textContent, html:clean(el.innerHTML)});
        });
        doc.querySelectorAll('img, [data-ve-bg], [data-ve-img], [data-ve-sports-background-area], [style*="--home-section-background"], [style*="background-image"]').forEach(function (el) {
            if (el.closest('header, footer, #mainNavbar')) return;
            result.media.push({selector:selector(el), src:el.tagName === 'IMG' ? el.getAttribute('src') : null, background:el.style.backgroundImage, home:el.style.getPropertyValue('--home-section-background'), opacity:el.style.opacity, hidden:el.hidden});
        });
        doc.querySelectorAll('[data-ve-icon], [data-ve-org-icon]').forEach(function (el) {
            var child = el.firstElementChild;
            if (child && /^(I|SPAN|IMG)$/.test(child.tagName)) result.icons.push({selector:selector(el), tag:child.tagName.toLowerCase(), className:child.className, text:child.textContent, src:child.tagName==='IMG'?child.getAttribute('src'):null});
        });
        doc.querySelectorAll('[data-ve-slide], [data-ve-department-card], [data-ve-program-card], [data-ve-grid], [data-ve-person], [data-ve-office], [data-ve-sport], [data-ve-team], [data-ve-facility], [data-ve-org-card], [data-ve-section], [data-admission-category-tabs] > *, [data-admission-category-panels] > *').forEach(function (el) {
            var parent = el.parentElement;
            // The section intro and grid have a fixed layout; only their cards reorder.
            if (parent.matches('.admin-section-inner')) return;
            var path = selector(parent);
            if (!result.orders.some(function (order) { return order.selector === path; })) result.orders.push({selector:path, children:Array.from(parent.children).map(selector)});
        });
        doc.querySelectorAll('[data-ve-payment-link], [data-ve-linkkey], [data-ve-btn]').forEach(function(el){result.links.push({selector:selector(el),href:el.getAttribute('href'),value:el.getAttribute('data-ve-link')});});
        return result;
    }
    function safeMedia(value) { return typeof value === 'string' && /^(https?:\/\/|blob:https?:\/\/|\/(?!\/)|(?:assets|uploads)\/)/i.test(value) && !/[\x00-\x20]/.test(value) ? value : ''; }
    function restorePreview(doc, data, clean) {
        function find(path) { try { return doc.querySelector(path); } catch (_) { return null; } }
        (data.orders || []).forEach(function (order) {
            var parent=find(order.selector); if (!parent) return;
            // Older shared Administration drafts can reference a different tab's grid,
            // leaving only the intro matched and incorrectly appending it below the cards.
            if (parent.matches('.admin-section-inner')) return;
            order.children.map(find).filter(function (node) { return node && node.parentNode === parent; }).forEach(function (node) { parent.appendChild(node); });
        });
        (data.fields || []).forEach(function (field) {
            var el=find(field.selector); if (!el || !el.matches('[data-ve-field],[data-ve-section],[data-ve-pick="prog-name"],[data-office-name],[data-office-address],[data-ve-org-assign-category]') || el.getAttribute('contenteditable')==='false') return;
            if (field.rich) el.innerHTML=clean(field.html); else el.textContent=field.text;
        });
        function background(value) {
            if (!value) return '';
            var match=/^url\(["']?(.*?)["']?\)$/.exec(value);
            return match && safeMedia(match[1]) ? 'url(' + JSON.stringify(match[1]) + ')' : '';
        }
        (data.media || []).forEach(function (media) {
            var el=find(media.selector); if (!el) return;
            if (el.tagName==='IMG' && safeMedia(media.src)) el.src=safeMedia(media.src);
            el.style.backgroundImage=background(media.background);
            if (media.home) el.style.setProperty('--home-section-background',background(media.home));
            el.style.opacity=media.opacity==='0.25'||media.opacity==='.25'?'0.25':'';
            el.hidden=!!media.hidden;
        });
        (data.icons || []).forEach(function (entry) {
            var el=find(entry.selector); if (!el || !el.matches('[data-ve-icon],[data-ve-org-icon]') || !/^(i|span|img)$/.test(entry.tag)) return;
            var icon=doc.createElement(entry.tag);icon.className=String(entry.className || '');icon.textContent=entry.text || '';
            if(entry.tag==='img' && safeMedia(entry.src))icon.src=safeMedia(entry.src);
            el.replaceChildren(icon);
        });
        (data.links || []).forEach(function(entry){var el=find(entry.selector);if(!el||!el.matches('[data-ve-payment-link],[data-ve-linkkey],[data-ve-btn]'))return;['href','value'].forEach(function(key){var value=entry[key];if(typeof value==='string'&&/^(https?:\/\/|mailto:|tel:|\/(?!\/)|#)/i.test(value)&&!/[\x00-\x20]/.test(value))el.setAttribute(key==='href'?'href':'data-ve-link',value);});});
    }
    function create(options) {
        var revision=0, checkpoint='', route='', available=true, loading=false, fileIds=new WeakMap(), serial=0, submitting=null, held=false, offer=null;
        var reopen=document.createElement('button');reopen.type='button';reopen.className='btn btn-outline-secondary ve-btn';reopen.textContent='Review saved draft';reopen.hidden=true;
        var saveButton=document.getElementById('veSaveDraft');if(saveButton)saveButton.parentNode.insertBefore(reopen,saveButton);
        function identity(blob){if(!fileIds.has(blob))fileIds.set(blob,++serial);return {$file:fileIds.get(blob)};}
        function state(){return options.adapter().draftState ? options.adapter().draftState() : {};}
        function fingerprint(){return JSON.stringify(plain({state:state(), positions:options.positions(),textPlacements:options.textPlacements?options.textPlacements():{},backgrounds:options.backgrounds?options.backgrounds():{}},identity));}
        function saved(){return !!checkpoint && checkpoint===fingerprint();}
        function fields(action){return {action:action,page:options.page,route:route,revision:revision};}
        async function request(action, extra){var result=await options.send(Object.assign(fields(action),extra));if(!result.ok)throw Error(result.error);return result;}
        function restore(draft){
            var snapshot=decode(draft.snapshot);
            options.adapter().draftState(snapshot.state);options.setPositions(snapshot.state.imagePositions||{});
            restorePreview(options.document(),snapshot.preview,options.clean);
            if(options.adapter().draftRebind)options.adapter().draftRebind();
            if(options.setTextPlacements)options.setTextPlacements(snapshot.state.textPlacements||{});
            if(options.setBackgrounds)options.setBackgrounds(snapshot.state.responsiveBackgrounds||{});
            held=false;reopen.hidden=true;checkpoint=fingerprint();options.refresh();
            options.notify(draft.outdated?'Older draft resumed for review. Its original version is retained; publishing is blocked until the changes are reconciled with current content.':'Draft resumed. These changes are not live.');
        }
        function humanizeKey(key) {
            return String(key || '')
                .replace(/^(data-ve-|ve-)/i, '')
                .replace(/([a-z0-9])([A-Z])/g, '$1 $2')
                .replace(/[_-]+/g, ' ')
                .replace(/\s+/g, ' ')
                .trim()
                .replace(/\b\w/g, function (c) { return c.toUpperCase(); }) || 'Content field';
        }
        function cleanExcerpt(text, limit) {
            var s = String(text == null ? '' : text).replace(/\s+/g, ' ').trim();
            if (!s) return '';
            var max = limit || 240;
            return s.length > max ? s.slice(0, max - 1).trimEnd() + '…' : s;
        }
        function mediaLabel(value) {
            if (!value || typeof value !== 'string') return '';
            var m = /^url\(["']?(.*?)["']?\)$/.exec(value.trim());
            var raw = m ? m[1] : value.trim();
            if (!raw) return '';
            if (/^blob:/i.test(raw)) return 'Uploaded image';
            if (/^data:/i.test(raw)) return 'Embedded image';
            var cleanPath = raw.split('?')[0].split('#')[0];
            var base = cleanPath.split('/').pop();
            return base || raw;
        }
        function labelForElement(el, selectorPath) {
            if (el) {
                var explicit = el.getAttribute('data-ve-label') || el.getAttribute('aria-label');
                if (explicit && explicit.trim()) return explicit.trim();
                var fieldAttr = el.getAttribute('data-ve-field') || el.getAttribute('data-ve-section') || el.getAttribute('data-ve-key');
                var label = fieldAttr ? humanizeKey(fieldAttr) : '';
                if (!label) {
                    if (el.getAttribute('data-ve-pick') === 'prog-name') label = 'Program Name';
                    else if (el.hasAttribute('data-office-name')) label = 'Office Name';
                    else if (el.hasAttribute('data-office-address')) label = 'Office Address';
                    else if (el.hasAttribute('data-ve-org-assign-category')) label = 'Organization Category';
                    else if (el.tagName === 'IMG') label = el.getAttribute('alt') || 'Image';
                    else if (/^H[1-6]$/.test(el.tagName)) label = 'Heading';
                    else label = 'Text Block';
                }
                var card = el.closest('[data-ve-person],[data-ve-office],[data-ve-program-card],[data-ve-department-card],[data-ve-org-card],[data-ve-slide],[data-ve-sport],[data-ve-team],[data-ve-facility]');
                if (card && card !== el) {
                    var heading = card.querySelector('h1,h2,h3,h4,[data-ve-field="person-name"],[data-office-name],[data-ve-pick="prog-name"]');
                    var cardName = heading && heading !== el ? cleanExcerpt(heading.textContent, 42) : '';
                    if (cardName && cardName.toLowerCase() !== label.toLowerCase()) return cardName + ' · ' + label;
                }
                return label;
            }
            var attrMatch = /data-ve-(?:field|section|key|slide|person|office|program-card|department-card|org-card|sport|team|facility|item)="([^"]+)"/.exec(selectorPath || '');
            if (attrMatch) return humanizeKey(attrMatch[1].replace(/\\(.)/g, '$1'));
            var idMatch = /#([A-Za-z0-9_-]+)/.exec(selectorPath || '');
            if (idMatch) return humanizeKey(idMatch[1]);
            return 'Page Section';
        }
        function isMeaningfulValue(val) {
            if (val == null || val === '' || val === false) return false;
            if (Array.isArray(val)) return val.some(isMeaningfulValue);
            if (typeof val === 'object') {
                var keys = Object.keys(val);
                if (!keys.length) return false;
                if (val.program_id === 0 && !val.program_name && !val.description && !val.hasImage && !val.added && !val.removed) return false;
                return keys.some(function (k) { return isMeaningfulValue(val[k]); });
            }
            return true;
        }
        function formatSimpleValue(val) {
            if (val == null || val === '') return '(empty)';
            if (typeof val === 'boolean') return val ? 'Yes' : 'No';
            if (typeof val === 'number' || typeof val === 'string') return cleanExcerpt(val, 200);
            if (Array.isArray(val)) {
                if (!val.length) return '(none)';
                if (val.every(function (v) { return typeof v !== 'object' || v === null; })) return cleanExcerpt(val.join(', '), 200);
                return val.length + (val.length === 1 ? ' item' : ' items');
            }
            if (val.$draftFile !== undefined) return 'Uploaded file';
            if (val.name && val.type) return String(val.name);
            var named = val.title || val.program_name || val.name || val.label || val.heading || val.dept_name || val.text;
            if (named) return cleanExcerpt(named, 160);
            var parts = [];
            Object.keys(val).forEach(function (k) {
                var v = val[k];
                if (v == null || v === '' || v === false || /^base[A-Z]/.test(k) || k === 'program_id') return;
                if (typeof v !== 'object') parts.push(humanizeKey(k) + ': ' + cleanExcerpt(v, 80));
            });
            return parts.length ? cleanExcerpt(parts.join(' · '), 200) : 'Updated settings';
        }
        function collectDraftChanges(draft) {
            var changes = [];
            var seenTextValues = new Set();
            var doc = options.document();
            var snap = (draft && draft.snapshot) || {};
            var savedPreview = snap.preview || {};
            var curPreview = doc ? preview(doc, options.clean) : {fields:[], media:[], icons:[], orders:[], links:[]};
            var savedFiles = Array.isArray(snap.files) ? snap.files : [];
            var savedUrls = snap.urls || {};

            function resolveSavedMediaName(rawUrl) {
                if (!rawUrl || typeof rawUrl !== 'string') return '';
                var m = /^url\(["']?(.*?)["']?\)$/.exec(rawUrl.trim());
                var url = m ? m[1] : rawUrl.trim();
                if (savedUrls[url] !== undefined && savedFiles[savedUrls[url]]) {
                    return savedFiles[savedUrls[url]].name || 'Uploaded image';
                }
                return mediaLabel(url);
            }

            // 1. Text & rich-content field differences
            (savedPreview.fields || []).forEach(function (field) {
                var el = null;
                if (doc) { try { el = doc.querySelector(field.selector); } catch (_) {} }
                var curText = el ? (el.textContent || '') : '';
                var draftText = field.text || '';
                var textDiff = !el || curText !== draftText;
                var richDiff = !!(el && field.rich && options.clean(el.innerHTML) !== field.html);
                if (!textDiff && !richDiff) return;
                var label = labelForElement(el, field.selector);
                seenTextValues.add(draftText.trim());
                if (!el) {
                    changes.push({ category: 'Text', action: 'Added', label: label, current: 'Not on current page', draft: cleanExcerpt(draftText) || '(empty)' });
                } else if (!textDiff && richDiff) {
                    changes.push({ category: 'Text', action: 'Edited', label: label, detail: 'Text formatting or inline links were updated.' });
                } else {
                    changes.push({
                        category: 'Text',
                        action: !curText.trim() && draftText.trim() ? 'Added' : (curText.trim() && !draftText.trim() ? 'Removed' : 'Edited'),
                        label: label,
                        current: cleanExcerpt(curText) || '(empty)',
                        draft: cleanExcerpt(draftText) || '(empty)'
                    });
                }
            });

            // 2. Media & background differences
            var curMediaMap = new Map();
            (curPreview.media || []).forEach(function (m) { curMediaMap.set(m.selector, m); });
            var mediaChangesFound = 0;
            (savedPreview.media || []).forEach(function (m) {
                var cur = curMediaMap.get(m.selector);
                var el = null;
                if (doc) { try { el = doc.querySelector(m.selector); } catch (_) {} }
                var srcChanged = cur ? (cur.src || '') !== (m.src || '') : !!m.src;
                var bgChanged = cur ? (cur.background || '') !== (m.background || '') : !!m.background;
                var homeChanged = cur ? (cur.home || '') !== (m.home || '') : !!m.home;
                var removedChanged = cur ? (!!cur.hidden !== !!m.hidden || (cur.opacity || '') !== (m.opacity || '')) : (!!m.hidden || !!m.opacity);
                if (!srcChanged && !bgChanged && !homeChanged && !removedChanged) return;
                mediaChangesFound++;
                var label = labelForElement(el, m.selector);
                if (removedChanged && (m.hidden || m.opacity === '0.25' || m.opacity === '.25')) {
                    changes.push({ category: 'Media', action: 'Removed', label: label, detail: 'Image or background marked for removal.' });
                } else if (srcChanged) {
                    changes.push({ category: 'Media', action: 'Edited', label: label, current: mediaLabel(cur && cur.src) || 'None', draft: resolveSavedMediaName(m.src) || 'Updated image' });
                } else {
                    var curBg = mediaLabel((cur && (cur.background || cur.home)) || '');
                    var draftBg = resolveSavedMediaName(m.background || m.home || '');
                    changes.push({ category: 'Media', action: 'Edited', label: label + ' Background', current: curBg || 'None', draft: draftBg || 'Updated background' });
                }
            });

            // 3. Icon differences
            var curIconMap = new Map();
            (curPreview.icons || []).forEach(function (ic) { curIconMap.set(ic.selector, ic); });
            (savedPreview.icons || []).forEach(function (ic) {
                var cur = curIconMap.get(ic.selector);
                if (cur && cur.tag === ic.tag && cur.className === ic.className && (cur.text || '') === (ic.text || '') && (cur.src || '') === (ic.src || '')) return;
                var el = null;
                if (doc) { try { el = doc.querySelector(ic.selector); } catch (_) {} }
                changes.push({ category: 'Media', action: 'Edited', label: labelForElement(el, ic.selector) + ' Icon', detail: 'Icon style or symbol was changed.' });
            });

            // 4. Link differences
            var curLinkMap = new Map();
            (curPreview.links || []).forEach(function (lk) { curLinkMap.set(lk.selector, lk); });
            (savedPreview.links || []).forEach(function (lk) {
                var cur = curLinkMap.get(lk.selector);
                var curHref = cur ? (cur.value || cur.href || '') : '';
                var draftHref = lk.value || lk.href || '';
                if (curHref === draftHref) return;
                var el = null;
                if (doc) { try { el = doc.querySelector(lk.selector); } catch (_) {} }
                changes.push({ category: 'Link', action: 'Edited', label: labelForElement(el, lk.selector), current: curHref || '(none)', draft: draftHref || '(none)' });
            });

            // 5. Reordered items
            var curOrderMap = new Map();
            (curPreview.orders || []).forEach(function (o) { curOrderMap.set(o.selector, o.children || []); });
            (savedPreview.orders || []).forEach(function (o) {
                var curList = curOrderMap.get(o.selector);
                var draftList = o.children || [];
                if (!curList || JSON.stringify(curList) === JSON.stringify(draftList)) return;
                var el = null;
                if (doc) { try { el = doc.querySelector(o.selector); } catch (_) {} }
                var addedCount = draftList.filter(function (item) { return curList.indexOf(item) < 0; }).length;
                var removedCount = curList.filter(function (item) { return draftList.indexOf(item) < 0; }).length;
                var summary = addedCount || removedCount
                    ? (addedCount ? addedCount + ' added' : '') + (addedCount && removedCount ? ', ' : '') + (removedCount ? removedCount + ' removed' : '')
                    : 'Item order changed';
                changes.push({ category: 'Layout', action: addedCount && !removedCount ? 'Added' : (removedCount && !addedCount ? 'Removed' : 'Edited'), label: labelForElement(el, o.selector), detail: summary + '.' });
            });

            // 6. Framing, text placement, and structured state differences
            var savedState = snap.state || {};
            var curState = plain(state(), function (file) { return { name: file.name, type: file.type, size: file.size }; }) || {};
            var curPos = options.positions ? options.positions() : {};
            if (JSON.stringify(savedState.imagePositions || {}) !== JSON.stringify(curPos || {})) {
                changes.push({ category: 'Layout', action: 'Edited', label: 'Image Framing', detail: 'One or more image crop or focal positions were adjusted.' });
            }
            var curTextPlace = options.textPlacements ? options.textPlacements() : {};
            if (JSON.stringify(savedState.textPlacements || {}) !== JSON.stringify(curTextPlace || {})) {
                changes.push({ category: 'Layout', action: 'Edited', label: 'Text Placement', detail: 'One or more text box positions or sizes were adjusted.' });
            }
            var curBg = options.backgrounds ? options.backgrounds() : {};
            if (JSON.stringify(savedState.responsiveBackgrounds || {}) !== JSON.stringify(curBg || {})) {
                changes.push({ category: 'Media', action: 'Edited', label: 'Responsive Backgrounds', detail: 'Desktop, tablet, or mobile background framing was adjusted.' });
            }

            // Friendly names and skipped internal bookkeeping keys
            var skipKeys = {
                imagePositions: 1, textPlacements: 1, responsiveBackgrounds: 1,
                nextProgramDraft: 1, serial: 1, revision: 1, baseline: 1, cur: 1,
                enrollmentRevision: 1, enrollmentTabsRevision: 1, enrollmentBase: 1,
                enrollmentTabsBase: 1, admissionBaseOrders: 1, presOrig: 1, HC: 1, orderDirty: 1
            };
            var friendlyStateNames = {
                textChanges: 'Text Edits', texts: 'Text Edits',
                departmentPrograms: 'Programs', slides: 'Homepage Slides',
                pres: "President's Message", presFile: "President's Photo", presRemove: "President's Photo",
                hc: 'Homepage Content', hcFiles: 'Homepage Media', hcReset: 'Homepage Media Reset',
                bChange: 'Department Details', bLogos: 'Department Logo', bFiles: 'Department Media',
                dChange: 'Department Settings', officeChange: 'Office Information',
                secs: 'Page Sections', photos: 'Section Photos',
                entries: 'Directory Entries', categories: 'Categories',
                changes: 'Saved Changes', entryFiles: 'Uploaded Media',
                content: 'Page Content', files: 'Uploaded Media', alumniVoices: 'Alumni Voices'
            };

            Object.keys(savedState).forEach(function (key) {
                if (skipKeys[key]) return;
                var sVal = savedState[key];
                var cVal = curState[key];
                if (JSON.stringify(sVal) === JSON.stringify(cVal)) return;
                if (!isMeaningfulValue(sVal) && !isMeaningfulValue(cVal)) return;

                if (key === 'departmentPrograms' && sVal && typeof sVal === 'object') {
                    var cObj = (cVal && typeof cVal === 'object') ? cVal : {};
                    Object.keys(sVal).forEach(function (pid) {
                        var sp = sVal[pid], cp = cObj[pid];
                        if (!isMeaningfulValue(sp) && !isMeaningfulValue(cp)) return;
                        if (JSON.stringify(sp) === JSON.stringify(cp)) return;
                        var pName = (sp && (sp.program_name || sp.baseName)) || (cp && (cp.program_name || cp.baseName)) || 'Program';
                        var act = sp && sp.removed ? 'Removed' : (sp && sp.added ? 'Added' : 'Edited');
                        changes.push({ category: 'Program', action: act, label: cleanExcerpt(pName, 60), detail: act === 'Added' ? 'New program added in draft.' : (act === 'Removed' ? 'Program marked for removal.' : 'Program title, description, or image updated.') });
                    });
                    return;
                }
                if ((key === 'textChanges' || key === 'texts') && sVal && typeof sVal === 'object') {
                    var ct = (cVal && typeof cVal === 'object') ? cVal : {};
                    Object.keys(sVal).forEach(function (tk) {
                        if (JSON.stringify(sVal[tk]) === JSON.stringify(ct[tk])) return;
                        var textStr = typeof sVal[tk] === 'string' ? sVal[tk].trim() : '';
                        if (textStr && seenTextValues.has(textStr)) return;
                        changes.push({ category: 'Text', action: 'Edited', label: humanizeKey(tk), current: formatSimpleValue(ct[tk]), draft: formatSimpleValue(sVal[tk]) });
                    });
                    return;
                }
                var label = friendlyStateNames[key] || humanizeKey(key);
                if (typeof sVal !== 'object' && typeof cVal !== 'object') {
                    changes.push({ category: 'Settings', action: cVal == null ? 'Added' : 'Edited', label: label, current: formatSimpleValue(cVal), draft: formatSimpleValue(sVal) });
                } else {
                    changes.push({ category: 'Settings', action: 'Edited', label: label, detail: formatSimpleValue(sVal) });
                }
            });

            // 7. Any uploaded binary files not yet surfaced
            if (!mediaChangesFound && savedFiles.length) {
                savedFiles.forEach(function (f) {
                    changes.push({ category: 'Media', action: 'Added', label: f.name || 'Uploaded file', detail: 'Pending media upload included in this draft.' });
                });
            }
            return changes;
        }
        function renderChangesInto(container, summaryBar, draft) {
            var changes = collectDraftChanges(draft);
            container.replaceChildren();
            summaryBar.replaceChildren();

            var counts = {};
            changes.forEach(function (item) { counts[item.category] = (counts[item.category] || 0) + 1; });

            if (!changes.length) {
                var emptyBadge = document.createElement('span');
                emptyBadge.className = 've-draft-pill ve-draft-pill-neutral';
                emptyBadge.textContent = 'No content differences detected';
                summaryBar.appendChild(emptyBadge);

                var empty = document.createElement('div');
                empty.className = 've-draft-empty';
                var emptyTitle = document.createElement('strong');
                emptyTitle.textContent = 'No visible changes between your saved draft and the current page';
                var emptyDesc = document.createElement('p');
                emptyDesc.textContent = draft.outdated
                    ? 'The published page was updated after this draft was saved, but your draft does not contain different visible text or media.'
                    : 'Your saved draft matches the current published preview.';
                empty.append(emptyTitle, emptyDesc);
                container.appendChild(empty);
                return;
            }

            var totalBadge = document.createElement('span');
            totalBadge.className = 've-draft-pill ve-draft-pill-total';
            totalBadge.textContent = changes.length + (changes.length === 1 ? ' change found' : ' changes found');
            summaryBar.appendChild(totalBadge);

            Object.keys(counts).forEach(function (cat) {
                var badge = document.createElement('span');
                badge.className = 've-draft-pill';
                badge.textContent = counts[cat] + ' ' + cat.toLowerCase();
                summaryBar.appendChild(badge);
            });

            changes.forEach(function (item) {
                var card = document.createElement('div');
                card.className = 've-draft-change-card';

                var head = document.createElement('div');
                head.className = 've-draft-change-head';

                var left = document.createElement('div');
                left.className = 've-draft-change-title-wrap';
                var catTag = document.createElement('span');
                catTag.className = 've-draft-cat';
                catTag.textContent = item.category;
                var labelEl = document.createElement('span');
                labelEl.className = 've-draft-change-label';
                labelEl.textContent = item.label;
                left.append(catTag, labelEl);

                var actTag = document.createElement('span');
                actTag.className = 've-draft-action ve-draft-action-' + item.action.toLowerCase();
                actTag.textContent = item.action;

                head.append(left, actTag);
                card.appendChild(head);

                if (item.detail) {
                    var detail = document.createElement('p');
                    detail.className = 've-draft-change-detail';
                    detail.textContent = item.detail;
                    card.appendChild(detail);
                } else {
                    var compare = document.createElement('div');
                    compare.className = 've-draft-compare';

                    var colCur = document.createElement('div');
                    colCur.className = 've-draft-col ve-draft-col-current';
                    var curKicker = document.createElement('span');
                    curKicker.className = 've-draft-col-label';
                    curKicker.textContent = 'Current published';
                    var curVal = document.createElement('div');
                    curVal.className = 've-draft-col-value';
                    curVal.textContent = item.current;
                    colCur.append(curKicker, curVal);

                    var colDraft = document.createElement('div');
                    colDraft.className = 've-draft-col ve-draft-col-saved';
                    var draftKicker = document.createElement('span');
                    draftKicker.className = 've-draft-col-label';
                    draftKicker.textContent = 'Your saved draft';
                    var draftVal = document.createElement('div');
                    draftVal.className = 've-draft-col-value';
                    draftVal.textContent = item.draft;
                    colDraft.append(draftKicker, draftVal);

                    compare.append(colCur, colDraft);
                    card.appendChild(compare);
                }
                container.appendChild(card);
            });
        }
        function offerDraft(draft){
            reopen.hidden=false;reopen.onclick=function(){offerDraft(draft);};
            if(offer)offer.remove();
            var box=document.createElement('dialog');
            box.className='ve-draft-dialog'+(draft.outdated?' is-outdated':'');

            var header=document.createElement('div');
            header.className='ve-draft-header';
            var headCopy=document.createElement('div');
            headCopy.className='ve-draft-header-copy';
            var eyebrow=document.createElement('span');
            eyebrow.className='ve-draft-eyebrow';
            eyebrow.textContent=draft.outdated?'Older version detected':'Private saved draft';
            var title=document.createElement('h3');
            title.textContent=draft.outdated?'Saved draft uses an older page version':'Resume your saved draft?';
            var note=document.createElement('p');
            note.textContent=draft.outdated
                ?'The preview shows the latest published page while your private draft stays safe. Review the changes below before resuming; an older draft cannot overwrite newer published content.'
                :'You have a saved private draft for this page. Review your saved changes below and choose whether to resume or keep viewing the live version.';
            headCopy.append(eyebrow,title,note);

            var closeBtn=document.createElement('button');
            closeBtn.type='button';
            closeBtn.className='ve-draft-close';
            closeBtn.setAttribute('aria-label','Close dialog');
            closeBtn.innerHTML='&times;';
            closeBtn.onclick=function(){box.close();};
            header.append(headCopy,closeBtn);

            var body=document.createElement('div');
            body.className='ve-draft-body';
            var summaryBar=document.createElement('div');
            summaryBar.className='ve-draft-summary';
            var diff=document.createElement('div');
            diff.className='ve-draft-changes';
            renderChangesInto(diff,summaryBar,draft);
            var reviewed=true;
            body.append(summaryBar,diff);

            var footer=document.createElement('div');
            footer.className='ve-draft-footer';
            var leftGroup=document.createElement('div');
            leftGroup.className='ve-draft-footer-group';
            var rightGroup=document.createElement('div');
            rightGroup.className='ve-draft-footer-group ve-draft-footer-primary';

            function action(label,fn,variant,targetGroup){
                var button=document.createElement('button');
                button.type='button';
                button.className='ve-draft-btn ve-draft-btn-'+(variant||'secondary');
                button.textContent=label;
                button.onclick=async function(){try{await fn();}catch(error){options.notify(error.message,'error');}};
                (targetGroup||rightGroup).appendChild(button);
                return button;
            }
            action('Discard saved draft',async function(){if(!await window.AdminDialogs.confirm('Permanently discard your saved draft?'))return;await request('delete');revision=0;checkpoint='';held=false;reopen.hidden=true;box.close();options.refresh();},'danger',leftGroup);
            action('Review differences',function(){
                renderChangesInto(diff,summaryBar,draft);
                reviewed=true;
                diff.hidden=false;
                body.scrollTo({top:0,behavior:'smooth'});
            },'ghost',leftGroup);
            action('Keep draft and view current',function(){box.close();},'secondary',rightGroup);
            action('Resume saved draft',async function(){
                if(options.pending()>0&&!await window.AdminDialogs.confirm('Replace your current local preview changes with the saved draft?'))return;
                var presence=options.presence&&options.presence();
                if(presence){await presence.acquire(false);await presence.resumeDraft({page:options.page,route:route,revision:revision});}
                restore(draft);box.close();
            },draft.outdated?'secondary':'primary',rightGroup);
            if(draft.outdated)action('Use reviewed draft with current version',async function(){
                if(!reviewed||diff.hidden){options.notify('Review differences first, including saved settings and media.','error');return;}
                if(!await window.AdminDialogs.confirm('Confirm you have compared the saved changes with the current published page. Resuming will use all saved draft changes; it does not merge them automatically. The draft remains private until publication or approval.'))return;
                var presence=options.presence&&options.presence();if(!presence)throw Error('Conflict protection is unavailable.');
                await presence.acquire(false);
                revision=await presence.reconcileDraft({page:options.page,route:route,revision:revision,confirmed:'1',current_revision:draft.current_version.revision,current_external:draft.current_version.external});
                draft.outdated=false;restore(draft);box.close();
            },'primary',rightGroup);

            footer.append(leftGroup,rightGroup);
            box.append(header,body,footer);
            document.body.appendChild(box);offer=box;box.showModal();
        }
        return {
            supported:function(){return !!options.adapter().draftState;},
            available:function(){return available && !loading;},
            saved:saved,
            unsaved:function(){return checkpoint ? !saved() : options.pending()>0;},
            hasDraft:function(){return revision>0;},
            load:async function(url){
                if(!options.adapter().draftState)return;
                var target=new URL(url || '/',location.origin);['ce_preview','_','_ve','add_org'].forEach(function(key){target.searchParams.delete(key);});target.hash='';target.searchParams.sort();
                if(options.page==='alumni')target.searchParams.delete('event_page');
                var previousRoute=target.pathname+target.search;
                // Administration tabs edit one collection; keep additions together when switching sections.
                if(options.page==='administration') ['section','navigation'].forEach(function(key){target.searchParams.delete(key);});
                // The directory is one ordered collection; page/filter changes share its draft.
                if(options.page==='student-organizations'&&!(options.reviewing&&options.reviewing())&&/\/student-org(?:\.php)?$/.test(target.pathname))['p','category','archived'].forEach(function(key){target.searchParams.delete(key);});
                route=target.pathname+target.search;revision=0;checkpoint='';held=false;reopen.hidden=true;loading=true;if(offer){offer.remove();offer=null;}
                var documentAtStart=options.document();
                try{
                    var result=await request('load');
                    // Offer legacy checkpoints in place; viewing never copies or deletes a draft.
                    if(!result.draft&&['student-organizations','administration'].indexOf(options.page)>=0&&previousRoute!==route){
                        var previous=await request('load',{route:previousRoute});
                        if(previous.draft){result=previous;route=previousRoute;}
                    }
                    if(options.document()!==documentAtStart)return;
                    if(result.draft){
                        revision=result.draft.revision;
                        if(options.reviewing&&options.reviewing())restore(result.draft);
                        else {held=true;offerDraft(result.draft);}
                    }
                    available=true;
                }catch(error){available=false;options.notify(error.message,'error');}
                finally{loading=false;options.refresh();}
            },
            save:async function(recovery){
                if(held)throw Error('Your saved draft is preserved. Resume it or explicitly discard it before saving a replacement.');
                var snapshot={version:1,state:Object.assign({},state(),{imagePositions:options.positions(),textPlacements:options.textPlacements?options.textPlacements():{},responsiveBackgrounds:options.backgrounds?options.backgrounds():{}}),preview:preview(options.document(),options.clean)};
                var before=fingerprint();
                var payload=await encode(snapshot);
                if(payload.length>96*1024*1024)throw Error('This draft is too large. Save fewer media changes at a time.');
                var result=await request(recovery?'save_recovery':'save',{snapshot:payload});revision=result.revision;checkpoint=before;
                options.notify(recovery?'Recovery draft saved. It keeps your previous content version and cannot overwrite newer live content.':'Draft saved. Visitors still see the published page.');options.refresh();
            },
            clear:async function(){if(revision)await request('delete');revision=0;checkpoint='';held=false;reopen.hidden=true;options.refresh();},
            submit:function(){
                if(submitting)return submitting;
                var self=this;
                submitting=(async function(){if(!revision||!saved())await self.save();return request('submit_review');})().finally(function(){submitting=null;});
                return submitting;
            },
            fingerprint:fingerprint
        };
    }
    window.GNCEditorDrafts={create:create,encode:encode,decode:decode,trackUrl:trackUrl,media:function(url){return resources.has(url)?resources.get(url).deref():null;}};
})();
