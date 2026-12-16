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
    if (await search.inputValue()) await this.searchProject('');
  }

  // The project list GET the search box fires (debounced) after typing `text`.
  // The sidebar also GETs advanced/projects, without project_meta or a title.
  private isProjectListFetch(r: { url(): string; request(): { method(): string } }, text: string) {
    const q = new URL(r.url()).searchParams;
    return /\/pm\/v2\/advanced\/projects\?/.test(r.url()) && r.request().method() === 'GET' && q.get('project_meta') === 'all' && (q.get('title') ?? '') === text;
  }

  async createProject(title: string, description = '') {
    await this.openProjectsList();
    await this.validateAndClick(Selectors.pmProjectList.newProjectButton);
    // The create sheet has no description field; `description` is kept for callers.
    void description;
    await this.validateAndFillStrings(Selectors.project.titleInput, title);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/pm/v2/projects') && r.request().method() === 'POST',
      ),
      this.validateAndClick(Selectors.project.createSubmit),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.locator(Selectors.project.titleInput)).toBeHidden();
    await this.waitForIdle();
  }

  async assertProjectVisible(title: string) {
    await expect(this.byTestId(TestIds.projectTitle, title).first()).toBeVisible();
  }

  async assertProjectNotVisible(title: string) {
    await expect(this.byTestId(TestIds.projectTitle, title)).toHaveCount(0);
  }

  async openProject(title: string) {
    await this.byTestId(TestIds.projectTitle, title).first().click();
    await this.page.waitForURL(/#\/projects\/\d+/);
    await this.waitForIdle();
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
    await this.waitForPmSpa();
  }

  // Types into the search box and waits for the list it re-fetches.
  async searchProject(text: string) {
    await Promise.all([
      this.waitForApi((r) => this.isProjectListFetch(r, text)),
      this.validateAndFillStrings(Selectors.project.searchInput, text),
    ]);
    await this.waitForIdle();
  }

  // Open the per-card action dropdown (star/complete/delete live on the list card).
  async openProjectMenu(title: string) {
    const card = this.byTestId(TestIds.projectCard, title).first();
    await card.waitFor();
    await card.hover();
    await card.getByTestId(TestIds.projectActions).click();
    await this.page.getByTestId(TestIds.projectMenuEdit).waitFor();
  }

  async edit(oldTitle: string, newTitle: string) {
    await this.openProjectMenu(oldTitle);
    await this.page.getByTestId(TestIds.projectMenuEdit).click();
    const input = this.page.locator(Selectors.project.titleInput).first();
    await input.waitFor();
    await input.fill(newTitle);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => /\/projects\/\d+\/update/.test(r.url()) && r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.project.createSubmit).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.locator(Selectors.project.titleInput)).toBeHidden();
  }

  async starProject(title: string) {
    const card = this.byTestId(TestIds.projectCard, title).first();
    await card.waitFor();
    await card.hover();
    const [response] = await Promise.all([
      this.waitForApi(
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
      this.waitForApi(
        (r) => r.url().includes('/update') && r.request().method() === 'POST',
      ),
      this.page.getByTestId(TestIds.projectMenuStatus).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await this.waitForIdle();
  }

  async deleteProject(title: string) {
    await this.openProjectMenu(title);
    await this.page.getByTestId(TestIds.projectMenuDelete).click();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/delete') && r.request().method() === 'POST',
      ),
      this.page.locator(Selectors.project.confirmDelete).click(),
    ]);
    expect(response.ok()).toBeTruthy();
    await expect(this.page.getByTestId(TestIds.projectDeleteDialog)).toBeHidden();
    await this.waitForIdle();
  }
}
