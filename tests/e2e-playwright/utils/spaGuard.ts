import type { Page } from '@playwright/test';

// The PM app is a React SPA: after it boots, clicks, saves and navigation must
// never load a new document. Loads the test asks for (goto, reload, back,
// forward) are allowed; any other load from one PM screen to another is a
// violation, reported by the next page-object action or wait.

type GuardState = { pending: number; lastWasPm: boolean; violations: string[] };

const states = new WeakMap<Page, GuardState>();
const isPmScreen = (url: string) => /[?&]page=pm_/.test(url);

export function guardSpa(page: Page): void {
  if (states.has(page)) return;
  const state: GuardState = { pending: 0, lastWasPm: false, violations: [] };
  states.set(page, state);

  for (const method of ['goto', 'reload', 'goBack', 'goForward'] as const) {
    const original = (page[method] as (...args: unknown[]) => Promise<unknown>).bind(page);
    // Allow loads only while the call runs: a hash-only goto fires no load, so a
    // plain counter would keep its allowance and hide a later violation.
    (page as unknown as Record<string, unknown>)[method] = async (...args: unknown[]) => {
      state.pending++;
      try {
        return await original(...args);
      } finally {
        await page.waitForLoadState('load').catch(() => undefined);
        state.pending--;
      }
    };
  }

  page.on('load', () => {
    const url = page.url();
    const pm = isPmScreen(url);
    if (state.pending === 0 && pm && state.lastWasPm) state.violations.push(url);
    state.lastWasPm = pm;
  });
}

export function assertNoFullPageLoad(page: Page): void {
  const state = states.get(page);
  if (!state || state.violations.length === 0) return;
  const urls = state.violations.splice(0);
  throw new Error(`SPA guard: full page load inside the PM app (${urls.join(', ')})`);
}
