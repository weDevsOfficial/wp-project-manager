import { test, expect } from '@playwright/test';
import { RestSession, ok } from '../../utils/rest';
import { Users } from '../../utils/testData';
import { configureSpecFailFast } from '../../utils/specFailFast';

// Server-side access rules, called as each role through the REST API (the UI
// can hide a button, only the server can refuse the request). Admin seeds one
// project with a manager and a co-worker; the member user stays an outsider.
// Each test sends the same request as a denied role and an allowed role, and
// every refused write is checked by reading the data back.
let admin: RestSession;
let manager: RestSession;
let coworker: RestSession;
let outsider: RestSession;
let anon: RestSession;

const tag = `ACCESS${Date.now()}`;
const marker = `${tag} file body`;
let pid = 0;
let listId = 0;
let taskId = 0;
let milestoneId = 0;
let discussionId = 0;
let commentId = 0;
let fileId = 0;
let fileName = '';
let fileUploadsUrl = '';

const P = () => `pm/v2/projects/${pid}`;

test.beforeAll(async () => {
  admin = await RestSession.login(Users.adminUsername, Users.adminPassword);
  manager = await RestSession.login(Users.managerUsername, Users.managerPassword);
  coworker = await RestSession.login(Users.coworkerUsername, Users.coworkerPassword);
  outsider = await RestSession.login(Users.memberUsername, Users.memberPassword);
  anon = await RestSession.anonymous();

  const project = ok(
    await admin.call('POST', 'pm/v2/projects', {
      title: `${tag} project`,
      status: 'incomplete',
      assignees: [
        { user_id: manager.userId, role_id: 1 },
        { user_id: coworker.userId, role_id: 2 },
      ],
    }),
    'project',
  );
  pid = project.id;
  listId = ok(await admin.call('POST', `${P()}/task-lists`, { title: `${tag} list` }), 'list').id;
  taskId = ok(await admin.call('POST', `${P()}/tasks`, { title: `${tag} task`, board_id: listId, project_id: pid }), 'task').id;
  milestoneId = ok(
    await admin.call('POST', `${P()}/milestones`, { title: `${tag} milestone`, achieve_date: '2030-01-01' }),
    'milestone',
  ).id;
  discussionId = ok(
    await admin.call('POST', `${P()}/discussion-boards`, { title: `${tag} discussion`, description: tag }),
    'discussion',
  ).id;
  commentId = ok(
    await admin.call('POST', `${P()}/comments`, {
      content: `${tag} comment`,
      commentable_type: 'task',
      commentable_id: taskId,
      project_id: pid,
    }),
    'comment',
  ).id;
  const file = ok(await admin.upload(`${P()}/files`, `${tag}.txt`, marker), 'file');
  fileId = file.id;
  fileName = file.name;
  const media = ok(await admin.call('GET', `wp/v2/media/${file.attachment_id}`, { context: 'edit' }), 'media');
  fileUploadsUrl = media.source_url;
});

test.afterAll(async () => {
  if (pid) await admin.call('POST', `${P()}/delete`);
  for (const s of [admin, manager, coworker, outsider, anon]) await s?.dispose();
});

const reads = () => [
  ['task', `${P()}/tasks/${taskId}`],
  ['list', `${P()}/task-lists/${listId}`],
  ['milestone', `${P()}/milestones/${milestoneId}`],
  ['discussion', `${P()}/discussion-boards/${discussionId}`],
  ['comment', `${P()}/comments/${commentId}`],
  ['file', `${P()}/files/${fileId}`],
  ['activities', `${P()}/activities`],
];

