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
    // Kayıt kimlikleri 503 dizisini içerebilir; HTTP 503 sayfası ayrı bir sözcük olarak görünür.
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

test('admin UI kit: Kurumlar, Şubeler, Akademik yıllar ve Sınıflar sayfaları temiz görünür', async ({ page }, info) => {
  test.setTimeout(600_000);
  const data = manifest();
  const paths = data.paths as Record<string, string>;

  installVideoAbort(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await watch(page);
  await login(page, data.users.superadmin);

  const screens = [
    { key: 'kurumlar', url: paths.institutions, heading: 'Kurumlar' },
    { key: 'kurum-yeni', url: paths.institutionNew, heading: 'Yeni kurum' },
    { key: 'kurum-detay', url: paths.institution, heading: 'Kurum detayı' },
    { key: 'kurum-uyeler', url: `${paths.institution}/uyeler`, heading: 'Üyeler' },
    { key: 'subeler', url: paths.branches, heading: 'Şube ve kampüsler' },
    { key: 'sube-yeni', url: paths.branchNew, heading: 'Yeni şube / kampüs' },
    { key: 'sube-detay', url: paths.branch, heading: 'Şube detayı' },
    { key: 'akademik-yillar', url: paths.academicYears, heading: 'Akademik yıllar' },
    { key: 'akademik-yil-yeni', url: paths.academicYearNew, heading: 'Yeni akademik yıl' },
    { key: 'akademik-yil-detay', url: paths.academicYear, heading: 'Akademik yıl detayı' },
    { key: 'siniflar', url: paths.classrooms, heading: 'Sınıflar' },
    { key: 'sinif-yeni', url: paths.classroomNew, heading: 'Yeni sınıf' },
    { key: 'sinif-detay', url: paths.classroom, heading: 'Sınıf detayı' },
  ] as const;

  for (const viewport of VIEWPORTS) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    for (const screen of screens) {
      expect(screen.url, `${screen.key}: manifest url`).toBeTruthy();
      await page.goto(screen.url);
      await expect(page.getByRole('heading', { level: 1, name: screen.heading })).toBeVisible();
      await assertCleanPage(page, `${screen.key} ${viewport.name}`);
      await fullPageShot(page, info, `superadmin-admin-ui-institutions-${screen.key}-${viewport.name}.png`);
    }
  }

  // Üyelik işlemleri: açılır kutular çalışır ve form alanları adlarını korur.
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto(`${paths.institution}/uyeler`);
  const roleSummary = page.locator('details.aui-action > summary', { hasText: 'Rol' }).first();
  if (await roleSummary.count()) {
    await roleSummary.click();
    const form = page.locator('details.aui-action[open] form').first();
    await expect(form.locator('input[name="admin_membership_role[_token]"]')).toHaveCount(1);
    await expect(form.locator('select[name="admin_membership_role[role]"]')).toBeVisible();
    await expect(form.getByRole('button', { name: 'Kaydet' })).toBeVisible();
    await fullPageShot(page, info, 'superadmin-admin-ui-institutions-kurum-uyeler-islem-1440.png');
  }
  await assertClean(page);
});
