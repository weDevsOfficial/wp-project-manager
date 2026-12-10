import { expect, type Locator, type Page, type Response } from '@playwright/test';
import { TestIds } from '../pages/selectors';

// One budget for a PM server round-trip. The local site is shared with other
// suites, and under that load a single REST call can take tens of seconds.
export const API_TIMEOUT = 60_000;

// Every wait on a REST response goes through here so it gets API_TIMEOUT.
export function waitForApi(page: Page, predicate: (r: Response) => boolean): Promise<Response> {
  return page.waitForResponse(predicate, { timeout: API_TIMEOUT });
}

// Wait until no loading placeholder (data-testid pm-loading) is left in
// `scope` (the page by default): the screen has finished fetching.
export async function waitForIdle(scope: Page | Locator): Promise<void> {
  await expect(scope.getByTestId(TestIds.loading)).toHaveCount(0, { timeout: API_TIMEOUT });
}

// Wait for the PM SPA to render its screen and finish loading it: the mount
// node, then any visible pm-* test id inside it (the app has rendered), then
// no loading placeholder left.
export async function waitForPmSpa(page: Page): Promise<void> {
  const root = page.locator('#wedevs-project-manager');
  await root.waitFor({ timeout: API_TIMEOUT });
  await root.getByTestId(/^pm-/).filter({ visible: true }).first().waitFor({ timeout: API_TIMEOUT });
  await waitForIdle(page);
}
