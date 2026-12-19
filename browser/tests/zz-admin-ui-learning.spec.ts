import { expect, test, type Page, type TestInfo } from '@playwright/test';
import path from 'node:path';
import { assertClean, assertLayout, installVideoAbort, login, manifest, watch } from './support';

const VIEWPORTS = [
  { name: '1440', width: 1440, height: 900 },
  { name: '390', width: 390, height: 844 },
] as const;

const FORBIDDEN_VISIBLE_TEXT = [
  'salt okunur',
  'envanter',
  'kayıt durumu',
  'platform kapsamı',
  'kod varsayılanı',
  'sürüm 0',
  'UTC',
  '503',
  'migration',
  'yer tutucu',
  'bu ekranda yoktur',
  'depoya bağlanmaz',
];

async function assertCleanPage(page: Page, label: string): Promise<void> {
  const overflow = await page.evaluate(() => {
    const doc = document.documentElement;
    return { scroll: Math.max(doc.scrollWidth, document.body.scrollWidth), client: doc.clientWidth };
  });
  expect(overflow.scroll, `${label}: horizontal overflow`).toBeLessThanOrEqual(overflow.client + 1);
  // Kısa referanslar (8 onaltılı karakter) rastgele "503" gibi diziler içerebilir; metin denetiminden çıkar.
  const text = (await page.locator('.panel-content').innerText()).replace(/\b[0-9a-f]{8}\b/gi, '');
  for (const word of FORBIDDEN_VISIBLE_TEXT) {
    // Soru kimlikleri 503 dizisini içerebilir; HTTP 503 sayfası ayrı bir sözcük olarak görünür.
    if (word === '503') {
      expect(text, `${label}: forbidden visible text "${word}"`).not.toMatch(/\b503\b/);
      continue;
    }
    expect(text, `${label}: forbidden visible text "${word}"`).not.toContain(word);
  }
  await expect(page.locator('.panel-content .aui-crumb')).toHaveCount(0);
  await expect(page.locator('.panel-topbar nav.aui-crumb')).toBeVisible();
  expect(await page.locator('.panel-content .aui-btn--create').count(), `${label}: create buttons`).toBeLessThanOrEqual(1);
  await assertLayout(page);
}

async function fullPageShot(page: Page, info: TestInfo, name: string): Promise<void> {
  const file = path.join('artifacts', 'screenshots', name);
  await page.screenshot({ path: file, fullPage: true });
  await info.attach(name, { path: file, contentType: 'image/png' });
}

test('admin UI kit: Eğitim içeriği sayfaları (müfredat, katalog, öğrenme içerikleri) temiz görünür', async ({ page }, info) => {
  test.setTimeout(900_000);
  const data = manifest();
  const paths = data.paths as Record<string, string>;

  installVideoAbort(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await watch(page);
  await login(page, data.users.superadmin);

  const screens = [
    { key: 'programlar', url: paths.curriculum, heading: 'Müfredat Yönetimi' },
    { key: 'program-yeni', url: paths.curriculumNew, heading: 'Yeni program' },
    { key: 'program-detay', url: paths.curriculumProgram, heading: 'Tarayici programi' },
    { key: 'katalog', url: '/yonetim/mufredat', heading: 'Müfredat kataloğu' },
    { key: 'katalog-ders-yeni', url: '/yonetim/mufredat/ders/yeni', heading: 'Yeni ders' },
    { key: 'icerikler', url: '/yonetim/icerikler', heading: 'Öğrenme İçerikleri' },
    { key: 'icerik-yeni', url: '/yonetim/icerikler/yeni', heading: 'Yeni öğrenme içeriği' },
    { key: 'konu-alani-yeni', url: '/yonetim/icerikler/konu-alani/yeni', heading: 'Yeni konu alanı' },
    { key: 'icerik-taslak', url: paths.draftDetail, heading: null },
    { key: 'icerik-inceleme', url: paths.reviewDetail, heading: null },
    { key: 'icerik-yayinda', url: paths.publishedDetail, heading: null },
    { key: 'icerik-surum', url: paths.revision, heading: null },
    { key: 'icerik-onizleme', url: `${paths.revision}/taslak-gorunum`, heading: null },
  ] as const;

  for (const viewport of VIEWPORTS) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    for (const screen of screens) {
      expect(screen.url, `${screen.key}: manifest url`).toBeTruthy();
      await page.goto(screen.url);
      if (screen.heading) {
        await expect(page.getByRole('heading', { level: 1, name: screen.heading })).toBeVisible();
      } else {
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
      }
      await assertCleanPage(page, `${screen.key} ${viewport.name}`);
      await fullPageShot(page, info, `superadmin-admin-ui-learning-${screen.key}-${viewport.name}.png`);
    }
  }

  // Katalog zinciri: ders, ünite ve konu sayfaları, listede bulunan ilk kayıttan açılır.
  for (const viewport of VIEWPORTS) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    await page.goto('/yonetim/mufredat');
    const subjectLink = page.getByRole('link', { name: /^Detay/ }).first();
    await expect(subjectLink).toBeVisible();
    await subjectLink.click();
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await assertCleanPage(page, `katalog-ders ${viewport.name}`);
    await fullPageShot(page, info, `superadmin-admin-ui-learning-katalog-ders-${viewport.name}.png`);

    const subjectUrl = page.url();
    const unitLink = page.locator('.panel-content table a[href*="/yonetim/mufredat/unite/"]').first();
    if (await unitLink.count()) {
      await unitLink.click();
      await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
      await assertCleanPage(page, `katalog-unite ${viewport.name}`);
      await fullPageShot(page, info, `superadmin-admin-ui-learning-katalog-unite-${viewport.name}.png`);
      const topicLink = page.locator('.panel-content table a[href*="/yonetim/mufredat/konu/"]:not([href$="/duzenle"])').first();
      if (await topicLink.count()) {
        await topicLink.click();
        await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
        await assertCleanPage(page, `katalog-konu ${viewport.name}`);
        await fullPageShot(page, info, `superadmin-admin-ui-learning-katalog-konu-${viewport.name}.png`);
      }
    }

    await page.goto(`${subjectUrl}/duzenle`);
    await expect(page.getByRole('heading', { level: 1 })).toBeVisible();
    await assertCleanPage(page, `katalog-ders-duzenle ${viewport.name}`);
    await fullPageShot(page, info, `superadmin-admin-ui-learning-katalog-ders-duzenle-${viewport.name}.png`);
  }

  // Sürüm düzenleyici: alan adları ve JS bağlantıları korunur.
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(paths.revision);
  await expect(page.locator('form#revision-save-form[data-controller="dirty-form"]')).toHaveCount(1);
  await expect(page.locator('#revision-save-form input[name="_token"]')).toHaveCount(1);
  await expect(page.locator('#revision-save-form textarea[name="blocks[0][text]"]')).toBeVisible();
  await expect(page.locator('#pdf-file')).toHaveCount(1);
  await expect(page.locator('#pdf-file-meta')).toHaveCount(1);
  await expect(page.locator('form[data-controller="pdf-meta"]')).toHaveCount(1);
  await expect(page.getByRole('button', { name: 'Kaydet' })).toBeVisible();

  // Program ağacı: açılır düğümler klavyeyle çalışır.
  await page.goto(paths.curriculumProgram);
  const unit = page.getByRole('button', { name: /Tarayici unite/ });
  await unit.focus();
  await page.keyboard.press('Enter');
  await expect(page.getByRole('button', { name: /Tarayici konu/ })).toBeVisible();
  await fullPageShot(page, info, 'superadmin-admin-ui-learning-program-agac-1440.png');

  await assertClean(page);
});
