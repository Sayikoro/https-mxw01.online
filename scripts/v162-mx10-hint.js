/* eslint-disable @typescript-eslint/no-require-imports */
/**
 * Playwright v1.0.66 — объединённая Bluetooth-кнопка: автодетект и фолбэк.
 * Запуск: NODE_PATH=$(npm root -g) timeout 240 node scripts/v162-mx10-hint.js
 * (BASE_URL по умолчанию http://localhost:3000 — поднимите php -S -t .next-static)
 *
 * Реальный сценарий (бывший v1.0.62): «котиковый» клон попадает в выбор
 * объединённой Bluetooth-кнопки. В v1.0.66 баннер «переключитесь на MX10
 * (cat)» упразднён — кнопка разбирается сама:
 *   1. стаб-«клон» (ae30, ae01/ae02/ae03) молчит на зонд статуса MXW01
 *      (0xa1) — живой MXW01 отвечает всегда, значит это не MXW01;
 *   2. зонд cat (get_device_state) тоже тихо в этом стабе — тишина на оба
 *      зонда = семейство cat → подключение cat-протоколом БЕЗ ожиданий;
 *   3. сырой текст «Timeout waiting for notification» нигде не виден,
 *      баннера cat-hint больше не существует;
 *   4. отмена выбора устройства (закрыт пикер) — тихо, без тостов/чипов;
 *   5. нет pageerror.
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
  const sels = ['[data-testid="cookie-accept"]'];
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

/* Стаб «молчаливого котикового клона»: сервис ae30 (ae01/ae02/ae03),
 * записи принимаются, нотификации НЕ приходят никогда. Детект: тишина на
 * оба зонда + есть ae03 → кандидат MXW01; рукопожатие 0xa1 молчит →
 * автоматический откат к cat. */
const FAKE_BT = `
(() => {
  const mkChar = (uuid) => ({
    properties: { write: true, writeWithoutResponse: true, read: true, notify: uuid === "ae02", indicate: false },
    uuid: "0000" + uuid + "-0000-1000-8000-00805f9b34fb",
    value: null,
    writeValue: async () => {},
    writeValueWithoutResponse: async () => {},
    writeValueWithResponse: async () => {},
    readValue: async () => new DataView(new ArrayBuffer(1)),
    startNotifications: async () => mkChar(uuid),
    stopNotifications: async () => mkChar(uuid),
    addEventListener: () => {},
    removeEventListener: () => {},
  });
  const chars = { ae01: mkChar("ae01"), ae02: mkChar("ae02"), ae03: mkChar("ae03") };
  /* uuid приходит и числом (0xae30), и полной строкой — нормализуем */
  const hexOf = (u) => (typeof u === "number" ? u.toString(16) : String(u).toLowerCase().slice(4, 8));
  const service = {
    uuid: "0000ae30-0000-1000-8000-00805f9b34fb",
    getCharacteristic: async (uuid) => {
      const u = hexOf(uuid);
      if (u === "ae02") return chars.ae02;
      if (u === "ae03") return chars.ae03;
      return chars.ae01; // ae01 и всё прочее
    },
  };
  const server = {
    connected: true,
    connect: async () => server,
    disconnect: () => { server.connected = false; },
    getPrimaryService: async (uuid) => {
      const u = hexOf(uuid);
      if (u === "ae30" || u === "af30") return service;
      throw new Error("NotFoundError: service " + uuid);
    },
    getPrimaryServices: async () => [service],
    getServices: async () => [service],
  };
  const device = {
    id: "fake-mx10-clone",
    name: "MX10",
    addEventListener: () => {},
    removeEventListener: () => {},
    gatt: { connected: true, connect: () => Promise.resolve(server), disconnect: () => {} },
  };
  try {
    Object.defineProperty(navigator, "bluetooth", {
      value: { requestDevice: () => Promise.resolve(device) },
      configurable: true,
    });
  } catch {}
})();
`;

/* Стаб «пользователь закрыл пикер» */
const CANCEL_BT = `
(() => {
  try {
    Object.defineProperty(navigator, "bluetooth", {
      value: { requestDevice: () => Promise.reject(new Error("User canceled")) },
      configurable: true,
    });
  } catch {}
})();
`;

