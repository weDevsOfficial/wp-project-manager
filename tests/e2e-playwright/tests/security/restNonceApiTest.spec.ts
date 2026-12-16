import { test, expect } from '@playwright/test';
import { RestSession, ok } from '../../utils/rest';
import { Users } from '../../utils/testData';

// The REST nonce rides in file link URLs (_wpnonce) so previews load. A copied
// or leaked link must not let another site turn it into a write: writes to PM
// routes take the nonce from the X-WP-Nonce header only.
let admin: RestSession;
const tag = `RestNonce ${Date.now()}`;
let pid = 0;

test.beforeAll(async () => {
  admin = await RestSession.login(Users.adminUsername, Users.adminPassword);
  pid = ok(await admin.call('POST', 'pm/v2/projects', { title: `${tag} project`, status: 'incomplete' }), 'project').id;
});

test.afterAll(async () => {
  if (pid) await admin.call('POST', `pm/v2/projects/${pid}/delete`);
  await admin?.dispose();
});

test.describe('REST nonce transport', () => {
  test('RNA0001 : A nonce in the URL or form cannot make a write; the header nonce can, and URL-nonce reads still work', async () => {
    // Control: the app's write, nonce in the header.
    expect((await admin.call('POST', `pm/v2/projects/${pid}/tasks`, { title: `${tag} header` })).status).toBe(200);

    // A plain link: GET turned into POST by _method, nonce in the query.
    const link = await admin.raw(`/?rest_route=/pm/v2/projects/${pid}/tasks&_method=POST&title=${encodeURIComponent(`${tag} link`)}&_wpnonce=${admin.nonce}`);
    expect(link.status).toBe(403);

    // A cross-site form post with the nonce as a field.
    const form = await admin.ctx.post(`/?rest_route=/pm/v2/projects/${pid}/tasks`, { form: { title: `${tag} form`, _wpnonce: admin.nonce } });
    expect(form.status()).toBe(403);

    // Reads with a URL nonce (file previews, exports) keep working.
    expect((await admin.raw(`/?rest_route=/pm/v2/projects/${pid}&_wpnonce=${admin.nonce}`)).status).toBe(200);

    const titles = (ok(await admin.call('GET', `pm/v2/projects/${pid}/tasks`), 'tasks') as Array<{ title: string }>).map((t) => t.title);
    expect(titles).toContain(`${tag} header`);
    expect(titles).not.toContain(`${tag} link`);
    expect(titles).not.toContain(`${tag} form`);
  });

  test('RNA0002 : A file download, whose link carries the nonce, tells the browser to send no Referer', async () => {
    const file = ok(await admin.upload(`pm/v2/projects/${pid}/files`, `${tag}.txt`, 'referrer check'), 'file');
    const res = await admin.ctx.get(`/?rest_route=/pm/v2/projects/${pid}/files/${file.id}/users/${admin.userId}/download&_wpnonce=${admin.nonce}`);
    expect(res.status()).toBe(200);
    expect(res.headers()['referrer-policy']).toBe('no-referrer');
  });
});
