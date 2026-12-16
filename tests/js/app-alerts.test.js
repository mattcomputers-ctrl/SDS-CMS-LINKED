#!/usr/bin/env node
/**
 * public/js/app.js alerts (owner, 2026-12-16): "Also, these errors only
 * show for a very short period. I had to copy/paste them quickly to catch
 * them. Errors should be shown until they are dismissed."
 *
 * Runs app.js in a minimal fake DOM with a fake clock.
 *
 * 1. tests/js/alerts-page.html (flash messages + in-page alerts):
 *   - a success flash message fades out after 5 s and is removed;
 *   - error / warning / info flash messages and every in-page alert are
 *     still there long after (10 minutes);
 *   - error and warning alerts without a close button get one (x), with
 *     the alert-dismissible padding class; info / success / muted
 *     in-page alerts get none; a box hidden at load (a page script shows
 *     and refills it) gets none either;
 *   - the close button removes its alert (also a button added later);
 *     a click anywhere else in the alert does not, and the error text
 *     stays whole (selectable, copyable).
 * 2. Bulk SDS Publish (src/Views/admin/bulk-publish.php, its real markup
 *    and inline script): an error, closed with its x, then a second error
 *    is shown (verifier, 2026-12-16: the x used to remove the box the
 *    script writes into, so later errors never showed). Same for the
 *    failed-run error list and for the Export page. The run summary box,
 *    which the script turns red after load, has an x while it is red
 *    (verifier, 2026-12-16: it had none) and none while it is green.
 * 3. Sign-in page (src/Views/auth/login.php): it loads app.js, so the
 *    flash error's x closes it and the timeout warning gets an x.
 *
 * Run (no node on the host):
 *   docker run --rm -v "<repo>:/app" -w /app node:22-bookworm-slim node tests/js/app-alerts.test.js
 *
 * Exit code: 0 = passed, 1 = failed.
 */
'use strict';

const fs = require('fs');
const path = require('path');
const vm = require('vm');

const root = path.resolve(__dirname, '..', '..');
let checks = 0;
let failures = 0;

function check(ok, label, actual) {
    checks++;
    if (ok) {
        console.log('  ok   ' + label);
        return;
    }
    failures++;
    console.log('  FAIL ' + label);
    if (actual !== undefined) {
        console.log('       actual: ' + JSON.stringify(actual));
    }
}

/* ------------------------------------------------------------------
 *  Minimal DOM: elements, text, inline styles, a small selector
 *  engine, events
 * ----------------------------------------------------------------*/

class ClassList {
    constructor(el) { this.el = el; }
    list() { return (this.el.getAttribute('class') || '').split(/\s+/).filter(Boolean); }
    contains(c) { return this.list().includes(c); }
    add(...cs) { const l = this.list(); cs.forEach((c) => { if (!l.includes(c)) l.push(c); }); this.el.setAttribute('class', l.join(' ')); }
    remove(...cs) { this.el.setAttribute('class', this.list().filter((c) => !cs.includes(c)).join(' ')); }
}

class TextNode {
    constructor(text) { this.nodeType = 3; this.data = text; this.parentNode = null; }
    get textContent() { return this.data; }
}

// style="display: none; margin-top: 1rem" -> { display: 'none', marginTop: '1rem' }
function parseStyle(css) {
    const out = {};
    String(css).split(';').forEach((decl) => {
        const i = decl.indexOf(':');
        if (i < 0) return;
        const prop = decl.slice(0, i).trim().replace(/-([a-z])/g, (_, c) => c.toUpperCase());
        if (prop) out[prop] = decl.slice(i + 1).trim();
    });
    return out;
}

