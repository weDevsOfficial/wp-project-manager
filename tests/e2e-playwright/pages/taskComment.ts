import { type Page, expect } from '@playwright/test';
import { TaskPage } from './task';
import { Selectors, TestIds } from './selectors';

// Extends TaskPage to reuse openTask; the comment editor lives inside the
// TaskDetailSheet, below the description editor (hence .last()).
export class TaskCommentPage extends TaskPage {
  constructor(page: Page) {
    super(page);
  }

  async addComment(text: string) {
    const editor = this.page.locator(Selectors.taskComment.editor);
    await editor.waitFor();
    await editor.click();
    await editor.fill(text);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/comments') && r.request().method() === 'POST',
      ),
      this.validateAndClick(Selectors.taskComment.submitButton),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }

  // Comment rows of the task sheet (the activity feed echoes comment text, so
  // never match on the whole sheet).
  comments() {
    return this.page.getByTestId(TestIds.taskSheet).getByTestId(TestIds.comment);
  }

  async assertCommentVisible(text: string) {
    await expect(this.comments().filter({ hasText: text }).first()).toBeVisible();
  }

  async assertCommentNotVisible(text: string) {
    await expect(this.comments().filter({ hasText: text })).toHaveCount(0);
  }

  async assertNoComments() {
    await this.waitForIdle(this.page.locator(Selectors.task.detailSheet));
    await expect(this.comments()).toHaveCount(0);
  }

  async assertEditedCommentVisible(text: string) {
    await expect(this.comments().filter({ hasText: text }).first()).toBeVisible();
  }

  // Comment action buttons reveal on hover; scope to the comment row so the
  // task's own Edit button isn't hit.
  async editComment(newText: string) {
    const row = this.comments().first();
    await row.hover();
    await row.getByTestId(TestIds.commentEdit).click();
    // The inline edit editor lives INSIDE the comment row (not the bottom
    // composer). Clear its existing content, then type the replacement.
    const editor = row.getByTestId(TestIds.commentEditEditor).locator('[contenteditable="true"]');
    await editor.waitFor();
    await editor.click();
    await this.page.keyboard.press('ControlOrMeta+a');
    await this.page.keyboard.press('Backspace');
    await editor.type(newText);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) =>
          r.url().includes('/comments/') &&
          !r.url().includes('/delete') &&
          r.request().method() === 'POST',
      ),
      row.getByTestId(TestIds.commentSave).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }

  async deleteComment() {
    const row = this.comments().first();
    await row.hover();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/comments/') && r.url().includes('/delete'),
      ),
      row.getByTestId(TestIds.commentDelete).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }
}
