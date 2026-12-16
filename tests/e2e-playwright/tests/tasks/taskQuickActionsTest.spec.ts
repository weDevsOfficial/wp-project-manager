import { Browser, BrowserContext, Page, test, chromium, expect } from '@playwright/test';
import { BasicLoginPage } from '../../pages/basicLogin';
import { TestIds } from '../../pages/selectors';
import { Urls, AdminPaths, Users } from '../../utils/testData';
import { configureSpecFailFast } from '../../utils/specFailFast';
import { pmContextOptions } from '../../utils/auth';
import { waitForApi, waitForPmSpa } from '../../utils/waits';
import { RestSession, ok } from '../../utils/rest';

// The task row's ⋯ menu edits a task in one click: due date presets, priority,
// assign to me, complete and reopen. Every pick is checked by reading the task
// back from the API, and the menu is re-read after a reload where the saved
// state changes what it offers.
let browser: Browser;
let context: BrowserContext;
let page: Page;
let admin: RestSession;

const title = `QuickAct ${Date.now()}`;
let pid = 0;
let taskId = 0;

const listUrl = () => `${Urls.baseUrl}${AdminPaths.pm}#/projects/${pid}/task-lists`;
const dayFromToday = (days: number) => {
  const d = new Date();
  d.setDate(d.getDate() + days);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
const savedTask = async () => ok(await admin.call('GET', `pm/v2/projects/${pid}/tasks/${taskId}`), 'task');
const isUpdate = (r: { url(): string; request(): { method(): string } }) =>
  r.url().includes(`/tasks/${taskId}/update`) && r.request().method() === 'POST';

async function openRowMenu() {
  const row = page.getByTestId(TestIds.taskRow).filter({ hasText: title }).first();
  await row.hover();
  await row.getByTestId(TestIds.taskActions).click();
  await page.getByTestId(TestIds.taskMenuDue).waitFor();
}

// Pick an item in one of the menu's submenus and wait for the task update.
async function pickFromSubmenu(trigger: string, item: string) {
  await openRowMenu();
  await page.getByTestId(trigger).click();
  const [res] = await Promise.all([waitForApi(page, isUpdate), page.getByTestId(item).click()]);
  expect(res.ok()).toBeTruthy();
}

test.beforeAll(async () => {
  admin = await RestSession.login(Users.adminUsername, Users.adminPassword);
  pid = ok(await admin.call('POST', 'pm/v2/projects', { title: `${title} project`, status: 'incomplete' }), 'project').id;
  const listId = ok(await admin.call('POST', `pm/v2/projects/${pid}/task-lists`, { title: `${title} list` }), 'list').id;
  taskId = ok(await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title, board_id: listId, project_id: pid }), 'task').id;

  browser = await chromium.launch();
  context = await browser.newContext(pmContextOptions());
  page = await context.newPage();
  await new BasicLoginPage(page).basicLogin(Users.adminUsername, Users.adminPassword);
  await page.goto(listUrl());
  await waitForPmSpa(page);
});

test.afterAll(async () => {
  await context?.close();
  await browser?.close();
  if (pid) await admin.call('POST', `pm/v2/projects/${pid}/delete`);
  await admin?.dispose();
});

test.describe('Task row quick actions', () => {
  configureSpecFailFast();

  test('TQA0001 : Due date preset "Tomorrow" saves tomorrow as the due date', async () => {
    await pickFromSubmenu(TestIds.taskMenuDue, TestIds.taskMenuDueOption('tomorrow'));
    expect((await savedTask()).due_date?.date).toBe(dayFromToday(1));
  });

  test('TQA0002 : Due date "Clear" removes the due date', async () => {
    await pickFromSubmenu(TestIds.taskMenuDue, TestIds.taskMenuDueOption('clear'));
    expect((await savedTask()).due_date?.date ?? '').toBe('');
  });

  test('TQA0003 : Priority "High" saves high priority', async () => {
    await pickFromSubmenu(TestIds.taskMenuPriority, TestIds.taskMenuPriorityOption('high'));
    expect((await savedTask()).priority).toBe('high');
  });

  test('TQA0004 : Assign to me adds the current user; the menu stops offering it after a reload', async () => {
    await openRowMenu();
    const [res] = await Promise.all([waitForApi(page, isUpdate), page.getByTestId(TestIds.taskMenuAssignMe).click()]);
    expect(res.ok()).toBeTruthy();
    const ids = ((await savedTask()).assignees?.data ?? []).map((a: { id: number | string }) => Number(a.id));
    expect(ids).toContain(admin.userId);

    await page.reload();
    await waitForPmSpa(page);
    await openRowMenu();
    await expect(page.getByTestId(TestIds.taskMenuAssignMe)).toHaveCount(0);
    await page.keyboard.press('Escape');
  });

  test('TQA0005 : Mark complete saves the status; after a reload the task left the pending rows', async () => {
    const isStatus = (r: { url(): string; request(): { method(): string } }) =>
      r.url().includes(`/tasks/${taskId}/change-status`) && r.request().method() === 'POST';
    await openRowMenu();
    await expect(page.getByTestId(TestIds.taskMenuComplete)).toHaveText('Mark complete');
    const [done] = await Promise.all([waitForApi(page, isStatus), page.getByTestId(TestIds.taskMenuComplete).click()]);
    expect(done.ok()).toBeTruthy();
    expect((await savedTask()).status).toBe('complete');

    // Reopen is covered from My Tasks: the list's Completed toggle has no test id.
    await page.reload();
    await waitForPmSpa(page);
    await expect(page.getByTestId(TestIds.taskRow).filter({ hasText: title })).toHaveCount(0);
  });
});