class Element {
    constructor(tag, doc) {
        this.nodeType = 1;
        this.tagName = tag.toUpperCase();
        this.attrs = new Map();
        this.childNodes = [];
        this.parentNode = null;
        this.style = {};
        this.listeners = {};
        this.ownerDocument = doc;
        this.classList = new ClassList(this);
    }
    getAttribute(n) { return this.attrs.has(n) ? this.attrs.get(n) : null; }
    setAttribute(n, v) { this.attrs.set(n, String(v)); if (n === 'style') this.style = parseStyle(v); }
    hasAttribute(n) { return this.attrs.has(n); }
    removeAttribute(n) { this.attrs.delete(n); }
    get className() { return this.getAttribute('class') || ''; }
    set className(v) { this.setAttribute('class', v); }
    get id() { return this.getAttribute('id') || ''; }
    get type() { return this.getAttribute('type') || ''; }
    set type(v) { this.setAttribute('type', v); }
    get title() { return this.getAttribute('title') || ''; }
    set title(v) { this.setAttribute('title', v); }
    get href() { return this.getAttribute('href') || ''; }
    get value() { return this.getAttribute('value') || ''; }
    get hidden() { return this.hasAttribute('hidden'); }
    set hidden(v) { if (v) this.setAttribute('hidden', ''); else this.removeAttribute('hidden'); }
    get dataset() {
        const o = {};
        for (const [k, v] of this.attrs) {
            if (k.startsWith('data-')) o[k.slice(5).replace(/-([a-z])/g, (_, c) => c.toUpperCase())] = v;
        }
        return o;
    }
    get children() { return this.childNodes.filter((n) => n.nodeType === 1); }
    get parentElement() { return this.parentNode && this.parentNode.nodeType === 1 ? this.parentNode : null; }
    appendChild(c) { if (c.parentNode) c.parentNode.removeChild(c); c.parentNode = this; this.childNodes.push(c); return c; }
    insertBefore(c, ref) {
        if (c.parentNode) c.parentNode.removeChild(c);
        const i = this.childNodes.indexOf(ref);
        c.parentNode = this;
        if (i < 0) this.childNodes.push(c); else this.childNodes.splice(i, 0, c);
        return c;
    }
    removeChild(c) { const i = this.childNodes.indexOf(c); if (i >= 0) this.childNodes.splice(i, 1); c.parentNode = null; return c; }
    remove() { if (this.parentNode) this.parentNode.removeChild(this); }
    get textContent() { return this.childNodes.map((n) => n.textContent).join(''); }
    set textContent(v) { this.childNodes.forEach((n) => { n.parentNode = null; }); this.childNodes = []; this.appendChild(new TextNode(String(v))); }
    set innerHTML(v) { this.childNodes.forEach((n) => { n.parentNode = null; }); this.childNodes = []; parseInto(this.ownerDocument, this, String(v)); }
    descendants() { const out = []; const walk = (n) => { for (const c of n.children) { out.push(c); walk(c); } }; walk(this); return out; }
    querySelectorAll(sel) { return this.descendants().filter((e) => matches(e, sel)); }
    querySelector(sel) { return this.querySelectorAll(sel)[0] || null; }
    matches(sel) { return matches(this, sel); }
    closest(sel) { let e = this; while (e && e.nodeType === 1) { if (matches(e, sel)) return e; e = e.parentNode; } return null; }
    addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
    click() { dispatch(this, 'click'); }
    get isConnected() { let n = this; while (n.parentNode) n = n.parentNode; return n === this.ownerDocument; }
}

class Document extends Element {
    constructor() {
        super('#document', null);
        this.nodeType = 9;   // as in a browser: <html>.parentElement is null
        this.ownerDocument = this;
        this.documentElement = new Element('html', this);
        this.body = new Element('body', this);
        this.appendChild(this.documentElement);
        this.documentElement.appendChild(this.body);
    }
    createElement(tag) { return new Element(tag, this); }
    getElementById(id) { return this.descendants().find((e) => e.id === id) || null; }
    get cookie() { return ''; }
}

