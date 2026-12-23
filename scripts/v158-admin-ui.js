/* eslint-disable @typescript-eslint/no-require-imports */
/**
 * Playwright — UI админки /admin в браузере (накопительная статистика).
 * Запуск: bash-стенд в scripts/v158-admin-ui.sh поднимает сайт+хиты,
 * затем: node scripts/v158-admin-ui.js
 *
 * Кейсы (v1.0.68+: дашборд БЕЗ реального времени — статистика копится по дням):
 *   1. Первый запуск → создание пароля → дашборд;
 *   2. KPI отрисованы СЕРВЕРОМ сразу (просмотры сегодня > 0, без ожидания fetch);
 *   3. SVG-графики нарисованы сервером (столбцы часов + 30 дней, линия);
 *   4. Топ-строки есть; лента live, спарклайн и «сейчас на сайте» УБРАНЫ;
 *   5. Живого опроса нет (setInterval отсутствует), строка «Статистика
 *      собирается по дням» с кнопкой «Обновить» на месте;
 *   6. Шапка без скролла: на 360px вкладки влезают (nav.tabs не переполняется);
 *   7. Настройки на месте, пароль маскирован; 8. Нет pageerror.
 */
const { chromium } = require("playwright");
const path = require("path");

const BASE = process.env.BASE_URL || "http://127.0.0.1:8107";
const ROOT = path.join(__dirname, "..");
const WORK = path.join(ROOT, "work");

let failures = 0;
function ok(cond, msg) {
  if (cond) console.log(`  ✓ ${msg}`);
  else { failures += 1; console.error(`  ✗ ${msg}`); }
}

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  const errors = [];
  page.on("pageerror", (e) => errors.push(String(e)));

  await page.goto(BASE + "/admin/", { waitUntil: "domcontentloaded" });

  // 1. Создание пароля
  await page.waitForSelector('input[name="password"]', { timeout: 10000 });
  await page.fill('input[name="password"]', "adminpass99");
  await page.fill('input[name="password2"]', "adminpass99");
  await page.click('button[type="submit"]');
  await page.waitForSelector(".kpis", { timeout: 10000 });
  ok(true, "пароль создан — открылся дашборд");

  // 2. KPI отрисованы сервером (значения уже в HTML, ничего не ждём)
  const vt = await page.locator(".kpis .kpi").filter({ hasText: "Просмотры сегодня" }).locator(".v").innerText();
  ok(Number(vt.replace(/\D/g, "")) > 0, `просмотры сегодня посчитаны сервером (${vt})`);
  const vy = await page.locator(".kpis .kpi").filter({ hasText: "Просмотры вчера" }).count();
  ok(vy === 1, "KPI «Просмотры вчера» на месте");
  const tot = await page.locator(".kpis .kpi").filter({ hasText: "Просмотры всего" }).locator(".sub").innerText();
  ok(/копится/.test(tot), `«Просмотры всего» помечен как накопительный (${tot})`);

  // 3. Графики (серверный SVG)
  const rectsH = await page.locator("svg[aria-label='Просмотры по часам'] rect").count();
  const rectsD = await page.locator("svg[aria-label='Просмотры и посетители за 30 дней'] rect").count();
  const line = await page.locator("svg polyline").count();
  ok(rectsH === 24, `часовой график: 24 столбца (${rectsH})`);
  ok(rectsD === 30 && line === 1, `30-дневный график: 30 столбцов + линия (${rectsD}/${line})`);

  // 4. Топы есть; live-элементы убраны
  const topRows = await page.locator(".trow").count();
  ok(topRows > 0, `топ-строки заполнены (${topRows})`);
  const gone = await page.evaluate(() => ({
    feed: !!document.querySelector("#feed"),
    spark: !!document.querySelector("#ch-spark"),
    live: document.body.innerHTML.includes("Сейчас на сайте"),
    lenta: document.body.innerHTML.includes("Лента визитов"),
  }));
  ok(!gone.feed && !gone.spark && !gone.live && !gone.lenta, "лента live, спарклайн и «сейчас на сайте» убраны");

  // 5. Живого опроса нет, накопительная строка есть
  const html = await page.content();
  ok(!html.includes("setInterval") && !html.includes("api=stats"), "живого опроса нет (нет setInterval/api=stats)");
  const dashline = await page.locator(".dashline").innerText();
  ok(/Статистика собирается по дням и просто копится/.test(dashline) && /Обновить/.test(dashline), "строка «Статистика собирается по дням» с кнопкой «Обновить»");

  // 6. Шапка без скролла на узком экране (проверка бага «скролл в шапке меню»)
  await page.setViewportSize({ width: 360, height: 780 });
  await page.goto(BASE + "/admin/?tab=dash", { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(400);
  const nav = await page.evaluate(() => {
    const n = document.querySelector("nav.tabs");
    return { over: n.scrollWidth - n.clientWidth, hdr: document.querySelector("header.top").scrollWidth - document.querySelector("header.top").clientWidth };
  });
  ok(nav.over <= 0 && nav.hdr <= 0, `вкладки влезают на 360px без скролла (navOver=${nav.over}, hdrOver=${nav.hdr})`);
  await page.screenshot({ path: path.join(WORK, "v158-admin-mobile-dash.png"), fullPage: false });

  // 7. Настройки на месте, пароль маскирован
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.goto(BASE + "/admin/?tab=settings", { waitUntil: "domcontentloaded" });
  const masked = await page.locator("text=•••••••• — хранится только хеш").count();
  ok(masked >= 1, "пароль в настройках маскирован точками");

  await page.goto(BASE + "/admin/?tab=dash", { waitUntil: "domcontentloaded" });
  await page.waitForTimeout(300);
  await page.screenshot({ path: path.join(WORK, "v158-admin-ui.png"), fullPage: true });
  await browser.close();

  ok(errors.length === 0, `нет pageerror (${errors.length})`);
  if (errors.length) console.error(errors.join("\n"));
  console.log(failures === 0 ? "\n✓ v158-admin-ui: все проверки пройдены" : `\n✗ v158-admin-ui: упало ${failures}`);
  process.exit(failures === 0 ? 0 : 1);
})();