(async () => {
  const browser = await chromium.launch();
  browser.on("disconnected", () => console.log("  [dbg] БРАУЗЕР отключился"));

  /* ---------- A: молчаливый клон → авто-фолбэк MXW01 → cat --------------- */
  {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    await ctx.addInitScript(FAKE_BT);
    const page = await ctx.newPage();
    const errors = [];
    page.on("pageerror", (e) => errors.push(String(e)));
    page.on("close", () => console.log("  [dbg] страница A закрыта"));
    page.on("crash", () => console.log("  [dbg] страница A СРУШИЛАСЬ"));

    await page.goto(BASE, { waitUntil: "domcontentloaded" });
    await page.waitForSelector("header", { timeout: 30000 });
    await dismissPopups(page);

    ok((await page.locator('[data-testid="cat-hint-banner"]').count()) === 0,
      "A: баннера cat-hint больше не существует в DOM");

    // Один клик: зонды детекта (тишина на статус MXW01 → это не MXW01) →
    // cat-протокол → оранжевый чип. Без второго клика и без диалогов.
    await page.waitForFunction(() => {
      const b = document.querySelector('[data-testid="ble-connect"]');
      return b && !b.disabled;
    }, { timeout: 15000 });
    const t0 = Date.now();
    await page.locator('[data-testid="ble-connect"]').click();
    await page.waitForFunction(
      () => document.querySelectorAll("header span.bg-orange-600").length === 1,
      { timeout: 30000 }
    );
    const elapsed = Date.now() - t0;
    ok(true, `A: молчаливый клон подключён cat-протоколом автоматически (${elapsed} мс)`);
    ok(elapsed < 10000, `A: без 5-секундного ожидания MXW01-рукопожатия (${elapsed} мс < 10 с)`);

    await page.waitForTimeout(1500);
    const toastText = await page.evaluate(() => {
      const els = Array.from(document.querySelectorAll('[role="status"], [data-state] li, li[data-state]'));
      return els.map((e) => e.textContent || "").join(" | ");
    });
    ok(!/Timeout waiting for notification/.test(toastText),
      "A: сырой текст таймаута нигде не виден");

    // Диагностика (cat): профиль AE30 в журнале
    let opened = false;
    for (let i = 0; i < 4 && !opened; i++) {
      if (page.isClosed()) break;
      console.log(`  [dbg] шаг ${i}: открываю настройки`);
      await page.evaluate(() => {
        const btn = document.querySelector('header button[title="Настройки"], header button[title="Settings"]');
        if (btn) btn.click();
      });
      try {
        await page.waitForSelector('[data-testid="cat-diagnostics-open"]', { timeout: 4000 });
        // Кнопка глубоко внизу диалога — обычный клик не достаёт до вьюпорта,
        // поэтому жмём программно (React onClick срабатывает как от клика)
        await page.evaluate(() => {
          const el = document.querySelector('[data-testid="cat-diagnostics-open"]');
          el?.scrollIntoView({ block: "center" });
          el?.click();
        });
        opened = true;
      } catch (e) {
        if (page.isClosed()) break;
        await page.keyboard.press("Escape");
        await page.waitForTimeout(500);
      }
    }
    await page.waitForTimeout(600);
    const body = await page.evaluate(() => document.body.innerText);
    ok(/AE30 \(cat/.test(body), "A: cat-транспорт поднял профиль AE30 (журнал диагностики; v1.0.67 — warm или полный)");

    await page.screenshot({ path: path.join(WORK, "v162-switched.png") });
    await ctx.close();

    ok(errors.length === 0, `A: нет pageerror (${errors.length})`);
    if (errors.length) console.error(errors.join("\n"));
  }

  /* ---------- B: отмена выбора устройства — тихо ------------------------- */
  {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    await ctx.addInitScript(CANCEL_BT);
    const page = await ctx.newPage();
    const errors = [];
    page.on("pageerror", (e) => errors.push(String(e)));

    await page.goto(BASE, { waitUntil: "domcontentloaded" });
    await page.waitForSelector("header", { timeout: 30000 });
    await dismissPopups(page);

    await page.waitForFunction(() => {
      const b = document.querySelector('[data-testid="ble-connect"]');
      return b && !b.disabled;
    }, { timeout: 15000 });
    await page.locator('[data-testid="ble-connect"]').click();
    await page.waitForTimeout(3000);
    ok((await page.locator('[data-testid="cat-hint-banner"]').count()) === 0,
      "B: баннера нет (и не будет)");
    ok((await page.locator("header span.bg-orange-600").count()) === 0 &&
       (await page.locator("header span.bg-green-500").count()) === 0,
      "B: при отмене выбора чипы не появляются");
    const toastText = await page.evaluate(() => {
      const els = Array.from(document.querySelectorAll('[role="status"], [data-state] li, li[data-state]'));
      return els.map((e) => e.textContent || "").join(" | ");
    });
    ok(!/hprt-ble/.test(toastText), "B: внутренние коды транспорта не светятся в тостах");

    await ctx.close();
    ok(errors.length === 0, `B: нет pageerror (${errors.length})`);
  }

  await browser.close();

  console.log(failures === 0 ? "\n✓ v162: все проверки пройдены" : `\n✗ v162: упало ${failures}`);
  process.exit(failures === 0 ? 0 : 1);
})();
