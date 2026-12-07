import { expect, test, type Page, type TestInfo } from '@playwright/test';
import { assertClean, assertLayout, login, manifest, shot, watch } from './support';

const VIEWPORTS = [
  { name: '1280', width: 1280, height: 900 },
  { name: '390', width: 390, height: 844 },
] as const;

async function gotoOk(page: Page, path: string): Promise<void> {
  const response = await page.goto(path);
  expect(response?.status(), path).toBe(200);
}

async function openAdminSidebar(page: Page): Promise<void> {
  const sidebar = page.locator('#panel-sidebar');
  if (await sidebar.isVisible()) {
    return;
  }
  await page.getByRole('button', { name: 'Menü' }).click();
  await expect(sidebar).toBeVisible();
}

async function openHomeworkOverviewViaNav(page: Page): Promise<void> {
  await gotoOk(page, '/yonetim');
  await openAdminSidebar(page);
  const learning = page.locator('#panel-sidebar #nav-group-learning');
  if ((await learning.getAttribute('open')) === null) {
    await learning.locator('summary').click();
  }
  await page.locator('#panel-sidebar a[href="/yonetim/bolum/odevler"]').click();
  await expect(page).toHaveURL(/\/yonetim\/bolum\/odevler$/);
}

async function assertNoPrivateLeak(page: Page): Promise<void> {
  await expect(page.getByText('SECRET_BODY')).toHaveCount(0);
  await expect(page.getByText('SECRET_FEEDBACK')).toHaveCount(0);
  await expect(page.getByText('browser-student@example.test')).toHaveCount(0);
  await expect(page.getByText('Agacta kus gordum')).toHaveCount(0);
  await expect(page.getByText('Duzenli ve dogru bir calisma')).toHaveCount(0);
  await expect(page.locator('a[href*="/ogretmen/odevler/teslim/"]')).toHaveCount(0);
  await expect(page.locator('a[href*="/ogrenci/odevler/"]')).toHaveCount(0);
}

async function capture(page: Page, info: TestInfo, route: string, viewport: string): Promise<void> {
  await assertLayout(page);
  await assertClean(page);
  await assertNoPrivateLeak(page);
  await shot(page, info, 'admin-homework-overview', route, viewport);
}

