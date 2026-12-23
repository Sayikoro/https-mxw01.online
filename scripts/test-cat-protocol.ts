/**
 * Тесты cat-протокола MX10 (cat-protocol.ts): сборка кадров 51 78 …,
 * CRC-8 poly 0x07, решётка RGBA→биты (LSB-first), последовательности
 * prepare/finish, полное задание buildCatJob.
 *
 * Эталоны — проверенный Python-реализатор mazoqui/thermy (thermy.py,
 * класс CatProtocol) и справочник CRC-8 (check "123456789" = 0xF4).
 * Запуск: bun scripts/test-cat-protocol.ts
 */
import {
  CAT_CMD,
  CAT_TYPE_RESPONSE,
  CAT_WIDTH,
  CAT_BYTES_PER_LINE,
  CAT_ENERGY_DEFAULT,
  CAT_EXTRA_FEED_DEFAULT,
  CAT_FLUSH_DELAY_MS,
  CAT_FLUSH_MTU,
  CAT_SPEED_DEFAULT,
  CAT_TOP_RUNUP,
  bytesFromInt,
  buildCatFrameSequence,
  buildCatJob,
  catFinishFrames,
  catLineFrame,
  catPauseFrame,
  catParseState,
  catPrepareFrames,
  catResumeFrame,
  catStateSummary,
  crc8,
  isCatLineBlank,
  makeFrame,
  reverseBits,
  rgbaToCatLines,
} from "../src/lib/printer/cat/cat-protocol";

let failures = 0;
function ok(cond: boolean, msg: string): void {
  if (cond) console.log(`  ✓ ${msg}`);
  else {
    failures += 1;
    console.error(`  ✗ ${msg}`);
  }
}
function hex(a: ArrayLike<number>): string {
  return Array.from(a, (b) => b.toString(16).padStart(2, "0")).join(" ");
}
/** Побайтовое равенство (для сравнения payload с пустой строкой) */
function bytesEq(a: ArrayLike<number>, b: ArrayLike<number>): boolean {
  if (a.length !== b.length) return false;
  for (let i = 0; i < a.length; i++) if ((a[i] & 0xff) !== (b[i] & 0xff)) return false;
  return true;
}

/* ------------------------------ CRC-8 ---------------------------------- */

console.log("CRC-8 (poly 0x07, MSB-first)");
ok(crc8([0x00]) === 0x00, "crc8([0x00]) = 0x00");
ok(crc8([0x10]) === 0x70, "crc8([0x10]) = 0x70 (кадр паузы thermy)");
ok(crc8([0x02, 0x01]) === 0x2d, "crc8([0x02,0x01]) = 0x2d (хвост кадра камеры thermy)");
ok(crc8([0x31, 0x32, 0x33, 0x34, 0x35, 0x36, 0x37, 0x38, 0x39]) === 0xf4,
  "crc8('123456789') = 0xF4 (справочник CRC-8)");
ok(reverseBits(0b10110001) === 0b10001101, "reverseBits(0xB1) = 0x8D");
ok(reverseBits(0x00) === 0x00 && reverseBits(0xff) === 0xff, "reverseBits крайние случаи");

/* ------------------------------ Кадры ---------------------------------- */

console.log("Кадры (51 78 …)");
// Эталон thermy pause_cmd: 51 78 a3 01 01 00 10 70 ff
ok(hex(catPauseFrame()) === "51 78 a3 01 01 00 10 70 ff",
  `кадр паузы = эталон thermy (${hex(catPauseFrame())})`);
// Эталон thermy resume_cmd: 51 78 a3 01 01 00 00 00 ff
ok(hex(catResumeFrame()) === "51 78 a3 01 01 00 00 00 ff",
  `кадр возобновления = эталон thermy (${hex(catResumeFrame())})`);
// Эталон test-команды thermy (GET_DEVICE_INFO, payload 0x00):
// 51 78 a8 00 01 00 00 00 ff
ok(hex(makeFrame(CAT_CMD.GET_DEVICE_INFO, [0x00])) === "51 78 a8 00 01 00 00 00 ff",
  "GET_DEVICE_INFO = эталон thermy (пробник характеристики)");
// BITMAP строки 48 байт: кадр 6 + 48 + 2 = 56 байт
const line = new Uint8Array(CAT_BYTES_PER_LINE).fill(0xaa);
const lf = catLineFrame(line);
ok(lf.length === 56 && lf[2] === 0xa2 && lf[3] === 0 && lf[4] === 48 && lf[5] === 0,
  "BITMAP-кадр: 56 Б, cmd 0xa2, длина 48 LE");