function dispatch(target, type) {
    const event = {
        type,
        target,
        defaultPrevented: false,
        preventDefault() { this.defaultPrevented = true; },
    };
    for (let n = target; n; n = n.parentNode) {
        (n.listeners[type] || []).forEach((fn) => fn.call(n, event));
    }
    return event;
}

// Selectors: lists (a, b), descendant combinator (a b), compounds of
// tag, .class, [attr], [attr="v"], [attr^="v"].
function parseCompound(s) {
    const re = /^([a-zA-Z][a-zA-Z0-9]*)|\.([\w-]+)|\[([\w-]+)(?:(\^?=)"([^"]*)")?\]/g;
    const parts = { tag: null, classes: [], attrs: [] };
    let m;
    let used = 0;
    while ((m = re.exec(s)) !== null) {
        if (m.index !== used) throw new Error('unsupported selector: ' + s);
        used = re.lastIndex;
        if (m[1]) parts.tag = m[1].toUpperCase();
        else if (m[2]) parts.classes.push(m[2]);
        else parts.attrs.push({ name: m[3], op: m[4] || null, value: m[5] });
        if (m[0] === '') break;
    }
    if (used !== s.length) throw new Error('unsupported selector: ' + s);
    return parts;
}
function matchesCompound(el, c) {
    if (c.tag && el.tagName !== c.tag) return false;
    for (const cl of c.classes) if (!el.classList.contains(cl)) return false;
    for (const a of c.attrs) {
        if (!el.hasAttribute(a.name)) return false;
        const v = el.getAttribute(a.name);
        if (a.op === '=' && v !== a.value) return false;
        if (a.op === '^=' && !v.startsWith(a.value)) return false;
    }
    return true;
}
function matches(el, selector) {
    return selector.split(',').some((one) => {
        const chain = one.trim().split(/\s+/).map(parseCompound);
        if (!matchesCompound(el, chain[chain.length - 1])) return false;
        let i = chain.length - 2;
        for (let n = el.parentNode; n && i >= 0; n = n.parentNode) {
            if (n.nodeType === 1 && matchesCompound(n, chain[i])) i--;
        }
        return i < 0;
    });
}

