#!/usr/bin/env node

import { createRequire } from 'node:module';
import { existsSync, mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const root = path.dirname(path.dirname(fileURLToPath(import.meta.url)));
const imagesDir = path.join(root, 'Docs', 'images');
const originalsDir = path.join(imagesDir, 'originales');
const devEnvPath = path.join(root, 'docker', 'dev', '.env');

function loadDependencies() {
  const candidates = [
    path.join(root, 'package.json'),
    path.join(root, 'docker/dev/containers_datas/node_modules/screenshots-deps.js'),
  ];
  for (const candidate of candidates) {
    try {
      const require = createRequire(candidate);
      const { chromium } = require('playwright-core');
      const sharp = require('sharp');
      if (typeof chromium?.launch === 'function' && typeof sharp === 'function') {
        return { chromium, sharp };
      }
    } catch {
      // On essaie le chemin suivant.
    }
  }
  throw new Error(
    'Dépendances introuvables. Lancez ./docker/dev/start.sh (ou npm ci) avant les captures.',
  );
}

function readEnvValue(file, key) {
  if (!existsSync(file)) {
    return '';
  }
  for (const line of readFileSync(file, 'utf8').split(/\r?\n/)) {
    if (!line.startsWith(key + '=')) {
      continue;
    }
    let value = line.slice(key.length + 1).trim();
    if (
      (value.startsWith('"') && value.endsWith('"'))
      || (value.startsWith("'") && value.endsWith("'"))
    ) {
      value = value.slice(1, -1);
    }
    return value;
  }
  return '';
}

function findBrowserPath(chromium) {
  const candidates = [];
  if (process.env.WM_SCREENSHOT_BROWSER) {
    candidates.push(process.env.WM_SCREENSHOT_BROWSER);
  }
  try {
    const bundled = chromium.executablePath();
    if (bundled) {
      candidates.push(bundled);
    }
  } catch {
    // Aucun Chromium fourni par Playwright.
  }
  candidates.push(
    '/usr/bin/brave-browser',
    '/usr/bin/google-chrome',
    '/usr/bin/google-chrome-stable',
    '/usr/bin/chromium',
    '/usr/bin/chromium-browser',
    '/snap/bin/chromium',
    '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome',
    '/Applications/Chromium.app/Contents/MacOS/Chromium',
    '/Applications/Brave Browser.app/Contents/MacOS/Brave Browser',
    'C:\\Program Files\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files (x86)\\Google\\Chrome\\Application\\chrome.exe',
    'C:\\Program Files\\BraveSoftware\\Brave-Browser\\Application\\brave.exe',
  );
  for (const candidate of candidates) {
    if (existsSync(candidate)) {
      return candidate;
    }
  }
  throw new Error(
    'Aucun Chromium/Chrome/Brave trouvé. Définissez WM_SCREENSHOT_BROWSER avec le chemin du navigateur.',
  );
}

const { chromium, sharp } = loadDependencies();
const password = process.env.WM_DEV_ADMIN_PASSWORD
  || readEnvValue(devEnvPath, 'WM_DEV_ADMIN_PASSWORD');
const username = process.env.WM_SCREENSHOT_USERNAME || 'admin';
const baseUrl = (process.env.WM_SCREENSHOT_BASE_URL || 'http://localhost:9000/manager')
  .replace(/\/+$/, '');
const mailpitUrl = (process.env.WM_SCREENSHOT_MAILPIT_URL || 'http://127.0.0.1:9002')
  .replace(/\/+$/, '');

if (!password) {
  throw new Error(
    'Mot de passe admin introuvable. Définissez WM_DEV_ADMIN_PASSWORD ou lancez ./docker/dev/start.sh.',
  );
}

async function mailIds() {
  const response = await fetch(mailpitUrl + '/api/v1/messages');
  const payload = await response.json();
  return new Set((payload.messages || []).map((message) => message.ID));
}

async function waitForTwoFactorCode(before) {
  const deadline = Date.now() + 20000;
  while (Date.now() < deadline) {
    const response = await fetch(mailpitUrl + '/api/v1/messages');
    const payload = await response.json();
    for (const message of payload.messages || []) {
      if (before.has(message.ID)) {
        continue;
      }
      const detailResponse = await fetch(
        mailpitUrl + '/api/v1/message/' + encodeURIComponent(message.ID),
      );
      const detail = await detailResponse.json();
      const text = `${detail.Text || ''} ${detail.HTML || ''}`.replace(/<[^>]*>/g, ' ');
      const match = text.match(/code de connexion[^0-9]{0,80}([0-9]{6})/i);
      if (match) {
        return match[1];
      }
    }
    await new Promise((resolve) => setTimeout(resolve, 500));
  }
  throw new Error('Code 2FA introuvable dans Mailpit.');
}

async function main() {
  mkdirSync(originalsDir, { recursive: true });

  const browser = await chromium.launch({
    executablePath: findBrowserPath(chromium),
    headless: true,
    args: [
      '--no-sandbox',
      '--disable-dev-shm-usage',
      '--disable-extensions',
      '--disable-component-extensions-with-background-pages',
      '--no-first-run',
      '--no-default-browser-check',
    ],
  });
  try {
    const context = await browser.newContext({
      viewport: { width: 1296, height: 1200 },
      deviceScaleFactor: 1,
      locale: 'fr-FR',
      timezoneId: 'Europe/Paris',
      colorScheme: 'light',
    });
    const page = await context.newPage();
    page.setDefaultTimeout(15000);

    async function clearToasts() {
      await page.evaluate(() => {
        document.querySelectorAll('.wm-toast__close').forEach((button) => button.click());
      });
      await page.waitForTimeout(250);
    }

    async function capture(name, height = 1200, prepare = null) {
      await clearToasts();
      await page.evaluate(() => document.fonts.ready);
      const currentViewport = page.viewportSize();
      const resized = currentViewport !== null && currentViewport.height !== height;
      if (resized) {
        await page.setViewportSize({ width: currentViewport.width, height });
        await page.waitForTimeout(300);
      }
      if (prepare) {
        await prepare();
      }
      const buffer = await page.screenshot({
        type: 'png',
        fullPage: false,
        animations: 'disabled',
      });
      if (resized) {
        await page.setViewportSize(currentViewport);
        await page.waitForTimeout(250);
      }
      writeFileSync(path.join(originalsDir, name + '.png'), buffer);
      await sharp(buffer)
        .webp({ quality: 50, effort: 6, smartSubsample: true })
        .toFile(path.join(imagesDir, name + '.webp'));
      console.log('Capture : Docs/images/' + name + '.webp');
    }

    const beforeMessages = await mailIds();
    await page.goto(baseUrl + '/', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('#login-username');
    await page.fill('#login-username', username);
    await page.fill('#login-password', password);
    await page.getByRole('button', { name: 'Se connecter' }).click();
    await page.waitForSelector('#two-factor-code, .dashboard-install', { timeout: 20000 });

    if (await page.locator('#two-factor-code').count()) {
      const code = await waitForTwoFactorCode(beforeMessages);
      await page.fill('#two-factor-code', code);
      await page.getByRole('button', { name: 'Vérifier' }).click();
      await page.waitForSelector('.dashboard-install', { timeout: 20000 });
    }
    await page.waitForTimeout(1500);
    await capture('dashboard1');

    await page.goto(baseUrl + '/files', { waitUntil: 'domcontentloaded' });
    await page.waitForSelector('.file-card', { timeout: 20000 });
    const hidden = page.locator('label', { hasText: 'Cachés' }).locator('input[type="checkbox"]');
    if (!(await hidden.isChecked())) {
      await hidden.check();
      await page.waitForSelector('.file-card[title=".htaccess"]', { timeout: 15000 });
    }
    await page.waitForTimeout(800);
    // Fenêtre un peu moins haute pour cette capture.
    await capture('files1', 800);

    await page.locator('.file-card[title="index.php"]').click();
    await page.locator('.file-card[title=".htaccess"]').click({ modifiers: ['Control'] });
    await page.getByRole('button', { name: 'Modifier' }).click();
    await page.waitForSelector('.editor-window');
    await page.waitForSelector('.editor-code');
    await page.locator('.editor-tab', { hasText: 'index.php' }).click();
    await page.waitForTimeout(1200);
    // Fenêtre moins haute pour cette capture.
    await capture('files2', 840, async () => {
      const handle = page.locator('.editor-resize-handle--s');
      const box = await handle.boundingBox();
      if (!box) {
        return;
      }
      const x = box.x + box.width / 2;
      const y = box.y + box.height / 2;
      await page.mouse.move(x, y);
      await page.mouse.down();
      await page.mouse.move(x, y - 110, { steps: 10 });
      await page.mouse.up();
      await page.waitForTimeout(400);
    });

    await page.goto(baseUrl + '/backups', { waitUntil: 'domcontentloaded' });
    await page.getByRole('heading', { name: 'Archives du site' }).waitFor();
    await page.waitForTimeout(1200);
    await capture('backups1');

    await page.goto(baseUrl + '/restore', { waitUntil: 'domcontentloaded' });
    await page.getByRole('heading', { name: 'Restaurer une archive' }).waitFor();
    await page.waitForTimeout(1200);
    await capture('restauration1');

    await page.goto(baseUrl + '/account', { waitUntil: 'domcontentloaded' });
    await page.getByRole('heading', { name: 'Mon compte' }).waitFor();
    await page.waitForTimeout(800);
    await capture('mon_compte1');
  } finally {
    await browser.close();
  }
}

try {
  await main();
} catch (error) {
  console.error(
    'Erreur : ' + (error instanceof Error ? error.message : String(error)),
  );
  process.exitCode = 1;
}
