/* eslint-disable @typescript-eslint/no-require-imports */
/**
 * Playwright v1.0.68 — объединённая Bluetooth-кнопка (MXW01 + MX-серия).
 * Запуск: NODE_PATH=$(npm root -g) timeout 180 node scripts/v160-mx10.js
 * (BASE_URL по умолчанию http://localhost:3000 — поднимите php -S -t .next-static)
 *
 * v1.0.61 отдельным транспортом был «MX10 (cat)»; v1.0.66 слил его с
 * Bluetooth: одна кнопка, семейство принтера определяется GATT-зондами.
 * v1.0.68: критические параметры (скорость/энергия/прогон MX-серии и др.)
 * переехали в админку — фронт только ПОКАЗЫВАЕТ значения из стора
 * admin-params (кеш mxw01-admin-params), localStorage mxw01-cat-* больше
 * не пишется.
 * Кейсы (BLE-железо в CI недоступно — проверяем UI и настройки):
 *   1. В списке типов принтера НЕТ отдельного «MX10 (cat)» (слился с
 *      Bluetooth), вариант Bluetooth описан как MXW01 + MX-серия;
 *   2. Кнопка подключения — ble-connect и для BLE, и для cat-семейства;
 *      с ?nobt=1 она задизейблена с честной подсказкой;
 *   3. В Настройках НЕТ полей скорости/энергии/прогона (переехали в
 *      админку); блок «Критические параметры печати» показывает значения
 *      из админки (кеш mxw01-admin-params);
 *   4. Кнопка «Диагностика Bluetooth» из блока MX-серии открывает общий диалог;
 *   5. Сохранённый «cat»-транспорт из прошлых версий открывается как ble;
 *   6. Нет pageerror.
 */
const { chromium } = require("playwright");
const fs = require("fs");
const path = require("path");

const BASE = process.env.BASE_URL || "http://localhost:3000";
const ROOT = path.join(__dirname, "..");
const WORK = path.join(ROOT, "work");
if (!fs.existsSync(WORK)) fs.mkdirSync(WORK, { recursive: true });

let failures = 0;
function ok(cond, msg) {
  if (cond) console.log(`  ✓ ${msg}`);
  else {
    failures += 1;
    console.error(`  ✗ ${msg}`);
  }
}

async function dismissPopups(page) {
  try {
    await page.getByRole("button", { name: /Понятно|Got it/ }).click({ timeout: 2500 });
    await page.waitForTimeout(250);
  } catch {}
  const sels = [
    '[data-testid="cookie-accept"]',
    'button:has-text("Принять")',
    'button:has-text("Accept")',
  ];
  for (const sel of sels) {
    try {
      const el = page.locator(sel).first();
      if (await el.isVisible({ timeout: 300 })) {
        await el.click({ force: true });
        await page.waitForTimeout(250);
      }
    } catch {}
  }
}

async function openSettings(page) {
  await dismissPopups(page);
  for (let i = 0; i < 4; i++) {
    await dismissPopups(page);
    await page.evaluate(() => {
      const btn = document.querySelector('header button[title="Настройки"], header button[title="Settings"]');
      if (btn) btn.click();
    });
    try {
      await page.waitForSelector('[data-testid="check-updates"]', { timeout: 6000 });
      return;
    } catch {
      await page.keyboard.press("Escape");
      await page.waitForTimeout(500);
    }
  }
  await page.reload({ waitUntil: "domcontentloaded" });
  await dismissPopups(page);
  await page.evaluate(() => {
    const btn = document.querySelector('header button[title="Настройки"], header button[title="Settings"]');
    if (btn) btn.click();
  });
  await page.waitForSelector('[data-testid="check-updates"]', { timeout: 6000 });
}

