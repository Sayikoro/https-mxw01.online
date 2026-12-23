/* eslint-disable @typescript-eslint/no-require-imports */
/**
 * Playwright v1.0.67 — модульная архитектура: вкл/выкл модулей без поломки.
 * Запуск: NODE_PATH=$(npm root -g) timeout 240 node scripts/v168-modules.js
 * (BASE_URL по умолчанию http://localhost:3000 — поднимите php -S -t .next-static)
 *
 * Кейсы:
 *   A. Настройки → «Модули»: все 5 свитчей на месте (tape/pricetag/image/
 *      hprt/pos-usb), дефолты: всё вкл, pos-usb выкл;
 *   B. выкл «Ценник» → вкладка пропала, «Лента» и приложение работают;
 *      вкл обратно → вкладка вернулась (данные не тронуты);
 *   C. выкл «HPRT» → в списке типов принтера нет пункта HPRT; выбор HPRT
 *      невозможен, Bluetooth остаётся;
 *   D. выкл ВСЕ три вкладки → честная заглушка «Все модули редактора
 *      отключены», шапка и настройки живы; возврат — всё на месте;
 *   E. состояние модулей переживает перезагрузку страницы (localStorage);
 *   F. без pageerror на всех шагах.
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
  try {
    const el = page.locator('[data-testid="cookie-accept"]').first();
    if (await el.isVisible({ timeout: 300 })) {
      await el.click({ force: true });
      await page.waitForTimeout(250);
    }
  } catch {}
}

async function openSettings(page) {
  for (let i = 0; i < 4; i++) {
    await dismissPopups(page);
    await page.evaluate(() => {
      const btn = document.querySelector('header button[title="Настройки"], header button[title="Settings"]');
      if (btn) btn.click();
    });
    try {
      await page.waitForSelector('[data-testid="module-tape"]', { timeout: 6000 });
      return;
    } catch {
      await page.keyboard.press("Escape");
      await page.waitForTimeout(500);
    }
  }
  throw new Error("Не удалось открыть Настройки (свитчи модулей)");
}

async function closeSettings(page) {
  for (let i = 0; i < 5; i++) {
    await page.keyboard.press("Escape");
    await page.waitForTimeout(450);
    const open = await page.evaluate(() => {
      const ovs = document.querySelectorAll('[data-slot="dialog-overlay"]');
      return Array.from(ovs).some((o) => o.getAttribute("data-state") === "open");
    });
    if (!open) return;
  }
}

async function setModule(page, id, on) {
  await page.waitForFunction(
    (tid) => !!document.querySelector(`[data-testid="module-${tid}"]`),
    id,
    { timeout: 8000 }
  );
  const cur = await page.evaluate(
    (tid) => document.querySelector(`[data-testid="module-${tid}"]`).getAttribute("data-state"),
    id
  );
  if ((cur === "checked") !== on) {
    await page.locator(`[data-testid="module-${id}"]`).click();
    await page.waitForTimeout(350);
  }
}

/* Вкладки «Ценник»/«Изображение» живут за стрелкой: в свернутом состоянии
 * у них aria-hidden="true" и ширина 0 — признак модуля СА ЭЛЕМЕНТ, а не
 * его геометрия. Отключение модуля удаляет элемент из DOM вовсе. */
const tabVisible = (page, aria) =>
  page.evaluate((a) => !!document.querySelector(`button[aria-label="${a}"]`), aria);