test.describe('REST access by role', () => {
  configureSpecFailFast();

  test('RAA0001 : Outsider is refused every item of a project they are not in; a co-worker reads them', async () => {
    for (const [what, route] of reads()) {
      const denied = await outsider.call('GET', route);
      expect([401, 403, 404], `outsider GET ${what}`).toContain(denied.status);
      expect(denied.text, `outsider GET ${what} leaks`).not.toContain(tag);

      const allowed = await coworker.call('GET', route);
      expect(allowed.status, `co-worker GET ${what}`).toBe(200);
    }
    // Task activity is a POST read.
    const deniedActivity = await outsider.call('POST', `${P()}/tasks/${taskId}/activity`);
    expect([401, 403, 404]).toContain(deniedActivity.status);
    expect((await coworker.call('POST', `${P()}/tasks/${taskId}/activity`)).status).toBe(200);
  });

  test('RAA0002 : Outsider and anonymous cannot download the file; a co-worker can', async () => {
    const route = `${P()}/files/${fileId}/users/${outsider.userId}/download`;
    const denied = await outsider.call('GET', route);
    expect([401, 403, 404]).toContain(denied.status);
    expect(denied.text).not.toContain(marker);

    const anonymous = await anon.call('GET', `${P()}/files/${fileId}/users/0/download`);
    expect([401, 403, 404]).toContain(anonymous.status);
    expect(anonymous.text).not.toContain(marker);

    // The raw uploads URL must not serve the file to a visitor either.
    const direct = await anon.raw(fileUploadsUrl);
    expect(direct.text).not.toContain(marker);

    const allowed = await coworker.call('GET', `${P()}/files/${fileId}/users/${coworker.userId}/download`);
    expect(allowed.status).toBe(200);
    expect(allowed.text).toContain(marker);
  });

  test('RAA0003 : Outsider cannot update the task or comment on it', async () => {
    const update = await outsider.call('POST', `${P()}/tasks/${taskId}/update`, { title: `${tag} HACKED` });
    expect([401, 403, 404]).toContain(update.status);
    const comment = await outsider.call('POST', `${P()}/comments`, {
      content: `${tag} outsider comment`,
      commentable_type: 'task',
      commentable_id: taskId,
      project_id: pid,
    });
    expect([401, 403, 404]).toContain(comment.status);

    expect(ok(await admin.call('GET', `${P()}/tasks/${taskId}`), 'task').title).toBe(`${tag} task`);
    const comments = ok(
      await admin.call('GET', `${P()}/comments`, { commentable_type: 'task', commentable_id: String(taskId) }),
      'comments',
    );
    expect(JSON.stringify(comments)).not.toContain('outsider comment');
  });

  test("RAA0004 : Co-worker cannot edit or delete the admin's task; the manager can edit it", async () => {
    const update = await coworker.call('POST', `${P()}/tasks/${taskId}/update`, { title: `${tag} by coworker` });
    expect([401, 403]).toContain(update.status);
    const del = await coworker.call('POST', `${P()}/tasks/${taskId}/delete`);
    expect([401, 403]).toContain(del.status);
    expect(ok(await admin.call('GET', `${P()}/tasks/${taskId}`), 'task').title).toBe(`${tag} task`);

    const byManager = await manager.call('POST', `${P()}/tasks/${taskId}/update`, { title: `${tag} by manager` });
    expect(byManager.status).toBe(200);
    expect(ok(await admin.call('GET', `${P()}/tasks/${taskId}`), 'task').title).toBe(`${tag} by manager`);
  });

  test("RAA0005 : Co-worker cannot rename or delete the admin's file; the manager can rename it", async () => {
    const rename = await coworker.call('POST', `${P()}/files/${fileId}/update`, { name: `${tag}-coworker.txt` });
    expect([401, 403]).toContain(rename.status);
    const del = await coworker.call('POST', `${P()}/files/${fileId}/delete`);
    expect([401, 403]).toContain(del.status);
    expect(ok(await admin.call('GET', `${P()}/files/${fileId}`), 'file').name).toBe(fileName);

    const byManager = await manager.call('POST', `${P()}/files/${fileId}/update`, { name: `${tag}-manager.txt` });
    expect(byManager.status).toBe(200);
    expect(ok(await admin.call('GET', `${P()}/files/${fileId}`), 'file').name).toBe(`${tag}-manager.txt`);
  });

  test('RAA0007 : A co-worker removed from the project can no longer edit, complete or delete their own task', async () => {
    const other = ok(
      await admin.call('POST', 'pm/v2/projects', {
        title: `${tag} removed member project`,
        status: 'incomplete',
        assignees: [{ user_id: coworker.userId, role_id: 2 }],
      }),
      'project',
    ).id;
    const Q = `pm/v2/projects/${other}`;
    try {
      const list = ok(await admin.call('POST', `${Q}/task-lists`, { title: `${tag} list` }), 'list').id;
      const own = ok(await coworker.call('POST', `${Q}/tasks`, { title: `${tag} own`, board_id: list, project_id: other }), 'own').id;
      // Control: as a member the co-worker edits their own task.
      expect((await coworker.call('POST', `${Q}/tasks/${own}/update`, { title: `${tag} own v2` })).status).toBe(200);

      ok(await admin.call('POST', `${Q}/update`, { title: `${tag} removed member project`, assignees: [{ user_id: admin.userId, role_id: 1 }] }), 'remove');
      expect((await coworker.call('GET', `${Q}/tasks/${own}`)).status, 'no longer reads the project').not.toBe(200);

      for (const [what, route, body] of [
        ['update', `${Q}/tasks/${own}/update`, { title: `${tag} after removal` }],
        ['complete', `${Q}/tasks/${own}/change-status`, { status: 1 }],
        ['delete', `${Q}/tasks/${own}/delete`, {}],
      ] as const) {
        expect([401, 403, 404], `removed co-worker ${what}`).toContain((await coworker.call('POST', route, body)).status);
      }
      const task = ok(await admin.call('GET', `${Q}/tasks/${own}`), 'task');
      expect(task.title).toBe(`${tag} own v2`);
      expect(task.status).not.toBe('complete');
    } finally {
      await admin.call('POST', `${Q}/delete`);
    }
  });

  test('RAA0008 : Attaching users to a list or discussion keeps only project members', async () => {
    for (const [what, route, users] of [
      ['list', `${P()}/task-lists/${listId}/attach-users`, `${coworker.userId},${outsider.userId}`],
      ['discussion', `${P()}/discussion-boards/${discussionId}/attach-users`, [coworker.userId, outsider.userId]],
    ] as const) {
      const res = await manager.call('PUT', route, { users });
      expect(res.status, `attach to ${what}`).toBe(200);
      const read = JSON.stringify(ok(await admin.call('GET', route.replace('/attach-users', ''), { with: 'users,assignees' }), what));
      expect(read, `${what} keeps the member`).toContain(`"id":${coworker.userId},`);
      expect(read, `${what} drops the outsider`).not.toContain(`"id":${outsider.userId},`);
      expect(res.text, `${what} response names the outsider`).not.toContain(`"id":${outsider.userId},`);
    }
  });

  test('RAA0006 : The manager deletes the file; it is gone from the project and its download', async () => {
    expect((await manager.call('POST', `${P()}/files/${fileId}/delete`)).status).toBe(200);
    expect((await admin.call('GET', `${P()}/files/${fileId}`)).status).toBe(404);
    const download = await admin.call('GET', `${P()}/files/${fileId}/users/${admin.userId}/download`);
    expect(download.status).toBe(404);
    expect(download.text).not.toContain(marker);
  });
});
