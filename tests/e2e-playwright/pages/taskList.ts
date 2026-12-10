import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors, TestIds, editable } from './selectors';

export class TaskListPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async createList(title: string, description = '') {
    await this.waitForIdle();
    await this.validateAndClick(Selectors.taskList.newButton);
    await this.validateAndFillStrings(Selectors.taskList.titleInput, title);
    if (description) {
      await this.page.locator(editable(TestIds.taskListFormDescription)).fill(description);
    }
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/task-lists') && r.request().method() === 'POST',
      ),
      this.validateAndClick(Selectors.taskList.saveButton),
    ]);
    expect(response.ok()).toBeTruthy();
    // The form shows "Creating..." until the request settles, then closes.
    await expect(this.page.getByTestId(TestIds.taskListForm)).toBeHidden();
  }

  async assertListVisible(title: string) {
    await expect(this.byTestId(TestIds.taskListTitle, title).first()).toBeVisible();
  }

  async assertListNotVisible(title: string) {
    await expect(this.byTestId(TestIds.taskListTitle, title)).toHaveCount(0);
  }

  // The header row of the list section whose title contains `title`.
  listHeader(title: string) {
    return this.byTestId(TestIds.taskListHeader, title).first();
  }

  // Rename via the section "…" menu → inline input in the header → Save (check).
  async renameList(oldTitle: string, newTitle: string) {
    await this.listHeader(oldTitle).getByTestId(TestIds.taskListOptions).click();
    await this.page.locator(Selectors.taskList.renameMenuItem).first().click();
    const input = this.page.locator(Selectors.taskList.renameInput).first();
    await input.waitFor();
    await input.fill(newTitle);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) =>
          /\/task-lists\/\d+\/update/.test(r.url()) && r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.taskList.renameSave).first().click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.locator(Selectors.taskList.renameInput)).toBeHidden();
  }

  async deleteList(title: string) {
    await this.listHeader(title).getByTestId(TestIds.taskListOptions).click();
    await this.page.locator(Selectors.taskList.deleteMenuItem).first().click();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) =>
          r.url().includes('/task-lists/') &&
          r.url().includes('/delete') &&
          r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.taskList.confirmDelete).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.getByTestId(TestIds.confirmDialog)).toBeHidden();
  }
}
