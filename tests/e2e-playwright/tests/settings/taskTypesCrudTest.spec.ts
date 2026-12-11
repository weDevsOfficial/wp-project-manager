import { Browser, BrowserContext, Page, test, chromium, expect } from '@playwright/test';
import { faker } from '@faker-js/faker';
import { BasicLoginPage } from '../../pages/basicLogin';
import { Selectors, TestIds } from '../../pages/selectors';
import { Users } from '../../utils/testData';
import { configureSpecFailFast } from '../../utils/specFailFast';
import { pmContextOptions } from '../../utils/auth';
import { waitForApi, waitForIdle } from '../../utils/waits';

// Settings → Task Types CRUD (create/edit/delete) — was untested.
let browser: Browser;
let context: BrowserContext;
let page: Page;

const type = `Type ${faker.string.alphanumeric(5)}`;
const renamed = `Type ${faker.string.alphanumeric(5)}`;

// Task type title cells / rows, scoped by the type's visible title.
const titleCell = (t: string) => page.getByTestId(TestIds.taskTypeTitle).filter({ hasText: t });
const typeRow = (t: string) => page.getByTestId(TestIds.taskTypeRow).filter({ has: titleCell(t) }).first();

test.beforeAll(async () => {
  browser = await chromium.launch();
  context = await browser.newContext(pmContextOptions());
  page = await context.newPage();
  const login = new BasicLoginPage(page);
  await login.basicLoginAndPmVisit(Users.adminUsername, Users.adminPassword);
  await login.navigateToURL(login.pmSettings);
  await login.waitForPmSpa();
  await page.locator(Selectors.taskTypes.tab).first().click();
  await page.locator(Selectors.taskTypes.addButton).first().waitFor();
  await waitForIdle(page);
});

test.afterAll(async () => {
  await context.close();
  await browser.close();
});

test.describe('Settings — Task Types CRUD', () => {
  configureSpecFailFast();

  test('TT0001 : Create a task type', async () => {
    await page.locator(Selectors.taskTypes.addButton).first().click();
    const input = page.locator(Selectors.taskTypes.titleInput).first();
    await input.waitFor();
    await input.fill(type);
    const [res] = await Promise.all([
      waitForApi(page,
        (r) => /\/settings\/task-types(\?|$)/.test(r.url()) && r.request().method() === 'POST',
      ),
      page.locator(Selectors.taskTypes.createButton).first().click(),
    ]);
    expect(res.ok()).toBeTruthy();
    await expect(titleCell(type).first()).toBeVisible();
  });

  test('TT0002 : Edit (rename) the task type', async () => {
    await typeRow(type).getByTestId(TestIds.taskTypeEdit).click();
    const input = page.locator(Selectors.taskTypes.editInput).first();
    await input.waitFor();
    await input.fill(renamed);
    const [res] = await Promise.all([
      waitForApi(page,
        (r) => /\/settings\/task-types\/\d+(\?|$)/.test(r.url()) && r.request().method() === 'POST',
      ),
      page.locator(Selectors.taskTypes.editSave).first().click(),
    ]);
    expect(res.ok()).toBeTruthy();
    await expect(titleCell(renamed).first()).toBeVisible();
    await expect(titleCell(type)).toHaveCount(0);
  });

  test('TT0003 : Delete the task type', async () => {
    await typeRow(renamed).getByTestId(TestIds.taskTypeDelete).click();
    const [res] = await Promise.all([
      waitForApi(page, (r) => r.url().includes('/task-types/') && r.url().includes('/delete')),
      page.locator(Selectors.taskTypes.confirmDelete).first().click(),
    ]);
    expect(res.ok()).toBeTruthy();
    await expect(titleCell(renamed)).toHaveCount(0);
  });
});
