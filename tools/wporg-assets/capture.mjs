// Renders the WordPress.org assets. Runs in the pinned Playwright image, started by run.sh:
//
//     node capture.mjs art                  icon and banner, from icon.html and banner.html
//     node capture.mjs saved <n>            the settings page after Save Changes
//     node capture.mjs test <n>             the settings page after Send test email
//     node capture.mjs page <n>             the settings page as it is
//
// <n> is the screenshot number. Everything is written to /out.

import { createRequire } from 'node:module';

const { chromium } = createRequire('/node/')('playwright-core');
const [mode, n] = process.argv.slice(2);
const browser = await chromium.launch();

async function render(file, width, height, scale, name) {
  const page = await browser.newPage({ viewport: { width, height }, deviceScaleFactor: scale });
  await page.goto(`file:///assets/${file}`);
  await page.evaluate(() => document.fonts.ready);
  if (!(await page.evaluate(() => document.fonts.check('600 16px Fraunces')))) {
    throw new Error('Fraunces did not load');
  }
  await page.screenshot({ path: `/out/${name}` });
  await page.close();
}

if (mode === 'art') {
  await render('icon.html', 128, 128, 1, 'icon-128x128.png');
  await render('icon.html', 128, 128, 2, 'icon-256x256.png');
  await render('banner.html', 772, 250, 1, 'banner-772x250.png');
  await render('banner.html', 772, 250, 2, 'banner-1544x500.png');
} else {
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 }, deviceScaleFactor: 2 });
  await page.goto('http://localhost/wp-login.php');
  await page.fill('#user_login', 'admin');
  await page.fill('#user_pass', 'example-password');
  await Promise.all([page.waitForNavigation(), page.click('#wp-submit')]);
  await page.goto('http://localhost/wp-admin/options-general.php?page=missivus');

  if (mode === 'saved') {
    await Promise.all([page.waitForNavigation(), page.click('form[action="options.php"] [type="submit"]')]);
  } else if (mode === 'test') {
    await page.fill('#missivus_test_recipient', 'you@example.com');
    await Promise.all([page.waitForNavigation(), page.getByRole('button', { name: 'Send test email' }).click()]);
  }

  await page.mouse.move(0, 899);
  await page.screenshot({ path: `/out/screenshot-${n}.png` });
}

await browser.close();
