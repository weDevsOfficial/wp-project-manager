import { test, expect } from '@playwright/test';
import { RestSession, ok } from '../../utils/rest';
import { Users } from '../../utils/testData';
import { configureSpecFailFast } from '../../utils/specFailFast';

// Private tasks inside task lists follow the one privacy rule on Free alone
// too. A co-worker whose project role may not view private tasks must not get
// their titles through the task-list includes or the list counts; the single
// task and /tasks already refused them. Admin still gets both (control).
let admin: RestSession;
let coworker: RestSession;

const tag = `PLT${Date.now()}`;
let pid = 0;
let listId = 0;

const caps = (viewPrivateTask: boolean) => ({
  create_message: 'true',
  view_private_message: 'true',
  create_list: 'true',
  view_private_list: 'true',
  create_task: 'true',
  view_private_task: viewPrivateTask ? 'true' : 'false',
  create_milestone: 'true',
  view_private_milestone: 'true',
  create_file: 'true',
  view_private_file: 'true',
});

test.beforeAll(async () => {
  admin = await RestSession.login(Users.adminUsername, Users.adminPassword);
  coworker = await RestSession.login(Users.coworkerUsername, Users.coworkerPassword);

  pid = ok(
    await admin.call('POST', 'pm/v2/projects', {
      title: `${tag} project`,
      status: 'incomplete',
      assignees: [{ user_id: coworker.userId, role_id: 2 }],
    }),
    'project',
  ).id;
  ok(
    await admin.call('POST', `pm/v2/projects/${pid}/settings`, {
      settings: [{ key: 'capabilities', value: { co_worker: caps(false), client: caps(false) } }],
    }),
    'capabilities',
  );
  listId = ok(await admin.call('POST', `pm/v2/projects/${pid}/task-lists`, { title: `${tag} list` }), 'list').id;
  ok(await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title: `${tag} normal`, board_id: listId, project_id: pid }), 'normal task');
  const priv = ok(
    await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title: `${tag} private`, board_id: listId, project_id: pid }),
    'private task',
  ).id;
  ok(await admin.call('POST', `pm/v2/projects/${pid}/tasks/privacy/${priv}`, { is_private: 1 }), 'task privacy');
});

test.afterAll(async () => {
  if (pid) await admin.call('POST', `pm/v2/projects/${pid}/delete`);
  for (const s of [admin, coworker]) await s?.dispose();
});

const listMeta = (json: any) => (json?.data ?? []).find((l: any) => l.id === listId)?.meta ?? {};

test.describe('Private tasks in task lists (API, Free)', () => {
  configureSpecFailFast();

  test('PLT0001 : The co-worker without private access gets no private title or count from the lists', async () => {
    const lists = await coworker.call('GET', `pm/v2/projects/${pid}/task-lists`, { with: 'incomplete_tasks,complete_tasks' });
    expect(lists.status).toBe(200);
    expect(lists.text, 'normal task listed').toContain(`${tag} normal`);
    expect(lists.text, 'private title').not.toContain(`${tag} private`);
    expect(Number(listMeta(lists.json).total_incomplete_tasks), 'count').toBe(1);

    const one = await coworker.call('GET', `pm/v2/projects/${pid}/task-lists/${listId}`, { with: 'incomplete_tasks' });
    expect(one.text).toContain(`${tag} normal`);
    expect(one.text).not.toContain(`${tag} private`);
  });

  test('PLT0002 : Control: admin gets both tasks and both in the count', async () => {
    const lists = await admin.call('GET', `pm/v2/projects/${pid}/task-lists`, { with: 'incomplete_tasks,complete_tasks' });
    expect(lists.text).toContain(`${tag} normal`);
    expect(lists.text).toContain(`${tag} private`);
    expect(Number(listMeta(lists.json).total_incomplete_tasks)).toBe(2);
  });
});
