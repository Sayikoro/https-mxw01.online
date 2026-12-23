/* eslint-disable @typescript-eslint/no-require-imports */
/**
 * Playwright v1.0.67 — «тёплая» передача GATT-сессии детекта cat-транспорту.
 * Запуск: NODE_PATH=$(npm root -g) timeout 240 node scripts/v167-mx-warm-handover.js
 * (BASE_URL по умолчанию http://localhost:3000 — поднимите php -S -t .next-static)
 *
 * Живой отчёт пользователя (v1.0.66): «при подключении котиковых принтеров
 * выдаёт ошибку, что профиль есть, но подключения нет». Причина: детект
 * открывал свою GATT-сессию, ЗАКРЫВАЛ её и транспорт подключался ЗАНОВО —
 * дешёвая прошивка MX-клонов часто отказывает второму подключению сразу
 * после разрыва первого. v1.0.67: сессия детекта передаётся транспорту
 * (MxWarmSession) — gatt.connect вызывается РОВНО ОДИН раз.
 *
 * Стаб — ТОЧНЫЙ GATT-профиль из дампa пользователя (nRF Connect):
 *   ae30: ae01 (writeWithoutResponse), ae02 (notify), ae03 (writeWithoutResponse),
 *         ae04 (notify), ae05 (indicate), ae10 (read+write)
 *   1800: 2a00 (read+write)
 * Отвечает на cat-зонд кадром «готов» (51 78 a3 … 00).
 *
 * Кейсы:
 *   A. живой cat-принтер (ответ на зонд) → оранжевый чип, gatt.connect ×1,
 *      печать тест-страницы идёт по writeValueWithoutResponse (у ae01 только
 *      wwo — как в дампе), без pageerror;
 *   B. молчаливый клон (тишина на зонды) → cat, gatt.connect ×1, печать идёт;
 *   C. в журнале диагностики — «GATT-сессия детекта принята без
 *      переподключения (warm)» и профиль «AE30 (cat, warm)».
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

/* Стаб ПОЛНОСТЬЮ по дампу GATT пользователя. ae01 — ТОЛЬКО
 * writeWithoutResponse (без write!). Ответ на cat-зонд уходит в
 * notify-подписку (ae02). gatt.connect считает вызовы: __gattConnects(). */
