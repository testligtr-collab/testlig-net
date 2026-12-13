import { expect, test, type Page, type TestInfo } from '@playwright/test';
import path from 'node:path';
import { assertClean, assertLayout, installVideoAbort, login, manifest, shot, watch } from './support';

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
  const text = await page.locator('.panel-content').innerText();
  for (const word of FORBIDDEN_VISIBLE_TEXT) {
    expect(text, `${label}: forbidden visible text "${word}"`).not.toContain(word);
  }
  await expect(page.locator('.panel-content .aui-crumb')).toHaveCount(0);
  await expect(page.locator('.panel-topbar nav.aui-crumb')).toBeVisible();
  await assertLayout(page);
}

async function fullPageShot(page: Page, info: TestInfo, name: string): Promise<void> {
  const file = path.join('artifacts', 'screenshots', name);
  await page.screenshot({ path: file, fullPage: true });
  await info.attach(name, { path: file, contentType: 'image/png' });
}

test('admin UI kit: Genel bakış ve Kişiler sayfaları temiz görünür', async ({ page }, info) => {
  test.setTimeout(420_000);
  const data = manifest();

  installVideoAbort(page);
  await page.emulateMedia({ reducedMotion: 'reduce' });
  await watch(page);
  await login(page, data.users.superadmin);

  const screens = [
    { key: 'genel-bakis', url: '/yonetim', heading: /^(Günaydın|İyi günler|İyi akşamlar)/ },
    { key: 'kullanicilar', url: '/yonetim/kullanicilar', heading: 'Kullanıcılar' },
    { key: 'kullanici-detay', url: data.paths.userDetail, heading: 'Kullanıcı detayı' },
    { key: 'ogretmenler', url: data.paths.teachers, heading: 'Öğretmenler' },
    { key: 'ogretmen-detay', url: data.paths.teacher, heading: 'Öğretmen detayı' },
    { key: 'ogretmen-basvurulari', url: data.paths.teacherApplications, heading: 'Öğretmen başvuruları' },
    { key: 'ogretmen-basvuru', url: data.paths.teacherApplication, heading: 'Öğretmen başvurusu' },
    { key: 'kurum-basvurulari', url: data.paths.institutionApplications, heading: 'Kurum başvuruları' },
    { key: 'kurum-basvuru', url: data.paths.institutionApplication, heading: 'Kurum başvurusu' },
    { key: 'rol-yetkileri', url: data.paths.modulePermissions, heading: 'Rol ve modül izinleri' },
    { key: 'rol-yetki', url: data.paths.modulePermission, heading: 'Modül izinleri' },
  ] as const;

  for (const viewport of VIEWPORTS) {
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    for (const screen of screens) {
      await page.goto(screen.url);
      await expect(page.getByRole('heading', { level: 1, name: screen.heading })).toBeVisible();
      await assertCleanPage(page, `${screen.key} ${viewport.name}`);
      await fullPageShot(page, info, `superadmin-admin-ui-people-${screen.key}-${viewport.name}.png`);
    }
  }

  await page.setViewportSize({ width: 1440, height: 900 });
  await shot(page, info, 'superadmin', 'admin-ui-people-final', '1440');
  await assertClean(page);
});
