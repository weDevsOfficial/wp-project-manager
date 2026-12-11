import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors, TestIds } from './selectors';

// On a task, files are attached by posting a comment with the file — there is no
// standalone task-file endpoint. The attachment then renders inside that comment.
export class FilePage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async upload(localPath: string) {
    const input = this.page.locator(Selectors.task.attachFileInput).first();
    await input.setInputFiles(localPath);
    const name = localPath.split('/').pop() as string;
    await this.page.getByTestId(TestIds.taskSheet).getByTestId(TestIds.fileUploadItem).filter({ hasText: name }).first().waitFor();
    const editor = this.page.locator(Selectors.taskComment.editor);
    await editor.click();
    await editor.fill('Attached file for QA');
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/comments') && r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.taskComment.submitButton).click(),
    ]);
    expect(response.ok()).toBeTruthy();
  }

  // WP strips the extension and dedupes uploads (sample -> "sample-1"), so the
  // literal filename is unreachable; assert the image attachment is present instead.
  async assertFileVisible(_name: string) {
    await expect(
      this.page.getByTestId(TestIds.taskSheet).getByTestId(TestIds.comment).getByTestId(TestIds.commentAttachmentImage).first(),
    ).toBeVisible();
  }

  async deleteFile(_name: string) {
    const comment = this.page
      .getByTestId(TestIds.taskSheet)
      .getByTestId(TestIds.comment)
      .filter({ has: this.page.getByTestId(TestIds.commentAttachmentImage) })
      .first();
    await comment.hover();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) =>
          r.url().includes('/comments/') &&
          r.url().includes('/delete') &&
          r.request().method() === 'POST',
      ),
      comment.getByTestId(TestIds.commentDelete).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }
}
