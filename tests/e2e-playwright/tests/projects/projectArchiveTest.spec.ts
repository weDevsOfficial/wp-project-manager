import { Browser, BrowserContext, Page, Response, test, chromium, expect } from '@playwright/test';
import { BasicLoginPage } from '../../pages/basicLogin';
import { TestIds } from '../../pages/selectors';
import { Urls, AdminPaths, Users } from '../../utils/testData';
import { configureSpecFailFast } from '../../utils/specFailFast';
import { pmContextOptions } from '../../utils/auth';
import { waitForApi, waitForIdle, waitForPmSpa } from '../../utils/waits';
import { RestSession, ok } from '../../utils/rest';

// Archive a project from its card menu, find it on the Archive page
// (#/projects/archived), restore it from there. The saved status is read back
// through the API each time, and each list is reloaded to prove the project
// moved. A co-worker gets no card menu and the server refuses the archive.
let browser: Browser;
let context: BrowserContext;
let page: Page;
let admin: RestSession;
let coworker: RestSession;

const title = `Archive ${Date.now()}`;
let pid = 0;

const projectsUrl = `${Urls.baseUrl}${AdminPaths.pm}#/projects`;
const archivedUrl = `${Urls.baseUrl}${AdminPaths.pm}#/projects/archived`;
const status = async () => ok(await admin.call('GET', `pm/v2/projects/${pid}`), 'project').status;
const isUpdate = (r: Response) => r.url().includes(`/projects/${pid}/update`) && r.request().method() === 'POST';
// The page's list GET with this spec's search; the sidebar also GETs advanced/projects.
const isListFetch = (r: Response) => {
  const q = new URL(r.url()).searchParams;
  return /\/pm\/v2\/advanced\/projects\?/.test(r.url()) && r.request().method() === 'GET' && q.get('project_meta') === 'all' && q.get('title') === title;
};
const card = (p: Page = page) => p.getByTestId(TestIds.projectCard).filter({ hasText: title });

// Load a projects screen and search this spec's project (the site has hundreds).
async function openAndSearch(url: string, p: Page = page) {
  // A fresh document each time: a goto to the same #/hash does not reload.
  await p.goto(url.replace('#', `&r=${Date.now()}#`));
  await waitForPmSpa(p);
  const box = p.getByTestId(TestIds.projectsSearch);
  await Promise.all([waitForApi(p, isListFetch), box.fill(title)]);
  await waitForIdle(p);
}

async function pickFromCardMenu(item: string) {
  await card().hover();
  await card().getByTestId(TestIds.projectActions).click();
  const [res] = await Promise.all([waitForApi(page, isUpdate), page.getByTestId(item).click()]);
  expect(res.ok()).toBeTruthy();
}

test.beforeAll(async () => {
  admin = await RestSession.login(Users.adminUsername, Users.adminPassword);
  coworker = await RestSession.login(Users.coworkerUsername, Users.coworkerPassword);
  pid = ok(
    await admin.call('POST', 'pm/v2/projects', {
      title,
      status: 'incomplete',
      assignees: [{ user_id: coworker.userId, role_id: 2 }],
    }),
    'project',
  ).id;

  browser = await chromium.launch();
  context = await browser.newContext(pmContextOptions());
  page = await context.newPage();
  await new BasicLoginPage(page).basicLogin(Users.adminUsername, Users.adminPassword);
});

test.afterAll(async () => {
  await context?.close();
  await browser?.close();
  if (pid) await admin.call('POST', `pm/v2/projects/${pid}/delete`);
  await admin?.dispose();
  await coworker?.dispose();
});

test.describe('Project archive and restore', () => {
  configureSpecFailFast();

  test('PAR0001 : A co-worker has no card menu and the server refuses their archive', async () => {
    const res = await coworker.call('POST', `pm/v2/projects/${pid}/update`, { title, status: 'archived' });
    expect([401, 403]).toContain(res.status);
    expect(await status()).toBe('incomplete');

    const cwBrowser = await chromium.launch();
    const cwContext = await cwBrowser.newContext();
    const cwPage = await cwContext.newPage();
    try {
      await new BasicLoginPage(cwPage).basicLogin(Users.coworkerUsername, Users.coworkerPassword);
      await openAndSearch(projectsUrl, cwPage);
      await expect(card(cwPage)).toHaveCount(1);
      await expect(card(cwPage).getByTestId(TestIds.projectActions)).toHaveCount(0);
    } finally {
      await cwContext.close();
      await cwBrowser.close();
    }
  });

  test('PAR0002 : Archive from the card menu saves the status and drops the project from Projects', async () => {
    await openAndSearch(projectsUrl);
    await pickFromCardMenu(TestIds.projectMenuArchive);
    expect(await status()).toBe('archived');

    await openAndSearch(projectsUrl);
    await expect(card()).toHaveCount(0);
  });

  test('PAR0003 : The Archive page lists it; Restore saves it active and it is back on Projects', async () => {
    await openAndSearch(archivedUrl);
    await expect(card()).toHaveCount(1);
    await pickFromCardMenu(TestIds.projectMenuRestore);
    expect(await status()).toBe('incomplete');

    await openAndSearch(archivedUrl);
    await expect(card()).toHaveCount(0);
    await openAndSearch(projectsUrl);
    await expect(card()).toHaveCount(1);
  });
});
