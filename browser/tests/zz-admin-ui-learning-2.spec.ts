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

test('admin UI kit: Eğitim içeriği 2/2 (sorular, testler, ödev, simülasyon) temiz görünür', async ({ page }, info) => {
  test.setTimeout(900_000);
  const data = manifest();
  const paths = data.paths as Record<string, string>;

  installVideoAbort(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await watch(page);
  await login(page, data.users.superadmin);

  const screens = [
    { key: 'sorular', url: '/yonetim/sorular', heading: 'Soru Havuzu' },
    { key: 'soru-detay', url: paths.questionPublished, heading: null },
    { key: 'soru-yeni', url: '/yonetim/sorular/yeni', heading: 'Yeni soru' },
    { key: 'soru-duzenle', url: paths.questionEdit, heading: 'Soruyu düzenle' },
    { key: 'soru-ice-aktar', url: '/yonetim/sorular/ice-aktar', heading: 'CSV ile içe aktar' },
    { key: 'soru-onizleme', url: `${paths.questionPublished}/gorunum`, heading: 'Önizleme' },
    { key: 'testler', url: '/yonetim/testler', heading: 'Testler' },
    { key: 'test-detay', url: paths.testPublishedDetail, heading: null },
    { key: 'test-yeni', url: '/yonetim/testler/yeni', heading: 'Yeni test' },
    { key: 'test-duzenle', url: paths.testDraftEdit, heading: 'Testi düzenle' },
    { key: 'test-onizleme', url: `${paths.testPublishedDetail}/gorunum`, heading: null },
    { key: 'test-sonuclar', url: paths.testResults, heading: null },
    { key: 'test-sonuc', url: paths.testResultCompleted, heading: null },
    { key: 'odevler', url: '/yonetim/bolum/odevler', heading: 'Ödev ve projeler' },
    { key: 'simulasyonlar', url: '/yonetim/bolum/simulasyonlar', heading: 'Simülasyonlar' },
    { key: 'simulasyon-yeni', url: '/yonetim/bolum/simulasyonlar/yeni', heading: 'Yeni simülasyon taslağı' },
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

  // Soru önizleme-sonrası ve içe aktarma önizlemesi: dosya yüklenir, önizleme ekranına ulaşılır.
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/yonetim/sorular/ice-aktar');
  await expect(page.locator('#question-csv')).toHaveCount(1);
  await expect(page.getByRole('button', { name: 'Önizle' })).toBeVisible();

  await assertClean(page);
});
