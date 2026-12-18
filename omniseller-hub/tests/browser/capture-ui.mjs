#!/usr/bin/env node
/**
 * Captures admin UI screenshots for the Phase 9 UI review over CDP.
 *
 * Usage:
 *   ADMIN_USER=admin ADMIN_PASS=... node tests/browser/capture-ui.mjs <baseUrl> <outputDir> <prefix>
 *   Example prefix: before or after
 */
import { spawn } from 'node:child_process';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';

const BASE = (process.argv[2] || 'http://127.0.0.1:8097').replace(/\/$/, '');
const OUT = process.argv[3] || 'docs/ui-screenshots';
const PREFIX = process.argv[4] || 'ui';
const USER = process.env.ADMIN_USER || 'admin';
const PASS = process.env.ADMIN_PASS || '';
const CHROME = process.env.CHROME_BIN || 'chromium-browser';
const PORT = Number(process.env.CDP_PORT || 9334);
const profile = fs.mkdtempSync(path.join(os.tmpdir(), 'cdp-capture-'));

if (!PASS) {
  console.error('ADMIN_PASS is required');
  process.exit(2);
}

fs.mkdirSync(OUT, { recursive: true });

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
  }

  waitFor(method, timeoutMs = 60000) {
    return new Promise((resolve, reject) => {
      const timer = setTimeout(() => reject(new Error(`timeout waiting for ${method}`)), timeoutMs);
      const handler = (params) => {
        clearTimeout(timer);
        this.listeners.set(method, (this.listeners.get(method) || []).filter((h) => h !== handler));
        resolve(params);
      };
      this.on(method, handler);
    });
  }
}

async function evaluate(cdp, expression) {
  const result = await cdp.send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true, userGesture: true });
  if (result.exceptionDetails) throw new Error(result.exceptionDetails.text || 'evaluation failed');
  return result.result.value;
}

async function navigate(cdp, url) {
  const loaded = cdp.waitFor('Page.loadEventFired');
  await cdp.send('Page.navigate', { url });
  await loaded;
  await sleep(450);
}

async function capture(cdp, name) {
  const result = await cdp.send('Page.captureScreenshot', { format: 'png', captureBeyondViewport: false });
  const file = path.join(OUT, `${PREFIX}-${name}.png`);
  fs.writeFileSync(file, Buffer.from(result.data, 'base64'));
  console.log(file);
}

async function main() {
  await waitForDevtools();
  const created = await (await fetch(`http://127.0.0.1:${PORT}/json/new?about:blank`, { method: 'PUT' })).json();
  const ws = new WebSocket(created.webSocketDebuggerUrl);
  await new Promise((resolve, reject) => {
    ws.addEventListener('open', resolve, { once: true });
    ws.addEventListener('error', reject, { once: true });
  });
  const cdp = new Cdp(ws);
  await cdp.send('Page.enable');
  await cdp.send('Runtime.enable');
  await cdp.send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });

  await navigate(cdp, `${BASE}/wp-login.php`);
  const loginLoaded = cdp.waitFor('Page.loadEventFired');
  await evaluate(cdp, `(() => {
    document.querySelector('#user_login').value = ${JSON.stringify(USER)};
    document.querySelector('#user_pass').value = ${JSON.stringify(PASS)};
    document.querySelector('#wp-submit').click();
    return true;
  })()`);
  await loginLoaded;
  await sleep(600);

  const shots = [
    ['dashboard', 'admin.php?page=omniseller-hub'],
    ['pricing', 'admin.php?page=osh-pricing'],
    ['sync', 'admin.php?page=osh-sync'],
    ['reports', 'admin.php?page=osh-reports']
  ];
  for (const [name, route] of shots) {
    await navigate(cdp, `${BASE}/wp-admin/${route}`);
    await capture(cdp, `desktop-${name}`);
  }

  await cdp.send('Emulation.setDeviceMetricsOverride', { width: 390, height: 844, deviceScaleFactor: 1, mobile: true });
  await navigate(cdp, `${BASE}/wp-admin/admin.php?page=osh-pricing`);
  await capture(cdp, 'mobile-pricing');

  await cdp.send('Emulation.setDeviceMetricsOverride', { width: 1280, height: 900, deviceScaleFactor: 1, mobile: false });
  await cdp.send('Emulation.setEmulatedMedia', { features: [{ name: 'prefers-color-scheme', value: 'dark' }] });
  await navigate(cdp, `${BASE}/wp-admin/admin.php?page=omniseller-hub`);
  await capture(cdp, 'dark-dashboard');

  ws.close();
}

main()
  .catch((error) => {
    console.error(error.message);
    process.exitCode = 1;
  })
  .finally(async () => {
    chrome.kill('SIGKILL');
    await sleep(200);
    fs.rmSync(profile, { recursive: true, force: true });
  });
