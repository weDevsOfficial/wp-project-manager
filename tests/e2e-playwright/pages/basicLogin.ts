import * as dotenv from 'dotenv';
dotenv.config({ quiet: true });
import { expect, test, type Page } from '@playwright/test';
import { Selectors } from './selectors';
import { API_TIMEOUT } from '../utils/waits';
import { Base } from './base';

export class BasicLoginPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async basicLogin(username: string, password: string) {
    await this.navigateToURL(this.wpAdminPage);
    // wp-admin either shows the dashboard (saved session) or redirects to the
    // login form: wait for one of them before deciding.
    const loginField = this.page.locator(Selectors.login.basicLogin.loginEmailField);
    await loginField.or(this.page.locator(Selectors.login.validateBasicLogin.dashboardLoaded)).first().waitFor();
    if (await loginField.isVisible()) {
      await this.backendLogin(username, password);
    } else {
      await this.validateBasicLogin();
    }
  }

  async basicLoginAndPmVisit(username: string, password: string) {
    await test.step('Login and visit PM', async () => {
      await this.basicLogin(username, password);
      await this.navigateToURL(this.pmHome);
      await this.waitForPmSpa();
    });
  }

  async validateBasicLogin() {
    await this.assertionValidate(Selectors.login.validateBasicLogin.dashboardLoaded);
  }

  async backendLogin(username: string, password: string) {
    const user = this.page.locator(Selectors.login.basicLogin.loginEmailField);
    const pass = this.page.locator(Selectors.login.basicLogin.loginPasswordField);
    const adminBar = this.page.locator(Selectors.login.validateBasicLogin.dashboardLoaded);
    // Parallel logins of one user (other workers, REST sessions) race on its
    // session_tokens meta: WordPress keeps one token and answers the other
    // cookie with the login form again (reauth=1). Only that case logs in again.
    for (let attempt = 1; ; attempt++) {
      // wp-login.php focuses and selects the username field 200ms after load; typing
      // the password before that lands it in the username field. Let it happen first.
      await expect(user).toBeFocused({ timeout: API_TIMEOUT });
      await user.fill(username);
      await pass.fill(password);
      await expect(user).toHaveValue(username);
      await expect(pass).toHaveValue(password);
      await this.page.evaluate(() => ((window as unknown as { pmLoginForm: boolean }).pmLoginForm = true));
      await this.validateAndClick(Selectors.login.basicLogin.loginButton);
      // Wait for the page after the login POST, not the form it was sent from.
      await expect
        .poll(() => this.page.evaluate(() => !(window as unknown as { pmLoginForm?: boolean }).pmLoginForm).catch(() => false), { timeout: API_TIMEOUT })
        .toBe(true);
      await adminBar.or(user).first().waitFor({ timeout: API_TIMEOUT });
      if ((await adminBar.isVisible()) || !this.page.url().includes('reauth=1') || attempt === 3) break;
    }
    await adminBar.waitFor({ timeout: API_TIMEOUT });
    await this.waitForLoading();
  }
}
