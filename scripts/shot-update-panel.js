/* eslint-disable @typescript-eslint/no-require-imports */
/**
 * Скриншот панели /update: карточка «Обновление с GitHub» после проверки релиза.
 * Запуск: NODE_PATH=$(npm root -g) node scripts/shot-update-panel.js
 * Ожидает: mock GitHub API на :8098 (MXW01_GH_API), панель на :8099.
 * Стенд собирает scripts/shot-update-panel-stand.sh.
 */
const { chromium } = require("playwright");

const BASE = "http://127.0.0.1:8099";
const OUT = process.argv[2] || "work/update-panel-shot.png";

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 780, height: 900 } });
  // первый запуск: создать пароль
  await page.goto(BASE + "/update/");
  const pw = page.locator('input[name="password"]');
  if (await pw.count()) {
    await pw.fill("secret123");
    await page.locator('input[name="password2"]').fill("secret123");
    await page.locator('button:has-text("Создать пароль")').click();
  }
  // вход
  await page.locator('input[name="password"]').fill("secret123");
  await page.locator('button:has-text("Войти")').click();
  // сохранить тестовый репозиторий и проверить релиз
  await page.locator('details summary:has-text("Настройки репозитория")').click();
  await page.locator('input[name="gh_repo"]').fill("testuser/mxw01");
  await page.locator('input[name="gh_token"]').fill("ghp_TESTTOKEN1234567890");
  await page.locator('details button:has-text("Сохранить")').click();
  await page.locator('button:has-text("Проверить обновление GIT")').click();
  await page.waitForLoadState("networkidle");
  await page.screenshot({ path: OUT, fullPage: true });
  console.log("✓ скриншот:", OUT);
  await browser.close();
})().catch((e) => { console.error(e); process.exit(1); });
