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

    // A rich-text field sent as an array is saved empty.
    const ms = await admin.call('POST', `pm/v2/projects/${pid}/milestones`, { title: `${tag} ms`, description: ['<b>x</b>'] });
    expect(ms.status).toBe(200);
    expect(ok(ms, 'milestone').description?.content ?? '').toBe('');

    // A category title sent as an array is refused like an empty one.
    const cat = await admin.call('POST', 'pm/v2/categories', { title: ['x'] });
    expect(cat.status).toBe(400);
  });
});
