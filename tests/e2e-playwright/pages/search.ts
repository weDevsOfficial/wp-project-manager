import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors, TestIds } from './selectors';

export class SearchPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async openSearch() {
    await this.page.locator(Selectors.search.trigger).first().click();
    await this.page.locator(Selectors.search.input).first().waitFor();
  }

  async search(text: string) {
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('admin-topbar-search'),
      ),
      this.validateAndFillStrings(Selectors.search.input, text),
    ]);
    expect(response.ok()).toBeTruthy();
  }

  // Any result row (project, list or task) whose text contains `title`.
  result(title: string) {
    const dialog = this.page.getByTestId(TestIds.searchDialog);
    return dialog
      .getByTestId(TestIds.searchResultProject)
      .or(dialog.getByTestId(TestIds.searchResultList))
      .or(dialog.getByTestId(TestIds.searchResultTask))
      .filter({ hasText: title })
      .first();
  }

  async assertResultVisible(title: string) {
    await expect(this.result(title)).toBeVisible();
  }

  async selectResult(title: string) {
    await this.result(title).click();
    await expect(this.page.getByTestId(TestIds.searchDialog)).toBeHidden();
  }
}
