import { type Page } from '@playwright/test';
import { Base } from './base';
import { Urls } from '../utils/testData';
import { Selectors } from './selectors';

export class BasicLogoutPage extends Base {
  constructor(page: Page) {
    super(page);
  }

  async logout() {
    await this.navigateToURL(Urls.baseUrl + '/wp-login.php?action=logout');
    // Without a nonce WP asks "Do you really want to log out?" first; wait for
    // that link or the login form, then confirm if asked.
    const confirmLink = this.page.locator('a:has-text("log out")');
    const loginField = this.page.locator(Selectors.login.basicLogin.loginEmailField);
    await confirmLink.or(loginField).first().waitFor();
    if (await confirmLink.isVisible()) {
      await confirmLink.click();
      await loginField.waitFor();
    }
  }
}