const USER_GATT_STUB = `
(() => {
  const written = [];
  const notifyHandlers = [];
  let connects = 0;

  const mkProps = (o) => Object.assign(
    { read: false, write: false, writeWithoutResponse: false, notify: false, indicate: false }, o);

  /* ae01 — печать: ТОЛЬКО writeWithoutResponse (как в дампе пользователя) */
  const ae01 = {
    properties: mkProps({ writeWithoutResponse: true }),
    uuid: "0000ae01-0000-1000-8000-00805f9b34fb",
    value: null,
    writeValue: async (d) => { throw new Error("write not supported"); },
    writeValueWithoutResponse: async (d) => {
      const arr = Array.from(new Uint8Array(d.buffer, d.byteOffset, d.byteLength));
      written.push(arr);
      answerProbe(arr);
    },
  };
  /* ae03 — второй write-канал (MXW01 DATA), записи не ведём */
  const ae03 = {
    properties: mkProps({ writeWithoutResponse: true }),
    uuid: "0000ae03-0000-1000-8000-00805f9b34fb",
    value: null,
    writeValue: async () => {},
    writeValueWithoutResponse: async () => {},
  };
  /* ae10 — read+write (сервисный канал из дампа) */
  const ae10 = {
    properties: mkProps({ read: true, write: true }),
    uuid: "0000ae10-0000-1000-8000-00805f9b34fb",
    value: null,
    writeValue: async () => {},
    readValue: async () => new DataView(new ArrayBuffer(2)),
  };
  /* ae02 — notify: сюда детект и транспорт получают кадры состояния */
  const ae02 = {
    properties: mkProps({ notify: true }),
    uuid: "0000ae02-0000-1000-8000-00805f9b34fb",
    value: null,
    startNotifications: async () => ae02,
    stopNotifications: async () => ae02,
    addEventListener: (t, h) => notifyHandlers.push(h),
    removeEventListener: (t, h) => { const i = notifyHandlers.indexOf(h); if (i >= 0) notifyHandlers.splice(i, 1); },
  };
  const ae04 = {
    properties: mkProps({ notify: true }),
    uuid: "0000ae04-0000-1000-8000-00805f9b34fb",
    value: null,
    startNotifications: async () => ae04,
    stopNotifications: async () => ae04,
    addEventListener: () => {},
    removeEventListener: () => {},
  };
  const ae05 = {
    properties: mkProps({ indicate: true }),
    uuid: "0000ae05-0000-1000-8000-00805f9b34fb",
    value: null,
    startNotifications: async () => ae05,
    stopNotifications: async () => ae05,
    addEventListener: () => {},
    removeEventListener: () => {},
  };

  /* Ответ «котикового» на get_device_state: кадр «готов» */
  function emitFrame(f) {
    const dv = new DataView(new ArrayBuffer(f.length));
    f.forEach((v, i) => dv.setUint8(i, v));
    const ev = { target: { value: dv } };
    notifyHandlers.slice().forEach((h) => { try { h(ev); } catch {} });
  }
  function answerProbe(arr) {
    if (arr.length === 9 && arr[0] === 0x51 && arr[1] === 0x78 && arr[2] === 0xa3) {
      emitFrame([0x51, 0x78, 0xa3, 0x01, 0x01, 0x00, 0x00, 0x00, 0xff]);
    }
  }

  const num = (u) => (typeof u === "number" ? u : parseInt(String(u).slice(4, 8), 16));
  const ae30 = {
    uuid: "0000ae30-0000-1000-8000-00805f9b34fb",
    getCharacteristic: async (uuid) => {
      const n = num(uuid);
      if (n === 0xae01) return ae01;
      if (n === 0xae02) return ae02;
      if (n === 0xae03) return ae03;
      if (n === 0xae04) return ae04;
      if (n === 0xae05) return ae05;
      if (n === 0xae10) return ae10;
      throw new Error("NotFoundError: char " + uuid);
    },
    getCharacteristics: async () => [ae01, ae02, ae03, ae04, ae05, ae10],
  };
  const ga1800 = {
    uuid: "00001800-0000-1000-8000-00805f9b34fb",
    getCharacteristic: async (uuid) => {
      if (num(uuid) === 0x2a00) return {
        properties: mkProps({ read: true, write: true }),
        uuid: "00002a00-0000-1000-8000-00805f9b34fb",
        readValue: async () => new DataView(new ArrayBuffer(6)),
        writeValue: async () => {},
      };
      throw new Error("NotFoundError: char " + uuid);
    },
    getCharacteristics: async () => [],
  };

  const server = {
    connected: true,
    connect: async () => { connects += 1; server.connected = true; return server; },
    disconnect: () => { server.connected = false; },
    getPrimaryService: async (uuid) => {
      const n = num(uuid);
      if (n === 0xae30) return ae30;
      if (n === 0x1800) return ga1800;
      throw new Error("NotFoundError: service " + uuid);
    },
    getPrimaryServices: async () => [ae30, ga1800],
  };
  const device = {
    id: "user-cat-mx", name: "MX10",
    addEventListener: () => {}, removeEventListener: () => {},
    gatt: { connected: true, connect: () => server.connect(), disconnect: () => {} },
  };
  try {
    Object.defineProperty(navigator, "bluetooth", {
      value: { requestDevice: () => Promise.resolve(device) },
      configurable: true,
    });
  } catch {}
  window.__catWritten = () => written;
  window.__gattConnects = () => connects;
  window.__catEmitState = (kind) => {
    const frames = {
      pause:  [0x51, 0x78, 0xae, 0x01, 0x01, 0x00, 0x10, 0x70, 0xff],
      resume: [0x51, 0x78, 0xae, 0x01, 0x01, 0x00, 0x00, 0x00, 0xff],
      paper:  [0x51, 0x78, 0xa3, 0x01, 0x01, 0x00, 0x01, 0x07, 0xff],
      ready:  [0x51, 0x78, 0xa3, 0x01, 0x01, 0x00, 0x00, 0x00, 0xff],
    };
    const f = frames[kind];
    if (!f) return false;
    emitFrame(f);
    return true;
  };
})();
`;

/* Молчаливый вариант: тот же профиль, НО ответов на зонды нет (тишина = cat) */
const USER_GATT_SILENT = USER_GATT_STUB.replace(
  "function answerProbe(arr) {",
  "function answerProbe(arr) { return; /* тишина */"
).replace("if (arr.length === 9 && arr[0] === 0x51 && arr[1] === 0x78 && arr[2] === 0xa3) {", "if (false) {");

const JOB_TAIL = "51 78 a3 00 01 00 00 00 ff";

async function connectBle(page) {
  await page.waitForFunction(() => {
    const b = document.querySelector('[data-testid="ble-connect"]');
    return b && !b.disabled;
  }, { timeout: 15000 });
  await page.locator('[data-testid="ble-connect"]').click();
  await page.waitForFunction(
    () => document.querySelectorAll("header span.bg-orange-600").length === 1,
    { timeout: 15000 }
  );
}