ok(lf[6] === 0xaa && lf[53] === 0xaa, "BITMAP: payload на месте (48 Б)");
ok(lf[54] === crc8(line) && lf[55] === 0xff, "BITMAP: crc и хвост 0xff");

/* ---------------------------- bytesFromInt ----------------------------- */

console.log("bytesFromInt");
ok(hex(bytesFromInt(0x1234, 2)) === "34 12", "0x1234 → little-endian 2 байта");
ok(hex(bytesFromInt(0, 1)) === "00", "0 длиной 1 → [0x00] (как thermy)");
ok(hex(bytesFromInt(0x1234, 4)) === "34 12 00 00", "добивка нулями");

/* --------------------------- prepare/finish ---------------------------- */

console.log("prepare/finish");
const prep = catPrepareFrames(35, 8000);
ok(prep.length === 8, `prepare = 8 кадров (${prep.length})`);
ok(prep[0][2] === CAT_CMD.GET_DEVICE_STATE, "prepare[0]: get_device_state");
ok(hex(prep[1]) === "51 78 bc 00 01 02 01 2d ff",
  `prepare[1]: сырой кадр камеры thermy (${hex(prep[1])})`);
ok(prep[2][2] === CAT_CMD.SET_DPI && prep[2][6] === 0x32,
  "prepare[2]: set_dpi с payload 0x32 (как в thermy)");
ok(prep[3][2] === CAT_CMD.SPEED && prep[3][6] === 35, "prepare[3]: set_speed 35");
ok(prep[4][2] === CAT_CMD.ENERGY && prep[4][6] === 0x40 && prep[4][7] === 0x1f,
  "prepare[4]: set_energy 8000 = 0x1F40 LE");
ok(prep[5][2] === CAT_CMD.APPLY_ENERGY, "prepare[5]: apply_energy");
ok(prep[6][2] === CAT_CMD.UPDATE_DEVICE, "prepare[6]: update_device");
ok(prep[7][2] === CAT_CMD.LATTICE &&
  hex(prep[7].subarray(6, 17)) === "aa 55 17 38 44 5f 5f 5f 44 38 2c",
  "prepare[7]: start_lattice с эталонным payload thermy");
const fin = catFinishFrames(50);
ok(fin.length === 4, "finish = 4 кадра");
ok(fin[0][2] === CAT_CMD.LATTICE &&
  hex(fin[0].subarray(6, 17)) === "aa 55 17 00 00 00 00 00 00 00 17",
  "finish[0]: end_lattice с эталонным payload thermy");
ok(fin[1][2] === CAT_CMD.SPEED && fin[1][6] === 8, "finish[1]: set_speed 8");
ok(fin[2][2] === CAT_CMD.FEED && fin[2][6] === 50 && fin[2][7] === 0,
  "finish[2]: feed 50 (2 байта LE)");

/* ------------------------------ Растр ---------------------------------- */

console.log("RGBA → биты (LSB-first)");
// 8 пикселей на ПОЛНОЙ ширине 384: тёмный только первый → байт 0b00000001
{
  const px = new Uint8Array(CAT_WIDTH * 4).fill(255);
  px.set([0, 0, 0, 255]); // пиксель 0 чёрный
  const bmp = rgbaToCatLines(px, CAT_WIDTH, 1);
  ok(bmp.lines.length === 1 && bmp.lines[0].length === CAT_BYTES_PER_LINE,
    "строка нормализуется до 48 байт (384 точки)");
  ok(bmp.lines[0][0] === 0x01 && bmp.lines[0][1] === 0,
    "тёмный пиксель 0 → бит 0 (LSB-first) = 0x01");
}
// Тёмный пиксель №7 → 0x80 (полная ширина)
{
  const px = new Uint8Array(CAT_WIDTH * 4).fill(255);
  px.set([0, 0, 0, 255], 7 * 4);
  const bmp = rgbaToCatLines(px, CAT_WIDTH, 1);
  ok(bmp.lines[0][0] === 0x80, "тёмный пиксель 7 → бит 7 = 0x80");
}
// Порог на полной ширине
{
  const px = new Uint8Array(CAT_WIDTH * 4).fill(255);
  px.set([127, 127, 127, 255], 0);
  px.set([129, 129, 129, 255], 4);
  const bmp = rgbaToCatLines(px, CAT_WIDTH, 1);
  ok(bmp.lines[0][0] === 0x01, "порог 128: 127 → печать");
  ok((bmp.lines[0][0] & 0x02) === 0, "порог 128: 129 → не печатать");
}
// Центрирование: тёмный пиксель 0 при ширине 8 → позиция (384-8)/2 = 188
{
  const px = new Uint8Array(8 * 4).fill(255);
  px.set([0, 0, 0, 255], 0);
  const bmp = rgbaToCatLines(px, 8, 1);
  ok(bmp.lines[0][188 >> 3] === (1 << (188 & 7)),
    "узкий растр центрируется: бит 188 (байт 23)");
}
// Обрезка широкого растра: ширина 400 → правый хвост за 384 не уходит в память
{
  const px = new Uint8Array(400 * 4).fill(255);
  for (let x = 0; x < 400; x++) px.set([0, 0, 0, 255], x * 4);
  const bmp = rgbaToCatLines(px, 400, 1);
  ok(bmp.lines[0].length === 48, "широкий растр: строка всё равно 48 байт");
}

