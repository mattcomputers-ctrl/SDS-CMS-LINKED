/**
 * Global Hazard Rules form (owner, 2026-12-22; migration 078).
 *
 *  - The classification picker fills a summary card from window.GHR.data
 *    (signal word, pictograms, H and P statements, the built-in "already
 *    has" codes, the milder codes it replaces, what else changes on the SDS
 *    and the labels) and the "unless" helpers (built-in chips, suggested
 *    extra codes, a plain-English sentence).
 *  - The condition builder: each set ("Only apply to", "Exemptions") is
 *    rows (OR) of conditions (AND): [field] [operator] [value]. It writes
 *    the set as JSON into its hidden field on every change and on submit;
 *    the server validates it again. Under each set a plain-English
 *    sentence (GlobalHazardRules::describeRows()); per row and per set the
 *    number of finished goods it matches, from
 *    /global-hazard-rules/match-count (the same matcher as publishing),
 *    400 ms after typing stops.
 *
 * Vanilla JS, no library. Markup: src/Views/global-hazard-rules/form.php
 * (templates #ghr-row-tpl and #ghr-cond-tpl).
 */
(function () {
    'use strict';

    var form = document.getElementById('ghr-form');
    var G = window.GHR;
    if (!form || !G) {
        return;
    }
    var DATA = G.data || {};
    var OPS = G.ops || {};
    var FIELD_WORDS = { code: 'code', description: 'description' };

    function esc(s) {
        return String(s === null || s === undefined ? '' : s)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;').replace(/'/g, '&#39;');
    }

    function codeList(text) {
        var out = [];
        String(text || '').split(/[\s,;]+/).forEach(function (c) {
            c = c.trim().toUpperCase();
            if (c !== '' && out.indexOf(c) === -1) {
                out.push(c);
            }
        });
        return out;
    }

    function plural(n, one, many) {
        return n + ' ' + (n === 1 ? one : many);
    }

    /* ------------------------------------------------------------
     *  Classification summary and the "unless" helpers
     * ---------------------------------------------------------- */

    var keySelect = document.getElementById('ghr-key');
    var summary = document.getElementById('ghr-summary');
    var builtIn = document.getElementById('ghr-builtin');
    var upgradeNote = document.getElementById('ghr-upgrade-note');
    var unlessInput = document.getElementById('ghr-unless');
    var unlessAdd = document.getElementById('ghr-unless-add');
    var unlessAddBtn = document.getElementById('ghr-unless-add-btn');
    var suggestBox = document.getElementById('ghr-suggest');
    var unlessNote = document.getElementById('ghr-unless-note');
    var unlessSentence = document.getElementById('ghr-unless-sentence');

    function tags(list, cls) {
        return list.map(function (x) {
            return '<span class="code-tag' + (cls ? ' ' + cls : '') + '" title="' + esc(x.text || '') + '">' + esc(x.code || x) + '</span>';
        }).join(' ');
    }

    function renderSummary() {
        var d = DATA[keySelect.value];
        if (!d) {
            summary.innerHTML = '<p class="text-muted" style="margin:0">Choose a classification to see what it adds and what changes on the SDS and the labels.</p>';
            builtIn.textContent = 'choose a classification first';
            upgradeNote.style.display = 'none';
            suggestBox.innerHTML = '';
            renderUnlessSentence();
            return;
        }
        var signal = d.signal_word
            ? '<span class="hazard-signal hazard-signal-' + (d.signal_word === 'Danger' ? 'danger' : 'warning') + '">' + esc(d.signal_word) + '</span>'
              + ' <small class="text-muted">(only ever raised: a product that already says Danger keeps it)</small>'
            : '<span class="text-muted">none</span>';
        var picts = d.pictograms.length
            ? d.pictograms.map(function (p) {
                return p.path ? '<img src="' + esc(p.path) + '" alt="' + esc(p.code) + '" title="' + esc(p.code) + '" style="width:42px;height:42px;vertical-align:middle;margin-right:4px;">' + esc(p.code)
                    : esc(p.code);
            }).join(' ')
            : '<span class="text-muted">None. Labels keep "No GHS pictograms required." when nothing else gives a pictogram.</span>';
        var pList = d.p.map(function (p) {
            return '<li><span class="code-tag code-tag-p">' + esc(p.code) + '</span> ' + esc(p.text) + '</li>';
        }).join('');
        var upg = d.upgrades.length
            ? '<p style="margin:0.35rem 0 0;"><strong>Replaces milder codes:</strong> a product with ' + esc(d.upgrades.join(' or '))
              + ' has it replaced by ' + esc(d.h.map(function (h) { return h.code; }).join(', '))
              + ' (its class line, statement and the P statements nothing else needs go; the signal word and pictograms follow).</p>'
            : '';
        summary.innerHTML =
            '<h3 style="margin-top:0">What this adds to each product it reaches</h3>'
            + '<p style="margin:0.2rem 0;"><strong>Class:</strong> ' + esc(d['class']) + ' (' + esc(d.category) + ')</p>'
            + '<p style="margin:0.2rem 0;"><strong>Hazard statement:</strong> ' + d.h.map(function (h) {
                return '<span class="code-tag">' + esc(h.code) + '</span> ' + esc(h.text);
            }).join('; ') + '</p>'
            + '<p style="margin:0.2rem 0;"><strong>Signal word:</strong> ' + signal + '</p>'
            + '<p style="margin:0.2rem 0;"><strong>Pictograms:</strong> ' + picts + '</p>'
            + '<div style="margin:0.2rem 0;"><strong>Precautionary statements</strong> (added when not already there):<ul style="margin:0.2rem 0 0 1.2rem; padding:0;">' + pList + '</ul></div>'
            + upg
            + '<p style="margin:0.35rem 0 0;"><strong>What else changes on the SDS and the labels:</strong> ' + esc(d.outputs) + '</p>'
            + '<p class="text-muted" style="margin:0.35rem 0 0;">' + esc(G.unclassifiedNote || '') + '</p>';

        builtIn.innerHTML = tags(d.built_in.map(function (c) { return { code: c, text: 'Built in' }; }), '');
        if (d.upgrades.length) {
            upgradeNote.style.display = '';
            upgradeNote.textContent = 'A product with a milder code of the same kind (' + d.upgrades.join(', ') + ') gets it replaced by '
                + d.h.map(function (h) { return h.code; }).join(', ') + '. To keep such products as they are, add that code below.';
        } else {
            upgradeNote.style.display = 'none';
        }
        suggestBox.innerHTML = d.suggest.length
            ? '<small class="text-muted">Suggested for this classification (click to add):</small> ' + d.suggest.map(function (s) {
                return '<button type="button" class="btn btn-sm btn-outline ghr-suggest" data-code="' + esc(s.code) + '" title="' + esc(s.why) + '">+ '
                    + esc(s.code) + ' ' + esc(s.text) + '</button>';
            }).join(' ') + '<br><small class="text-muted">' + d.suggest.map(function (s) { return esc(s.code) + ': ' + esc(s.why); }).join(' ') + '</small>'
            : '';

        var original = G.originalKey || '';
        if (original !== '' && keySelect.value !== original && codeList(unlessInput.value).length) {
            unlessNote.style.display = '';
            unlessNote.textContent = 'These codes were chosen for ' + original + '. Check they still apply.';
        } else {
            unlessNote.style.display = 'none';
        }
        renderUnlessSentence();
    }

    function renderUnlessSentence() {
        var d = DATA[keySelect.value];
        var own = codeList(unlessInput.value);
        if (!d) {
            unlessSentence.textContent = '';
            return;
        }
        var extra = own.filter(function (c) { return d.built_in.indexOf(c) === -1; });
        unlessSentence.textContent = 'The rule is skipped for a product that already has any of: ' + d.built_in.join(', ') + ' (built in)'
            + (extra.length ? ' and ' + extra.join(', ') + ' (yours)' : '') + '.';
    }

    function addUnless(code) {
        var m = /H\d{3}[A-Z]{0,3}/i.exec(String(code || ''));
        if (!m) {
            return false;
        }
        var c = m[0].toUpperCase();
        var list = codeList(unlessInput.value);
        if (list.indexOf(c) === -1) {
            list.push(c);
            unlessInput.value = list.join(', ');
        }
        renderSummary();
        return true;
    }

    keySelect.addEventListener('change', renderSummary);
    unlessInput.addEventListener('input', function () { renderUnlessSentence(); });
    unlessAddBtn.addEventListener('click', function () {
        if (addUnless(unlessAdd.value)) {
            unlessAdd.value = '';
        }
        unlessAdd.focus();
    });
    unlessAdd.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            if (addUnless(unlessAdd.value)) {
                unlessAdd.value = '';
            }
        }
    });
    suggestBox.addEventListener('click', function (e) {
        var b = e.target.closest('.ghr-suggest');
        if (b) {
            addUnless(b.getAttribute('data-code'));
        }
    });

    /* ------------------------------------------------------------
     *  Condition builder
     * ---------------------------------------------------------- */

    var rowTpl = document.getElementById('ghr-row-tpl');
    var condTpl = document.getElementById('ghr-cond-tpl');
    var sets = Array.prototype.slice.call(form.querySelectorAll('.ghr-set'));
    var timers = new WeakMap();

    function parseRows(json) {
        try {
            var v = JSON.parse(json || '[]');
            return Array.isArray(v) ? v : [];
        } catch (e) {
            return [];
        }
    }

    function addCond(rowEl, c) {
        var node = condTpl.content.cloneNode(true);
        var el = node.querySelector('.ghr-cond');
        if (c) {
            if (c.field) { el.querySelector('.ghr-field').value = c.field; }
            if (c.op) { el.querySelector('.ghr-op').value = c.op; }
            el.querySelector('.ghr-value').value = c.value || '';
        } else {
            // A new condition starts as "Product description contains" (the owner's example: descriptions containing Ink).
            el.querySelector('.ghr-field').value = 'description';
            el.querySelector('.ghr-op').value = 'contains';
        }
        rowEl.querySelector('.ghr-conds').appendChild(node);
        return el;
    }

    function addRow(setEl, conds) {
        var node = rowTpl.content.cloneNode(true);
        var rowEl = node.querySelector('.ghr-row');
        setEl.querySelector('.ghr-rows').appendChild(node);
        (conds && conds.length ? conds : [null]).forEach(function (c) { addCond(rowEl, c); });
        return rowEl;
    }

    function readRow(rowEl) {
        return Array.prototype.map.call(rowEl.querySelectorAll('.ghr-cond'), function (el) {
            return {
                field: el.querySelector('.ghr-field').value,
                op: el.querySelector('.ghr-op').value,
                value: el.querySelector('.ghr-value').value.trim()
            };
        });
    }

    function readSet(setEl) {
        return Array.prototype.map.call(setEl.querySelectorAll('.ghr-row'), readRow)
            .filter(function (row) { return row.length > 0; });
    }

    function describeCond(c) {
        return (FIELD_WORDS[c.field] || c.field) + ' ' + (OPS[c.op] || c.op) + ' "' + c.value + '"';
    }

    /** GlobalHazardRules::describeRows() in the browser (blank values left out). */
    function describe(rows, empty) {
        var filled = rows.map(function (row) {
            return row.filter(function (c) { return c.value !== ''; });
        }).filter(function (row) { return row.length > 0; });
        if (!filled.length) {
            return empty;
        }
        var parts = filled.map(function (row) { return row.map(describeCond).join(' and '); });
        return parts.length === 1 ? parts[0] : parts.map(function (p) { return '(' + p + ')'; }).join(' or ');
    }

    function rowState(row) {
        var blank = row.filter(function (c) { return c.value === ''; }).length;
        if (blank === row.length) {
            return 'blank';
        }
        return blank > 0 ? 'partial' : 'ok';
    }

    function fetchCount(param, json, done) {
        fetch(G.matchUrl + '?' + param + '=' + encodeURIComponent(json), { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(done)
            .catch(function () { done({ count: null, error: 'Could not count the matching products.' }); });
    }

    function later(el, fn) {
        clearTimeout(timers.get(el));
        timers.set(el, setTimeout(fn, 400));
    }

    function refreshSet(setEl, withCounts) {
        var rows = readSet(setEl);
        var hidden = document.getElementById(setEl.getAttribute('data-field'));
        hidden.value = JSON.stringify(rows);
        var kind = setEl.getAttribute('data-kind');
        setEl.querySelector('.ghr-sentence').innerHTML = '<strong>' + (kind === 'only' ? 'Applies to: ' : 'Exempt: ') + '</strong>'
            + esc(describe(rows, setEl.getAttribute('data-empty')));

        var rowEls = setEl.querySelectorAll('.ghr-row');
        Array.prototype.forEach.call(rowEls, function (rowEl, i) {
            // "and" before every condition but the first; "or" before every row but the first.
            Array.prototype.forEach.call(rowEl.querySelectorAll('.ghr-and'), function (el, j) {
                el.style.visibility = j === 0 ? 'hidden' : 'visible';
            });
            var prev = rowEl.previousElementSibling;
            if (i > 0 && !(prev && prev.classList.contains('ghr-or'))) {
                var or = document.createElement('div');
                or.className = 'ghr-or text-muted';
                or.style.cssText = 'font-weight:600; margin:0.15rem 0 0.15rem 0.5rem;';
                or.textContent = 'or';
                rowEl.parentNode.insertBefore(or, rowEl);
            }
        });
        Array.prototype.forEach.call(setEl.querySelectorAll('.ghr-or'), function (or) {
            var next = or.nextElementSibling;
            var prev = or.previousElementSibling;
            if (!next || !next.classList.contains('ghr-row') || !prev) {
                or.parentNode.removeChild(or);
            }
        });

        if (!withCounts) {
            return;
        }
        Array.prototype.forEach.call(rowEls, function (rowEl) {
            var row = readRow(rowEl);
            var out = rowEl.querySelector('.ghr-row-count');
            var st = rowState(row);
            if (st === 'blank') {
                out.textContent = 'Type a value.';
                return;
            }
            if (st === 'partial') {
                out.textContent = 'Enter a value or remove the empty condition (an empty condition would not be saved).';
                return;
            }
            out.textContent = 'Counting…';
            later(rowEl, function () {
                fetchCount('row', JSON.stringify(row), function (r) {
                    if (r.count === null || r.count === undefined) {
                        out.textContent = r.error || '';
                        return;
                    }
                    out.textContent = 'This row matches ' + plural(r.count, 'finished good', 'finished goods')
                        + (r.examples && r.examples.length ? ' (e.g. ' + r.examples.slice(0, 3).join('; ') + (r.count > 3 ? '; …' : '') + ')' : '') + '.';
                });
            });
        });
        var setOut = setEl.querySelector('.ghr-set-count');
        var filled = rows.filter(function (row) { return rowState(row) === 'ok'; });
        if (!filled.length) {
            setOut.textContent = kind === 'only' ? 'Every finished good is in scope.' : '';
            return;
        }
        later(setEl, function () {
            fetchCount('rows', JSON.stringify(filled), function (r) {
                if (r.count === null || r.count === undefined) {
                    setOut.textContent = r.error || '';
                    return;
                }
                setOut.textContent = (kind === 'only' ? 'In scope: ' : 'Exempt (wherever they are): ')
                    + r.count + ' of ' + plural(r.total || 0, 'finished good', 'finished goods') + ' (active, with a current formula).';
            });
        });
    }

    sets.forEach(function (setEl) {
        var hidden = document.getElementById(setEl.getAttribute('data-field'));
        parseRows(hidden.value).forEach(function (row) {
            if (Array.isArray(row)) {
                addRow(setEl, row);
            }
        });
        setEl.addEventListener('click', function (e) {
            var t = e.target;
            if (t.closest('.ghr-add-row')) {
                var rowEl = addRow(setEl, null);
                rowEl.querySelector('.ghr-value').focus();
            } else if (t.closest('.ghr-add-cond')) {
                var c = addCond(t.closest('.ghr-row'), null);
                c.querySelector('.ghr-value').focus();
            } else if (t.closest('.ghr-remove-cond')) {
                var rowOf = t.closest('.ghr-row');
                t.closest('.ghr-cond').remove();
                if (!rowOf.querySelector('.ghr-cond')) {
                    rowOf.remove();
                }
            } else if (t.closest('.ghr-remove-row')) {
                t.closest('.ghr-row').remove();
            } else {
                return;
            }
            refreshSet(setEl, true);
        });
        setEl.addEventListener('input', function () { refreshSet(setEl, true); });
        setEl.addEventListener('change', function () { refreshSet(setEl, true); });
        refreshSet(setEl, true);
    });

    form.addEventListener('submit', function () {
        sets.forEach(function (setEl) { refreshSet(setEl, false); });
    });

    renderSummary();
})();