async function openSettings(page) {
  for (let i = 0; i < 4; i++) {
    await dismissPopups(page);
    await page.evaluate(() => {
      const btn = document.querySelector('header button[title="Настройки"], header button[title="Settings"]');
      if (btn) btn.click();
    });
    try {
      await page.waitForSelector('[data-testid="test-page"]', { timeout: 6000 });
      return;
    } catch {
      await page.keyboard.press("Escape");
      await page.waitForTimeout(500);
    }
  }
  throw new Error("Не удалось открыть Настройки");
}

async function printTestPage(page) {
  await page.locator('[data-testid="test-page"]').click();
  await page.waitForFunction(
    (tail) => {
      const w = window.__catWritten ? window.__catWritten() : [];
      if (w.length <= 2) return false; // первые 2 записи — зонды детекта
      const last = w.flat().slice(-9).map((b) => b.toString(16).padStart(2, "0")).join(" ");
      return last === tail;
    },
    JOB_TAIL,
    { timeout: 30000 }
  );
}

(async () => {
  const browser = await chromium.launch();

  /* ---------- A: живой cat-принтер (ответ на зонд) ---------- */
  {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    await ctx.addInitScript(USER_GATT_STUB);
    const page = await ctx.newPage();
    const errors = [];
    page.on("pageerror", (e) => errors.push(String(e)));

    await page.goto(BASE, { waitUntil: "domcontentloaded" });
    await page.waitForSelector("header", { timeout: 30000 });
    await dismissPopups(page);

    await connectBle(page);
    ok(true, "A: объединённая кнопка подключила принтер (оранжевый чип)");

    const connects = await page.evaluate(() => window.__gattConnects());
    ok(connects === 1, `A: gatt.connect вызван РОВНО ОДИН раз (warm), факт: ${connects}`);

    await openSettings(page);
    await printTestPage(page);
    ok(true, "A: тест-страница ушла в принтер (хвост задания — get_device_state)");

    const stats = await page.evaluate(() => {
      const w = window.__catWritten();
      const flat = w.flat();
      let bitmaps = 0;
      for (let i = 0; i < flat.length - 2; i++) {
        if (flat[i] === 0x51 && flat[i + 1] === 0x78 && flat[i + 2] === 0xa2) bitmaps++;
      }
      const connects2 = window.__gattConnects();
      return { writes: w.length, bytes: flat.length, bitmaps, connects: connects2 };
    });
    ok(stats.bytes > 500, `A: задание записано в ae01 (${stats.bytes} Б, ${stats.writes} записей)`);
    ok(stats.bitmaps >= 1, `A: в потоке есть BITMAP-кадры 0xa2 (${stats.bitmaps})`);
    ok(stats.connects === 1, `A: после печати gatt.connect всё ещё ×1 (${stats.connects})`);

    /* Журнал cat-подключения виден в «Диагностике Bluetooth» (raw-консоль):
       открываем её из блока MX-серии в тех же Настройках */
    await page.evaluate(() => {
      const btn = document.querySelector('[data-testid="cat-diagnostics-open"]');
      if (btn) btn.click();
    });
    await page.waitForTimeout(700);
    const body = await page.evaluate(() => document.body.innerText);
    ok(/warm/.test(body), "A: журнал подтверждает тёплую передачу сессии (warm)");

    ok(errors.length === 0, `A: без pageerror (${errors.length})`);
    await page.screenshot({ path: path.join(WORK, "v167-warm-a.png") });
    await ctx.close();
  }

  /* ---------- B: молчаливый клон (тишина на зонды = cat) ---------- */
  {
    const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
    await ctx.addInitScript(USER_GATT_SILENT);
    const page = await ctx.newPage();
    const errors = [];
    page.on("pageerror", (e) => errors.push(String(e)));

    await page.goto(BASE, { waitUntil: "domcontentloaded" });
    await page.waitForSelector("header", { timeout: 30000 });
    await dismissPopups(page);

    await connectBle(page);
    ok(true, "B: молчаливый клон подключён (тишина → cat)");

    const connects = await page.evaluate(() => window.__gattConnects());
    ok(connects === 1, `B: gatt.connect ×1 и на молчаливом клоне (${connects})`);

    await openSettings(page);
    await printTestPage(page);
    ok(true, "B: печать прошла");

    ok(errors.length === 0, `B: без pageerror (${errors.length})`);
    await page.screenshot({ path: path.join(WORK, "v167-warm-b.png") });
    await ctx.close();
  }

  await browser.close();
  console.log(failures === 0 ? "\n✓ v167: все проверки пройдены" : `\n✗ v167: провалено ${failures}`);
  process.exit(failures === 0 ? 0 : 1);
})().catch((e) => {
  console.error(e);
  process.exit(1);
});