/* --------------------------- Задание целиком --------------------------- */

console.log("buildCatJob");
{
  // Полоска 384×2: два чёрных пикселя на каждой строке
  const h = 2;
  const px = new Uint8Array(CAT_WIDTH * h * 4).fill(255);
  for (let y = 0; y < h; y++) {
    px.set([0, 0, 0, 255], (y * CAT_WIDTH) * 4);
  }
  const job = buildCatJob(px, CAT_WIDTH, h, { speed: 35, energy: 8000, extraFeed: 50 });
  // prepare 83 Б (8 кадров) + 2 строки × 56 + finish 47 Б (4 кадра)
  ok(job.length === 83 + 2 * 56 + 47, `длина задания = prepare+строки+finish (${job.length})`);
  ok(job[0] === 0x51 && job[1] === 0x78, "задание начинается с 51 78");
  // Подсчёт BITMAP-кадров: cmd 0xa2 встречается ровно h раз
  let bitmaps = 0;
  for (let i = 0; i < job.length - 2; i++) {
    if (job[i] === 0x51 && job[i + 1] === 0x78 && job[i + 2] === CAT_CMD.BITMAP) bitmaps++;
  }
  ok(bitmaps === h, `BITMAP-кадров ровно ${h} (${bitmaps})`);
  // Хвост: последний кадр — get_device_state, перед ним feed
  ok(hex(job.subarray(job.length - 9)) === "51 78 a3 00 01 00 00 00 ff",
    "последний кадр — get_device_state");
  ok(job[job.length - 9 - 10] === 0x51 && job[job.length - 9 - 10 + 2] === CAT_CMD.FEED,
    "перед ним — feed (прогон)");
}

/* ------------------- Последовательность кадров (kitty-web) -------------- */

