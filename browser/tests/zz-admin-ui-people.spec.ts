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
    // Fixture slugs like br_pay_live_5034 must not trip the HTTP 503 page check.
    if (word === '503') {
      expect(text, `${label}: forbidden visible text "${word}"`).not.toMatch(/\b503\b/);
      continue;
    }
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
    { key: 'genel-bakis', url: '/yonetim', heading: 'Panel' },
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

  // Faz 1 incelemesi: sabit menü, marka bloğu, daralt düğmesi.
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.goto('/yonetim/kullanicilar');
  const brandName = page.locator('.admin-sidebar__brand .brand__name');
  const brandSub = page.locator('.admin-sidebar__brand .brand__sub');
  await expect(brandName).toHaveText('Testlig');
  await expect(brandSub).toHaveText('Yönetim paneli');
  const brand = await page.evaluate(() => {
    const mark = document.querySelector('.admin-sidebar__brand .brand__mark')?.getBoundingClientRect();
    const name = document.querySelector('.admin-sidebar__brand .brand__name')?.getBoundingClientRect();
    const sub = document.querySelector('.admin-sidebar__brand .brand__sub')?.getBoundingClientRect();
    const nameEl = document.querySelector('.admin-sidebar__brand .brand__name');
    const subEl = document.querySelector('.admin-sidebar__brand .brand__sub');
    return {
      markRight: mark?.right ?? 0,
      nameLeft: name?.left ?? 0,
      subLeft: sub?.left ?? 0,
      nameBottom: name?.bottom ?? 0,
      subTop: sub?.top ?? 0,
      nameColor: nameEl ? getComputedStyle(nameEl).color : '',
      subColor: subEl ? getComputedStyle(subEl).color : '',
    };
  });
  expect(brand.nameLeft).toBeGreaterThanOrEqual(brand.markRight);
  expect(Math.abs(brand.nameLeft - brand.subLeft)).toBeLessThanOrEqual(1);
  expect(brand.subTop).toBeGreaterThanOrEqual(brand.nameBottom - 1);
  expect(brand.nameColor).toBe('rgb(255, 255, 255)');
  expect(brand.subColor).toBe('rgb(140, 151, 181)');
  const collapse = page.locator('.admin-sidebar__collapse');
  await expect(collapse).toHaveAttribute('aria-label', /Kenar çubuğunu/);
  await expect(collapse.locator('svg')).toBeVisible();
  await page.evaluate(() => window.scrollTo(0, document.documentElement.scrollHeight));
  const stuck = await page.locator('#panel-sidebar').boundingBox();
  expect(stuck).not.toBeNull();
  expect(Math.abs(stuck!.y)).toBeLessThanOrEqual(1);
  // Tabler shell paints #panel-sidebar; legacy aui ::before column is disabled.
  const column = await page.evaluate(() => getComputedStyle(document.querySelector('#panel-sidebar')!).backgroundColor);
  expect(column).toBe('rgb(20, 33, 63)');
  await page.evaluate(() => window.scrollTo(0, 0));
  await fullPageShot(page, info, 'superadmin-admin-ui-people-menu-uzun-sayfa-1440.png');
  await page.locator('#panel-sidebar').screenshot({ path: path.join('artifacts', 'screenshots', 'superadmin-admin-ui-people-menu-marka-1440.png') });
  await shot(page, info, 'superadmin', 'admin-ui-people-final', '1440');
  await assertClean(page);
});
