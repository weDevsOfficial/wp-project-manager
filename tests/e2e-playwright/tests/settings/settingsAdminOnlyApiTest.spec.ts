import { test, expect } from '@playwright/test';
import { RestSession, ok } from '../../utils/rest';
import { Users } from '../../utils/testData';
import { configureSpecFailFast } from '../../utils/specFailFast';

// Global settings hold secrets (API keys, tokens). Only a site admin may read
// them back in clear text (settings/reveal) or read and change the AI
// settings. A project manager and a co-worker are subscribers site-wide and
// must get 403 with nothing of the secret in the body.
let admin: RestSession;
let manager: RestSession;
let coworker: RestSession;

const secret = `e2e-secret-${Date.now()}`;
let savedSecret = '';
let savedTemperature: string | undefined;

const aiSetting = async (key: string): Promise<string | undefined> => {
  const rows = ok(await admin.call('GET', 'pm/v2/settings/ai'), 'ai settings');
  const list = Array.isArray(rows) ? rows : rows?.settings ?? [];
  const value = list.find((r: { key: string }) => r.key === key)?.value;
  return value === undefined ? undefined : String(value);
};

test.beforeAll(async () => {
  admin = await RestSession.login(Users.adminUsername, Users.adminPassword);
  manager = await RestSession.login(Users.managerUsername, Users.managerPassword);
  coworker = await RestSession.login(Users.coworkerUsername, Users.coworkerPassword);
  savedSecret = ok(await admin.call('POST', 'pm/v2/settings/reveal', { key: 'zapier_api' }), 'reveal').value ?? '';
  savedTemperature = await aiSetting('ai_temperature');
  // settings[] form: the single {key, value} body fatals in Settings_Helper (Settings.php:14).
  ok(await admin.call('POST', 'pm/v2/settings', { settings: [{ key: 'zapier_api', value: secret }] }), 'save secret');
});

test.afterAll(async () => {
  if (!admin) return;
  await admin.call('POST', 'pm/v2/settings', { settings: [{ key: 'zapier_api', value: savedSecret }] });
  if (savedTemperature !== undefined) {
    await admin.call('POST', 'pm/v2/settings/ai', { settings: [{ key: 'ai_temperature', value: savedTemperature }] });
  }
  for (const s of [admin, manager, coworker]) await s?.dispose();
});

test.describe('Admin-only settings (API)', () => {
  configureSpecFailFast();

  test('SAO0001 : settings/reveal returns the secret to the admin only', async () => {
    for (const [who, s] of [
      ['manager', manager],
      ['co-worker', coworker],
    ] as const) {
      const reveal = await s.call('POST', 'pm/v2/settings/reveal', { key: 'zapier_api' });
      expect(reveal.status, `${who} reveal`).toBe(403);
      expect(reveal.text).not.toContain(secret);
      const all = await s.call('GET', 'pm/v2/settings');
      expect(all.status, `${who} GET settings`).toBe(403);
      expect(all.text).not.toContain(secret);
    }
    const byAdmin = await admin.call('POST', 'pm/v2/settings/reveal', { key: 'zapier_api' });
    expect(byAdmin.status).toBe(200);
    expect(byAdmin.json.value).toBe(secret);
  });

  test('SAO0002 : AI settings are read and saved by the admin only', async () => {
    const before = await aiSetting('ai_temperature');
    const attempt = before === '0.13' ? '0.17' : '0.13';
    for (const [who, s] of [
      ['manager', manager],
      ['co-worker', coworker],
    ] as const) {
      expect((await s.call('GET', 'pm/v2/settings/ai')).status, `${who} GET ai`).toBe(403);
      const save = await s.call('POST', 'pm/v2/settings/ai', { settings: [{ key: 'ai_temperature', value: attempt }] });
      expect(save.status, `${who} POST ai`).toBe(403);
    }
    expect(await aiSetting('ai_temperature')).toBe(before);

    ok(await admin.call('POST', 'pm/v2/settings/ai', { settings: [{ key: 'ai_temperature', value: attempt }] }), 'admin save');
    expect(await aiSetting('ai_temperature')).toBe(attempt);
  });
});