// HTML: just enough for the pages (tags, attributes, text, entities).
const VOID = new Set(['input', 'br', 'img', 'meta', 'link', 'hr']);
function decode(s) {
    return s.replace(/&times;/g, '×').replace(/&rarr;/g, '→').replace(/&mdash;/g, '—').replace(/&lt;/g, '<').replace(/&gt;/g, '>')
        .replace(/&quot;/g, '"').replace(/&#0?39;/g, "'").replace(/&amp;/g, '&');
}
function parseInto(doc, parent, html) {
    const re = /<!--[\s\S]*?-->|<\/([a-zA-Z0-9]+)\s*>|<([a-zA-Z0-9]+)((?:\s+[^\s=>\/]+(?:\s*=\s*(?:"[^"]*"|'[^']*'|[^\s>]+))?)*)\s*\/?>|([^<]+)/g;
    const stack = [parent];
    let m;
    while ((m = re.exec(html)) !== null) {
        const top = stack[stack.length - 1];
        if (m[1]) {
            const tag = m[1].toUpperCase();
            while (stack.length > 1 && stack[stack.length - 1].tagName !== tag) stack.pop();
            if (stack.length > 1) stack.pop();
        } else if (m[2]) {
            const el = doc.createElement(m[2]);
            const attrRe = /([^\s=>\/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'|([^\s>]+)))?/g;
            let a;
            while ((a = attrRe.exec(m[3] || '')) !== null) {
                el.setAttribute(a[1], decode(a[2] ?? a[3] ?? a[4] ?? ''));
            }
            top.appendChild(el);
            if (!VOID.has(m[2].toLowerCase())) stack.push(el);
        } else if (m[4]) {
            top.appendChild(new TextNode(decode(m[4])));
        }
    }
}

/* ------------------------------------------------------------------
 *  Fake clock (setTimeout / setInterval)
 * ----------------------------------------------------------------*/
let now = 0;
let nextTimer = 1;
const timers = new Map();
function fakeSetTimeout(fn, ms) { const id = nextTimer++; timers.set(id, { at: now + (ms || 0), fn, every: 0 }); return id; }
function fakeSetInterval(fn, ms) { const id = nextTimer++; timers.set(id, { at: now + (ms || 0), fn, every: ms || 1 }); return id; }
function fakeClearTimer(id) { timers.delete(id); }
function advance(ms) {
    const end = now + ms;
    for (;;) {
        let id = null;
        for (const [k, t] of timers) if (t.at <= end && (id === null || t.at < timers.get(id).at)) id = k;
        if (id === null) break;
        const t = timers.get(id);
        now = t.at;
        if (t.every) t.at += t.every; else timers.delete(id);
        t.fn();
    }
    now = end;
}
// Let promise callbacks (fetch stubs) run.
const flush = () => new Promise((resolve) => setImmediate(resolve));
async function tick(ms) { advance(ms); await flush(); await flush(); }

/* ------------------------------------------------------------------
 *  Load a page body and run app.js (plus the page's own scripts)
 * ----------------------------------------------------------------*/
// APP_JS=<file> runs another copy (e.g. the old app.js, to see the test fail).
const appJs = process.env.APP_JS || path.join(root, 'public', 'js', 'app.js');
const appJsSource = fs.readFileSync(appJs, 'utf8');

function loadPage(bodyHtml, pageScripts = [], extra = {}) {
    const document = new Document();
    parseInto(document, document.body, bodyHtml);
    const window = {
        innerWidth: 1280,
        location: { search: '', hash: '' },
        addEventListener() {},
    };
    const context = vm.createContext(Object.assign({
        window,
        document,
        setTimeout: fakeSetTimeout,
        setInterval: fakeSetInterval,
        clearTimeout: fakeClearTimer,
        clearInterval: fakeClearTimer,
        URLSearchParams,
        confirm: () => true,
        console,
    }, extra));
    // Order as on a real page: the view's inline script, then the footer's app.js.
    pageScripts.forEach((src, i) => vm.runInContext(src, context, { filename: 'page-script-' + i + '.js' }));
    vm.runInContext(appJsSource, context, { filename: appJs });
    return document;
}

const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8').replace(/\r\n/g, '\n');
const closeButtons = (el) => el.children.filter((c) => c.classList.contains('btn-close'));

// fetch stub: answers by URL from a queue the test fills.
function fakeFetch(answers, seen) {
    return (url) => {
        seen.push(url);
        const key = Object.keys(answers).find((k) => url.startsWith(k));
        const next = key ? answers[key].shift() : undefined;
        if (next === undefined) return Promise.reject(new Error('no answer for ' + url));
        return Promise.resolve({ json: () => Promise.resolve(next) });
    };
}
class FakeFormData { constructor() { this.parts = []; } append(k, v) { this.parts.push([k, v]); } }

async function main() {
    /* ==============================================================
     *  1. Flash messages and in-page alerts
     * ============================================================*/
    console.log('1. Flash messages and in-page alerts');
    const document = loadPage(fs.readFileSync(path.join(__dirname, 'alerts-page.html'), 'utf8'));
    const alerts = () => document.querySelectorAll('.alert');
    const byText = (text) => alerts().find((a) => a.textContent.includes(text)) || null;
    const flash = {
        success: byText('Raw material saved.'),
        error: byText('Could not save: code exists.'),
        warning: byText('Check the supplier SDS date.'),
        info: byText('Bulk publish is running.'),
    };
    const page = {
        errors: document.getElementById('import-errors'),
        flagged: document.getElementById('flagged'),
        worker: document.getElementById('worker-errors'),
        info: document.getElementById('page-info'),
        success: document.getElementById('page-success'),
        muted: document.getElementById('page-muted'),
    };

    check(alerts().length === 10, 'fixture has 10 alerts (4 flash, 6 in-page)', alerts().length);
    check(Object.values(flash).every(Boolean) && Object.values(page).every(Boolean), 'every fixture alert found');
    check(document.querySelector('.table').parentElement.classList.contains('table-responsive'), 'app.js ran (tables wrapped)');

    console.log('\n   close buttons');
    for (const [name, el] of Object.entries({ 'flash error': flash.error, 'flash warning': flash.warning, 'import error list': page.errors })) {
        check(closeButtons(el).length === 1, name + ': its own close button, no second one added', closeButtons(el).length);
    }
    const btns = closeButtons(page.flagged);
    check(btns.length === 1 && btns[0].textContent === '×' && btns[0].getAttribute('type') === 'button' && btns[0].getAttribute('aria-label') === 'Close',
        'in-page warning (No SDS required list): close button (x) added', btns.map((b) => [b.textContent, b.getAttribute('type')]));
    check(page.flagged.classList.contains('alert-dismissible'), 'in-page warning: alert-dismissible (text kept clear of the button)', page.flagged.className);
    check(closeButtons(page.worker).length === 0 && !page.worker.classList.contains('alert-dismissible'),
        'a danger box hidden at load (a page script shows and refills it) gets no x from app.js', page.worker.className);
    check(flash.error.querySelector('.btn-close').textContent === '×', 'flash close button shows an x (it was empty, so invisible)');
    for (const [name, el] of Object.entries({ info: page.info, success: page.success, muted: page.muted })) {
        check(closeButtons(el).length === 0 && !el.classList.contains('alert-dismissible'), 'in-page ' + name + ' alert left as it is', el.className);
    }

    console.log('\n   only the success flash fades');
    advance(4999);
    check(alerts().length === 10 && flash.success.style.opacity === undefined, 'at 4.999 s every alert is still there');
    advance(1);
    check(flash.success.style.opacity === '0' && flash.success.isConnected, 'at 5 s the success flash fades');
    advance(300);
    check(!flash.success.isConnected, 'at 5.3 s the success flash is gone');
    const stays = [flash.error, flash.warning, flash.info, page.errors, page.flagged, page.worker, page.info, page.success, page.muted];
    check(stays.every((a) => a.isConnected && a.style.opacity === undefined), 'everything else is still there, not faded');
    advance(10 * 60 * 1000);
    check(stays.every((a) => a.isConnected), 'still there 10 minutes later', stays.filter((a) => !a.isConnected).map((a) => a.className));
    check(timers.size === 0, 'no timer left that could remove them', timers.size);

    console.log('\n   closing');
    page.errors.querySelector('li').click();
    page.errors.querySelector('strong').click();
    check(page.errors.isConnected, 'clicking the error text does not close the alert');
    check(page.errors.textContent.includes("Formula for E6143: raw material 'E4846-50' not found.")
        && page.errors.textContent.includes("Formula for E6288: raw material 'E1062-1G' not found."), 'the error text is whole (selectable, copyable)');
    if (page.errors.isConnected) page.errors.querySelector('.btn-close').click();
    check(!page.errors.isConnected, 'the x closes the import error list');
    check(page.flagged.isConnected && flash.error.isConnected, '... and only that alert');
    const addedX = closeButtons(page.flagged)[0];
    if (addedX) addedX.click();
    check(addedX !== undefined && !page.flagged.isConnected, 'an added x closes its alert');
    if (flash.error.isConnected) flash.error.querySelector('.btn-close').click();
    check(!flash.error.isConnected && flash.warning.isConnected, 'a flash error closes with its x');

    const late = document.createElement('div');
    late.className = 'alert alert-danger';
    const lateBtn = document.createElement('button');
    lateBtn.className = 'btn-close';
    late.appendChild(lateBtn);
    document.body.appendChild(late);
    lateBtn.click();
    check(!late.isConnected, 'a close button added after page load works too');

    /* ==============================================================
     *  2. Boxes a page script reuses: Bulk SDS Publish, Export
     * ============================================================*/
    // The view's markup from the form to the end of its card, and its
    // inline script, as the browser gets them (csrf_field() filled in).
    function viewParts(rel, formId) {
        const src = read(rel);
        const start = src.indexOf('<form id="' + formId + '"');
        const end = src.indexOf('<?php endif; ?>', start);
        let markup = src.slice(start, end).replace('<?= csrf_field() ?>', '<input type="hidden" name="_csrf_token" value="token">');
        const script = src.slice(src.indexOf('<script>', end) + '<script>'.length, src.indexOf('</script>', end));
        return { markup, script, phpLeft: markup.includes('<?') };
    }

    console.log('\n2. Bulk SDS Publish (src/Views/admin/bulk-publish.php)');
    {
        const bp = viewParts('src/Views/admin/bulk-publish.php', 'publish-form');
        check(!bp.phpLeft && bp.script.includes('function showError(msg)'), 'page markup and inline script extracted');
        const answers = { '/bulk-publish/start': [], '/bulk-publish/queue/': [] };
        const seen = [];
        const doc = loadPage('<main class="content"><div class="card">' + bp.markup + '</div></main>', [bp.script],
            { fetch: fakeFetch(answers, seen), FormData: FakeFormData });
        const form = doc.getElementById('publish-form');
        const errorBox = doc.getElementById('publish-error');
        const errorsBox = doc.getElementById('publish-errors');
        const logsBox = doc.getElementById('publish-logs');
        const inner = (box) => box.querySelector('.alert');
        const shown = (box, text) => box.style.display === 'block' && inner(box) !== null && inner(box).isConnected
            && !inner(box).hidden && inner(box).style.display !== 'none' && box.textContent.includes(text);

        for (const box of [errorBox, errorsBox, logsBox]) {
            const x = closeButtons(inner(box));
            check(x.length === 1 && x[0].getAttribute('data-close-hides') === box.id && x[0].textContent === '×' && inner(box).classList.contains('alert-dismissible'),
                '#' + box.id + ': one x, which hides #' + box.id + ' (app.js added none)', x.map((b) => b.getAttribute('data-close-hides')));
        }
        // The run summary box (verifier, 2026-12-16: the script turned it
        // red after load, so it had no x). Its x is in the markup, hidden
        // while the box is green.
        const completeBox = doc.getElementById('publish-complete');
        const summary = doc.getElementById('complete-alert');
        const sx = () => closeButtons(summary);
        check(sx().length === 1 && sx()[0].hidden && sx()[0].getAttribute('data-close-hides') === 'complete-alert' && sx()[0].textContent === '×'
            && summary.classList.contains('alert-success') && !summary.classList.contains('alert-dismissible'),
            '#complete-alert: one x, hidden while the box is green (app.js added none)', sx().map((b) => [b.getAttribute('data-close-hides'), b.hidden]));
        const summaryShown = (text) => completeBox.style.display === 'block' && summary.isConnected && summary.style.display !== 'none'
            && summary.textContent.replace(/\s+/g, ' ').includes(text);

        answers['/bulk-publish/start'].push({ error: 'Simulated start failure #1' });
        dispatch(form, 'submit');
        await flush(); await flush();
        check(shown(errorBox, 'Publish Failed: Simulated start failure #1'), 'first start error shown', [errorBox.style.display, errorBox.textContent.trim()]);
        inner(errorBox).querySelector('.btn-close').click();
        check(errorBox.style.display === 'none' && inner(errorBox).isConnected, 'its x hides the box (the box stays in the page)', errorBox.style.display);
        answers['/bulk-publish/start'].push({ error: 'Simulated start failure #2' });
        dispatch(form, 'submit');
        await flush(); await flush();
        check(shown(errorBox, 'Publish Failed: Simulated start failure #2'), 'second start error shown after closing the first', [errorBox.style.display, errorBox.textContent.trim()]);
        check(doc.getElementById('start-btn').textContent === 'Publish All SDS' && doc.getElementById('start-btn').disabled === false, 'the button is ready again');

        // A run that fails: the red summary and the error list box.
        for (const n of [1, 2]) {
            answers['/bulk-publish/start'].push({ job_id: 40 + n });
            answers['/bulk-publish/queue/'].push({ job: { id: 40 + n, status: 'failed', error_message: 'Worker crashed #' + n, work_items_count: 3, published_count: 1, failed_count: 2 } });
            dispatch(form, 'submit');
            await flush(); await flush();
            await tick(2000);
            const again = n === 2 ? ' (after the first was closed)' : '';
            check(summaryShown('Bulk Publish Failed 1 PDFs published, 2 failed.') && summary.classList.contains('alert-danger')
                && summary.classList.contains('alert-dismissible') && sx().length === 1 && !sx()[0].hidden,
                'failed run ' + n + ': red "Bulk Publish Failed" summary with a visible x' + again,
                [completeBox.style.display, summary.style.display, summary.className, summary.textContent.trim(), sx().map((b) => b.hidden)]);
            check(shown(errorsBox, 'Worker crashed #' + n) && !(n === 2 && errorsBox.textContent.includes('#1')),
                'failed run ' + n + ': "Some items failed" box shown with its error' + again, [errorsBox.style.display, errorsBox.textContent.trim()]);
            if (n === 1) {
                await tick(10 * 60 * 1000);
                check(summaryShown('Bulk Publish Failed') && shown(errorsBox, 'Worker crashed #1'), 'both still there 10 minutes later');
            }
            if (sx()[0]) sx()[0].click();
            check(summary.style.display === 'none' && summary.isConnected && shown(errorsBox, 'Worker crashed #' + n),
                "the summary's x hides the summary only (it stays in the page; the error list stays)", [summary.style.display, errorsBox.style.display]);
            inner(errorsBox).querySelector('.btn-close').click();
            check(errorsBox.style.display === 'none', "the error list's x hides it");
        }

        // A completed run with failed items: red too. Then a clean run:
        // green, no x, shown again after the red one was closed.
        answers['/bulk-publish/start'].push({ job_id: 43 });
        answers['/bulk-publish/queue/'].push({ job: { id: 43, status: 'completed', work_items_count: 3, published_count: 2, failed_count: 1 } });
        dispatch(form, 'submit');
        await flush(); await flush();
        await tick(2000);
        check(summaryShown('Bulk Publish Complete! 2 PDFs published, 1 failed.') && summary.classList.contains('alert-danger') && sx().length === 1 && !sx()[0].hidden,
            'completed with 1 failed: red summary with a visible x', [summary.className, summary.textContent.trim()]);
        if (sx()[0]) sx()[0].click();
        check(summary.style.display === 'none', 'its x hides it');
        answers['/bulk-publish/start'].push({ job_id: 44 });
        answers['/bulk-publish/queue/'].push({ job: { id: 44, status: 'completed', work_items_count: 3, published_count: 3, failed_count: 0 } });
        dispatch(form, 'submit');
        await flush(); await flush();
        await tick(2000);
        check(summaryShown('Bulk Publish Complete! 3 PDFs published.') && summary.className === 'alert alert-success' && sx().length === 1 && sx()[0].hidden,
            'clean run: green summary, no x (shown again after the red one was closed)', [summary.style.display, summary.className, sx().map((b) => b.hidden)]);
        check(errorsBox.style.display === 'none' && errorBox.style.display === 'none', 'no error box on a clean run');

        check(timers.size === 0, 'no polling left running', timers.size);
        check(seen.filter((u) => u === '/bulk-publish/start').length === 6, 'six publish starts were made', seen);
    }

    console.log('\n   Export (src/Views/admin/export.php)');
    {
        const ex = viewParts('src/Views/admin/export.php', 'export-form');
        check(!ex.phpLeft && ex.script.includes('function showError(msg)'), 'page markup and inline script extracted');
        const answers = { '/bulk-export/start': [] };
        const doc = loadPage('<main class="content"><div class="card">' + ex.markup + '</div></main>', [ex.script],
            { fetch: fakeFetch(answers, []), FormData: FakeFormData });
        const box = doc.getElementById('export-error');
        const x = closeButtons(box.querySelector('.alert'));
        check(x.length === 1 && x[0].getAttribute('data-close-hides') === 'export-error', '#export-error: one x, which hides the box');
        for (const n of [1, 2]) {
            answers['/bulk-export/start'].push({ error: 'Simulated export failure #' + n });
            dispatch(doc.getElementById('export-form'), 'submit');
            await flush(); await flush();
            check(box.style.display === 'block' && box.querySelector('.alert').isConnected && box.textContent.includes('Export Failed: Simulated export failure #' + n),
                'export error ' + n + ' shown' + (n === 2 ? ' after the first was closed' : ''), [box.style.display, box.textContent.trim()]);
            box.querySelector('.btn-close').click();
            check(box.style.display === 'none', 'its x hides it');
        }
    }

    /* ==============================================================
     *  3. Sign-in page
     * ============================================================*/
    console.log('\n3. Sign-in page (src/Views/auth/login.php)');
    {
        const src = read('src/Views/auth/login.php');
        check(/<script src="\/js\/app\.js\?v=<\?= \(int\) @filemtime\(dirname\(__DIR__, 3\) \. '\/public\/js\/app\.js'\) \?>"><\/script>/.test(src),
            'login.php loads /js/app.js?v=<file time>');
        // The body as the browser gets it after a wrong password with
        // ?timeout=1: flash_messages() gives the error (markup as in
        // alerts-page.html, which AlertDismissTest.php checks against PHP).
        const fixture = fs.readFileSync(path.join(__dirname, 'alerts-page.html'), 'utf8');
        const flashError = fixture.match(/<div class="alert alert-danger[^>]*>Could not save: code exists\.<button[^>]*>&times;<\/button><\/div>/)[0]
            .replace('Could not save: code exists.', 'Invalid username or password.');
        let body = src.slice(src.indexOf('<body'), src.indexOf('</body>'));
        body = body.slice(body.indexOf('>') + 1)
            .replace('<?= flash_messages() ?>', flashError)
            .replace(/<script[\s\S]*?<\/script>/g, '')
            .replace(/<\?(php|=)[\s\S]*?\?>/g, '');
        const doc = loadPage(body);
        const err = doc.querySelectorAll('.alert').find((a) => a.textContent.includes('Invalid username or password.'));
        const warn = doc.querySelectorAll('.alert').find((a) => a.textContent.includes('signed out automatically'));
        check(err !== undefined && warn !== undefined, 'the sign-in error and the timeout warning are on the page');
        check(warn && closeButtons(warn).length === 1 && warn.classList.contains('alert-dismissible'), 'the timeout warning gets an x');
        await tick(10 * 60 * 1000);
        check(err && err.isConnected && warn && warn.isConnected, 'both still there 10 minutes later');
        if (err) err.querySelector('.btn-close').click();
        check(err && !err.isConnected && warn.isConnected, "the error's x closes it");
        if (warn && closeButtons(warn)[0]) closeButtons(warn)[0].click();
        check(warn && !warn.isConnected, "the warning's x closes it");
    }

    console.log('\n' + checks + ' checks, ' + failures + ' failures');
    process.exit(failures > 0 ? 1 : 0);
}

main().catch((e) => {
    console.log('  FAIL ' + (e && e.stack ? e.stack : e));
    process.exit(1);
});
