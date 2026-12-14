import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors } from './selectors';

export class ActivityPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async open(projectId: string) {
    await this.navigateToURL(`${this.pmHome}#/projects/${projectId}/activities`);
    await this.waitForPmSpa();
  }

  // In this build Pro is active but unlicensed, so the activity feed is
  // license-gated and redirects to the License page. Accept either the real
  // Activities feed or its License gate — both are reachable PM screens.
  // Waits for the screen: a one-shot visibility check raced the SPA render
  // under parallel load.
  async assertRendered() {
    await expect(
      this.page.locator(Selectors.activity.heading).or(this.page.locator(Selectors.activity.licenseGate)).first(),
    ).toBeVisible();
  }

  // Free route: GET projects/{id}/activities. Returns the raw JSON so a spec
  // can assert a specific action was logged (pro-independent).
  async fetchActivitiesRaw(projectId: string): Promise<string> {
    return this.page.evaluate(async (pid) => {
      const v = window.PM_Vars;
      const base = v.rest_url.replace(/\/$/, '');
      const res = await fetch(`${base}/projects/${pid}/activities?per_page=50&page=1&is_admin=${v.is_admin}`, {
        headers: { 'X-WP-Nonce': v.permission },
      });
      return res.text();
    }, projectId);
  }

  async assertContentRegion() {
    const heading = this.page.locator(Selectors.activity.heading).first();
    await heading.or(this.page.locator(Selectors.activity.licenseGate).first()).first().waitFor();
    if (await heading.isVisible()) {
      if (await this.isProActive()) {
        await this.validateAny(`${Selectors.activity.item}, ${Selectors.activity.emptyState}`);
      } else {
        await this.validateAny(Selectors.activity.upsellHeading);
      }
    } else {
      // License-gated: assert the License page content is really rendered.
      await this.validateAny(Selectors.activity.licenseGate);
    }
  }
}
