import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors, TestIds } from './selectors';

// Drives the admin-only route guards (AdminRoute) from a NON-admin session.
export class PermissionsPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async gotoAndExpectForbidden(url: string) {
    await this.navigateToURL(url);
    // SPA mounts for any logged-in user (menu cap is `read`); the route body
    // is what the guard replaces with the Forbidden card.
    await this.waitForPmSpa();
    await expect(this.page.locator(Selectors.permissions.forbiddenHeading).first()).toBeVisible();
  }

  // Positive control: a non-admin route must render WITHOUT the Forbidden card,
  // proving the admin-route block is selective, not a blanket SPA failure.
  async gotoAndExpectAllowed(url: string) {
    await this.navigateToURL(url);
    // Rendered and done loading, so a missing Forbidden card is a real absence.
    await this.waitForPmSpa();
    await expect(this.page.locator(Selectors.permissions.forbiddenHeading)).toHaveCount(0);
  }

  async assertSpaMounted() {
    await this.waitForPmSpa();
    await expect(this.page.locator(Selectors.pmRoot)).toBeVisible();
  }

  async assertProjectNotVisible(title: string) {
    await this.waitForIdle();
    await expect(this.byTestId(TestIds.projectTitle, title)).toHaveCount(0);
  }
}
