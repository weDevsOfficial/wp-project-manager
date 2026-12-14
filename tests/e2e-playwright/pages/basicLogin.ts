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
    // wp-login.php focuses and selects the username field 200ms after load; typing
    // the password before that lands it in the username field. Let it happen first.
    await expect(user).toBeFocused({ timeout: API_TIMEOUT });
    await user.fill(username);
    await pass.fill(password);
    await expect(user).toHaveValue(username);
    await expect(pass).toHaveValue(password);
    await this.validateAndClick(Selectors.login.basicLogin.loginButton);
    // Wait for the post-login admin page: navigating on before the login POST
    // lands drops its auth cookie and bounces back to wp-login.php.
    await this.page.waitForSelector(Selectors.login.validateBasicLogin.dashboardLoaded, { timeout: API_TIMEOUT });
    await this.waitForLoading();
  }
}
