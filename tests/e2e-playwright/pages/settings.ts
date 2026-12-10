import { type Page, expect } from '@playwright/test';
import { Base } from './base';
import { Selectors } from './selectors';

export class SettingsPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async open() {
    await this.navigateToURL(this.pmSettings);
    await this.waitForPmSpa();
  }

  async openAiTab() {
    await this.open();
    await this.validateAndClick(Selectors.settings.aiTab);
    await this.page.locator(Selectors.settings.saveButton).first().waitFor();
    await this.waitForIdle();
  }

  // provider kept for signature parity; the shadcn default (OpenAI) is used.
  async saveAiConfig(_provider: string, apiKey: string) {
    // A saved key shows a "Change API Key" button; otherwise the key input
    // shows. Wait for whichever the tab renders, then open the input if needed.
    const changeKey = this.page.locator(Selectors.settings.aiChangeKeyButton).first();
    const keyInput = this.page.locator(Selectors.settings.aiApiKeyInput).first();
    await changeKey.or(keyInput).first().waitFor();
    if (!(await keyInput.isVisible())) await changeKey.click();
    await keyInput.waitFor();
    await keyInput.fill(apiKey);
    const [response] = await Promise.all([
      this.waitForApi(
        (r) => r.url().includes('/settings/ai') && r.request().method() === 'POST',
      ),
      this.validateAndClick(Selectors.settings.saveButton),
    ]);
    expect(response.ok()).toBeTruthy();
  }

  async saveGeneral() {
    // Save Changes is disabled until a change makes the form dirty. The General
    // switches are Pro-only (rendered when PM_Vars.is_pro), so in Free mode
    // dirty a free number field instead.
    if (await this.isProActive()) {
      await this.page.locator(Selectors.settings.generalSwitch).first().click();
    } else {
      const numInput = this.page.locator(Selectors.settings.generalNumberField).first();
      await numInput.waitFor();
      // Re-saving the stored value leaves the form clean (Save stays disabled), so
      // always pick a value that differs from the current one.
      await numInput.fill((await numInput.inputValue()) === '15' ? '16' : '15');
    }
    await expect(this.page.locator(Selectors.settings.saveButton).first()).toBeEnabled();
    const [response] = await Promise.all([
      this.waitForApi(
        (r) =>
          r.url().includes('/pm/v2/settings') &&
          !r.url().includes('/ai') &&
          r.request().method() === 'POST',
      ),
      this.validateAndClick(Selectors.settings.saveButton),
    ]);
    expect(response.ok()).toBeTruthy();
  }
}
