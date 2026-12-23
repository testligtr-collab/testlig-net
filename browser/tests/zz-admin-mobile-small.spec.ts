import { expect, test } from '@playwright/test';
import { assertLayout, installVideoAbort, login, manifest, watch } from './support';

test('390 px şube kartı, sekme şeridi ve tam genişlik filtre', async ({ page }) => {
  const data = manifest();
  installVideoAbort(page);
  await watch(page);
  await login(page, data.users.superadmin);
  await page.setViewportSize({ width: 390, height: 844 });
  await page.goto(data.paths.branches);

  const card = page.locator('.aui-table--stack tbody tr').first();
  await expect(card).toBeVisible();
  const cardBox = await card.boundingBox();
  expect(cardBox).not.toBeNull();
  expect(cardBox!.width).toBeLessThanOrEqual(390);
  expect(await card.locator('td').first().evaluate((node) => getComputedStyle(node).display)).toBe('block');
  await expect(card.getByRole('link', { name: 'İncele', exact: true })).toBeVisible();

  const tabs = page.locator('.card-header .aui-tabs').first();
  const tabMetrics = await tabs.evaluate((node) => {
    const links = [...node.querySelectorAll('.aui-tabs__link')];
    const tops = links.map((link) => Math.round(link.getBoundingClientRect().top));
    return {
      wrap: getComputedStyle(node).flexWrap,
      overflowX: getComputedStyle(node).overflowX,
      sameRow: tops.every((top) => top === tops[0]),
    };
  });
  expect(tabMetrics.wrap).toBe('nowrap');
  expect(tabMetrics.overflowX).toBe('auto');
  expect(tabMetrics.sameRow).toBe(true);

  const filter = page.locator('form[aria-label="Şube ve kampüsleri filtrele"]');
  const filterWidth = await filter.evaluate((node) => node.getBoundingClientRect().width);
  for (const control of [
    filter.locator('#branch-filter-q'),
    filter.getByRole('combobox', { name: 'Kurum' }),
    filter.getByRole('button', { name: 'Filtrele', exact: true }),
  ]) {
    const box = await control.boundingBox();
    expect(box).not.toBeNull();
    expect(box!.width).toBeGreaterThan(filterWidth * 0.85);
  }

  await page.goto(`${data.paths.branches}?q=olmayan-sube&institution=&kind=&status=active`);
  await expect(page.getByText('Filtrelere uygun kayıt bulunamadı.')).toBeVisible();
  const filtered = page.locator('form[aria-label="Şube ve kampüsleri filtrele"]');
  const filteredWidth = await filtered.evaluate((node) => node.getBoundingClientRect().width);
  const filteredButton = await filtered.getByRole('button', { name: 'Filtrele', exact: true }).boundingBox();
  expect(filteredButton).not.toBeNull();
  expect(filteredButton!.width).toBeGreaterThan(filteredWidth * 0.85);

  await assertLayout(page);
});
