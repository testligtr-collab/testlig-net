import { chromium } from '@playwright/test';
import fs from 'node:fs';
import path from 'node:path';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const root = path.resolve(__dirname, '..', '..');
const anaRef = path.resolve('C:/xampp/htdocs/testlig-net/.cursor/tasks/ref/tabler-sonra');
const localRef = path.resolve(root, 'ref/tabler-sonra');
const designDir = path.resolve(root, 'ref/tabler-sablon');
const anaDesign = path.resolve('C:/xampp/htdocs/testlig-net/.cursor/tasks/ref/tabler-sablon');
const baseURL = process.env.BROWSER_BASE_URL ?? 'http://127.0.0.1:8094';
const manifestPath = process.env.BROWSER_MANIFEST ?? path.join(root, 'var', 'browser-acceptance.json');
const data = JSON.parse(fs.readFileSync(manifestPath, 'utf8'));
const require = createRequire(import.meta.url);
const sharp = require('sharp');

for (const dir of [anaRef, localRef]) {
  fs.mkdirSync(dir, { recursive: true });
}

function designPath(name) {
  return [designDir, anaDesign].map((dir) => path.join(dir, name)).find((p) => fs.existsSync(p));
}

function writeBoth(name, buf) {
  fs.writeFileSync(path.join(anaRef, name), buf);
  fs.writeFileSync(path.join(localRef, name), buf);
}

async function login(page, email) {
  await page.goto('/giris', { waitUntil: 'domcontentloaded', timeout: 60_000 });
  await page.getByLabel('E-posta').fill(email);
  await page.getByLabel('Parola', { exact: true }).fill(data.password);
  await page.locator('form').first().evaluate((form) => form.requestSubmit());
  await page.waitForURL((url) => !url.pathname.endsWith('/giris'), { timeout: 90_000 });
}

async function shotApp(page, name, width, height) {
  await page.setViewportSize({ width, height });
  await page.waitForTimeout(500);
  const buf = await page.screenshot({ fullPage: true, type: 'png' });
  writeBoth(`${name}-${width}.png`, buf);
  return buf;
}

/** Load approved design WebP/PNG and optionally crop left/right half. */
async function loadDesignCrop(fileName, half = null) {
  const src = designPath(fileName);
  if (!src) {
    throw new Error(`Missing design image ${fileName}`);
  }
  const meta = await sharp(src).metadata();
  const width = meta.width ?? 1;
  const height = meta.height ?? 1;
  let pipeline = sharp(src);
  if (half === 'left') {
    pipeline = pipeline.extract({ left: 0, top: 0, width: Math.floor(width / 2), height });
  } else if (half === 'right') {
    const left = Math.floor(width / 2);
    pipeline = pipeline.extract({ left, top: 0, width: width - left, height });
  }
  return pipeline.png().toBuffer();
}

async function sideBySide(leftBuf, rightBuf, outName, labels = ['Tasarım', 'Uygulama']) {
  const leftMeta = await sharp(leftBuf).metadata();
  const rightMeta = await sharp(rightBuf).metadata();
  const targetH = Math.max(leftMeta.height ?? 1, rightMeta.height ?? 1, 900);
  const leftResized = await sharp(leftBuf)
    .resize({ height: targetH, fit: 'contain', background: '#ffffff' })
    .png()
    .toBuffer();
  const rightResized = await sharp(rightBuf)
    .resize({ height: targetH, fit: 'contain', background: '#ffffff' })
    .png()
    .toBuffer();
  const lm = await sharp(leftResized).metadata();
  const rm = await sharp(rightResized).metadata();
  const gap = 24;
  const labelH = 36;
  const width = (lm.width ?? 1) + (rm.width ?? 1) + gap + 32;
  const height = targetH + labelH + 24;
  const labelSvg = (text, w) => Buffer.from(
    `<svg width="${w}" height="${labelH}" xmlns="http://www.w3.org/2000/svg">
      <text x="8" y="24" font-family="Segoe UI, Arial, sans-serif" font-size="16" font-weight="700" fill="#1d273b">${text}</text>
    </svg>`,
  );
  const collage = await sharp({
    create: { width, height, channels: 3, background: '#eef1f6' },
  })
    .composite([
      { input: await sharp(labelSvg(labels[0], lm.width ?? 1)).png().toBuffer(), left: 16, top: 8 },
      { input: await sharp(labelSvg(labels[1], rm.width ?? 1)).png().toBuffer(), left: 16 + (lm.width ?? 1) + gap, top: 8 },
      { input: leftResized, left: 16, top: labelH + 8 },
      { input: rightResized, left: 16 + (lm.width ?? 1) + gap, top: labelH + 8 },
    ])
    .png()
    .toBuffer();
  writeBoth(outName, collage);
  const meta = await sharp(collage).metadata();
  console.log(outName, `${meta.width}x${meta.height}`);
}

const browser = await chromium.launch({ headless: true });
const context = await browser.newContext({ baseURL });
const page = await context.newPage();

await login(page, data.users.superadmin);

await page.goto('/yonetim');
const panel1440 = await shotApp(page, '1-panel', 1440, 1060);
await shotApp(page, '1-panel', 390, 844);

await page.goto('/yonetim/sorular');
const soru1440 = await shotApp(page, '2-soru-havuzu', 1440, 1130);
await shotApp(page, '2-soru-havuzu', 390, 844);

const editPath = data.paths.questionEdit ?? '/yonetim/sorular/yeni';
await page.goto(editPath);
const form1440 = await shotApp(page, '3-soru-duzenle', 1440, 1300);
await shotApp(page, '3-soru-duzenle', 390, 844);

for (const [href, name] of [
  ['/yonetim/kullanicilar', 'extra-kullanicilar'],
  ['/yonetim/kurumlar', 'extra-kurumlar'],
  ['/yonetim/icerikler', 'extra-icerikler-sa'],
  ['/yonetim/haberler', 'extra-haberler'],
]) {
  await page.goto(href);
  await shotApp(page, name, 1440, 900);
}

await context.close();

const teacher = await browser.newContext({ baseURL });
const tpage = await teacher.newPage();
await login(tpage, data.users.teacher);
await tpage.goto('/yonetim/icerikler');
await shotApp(tpage, 'teacher-icerikler', 1440, 900);
await teacher.close();

// Claude review: use approved design PNGs (WebP), cropped — left = design, right = app.
const designPanel = await loadDesignCrop('1-2-panel-ve-soru-havuzu.png', 'left');
const designSoru = await loadDesignCrop('1-2-panel-ve-soru-havuzu.png', 'right');
const designForm = await loadDesignCrop('3-soru-duzenle.png');

await sideBySide(designPanel, panel1440, '1-panel-karsilastirma.png');
await sideBySide(designSoru, soru1440, '2-soru-havuzu-karsilastirma.png');
await sideBySide(designForm, form1440, '3-soru-duzenle-karsilastirma.png');

await browser.close();
console.log('done');
