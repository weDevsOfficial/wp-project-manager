import { Browser, BrowserContext, Page, test, chromium, expect } from '@playwright/test';
import { BasicLoginPage } from '../../pages/basicLogin';
import { TestIds } from '../../pages/selectors';
import { Urls, AdminPaths, Users } from '../../utils/testData';
import { pmContextOptions } from '../../utils/auth';
import { waitForPmSpa } from '../../utils/waits';

// The server refuses titles over 255 characters; the form stops typing at the
// same limit, so the user never sends one.
let browser: Browser;
let context: BrowserContext;
let page: Page;

test.beforeAll(async () => {
  browser = await chromium.launch();
  context = await browser.newContext(pmContextOptions());
  page = await context.newPage();
  await new BasicLoginPage(page).basicLogin(Users.adminUsername, Users.adminPassword);
});

test.afterAll(async () => {
  await context?.close();
  await browser?.close();
});

test('TML0001 : The new project title stops at 255 characters, the limit the server keeps', async () => {
  await page.goto(`${Urls.baseUrl}${AdminPaths.pm}#/projects`);
  await waitForPmSpa(page);
  await page.getByTestId(TestIds.projectsNew).click();
  const title = page.getByTestId(TestIds.projectSheetTitle);
  await title.fill('A'.repeat(300));
  expect((await title.inputValue()).length).toBe(255);
});