console.log("buildCatFrameSequence (модель kitty-web + разгон сверху)");
// Дефолты v1.0.66: скорость 45 (thermy-имидж; ОБРАТНАЯ шкала — меньше =
// медленнее/темнее), энергия 24000, прогон 100
ok(CAT_SPEED_DEFAULT === 45, `дефолт скорости v1.0.66 = 45 (${CAT_SPEED_DEFAULT})`);
ok(CAT_ENERGY_DEFAULT === 24000, `дефолт энергии kitty-web = 24000 (${CAT_ENERGY_DEFAULT})`);
ok(CAT_EXTRA_FEED_DEFAULT === 100, `дефолт прогона kitty-web = 100 (${CAT_EXTRA_FEED_DEFAULT})`);
ok(CAT_FLUSH_MTU === 200, `flush-буфер kitty-web = 200 Б (${CAT_FLUSH_MTU})`);
ok(CAT_FLUSH_DELAY_MS === 20, `пауза после flush kitty-web = 20 мс (${CAT_FLUSH_DELAY_MS})`);
ok(CAT_TOP_RUNUP === 16, `разгон сверху = 16 строк ≈ 2 мм (${CAT_TOP_RUNUP})`);
// isCatLineBlank
ok(isCatLineBlank(new Uint8Array(48)), "isCatLineBlank: нулевая строка пуста");
ok(!isCatLineBlank(new Uint8Array([0, 0, 1])), "isCatLineBlank: хоть один бит — не пуста");
{
  // Растр 384×5: строка 0 пуста, строки 1–2 с контентом, строки 3–4 пусты
  const h = 5;
  const px = new Uint8Array(CAT_WIDTH * h * 4).fill(255);
  for (const y of [1, 2]) px.set([0, 0, 0, 255], (y * CAT_WIDTH) * 4);
  const seq = buildCatFrameSequence(px, CAT_WIDTH, h, { speed: 45, energy: 24000, extraFeed: 100 });
  // Подсчёт кадров по cmd
  const cmds: number[] = [];
  for (const f of seq.frames) cmds.push(f[2]);
  const bitmaps = cmds.filter((c) => c === CAT_CMD.BITMAP).length;
  const feeds = cmds.filter((c) => c === CAT_CMD.FEED).length;
  const speeds = cmds.filter((c) => c === CAT_CMD.SPEED).length;
  ok(bitmaps === 18, `BITMAP-кадров: 16 разгона + 2 содержательные (${bitmaps})`);
  ok(feeds === 2, `пустые строки → 2 FEED (межстрочный + хвостовой) (${feeds})`);
  // Разгон: сразу после prepare (8 кадров) идут 16 ПУСТЫХ BITMAP-строк
  const blankLine = new Uint8Array(CAT_BYTES_PER_LINE);
  let runupOk = true;
  for (let i = 0; i < CAT_TOP_RUNUP; i++) {
    const f = seq.frames[8 + i];
    if (!f || f[2] !== CAT_CMD.BITMAP || !bytesEq(f.subarray(6, 54), blankLine)) runupOk = false;
  }
  ok(runupOk, `разгон: ${CAT_TOP_RUNUP} пустых BITMAP сразу после prepare (не feed)`);
  // Первый FEED — межстрочный: 1 пустая строка перед строкой 1, после set_speed(8)
  const firstBitmapIdx = cmds.indexOf(CAT_CMD.BITMAP);
  const firstContentIdx = cmds.findIndex(
    (c, i) => c === CAT_CMD.BITMAP && !bytesEq(seq.frames[i].subarray(6, 54), blankLine)
  );
  ok(firstContentIdx === firstBitmapIdx + CAT_TOP_RUNUP + 3,
    `первый содержательный BITMAP после разгона и разрыва feed (${firstContentIdx} = ${firstBitmapIdx} + ${CAT_TOP_RUNUP} + 3)`);
  ok(
    cmds[firstContentIdx - 3] === CAT_CMD.SPEED &&
      cmds[firstContentIdx - 2] === CAT_CMD.FEED &&
      cmds[firstContentIdx - 1] === CAT_CMD.SPEED,
    "перед первым содержательным BITMAP: set_speed(8) → feed → set_speed(45) (v1.0.66)"
  );
  ok(seq.frames[firstContentIdx - 2][6] === 1 && seq.frames[firstContentIdx - 2][7] === 0,
    "межстрочный feed = 1 строка (LE 2 байта)");
  ok(speeds === 4, `set_speed в кадрах: 8+45 в разрыве и в prepare/finish (${speeds})`);
  ok(seq.bitmapLines === 18 && seq.fedLines === 3, `счётчики: 18 BITMAP (16 разгон + 2 контент), 3 пустых в feed — 1 межстрочная + 2 хвостовые (${seq.bitmapLines}/${seq.fedLines})`);
  // Хвостовой FEED = хвостовые пустые (2) + прогон (100) = 102
  let lf: Uint8Array | null = null;
  for (let i = seq.frames.length - 1; i >= 0; i--) {
    if (seq.frames[i][2] === CAT_CMD.FEED) { lf = seq.frames[i]; break; }
  }
  ok(lf !== null && lf[6] === 102 && lf[7] === 0,
    `хвостовой feed = пустые (2) + прогон (100) = 102 (${lf ? lf[6] + (lf[7] << 8) : "—"})`);
  // totalBytes = сумма длин кадров
  let sum = 0;
  for (const f of seq.frames) sum += f.length;
  ok(seq.totalBytes === sum, `totalBytes = сумме кадров (${seq.totalBytes} = ${sum})`);
  // Ни один кадр не превышает flush-буфер
  ok(seq.frames.every((f) => f.length <= CAT_FLUSH_MTU), "все кадры ≤ flush-буфера 200 Б");
}
{
  // Полностью пустое изображение: НОЛЬ BITMAP (разгон не нужен), весь прогон одним feed
  const px = new Uint8Array(CAT_WIDTH * 3 * 4).fill(255);
  const seq = buildCatFrameSequence(px, CAT_WIDTH, 3, { extraFeed: 50 });
  const bitmaps = seq.frames.filter((f) => f[2] === CAT_CMD.BITMAP).length;
  ok(bitmaps === 0, `пустое изображение: 0 BITMAP, разгона нет (${bitmaps})`);
  ok(seq.bitmapLines === 0 && seq.fedLines === 3, `3 пустые строки ушли в прогон (${seq.fedLines})`);
}
{
  // Без пустых строк — 16 разгона + 2 контента, feed только в finish (прогон)
  const px = new Uint8Array(CAT_WIDTH * 2 * 4).fill(255);
  for (let y = 0; y < 2; y++) px.set([0, 0, 0, 255], (y * CAT_WIDTH) * 4);
  const seq = buildCatFrameSequence(px, CAT_WIDTH, 2, { extraFeed: 50 });
  const bitmaps = seq.frames.filter((f) => f[2] === CAT_CMD.BITMAP).length;
  const feeds = seq.frames.filter((f) => f[2] === CAT_CMD.FEED);
  ok(bitmaps === CAT_TOP_RUNUP + 2, `без пустых строк: 16 разгона + 2 контента = 18 BITMAP (${bitmaps})`);
  ok(feeds.length === 1 && feeds[0][6] === 50, `feed только прогон 50 (${feeds.length})`);
}

