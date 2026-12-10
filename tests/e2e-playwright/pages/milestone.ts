import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors, TestIds } from './selectors';

export class MilestonePage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async open(projectId: string) {
    await this.navigateToURL(`${this.pmHome}#/projects/${projectId}/milestones`);
    await this.waitForPmSpa();
  }

  async create(title: string, description = '') {
    await this.waitForIdle();
    await this.validateAndClick(Selectors.milestone.newButton);
    await this.validateAndFillStrings(Selectors.milestone.titleInput, title);
    if (description) {
      const editor = this.page.locator(Selectors.milestone.descriptionEditor).first();
      await editor.click();
      await editor.fill(description);
    }
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/milestones') && r.request().method() === 'POST',
      ),
      this.validateAndClick(Selectors.milestone.saveButton),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.getByTestId(TestIds.milestoneDialog)).toBeHidden();
  }

  async assertVisible(title: string) {
    await expect(this.byTestId(TestIds.milestoneTitle, title).first()).toBeVisible();
  }

  async assertNotVisible(title: string) {
    await expect(this.byTestId(TestIds.milestoneTitle, title)).toHaveCount(0);
  }

  // The milestone card whose title contains `title`.
  card(title: string) {
    return this.page
      .getByTestId(TestIds.milestoneCard)
      .filter({ has: this.byTestId(TestIds.milestoneTitle, title) })
      .first();
  }

  private async openMenu(title: string) {
    await this.card(title).getByTestId(TestIds.milestoneActions).click();
  }

  async editTitle(oldTitle: string, newTitle: string) {
    await this.openMenu(oldTitle);
    await this.page.locator(Selectors.milestone.editItem).first().click();
    const input = this.page.locator(Selectors.milestone.titleInput).first();
    await input.waitFor();
    await input.fill(newTitle);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) =>
          r.url().includes('/milestones/') &&
          r.url().includes('/update') &&
          r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.milestone.editSaveButton).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.getByTestId(TestIds.milestoneDialog)).toBeHidden();
  }

  async remove(title: string) {
    await this.openMenu(title);
    await this.page.locator(Selectors.milestone.deleteItem).first().click();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/milestones/') && r.url().includes('/delete'),
      ),
      this.page.locator(Selectors.milestone.confirmDelete).first().click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.getByTestId(TestIds.confirmDialog)).toBeHidden();
  }

  // Complete toggle lives in the milestone card's action dropdown ("Mark Complete").
  async toggleComplete(title: string) {
    await this.card(title).getByTestId(TestIds.milestoneActions).click();
    // The same item reads "Mark Incomplete" on a done milestone.
    await expect(this.page.locator(Selectors.milestone.markComplete)).toHaveText('Mark Complete');
    const [response] = await Promise.all([
      this.waitForApi(
        (r) =>
          r.url().includes('/milestones/') &&
          r.url().includes('/update') &&
          r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.milestone.markComplete).click(),
    ]);
    expect(response.ok()).toBeTruthy();
  }
}
