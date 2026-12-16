import { test, expect } from '@playwright/test';
import { RestSession, ok } from '../../utils/rest';
import { Users } from '../../utils/testData';

// Members of a project a user manages are users that manager may read (email,
// and in Pro the billing address). So a project manager without the right to
// list the site's users cannot add a new user to the project by id: only a
// PM manager or admin can. The project manager still changes the roles of the
// current members and removes them.
let admin: RestSession;
let manager: RestSession;
let coworker: RestSession;
let outsider: RestSession;

const tag = `PMA${Date.now()}`;
let pid = 0;

const memberIds = async (): Promise<number[]> =>
  (ok(await admin.call('GET', `pm/v2/projects/${pid}`, { with: 'assignees' }), 'project').assignees?.data ?? []).map((u: { id: number }) => Number(u.id)).sort();

test.beforeAll(async () => {
  admin = await RestSession.login(Users.adminUsername, Users.adminPassword);
  manager = await RestSession.login(Users.managerUsername, Users.managerPassword);
  coworker = await RestSession.login(Users.coworkerUsername, Users.coworkerPassword);
  outsider = await RestSession.login(Users.memberUsername, Users.memberPassword);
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
});

test.afterAll(async () => {
  if (pid) await admin.call('POST', `pm/v2/projects/${pid}/delete`);
  for (const s of [admin, manager, coworker, outsider]) await s?.dispose();
});

test.describe('Project members', () => {
  test('PMA0001 : A project manager cannot add a new user to the project; members keep their roles, and an admin can add the user', async () => {
    const update = (s: RestSession, assignees: { user_id: number; role_id: number }[]) =>
      s.call('POST', `pm/v2/projects/${pid}/update`, { title: `${tag} project`, assignees });

    // The manager sends a new user (pm_member_user) and makes the coworker a manager.
    expect(
      (await update(manager, [
        { user_id: manager.userId, role_id: 1 },
        { user_id: coworker.userId, role_id: 1 },
        { user_id: outsider.userId, role_id: 2 },
      ])).status,
    ).toBe(200);

    expect(await memberIds()).toEqual([manager.userId, coworker.userId].sort());
    expect((await outsider.call('GET', `pm/v2/projects/${pid}`)).status).toBe(403);
    const managerView = await manager.call('GET', `pm/v2/projects/${pid}`, { with: 'assignees' });
    expect(managerView.text).not.toContain(`"id":${outsider.userId},`);

    // Control: the role change of a current member was saved.
    const roles = ok(await admin.call('GET', `pm/v2/projects/${pid}`, { with: 'assignees' }), 'project').assignees.data;
    expect(roles.find((u: { id: number }) => Number(u.id) === coworker.userId)?.roles?.data?.[0]?.id).toBe(1);

    // Control: the admin adds that user.
    expect(
      (await update(admin, [
        { user_id: manager.userId, role_id: 1 },
        { user_id: coworker.userId, role_id: 1 },
        { user_id: outsider.userId, role_id: 2 },
      ])).status,
    ).toBe(200);
    expect(await memberIds()).toEqual([manager.userId, coworker.userId, outsider.userId].sort());
  });
});
