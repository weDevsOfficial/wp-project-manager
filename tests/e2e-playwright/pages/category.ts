import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors, TestIds } from './selectors';

export class CategoryPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async create(name: string) {
    await this.openCategoriesPage();
    await this.validateAndClick(Selectors.category.newButton);
    const input = this.page.locator(Selectors.category.newInput).first();
    await input.waitFor();
    await input.fill(name);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/categories') && r.request().method() === 'POST',
      ),
      this.validateAndClick(Selectors.category.submit),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.getByTestId(TestIds.categorySheet)).toBeHidden();
    await this.waitForIdle();
  }

  async openCategoriesPage() {
    await this.navigateToURL(this.pmCategories);
    await this.waitForPmSpa();
  }

  async assertVisible(name: string) {
    await expect(this.byTestId(TestIds.categoryName, name).first()).toBeVisible();
  }

  async assertNotVisible(name: string) {
    await expect(this.byTestId(TestIds.categoryName, name)).toHaveCount(0);
  }

  private async openRowMenu(name: string) {
    // The "…" trigger is opacity-0 until the row is hovered — hover first.
    const row = this.byTestId(TestIds.categoryRow, name).first();
    await row.scrollIntoViewIfNeeded();
    await row.hover();
    await row.getByTestId(TestIds.categoryActions).click({ force: true });
    await this.page.locator(Selectors.categoryCrud.editItem).first().waitFor();
  }

  async rename(oldName: string, newName: string) {
    await this.openRowMenu(oldName);
    await this.page.locator(Selectors.categoryCrud.editItem).first().click();
    const input = this.page.locator(Selectors.category.newInput).first();
    await input.waitFor();
    await input.fill(newName);
    // The dialog input submits (handleSave → categories/{id}/update) on Enter;
    // the edit button reads "Update Category", not "Save".
    const [response] = await Promise.all([
      this.waitForApi(
        (r) =>
          r.url().includes('/categories/') &&
          r.url().includes('/update') &&
          r.request().method() === 'POST',
      ),
      input.press('Enter'),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.getByTestId(TestIds.categorySheet)).toBeHidden();
    await this.waitForIdle();
  }

  async remove(name: string) {
    await this.openRowMenu(name);
    await this.page.locator(Selectors.categoryCrud.deleteItem).first().click();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/categories/') && r.url().includes('/delete'),
      ),
      this.page.locator(Selectors.categoryCrud.confirmDelete).first().click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.getByTestId(TestIds.confirmDialog)).toBeHidden();
    await this.waitForIdle();
  }
}