/* --------------------------- Состояние принтера ------------------------ */

console.log("catParseState (кадры 51 78 … 01 от принтера)");
// Пауза подачи — кадр flow-control, который присылает сам принтер
// (kitty-web data_flow_pause = 51 78 ae 01 01 00 10 70 ff):
{
  const pause = [0x51, 0x78, 0xae, 0x01, 0x01, 0x00, 0x10, 0x70, 0xff];
  const st = catParseState(pause);
  ok(st !== null && st.pause === true && st.raw === 0x10,
    "кадр 0xae с байтом 0x10 → pause=true");
  ok(st !== null && catStateSummary(st).includes("пауза"),
    `сводка паузы человекочитаема («${st ? catStateSummary(st) : ""}»)`);
}
// Полное «готов» от thermy resume_cmd (51 78 a3 01 01 00 00 00 ff):
{
  const st = catParseState(catResumeFrame());
  ok(st !== null && !st.pause && !st.outOfPaper && !st.cover && !st.overheat && !st.lowPower && !st.busy,
    "кадр 0xa3 c 0x00 → всё чисто (готов)");
  ok(catStateSummary(st!) === "готов", `сводка «готов» («${catStateSummary(st!)}»)`);
}
// Комбинированное состояние: нет бумаги (0x01) + пауза (0x10) = 0x11
{
  const st = catParseState([0x51, 0x78, 0xa3, 0x01, 0x01, 0x00, 0x11, 0x63, 0xff]);
  ok(st !== null && st.outOfPaper === true && st.pause === true,
    "state 0x11 → нет бумаги + пауза одновременно");
  ok(st !== null && catStateSummary(st).includes("нет бумаги"),
    `сводка упоминает бумагу («${st ? catStateSummary(st) : ""}»)`);
}
// Занят (0x80) и перегрев (0x04):
{
  const busy = catParseState([0x51, 0x78, 0xa3, 0x01, 0x01, 0x00, 0x80, 0x47, 0xff]);
  ok(busy !== null && busy.busy === true, "state 0x80 → busy");
  const hot = catParseState([0x51, 0x78, 0xa3, 0x01, 0x01, 0x00, 0x04, 0x1b, 0xff]);
  ok(hot !== null && hot.overheat === true, "state 0x04 → перегрев");
}
// Не кадры состояния:
ok(catParseState(catLineFrame(new Uint8Array(48))) === null,
  "TRANSFER-кадр (type=0) — не состояние");
ok(catParseState([0x51, 0x78]) === null, "обрезанный кадр — не состояние");
ok(catParseState([0xaa, 0x55, 0x17, 0x38]) === null, "чужой поток — не состояние");

console.log(failures === 0 ? "\n✓ test-cat-protocol: все проверки пройдены" : `\n✗ test-cat-protocol: упало ${failures}`);
process.exit(failures === 0 ? 0 : 1);
