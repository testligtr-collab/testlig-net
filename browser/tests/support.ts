import { expect, type Page, type TestInfo } from '@playwright/test';
import { readFileSync } from 'node:fs';
import path from 'node:path';

export const VIDEO_HOSTS = ['https://www.youtube-nocookie.com', 'https://player.vimeo.com'];
export const VIEWPORTS = [
  { name: '360', width: 360, height: 800 },
  { name: '768', width: 768, height: 1024 },
  { name: '1280', width: 1280, height: 900 },
] as const;

/**
 * Fake / broken home-page copy. Unicode-aware so Turkish words like "alınan"
 * are not treated as the token "NaN" (JS \\b is ASCII-only).
 * NaN / undefined / null are case-sensitive; phrase matches use /iu separately.
 */
const HOME_PLACEHOLDER_TOKEN = /(?<![\p{L}\p{N}_])(NaN|undefined|null)(?![\p{L}\p{N}_])/u;
const HOME_PLACEHOLDER_PHRASE = /lorem ipsum|örnek veri|%--/iu;

export function matchesHomePlaceholder(text: string): boolean {
  HOME_PLACEHOLDER_TOKEN.lastIndex = 0;
  HOME_PLACEHOLDER_PHRASE.lastIndex = 0;

  return HOME_PLACEHOLDER_TOKEN.test(text) || HOME_PLACEHOLDER_PHRASE.test(text);
}

type Manifest = {
  password: string;
  users: Record<string, string>;
  paths: {
    topic: string;
    publicCatalog: string;
    publicGrade: string;
    publicSubject: string;
    publicUnit: string;
    publicDraft: string;
    testCode: string;
    revision: string;
    reviewDetail: string;
    confirmDetail: string;
    questionEdit: string;
    questionReview: string;
    questionPublished: string;
    questionSubjectCode: string;
    questionOutcomeCode: string;
    classroomName: string;
    contentTitle: string;
    interactiveGame: string;
    testTitle: string;
    testPublishedDetail: string;
    testPreview: string;
    testResults: string;
    testResultsEmpty: string;
    testResultCompleted: string;
    testResultOpen: string;
    testResultStudent: string;
    foreignTitle: string;
    endedClassroom: string;
    parentChildOne: string;
    parentChildTwo: string;
    userDetail: string;
    teachers: string;
    teacher: string;
    teacherApplications: string;
    teacherApplication: string;
    institutionApplications: string;
    institutionApplication: string;
    institutions: string;
    institutionNew: string;
    institution: string;
    branches: string;
    branchNew: string;
    branch: string;
    branchPending: string;
    modulePermissions: string;
    modulePermission: string;
    curriculum: string;
    curriculumNew: string;
    curriculumProgram: string;
    curriculumDraft: string;
    curriculumTymmTurkce5: string;
    homeworkList: string;
    homeworkNew: string;
    homeworkDetail: string;
    homeworkEdit: string;
    homeworkLongDetail: string;
    homeworkLongEdit: string;
    homeworkTitle: string;
    homeworkConfirm: string;
    homeworkAssignedDetail: string;
    homeworkAssignedEdit: string;
    homeworkAssignedConfirm: string;
    homeworkZeroDetail: string;
    homeworkZeroConfirm: string;
    homeworkAssignedTitle: string;
    homeworkAssignedRecipients: string;
    homeworkZeroTitle: string;
    homeworkLongTitle: string;
    evaluateList: string;
    evaluateTitle: string;
    evaluateSubmissionWait: string;
    evaluateSubmissionReviewed: string;
    evaluatePdfName: string;
    evaluateSubmissionRework: string;
    evaluateStudentDetail: string;
    newsList: string;
    newsLongTitle: string;
    newsLongCategory: string;
  };
};

export function manifest(): Manifest {
  const file = process.env.BROWSER_MANIFEST
    ?? path.join(__dirname, '..', '..', 'var', 'browser-acceptance.json');
  return JSON.parse(readFileSync(file, 'utf8')) as Manifest;
}

export async function watch(page: Page): Promise<void> {
  const notes: string[] = [];
  page.on('pageerror', (error) => notes.push(`pageerror: ${error.message}`));
  page.on('console', (message) => {
    if (message.type() !== 'error') {
      return;
    }
    const text = message.text();
    if (text.includes('net::ERR_') || VIDEO_HOSTS.some((host) => text.includes(host.replace('https://', '')))) {
      return;
    }
    notes.push(`console: ${text}`);
  });
  page.on('requestfailed', (request) => {
    const url = request.url();
    const failure = request.failure()?.errorText ?? '';
    if (VIDEO_HOSTS.some((host) => url.startsWith(host)) || failure.includes('ERR_ABORTED')) {
      return;
    }
    notes.push(`failed: ${url} ${failure}`);
  });
  page.on('request', (request) => {
    const url = request.url();
    if (!url.startsWith('http')) {
      return;
    }
    const origin = new URL(url).origin;
    const allowed = new URL(process.env.BROWSER_BASE_URL ?? 'http://127.0.0.1:8080').origin;
    if (origin === allowed || VIDEO_HOSTS.some((host) => url.startsWith(host))) {
      return;
    }
    notes.push(`external: ${url}`);
  });
  await page.addInitScript(() => {
    const issues: string[] = [];
    document.addEventListener('securitypolicyviolation', (event) => {
      issues.push(`${event.violatedDirective} ${event.blockedURI}`);
    });
    Object.defineProperty(window, '__cspViolations', { value: issues });
  });
  (page as Page & { __notes?: string[] }).__notes = notes;
}

