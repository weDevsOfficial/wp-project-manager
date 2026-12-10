import { type Page, type Locator, type Response, expect } from '@playwright/test';
import { Base } from './base';
import { TestIds } from './selectors';

// Comment replies (one level), shared by the task sheet and the discussion page.
// A "thread" is a top-level comment row (pm-comment) holding the parent's text
// and its pm-comment-replies block; replies use their own pm-comment-reply-*
// ids, so the parent's pm-comment-* controls inside a thread are unambiguous.
export class CommentReplyPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  thread(parentText: string): Locator {
    return this.page
      .getByTestId(TestIds.comment)
      .filter({ hasText: parentText })
      .filter({ has: this.page.getByTestId(TestIds.commentReplies) })
      .first();
  }

  replies(parentText: string): Locator {
    return this.thread(parentText).getByTestId(TestIds.commentReply);
  }

  reply(parentText: string, replyText: string): Locator {
    return this.replies(parentText).filter({ hasText: replyText }).first();
  }

  composer(parentText: string): Locator {
    return this.thread(parentText).getByTestId(TestIds.replyComposer).locator('[contenteditable="true"]');
  }

  // Opens the composer from the parent's Reply link, or from a reply's.
  async openComposer(parentText: string, fromReplyText?: string) {
    const scope = fromReplyText ? this.reply(parentText, fromReplyText) : this.thread(parentText);
    await scope.getByTestId(TestIds.replyLink).first().click();
    await this.composer(parentText).waitFor();
  }

  // Types after the pre-filled mention. The composer autofocuses with the caret
  // at the end, but under load that can land after typing starts, so focus it
  // and move to the end of its line first.
  async send(parentText: string, text: string): Promise<Response> {
    const composer = this.composer(parentText);
    await composer.focus();
    await this.page.keyboard.press('End');
    await this.page.keyboard.type(text);
    await expect(composer).toContainText(text);
    const [response] = await Promise.all([
      this.page.waitForResponse(
        (r) => /\/comments$/.test(new URL(r.url()).pathname) && r.request().method() === 'POST',
      ),
      this.thread(parentText).getByTestId(TestIds.replySend).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
    return response;
  }

  // Pin a row by position: matching by text breaks once the editor clears it.
  private async pinnedReply(parentText: string, replyText: string): Promise<Locator> {
    const texts = await this.replies(parentText).allInnerTexts();
    const index = texts.findIndex((t) => t.includes(replyText));
    expect(index, `reply "${replyText}" in thread`).toBeGreaterThanOrEqual(0);
    return this.replies(parentText).nth(index);
  }

  async editReply(parentText: string, replyText: string, newText: string) {
    const row = await this.pinnedReply(parentText, replyText);
    await row.hover();
    await row.getByTestId(TestIds.replyEdit).click();
    const editor = row.getByTestId(TestIds.replyEditor).locator('[contenteditable="true"]');
    await editor.waitFor();
    await editor.click();
    await this.page.keyboard.press('ControlOrMeta+a');
    await this.page.keyboard.press('Backspace');
    await this.page.keyboard.type(newText);
    const [response] = await Promise.all([
      this.page.waitForResponse(
        (r) => r.url().includes('/comments/') && !r.url().includes('/delete') && r.request().method() === 'POST',
      ),
      row.getByTestId(TestIds.replySave).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }

  async deleteReply(parentText: string, replyText: string) {
    const row = this.reply(parentText, replyText);
    await row.hover();
    const [response] = await Promise.all([
      this.page.waitForResponse((r) => r.url().includes('/comments/') && r.url().includes('/delete')),
      row.getByTestId(TestIds.replyDelete).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }

  // Clicks the PARENT's delete; the in-app confirm opens because it has replies.
  async clickDeleteParent(parentText: string) {
    const thread = this.thread(parentText);
    await thread.hover();
    await thread.getByTestId(TestIds.commentDelete).click();
    await this.page.getByTestId(TestIds.confirmDialog).waitFor();
  }

  async confirmDialogText(): Promise<string> {
    return this.page.getByTestId(TestIds.confirmDialog).innerText();
  }

  async cancelDialog() {
    await this.page.getByTestId(TestIds.confirmCancel).click();
    await expect(this.page.getByTestId(TestIds.confirmDialog)).toHaveCount(0);
  }

  async confirmDialog() {
    const [response] = await Promise.all([
      this.page.waitForResponse((r) => r.url().includes('/comments/') && r.url().includes('/delete')),
      this.page.getByTestId(TestIds.confirmOk).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }
}
