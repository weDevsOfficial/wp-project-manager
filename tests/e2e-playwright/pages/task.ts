import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors, TestIds } from './selectors';

export class TaskPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  // An empty list shows an "Add a task" button; once the form is open (or the
  // list already has tasks and the form stayed open) the input shows instead.
  // Wait for either, then open the form only if it is not open yet.
  async quickAdd(title: string) {
    await this.waitForIdle();
    const reveal = this.page.locator(Selectors.task.quickAddReveal).first();
    const input = this.page.locator(Selectors.task.quickAddInput).first();
    await reveal.or(input).first().waitFor();
    if (!(await input.isVisible())) await reveal.click();
    await input.fill(title);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/tasks') && r.request().method() === 'POST',
      ),
      this.validateAndClick(Selectors.task.quickAddSubmit),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.taskRow(title).waitFor();
  }

  // The task row whose title contains `title`.
  taskRow(title: string) {
    return this.byTestId(TestIds.taskRow, title).first();
  }

  async openTask(title: string) {
    await this.taskRow(title).getByTestId(TestIds.taskTitle).click();
    const sheet = this.page.locator(Selectors.task.detailSheet).first();
    await sheet.waitFor();
    await this.waitForIdle(sheet);
  }

  // The detail sheet is a modal Sheet; close it before touching rows underneath.
  // Callers run after the sheet finished opening or closing, so its state is settled.
  async closeSheetIfOpen() {
    const sheet = this.page.locator(Selectors.task.detailSheet).first();
    if (await sheet.isVisible()) {
      // A picker popover stays mounted for its 150ms exit animation after a pick;
      // Escape in that window only dismisses the popover, so wait for it to go.
      await expect(this.page.locator(Selectors.task.attributePickerOption)).toHaveCount(0);
      await this.page.keyboard.press('Escape');
      await expect(sheet).toBeHidden();
    }
  }

  // No native date input: reveal the dates editor, pick Today as the Due day, Save.
  // (Uses the calendar's "Today" button — the specific date value isn't asserted.)
  async setDueDateToday() {
    await this.validateAndClick(Selectors.task.setDatesButton);
    await this.page.locator(Selectors.task.dueDateTrigger).first().click();
    await this.page.locator(Selectors.task.calendarToday).click();
    await expect(this.page.locator(Selectors.task.calendarToday)).toBeHidden();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/update') && r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.task.datesSaveButton).first().click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.locator(Selectors.task.datesSaveButton)).toBeHidden();
  }

  async assignUser(username: string) {
    await this.page.locator(Selectors.task.addAssigneeButton).first().click();
    const search = this.page.locator(Selectors.task.assigneeSearchInput).first();
    await search.waitFor();
    await search.fill(username);
    await this.waitForIdle(this.page.locator(Selectors.task.detailSheet));
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/update') && r.request().method() === 'POST',
      ),
      this.byTestId(TestIds.taskSheetMemberOption, username).first().click(),
    ]);
    expect(response.ok()).toBeTruthy();
  }

  async editDescription(text: string) {
    await this.validateAndClick(Selectors.task.descEditButton);
    const editor = this.page.locator(Selectors.task.descEditor).first();
    await editor.click();
    await editor.fill(text);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/update') && r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.task.descSaveButton).first().click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.locator(Selectors.task.descSaveButton)).toBeHidden();
  }

  // Duplicate lives in the row's action dropdown, not in the detail sheet.
  async duplicate(title: string) {
    await this.closeSheetIfOpen();
    const row = this.taskRow(title);
    await row.hover();
    await row.getByTestId(TestIds.taskActions).click();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/duplicate') && r.request().method() === 'POST',
      ),
      this.page.getByTestId(TestIds.taskMenuDuplicate).click(),
    ]);
    expect(response.ok()).toBeTruthy();
  }

  // Status is a circle button, not a checkbox input.
  async toggleComplete(title: string) {
    await this.closeSheetIfOpen();
    const row = this.taskRow(title);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/change-status') && r.request().method() === 'POST',
      ),
      row.getByTestId(TestIds.taskStatus).click(),
    ]);
    expect(response.ok()).toBeTruthy();
  }

  async deleteTask(title: string) {
    await this.closeSheetIfOpen();
    const row = this.taskRow(title);
    await row.hover();
    await row.getByTestId(TestIds.taskActions).click();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/delete') && r.request().method() === 'POST',
      ),
      this.page.getByTestId(TestIds.taskMenuDelete).click(),
    ]);
    expect(response.ok()).toBeTruthy();
  }

  // Detail sheet must be open. Opens the Milestone dropdown, picks the milestone,
  // waits for the attach-tasks POST that persists the link.
  async assignMilestone(title: string) {
    await this.page.locator(Selectors.task.milestoneTrigger).first().click();
    // The picker re-fetches the project's milestones each time it opens.
    await this.byTestId(TestIds.attributePickerOption, title).first().waitFor();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/attach-tasks') && r.request().method() === 'POST',
      ),
      this.byTestId(TestIds.attributePickerOption, title).first().click(),
    ]);
    expect(response.ok()).toBeTruthy();
  }

  async assertMilestoneAssigned(title: string) {
    await expect(this.page.locator(Selectors.task.milestoneTrigger)).toContainText(title);
  }

  // Detail sheet must be open. Flips the Public privacy toggle and waits for
  // the tasks/privacy POST that persists it.
  async makePrivate() {
    const toggle = this.page.locator(Selectors.task.privacyToggle);
    await expect(toggle).toHaveText('Public');
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/tasks/privacy/') && r.request().method() === 'POST',
      ),
      toggle.click(),
    ]);
    expect(response.ok()).toBeTruthy();
  }

  async assertPrivate() {
    await expect(this.page.locator(Selectors.task.privacyToggle)).toHaveText('Private');
  }

  async assertTaskVisible(title: string) {
    await expect(this.byTestId(TestIds.taskTitle, title).first()).toBeVisible();
  }

  async attachFile(localPath: string) {
    const input = this.page.locator(Selectors.task.attachFileInput).first();
    await input.setInputFiles(localPath);
  }
}