(async () => {
  const browser = await chromium.launch();
  const errors = [];
  const handle = (page) => page.on("pageerror", (e) => errors.push(String(e)));
  /* Локаль ru-RU: в свежем контексте Playwright язык приложения — EN,
   * а тест опирается на русские aria-лейблы вкладок */
  const newPage = async () => {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 }, locale: "ru-RU" });
    const page = await ctx.newPage();
    handle(page);
    return { ctx, page };
  };

  /* ---------- A: свитчи модулей и дефолты ---------- */
  {
    const { ctx, page } = await newPage();
    await page.goto(BASE, { waitUntil: "domcontentloaded" });
    await page.waitForSelector("header", { timeout: 30000 });
    await dismissPopups(page);

    await openSettings(page);
    const states = await page.evaluate(() => {
      const ids = ["tape", "pricetag", "image", "hprt", "pos-usb"];
      const out = {};
      for (const id of ids) {
        const el = document.querySelector(`[data-testid="module-${id}"]`);
        out[id] = el ? el.getAttribute("data-state") : "missing";
      }
      return out;
    });
    ok(states.tape === "checked", `A: модуль «Лента» включён по умолчанию (${states.tape})`);
    ok(states.pricetag === "checked", "A: «Ценник» включён по умолчанию");
    ok(states.image === "checked", "A: «Изображение» включён по умолчанию");
    ok(states.hprt === "checked", "A: «HPRT» включён по умолчанию");
    ok(states["pos-usb"] === "unchecked", "A: «POS-USB» выключен по умолчанию");
    const body = await page.evaluate(() => document.body.innerText);
    ok(/Модули/.test(body), "A: раздел «Модули» присутствует в Настройках");
    await closeSettings(page);
    await ctx.close();
  }

  /* ---------- B: выкл/вкл «Ценник» — вкладка исчезает и возвращается ---------- */
  {
    const { ctx, page } = await newPage();
    await page.goto(BASE, { waitUntil: "domcontentloaded" });
    await page.waitForSelector("header", { timeout: 30000 });
    await dismissPopups(page);

    ok(await tabVisible(page, "Лента — конструктор этикетки: текст, разделители, картинки, ценники"), "B: «Лента» видна");
    ok(await tabVisible(page, "Ценник — редактор ценников"), "B: «Ценник» видна (спрятана за стрелкой, но существует)");

    await openSettings(page);
    await setModule(page, "pricetag", false);
    await closeSettings(page);
    await page.waitForTimeout(400);

    ok(!(await tabVisible(page, "Ценник — редактор ценников")), "B: «Ценник» исчезла после отключения модуля");
    ok(await tabVisible(page, "Лента — конструктор этикетки: текст, разделители, картинки, ценники"), "B: «Лента» работает");

    /* Работа приложения: ввести текст в редакторе ленты */
    const editor = page.locator('[data-testid="tape-text-input"]');
    if (await editor.count()) {
      await editor.fill("модули не мешают");
      ok(true, "B: редактор ленты принимает текст при выключенном «Ценнике»");
    } else {
      const anyEditor = await page.evaluate(() => !!document.querySelector("textarea"));
      ok(anyEditor, "B: редактор ленты доступен (textarea на месте)");
    }

    await openSettings(page);
    await setModule(page, "pricetag", true);
    await closeSettings(page);
    await page.waitForTimeout(400);
    ok(await tabVisible(page, "Ценник — редактор ценников"), "B: «Ценник» вернулась после включения модуля");
    await ctx.close();
  }

  /* ---------- C: выкл «HPRT» — пункт транспорта исчезает ---------- */
  {
    const { ctx, page } = await newPage();
    await page.goto(BASE, { waitUntil: "domcontentloaded" });
    await page.waitForSelector("header", { timeout: 30000 });
    await dismissPopups(page);

    await page.locator('[data-testid="transport-select"]').click();
    await page.waitForTimeout(300);
    ok(await page.locator('[data-testid="transport-hprt"]').count() === 1, "C: HPRT есть в списке при включённом модуле");
    await page.keyboard.press("Escape");
    await page.waitForTimeout(250);

    await openSettings(page);
    await setModule(page, "hprt", false);
    await closeSettings(page);
    await page.waitForTimeout(400);

    await page.locator('[data-testid="transport-select"]').click();
    await page.waitForTimeout(300);
    ok(await page.locator('[data-testid="transport-hprt"]').count() === 0, "C: HPRT исчез из списка типов принтера");
    ok(await page.locator('[data-testid="transport-ble"]').count() === 1, "C: Bluetooth остался");
    await page.keyboard.press("Escape");
    await ctx.close();
  }

  /* ---------- D: все вкладки выкл — заглушка; приложение живо ---------- */
  {
    const { ctx, page } = await newPage();
    await page.goto(BASE, { waitUntil: "domcontentloaded" });
    await page.waitForSelector("header", { timeout: 30000 });
    await dismissPopups(page);

    await openSettings(page);
    await setModule(page, "tape", false);
    await setModule(page, "pricetag", false);
    await setModule(page, "image", false);
    await closeSettings(page);
    await page.waitForTimeout(400);

    const body = await page.evaluate(() => document.body.innerText);
    ok(/Все модули редактора отключены/.test(body), "D: заглушка «Все модули редактора отключены» показана");
    /* Шапка и настройки живы — приложение не сломалось */
    await openSettings(page);
    ok(true, "D: Настройки открываются при всех выключенных вкладках");
    await setModule(page, "tape", true);
    await setModule(page, "pricetag", true);
    await setModule(page, "image", true);
    await closeSettings(page);
    await page.waitForTimeout(400);
    ok(await tabVisible(page, "Лента — конструктор этикетки: текст, разделители, картинки, ценники"), "D: вкладки вернулись");
    await ctx.close();
  }

  /* ---------- E: перезагрузка — состояние модулей сохранено ---------- */
  {
    const { ctx, page } = await newPage();
    await page.goto(BASE, { waitUntil: "domcontentloaded" });
    await page.waitForSelector("header", { timeout: 30000 });
    await dismissPopups(page);
    await openSettings(page);
    await setModule(page, "image", false);
    await closeSettings(page);
    await page.reload({ waitUntil: "domcontentloaded" });
    await page.waitForSelector("header", { timeout: 30000 });
    await dismissPopups(page);
    await page.waitForTimeout(500);
    ok(!(await tabVisible(page, "Изображение — печать картинок")), "E: после перезагрузки «Изображение» всё ещё выключена");
    /* уборка: вернуть модуль */
    await openSettings(page);
    await setModule(page, "image", true);
    await closeSettings(page);
    await ctx.close();
  }

  await browser.close();
  ok(errors.length === 0, `F: без pageerror на всех шагах (${errors.length})`);
  if (errors.length) console.error(errors.slice(0, 3).join("\n"));
  console.log(failures === 0 ? "\n✓ v168: все проверки пройдены" : `\n✗ v168: провалено ${failures}`);
  process.exit(failures === 0 ? 0 : 1);
})().catch((e) => {
  console.error(e);
  process.exit(1);
});
