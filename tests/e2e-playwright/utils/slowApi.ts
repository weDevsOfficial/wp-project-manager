import type { Page } from '@playwright/test';

// PM_SLOW_API_MS=2500 delays every pm/v2 and pm-pro/v2 response by that many
// milliseconds, so a run proves each screen shows its loading state, finishes
// rendering and does not double-submit on a slow host. Off when unset.
const DELAY_MS = Number(process.env.PM_SLOW_API_MS || 0);
const slowed = new WeakSet<Page>();

const isPmApi = (url: URL): boolean => {
  const route = url.searchParams.get('rest_route') ?? url.pathname;
  return /\/pm(-pro)?\/v2\//.test(route);
};

export function slowApi(page: Page): void {
  if (!DELAY_MS || slowed.has(page)) return;
  slowed.add(page);

  void page.route(isPmApi, async (route) => {
    await new Promise((resolve) => setTimeout(resolve, DELAY_MS));
    await route.continue();
  });
}
