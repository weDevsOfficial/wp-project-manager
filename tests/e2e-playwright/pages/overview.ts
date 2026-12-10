import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors } from './selectors';

export class OverviewPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async open(projectId: string) {
    await this.navigateToURL(`${this.pmHome}#/projects/${projectId}/overview`);
    await this.waitForLoading();
  }

  async assertRendered() {
    await expect(this.page.locator(Selectors.overview.root)).toBeVisible();
    await expect(this.page.locator(Selectors.overview.progressChart)).toBeVisible();
  }

  // The overall progress line in the header card.
  async assertProgressVisible() {
    await expect(this.page.locator(Selectors.overview.progress)).toHaveText(
      /Project progress · \d+ of \d+ tasks done/,
    );
  }

  // Members sit in the header card: avatars + "N member(s)".
  async assertTeamMembersVisible() {
    await expect(this.page.locator(Selectors.overview.members)).toHaveText(/^\d+ members?$/);
  }
}
