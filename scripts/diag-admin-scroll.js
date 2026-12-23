/* eslint-disable @typescript-eslint/no-require-imports */
/**
 * Диагностика скролла в шапке админки: меряем горизонтальные переполнения
 * страницы, шапки и nav.tabs на разных ширинах окна.
 * Запуск: node scripts/diag-admin-scroll.js  (стенд уже поднят на 8107)
 */
const { chromium } = require("playwright");

const BASE = process.env.BASE_URL || "http://127.0.0.1:8107";
const WIDTHS = [1440, 1280, 1100, 1024, 900, 768, 600, 414, 360];

(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });

  // вход
  await page.goto(BASE + "/admin/", { waitUntil: "domcontentloaded" });
  await page.waitForSelector('input[name="password"]');
  await page.fill('input[name="password"]', "adminpass99");
  await page.click('button[type="submit"]');
  await page.waitForSelector(".kpis", { timeout: 10000 });

  for (const W of WIDTHS) {
    await page.setViewportSize({ width: W, height: 900 });
    await page.goto(BASE + "/admin/?tab=dash", { waitUntil: "domcontentloaded" });
    await page.waitForTimeout(700);
    const m = await page.evaluate(() => {
      const de = document.documentElement;
      const hdr = document.querySelector("header.top");
      const nav = document.querySelector("nav.tabs");
      const row = document.querySelector(".toprow");
      const hscroll = (el) => (el ? el.scrollWidth - el.clientWidth : -1);
      return {
        pageOverscroll: de.scrollWidth - de.clientWidth,
        bodyScrollW: de.scrollWidth,
        clientW: de.clientWidth,
        hdrOver: hscroll(hdr),
        navOver: hscroll(nav),
        navScrollable: nav ? nav.scrollWidth > nav.clientWidth + 1 : -1,
        rowOver: hscroll(row),
        rowH: row ? row.getBoundingClientRect().height : -1,
        hdrH: hdr ? hdr.getBoundingClientRect().height : -1,
      };
    });
    console.log(
      `w=${String(W).padStart(4)}: pageHScroll=${m.pageOverscroll > 0 ? "+" + m.pageOverscroll : "0"}` +
      `  headerOver=${m.hdrOver}  navOver=${m.navOver}  navScrollable=${m.navScrollable}` +
      `  toprowOver=${m.rowOver}  toprowH=${m.rowH}  hdrH=${m.hdrH}`
    );
    if (W === 1280 || W === 1024 || W === 414 || W === 360) {
      await page.screenshot({ path: `work/diag-scroll-${W}.png`, fullPage: false });
    }
  }
  await browser.close();
  console.log("done");
})();