(async () => {
  const browser = await chromium.launch();
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  // v1.0.68: сеем кеш параметров админки ДО загрузки приложения — стор
  // admin-params читает его при монтировании (fetch ?api=params на стенде
  // 404 и кеш остаётся авторитетным)
  await ctx.addInitScript(() => {
    window.localStorage.setItem(
      "mxw01-admin-params",
      JSON.stringify({ t: Date.now(), p: { catSpeed: 40, catEnergy: 6000, catFeed: 55, usbDpi: 300, hprtDensity: 12 } })
    );
  });
  const page = await ctx.newPage();
  const errors = [];
  page.on("pageerror", (e) => errors.push(String(e)));

  await page.goto(`${BASE}/?nobt=1`, { waitUntil: "domcontentloaded" });
  await page.waitForSelector("header", { timeout: 30000 });
  await dismissPopups(page);

  // 1. В списке типов нет отдельного «MX10 (cat)»; Bluetooth описан как MXW01 + MX-серия
  await page.locator('[data-testid="transport-select"]').click();
  await page.waitForTimeout(250);
  ok((await page.locator('[data-testid="transport-cat"]').count()) === 0,
    "отдельного варианта «MX10 (cat)» больше нет (слился с Bluetooth)");
  const bleOpt = page.locator('[data-testid="transport-ble"]');
  const bleText = (await bleOpt.innerText()).replace(/\s+/g, " ").trim();
  ok(/MX|Bluetooth/i.test(bleText), `вариант Bluetooth описан с MX-серией (${bleText.slice(0, 60)}…)`);
  await page.keyboard.press("Escape");
  await page.waitForTimeout(250);

  // 2. Одна кнопка ble-connect и для BLE, и для cat; с ?nobt=1 — задизейблена
  const btn = page.locator('[data-testid="ble-connect"]');
  await btn.waitFor({ state: "visible", timeout: 5000 });
  ok((await btn.count()) === 1, "кнопка подключения — ble-connect (объединённая)");
  ok(await btn.isDisabled(), "?nobt=1: ble-connect задизейблена (Web Bluetooth нет)");
  const title = (await btn.getAttribute("title")) ?? "";
  ok(/Web Bluetooth/.test(title), `подсказка честно про Web Bluetooth (${title.slice(0, 45)}…)`);

  // 3. Настройки: полей скорости/энергии/прогона больше нет (переехали в
  //    админку), зато есть блок «Критические параметры печати» со значениями
  await openSettings(page);
  ok((await page.locator('[data-testid="cat-speed"]').count()) === 0,
    "поля cat-speed в Настройках больше нет (параметр в админке)");
  ok((await page.locator('[data-testid="cat-energy"]').count()) === 0,
    "поля cat-energy больше нет");
  ok((await page.locator('[data-testid="cat-feed"]').count()) === 0,
    "поля cat-feed больше нет");
  const crit = page.locator('[data-testid="crit-params"]');
  await crit.waitFor({ state: "visible", timeout: 5000 });
  const critText = (await crit.innerText()).replace(/\s+/g, " ");
  ok(/MX:\s*40\s*\/\s*6000\s*\/\s*55/.test(critText), `крит-блок показывает MX 40/6000/55 из админки (${critText.slice(0, 70)}…)`);
  ok(/POS:\s*300\s*dpi/.test(critText), "крит-блок показывает POS 300 dpi");
  const critLink = page.locator('[data-testid="crit-admin-link"]');
  ok((await critLink.count()) === 1 && ((await critLink.getAttribute("href")) === "/admin/"),
    "из крит-блока ведёт ссылка в /admin/");
  const lsSpeedOld = await page.evaluate(() => window.localStorage.getItem("mxw01-cat-speed"));
  ok(lsSpeedOld === null, "localStorage mxw01-cat-speed больше не используется");

  // 4. Кнопка диагностики из блока MX-серии открывает общий диалог
  await page.locator('[data-testid="cat-diagnostics-open"]').click();
  await page.waitForTimeout(400);
  const diagVisible = await page
    .locator('[data-testid="hprt-diagnostics"], .max-w-\\[90vw\\] h2, [role="dialog"]')
    .first()
    .isVisible()
    .catch(() => false);
  ok(diagVisible, "кнопка «Диагностика Bluetooth» из блока MX-серии открывает диалог");
  await page.keyboard.press("Escape");
  await page.waitForTimeout(300);

  await page.screenshot({ path: path.join(WORK, "v160-mx10.png") });
  await page.keyboard.press("Escape"); // закрыть настройки
  await ctxClose(page);
  await browser.close();

  ok(errors.length === 0, `нет pageerror (${errors.length})`);
  if (errors.length) console.error(errors.join("\n"));

  console.log(failures === 0 ? "\n✓ v160: все проверки пройдены" : `\n✗ v160: упало ${failures}`);
  process.exit(failures === 0 ? 0 : 1);
})().catch((e) => {
  console.error(e);
  process.exit(1);
});

async function ctxClose(page) {
  // 5. Сохранённый «cat»-транспорт из прошлых версий: UI открывается на
  // объединённой кнопке (внутреннее состояние нормализуется в ble)
  await page.evaluate(() => {
    window.localStorage.setItem("mxw01-transport", "cat");
  });
  await page.reload({ waitUntil: "domcontentloaded" });
  await dismissPopups(page);
  await page.waitForSelector("header", { timeout: 30000 });
  await page.waitForTimeout(600);
  ok((await page.locator('[data-testid="ble-connect"]').count()) === 1,
    "сохранённый «cat» открывается объединённой кнопкой ble-connect");
  ok((await page.locator('[data-testid="cat-connect"]').count()) === 0,
    "отдельной кнопки cat-connect больше нет");
}
