import { request, type APIRequestContext } from '@playwright/test';
import { Urls } from './testData';

// A logged-in REST session for one WordPress user, outside the browser. Role
// specs call the API as each user to prove what the server allows, not what
// the UI happens to show.

export interface RestResult {
  status: number;
  // eslint-disable-next-line @typescript-eslint/no-explicit-any
  json: any;
  text: string;
}

export class RestSession {
  constructor(
    public ctx: APIRequestContext,
    public nonce: string,
    readonly userId: number,
    private readonly creds?: { username: string; password: string },
  ) {}

  // Log in through wp-login.php, then read the wp_rest nonce for that cookie.
  // Logins of one user from parallel workers race on the user's session_tokens
  // meta, and the losing cookie is dropped (even after it worked once). So a
  // refused login is retried, and call()/upload() log in again on a dropped cookie.
  static async login(username: string, password: string): Promise<RestSession> {
    const { ctx, nonce } = await RestSession.cookie(username, password);
    const session = new RestSession(ctx, nonce, 0, { username, password });
    const me = await session.call('GET', 'wp/v2/users/me');
    const id = Number(me.json?.id ?? 0);
    if (!id) throw new Error(`no user id for ${username}: HTTP ${me.status}`);
    return new RestSession(session.ctx, session.nonce, id, { username, password });
  }

  private static async cookie(username: string, password: string) {
    for (let attempt = 1; ; attempt++) {
      const ctx = await request.newContext({ baseURL: Urls.baseUrl, ignoreHTTPSErrors: true });
      await ctx.get('/wp-login.php'); // sets the test cookie wp-login.php checks
      await ctx.post('/wp-login.php', {
        form: { log: username, pwd: password, testcookie: '1', redirect_to: `${Urls.baseUrl}/wp-admin/` },
        maxRedirects: 0,
      });
      const nonce = (await (await ctx.get('/wp-admin/admin-ajax.php?action=rest-nonce')).text()).trim();
      if (/^[a-f0-9]{10}$/.test(nonce)) return { ctx, nonce };
      await ctx.dispose();
      if (attempt === 5) throw new Error(`login failed for ${username}`);
    }
  }

  // WordPress refuses a dropped cookie before the handler runs, so the retry is safe.
  private async withRelogin(send: () => Promise<RestResult>): Promise<RestResult> {
    const first = await send();
    if (!this.creds || first.status !== 403 || first.json?.code !== 'rest_cookie_invalid_nonce') return first;
    await this.ctx.dispose();
    ({ ctx: this.ctx, nonce: this.nonce } = await RestSession.cookie(this.creds.username, this.creds.password));
    return send();
  }

  // No cookie, no nonce: an anonymous visitor.
  static async anonymous(): Promise<RestSession> {
    return new RestSession(await request.newContext({ baseURL: Urls.baseUrl, ignoreHTTPSErrors: true }), '', 0);
  }

  // `route` is the REST route without the /wp-json prefix (pm/v2/projects/1).
  // Every PM request carries is_admin (query for GET, body otherwise).
  call(method: string, route: string, body: Record<string, unknown> = {}): Promise<RestResult> {
    return this.withRelogin(() => this.send(method, route, body));
  }

  private async send(method: string, route: string, body: Record<string, unknown>): Promise<RestResult> {
    const headers: Record<string, string> = this.nonce ? { 'X-WP-Nonce': this.nonce } : {};
    const url = `/?rest_route=/${route.replace(/^\//, '')}`;
    const res =
      method === 'GET'
        ? await this.ctx.get(url, { headers, params: { is_admin: 1, ...(body as Record<string, string>) } })
        : await this.ctx.fetch(url, { method, headers, data: { is_admin: 1, ...body } });
    const text = await res.text();
    let json = null;
    try {
      json = JSON.parse(text);
    } catch {
      // non-JSON body (a file download) stays in `text`
    }
    return { status: res.status(), json, text };
  }

  // Multipart upload of one text file (the field is `file`, like the app sends).
  upload(route: string, name: string, content: string, fields: Record<string, string> = {}): Promise<RestResult> {
    return this.withRelogin(() => this.sendFile(route, name, content, fields));
  }

  private async sendFile(route: string, name: string, content: string, fields: Record<string, string>): Promise<RestResult> {
    const res = await this.ctx.post(`/?rest_route=/${route.replace(/^\//, '')}`, {
      headers: { 'X-WP-Nonce': this.nonce },
      multipart: { is_admin: '1', ...fields, file: { name, mimeType: 'text/plain', buffer: Buffer.from(content) } },
    });
    const text = await res.text();
    let json = null;
    try {
      json = JSON.parse(text);
    } catch {
      // keep text
    }
    return { status: res.status(), json, text };
  }

  // GET any URL (an uploads URL, a download link) with this session's cookies.
  async raw(url: string): Promise<{ status: number; text: string }> {
    const res = await this.ctx.get(url, { maxRedirects: 0 });
    return { status: res.status(), text: await res.text() };
  }

  async dispose(): Promise<void> {
    await this.ctx.dispose();
  }
}

// Body `data` of a 2xx response, or throw with the status and body: seeding
// must not fail silently.
// eslint-disable-next-line @typescript-eslint/no-explicit-any
export function ok(r: RestResult, what: string): any {
  if (r.status >= 300) throw new Error(`${what}: HTTP ${r.status} ${r.text.slice(0, 300)}`);
  return r.json?.data ?? r.json;
}
