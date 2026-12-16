import { Browser, BrowserContext, Page, Response, test, chromium, expect } from '@playwright/test';
import { BasicLoginPage } from '../../pages/basicLogin';
import { MyTasksPage } from '../../pages/myTasks';
import { TestIds } from '../../pages/selectors';
import { Users } from '../../utils/testData';
import { configureSpecFailFast } from '../../utils/specFailFast';
import { pmContextOptions } from '../../utils/auth';
import { waitForApi, waitForIdle, waitForPmSpa } from '../../utils/waits';
import { RestSession, ok } from '../../utils/rest';

// The My Tasks row menu: due date, priority, complete and reopen, and "Remove
// me from task", which must take the row off My Tasks and drop only the
// current user from the task's assignees. Every pick is read back via the API.
let browser: Browser;
let context: BrowserContext;
let page: Page;
let admin: RestSession;
let managerId = 0;

const tag = `MyQuick ${Date.now()}`;
const editTitle = `${tag} edit`;
const leaveTitle = `${tag} leave`;
let pid = 0;
let editId = 0;
let leaveId = 0;

const dayFromToday = (days: number) => {
  const d = new Date();
  d.setDate(d.getDate() + days);
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
};
const saved = async (id: number) => ok(await admin.call('GET', `pm/v2/projects/${pid}/tasks/${id}`), 'task');
const assigneeIds = (task: { assignees?: { data?: Array<{ id: number | string }> } }) =>
  (task.assignees?.data ?? []).map((a) => Number(a.id));
const isWrite = (id: number, action: string) => (r: Response) =>
  r.url().includes(`/tasks/${id}/${action}`) && r.request().method() === 'POST';
const isMyTasksFetch = (r: Response) => /\/pm\/v2\/tasks(\?|$)/.test(r.url()) && r.request().method() === 'GET';
const rows = (title: string) => page.getByTestId(TestIds.myTaskRow).filter({ hasText: title });

async function openRowMenu(title: string) {
  const row = rows(title).first();
  await row.hover();
  await row.getByTestId(TestIds.myTaskActions).click();
  await page.getByTestId(TestIds.taskMenuDue).or(page.getByTestId(TestIds.taskMenuComplete)).first().waitFor();
}

// Narrow the list to this spec's tasks: the site has many tasks assigned to admin.
async function search() {
  const box = page.getByTestId(TestIds.myTasksSearch);
  await box.waitFor();
  // The box keeps its text across tabs; the same text fires no new fetch.
  if ((await box.inputValue()) !== tag) await Promise.all([waitForApi(page, isMyTasksFetch), box.fill(tag)]);
  await waitForIdle(page);
}

test.beforeAll(async () => {
  admin = await RestSession.login(Users.adminUsername, Users.adminPassword);
  const manager = await RestSession.login(Users.managerUsername, Users.managerPassword);
  managerId = manager.userId;
  await manager.dispose();

  pid = ok(
    await admin.call('POST', 'pm/v2/projects', {
      title: `${tag} project`,
      status: 'incomplete',
      assignees: [{ user_id: managerId, role_id: 1 }],
    }),
    'project',
  ).id;
  const listId = ok(await admin.call('POST', `pm/v2/projects/${pid}/task-lists`, { title: `${tag} list` }), 'list').id;
  const task = async (title: string, assignees: number[]) =>
    ok(await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title, board_id: listId, project_id: pid, assignees }), title).id;
  editId = await task(editTitle, [admin.userId]);
  leaveId = await task(leaveTitle, [admin.userId, managerId]);
  expect(assigneeIds(await saved(leaveId)).sort()).toEqual([admin.userId, managerId].sort());

  browser = await chromium.launch();
  context = await browser.newContext(pmContextOptions());
  page = await context.newPage();
  await new BasicLoginPage(page).basicLogin(Users.adminUsername, Users.adminPassword);
  await new MyTasksPage(page).open();
  await search();
});

test.afterAll(async () => {
  await context?.close();
  await browser?.close();
  if (pid) await admin.call('POST', `pm/v2/projects/${pid}/delete`);
  await admin?.dispose();
});

test.describe('My Tasks row quick actions', () => {
  configureSpecFailFast();

  test('MTQ0001 : Due date "Next week" and priority "Low" save on the task', async () => {
    await openRowMenu(editTitle);
    await page.getByTestId(TestIds.taskMenuDue).click();
    const [due] = await Promise.all([
      waitForApi(page, isWrite(editId, 'update')),
      page.getByTestId(TestIds.taskMenuDueOption('next-week')).click(),
    ]);
    expect(due.ok()).toBeTruthy();
    expect((await saved(editId)).due_date?.date).toBe(dayFromToday(7));

    await openRowMenu(editTitle);
    await page.getByTestId(TestIds.taskMenuPriority).click();
    const [prio] = await Promise.all([
      waitForApi(page, isWrite(editId, 'update')),
      page.getByTestId(TestIds.taskMenuPriorityOption('low')).click(),
    ]);
    expect(prio.ok()).toBeTruthy();
    expect((await saved(editId)).priority).toBe('low');
  });

  test('MTQ0002 : Mark complete moves the task to Completed; Reopen there saves it incomplete', async () => {
    await openRowMenu(editTitle);
    const [done] = await Promise.all([
      waitForApi(page, isWrite(editId, 'change-status')),
      page.getByTestId(TestIds.taskMenuComplete).click(),
    ]);
    expect(done.ok()).toBeTruthy();
    expect((await saved(editId)).status).toBe('complete');

    await Promise.all([waitForApi(page, isMyTasksFetch), page.getByTestId(TestIds.myTasksTab('complete')).click()]);
    await search();
    await openRowMenu(editTitle);
    await expect(page.getByTestId(TestIds.taskMenuComplete)).toHaveText('Reopen');
    const [reopened] = await Promise.all([
      waitForApi(page, isWrite(editId, 'change-status')),
      page.getByTestId(TestIds.taskMenuComplete).click(),
    ]);
    expect(reopened.ok()).toBeTruthy();
    expect((await saved(editId)).status).toBe('incomplete');
  });

  test('MTQ0003 : "Remove me from task" drops the row and only my assignment', async () => {
    await new MyTasksPage(page).open();
    await search();
    await openRowMenu(leaveTitle);
    await expect(page.getByTestId(TestIds.taskMenuUnassign)).toHaveText('Remove me from task');
    const [res] = await Promise.all([
      waitForApi(page, isWrite(leaveId, 'update')),
      page.getByTestId(TestIds.taskMenuUnassign).click(),
    ]);
    expect(res.ok()).toBeTruthy();
    await expect(rows(leaveTitle)).toHaveCount(0);
    expect(assigneeIds(await saved(leaveId))).toEqual([managerId]);

    // Still gone after a reload: My Tasks reads the saved assignees.
    await page.reload();
    await waitForPmSpa(page);
    await search();
    await expect(rows(editTitle).first()).toBeVisible();
    await expect(rows(leaveTitle)).toHaveCount(0);
  });
});
