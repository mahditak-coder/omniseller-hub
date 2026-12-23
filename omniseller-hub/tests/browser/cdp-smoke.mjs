#!/usr/bin/env node
/**
 * Real browser smoke test over the Chrome DevTools Protocol.
 * No third-party dependency: Node's built-in WebSocket + fetch.
 *
 * Usage:
 *   ADMIN_USER=admin ADMIN_PASS=... node tests/browser/cdp-smoke.mjs [baseUrl]
 */
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const BASE = (process.argv[2] || 'http://127.0.0.1:8099').replace(/\/$/, '');
const USER = process.env.ADMIN_USER || 'admin';
const PASS = process.env.ADMIN_PASS || '';
const CHROME = process.env.CHROME_BIN || 'chromium-browser';
const PORT = 9333;
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'cdp-profile-'));

if (!PASS) {
  console.error('ADMIN_PASS is required');
  process.exit(2);
}

const chrome = spawn(CHROME, [
  '--headless',
  '--disable-gpu',
  '--no-sandbox',
  '--enable-unsafe-swiftshader',
  `--remote-debugging-port=${PORT}`,
  `--user-data-dir=${profile}`,
  'about:blank'
], { stdio: 'ignore' });

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

async function waitForDevtools(timeoutMs = 20000) {
  const started = Date.now();
  while (Date.now() - started < timeoutMs) {
    try {
      const response = await fetch(`http://127.0.0.1:${PORT}/json/version`);
      if (response.ok) return;
    } catch {
      /* not ready */
    }
    await sleep(250);
  }
  throw new Error('Chromium DevTools did not start');
}

class Cdp {
  constructor(ws) {
    this.ws = ws;
    this.nextId = 0;
    this.pending = new Map();
    this.listeners = new Map();
    ws.addEventListener('message', (event) => {
      const message = JSON.parse(String(event.data));
      if (message.id !== undefined) {
        const pending = this.pending.get(message.id);
        if (!pending) return;
        this.pending.delete(message.id);
        message.error ? pending.reject(new Error(message.error.message)) : pending.resolve(message.result);
        return;
      }
      for (const listener of this.listeners.get(message.method) || []) listener(message.params);
    });
  }

  send(method, params = {}) {
    return new Promise((resolve, reject) => {
      const id = ++this.nextId;
      this.pending.set(id, { resolve, reject });
      this.ws.send(JSON.stringify({ id, method, params }));
    });
  }

  on(method, handler) {
    if (!this.listeners.has(method)) this.listeners.set(method, []);
    this.listeners.get(method).push(handler);
    return () => this.listeners.set(method, (this.listeners.get(method) || []).filter((h) => h !== handler));
  }

  waitFor(method, timeoutMs = 20000) {
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => {
        off();
        reject(new Error(`timeout waiting for ${method}`));
      }, timeoutMs);
      const off = this.on(method, (params) => {
        clearTimeout(timer);
        off();
        resolve(params);
      });
    });
  }
}

const results = [];
const consoleErrors = [];
const networkFailures = [];
let cdp;
let passed = 0;
const skipped = [];

function skip(name, reason) {
  skipped.push({ name, reason });
}

function check(name, ok, detail = '') {
  results.push({ name, ok, detail });
  if (ok) passed++;
}

async function evaluate(expression) {
  const result = await cdp.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true, userGesture: true });
  if (result.exceptionDetails) throw new Error(result.exceptionDetails.text || 'evaluation failed');
  return result.result.value;
}

async function navigate(url) {
  const loaded = cdp.waitFor('Page.loadEventFired');
  await cdp.send('Page.navigate', { url });
  await loaded;
  await sleep(300);
}

