import { test, expect } from '@playwright/test';
import { RestSession, ok } from '../../utils/rest';
import { Users } from '../../utils/testData';
import { configureSpecFailFast } from '../../utils/specFailFast';

// Kanban writes through the API, as the roles that may and may not make them.
// (Board cards have no data-testid yet, so the drag itself cannot be driven
// from the UI; the server side of every card and column action is checked
// here, and each result is read back from the boards.)
let admin: RestSession;
let manager: RestSession;
let coworker: RestSession;

const tag = `KanbanApi ${Date.now()}`;
let pid = 0;
let taskId = 0;
let boardA = 0;
let boardB = 0;

const K = () => `pm/v2/projects/${pid}/kanboard`;
const boards = async () => ok(await admin.call('GET', K()), 'boards') as Array<{ id: number; title: string }>;
const cardIds = async (boardId: number) =>
  (ok(await admin.call('GET', `${K()}/${boardId}`), 'board') as Array<{ id: number }>).map((t) => Number(t.id));
const move = (s: RestSession, from: number, to: number) =>
  s.call('POST', `${K()}/task-order`, {
    section_id: to,
    sender_section_id: from,
    dragabel_task_id: taskId,
    is_move: 'yes',
    task_ids: [taskId],
  });

test.beforeAll(async () => {
  admin = await RestSession.login(Users.adminUsername, Users.adminPassword);
  manager = await RestSession.login(Users.managerUsername, Users.managerPassword);
  coworker = await RestSession.login(Users.coworkerUsername, Users.coworkerPassword);
  pid = ok(
    await admin.call('POST', 'pm/v2/projects', {
      title: `${tag} project`,
      status: 'incomplete',
      assignees: [
        { user_id: manager.userId, role_id: 1 },
        { user_id: coworker.userId, role_id: 2 },
      ],
    }),
    'project',
  ).id;
  const listId = ok(await admin.call('POST', `pm/v2/projects/${pid}/task-lists`, { title: `${tag} list` }), 'list').id;
  taskId = ok(await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title: `${tag} task`, board_id: listId, project_id: pid }), 'task').id;
  // The first read creates the default columns.
  const cols = await boards();
  expect(cols.length).toBeGreaterThanOrEqual(2);
  [boardA, boardB] = [cols[0].id, cols[1].id];
  const add = await admin.call('POST', `${K()}/${boardA}/task/${taskId}`);
  expect(add.status).toBe(200);
  expect(await cardIds(boardA)).toContain(taskId);
});

test.afterAll(async () => {
  if (pid) await admin.call('POST', `pm/v2/projects/${pid}/delete`);
  for (const s of [admin, manager, coworker]) await s?.dispose();
});

test.describe('Kanban writes by role (API)', () => {
  configureSpecFailFast();

  test("KBA0001 : A co-worker cannot move the admin's card; the manager moves it and the column is saved", async () => {
    expect([401, 403]).toContain((await move(coworker, boardA, boardB)).status);
    expect(await cardIds(boardA)).toContain(taskId);
    expect(await cardIds(boardB)).not.toContain(taskId);

    expect((await move(manager, boardA, boardB)).status).toBe(200);
    expect(await cardIds(boardB)).toContain(taskId);
    expect(await cardIds(boardA)).not.toContain(taskId);
  });

  test('KBA0002 : A co-worker cannot add, rename or delete a column; the manager can', async () => {
    expect([401, 403]).toContain((await coworker.call('POST', K(), { board_title: `${tag} cw column` })).status);
    expect([401, 403]).toContain((await coworker.call('POST', `${K()}/${boardA}/update`, { title: `${tag} cw rename` })).status);
    expect([401, 403]).toContain((await coworker.call('POST', `${K()}/${boardA}/delete`)).status);
    const after = await boards();
    expect(after.map((b) => b.title).join('|')).not.toContain(`${tag} cw`);
    expect(after.map((b) => b.id)).toContain(boardA);

    const created = ok(await manager.call('POST', K(), { board_title: `${tag} mgr column` }), 'manager column');
    expect((await boards()).find((b) => b.id === created.id)?.title).toBe(`${tag} mgr column`);
    expect((await manager.call('POST', `${K()}/${created.id}/update`, { title: `${tag} mgr renamed` })).status).toBe(200);
    expect((await boards()).find((b) => b.id === created.id)?.title).toBe(`${tag} mgr renamed`);
    expect((await manager.call('POST', `${K()}/${created.id}/delete`)).status).toBe(200);
    expect((await boards()).map((b) => b.id)).not.toContain(created.id);
  });

  test("KBA0003 : A co-worker cannot take the admin's card off the board; the admin can, and the task survives", async () => {
    const route = `${K()}/${boardB}/tasks/${taskId}/delete`;
    expect([401, 403]).toContain((await coworker.call('POST', route)).status);
    expect(await cardIds(boardB)).toContain(taskId);

    expect((await admin.call('POST', route)).status).toBe(200);
    expect(await cardIds(boardB)).not.toContain(taskId);
    expect(ok(await admin.call('GET', `pm/v2/projects/${pid}/tasks/${taskId}`), 'task').id).toBe(taskId);
  });
});