export function installVideoAbort(page: Page): void {
  for (const host of VIDEO_HOSTS) {
    page.route(`${host}/**`, (route) => route.abort());
  }
}

export async function assertClean(page: Page): Promise<void> {
  const violations = await page.evaluate(() => (window as unknown as { __cspViolations?: string[] }).__cspViolations ?? []);
  const notes = (page as Page & { __notes?: string[] }).__notes ?? [];
  expect(violations, 'CSP violations').toEqual([]);
  expect(notes, 'console, network, or mixed content').toEqual([]);
  const handlers = await page.locator('[onclick], [onerror], [onload], [onmouseover]').count();
  expect(handlers).toBe(0);
}

export async function assertLayout(page: Page): Promise<void> {
  const size = page.viewportSize();
  expect(size).not.toBeNull();
  // Measure at rest: focus()/fill() may scroll the page so header controls sit above the viewport.
  await page.evaluate(() => window.scrollTo(0, 0));
  const overflow = await page.evaluate(() => ({
    scroll: Math.max(document.documentElement.scrollWidth, document.body?.scrollWidth ?? 0),
    width: document.documentElement.clientWidth,
    outside: Array.from(document.querySelectorAll('main a, main button, header a, header button')).filter((node) => {
      if (!(node instanceof HTMLElement) || node.closest('.bottom-nav, .table-scroll, .admin-table-wrap, .aui-table-scroll, .table-responsive, .aui-tabs, .nav-tabs, .panel-sidebar, .pui-table-wrap, .pui-list-cards, .pnl-bottom-nav, .mobile-drawer, .hp-books')) {
        return false;
      }
      const box = node.getBoundingClientRect();
      if (box.width === 0 || box.height === 0) {
        return false;
      }
      return box.left >= window.innerWidth || box.bottom < 0;
    }).length,
  }));
  expect(overflow.scroll).toBeLessThanOrEqual(overflow.width + 1);
  expect(overflow.outside).toBe(0);
  await expect(page.getByRole('main')).toBeVisible();
  await expect(page.getByRole('heading', { level: 1 })).toHaveCount(1);
}

export async function shot(page: Page, info: TestInfo, role: string, route: string, viewport: string): Promise<void> {
  const name = `${role}-${route}-${viewport}.png`;
  expect(name).not.toMatch(/@|[0-9a-f]{8}-[0-9a-f]{4}-/i);
  const file = path.join('artifacts', 'screenshots', name);
  await page.screenshot({ path: file, fullPage: false });
  await info.attach(name, { path: file, contentType: 'image/png' });
}

export async function login(page: Page, email: string): Promise<{ placeholder: string; postedToken: string }> {
  const data = manifest();
  await page.goto('/giris');
  const field = page.locator('input[name="_csrf_token"]');
  const placeholder = await field.inputValue();
  let postedToken = '';
  await page.route('**/giris', async (route) => {
    const request = route.request();
    if (request.method() === 'POST') {
      const body = request.postData() ?? '';
      const match = body.match(/_csrf_token=([^&]+)/);
      postedToken = match ? decodeURIComponent(match[1]) : '';
    }
    await route.continue();
  });
  await page.getByLabel('E-posta').fill(email);
  await page.getByLabel('Parola', { exact: true }).fill(data.password);
  await page.getByRole('button', { name: 'Giriş yap' }).click();
  await page.waitForURL((url) => !url.pathname.endsWith('/giris'));
  return { placeholder, postedToken };
}

export async function openMobile(page: Page): Promise<void> {
  const toggle = page.getByRole('button', { name: 'Menüyü aç veya kapat' });
  if (await toggle.count() === 0 || !(await toggle.isVisible())) {
    return;
  }
  await toggle.click();
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
}

/** Admin yonetim sol menüsünde akordiyon grubu açar (accordion v2). */
export async function openAdminNavGroup(page: Page, groupId: string): Promise<void> {
  const toggle = page.locator(`#nav-group-${groupId} [data-admin-nav-target="toggle"]`);
  if (await toggle.count() === 0) {
    return;
  }
  if ((await toggle.getAttribute('aria-expanded')) !== 'true') {
    await toggle.click();
  }
  await expect(toggle).toHaveAttribute('aria-expanded', 'true');
}

export async function expectAdminPanelRole(page: Page, label: string): Promise<void> {
  const avatar = page.locator('.admin-topbar-avatar');
  await expect(avatar).toBeVisible();
  await avatar.click();
  await expect(page.locator('.admin-topbar-menu .panel-role')).toHaveText(label);
  await avatar.click();
}

export async function logoutFromShell(page: Page): Promise<void> {
  const avatar = page.locator('.admin-topbar-avatar');
  if (await avatar.count() > 0 && await avatar.isVisible()) {
    await avatar.click();
    await expect(page.locator('.admin-topbar-menu')).toBeVisible();
    await page.locator('.admin-topbar-menu button[type="submit"]').click();
    await page.waitForURL((url) => url.pathname === '/' || url.pathname.endsWith('/giris'));
    return;
  }
  const sidebarLogout = page.locator('#panel-sidebar .admin-logout-form button[type="submit"]');
  if (await sidebarLogout.count() > 0 && await sidebarLogout.isVisible()) {
    await sidebarLogout.click();
    await page.waitForURL((url) => url.pathname === '/' || url.pathname.endsWith('/giris'));
    return;
  }
  await page.getByRole('button', { name: 'Çıkış' }).first().click();
  await page.waitForURL((url) => url.pathname === '/' || url.pathname.endsWith('/giris'));
}