test.describe('Admin homework overview', () => {
  test('superadmin opens Eğitim → Ödev ve projeler and reads seeded assignment totals', async ({ page }, info) => {
    const data = manifest();
    await watch(page);
    await login(page, data.users.superadmin);

    for (const viewport of VIEWPORTS) {
      await page.setViewportSize(viewport);
      await openHomeworkOverviewViaNav(page);
      await expect(page.getByRole('heading', { level: 1, name: 'Ödev ve projeler' })).toBeVisible();
      await expect(page.locator('[data-testid="admin-homework-overview"]')).toBeVisible();
      await expect(page.getByText('Henüz atanmış ödev yok.')).toHaveCount(0);
      await expect(page.locator('[data-testid="admin-homework-row"]').first()).toBeVisible();
      await expect(page.getByText(data.paths.studentHomeworkSubmittedTitle)).toBeVisible();
      await expect(page.getByText(data.paths.homeworkAssignedTitle)).toBeVisible();
      await expect(page.getByText(data.paths.evaluateTitle)).toBeVisible();

      const submittedRow = page.locator('[data-testid="admin-homework-row"]', {
        hasText: data.paths.studentHomeworkSubmittedTitle,
      });
      await expect(submittedRow.locator('[data-testid="admin-homework-submissions"]')).toHaveText('1');

      const assignedRow = page.locator('[data-testid="admin-homework-row"]', {
        hasText: data.paths.homeworkAssignedTitle,
      });
      await expect(assignedRow.locator('[data-testid="admin-homework-submissions"]')).toHaveText('0');

      const evaluateRow = page.locator('[data-testid="admin-homework-row"]', {
        hasText: data.paths.evaluateTitle,
      });
      // Three submitted recipients; the draft-only recipient is excluded.
      await expect(evaluateRow.locator('[data-testid="admin-homework-submissions"]')).toHaveText('3');
      await expect(evaluateRow.getByText('Odev Degerlendirme Sinifi')).toBeVisible();

      const wrap = page.locator('.admin-homework-overview .admin-table-wrap');
      await expect(wrap).toBeVisible();
      await expect(wrap).toHaveAttribute('tabindex', '0');
      const overflow = await page.evaluate(() => {
        const root = document.querySelector('.admin-homework-overview');
        if (!(root instanceof HTMLElement)) {
          return { ok: false as const };
        }

        return {
          ok: true as const,
          pageOverflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
        };
      });
      expect(overflow.ok).toBe(true);
      if (overflow.ok) {
        expect(overflow.pageOverflow).toBeLessThanOrEqual(1);
      }
      await capture(page, info, 'liste', viewport.name);
    }
  });

  test('teacher assigns, student submits, evaluation does not inflate admin totals', async ({ browser }, info) => {
    const data = manifest();
    const uniqueTitle = `Yonetim ozeti ${Date.now()}`;
    // Evaluate-slice accounts keep browser-teacher list counters stable; fresh contexts avoid CSRF clashes on /giris.

    const teacherCtx = await browser.newContext();
    const teacherPage = await teacherCtx.newPage();
    await watch(teacherPage);
    await login(teacherPage, data.users.evaluateTeacher);
    await gotoOk(teacherPage, data.paths.homeworkNew);
    await teacherPage.getByLabel('Ödev başlığı').fill(uniqueTitle);
    await teacherPage.getByLabel('Ödev açıklaması').fill('Yonetim paneli kabul zinciri icin sentetik odev.');
    const classroom = teacherPage.locator('#hw-classroom');
    const classroomValue = await classroom.locator('option', { hasText: 'Odev Degerlendirme Sinifi' }).getAttribute('value');
    expect(classroomValue).toBeTruthy();
    await classroom.selectOption(classroomValue!);
    await teacherPage.getByLabel('Son teslim tarihi').fill('2099-09-01');
    await teacherPage.getByLabel('Son teslim saati').fill('12:00');
    await teacherPage.getByRole('button', { name: 'Taslak kaydet' }).click();
    await expect(teacherPage).toHaveURL(/\/ogretmen\/odevler\/[0-9a-f-]{36}$/i);
    await expect(teacherPage.getByRole('heading', { level: 1, name: uniqueTitle })).toBeVisible();
    await teacherPage.getByRole('link', { name: 'Sınıfa ata' }).click();
    await teacherPage.getByLabel(/Bu ödevi sınıfa atamayı onaylıyorum/).check();
    await teacherPage.getByRole('button', { name: 'Atamayı onayla' }).click();
    await expect(teacherPage.locator('.hw-badge--assigned', { hasText: 'Atandı' })).toBeVisible();
    await teacherCtx.close();

    const studentCtx = await browser.newContext();
    const studentPage = await studentCtx.newPage();
    await watch(studentPage);
    await login(studentPage, data.users.evaluateStudentDraft);
    await gotoOk(studentPage, data.paths.studentHomeworkList);
    const studentItem = studentPage.locator('.shw-item', { hasText: uniqueTitle });
    await expect(studentItem).toBeVisible();
    await studentItem.getByRole('link').click();
    await expect(studentPage.getByRole('heading', { level: 1, name: uniqueTitle })).toBeVisible();
    await studentPage.locator('#shw-body').fill('Sentetik teslim SECRET_BODY_PLAY');
    await studentPage.getByRole('button', { name: 'Taslak kaydet' }).click();
    await studentPage.locator('input[name="confirm_submit"]').check();
    await studentPage.getByRole('button', { name: 'Ödevi gönder' }).click();
    await expect(studentPage.locator('#main-content header .shw-pill--submitted', { hasText: 'Gönderildi' })).toBeVisible();
    await studentCtx.close();

    const saCtx = await browser.newContext();
    const saPage = await saCtx.newPage();
    await watch(saPage);
    await login(saPage, data.users.superadmin);
    await gotoOk(saPage, '/yonetim/bolum/odevler');
    const row = saPage.locator('[data-testid="admin-homework-row"]', { hasText: uniqueTitle });
    await expect(row).toBeVisible();
    await expect(row.locator('[data-testid="admin-homework-submissions"]')).toHaveText('1');
    await expect(saPage.getByText('SECRET_BODY_PLAY')).toHaveCount(0);
    await capture(saPage, info, 'zincir', '1280');
    await saCtx.close();

    const reviewCtx = await browser.newContext();
    const reviewPage = await reviewCtx.newPage();
    await watch(reviewPage);
    await login(reviewPage, data.users.evaluateTeacher);
    await gotoOk(reviewPage, data.paths.homeworkList);
    await reviewPage.getByRole('link', { name: `İncele: ${uniqueTitle}` }).click();
    await reviewPage.getByRole('link', { name: /^İncele:/ }).first().click();
    await reviewPage.getByRole('radio', { name: 'İncelendi' }).check();
    await reviewPage.getByLabel('Geri bildirim').fill('Sentetik feedback SECRET_FEEDBACK_PLAY');
    await reviewPage.getByRole('button', { name: 'Kaydet', exact: true }).click();
    await expect(reviewPage.getByText('İncelendi').first()).toBeVisible();
    await reviewCtx.close();

    const saAfterCtx = await browser.newContext();
    const saAfter = await saAfterCtx.newPage();
    await watch(saAfter);
    await login(saAfter, data.users.superadmin);
    await gotoOk(saAfter, '/yonetim/bolum/odevler');
    const after = saAfter.locator('[data-testid="admin-homework-row"]', { hasText: uniqueTitle });
    await expect(after.locator('[data-testid="admin-homework-submissions"]')).toHaveText('1');
    await expect(saAfter.getByText('SECRET_FEEDBACK_PLAY')).toHaveCount(0);
    await saAfterCtx.close();
  });

  test('admin and teacher are denied while teacher and student keep their own routes', async ({ browser }) => {
    const data = manifest();

    const adminCtx = await browser.newContext();
    const adminPage = await adminCtx.newPage();
    await watch(adminPage);
    await login(adminPage, data.users.admin);
    const adminResponse = await adminPage.goto('/yonetim/bolum/odevler');
    expect(adminResponse?.status()).toBe(403);
    await adminCtx.close();

    const teacherCtx = await browser.newContext();
    const teacherPage = await teacherCtx.newPage();
    await watch(teacherPage);
    await login(teacherPage, data.users.teacher);
    const teacherAdmin = await teacherPage.goto('/yonetim/bolum/odevler');
    expect(teacherAdmin?.status()).toBe(403);
    await gotoOk(teacherPage, data.paths.homeworkList);
    await expect(teacherPage.getByRole('heading', { name: 'Ödevlerim' })).toBeVisible();
    await teacherCtx.close();

    const studentCtx = await browser.newContext();
    const studentPage = await studentCtx.newPage();
    await watch(studentPage);
    await login(studentPage, data.users.student);
    await gotoOk(studentPage, data.paths.studentHomeworkList);
    await expect(studentPage.getByRole('heading', { name: 'Ödevlerim' })).toBeVisible();
    await studentCtx.close();
  });

  test('anonymous request follows the login gate', async ({ page }) => {
    const response = await page.goto('/yonetim/bolum/odevler');
    expect(response?.status()).toBe(200);
    await expect(page).toHaveURL(/\/giris/);
  });
});
