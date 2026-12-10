import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors, TestIds } from './selectors';

export class DiscussionPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async create(title: string, body: string) {
    await this.waitForIdle();
    await this.validateAndClick(Selectors.discussion.newButton);
    await this.validateAndFillStrings(Selectors.discussion.titleInput, title);
    const editor = this.page.locator(Selectors.discussion.bodyEditor).first();
    await editor.click();
    await editor.fill(body);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/discussion-boards') && r.request().method() === 'POST',
      ),
      this.validateAndClick(Selectors.discussion.submitButton),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.locator(Selectors.discussion.titleInput)).toBeHidden();
  }

  async assertVisible(title: string) {
    await expect(this.byTestId(TestIds.discussionTitle, title).first()).toBeVisible();
  }

  async assertNotVisible(title: string) {
    await expect(this.byTestId(TestIds.discussionTitle, title)).toHaveCount(0);
  }

  async open(title: string) {
    await this.byTestId(TestIds.discussionRow, title).first().click();
    await expect(this.page.getByTestId(TestIds.discussionDetailTitle)).toContainText(title);
    await this.waitForIdle();
  }

  // On the discussion detail page: open the actions menu, Delete, confirm.
  async remove() {
    await this.page.locator(Selectors.discussionCrud.menuTrigger).first().click();
    await this.page.locator(Selectors.discussionCrud.deleteItem).first().click();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/discussion-boards/') && r.url().includes('/delete'),
      ),
      this.page.locator(Selectors.discussionCrud.confirmDelete).first().click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.getByTestId(TestIds.discussionDetailTitle)).toBeHidden();
  }

  async comment(body: string) {
    const editor = this.page.locator(Selectors.discussion.commentInput).first();
    await editor.click();
    await editor.fill(body);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/comments') && r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.discussion.commentSubmit).first().click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.byTestId(TestIds.comment, body.trim()).first()).toBeVisible();
  }

  async mention(username: string) {
    const editor = this.page.locator(Selectors.discussion.commentInput).first();
    await editor.click();
    await this.page.keyboard.type('@');
    await this.page.keyboard.type(username);
    // Enter picks the highlighted suggestion, so wait for the list to show it.
    await this.byTestId(TestIds.mentionOption, username).first().waitFor();
    await this.page.keyboard.press('Enter');
  }
}
