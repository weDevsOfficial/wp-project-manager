import { test, expect } from '@playwright/test';
import { RestSession, ok } from '../../utils/rest';
import { Users } from '../../utils/testData';

// Malformed input on write routes: each request must be refused with a 4xx and
// a message, or saved in a normalised form. Never a PHP fatal (HTTP 500), which
// also runs before the permission check, so anonymous visitors could cause it.
let admin: RestSession;
let anon: RestSession;

const tag = `InputValidation ${Date.now()}`;
let pid = 0;

test.beforeAll(async () => {
  admin = await RestSession.login(Users.adminUsername, Users.adminPassword);
  anon = await RestSession.anonymous();
  pid = ok(await admin.call('POST', 'pm/v2/projects', { title: `${tag} project`, status: 'incomplete' }), 'project').id;
});

test.afterAll(async () => {
  if (pid) await admin.call('POST', `pm/v2/projects/${pid}/delete`);
  await admin?.dispose();
  await anon?.dispose();
});

test.describe('REST input validation', () => {
  test('IVA0001 : A field sent as an array is refused or emptied, never a server error, for visitors and members', async () => {
    // Control: a well-formed anonymous write is refused by the permission check.
    expect((await anon.call('POST', `pm/v2/projects/${pid}/tasks`, { title: 'x' })).status).toBe(401);
    // The same write with an array title must not crash the validator.
    expect((await anon.call('POST', `pm/v2/projects/${pid}/tasks`, { title: ['x'] })).status).toBe(400);

    const bad = await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title: { a: ['x'] } });
    expect(bad.status).toBe(400);
    expect(bad.json?.code).toBe('rest_invalid_param');

    // A field the sanitizer cleans (no validator rule) is saved empty, not crashed on.
    const disc = await admin.call('POST', `pm/v2/projects/${pid}/discussion-boards`, { title: `${tag} disc`, status: ['x'] });
    expect(disc.status).toBe(200);
    // A described field sent as an array is refused.
    expect((await admin.call('POST', `pm/v2/projects/${pid}/milestones`, { title: `${tag} ms`, description: ['<b>x</b>'] })).status).toBe(400);

    // A category title sent as an array is refused like an empty one.
    const cat = await admin.call('POST', 'pm/v2/categories', { title: ['x'] });
    expect(cat.status).toBe(400);
  });

  test('IVA0002 : A title over 255 characters or a description over 64 KB is refused with a message, not a server error', async () => {
    const list = ok(await admin.call('POST', `pm/v2/projects/${pid}/task-lists`, { title: `${tag} list` }), 'list').id;
    // Control: 255 characters (multi-byte too) are saved.
    const fits = await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title: 'é'.repeat(255), board_id: list, project_id: pid });
    expect(fits.status).toBe(200);

    const long = await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title: 'A'.repeat(256), board_id: list, project_id: pid });
    expect(long.status).toBe(400);
    expect(long.json?.data?.params?.title).toBeTruthy();

    const desc = await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title: `${tag} t`, description: 'A'.repeat(70000), board_id: list, project_id: pid });
    expect(desc.status).toBe(400);

    for (const route of ['task-lists', 'milestones', 'discussion-boards']) {
      expect((await admin.call('POST', `pm/v2/projects/${pid}/${route}`, { title: 'A'.repeat(300) })).status).toBe(400);
    }
    expect((await admin.call('POST', `pm/v2/projects/${pid}/comments`, { content: 'A'.repeat(70000), commentable_id: fits.json.data.id, commentable_type: 'task' })).status).toBe(400);
    expect((await admin.call('POST', 'pm/v2/projects', { title: 'A'.repeat(300) })).status).toBe(400);
    expect((await admin.call('POST', 'pm/v2/projects', { title: `${tag} pt`, projectable_type: 'A'.repeat(300) })).status).toBe(400);
  });

  test('IVA0003 : Wrong-type ids, lists and nulls on task, list, board and comment writes are refused or normalised, never a server error', async () => {
    const list = ok(await admin.call('POST', `pm/v2/projects/${pid}/task-lists`, { title: `${tag} list 3` }), 'list').id;
    // A null field on create is a field left out.
    const task = await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title: `${tag} t3`, board_id: list, project_id: pid, priority: null, parent_id: null });
    expect(task.status).toBe(200);
    const taskId = task.json.data.id;

    // Control: an assignee list is saved; a scalar in its place must not crash.
    expect((await admin.call('POST', `pm/v2/projects/${pid}/tasks/${taskId}/update`, { title: `${tag} t3`, assignees: [admin.userId] })).status).toBe(200);
    expect((await admin.call('POST', `pm/v2/projects/${pid}/tasks/${taskId}/update`, { title: `${tag} t3`, assignees: 'abc' })).status).toBe(200);

    expect((await admin.call('PUT', `pm/v2/projects/${pid}/task-lists/${list}/detach-users`, { users: [admin.userId] })).status).toBe(200);

    // A board needs a title; with one it is created.
    expect((await admin.call('POST', `pm/v2/projects/${pid}/kanboard`, {})).status).toBe(400);
    const board = await admin.call('POST', `pm/v2/projects/${pid}/kanboard`, { board_title: `${tag} col` });
    expect(board.status).toBe(200);
    expect((await admin.call('POST', `pm/v2/projects/${pid}/kanboard/${board.json.data.id}/header_background`, { header_background: ['#fff'] })).status).toBe(200);

    const comment = await admin.call('POST', `pm/v2/projects/${pid}/comments`, { content: 'x', commentable_id: taskId, commentable_type: ['task'] });
    expect(comment.status).toBeGreaterThanOrEqual(400);
    expect(comment.status).toBeLessThan(500);

    // Project members sent in the wrong shape are dropped, not crashed on.
    expect((await admin.call('POST', `pm/v2/projects/${pid}/update`, { title: `${tag} project`, assignees: ['x', { user_id: admin.userId, role_id: 1 }] })).status).toBe(200);
  });
});
