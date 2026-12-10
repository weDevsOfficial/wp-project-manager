import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors, TestIds } from './selectors';

export class ProjectPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  // PM opens on the Dashboard since 4.1.0, so go to the project list itself.
  // The list keeps its search text across in-app navigation, so clear it to
  // start from the unfiltered list.
  async openProjectsList() {
    await this.navigateToURL(`${this.pmHome}#/projects`);
    await this.waitForPmSpa();
    const search = this.page.locator(Selectors.project.searchInput).first();
    await search.waitFor();
    if (await search.inputValue()) {
      await search.fill('');
      await this.page.waitForTimeout(800);
    }
  }

  async createProject(title: string, description = '') {
    await this.openProjectsList();
    await this.validateAndClick(Selectors.pmProjectList.newProjectButton);
    // The create sheet has no description field; `description` is kept for callers.
    void description;
    await this.validateAndFillStrings(Selectors.project.titleInput, title);
    const [response] = await Promise.all([
      this.page.waitForResponse(
        (r) => r.url().includes('/pm/v2/projects') && r.request().method() === 'POST',
      ),
      this.validateAndClick(Selectors.project.createSubmit),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }

  async assertProjectVisible(title: string) {
    await expect(this.byTestId(TestIds.projectTitle, title).first()).toBeVisible();
  }

  async assertProjectNotVisible(title: string) {
    await expect(this.byTestId(TestIds.projectTitle, title)).toHaveCount(0);
  }

  async openProject(title: string) {
    const card = this.byTestId(TestIds.projectTitle, title).first();
    // The list shows 10 projects a page and earlier runs leave many behind, so a
    // new project can sit past page one: find it through the server-side search.
    if (!(await card.waitFor({ timeout: 5000 }).then(() => true).catch(() => false))) {
      await Promise.all([
        this.page.waitForResponse(
          (r) => r.url().includes('/pm/v2/projects') && r.url().includes('title=') && r.request().method() === 'GET',
        ),
        this.page.getByTestId(TestIds.projectsSearch).fill(title),
      ]);
    }
    await card.click();
    await this.waitForLoading();
  }

  // Returns the numeric project id from the current URL (after openProject).
  currentProjectId(): string {
    const match = this.page.url().match(/projects\/(\d+)/);
    if (!match) throw new Error(`Could not extract project id from URL: ${this.page.url()}`);
    return match[1];
  }

  // Switch directly to a project by id via the hash router (no list re-click).
  async switchToProjectById(id: string) {
    await this.navigateToURL(`${this.pmHome}#/projects/${id}/task-lists`);
    await this.page.waitForSelector(Selectors.pmRoot, { timeout: 60000 });
    await this.waitForLoading();
    await this.page.waitForTimeout(1200);
  }

  async searchProject(text: string) {
    await this.validateAndFillStrings(Selectors.project.searchInput, text);
    await this.page.waitForTimeout(500);
  }

  // Open the per-card action dropdown (star/complete/delete live on the list card).
  async openProjectMenu(title: string) {
    const card = this.byTestId(TestIds.projectCard, title).first();
    await card.waitFor();
    await card.hover();
    await card.getByTestId(TestIds.projectActions).click();
    await this.page.waitForTimeout(300);
  }

  async edit(oldTitle: string, newTitle: string) {
    await this.openProjectMenu(oldTitle);
    await this.page.getByTestId(TestIds.projectMenuEdit).click();
    const input = this.page.locator(Selectors.project.titleInput).first();
    await input.waitFor();
    await input.fill(newTitle);
    const [response] = await Promise.all([
      this.page.waitForResponse(
        (r) => /\/projects\/\d+\/update/.test(r.url()) && r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.project.createSubmit).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }

  async starProject(title: string) {
    const card = this.byTestId(TestIds.projectCard, title).first();
    await card.waitFor();
    await card.hover();
    const [response] = await Promise.all([
      this.page.waitForResponse(
        (r) => r.url().includes('/favourite') && r.request().method() === 'POST',
      ),
      card.getByTestId(TestIds.projectStar).click(),
    ]);
    expect(response.ok()).toBeTruthy();
  }

  async markComplete(title: string) {
    await this.openProjectMenu(title);
    // The same item reads "Restore" on a completed project.
    await expect(this.page.getByTestId(TestIds.projectMenuStatus)).toHaveText('Complete');
    const [response] = await Promise.all([
      this.page.waitForResponse(
        (r) => r.url().includes('/update') && r.request().method() === 'POST',
      ),
      this.page.getByTestId(TestIds.projectMenuStatus).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }

  async deleteProject(title: string) {
    await this.openProjectMenu(title);
    await this.page.getByTestId(TestIds.projectMenuDelete).click();
    await this.page.waitForTimeout(400);
    const [response] = await Promise.all([
      this.page.waitForResponse(
        (r) => r.url().includes('/delete') && r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.project.confirmDelete).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForLoading();
  }
}
