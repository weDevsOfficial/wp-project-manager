import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors, TestIds } from './selectors';

export class MyTasksPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async open() {
    await this.navigateToURL(this.pmMyTasks);
    await this.waitForPmSpa();
  }

  taskRows(title: string) {
    return this.byTestId(TestIds.myTaskRow, title);
  }

  async assertTaskRowVisible(title: string) {
    await expect(this.taskRows(title).first()).toBeVisible();
  }

  // Absence only means something once the list finished loading.
  async assertTaskRowNotVisible(title: string) {
    await this.waitForIdle();
    await expect(this.taskRows(title)).toHaveCount(0);
  }

  async assertEmpty() {
    const rows = this.page.locator(Selectors.myTasks.taskRow);
    await expect(rows).toHaveCount(0);
  }
}