async function main() {
  await waitForDevtools();
  const created = await (await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' })).json();
  const ws = new WebSocket(created.webSocketDebuggerUrl);
  await new Promise((resolve, reject) => {
    ws.addEventListener('open', resolve, { once: true });
    ws.addEventListener('error', reject, { once: true });
  });
  cdp = new Cdp(ws);
  await cdp.send('Page.enable');
  await cdp.send('Runtime.enable');
  await cdp.send('Network.enable');
  await cdp.send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });
  cdp.on('Runtime.consoleAPICalled', (params) => {
    if (params.type === 'error') consoleErrors.push((params.args || []).map((arg) => arg.value || arg.description || '').join(' ').slice(0, 200));
  });
  cdp.on('Runtime.exceptionThrown', (params) => consoleErrors.push((params.exceptionDetails?.text || 'exception') + ' ' + (params.exceptionDetails?.exception?.description || '').slice(0, 160)));
  cdp.on('Network.loadingFailed', (params) => {
    if (!params.canceled) networkFailures.push(`${params.errorText}`.slice(0, 120));
  });

  // login
  await navigate(`${BASE}/wp-login.php`);
  const loginLoaded = cdp.waitFor('Page.loadEventFired');
  await evaluate(`(() => {
    document.querySelector('#user_login').value = ${JSON.stringify(USER)};
    document.querySelector('#user_pass').value = ${JSON.stringify(PASS)};
    document.querySelector('#wp-submit').click();
    return true;
  })()`);
  await loginLoaded;
  await sleep(600);
  const loggedIn = await evaluate("location.href.includes('/wp-admin')");
  check('ورود به پنل مدیریت', loggedIn, await evaluate('location.href'));

  // pricing page renders
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-pricing`);
  const pricing = await evaluate("(() => ({ text: document.body.innerText, w: document.documentElement.scrollWidth, vw: window.innerWidth }))()");
  check('صفحه قیمت بدون خطای PHP', !/Fatal error|Warning:/.test(pricing.text), pricing.text.slice(0, 120));
  check('بخش قیمت کانال نمایش داده می‌شود', pricing.text.includes('قیمت اختصاصی هر کانال'));
  check('بدون اسکرول افقی در دسکتاپ', pricing.w <= pricing.vw + 2, `${pricing.w}/${pricing.vw}`);
  const layout = await evaluate("(() => { const app = document.querySelector('.osh-app'); const head = document.querySelector('.osh-page-head'); return { display: app ? getComputedStyle(app).display : '', head: !!head, sidebar: !!document.querySelector('.osh-sidebar') }; })()");
  check('چیدمان صفحه بدون نوار کناری تکراری', layout.display === 'block' && layout.head && !layout.sidebar, JSON.stringify(layout));
  const shellA11y = await evaluate(`(() => {
    const skip = document.querySelector('.osh-skip-link');
    const main = document.getElementById('osh-main-content');
    const toggle = document.querySelector('[data-osh-theme-toggle]');
    const subtabs = Array.from(document.querySelectorAll('.osh-subtabs a.is-active'));
    const inlineNodes = document.querySelectorAll('.osh-main [style], .osh-main [onclick], .osh-main [onsubmit], .osh-main script').length;
    return { skipHref: skip ? skip.getAttribute('href') : '', main: !!main, mainFocus: main ? main.getAttribute('tabindex') : '', toggle: !!toggle, pressed: toggle ? toggle.getAttribute('aria-pressed') : '', subtabs: subtabs.length, subtabCurrent: subtabs.length > 0 && subtabs.every((a) => a.getAttribute('aria-current') === 'page'), inlineNodes, bodyClass: document.body.classList.contains('osh-admin-page') };
  })()`);
  check('پرش به محتوا، landmark و کنترل‌های دسترسی‌پذیر', shellA11y.skipHref === '#osh-main-content' && shellA11y.main && shellA11y.mainFocus === '-1' && shellA11y.toggle && shellA11y.pressed === 'false' && shellA11y.subtabCurrent && shellA11y.inlineNodes === 0 && shellA11y.bodyClass, JSON.stringify(shellA11y));
  const themeToggle = await evaluate(`(() => {
    const toggle = document.querySelector('[data-osh-theme-toggle]');
    if (!toggle) return { ok: false };
    toggle.click();
    const after = document.documentElement.getAttribute('data-osh-theme');
    return { ok: true, after, pressed: toggle.getAttribute('aria-pressed'), text: toggle.textContent.trim(), stored: localStorage.getItem('oshTheme') };
  })()`);
  check('تغییر حالت تیره/روشن با ذخیره‌سازی و وضعیت aria', themeToggle.ok && themeToggle.after === 'dark' && themeToggle.pressed === 'true' && themeToggle.stored === 'dark' && /روشن/.test(themeToggle.text), JSON.stringify(themeToggle));
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-pricing`);
  const themePersist = await evaluate("({ attr: document.documentElement.getAttribute('data-osh-theme'), pressed: document.querySelector('[data-osh-theme-toggle]')?.getAttribute('aria-pressed'), stored: localStorage.getItem('oshTheme') })");
  check('حالت تیره پس از بارگذاری مجدد حفظ می‌شود', themePersist.attr === 'dark' && themePersist.pressed === 'true' && themePersist.stored === 'dark', JSON.stringify(themePersist));
  await evaluate("document.querySelector('[data-osh-theme-toggle]').click()");
  const font = await evaluate("(async () => { await document.fonts.ready; const faces = Array.from(document.fonts).filter((f) => f.family.includes('Vazirmatn')).map((f) => f.weight); return { registered: ['400', '600', '700'].every((w) => faces.includes(w)), loaded: ['400', '600', '700'].map((w) => document.fonts.check(w + ' 16px Vazirmatn')) }; })()");
  check('سه وزن فونت محلی Vazirmatn ثبت شده است', font.registered && font.loaded.every(Boolean), JSON.stringify(font));
  await navigate(`${BASE}/wp-admin/index.php`);
  const leak = await evaluate("({ bodyFont: getComputedStyle(document.body).fontFamily, hasWrap: !!document.querySelector('.osh-wrap') })");
  check('CSS به صفحات دیگر وردپرس نشت نمی‌کند', !leak.hasWrap && !leak.bodyFont.includes('Vazirmatn'), JSON.stringify(leak));
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-pricing`);

  // AJAX batch status endpoint from the browser (nonce + cookie)
  const ajax = await evaluate(`(async () => {
    if (!window.OSH_AJAX) return { ok: false, reason: 'no config' };
    const res = await fetch(OSH_AJAX.url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams({ action: 'osh_batch_status', nonce: OSH_AJAX.nonce })
    });
    const json = await res.json();
    return { ok: json.success === true, status: res.status, batches: json.data && json.data.batches ? json.data.batches.length : 0 };
  })()`);
  check('AJAX وضعیت عملیات در مرورگر', ajax.ok, JSON.stringify(ajax));

  // market pricing and currency conversion are gone; the six-section menu is simple
  check('فرم قیمت بازار و تبدیل ارز از صفحه محصولات حذف شده', !pricing.text.includes('قیمت قدیم طلا') && !pricing.text.includes('تبدیل ارز') && !pricing.text.includes('نرخ ارز'), pricing.text.slice(0, 160));
  const nav = await evaluate("(() => { const item = Array.from(document.querySelectorAll('#adminmenu > li')).find((li) => li.textContent.includes('OmniSeller Hub')); return item ? Array.from(item.querySelectorAll('.wp-submenu a')).map((a) => a.textContent.trim()) : []; })()");
  check('منوی اصلی فقط شش بخش ساده دارد', JSON.stringify(nav) === JSON.stringify(['خانه', 'محصولات', 'سفارش‌ها', 'کانال‌ها', 'گزارش‌ها', 'تنظیمات']), JSON.stringify(nav));
  const collapse = await evaluate(`(() => {
    const panels = Array.from(document.querySelectorAll('.osh-main .osh-panel')).filter((p) => p.firstElementChild && p.firstElementChild.tagName === 'H2');
    const tools = document.querySelector('[data-osh-collapse-tools]');
    const collapseAll = document.querySelector('[data-osh-collapse-all]');
    const expandAll = document.querySelector('[data-osh-expand-all]');
    if (!panels.length || !tools || !collapseAll || !expandAll) return { panels: panels.length, tools: !!tools };
    collapseAll.click();
    const afterCollapse = panels.every((p) => p.classList.contains('is-collapsed'));
    const stored = JSON.parse(localStorage.getItem('oshCollapse') || '{}');
    expandAll.click();
    const afterExpand = panels.every((p) => !p.classList.contains('is-collapsed'));
    const head = panels[0].firstElementChild;
    const toggle = head ? head.querySelector('.osh-collapse-toggle') : null;
    return { panels: panels.length, hidden: tools.hidden, afterCollapse, afterExpand, tag: head ? head.tagName : '', role: head ? head.getAttribute('role') : '', toggle: !!toggle, expanded: toggle ? toggle.getAttribute('aria-expanded') : '', controls: toggle ? toggle.getAttribute('aria-controls') : '', stored: Object.keys(stored).length > 0 };
  })()`);
  check('پنل‌های جمع‌شونده و دکمه‌های جمع/باز کردن همه کار می‌کنند', collapse.panels > 0 && collapse.hidden === false && collapse.afterCollapse && collapse.afterExpand && collapse.tag === 'H2' && !collapse.role && collapse.toggle && collapse.expanded === 'true' && !!collapse.controls && collapse.stored, JSON.stringify(collapse));

  // Group pricing: multi-category/direction controls, non-mutating preview,
  // default select-all, per-row toggles, count and stale-form invalidation.
  const pricingForm = await evaluate(`(() => {
    const form = document.getElementById('osh-bulk-price');
    if (!form) return { found: false };
    const categories = form.querySelector('select[name="categories[]"]');
    return { found: true, multi: !!categories && categories.multiple, direction: !!form.querySelector('select[name="direction"]'), mode: !!form.querySelector('select[name="mode"]'), marker: !!form.querySelector('input[name="categories_provided"][value="1"]'), help: document.body.innerText.includes('بدون انتخاب یعنی همه محصولات') };
  })()`);
  check('کنترل‌های قیمت‌گذاری گروهی چنددسته‌ای و جهت تغییر را نشان می‌دهند', pricingForm.found && pricingForm.multi && pricingForm.direction && pricingForm.mode && pricingForm.marker && pricingForm.help, JSON.stringify(pricingForm));
  const previewLoaded = cdp.waitFor('Page.loadEventFired', 30000);
  await evaluate(`(() => {
    const form = document.getElementById('osh-bulk-price');
    if (!form) return false;
    form.querySelector('select[name="mode"]').value = 'percent';
    form.querySelector('select[name="direction"]').value = 'increase';
    form.querySelector('input[name="amount"]').value = '10';
    form.querySelector('input[name="round"]').value = '1000';
    Array.from(form.querySelector('select[name="categories[]"]').options).forEach((option) => { option.selected = false; });
    const button = Array.from(form.querySelectorAll('button')).find((b) => b.name === 'phase' && b.value === 'preview');
    button.click();
    return true;
  })()`);
  await previewLoaded;
  await sleep(500);
  const previewUi = await evaluate(`(() => {
    const preview = document.querySelector('[data-osh-price-preview]');
    if (!preview) return { found: false, text: document.body.innerText.slice(0, 200) };
    const boxes = Array.from(preview.querySelectorAll('[data-osh-preview-key]'));
    const enabled = boxes.filter((b) => !b.disabled);
    const master = preview.querySelector('[data-osh-preview-select-all]');
    const count = preview.querySelector('[data-osh-preview-count]');
    const apply = preview.querySelector('[data-osh-price-apply]');
    const warning = preview.querySelector('[data-osh-price-stale]');
    const initial = { boxes: boxes.length, enabled: enabled.length, allChecked: enabled.length > 0 && enabled.every((b) => b.checked), master: !!master && master.checked, count: count ? count.textContent : '', warningHidden: !!warning && warning.hidden, applyDisabled: !!apply && apply.disabled, headers: ['قیمت فعلی', 'قیمت پیشنهادی', 'تغییر', 'وضعیت'].every((h) => preview.innerText.includes(h)) };
    if (!master || !enabled.length) return { found: true, initial };
    master.click();
    const afterUncheckAll = enabled.every((b) => !b.checked) && count && count.textContent.trim().startsWith('0');
    enabled[0].click();
    const oneChecked = enabled[0].checked && count && count.textContent.trim().startsWith('1') && !master.checked && master.indeterminate;
    master.click();
    const allAgain = enabled.every((b) => b.checked) && count && count.textContent.trim().startsWith(String(enabled.length));
    const form = document.getElementById('osh-bulk-price');
    const amount = form.querySelector('input[name="amount"]');
    amount.value = '15';
    amount.dispatchEvent(new Event('input', { bubbles: true }));
    amount.dispatchEvent(new Event('change', { bubbles: true }));
    const stale = { warningVisible: !!warning && !warning.hidden, applyDisabled: !!apply && apply.disabled, staleClass: preview.classList.contains('is-stale') };
    return { found: true, initial, afterUncheckAll, oneChecked, allAgain, stale };
  })()`);
  check('پیش‌نمایش قیمت گروهی ردیف‌های قابل اعمال را به‌طور پیش‌فرض انتخاب می‌کند', previewUi.found && previewUi.initial && previewUi.initial.enabled > 0 && previewUi.initial.allChecked && previewUi.initial.master && previewUi.initial.warningHidden && !previewUi.initial.applyDisabled && previewUi.initial.headers, JSON.stringify(previewUi.initial || previewUi));
  check('تیک همه/تک‌تک و شمارش انتخاب در پیش‌نمایش کار می‌کند', previewUi.afterUncheckAll && previewUi.oneChecked && previewUi.allAgain, JSON.stringify({ afterUncheckAll: previewUi.afterUncheckAll, oneChecked: previewUi.oneChecked, allAgain: previewUi.allAgain }));
  check('تغییر فرم پس از پیش‌نمایش آن را کهنه و اعمال را غیرفعال می‌کند', previewUi.stale && previewUi.stale.warningVisible && previewUi.stale.applyDisabled && previewUi.stale.staleClass, JSON.stringify(previewUi.stale));

  // Bulk selection persists across catalog pages when the catalog has more than one page.
  const selectionReady = await evaluate("!!document.getElementById('osh-bulk-price') && document.querySelectorAll('input[name=\"products[]\"]').length > 0 && !!document.querySelector('.osh-pagination')");
  if (selectionReady) {
    const firstId = await evaluate("(() => { const b = document.querySelector('input[name=\"products[]\"]'); b.click(); return b.value; })()");
    await navigate(`${BASE}/wp-admin/admin.php?page=osh-pricing&catalog_page=2`);
    const secondId = await evaluate("(() => { const b = document.querySelector('input[name=\"products[]\"]'); b.click(); return b.value; })()");
    await navigate(`${BASE}/wp-admin/admin.php?page=osh-pricing`);
    const restored = await evaluate(`(() => { const b = document.querySelector('input[name="products[]"][value="${firstId}"]'); const stored = JSON.parse(sessionStorage.getItem('oshSel:osh-pricing') || '[]'); const injected = window.oshPrepareBulkSelection(); return { checked: b ? b.checked : false, stored, injected }; })()`);
    check('انتخاب گروهی بین صفحات حفظ می‌شود', restored.checked && restored.stored.includes(firstId) && restored.stored.includes(secondId), JSON.stringify(restored));
    check('انتخاب خارج از صفحه هنگام ارسال تزریق می‌شود', restored.injected >= 1, JSON.stringify(restored));
    const cleared = await evaluate("(() => { document.querySelector('[data-osh-clear-selection]').click(); const stored = JSON.parse(sessionStorage.getItem('oshSel:osh-pricing') || '[]'); const any = Array.from(document.querySelectorAll('input[name=\"products[]\"]')).some((b) => b.checked); return { stored, any }; })()");
    check('پاک کردن انتخاب کار می‌کند', cleared.stored.length === 0 && !cleared.any, JSON.stringify(cleared));
  } else {
    skip('ماندگاری انتخاب گروهی', 'کاتالوگ کمتر از دو صفحه یا بدون محصول است');
  }

  // product workspace: photo/video management is visible and safe
  const detailHref = await evaluate("(() => { const a = Array.from(document.querySelectorAll('a.button')).find((x) => (x.getAttribute('href') || '').includes('product_id=')); return a ? a.getAttribute('href') : ''; })()");
  if (detailHref) {
    await navigate(detailHref.startsWith('http') ? detailHref : `${BASE}${detailHref}`);
    const mediaPanel = await evaluate("(() => { const panel = document.querySelector('.osh-media-panel'); return { text: document.body.innerText, exists: !!panel, photoUpload: !!panel?.querySelector('input[name=\"photo_upload\"]'), videoUpload: !!panel?.querySelector('input[name=\"video_upload\"]'), videoUrl: !!panel?.querySelector('input[name=\"video_url\"]'), pickers: panel ? panel.querySelectorAll('[data-osh-media-picker]').length : 0, removePhoto: !!panel?.querySelector('input[name=\"remove_photo\"]'), removeVideo: !!panel?.querySelector('input[name=\"remove_video\"]'), forms: panel ? panel.querySelectorAll('form').length : 0 }; })()");
    check('جزئیات محصول بخش عکس و ویدیو را بدون خطای PHP نشان می‌دهد', mediaPanel.exists && mediaPanel.text.includes('عکس و ویدیوی محصول') && mediaPanel.text.includes('حالت فعلی این محصول') && !/Fatal error|Warning:/.test(mediaPanel.text), mediaPanel.text.slice(0, 180));
    check('کنترل‌های تغییر و حذف عکس و ویدیو در دسترس‌اند', mediaPanel.photoUpload && mediaPanel.videoUpload && mediaPanel.videoUrl && mediaPanel.pickers === 2 && mediaPanel.removePhoto && mediaPanel.removeVideo && mediaPanel.forms === 1, JSON.stringify(mediaPanel));
    check('راهنمای تغییر رسانه پیام منتشرشده نمایش داده می‌شود', mediaPanel.text.includes('با ویرایش کپشن، عکس یا ویدیوی پیام قبلی عوض نمی‌شود'), mediaPanel.text.slice(0, 220));
  } else {
    skip('بخش عکس و ویدیوی محصول', 'محصولی در کاتالوگ نبود');
  }

  // sync center renders and stays inside the viewport
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-sync`);
  const sync = await evaluate("({ text: document.body.innerText, w: document.documentElement.scrollWidth, vw: window.innerWidth })");
  check('صفحه مرکز همگام‌سازی باز می‌شود', sync.text.includes('سلامت کانال‌ها') && sync.text.includes('مغایرت‌های داده') && !sync.text.includes('تخصیص کانال'), sync.text.slice(0, 120));
  check('بدون خطای PHP در همگام‌سازی', !/Fatal error|Warning:/.test(sync.text));
  check('بدون اسکرول افقی در همگام‌سازی', sync.w <= sync.vw + 2, `${sync.w}/${sync.vw}`);

  // central inventory: no retired allocations, warehouse filter or multi-warehouse summary
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-inventory`);
  const invCollapsed = await evaluate("(() => { const d = Array.from(document.querySelectorAll('details.osh-advanced')); return { count: d.length, closed: d.every((x) => !x.open) }; })()");
  check('ابزارهای پیشرفته موجودی به‌صورت پیش‌فرض بسته‌اند', invCollapsed.count >= 1 && invCollapsed.closed, JSON.stringify(invCollapsed));
  await evaluate("document.querySelectorAll('details.osh-advanced').forEach((d) => { d.open = true; })");
  const inv = await evaluate("({ text: document.body.innerText, w: document.documentElement.scrollWidth, vw: window.innerWidth })");
  check('صفحه موجودی فقط موجودی مرکزی و گردش اخیر را نشان می‌دهد', inv.text.includes('موجودی مرکزی') && inv.text.includes('گردش اخیر موجودی') && !inv.text.includes('سهم موجودی کانال‌ها') && !inv.text.includes('ثبت سهم کانال') && !inv.text.includes('فیلتر انبار') && !inv.text.includes('خلاصه انبارها') && inv.text.includes('تعدیل موجودی مرکزی') && !/Fatal error|Warning:/.test(inv.text), inv.text.slice(0, 160));
  check('بدون اسکرول افقی در موجودی', inv.w <= inv.vw + 2, `${inv.w}/${inv.vw}`);
  const picker = await evaluate(`(async () => {
    const input = document.querySelector('[data-osh-filter-select="osh-inventory-product"]');
    if (!input) return { found: false };
    input.value = 'zzzz-no-product';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    const immediate = document.querySelector('.osh-picker-status');
    const loading = immediate ? immediate.className.includes('is-loading') : false;
    const started = Date.now();
    let status = immediate;
    while (status && status.className.includes('is-loading') && Date.now() - started < 6000) {
      await new Promise((resolve) => setTimeout(resolve, 200));
      status = document.querySelector('.osh-picker-status');
    }
    return { found: true, loading, waited: Date.now() - started, cls: status ? status.className : '', text: status ? status.textContent : '', busy: document.getElementById('osh-inventory-product')?.getAttribute('aria-busy') || '' };
  })()`);
  check('جست‌وجوی محصول حالت لودینگ و نتیجه را نشان می‌دهد', picker.found && picker.loading && (picker.cls.includes('is-success') || picker.cls.includes('is-error')) && picker.busy === '', JSON.stringify(picker));

  // orders page renders with the reconciliation action
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-orders`);
  const orders = await evaluate("({ text: document.body.innerText, w: document.documentElement.scrollWidth, vw: window.innerWidth })");
  check('صفحه سفارش‌ها باز می‌شود', orders.text.includes('سفارش‌های ووکامرس در یک نگاه') && !/Fatal error|Warning:/.test(orders.text), orders.text.slice(0, 120));
  check('بدون اسکرول افقی در سفارش‌ها', orders.w <= orders.vw + 2, `${orders.w}/${orders.vw}`);

  // reports keep the requested filters and show canonical sales, campaign lifecycle and notification summaries
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-reports&from=2026-01-01&to=2026-12-31&channel=woocommerce`);
  const reports = await evaluate("({ text: document.body.innerText, from: document.querySelector('input[name=from]')?.value, w: document.documentElement.scrollWidth, vw: window.innerWidth })");
  check('صفحه گزارش‌ها فیلتر را نگه می‌دارد', reports.from === '2026-01-01' && !/Fatal error|Warning:/.test(reports.text), reports.from);
  check('تب فروش و منبع گزارش رسمی را نشان می‌دهد', reports.text.includes('گزارش فروش ووکامرس') && reports.text.includes('منبع رسمی') && reports.text.includes('فروش به تفکیک منبع ورود'), reports.text.slice(0, 160));
  check('بدون اسکرول افقی در گزارش‌ها', reports.w <= reports.vw + 2, `${reports.w}/${reports.vw}`);
  await evaluate("document.querySelector('[data-osh-tab=\"campaigns\"]').click()");
  const reportCampaigns = await evaluate('document.body.innerText');
  check('تب کمپین چرخه و اعلان‌ها را جدا نشان می‌دهد', reportCampaigns.includes('چرخه کمپین‌ها') && reportCampaigns.includes('خلاصه وضعیت اعلان‌ها'), reportCampaigns.slice(0, 160));
  await evaluate("document.querySelector('[data-osh-tab=\"prices\"]').click()");
  const reportPrices = await evaluate('document.body.innerText');
  check('تب قیمت خروجی CSV و تاریخچه را نشان می‌دهد', reportPrices.includes('خروجی CSV') && reportPrices.includes('تغییرات قیمت در بازه'), reportPrices.slice(0, 160));

  // publication templates: list, variables, preview controls and no PHP error
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-templates`);
  await evaluate("document.querySelectorAll('details.osh-advanced').forEach((d) => { d.open = true; })");
  const templates = await evaluate("({ text: document.body.innerText, w: document.documentElement.scrollWidth, vw: window.innerWidth })");
  check('صفحه قالب‌های انتشار باز می‌شود', templates.text.includes('قالب‌های موجود') && templates.text.includes('ساخت قالب جدید') && !/Fatal error|Warning:/.test(templates.text), templates.text.slice(0, 160));
  check('قالب‌های پیش‌فرض و متغیرهای واقعی فهرست می‌شوند', ['معرفی استاندارد محصول', 'معرفی محصول جدید', 'معرفی محصول تخفیف‌دار یا کمپینی', 'معرفی کوتاه و تبلیغاتی'].every((name) => templates.text.includes(name)) && templates.text.includes('{price}') && templates.text.includes('{link}'), '');
  check('پیش‌نمایش و محدودیت طول در فرم قالب هست', templates.text.includes('پیش‌نمایش با محصول انتخاب‌شده') && templates.text.includes('بازیابی قالب‌های پیش‌فرض'), '');
  check('بدون اسکرول افقی در قالب‌ها', templates.w <= templates.vw + 2, `${templates.w}/${templates.vw}`);
  const templateHighlight = await evaluate("(() => { const link = document.querySelector('#adminmenu a[href*=\"page=osh-channels\"]'); const li = link ? link.closest('li') : null; const top = document.querySelector('#toplevel_page_omniseller-hub'); return { link: !!link, li: li ? li.className : '', top: top ? top.className : '' }; })()");
  check('صفحه مخفی منوی وردپرس را درست هایلایت می‌کند', templateHighlight.link && /current/.test(templateHighlight.li) && /wp-has-current-submenu/.test(templateHighlight.top), JSON.stringify(templateHighlight));

  // guide search and empty state
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-guide`);
  const guide = await evaluate(`(() => {
    const input = document.querySelector('[data-osh-guide-search]');
    const items = Array.from(document.querySelectorAll('.osh-guide-item'));
    const empty = document.getElementById('osh-empty');
    if (!input || !items.length || !empty) return { found: false };
    input.value = 'zzzz-no-result';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    const noneVisible = items.every((item) => item.hidden) && !empty.hidden;
    input.value = 'تلگرام';
    input.dispatchEvent(new Event('input', { bubbles: true }));
    const someVisible = items.some((item) => !item.hidden) && empty.hidden;
    return { found: true, noneVisible, someVisible };
  })()`);
  check('جست‌وجوی راهنما حالت نتیجه و خالی را دارد', guide.found && guide.noneVisible && guide.someVisible, JSON.stringify(guide));

  // first-party source capture from a landing URL (no fake click metric)
  await navigate(`${BASE}/?osh_channel=telegram&osh_campaign=7`);
  const cookies = await cdp.send('Network.getAllCookies');
  const sourceCookie = (cookies.cookies || []).find((cookie) => cookie.name === 'osh_channel');
  const campaignCookie = (cookies.cookies || []).find((cookie) => cookie.name === 'osh_campaign');
  check('لینک ورودی تلگرام منبع را در کوکی همین سایت ثبت می‌کند', sourceCookie && sourceCookie.value === 'telegram' && sourceCookie.httpOnly === true, JSON.stringify(sourceCookie || null));
  check('شناسه کمپین ورودی جدا و اختیاری ثبت می‌شود', campaignCookie && campaignCookie.value === '7', JSON.stringify(campaignCookie || null));

  // campaigns page
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-campaigns`);
  const campaigns = await evaluate('document.body.innerText');
  check('صفحه کمپین‌ها باز می‌شود', campaigns.includes('کمپین‌های تخفیف'));
  const wizard = await evaluate("(() => { const f = document.querySelector('form.osh-wizard'); return { steps: f ? f.querySelectorAll('.osh-wizard-step').length : 0, indicators: document.querySelectorAll('[data-osh-step]').length, firstActive: !!document.querySelector('.osh-wizard-step.is-active') }; })()");
  check('ساخت کمپین سه مرحله‌ای است', wizard.steps === 3 && wizard.indicators === 3 && wizard.firstActive, JSON.stringify(wizard));

  const campaignUi = await evaluate(`(() => {
    const form = document.querySelector('form.osh-wizard');
    if (!form) return { found: false };
    const dateFields = ['start_jdate', 'start_hour', 'start_minute', 'end_jdate', 'end_hour', 'end_minute'].filter((name) => !!form.querySelector('[name="' + name + '"]'));
    const categories = form.querySelector('select[name="categories[]"]');
    const products = form.querySelector('select[name="products[]"]');
    const steps = Array.from(form.querySelectorAll('.osh-wizard-step'));
    const indicators = Array.from(form.querySelectorAll('[data-osh-step]'));
    const next = form.querySelector('[data-osh-wizard-next]');
    let moved = false;
    let back = false;
    let step1InvalidBlocked = false;
    if (next) {
      // Required fields of the current step must be valid before the wizard advances.
      steps[0].querySelectorAll('[required]').forEach((field) => {
        if (field.type === 'checkbox') field.checked = true;
        else if (!field.value) field.value = field.type === 'number' ? '10' : 'کمپین تست مرورگر';
      });
      step1InvalidBlocked = (() => { const name = steps[0].querySelector('input[name="name"]'); if (!name) return false; const saved = name.value; name.value = ''; next.click(); const blocked = steps[0].classList.contains('is-active'); name.value = saved; return blocked; })();
      next.click();
      moved = steps[1] && steps[1].classList.contains('is-active') && indicators[1] && indicators[1].classList.contains('is-active');
      const prev = form.querySelector('[data-osh-wizard-back]');
      if (prev) { prev.click(); back = steps[0] && steps[0].classList.contains('is-active'); }
    }
    const text = document.body.innerText;
    const formText = form.textContent || '';
    return { found: true, dateFields: dateFields.length, multiCategories: !!categories && categories.multiple, multiProducts: !!products && products.multiple, help: formText.includes('تقویم شمسی'), moved, back, step1InvalidBlocked, labels: ['زمان‌بندی‌شده', 'پایان‌یافته', 'لغوشده', 'فعال', 'ناموفق'].some((label) => text.includes(label)) };
  })()`);
  check('فرم کمپین ورودی‌های تاریخ شمسی، ساعت/دقیقه، دسته/محصول چندتایی و گام‌های جادوگر دارد', campaignUi.found && campaignUi.dateFields === 6 && campaignUi.multiCategories && campaignUi.multiProducts && campaignUi.help && campaignUi.step1InvalidBlocked && campaignUi.moved && campaignUi.back, JSON.stringify(campaignUi));
  check('فهرست/تقویم کمپین برچسب وضعیت استاندارد را نشان می‌دهد', campaignUi.labels, JSON.stringify(campaignUi));

  // coordinated publishing pages and the shared Jalali calendar picker
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-publication`);
  const publication = await evaluate(`(() => {
    const text = document.body.innerText;
    const master = document.querySelector('[data-osh-check-all="osh-publication-items"]');
    const boxes = Array.from(document.querySelectorAll('[data-osh-check-group="osh-publication-items"]'));
    let allChecked = null;
    let allUnchecked = null;
    if (master && boxes.length) {
      master.click();
      allChecked = boxes.every((box) => box.checked);
      master.click();
      allUnchecked = boxes.every((box) => !box.checked);
    }
    return { text, w: document.documentElement.scrollWidth, vw: window.innerWidth, master: !!master, boxes: boxes.length, allChecked, allUnchecked };
  })()`);
  check('صفحه وضعیت انتشار بدون خطای PHP بخش‌های وضعیت، انتشار خودکار و سه عملیات را نشان می‌دهد', !/Fatal error|Warning:/.test(publication.text) && publication.text.includes('وضعیت محصولات در کانال‌ها') && publication.text.includes('انتشار خودکار محصول جدید') && publication.text.includes('وضعیت مستقل سه عملیات هماهنگ'), publication.text.slice(0, 160));
  check('انتخاب همه در جدول وضعیت انتشار کار می‌کند', publication.master && publication.boxes > 0 && publication.allChecked && publication.allUnchecked, JSON.stringify({ master: publication.master, boxes: publication.boxes, allChecked: publication.allChecked, allUnchecked: publication.allUnchecked }));
  check('بدون اسکرول افقی در صفحه وضعیت انتشار', publication.w <= publication.vw + 2, `${publication.w}/${publication.vw}`);
  const bulkReady = await evaluate(`(() => {
    const box = document.querySelector('[data-osh-check-group="osh-publication-items"]');
    const form = box ? box.closest('form') : null;
    const button = form ? Array.from(form.querySelectorAll('button')).find((b) => (b.textContent || '').includes('پیش‌نمایش موارد انتخاب‌شده')) : null;
    return { ok: !!(box && button) };
  })()`);
  if (bulkReady.ok) {
    const bulkLoaded = cdp.waitFor('Page.loadEventFired', 30000);
    await evaluate(`(() => {
      const box = document.querySelector('[data-osh-check-group="osh-publication-items"]');
      if (box) box.click();
      const form = box ? box.closest('form') : null;
      const button = form ? Array.from(form.querySelectorAll('button')).find((b) => (b.textContent || '').includes('پیش‌نمایش موارد انتخاب‌شده')) : null;
      if (button) button.click();
      return !!button;
    })()`);
    await bulkLoaded;
    await sleep(350);
    const bulkPreview = await evaluate("(() => { const panel = document.getElementById('osh-publication-preview'); return { found: !!panel, text: document.body.innerText, w: document.documentElement.scrollWidth, vw: window.innerWidth }; })()");
    check('bulk preview shows the server-side preview panel without sending', bulkPreview.found && bulkPreview.text.includes('پیش‌نمایش انتشار گروهی') && !/Fatal error|Warning:/.test(bulkPreview.text), bulkPreview.text.slice(0, 160));
    check('bulk preview has no horizontal overflow', bulkPreview.w <= bulkPreview.vw + 2, `${bulkPreview.w}/${bulkPreview.vw}`);
    await navigate(`${BASE}/wp-admin/admin.php?page=osh-publication`);
  }

  await navigate(`${BASE}/wp-admin/admin.php?page=osh-announcements`);
  const announcements = await evaluate(`(() => {
    const select = document.querySelector('select[name="template"]');
    const linkMode = document.querySelector('select[name="link_mode"]');
    const form = select ? select.closest('form') : null;
    return {
      text: document.body.innerText,
      w: document.documentElement.scrollWidth,
      vw: window.innerWidth,
      templates: select ? Array.from(select.options).map((o) => o.textContent) : [],
      linkModes: linkMode ? Array.from(linkMode.options).map((o) => o.value) : [],
      previewAction: form ? (form.querySelector('input[name="action"]')?.value || '') : '',
      previewButton: form ? (form.querySelector('button.button-primary')?.textContent || '') : '',
      noActive: document.body.innerText.includes('هیچ کمپین فعالی برای ارسال اطلاعیه وجود ندارد.')
    };
  })()`);
  const announcementFormOk = announcements.templates.length === 3 && announcements.templates.includes('فقط قیمت جدید') && announcements.templates.includes('قیمت قبل و بعد + درصد') && announcements.linkModes.join(',') === 'channel,site' && announcements.previewAction === 'osh_announcement_preview' && announcements.previewButton.includes('پیش‌نمایش اعلان');
  check('صفحه اطلاعیه کمپین فرم سه قالب، انتخاب لینک و پیش‌نمایش یا پیام نبود کمپین فعال را نشان می‌دهد', !/Fatal error|Warning:/.test(announcements.text) && announcements.text.includes('ساخت و انتشار اطلاعیه') && announcements.text.includes('سیاست پایان کمپین') && (announcementFormOk || announcements.noActive), JSON.stringify({ templates: announcements.templates, linkModes: announcements.linkModes, previewAction: announcements.previewAction }));
  check('بدون اسکرول افقی در صفحه اطلاعیه کمپین', announcements.w <= announcements.vw + 2, `${announcements.w}/${announcements.vw}`);

  await navigate(`${BASE}/wp-admin/admin.php?page=osh-sync`);
  const coordination = await evaluate("({ text: document.body.innerText, w: document.documentElement.scrollWidth, vw: window.innerWidth })");
  check('Operation Center پنل هماهنگی آگهی‌ها در کانال‌ها را نشان می‌دهد', !/Fatal error|Warning:/.test(coordination.text) && coordination.text.includes('هماهنگی آگهی‌ها در کانال‌ها') && coordination.text.includes('وضعیت هماهنگی') && coordination.text.includes('اقدام مجاز بعدی'), coordination.text.slice(0, 160));
  check('بدون اسکرول افقی در هماهنگی Operation Center', coordination.w <= coordination.vw + 2, `${coordination.w}/${coordination.vw}`);

  await navigate(`${BASE}/wp-admin/admin.php?page=osh-campaigns`);
  const jalaliCalendar = await evaluate(`(() => {
    const step = document.querySelector('[data-osh-step="3"]');
    if (step) step.click();
    const input = document.getElementById('start_jdate');
    const opener = document.querySelector('[data-osh-jalali-open="start_jdate"]');
    if (!input || !opener) return { found: false };
    opener.click();
    const wrap = input.closest('.osh-jalali');
    const pop = wrap ? wrap.querySelector('.osh-jalali-pop') : null;
    const visible = !!pop && !pop.hidden;
    const days = pop ? pop.querySelectorAll('.osh-jalali-day').length : 0;
    const day = pop ? pop.querySelector('.osh-jalali-day') : null;
    if (day) day.click();
    const picked = input.value;
    const closed = !!pop && pop.hidden;
    input.value = '۱۴۰۵/۱۰/۰۵';
    input.dispatchEvent(new Event('change', { bubbles: true }));
    const persianConverted = input.value;
    const persianValid = input.getAttribute('aria-invalid') !== 'true';
    input.value = '1404/12/30';
    input.dispatchEvent(new Event('change', { bubbles: true }));
    const invalidDay = input.getAttribute('aria-invalid') === 'true';
    input.value = '1405/10/05';
    input.dispatchEvent(new Event('change', { bubbles: true }));
    return { found: true, visible, days, picked, closed, persianConverted, persianValid, invalidDay };
  })()`);
  check('تقویم شمسی باز می‌شود، روز انتخاب می‌کند و ورود دستی فارسی و روز نامعتبر را بررسی می‌کند', jalaliCalendar.found && jalaliCalendar.visible && jalaliCalendar.days >= 29 && /^\d{4}\/\d{2}\/\d{2}$/.test(jalaliCalendar.picked || '') && jalaliCalendar.closed && jalaliCalendar.persianConverted === '1405/10/05' && jalaliCalendar.persianValid && jalaliCalendar.invalidDay, JSON.stringify(jalaliCalendar));

  // automation notification UI states real email action, history and transport disclaimer
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-automation`);
  const autoCollapsed = await evaluate("Array.from(document.querySelectorAll('details.osh-advanced')).every((d) => !d.open)");
  check('توضیح‌های طولانی اتوماسیون پیش‌فرض بسته است', autoCollapsed === true);
  await evaluate("document.querySelectorAll('details.osh-advanced').forEach((d) => { d.open = true; })");
  const automation = await evaluate("({ text: document.body.innerText, w: document.documentElement.scrollWidth, vw: window.innerWidth })");
  check('صفحه اتوماسیون اقدام ایمیل واقعی و تاریخچه را نشان می‌دهد', automation.text.includes('ایمیل هشدار') && automation.text.includes('آخرین اعلان‌های ایمیل') && automation.text.includes('تضمین رسیدن به صندوق ورودی نیست') && automation.text.includes('پذیرفته‌شده توسط انتقال‌دهنده ایمیل') && !/Fatal error|Warning:/.test(automation.text), automation.text.slice(0, 120));
  check('وضعیت تحویل تأییدشده بدون شاهد تحویل ادعا نمی‌شود', automation.text.includes('تحویل تأییدشده') && automation.text.includes('صف پایدار اعلان ایمیل ندارد') && !automation.text.includes('ارسال موفق'), automation.text.slice(0, 160));
  check('بدون اسکرول افقی در اتوماسیون', automation.w <= automation.vw + 2, `${automation.w}/${automation.vw}`);

  // channels page explains channel access test without claiming a test message was sent
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-channels`);
  const channels = await evaluate("({ text: document.body.innerText, w: document.documentElement.scrollWidth, vw: window.innerWidth })");
  check('صفحه کانال‌ها آزمایش اتصال و دسترسی کانال را شفاف توضیح می‌دهد', channels.text.includes('آزمایش اتصال و دسترسی کانال') && channels.text.includes('به معنی ارسال پیام آزمایشی نیست') && !/Fatal error|Warning:/.test(channels.text), channels.text.slice(0, 120));
  check('کانال‌ها انتخاب قالب، رفتار ناموجود و مسیر مدیریت قالب را نشان می‌دهد', channels.text.includes('قالب این پیام') && channels.text.includes('رفتار محصول ناموجود') && channels.text.includes('مدیریت قالب‌های انتشار') && channels.text.includes('پیش‌نمایش و بررسی آمادگی'), channels.text.slice(0, 160));
  check('بدون اسکرول افقی در کانال‌ها', channels.w <= channels.vw + 2, `${channels.w}/${channels.vw}`);
  check('ماتریس قابلیت و کانال‌های مسدود از صفحه کانال‌ها حذف شده', !channels.text.includes('قابلیت‌های واقعی کانال‌ها') && !channels.text.includes('کانال‌های برنامه‌ریزی‌شده') && !channels.text.includes('BLOCKED'), channels.text.slice(0, 160));

  // mobile layout
  await cdp.send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true });
  await navigate(`${BASE}/wp-admin/admin.php?page=omniseller-hub`);
  const mobile = await evaluate("({ w: document.documentElement.scrollWidth, vw: window.innerWidth, dir: (() => { const wrap = document.querySelector('.osh-wrap'); return wrap ? getComputedStyle(wrap).direction : ''; })() })");
  check('موبایل بدون اسکرول افقی', mobile.w <= mobile.vw + 2, `${mobile.w}/${mobile.vw}`);
  const mobileStats = await evaluate("(() => { const el = document.querySelector('.osh-stats'); return el ? getComputedStyle(el).gridTemplateColumns.trim().split(/\\s+/).length : 0; })()");
  check('کارت‌های آماری در موبایل دوستونه‌اند', mobileStats === 2, String(mobileStats));
  const design = await evaluate("(() => { const wrap = document.querySelector('.osh-wrap'); const logo = document.querySelector('.osh-logo-mark'); const stat = document.querySelector('.osh-stat'); const panel = document.querySelector('.osh-panel'); return { font: getComputedStyle(wrap).fontFamily, logo: logo ? getComputedStyle(logo).backgroundColor : 'missing', statBg: stat ? getComputedStyle(stat).backgroundImage : 'missing', radius: panel ? getComputedStyle(panel).borderRadius : 'missing' }; })()");
  check('سیستم طراحی اعمال شده', design.font.includes('Vazirmatn') && design.logo === 'rgb(14, 58, 79)' && design.statBg === 'none' && design.radius === '10px', JSON.stringify(design));
  check('جهت صفحه RTL است', mobile.dir === 'rtl', mobile.dir);
  await navigate(`${BASE}/wp-admin/admin.php?page=osh-pricing`);
  const mobileTable = await evaluate(`(() => {
    const td = document.querySelector('.osh-table td[data-label="اقدام"]');
    if (!td) return { found: false };
    const row = td.closest('tr');
    const rect = td.getBoundingClientRect();
    return { found: true, row: getComputedStyle(row).display, td: getComputedStyle(td).display, left: rect.left, right: rect.right, width: rect.width, vw: window.innerWidth };
  })()`);
  check('ستون اقدام جدول در موبایل قابل‌مشاهده است', mobileTable.found && mobileTable.row === 'block' && mobileTable.td === 'flex' && mobileTable.width > 0 && mobileTable.left >= -1 && mobileTable.right <= mobileTable.vw + 1, JSON.stringify(mobileTable));
  for (const [slug, title] of [['osh-publication', 'وضعیت محصولات در کانال‌ها'], ['osh-announcements', 'ساخت و انتشار اطلاعیه'], ['osh-sync', 'هماهنگی آگهی‌ها در کانال‌ها']]) {
    await navigate(`${BASE}/wp-admin/admin.php?page=${slug}`);
    const mobilePage = await evaluate("({ text: document.body.innerText, w: document.documentElement.scrollWidth, vw: window.innerWidth })");
    check(`موبایل بدون اسکرول افقی در صفحه ${slug}`, mobilePage.w <= mobilePage.vw + 2 && mobilePage.text.includes(title) && !/Fatal error|Warning:/.test(mobilePage.text), `${mobilePage.w}/${mobilePage.vw}`);
  }
  await cdp.send('Emulation.clearDeviceMetricsOverride');

  check('بدون خطای JavaScript', consoleErrors.length === 0, consoleErrors.slice(0, 3).join(' | '));
  check('بدون درخواست شبکه ناموفق', networkFailures.length === 0, networkFailures.slice(0, 3).join(' | '));

  const report = { base: BASE, passed, total: results.length, ok: passed === results.length, results, skipped, consoleErrors, networkFailures };
  console.log(JSON.stringify(report, null, 2));
  ws.close();
  process.exitCode = report.ok ? 0 : 1;
}

main()
  .catch((error) => {
    console.log(JSON.stringify({ ok: false, error: error.message, results, consoleErrors, networkFailures }, null, 2));
    process.exitCode = 1;
  })
  .finally(async () => {
    chrome.kill('SIGKILL');
    await sleep(200);
    fs.rmSync(profile, { recursive: true, force: true });
  });
