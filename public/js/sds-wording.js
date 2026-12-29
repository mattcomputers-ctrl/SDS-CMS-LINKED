/**
 * Admin > SDS Wording (owner, 2026-12-28; migration 080).
 *
 *  - The list (src/Views/sds-wording/index.php): search all texts in every
 *    language while typing, or pick a section; the address keeps the search
 *    (?q= / ?s=).
 *  - One text (edit.php): what changed, checks while typing and the preview on
 *    a product (both from /admin/sds-wording/preview), the "only English
 *    changed" reminder, finding the published SDSs with the old wording (a part
 *    per request) and sending them for republishing.
 *
 * Vanilla JS, no library.
 */
(function () {
    'use strict';

    function $(id) { return document.getElementById(id); }

    function el(tag, className, text) {
        var node = document.createElement(tag);
        if (className) { node.className = className; }
        if (text !== undefined && text !== null) { node.textContent = text; }
        return node;
    }

    function json(id) {
        var node = $(id);
        return node ? JSON.parse(node.textContent) : null;
    }

    function plural(n, one, many) { return n.toLocaleString('en-US') + ' ' + (n === 1 ? one : many); }

    var LIST = 'sdsw-list';   // the list page's last address, for "All texts"

    /* ---------------------------------------------------------------
     *  The list
     * -------------------------------------------------------------*/

    function listPage(data) {
        var box = $('sdsw-q');
        var results = $('sdsw-results');
        var links = Array.prototype.slice.call(document.querySelectorAll('#sdsw-nav a'));
        var codes = Object.keys(data.languages);
        var MAX = 60;

        // Letters only for comparing: no accents, one kind of quote, dash and space.
        // One character in, one out, so a position in the folded text is one in the text.
        function fold(text) {
            var out = '';
            for (var i = 0; i < text.length; i++) {
                var c = text.charAt(i);
                var plain = c.normalize('NFD').charAt(0).toLowerCase().charAt(0);
                if (/[\s\u00a0]/.test(c)) { plain = ' '; }
                if (/[\u2010-\u2015\u2212]/.test(c)) { plain = '-'; }
                if (/[\u2018\u2019\u02bc]/.test(c)) { plain = "'"; }
                if (/[\u201c\u201d\u00ab\u00bb]/.test(c)) { plain = '"'; }
                out += plain;
            }
            return out;
        }

        data.texts.forEach(function (t) {
            t.f = {};
            codes.forEach(function (c) { if (t.t[c]) { t.f[c] = fold(t.t[c]); } });
            t.fn = fold(t.n);
        });

        function words(query) {
            var seen = {};
            return query.split(/[^\p{L}\p{N}]+/u).filter(function (w) {
                if (w.length < 2 || seen[w]) { return false; }
                return (seen[w] = true);
            });
        }

        /** Best language and score of a text for a query; null = no match. */
        function score(t, query, parts) {
            var best = null;
            codes.forEach(function (c, i) {
                var f = t.f[c];
                if (!f) { return; }
                var s = 0;
                if (f.indexOf(query) !== -1) {
                    s = 1000 - Math.min(400, f.length - query.length);
                } else if (query.indexOf(f) !== -1 && f.length > 12) {
                    s = 500 + Math.min(400, f.length);          // a longer paste that has this whole sentence in it
                } else if (parts.length > 1) {
                    var hit = parts.filter(function (w) { return f.indexOf(w) !== -1; }).length;
                    if (hit === parts.length) { s = 300 - Math.min(200, f.length / 5); }
                    else if (parts.length >= 5 && hit / parts.length >= 0.7) { s = 100 * hit / parts.length; }
                }
                if (s > 0) {
                    s -= i / 10;
                    if (best === null || s > best.s) { best = { s: s, c: c }; }
                }
            });
            if (best === null && t.fn.indexOf(query) !== -1) { best = { s: 200, c: codes[0] }; }
            return best;
        }

        /** The text with the searched words marked. */
        function marked(text, folded, query, parts) {
            var at = [];
            function add(word) {
                for (var i = folded.indexOf(word); i !== -1; i = folded.indexOf(word, i + word.length)) { at.push([i, i + word.length]); }
            }
            if (query) {
                if (folded.indexOf(query) !== -1) { add(query); } else { parts.forEach(add); }
            }
            at.sort(function (a, b) { return a[0] - b[0]; });
            var out = document.createDocumentFragment();
            var pos = 0;
            at.forEach(function (r) {
                if (r[1] <= pos) { return; }
                var from = Math.max(pos, r[0]);
                out.appendChild(document.createTextNode(text.slice(pos, from)));
                out.appendChild(el('mark', '', text.slice(from, r[1])));
                pos = r[1];
            });
            out.appendChild(document.createTextNode(text.slice(pos)));
            return out;
        }

        function where(t) {
            if (t.g === 'ghs') { return 'Section 2'; }
            if (/^\d+$/.test(t.g)) { return (t.p.length > 1 ? 'Sections ' + t.p.slice().sort(function (a, b) { return a - b; }).join(', ') : 'Section ' + t.g); }
            return data.groups[t.g] || '';
        }

        function card(t, language, query, parts) {
            var canChange = data.canChange && !t.l;
            var node = el(canChange ? 'a' : 'div', 'sdsw-card' + (t.l ? ' is-locked' : ''));
            if (canChange) { node.href = '/admin/sds-wording/edit?key=' + encodeURIComponent(t.k); }
            var head = el('div', 'sdsw-card-head');
            head.appendChild(el('strong', '', t.n));
            head.appendChild(el('span', 'text-muted', where(t)));
            if (t.c) {
                head.appendChild(el('span', 'badge badge-info', 'Changed: ' + t.c.map(function (c) { return data.languages[c] || c; }).join(', ')));
            }
            if (t.l) { head.appendChild(el('span', 'badge badge-muted', '\uD83D\uDD12 Locked')); }
            if (canChange) { head.appendChild(el('span', 'sdsw-go', 'Change \u203A')); }
            node.appendChild(head);
            var first = codes.filter(function (c) { return t.t[c]; })[0];
            [first].concat(language && language !== first ? [language] : []).forEach(function (c) {
                var line = el('div', 'sdsw-card-text');
                line.lang = c;
                if (c !== codes[0]) { line.appendChild(el('span', 'sdsw-lang', data.languages[c])); }
                line.appendChild(marked(t.t[c], t.f[c], query, parts));
                node.appendChild(line);
            });
            node.appendChild(el('div', 'sdsw-card-when text-muted', t.l ? t.l : t.w));
            return node;
        }

        function show(list, heading, query, parts, empty) {
            results.textContent = '';
            if (heading) { results.appendChild(el('h2', 'sdsw-heading', heading)); }
            if (!list.length) {
                results.appendChild(el('p', 'text-muted', empty));
                return;
            }
            var shown = list.slice(0, MAX);
            shown.forEach(function (m) { results.appendChild(card(m.t, m.c, query, parts)); });
            if (list.length > MAX) {
                var more = el('button', 'btn', 'Show all ' + list.length);
                more.type = 'button';
                more.addEventListener('click', function () {
                    more.remove();
                    list.slice(MAX).forEach(function (m) { results.appendChild(card(m.t, m.c, query, parts)); });
                });
                results.appendChild(more);
            }
        }

        function start() {
            results.textContent = '';
            var changed = data.texts.filter(function (t) { return t.c; });
            var help = el('div', 'card sdsw-start');
            help.appendChild(el('h2', 'card-title', 'How it works'));
            var steps = el('ol');
            ['Find the text: search for a few words of it, or pick a section on the left.',
             'Type the new wording in each language. The page shows how it looks on a real product.',
             'Save. New SDSs print it from then on. A button republishes the SDSs that still have the old wording.'
            ].forEach(function (s) { steps.appendChild(el('li', '', s)); });
            help.appendChild(steps);
            help.appendChild(el('p', 'text-muted', 'System updates never overwrite your wording, and Reset to original brings the old text back. ' +
                'Official wording (H and P statements, signal words, sentences the law fixes) is locked.'));
            results.appendChild(help);
            if (changed.length) {
                results.appendChild(el('h2', 'sdsw-heading', 'Changed texts'));
                changed.forEach(function (t) { results.appendChild(card(t, null, '', [])); });
            }
        }

        function render(push) {
            var raw = box.value.replace(/\s+/g, ' ').trim();
            // A pasted piece can end in the middle of the punctuation.
            var query = fold(raw.replace(/^[^\p{L}\p{N}:]+|[^\p{L}\p{N}]+$/gu, '') || raw).replace(/ +/g, ' ');
            var section = section_;
            var url = '/admin/sds-wording';
            if (raw) {
                url += '?q=' + encodeURIComponent(raw);
                var parts = words(query);
                var found = [];
                data.texts.forEach(function (t) {
                    var m = score(t, query, parts);
                    if (m) { found.push({ t: t, c: m.c, s: m.s - (t.g === 'ghs' ? 1 : 0) }); }
                });
                found.sort(function (a, b) { return b.s - a.s; });
                show(found, found.length ? plural(found.length, 'text', 'texts') + ' found' : 'Nothing found', query, parts,
                    'Try fewer words, or pick a section on the left. Text typed on a product, a raw material or in Admin > Settings is changed there, not here.');
                section = null;
            } else if (section) {
                url += '?s=' + encodeURIComponent(section);
                var list = data.texts.filter(function (t) {
                    return section === 'changed' ? t.c : (t.g === section || t.p.indexOf(section) !== -1);
                }).map(function (t) { return { t: t, c: null }; });
                show(list, section === 'changed' ? 'Changed texts' : data.groups[section], '', [], 'No text has been changed yet.');
            } else {
                start();
            }
            links.forEach(function (a) { a.classList.toggle('active', a.dataset.s === section); });
            history[push ? 'pushState' : 'replaceState'](null, '', url);
            try { sessionStorage.setItem(LIST, url); } catch (e) { /* private window */ }
        }

        var section_ = null;
        function fromAddress() {
            var p = new URLSearchParams(location.search);
            box.value = p.get('q') || '';
            section_ = p.get('s');
            if (section_ !== 'changed' && !data.groups[section_]) { section_ = null; }
        }

        var timer = null;
        box.addEventListener('input', function () {
            clearTimeout(timer);
            timer = setTimeout(function () { render(false); }, 120);
        });
        links.forEach(function (a) {
            a.addEventListener('click', function (e) {
                if (e.ctrlKey || e.metaKey || e.shiftKey) { return; }
                e.preventDefault();
                box.value = '';
                section_ = a.dataset.s;
                render(true);
                if (results.getBoundingClientRect().top < 0) { results.scrollIntoView(); }
            });
        });
        window.addEventListener('popstate', function () { fromAddress(); render(false); });
        fromAddress();
        render(false);
    }

    /* ---------------------------------------------------------------
     *  One text
     * -------------------------------------------------------------*/

    function editPage(form, settings) {
        var boxes = Array.prototype.slice.call(form.querySelectorAll('.sdsw-box')).map(function (node) {
            return {
                node: node,
                lang: node.dataset.lang,
                name: node.dataset.name,
                original: node.dataset.original,
                current: node.dataset.current,
                area: node.querySelector('textarea'),
                state: node.querySelector('.sdsw-state'),
                reset: node.querySelector('.sdsw-reset'),
                msg: node.querySelector('.sdsw-msg'),
                first: node.querySelector('.sdsw-original')
            };
        });
        var save = $('sdsw-save');
        var undo = $('sdsw-undo');
        var status = $('sdsw-status');
        var bar = $('sdsw-savebar');
        var product = $('sdsw-product');
        var places = $('sdsw-places');
        var pdfs = $('sdsw-pdfs');
        var submitting = false;
        var bad = {};              // language => the text the server refused
        var nofind = false;        // no product to show it on was found: not looked for again while typing

        function changed() { return boxes.filter(function (b) { return b.area.value !== b.current; }); }

        function isBad(b) { return bad[b.lang] === b.area.value && b.area.value !== b.current; }

        function names(list) {
            var n = list.map(function (b) { return b.name; });
            return n.length > 1 ? n.slice(0, -1).join(', ') + ' and ' + n[n.length - 1] : (n[0] || '');
        }

        function paint() {
            var diff = changed();
            boxes.forEach(function (b) {
                var isOriginal = b.area.value === b.original;
                var edited = b.area.value !== b.current;
                b.state.textContent = edited ? 'Not saved' : (isOriginal ? '' : 'Changed');
                b.state.className = 'badge sdsw-state ' + (edited ? 'badge-warning' : 'badge-info');
                b.state.hidden = !edited && isOriginal;
                b.reset.hidden = isOriginal;
                b.first.hidden = isOriginal;
                b.node.classList.toggle('is-bad', isBad(b));
            });
            save.disabled = undo.disabled = diff.length === 0;
            bar.classList.toggle('is-dirty', diff.length > 0);
            var left = boxes.filter(function (b) { return diff.indexOf(b) === -1; });
            if (!diff.length) {
                status.textContent = 'No changes';
            } else if (diff.some(isBad)) {
                status.textContent = 'Fix what is in red, then save.';
            } else if (left.length) {
                status.textContent = names(diff) + ' changed. ' + names(left) + (left.length > 1 ? ' still say' : ' still says') + ' what ' + (left.length > 1 ? 'they' : 'it') + ' said before.';
            } else {
                status.textContent = 'All languages changed';
            }
        }

        function lines(b, text, errors, notes) {
            b.msg.textContent = '';
            (errors || []).forEach(function (t) { b.msg.appendChild(el('div', 'sdsw-error', t)); });
            (notes || []).forEach(function (t) { b.msg.appendChild(el('div', 'sdsw-note', t)); });
            bad[b.lang] = errors && errors.length ? text : null;
        }

        function body(extra) {
            var data = new FormData(form);
            Object.keys(extra || {}).forEach(function (k) { data.set(k, extra[k]); });
            return data;
        }

        function post(url, data) {
            return fetch(url, { method: 'POST', body: data, credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                .then(function (r) {
                    if (r.redirected || !/json/.test(r.headers.get('content-type') || '')) {
                        throw new Error('No answer from the server. Reload the page; you may have to sign in again.');
                    }
                    return r.json();
                });
        }

        // Only what was typed is sent (also by new FormData()): a language that
        // was not touched must not put an older text back over somebody else's.
        form.addEventListener('formdata', function (e) {
            boxes.forEach(function (b) { if (b.area.value === b.current) { e.formData.delete('text[' + b.lang + ']'); } });
        });

        /* --- checks and preview, a moment after the typing stops --- */

        function printed(p, isChanged) {
            var node = el('div', 'sdsw-place');
            node.appendChild(el('div', 'sdsw-place-name', p.place));
            var now = el('div', 'sdsw-place-text');
            // The whole field is this text and nothing changed: marking it says nothing.
            if (p.mark && (isChanged || Array.from(p.after).length > p.mark[1])) {
                // Characters, not UTF-16 units: the server counts characters.
                var chars = Array.from(p.after);
                now.appendChild(document.createTextNode(chars.slice(0, p.mark[0]).join('')));
                now.appendChild(el('mark', '', chars.slice(p.mark[0], p.mark[0] + p.mark[1]).join('')));
                now.appendChild(document.createTextNode(chars.slice(p.mark[0] + p.mark[1]).join('')));
            } else {
                now.textContent = p.after;
            }
            node.appendChild(now);
            if (isChanged && p.before !== p.after) {
                var was = el('details', 'sdsw-before');
                was.appendChild(el('summary', '', 'Before'));
                was.appendChild(el('div', '', p.before));
                node.appendChild(was);
            }
            return node;
        }

        function showPlaces(r) {
            if (r.nofind && !r.message) { return; }   // still no product: what the page says stays
            places.textContent = '';
            if (r.message) {
                places.appendChild(el('p', 'text-muted', r.message));
                return;
            }
            var any = false;
            var grid = el('div', 'sdsw-boxes');
            boxes.forEach(function (b) {
                var list = (r.places || {})[b.lang] || [];
                var column = el('div', 'sdsw-box');
                column.lang = b.lang;
                column.appendChild(el('div', 'sdsw-box-head')).appendChild(el('strong', '', b.name));
                list.slice(0, 4).forEach(function (p) { column.appendChild(printed(p, b.area.value !== b.current)); });
                if (list.length > 4) {
                    column.appendChild(el('p', 'text-muted', 'Also in: ' + list.slice(4).map(function (p) { return p.place; }).join('; ') + '.'));
                }
                if (list.length) { any = true; grid.appendChild(column); }
            });
            if (any) {
                places.appendChild(grid);
            } else {
                places.appendChild(el('p', 'text-muted', 'This text does not print on the SDS of this product. Pick another product, or clear the box to have one found.'));
            }
        }

        var timer = null;
        var turn = 0;
        function refresh(withPlaces) {
            var mine = ++turn;
            var want = places && withPlaces;
            var sent = boxes.map(function (b) { return b.area.value; });
            var extra = want ? { show: '1', product: product.value } : {};
            if (nofind) { extra.nofind = '1'; }
            if (want) { places.classList.add('is-loading'); }
            post('/admin/sds-wording/preview', body(extra)).then(function (r) {
                if (mine !== turn) { return; }
                nofind = !!r.nofind;
                boxes.forEach(function (b, i) {
                    var typed = sent[i] !== b.current;
                    lines(b, sent[i], typed && (r.errors || {})[b.lang], typed && (r.notes || {})[b.lang]);
                });
                paint();
                if (!want) { return; }
                places.classList.remove('is-loading');
                if (r.product && product.value !== r.product) {
                    choose(r.product);
                }
                pdfs.hidden = !product.value;
                showPlaces(r);
            }).catch(function (e) {
                if (mine !== turn || !places) { return; }
                places.classList.remove('is-loading');
                showPlaces({ message: e.message });
            });
        }

        /** Set the product box without asking for the preview again. */
        var choosing = false;
        function choose(value) {
            choosing = true;
            product.value = value;
            product.dispatchEvent(new Event('change', { bubbles: true }));
            choosing = false;
        }

        form.addEventListener('input', function () {
            paint();
            clearTimeout(timer);
            timer = setTimeout(function () { refresh(true); }, 600);
        });
        if (product) {
            product.addEventListener('change', function () { if (!choosing) { nofind = false; refresh(true); } });
        }

        boxes.forEach(function (b) {
            b.reset.addEventListener('click', function () {
                b.area.value = b.original;
                form.dispatchEvent(new Event('input'));
                b.area.focus();
            });
            b.node.querySelectorAll('.sdsw-chip').forEach(function (chip) {
                chip.addEventListener('click', function () {
                    b.area.focus();
                    var text = b.area.value;
                    var from = b.area.selectionStart;
                    var to = b.area.selectionEnd;
                    // A word right next to it would become part of the spot.
                    var put = (/[^\s(\["'\/-]$/.test(text.slice(0, from)) ? ' ' : '') + chip.dataset.hole + (/^[^\s.,;:)\]"'\/%-]/.test(text.slice(to)) ? ' ' : '');
                    b.area.setRangeText(put, from, to, 'end');
                    form.dispatchEvent(new Event('input'));
                });
            });
        });

        undo.addEventListener('click', function () {
            boxes.forEach(function (b) { b.area.value = b.current; });
            form.dispatchEvent(new Event('input'));
        });

        form.addEventListener('submit', function (e) {
            if (submitting) { e.preventDefault(); return; }   // a second click
            var diff = changed();
            var wrong = boxes.filter(isBad);
            if (wrong.length) {
                e.preventDefault();
                wrong[0].area.focus();
                return;
            }
            var left = boxes.filter(function (b) { return diff.indexOf(b) === -1; });
            if (diff.length && left.length && !confirm('Only ' + names(diff) + (diff.length > 1 ? ' change.' : ' changes.') + '\n\n' + names(left) +
                    (left.length > 1 ? ' keep' : ' keeps') + ' the old wording. Nothing is translated for you.\n\nSave anyway?')) {
                e.preventDefault();
                return;
            }
            submitting = true;
            clearTimeout(timer);
            setTimeout(function () { submitting = false; }, 8000);   // still here: it can be tried again
        });
        window.addEventListener('beforeunload', function (e) {
            if (!submitting && changed().length) { e.preventDefault(); e.returnValue = ''; }
        });
        window.addEventListener('pageshow', function (e) { if (e.persisted) { submitting = false; paint(); } });

        if (pdfs) {
            pdfs.addEventListener('click', function (e) {
                var button = e.target.closest('[data-pdf]');
                if (!button) { return; }
                // A form of its own: the page's form must keep its address.
                var f = el('form');
                f.method = 'POST';
                f.action = '/admin/sds-wording/pdf';
                f.target = '_blank';
                f.hidden = true;
                body({ language: button.dataset.pdf, product: product.value }).forEach(function (value, name) {
                    var i = el('textarea');     // keeps line breaks
                    i.name = name;
                    i.value = value;
                    f.appendChild(i);
                });
                document.body.appendChild(f);
                f.submit();
                f.remove();
            });
        }

        if ($('sdsw-published')) { publishedCard(post, body, settings, function () { return changed().length > 0; }); }
        paint();
        refresh(true);
    }

    /* ---------------------------------------------------------------
     *  Published SDSs with the old wording
     * -------------------------------------------------------------*/

    function publishedCard(post, body, settings, unsaved) {
        var box = $('sdsw-published');
        var find = $('sdsw-find');
        var progress = $('sdsw-progress');
        var out = $('sdsw-found');

        function message(text, kind) {
            out.appendChild(el('div', 'alert alert-' + kind, text));
        }

        /** The search and the republish go by the saved wording, not by what is in the boxes. */
        function saveFirst() {
            if (!unsaved()) { return false; }
            out.textContent = '';
            message('Your changes above are not saved yet. Save them first, then look for the SDSs with the old wording.', 'warning');
            return true;
        }

        function codes(list, count) {
            var shown = list.slice(0, 40);
            return shown.join(', ') + (count > shown.length ? ' and ' + (count - shown.length).toLocaleString('en-US') + ' more' : '');
        }

        function finished(all) {
            progress.hidden = true;
            find.hidden = false;
            find.textContent = 'Search again';
            out.textContent = '';
            if (!all.found.length) {
                message(all.own.length || all.frozen.length ? 'No product has to be republished for this text.' : 'No published SDS has an older version of this text.', 'success');
            } else {
                var note = el('div', 'alert alert-info');
                note.appendChild(el('strong', '', plural(all.found.length, 'product has', 'products have') + ' a published SDS with the old wording.'));
                note.appendChild(el('div', '', codes(all.codes, all.found.length)));
                out.appendChild(note);
                out.appendChild(el('p', 'text-muted', 'Republishing gives each one a new version in every language, with its alias and private label SDSs. ' +
                    'Customers who get an SDS again when it changes will get the new version with their next shipment.'));
                if (all.found.length > 500) {
                    message('This many can take several hours. Products with other changes go first, but changes made while it runs, and SDS emails to customers, can wait until it is done.', 'warning');
                }
                var listed = all.listed === all.found.length;
                if (listed) {
                    message((all.found.length === 1 ? 'It is already on the list to be republished. If it stays' : 'They are already on the list to be republished. If they stay') +
                        ' there, Bulk SDS Publish says why. Republish again also retries one that failed.', 'muted');
                }
                var go = el('button', listed ? 'btn' : 'btn btn-primary', listed ? 'Republish again' : 'Republish ' + (all.found.length === 1 ? 'this product' : 'these ' + all.found.length.toLocaleString('en-US') + ' products'));
                go.type = 'button';
                go.addEventListener('click', function () { republish(all, go); });
                out.appendChild(go);
            }
            if (all.own.length) {
                message(plural(all.own.length, 'product has', 'products have') + ' the old wording in the text typed for ' + (all.own.length === 1 ? 'it' : 'them') +
                    ', so republishing would print it again: ' + codes(all.own, all.own.length) + '. Change it on the product (SDS > Edit Text, or its product family).', 'muted');
            }
            if (all.frozen.length) {
                message(plural(all.frozen.length, 'private label SDS has', 'private label SDSs have') + ' the old wording too, but automatic republishing is off for ' + (all.frozen.length === 1 ? 'it' : 'them') +
                    ': ' + codes(all.frozen, all.frozen.length) + '. To change ' + (all.frozen.length === 1 ? 'it' : 'them') + ', open the item under Private Label SDS and press Republish.', 'muted');
            }
            if (all.unread) {
                message(plural(all.unread, 'old SDS sheet has', 'old SDS sheets have') + ' no stored text and could not be checked.', 'muted');
            }
        }

        function republish(all, button) {
            if (saveFirst()) { find.hidden = false; return; }
            button.disabled = true;
            button.textContent = 'Working\u2026';
            post('/admin/sds-wording/republish', body({ found: JSON.stringify(all.found) })).then(function (r) {
                if (r.message) { throw new Error(r.message); }
                out.textContent = '';
                find.hidden = true;
                var done = el('div', 'alert alert-success');
                done.appendChild(el('strong', '', plural(r.queued, 'product is', 'products are') + ' set to be republished.'));
                done.appendChild(document.createTextNode(settings.autoPublish
                    ? ' It happens at the next bulk publish, after the next CMS sync. To start now, use '
                    : ' Bulk publish does not start by itself now (Admin > Settings), so start it yourself on '));
                var link = el('a', '', 'Bulk SDS Publish');
                link.href = '/bulk-publish';
                done.appendChild(link);
                done.appendChild(document.createTextNode('.'));
                out.appendChild(done);
                if (r.queued < all.found.length) {
                    message(plural(all.found.length - r.queued, 'product was', 'products were') + ' published again in the meantime and left out.', 'muted');
                }
            }).catch(function (e) {
                button.disabled = false;
                button.textContent = 'Try again';
                message(e.message, 'danger');
            });
        }

        function search() {
            if (saveFirst()) { return; }
            var all = { found: [], codes: [], own: [], frozen: [], listed: 0, unread: 0, checked: 0, total: 0 };
            var seen = {};   // a product can come twice: itself, and by a private label SDS
            find.hidden = true;
            out.textContent = '';
            progress.hidden = false;
            function step(cursor) {
                post('/admin/sds-wording/search', body(cursor || {})).then(function (r) {
                    if (r.message) { throw new Error(r.message); }
                    r.found.forEach(function (f, i) {
                        if (seen[f[0] + f[1]]) { return; }
                        seen[f[0] + f[1]] = true;
                        all.found.push(f);
                        all.codes.push(r.codes[i]);
                        all.listed += r.listed[i] ? 1 : 0;
                    });
                    all.own = all.own.concat(r.own);
                    all.frozen = all.frozen.concat(r.frozen);
                    all.unread += r.unread;
                    all.checked += r.checked;
                    all.total = r.total === null ? all.total : r.total;
                    var share = all.total ? Math.min(100, Math.round(100 * all.checked / all.total)) : 100;
                    $('sdsw-progress-bar').style.width = share + '%';
                    $('sdsw-progress-pct').textContent = share + '%';
                    $('sdsw-progress-text').textContent = 'Searching ' + plural(all.total, 'product', 'products') + '\u2026 ' + all.found.length.toLocaleString('en-US') + ' found';
                    if (r.cursor) { step(r.cursor); } else { finished(all); }
                }).catch(function (e) {
                    progress.hidden = true;
                    find.hidden = false;
                    find.textContent = 'Search again';
                    message(e.message, 'danger');
                });
            }
            step(null);
        }

        find.addEventListener('click', search);
        if (box.dataset.auto === '1') { search(); }
    }

    /* ------------------------------------------------------------- */

    var list = json('sdsw-data');
    if (list) { listPage(list); }

    var back = $('sdsw-back');
    if (back) {
        try { back.href = sessionStorage.getItem(LIST) || back.href; } catch (e) { /* private window */ }
    }
    var form = $('sdsw-form');
    if (form) { editPage(form, json('sdsw-edit') || {}); }
}());
