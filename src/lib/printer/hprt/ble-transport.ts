/**
 * ============================================================================
 *  BLE-ТРАНСПОРТ ДЛЯ HPRT-ЭТИКЕТОЧНИКОВ (HM-T260LR и совместимые).
 * ============================================================================
 *  Третий транспорт печати рядом с BLE (MXW01) и POS-USB. Отличия от MXW01:
 *  HPRT не публикует свой BLE-профиль, а рекламное имя устройства заранее
 *  неизвестно («HM-T260LR», «T260LR-XXXX», локализованные варианты), поэтому:
 *
 *    1. requestDevice({ acceptAllDevices: true, optionalServices: … }) —
 *       фильтра по имени нет, принтер выбирает пользователь; доступ к GATT
 *       ограничен списком optionalServices (известные «серийные» профили
 *       мобильных принтеров + Generic Access / Device Information);
 *    2. автопрофиль: пробуем известные профили в порядке вероятности
 *       (FF00 → FFE0 → Microchip UART → Nordic UART → AE00), иначе общий
 *       поиск первой write-характеристики среди доступных сервисов;
 *    3. send() — нарезка на чанки (по умолчанию 20 байт — минимальный
 *       ATT-пакет, понимается всеми модулями BLE 4.0), writeWithoutResponse
 *       там, где характеристика позволяет, пауза между чанками (по умолчанию
 *       15 мс — значение проверенного драйвера MXW01; без паузы дешёвые
 *       BLE-модули теряют пакеты, принтер получает битый TSPL и МОЛЧА
 *       выбрасывает задание — тост «отправлено» при этом честный:
 *       GATT-записи все прошли), пауза настраивается в диагностике;
 *    4. диагностика: enumerateServices() возвращает карту сервисов/
 *       характеристик для страницы «Диагностика Bluetooth», sendRaw() шлёт
 *       сырые байты (raw-консоль) — подбор протокола под конкретное
 *       устройство без пересборки.
 *
 *  Типы Web Bluetooth объявлены локально (узкие, только используемое) —
 *  без ambient-деклараций, чтобы не конфликтовать с типами библиотек.
 * ============================================================================
 */

/* ------------------------------ BT-типы ------------------------------- */

interface BtCharacteristicProps {
  read: boolean;
  write: boolean;
  writeWithoutResponse: boolean;
  notify: boolean;
  indicate: boolean;
}

interface BtCharacteristic {
  uuid: string;
  properties: BtCharacteristicProps;
  writeValue(data: BufferSource): Promise<void>;
  writeValueWithoutResponse(data: BufferSource): Promise<void>;
  startNotifications(): Promise<BtCharacteristic>;
  stopNotifications(): Promise<BtCharacteristic>;
  addEventListener(type: "characteristicvaluechanged", listener: (e: Event) => void): void;
  removeEventListener(type: "characteristicvaluechanged", listener: (e: Event) => void): void;
}

interface BtService {
  uuid: string;
  getCharacteristic(characteristic: string | number): Promise<BtCharacteristic>;
  getCharacteristics(): Promise<BtCharacteristic[]>;
}

interface BtServer {
  connected: boolean;
  connect(): Promise<BtServer>;
  disconnect(): void;
  getPrimaryService(service: string | number): Promise<BtService>;
  getPrimaryServices(): Promise<BtService[]>;
}

interface BtDevice {
  id: string;
  name?: string | null;
  gatt?: BtServer;
  addEventListener(type: "gattserverdisconnected", listener: () => void): void;
  removeEventListener(type: "gattserverdisconnected", listener: () => void): void;
}

/* - v1.0.66: экспортируется для объединённой BLE-кнопки (pickBleDevice →
   detectMxGattFamily → connectPreset нужного контекста). v1.0.67: экспорт
   GATT-типов — «тёплая» передача сессии детекта в cat-транспорт без
   переподключения (дешёвые cat-клоны часто не успевают принять второе
   подключение сразу после разрыва первого). - */
export type { BtDevice, BtCharacteristic, BtService, BtServer };

interface BtNavigator {
  bluetooth?: {
    requestDevice(options: {
      acceptAllDevices?: boolean;
      optionalServices?: (string | number)[];
    }): Promise<BtDevice>;
  };
}

/** Доступ к Web Bluetooth: сам API и requestDevice() */
export function webBluetoothAvailable(): boolean {
  if (typeof navigator === "undefined") return false;
  try {
    const bt = (navigator as unknown as BtNavigator).bluetooth;
    return typeof bt?.requestDevice === "function";
  } catch {
    return false;
  }
}

/* --------------------------- Состояние cat-принтера -------------------- */
// Парсер кадров 51 78 … 01 живёт в чистом cat-модуле (общий с cat-транспортом
// и тестами); транспорт только хранит последнее состояние и ждёт паузу.
import {
  catParseState,
  catStateSummary,
  CAT_FLUSH_DELAY_MS,
  CAT_FLUSH_MTU,
  CAT_STALE_PAUSE_MS,
  CAT_TAIL_DRAIN_MS,
  CAT_CMD,
  CAT_TYPE_TRANSFER,
  makeFrame,
  type CatPrinterState,
} from "../cat/cat-protocol";

/* --------------------------- Известные профили ------------------------- */

const MICROCHIP_SERVICE = "49535343-fe7d-4ae5-8fa9-9fafd205e455";
const MICROCHIP_WRITE = "49535343-8841-43f4-a8d4-ecbe34729bb3";
const MICROCHIP_WRITE_NORSP = "49535343-1e4d-4bd9-ba46-24f9fca6c0af";
const MICROCHIP_NOTIFY = "49535343-aca3-481c-91ec-d366e03a8819";
const NORDIC_SERVICE = "6e400001-b5a3-f393-e0a9-e50e24dcca9e";

interface KnownProfile {
  name: string;
  service: string | number;
  writes: (string | number)[];
  notify?: string | number;
}

/** Порядок = вероятность для мобильных этикеточников */
const KNOWN_PROFILES: KnownProfile[] = [
  {
    // v1.0.63: ae30 — сервис «котиковых» принтеров (MX10 и родня) ПО kitty-web,
    // первоисточнику cat-протокола: печатающая пара ae01 (write) + ae02 (notify).
    // Именно на ae30 падают MX10-клоны (его же требует и MXW01-драйвер — см.
    // подсказку «переключитесь на MX10 (cat)»), поэтому для cat-транспорта он
    // ПЕРВЫЙ. Для HPRT-устройств сервиса нет — просто skip.
    name: "AE30 (cat MX10, kitty-web)",
    service: 0xae30,
    writes: [0xae01],
    notify: 0xae02,
  },
  {
    // af30 — альтернативный сервис той же пары (macOS-вариант из драйвера MXW01)
    name: "AF30 (cat alt)",
    service: 0xaf30,
    writes: [0xae01],
    notify: 0xae02,
  },
  {
    name: "FF00 (HPRT / serial port)",
    service: 0xff00,
    writes: [0xff02, 0xff01],
    notify: 0xff01,
  },
  {
    name: "FFE0 (BLE-UART HM-10)",
    service: 0xffe0,
    writes: [0xffe1],
    notify: 0xffe1,
  },
  {
    name: "Microchip Transparent UART",
    service: MICROCHIP_SERVICE,
    writes: [MICROCHIP_WRITE, MICROCHIP_WRITE_NORSP],
    notify: MICROCHIP_NOTIFY,
  },
  {
    name: "Nordic UART Service",
    service: NORDIC_SERVICE,
    writes: ["6e400002-b5a3-f393-e0a9-e50e24dcca9e"],
    notify: "6e400003-b5a3-f393-e0a9-e50e24dcca9e",
  },
  {
    name: "AE00 (Marklife/Pristar)",
    service: 0xae00,
    writes: [0xae01, 0xae10],
  },
  {
    // v1.0.61: AB00 — сервис «котиковых» принтеров (MX10, порт thermy),
    // пишем в AB01; добавлен ПЕРЕД общим поиском
    name: "AB00 (MX10/cat)",
    service: 0xab00,
    writes: [0xab01],
  },
];

/**
 * Список optionalServices для requestDevice: всё, что мы умеем находить.
 * 16-битные сервисы — числовыми алиасами, 128-битные — полными UUID
 * (строчными; Web Bluetooth требует нижний регистр).
 */
export const HPRT_OPTIONAL_SERVICES: (string | number)[] = [
  0xae30, // v1.0.63: cat-принтеры (MX10 и родня) — kitty-web CAT_PRINT_SRV
  0xaf30, // v1.0.63: альтернативный рекламируемый сервис cat-принтеров
  0xff00,
  0xffe0,
  0xffe5,
  0xae00,
  0xab00, // v1.0.61: MX10/cat (thermy)
  MICROCHIP_SERVICE,
  NORDIC_SERVICE,
  0x1800, // Generic Access (имя устройства)
  0x180a, // Device Information (производитель/модель)
];

/* ------------------------------ Профиль -------------------------------- */

export interface BleProfileInfo {
  /** Человекочитаемое имя профиля (для UI и журнала) */
  name: string;
  serviceUuid: string;
  writeUuid: string;
  notifyUuid: string | null;
  /** true — быстрая отправка writeWithoutResponse */
  writeWithoutResponse: boolean;
}

export interface DiscoveredCharacteristic {
  uuid: string;
  props: string[];
}

export interface DiscoveredService {
  uuid: string;
  chars: DiscoveredCharacteristic[];
}

export type HprtLogFn = (line: string) => void;
export type HprtCatStateFn = (state: CatPrinterState) => void;

/* ------------------------------ Хелперы -------------------------------- */

const sleep = (ms: number) => new Promise<void>((r) => setTimeout(r, ms));

function hex(data: DataView, max = 24): string {
  const n = Math.min(data.byteLength, max);
  const parts: string[] = [];
  for (let i = 0; i < n; i++) parts.push(data.getUint8(i).toString(16).padStart(2, "0"));
  return parts.join(" ") + (data.byteLength > max ? " …" : "");
}

function stamp(): string {
  const d = new Date();
  const p = (n: number, w = 2) => String(n).padStart(w, "0");
  return `${p(d.getHours())}:${p(d.getMinutes())}:${p(d.getSeconds())}.${p(d.getMilliseconds(), 3)}`;
}

/** Ошибка транспорта с машинным ключом — контекст переводит в тост */
export class HprtBleError extends Error {
  constructor(
    public key:
      | "cancelled"
      | "noApi"
      | "noGatt"
      | "noProfile"
      | "notConnected"
      | "busy"
      | "failed"
      // v1.0.63 — честные состояния «котикового» принтера (кадры 51 78 … 01):
      | "paper"
      | "cover"
      | "overheat"
      | "lowPower"
      | "pause",
    cause?: unknown
  ) {
    super(`hprt-ble:${key}`);
    this.name = "HprtBleError";
    if (cause !== undefined) this.cause = cause;
  }
}

/** Минимальный и максимальный размер чанка (байт) */
export const HPRT_CHUNK_MIN = 8;
export const HPRT_CHUNK_MAX = 512;
export const HPRT_CHUNK_DEFAULT = 20;
/** Пауза между чанками, мс (v1.0.56): 15 — значение проверенного драйвера
 *  MXW01 (mxw01-thermal-printer, sendDataChunks: await sleep(15) после
 *  КАЖДОГО чанка). Раньше было 0 — на реальном T260LR задание молча
 *  пропадало: GATT-записи проходили, но модуль принтера при сплошном
 *  потоке терял байты, TSPL-парсер не добирал длину BITMAP и выбрасывал
 *  задание целиком. */
export const HPRT_DELAY_DEFAULT = 15;
/** Дренажная пауза после ПОСЛЕДНЕГО чанка, мс: даём модулю принтера
 *  дожевать хвост потока (PRINT 1,1) до того, как UI объявит «отправлено» */
export const HPRT_TAIL_DRAIN_MS = 50;

function clampChunk(n: number): number {
  if (!Number.isFinite(n)) return HPRT_CHUNK_DEFAULT;
  return Math.min(HPRT_CHUNK_MAX, Math.max(HPRT_CHUNK_MIN, Math.round(n)));
}

function clampDelay(n: number): number {
  if (!Number.isFinite(n)) return HPRT_DELAY_DEFAULT;
  return Math.min(100, Math.max(0, Math.round(n)));
}

/* ------------------------------ Транспорт ------------------------------ */

/**
 * Одна сессия Web Bluetooth: connect → автопрофиль → send × N → disconnect.
 * Один экземпляр на всё приложение живёт в hprt-printer-context.
 */
export class HprtBleTransport {
  private device: BtDevice | null = null;
  private server: BtServer | null = null;
  private writeChar: BtCharacteristic | null = null;
  private sending = false;
  /** Текущий профиль печати (после успешного connect) */
  profile: BleProfileInfo | null = null;
  /** Вызывается при gattserverdisconnected (принтер выключили/ушёл) */
  onDisconnected: (() => void) | null = null;
  /** Последнее состояние «котикового» принтера из нотификаций (или null) */
  private catState: CatPrinterState | null = null;
  /** Время (ms) последнего кадра состояния — для оценки «свежести» паузы (v1.0.66) */
  private catStateAt = 0;
  /** Вызывается при каждом кадре состояния 51 78 … 01 (журнал/diagnostics) */
  onCatState: HprtCatStateFn | null = null;
  /** Слушатель обрыва ТЕКУЩЕГО устройства: снимается перед новым connect
   *  (аудит v1.0.69: без снятия на одном устройстве копились дубли) */
  private disconnectListener: (() => void) | null = null;
  private listenerDevice: BtDevice | null = null;

  isConnected(): boolean {
    return !!this.server?.connected && !!this.writeChar;
  }

  /** Последнее состояние «котикового» принтера (null — принтер молчал) */
  lastCatState(): CatPrinterState | null {
    return this.catState;
  }

  deviceName(): string | null {
    return this.device?.name ?? null;
  }

  /**
   * Подключение: системный выбор устройства (user gesture) → GATT →
   * автопрофиль → подписка на notify (если есть). Возвращает имя устройства.
   * v1.0.66: preset — устройство, УЖЕ выбранное объединённой BLE-кнопкой
   * (pickBleDevice + detectMxGattFamily): диалог не открывается второй раз,
   * транспорт подключается к готовому BluetoothDevice.
   * v1.0.67: warm — «тёплая» GATT-сессия от детекта (detectMxGattFamilyEx):
   * транспорт НЕ вызывает gatt.connect вовсе, а принимает готовые
   * server/tx/rx — дешёвые cat-клоны часто отказывают второму подключению
   * сразу после разрыва первого («профиль есть — подключения нет»).
   */
  async connect(log?: HprtLogFn, preset?: BtDevice, warm?: MxWarmSession | null): Promise<string> {
    const bt = (navigator as unknown as BtNavigator).bluetooth;
    /* Тёплая сессия валидна, если есть И preset, И живой сервер с write-каналом
     * (аудит v1.0.69: раньше preset не проверялся — device = preset! мог быть
     * undefined при warm без устройства) */
    const useWarm = !!(preset && warm && warm.server?.connected && warm.tx);
    if (!preset && !useWarm && (!bt || typeof bt.requestDevice !== "function"))
      throw new HprtBleError("noApi");
    let device: BtDevice;
    let server: BtServer;
    let found: { info: BleProfileInfo; char: BtCharacteristic; notify: BtCharacteristic | null };
    if (useWarm) {
      device = preset!;
      server = warm!.server;
      found = {
        char: warm!.tx,
        notify: warm!.rx,
        info: {
          name: "AE30 (cat, warm)",
          serviceUuid: warm!.serviceUuid,
          writeUuid: warm!.tx.uuid,
          notifyUuid: warm!.rx?.uuid ?? null,
          writeWithoutResponse: warm!.tx.properties.writeWithoutResponse && !warm!.tx.properties.write,
        },
      };
      log?.(
        `${stamp()} ↔ устройство уже выбрано (объединённая BLE-кнопка): ${device.name ?? device.id}`
      );
      /* v1.0.67 — ГЛАВНОЕ: ни requestDevice, ни gatt.connect — сессия детекта
       * передаётся как есть; повторного рукопожатия с прошивкой нет вовсе */
      log?.(`${stamp()} ✓ GATT-сессия детекта принята без переподключения (warm)`);
    } else {
      if (!preset) {
        log?.(`${stamp()} ↔ requestDevice (acceptAllDevices, ${HPRT_OPTIONAL_SERVICES.length} services)`);
        try {
          device = await bt!.requestDevice({
            acceptAllDevices: true,
            optionalServices: HPRT_OPTIONAL_SERVICES,
          });
        } catch (e) {
          log?.(`${stamp()} ✕ requestDevice: ${(e as Error)?.name ?? "?"}`);
          throw new HprtBleError("cancelled", e);
        }
      } else {
        device = preset;
        log?.(
          `${stamp()} ↔ устройство уже выбрано (объединённая BLE-кнопка): ${device.name ?? device.id}`
        );
      }
      log?.(`${stamp()} ✓ device: ${device.name ?? device.id}`);
      if (!device.gatt) throw new HprtBleError("noGatt");
      try {
        /* v1.0.67: с повторами — дешёвая прошивка не всегда успевает
         * принять новое подключение сразу после разрыва предыдущего */
        server = await gattConnectRetry(device.gatt, log);
      } catch (e) {
        log?.(`${stamp()} ✕ gatt.connect: ${(e as Error)?.message ?? "?"}`);
        throw new HprtBleError("noGatt", e);
      }
      found = await this.detectProfile(server, log);
    }
    this.device = device;
    /* - слушатель обрыва: один на устройство (аудит v1.0.69: повторные
         connect() к тому же device навешивали дубли — обработчик
         вызывался N раз на один разрыв) - */
    if (this.listenerDevice && this.disconnectListener) {
      try {
        this.listenerDevice.removeEventListener("gattserverdisconnected", this.disconnectListener);
      } catch {
        /* стабы тестов без removeEventListener — не критично */
      }
    }
    this.listenerDevice = device;
    this.disconnectListener = () => {
      // Обрыв (принтер выключили, ушёл из радиуса): сбрасываем состояние —
      // контекст по onDisconnected вернёт статус «disconnected»
      this.server = null;
      this.writeChar = null;
      this.profile = null;
      this.catState = null;
      this.onDisconnected?.();
    };
    device.addEventListener("gattserverdisconnected", this.disconnectListener);
    this.server = server;
    this.writeChar = found.char;
    this.profile = found.info;
    log?.(`${stamp()} ✓ profile: ${found.info.name}`);
    log?.(`${stamp()}   service ${found.info.serviceUuid}`);
    log?.(
      `${stamp()}   write   ${found.info.writeUuid} (${found.info.writeWithoutResponse ? "writeWithoutResponse" : "write"})`
    );
    if (found.notify) {
      try {
        await found.notify.startNotifications();
        found.notify.addEventListener("characteristicvaluechanged", (ev) => {
          const dv = (ev.target as { value?: DataView })?.value;
          if (!dv) return;
          // Кадры состояния «котикового» принтера (51 78 … 01): бумага,
          // крышка, перегрев, пауза подачи. Для остальных принтеров (TSPL,
          // HPRT) кадр не совпадёт — парсер вернёт null.
          const bytes = new Uint8Array(dv.buffer, dv.byteOffset, dv.byteLength);
          const state = catParseState(bytes);
          if (state) {
            // v1.0.66: НЕ дампим каждую нотификацию в журнал (раньше был
            // «← hex» на КАЖДЫЙ кадр). Во время длинной печати MX10 присылает
            // сотни кадров состояния: каждый вызов log() → setLogs →
            // перерисовка всего дерева — главный поток голодал, BLE-записи
            // и опрос паузы запаздывали на сотни мс, печать шла рывками
            // («по 1-2 мм в 1-10 секунд»). В журнал попадают только СМЕНЫ
            // состояния; сырой hex — только для прочих (не state) кадров.
            const changed =
              !this.catState || this.catState.raw !== state.raw;
            this.catState = state;
            this.catStateAt = Date.now();
            if (changed) {
              log?.(`${stamp()} ← состояние принтера: ${catStateSummary(state)}`);
              this.onCatState?.(state);
            }
            return;
          }
          log?.(`${stamp()} ← ${hex(dv)}`);
        });
        log?.(`${stamp()} ✓ notify ${found.info.notifyUuid}`);
      } catch {
        log?.(`${stamp()} ! notify недоступен (не критично)`);
      }
    }
    return device.name ?? device.id;
  }

  /**
   * Автопрофиль: известные сервисы по порядку, иначе общий поиск первой
   * write-характеристики среди доступных сервисов (приоритет «write» над
   * «writeWithoutResponse» — подтверждаемая запись надёжнее).
   */
  private async detectProfile(
    server: BtServer,
    log?: HprtLogFn
  ): Promise<{ info: BleProfileInfo; char: BtCharacteristic; notify: BtCharacteristic | null }> {
    for (const p of KNOWN_PROFILES) {
      let svc: BtService;
      try {
        svc = await server.getPrimaryService(p.service);
      } catch {
        continue; // сервиса нет в этом устройстве (или не в optionalServices)
      }
      log?.(`${stamp()} · service ${svc.uuid} (${p.name})`);
      for (const w of p.writes) {
        let ch: BtCharacteristic;
        try {
          ch = await svc.getCharacteristic(w);
        } catch {
          continue;
        }
        if (!(ch.properties.write || ch.properties.writeWithoutResponse)) continue;
        let notify: BtCharacteristic | null = null;
        if (p.notify) {
          try {
            notify = await svc.getCharacteristic(p.notify);
          } catch {
            notify = null;
          }
        }
        return {
          char: ch,
          notify,
          info: {
            name: p.name,
            serviceUuid: svc.uuid,
            writeUuid: ch.uuid,
            notifyUuid: notify?.uuid ?? null,
            writeWithoutResponse: ch.properties.writeWithoutResponse && !ch.properties.write,
          },
        };
      }
    }
    // --- Общий поиск: всё, что нам доступно из optionalServices ---
    log?.(`${stamp()} · известные профили не найдены — общий поиск write-характеристик`);
    let services: BtService[] = [];
    try {
      services = await server.getPrimaryServices();
    } catch {
      /* пустой список — ниже честная ошибка noProfile */
    }
    for (const svc of services) {
      let chars: BtCharacteristic[] = [];
      try {
        chars = await svc.getCharacteristics();
      } catch {
        continue;
      }
      const writable = chars.filter((c) => c.properties.write || c.properties.writeWithoutResponse);
      if (!writable.length) continue;
      const ch = writable.find((c) => c.properties.write) ?? writable[0];
      const notify = chars.find((c) => c.properties.notify || c.properties.indicate) ?? null;
      log?.(`${stamp()} · fallback: ${svc.uuid} → ${ch.uuid}`);
      return {
        char: ch,
        notify,
        info: {
          name: "Автопоиск (write)",
          serviceUuid: svc.uuid,
          writeUuid: ch.uuid,
          notifyUuid: notify?.uuid ?? null,
          writeWithoutResponse: ch.properties.writeWithoutResponse && !ch.properties.write,
        },
      };
    }
    throw new HprtBleError("noProfile");
  }

  async disconnect(): Promise<void> {
    if (this.listenerDevice && this.disconnectListener) {
      try {
        this.listenerDevice.removeEventListener("gattserverdisconnected", this.disconnectListener);
      } catch {
        /* стабы тестов — не критично */
      }
    }
    this.disconnectListener = null;
    this.listenerDevice = null;
    const server = this.server;
    this.server = null;
    this.writeChar = null;
    this.profile = null;
    this.catState = null;
    if (server?.connected) {
      try {
        server.disconnect();
      } catch {
        /* уже разорвано */
      }
    }
    this.device = null;
  }

  /**
   * Ждать, пока принтер снимет паузу подачи (кадры 51 78 … 01, бит 0x10 —
   * буфер печати полон — так делает kitty-web: while (state.pause) delay).
   * Без этого поток streamed задание переполняет буфер принтера: модуль
   * теряет байты, парсер теряет кадры — принтер молчит при честном тосте
   * «отправлено» (ровно тот отчёт, что привёл к v1.0.63).
   *
   * v1.0.66: опрос 100 мс → 30 мс. Каждый лишний цикл опроса — прямая
   * задержка подачи: принтер уже готов принимать, а мы ещё спим. На
   * длинных заданиях пауза/резюм чередуются десятки раз — прежние 100 мс
   * набегали в секунды простоя («по 1-2 мм в 1-10 секунд»). Бюджет тот
   * же ~18 с (600 × 30 мс) — при зависшем бите честный отказ pause.
   *
   * v1.0.66 (уточнение): УСТАРЕВШАЯ пауза распознаётся по возрасту кадра
   * состояния (CAT_STALE_PAUSE_MS): если бит пришёл давно и с тех пор
   * принтер молчал — это хвост ПРОШЛОЙ печати, ждать его резюма бессмысленно
   * (принтер простаивает — резюме не придёт никогда). СВЕЖУЮ паузу (кадр
   * только что) ждём честно — она означает, что буфер полон ПРЯМО СЕЙЧАС.
   */
  private async waitForPrinterReady(log?: HprtLogFn): Promise<void> {
    const st = this.catState;
    if (!st) return;
    if (st.outOfPaper) throw new HprtBleError("paper");
    if (st.cover) throw new HprtBleError("cover");
    if (st.overheat) throw new HprtBleError("overheat");
    if (st.lowPower) throw new HprtBleError("lowPower");
    if (!st.pause) return;
    const age = Date.now() - this.catStateAt;
    if (age > CAT_STALE_PAUSE_MS) {
      /* Хвост прошлой печати: бит паузы без свежих кадров состояния */
      this.catState = { ...st, pause: false };
      log?.(`${stamp()} · пауза устарела (кадр ${Math.round(age / 1000)} с назад, принтер молчит) — считаем приём открытым`);
      return;
    }
    let waits = 0;
    log?.(`${stamp()} ⏸ принтер приостановил приём (буфер полон) — ждём…`);
    while (this.catState?.pause) {
      if (++waits > 600) throw new HprtBleError("pause"); // ~18 с
      await sleep(30);
    }
    log?.(`${stamp()} ▶ пауза снята — продолжаем`);
  }

  /**
   * Отправка потока команд чанками с паузой (по умолчанию 15 мс — см.
   * HPRT_DELAY_DEFAULT): дешёвые BLE-модули принтеров теряют байты при
   * сплошном потоке writeWithoutResponse, и TSPL-задание молча отбрасывается
   * парсером принтера. Каждые 32 чанка без паузы дополнительно отдаём кадр
   * event loop — UI не подвисает на длинных растрах. После последнего чанка
   * — дренажная пауза HPRT_TAIL_DRAIN_MS: «отправлено» означает, что хвост
   * (PRINT) покинул модуль, а не застрял в его буфере.
   *
   * v1.0.63: перед стартом и между чанками ждём снятия паузы подачи и
   * честно отказываем при бумаге/крышке/перегреве (кадры 51 78 … 01).
   */
  async send(
    bytes: Uint8Array,
    opts?: {
      chunkSize?: number;
      chunkDelayMs?: number;
      onProgress?: (p: number) => void;
      log?: HprtLogFn;
    }
  ): Promise<void> {
    const ch = this.writeChar;
    if (!this.server?.connected || !ch) throw new HprtBleError("notConnected");
    if (this.sending) throw new HprtBleError("busy");
    if (bytes.length === 0) return;
    this.sending = true;
    const chunkSize = clampChunk(opts?.chunkSize ?? HPRT_CHUNK_DEFAULT);
    const delayMs = clampDelay(opts?.chunkDelayMs ?? HPRT_DELAY_DEFAULT);
    const fast = ch.properties.writeWithoutResponse;
    let sent = 0;
    let chunks = 0;
    try {
      await this.waitForPrinterReady(opts?.log);
      for (let off = 0; off < bytes.length; off += chunkSize) {
        const part = bytes.subarray(off, Math.min(off + chunkSize, bytes.length));
        // Свежий Uint8Array — BufferSource без «хвоста» родительского буфера
        const copy = new Uint8Array(part.byteLength);
        copy.set(part);
        try {
          if (fast) await ch.writeValueWithoutResponse(copy);
          else await ch.writeValue(copy);
        } catch (e) {
          throw new HprtBleError("failed", e);
        }
        sent += part.length;
        chunks++;
        opts?.onProgress?.(sent / bytes.length);
        if (delayMs > 0) await sleep(delayMs);
        else if ((chunks & 31) === 0) await sleep(0);
        // Принтер забрал часть строк — мог сообщить паузу/состояние:
        if ((chunks & 15) === 0) await this.waitForPrinterReady(opts?.log);
      }
      // Дренаж: хвост потока (PRINT) должен дойти до MCU принтера до
      // «отправлено», иначе задание может остаться в буфере модуля
      await this.waitForPrinterReady(opts?.log);
      await sleep(HPRT_TAIL_DRAIN_MS);
      opts?.log?.(`${stamp()} ↑ ${bytes.length} B / ${chunks} чанков × ${chunkSize}, пауза ${delayMs} мс`);
    } finally {
      this.sending = false;
    }
  }

  /** Карта сервисов/характеристик — для страницы диагностики */
  async enumerateServices(): Promise<DiscoveredService[]> {
    const server = this.server;
    if (!server?.connected) throw new HprtBleError("notConnected");
    let services: BtService[] = [];
    try {
      services = await server.getPrimaryServices();
    } catch {
      return [];
    }
    const out: DiscoveredService[] = [];
    for (const svc of services) {
      let chars: BtCharacteristic[] = [];
      try {
        chars = await svc.getCharacteristics();
      } catch {
        out.push({ uuid: svc.uuid, chars: [] });
        continue;
      }
      out.push({
        uuid: svc.uuid,
        chars: chars.map((c) => {
          const p = c.properties;
          const props: string[] = [];
          if (p.read) props.push("read");
          if (p.write) props.push("write");
          if (p.writeWithoutResponse) props.push("writeWithoutResponse");
          if (p.notify) props.push("notify");
          if (p.indicate) props.push("indicate");
          return { uuid: c.uuid, props };
        }),
      });
    }
    return out;
  }

  /** Raw-консоль диагностики: те же чанки, без прогресса */
  async sendRaw(
    bytes: Uint8Array,
    opts?: { chunkSize?: number; chunkDelayMs?: number; log?: HprtLogFn }
  ): Promise<void> {
    await this.send(bytes, opts);
  }

  /**
   * Отправка ПОСЛЕДОВАТЕЛЬНОСТИ ЦЕЛЫХ КАДРОВ — модель kitty-web (v1.0.64),
   * закрывает отчёт «печать прошла, но принтер не начал печатать»:
   *
   *   - кадры копятся в буфер flushMtu (по умолчанию 200 — kitty-web
   *     CatPrinter.mtu) ЦЕЛЫМИ; буфер уходит ОДНОЙ BLE-записью;
   *   - после КАЖДОЙ записи — пауза flushDelayMs (20 мс, kitty-web
   *     flush(): await delay(20));
   *   - ПЕРЕД каждой записью (и в конце) — ожидание снятия бита pause
   *     (0x10) из нотификаций: пока буфер принтера полен, отправка ждёт
   *     по 100 мс (kitty-web: while (state.pause) delay(100)); бумага/
   *     крышка/перегрев/низкий заряд — немедленный честный отказ;
   *   - после последнего flush — дрейн CAT_TAIL_DRAIN_MS (500 мс,
   *     kitty-web: delay(500) перед disconnect): хвост задания должен
   *     дойти до MCU до того, как UI объявит «отправлено».
   *
   * Раньше (v1.0.61) поток резался на произвольные 180-байтные чанки с
   * паузой 15 мс и проверкой паузы раз в 16 чанков (~2,9 КБ): приёмный
   * буфер MCU переполнялся, поток байт рвался, парсер принтера терял
   * кадры и МОЛЧА выбрасывал задание при честном на GATT-уровне тосте.
   */
  async sendFrames(
    frames: readonly Uint8Array[],
    opts?: {
      flushMtu?: number;
      flushDelayMs?: number;
      onProgress?: (p: number) => void;
      log?: HprtLogFn;
    }
  ): Promise<void> {
    const ch = this.writeChar;
    if (!this.server?.connected || !ch) throw new HprtBleError("notConnected");
    if (this.sending) throw new HprtBleError("busy");
    if (frames.length === 0) return;
    this.sending = true;
    const mtu = clampChunk(opts?.flushMtu ?? CAT_FLUSH_MTU);
    const delayMs = clampDelay(opts?.flushDelayMs ?? CAT_FLUSH_DELAY_MS);
    // kitty-web пишет writeValueWithoutResponse; если характеристика умеет
    // только write — пишем с ответом (надёжнее, чуть медленнее)
    const fast = ch.properties.writeWithoutResponse;
    let total = 0;
    for (const f of frames) total += f.length;
    const buffer = new Uint8Array(mtu);
    let size = 0;
    let sentBytes = 0;
    let flushes = 0;
    try {
      /* v1.0.66: устаревший бит паузы от прошлой печати теперь гасится
         ВНУТРИ waitForPrinterReady — по возрасту кадра состояния
         (CAT_STALE_PAUSE_MS), а не вслепую: слепой сброс глотал и НАСТОЯЩУЮ
         паузу, пришедшую прямо перед печатью (нашёл Playwright-регресс v163). */
      const write = async (data: Uint8Array<ArrayBuffer>): Promise<void> => {
        try {
          if (fast) await ch.writeValueWithoutResponse(data);
          else await ch.writeValue(data);
        } catch (e) {
          throw new HprtBleError("failed", e);
        }
      };
      const flush = async (): Promise<void> => {
        // Flow-control ПЕРЕД каждой записью (kitty-web flush())
        await this.waitForPrinterReady(opts?.log);
        if (size === 0) return;
        const copy = new Uint8Array(size);
        copy.set(buffer.subarray(0, size));
        await write(copy);
        sentBytes += size;
        flushes += 1;
        size = 0;
        opts?.onProgress?.(total > 0 ? sentBytes / total : 1);
        if (delayMs > 0) await sleep(delayMs);
      };
      for (const frame of frames) {
        if (frame.length === 0) continue;
        if (frame.length > mtu) {
          // В протоколе кадров больше mtu не бывает (max BITMAP = 57 Б);
          // на случай будущего расширения — flush и запись по частям
          await flush();
          for (let off = 0; off < frame.length; off += mtu) {
            const part = frame.subarray(off, Math.min(off + mtu, frame.length));
            const copy = new Uint8Array(part.byteLength);
            copy.set(part);
            await write(copy);
            sentBytes += copy.length;
            flushes += 1;
            opts?.onProgress?.(sentBytes / total);
            if (delayMs > 0) await sleep(delayMs);
          }
          continue;
        }
        if (size + frame.length > mtu) await flush();
        buffer.set(frame, size);
        size += frame.length;
      }
      await flush();
      // Дрейн: хвост задания должен дойти до MCU и дать старт печати
      await sleep(CAT_TAIL_DRAIN_MS);
      opts?.log?.(
        `${stamp()} ↑ ${total} Б / ${frames.length} кадров / ${flushes} flush × ≤${mtu} Б, пауза ${delayMs} мс`
      );
    } finally {
      this.sending = false;
    }
  }
}

export { clampChunk, clampDelay, stamp as hprtStamp };

/* -------------- Объединённая BLE-кнопка MX-серии (v1.0.66) -------------- */

/**
 * Выбор устройства для объединённой Bluetooth-кнопки (MXW01 + вся MX-серия
 * «котиковых»). Пикер — acceptAllDevices с полным optionalServices, как у
 * cat/HPRT-транспорта: фильтр по сервисам (ae30/af30, как у старого драйвера
 * MXW01) потерял бы «котиковых» с серийными профилями ab00/ff00/ae00.
 * Бросает HprtBleError("cancelled") при отмене выбора.
 */
export async function pickBleDevice(log?: HprtLogFn): Promise<BtDevice> {
  const bt = (navigator as unknown as BtNavigator).bluetooth;
  if (!bt || typeof bt.requestDevice !== "function") throw new HprtBleError("noApi");
  log?.(`${stamp()} ↔ requestDevice (объединённая кнопка, ${HPRT_OPTIONAL_SERVICES.length} services)`);
  try {
    return await bt.requestDevice({ acceptAllDevices: true, optionalServices: HPRT_OPTIONAL_SERVICES });
  } catch (e) {
    log?.(`${stamp()} ✕ requestDevice: ${(e as Error)?.name ?? "?"}`);
    throw new HprtBleError("cancelled", e);
  }
}

export type MxGattFamily = "mxw01" | "cat";

/** Фиксированный зондр MXW01 — запрос статуса GetStatus (0xa1) драйвера
 *  mxw01-thermal-printer: b(161, [0]) = [22 21 a1 00 01 00 | 00 | crc | ff];
 *  CRC-8 poly 0x07 от [0x00] = 0x00. Кадр постоянный, считаем один раз. */
const MXW01_PROBE = new Uint8Array([0x22, 0x21, 0xa1, 0x00, 0x01, 0x00, 0x00, 0x00, 0xff]);
/** Зондр «котиковых» — get_device_state (0xa3); настоящий принтер отвечает
 *  кадром состояния 51 78 … на ae02. Тот же формат, что хвост задания. */
const CAT_PROBE = makeFrame(CAT_CMD.GET_DEVICE_STATE, [0x00], CAT_TYPE_TRANSFER) as Uint8Array<ArrayBuffer>;

function btWrite(ch: BtCharacteristic, data: Uint8Array<ArrayBuffer>): Promise<void> {
  return ch.properties.writeWithoutResponse && !ch.properties.write
    ? ch.writeValueWithoutResponse(data)
    : ch.writeValue(data);
}

/**
 * GATT-подключение с повторами (v1.0.67): дешёвые cat-клоны после разрыва
 * предыдущей сессии не всегда успевают принять новое подключение — Chrome
 * отдаёт «GATT Server is disconnected»/«Network Error» на первой попытке.
 * 3 попытки с паузой 400 мс: для прошивки это мгновение, для пользователя —
 * разница между «Не удалось подключиться» и рабочей печатью.
 */
async function gattConnectRetry(
  gatt: { connect(): Promise<BtServer> },
  log?: HprtLogFn,
  attempts = 3
): Promise<BtServer> {
  let last: unknown;
  for (let i = 0; i < attempts; i++) {
    try {
      return await gatt.connect();
    } catch (e) {
      last = e;
      if (i < attempts - 1) {
        log?.(
          `${stamp()} ! gatt.connect попытка ${i + 1}/${attempts} не прошла — повтор через 400 мс`
        );
        await sleep(400);
      }
    }
  }
  throw last;
}

/**
 * «Тёплая» GATT-сессия детекта (v1.0.67): артефакты успешного зондирования
 * для передачи в cat-транспорт БЕЗ переподключения. Раньше детект закрывал
 * свою GATT-сессию, и транспорт открывал новую — на дешёвой прошивке MX-клонов
 * второе подключение сразу после разрыва первого часто проваливалось
 * («профиль есть — подключения нет»: зондирование проходит, а транспорт
 * получает отказ gatt.connect). Теперь сессия живёт дальше: transport
 * использует готовые server/tx/rx и не вызывает gatt.connect вовсе.
 */
export interface MxWarmSession {
  server: BtServer;
  /** UUID печатного сервиса (для журнала/профиля) */
  serviceUuid: string;
  /** write-характеристика печати (ae01) */
  tx: BtCharacteristic;
  /** notify-канал состояния (ae02) или null, если его нет */
  rx: BtCharacteristic | null;
}

export interface MxDetectResult extends MxWarmSession {
  family: MxGattFamily;
}

/** Результат «определить не удалось / артефактов нет» — транспорт подключится сам */
const MX_DETECT_NO_SESSION: MxDetectResult = {
  family: "cat",
  server: null as unknown as BtServer,
  serviceUuid: "",
  tx: null as unknown as BtCharacteristic,
  rx: null,
};

/**
 * Автодетект семейства MX-принтера по GATT (объединённая кнопка), v1.0.67:
 * MXW01 (протокол 22 21 …) или «котиковый» cat (кадры 51 78 …).
 *
 * Как решаем: подключаемся к GATT (с повторами), находим печатный сервис
 * ae30 (af30 — macOS-альтернатива), подписываемся на ae02 и шлём в ae01 зонд
 * статуса MXW01 (GetStatus 0xa1), следом зонд cat (get_device_state 0xa3);
 * ответ классифицируем по шапке кадра: 22 21 → MXW01, 51 78 → cat. ЖИВОЙ
 * MXW01 всегда отвечает на статус-зонд; молчание на оба зонда — «котиковый»
 * (протоколы взаимно игнорируют чужие кадры, так что зонды безопасны).
 * Не-MX устройства без ae30/af30 (ab00/ff00/ae00-серия) — сразу cat.
 *
 * v1.0.67: GATT-сессия НЕ закрывается — артефакты (server/tx/rx) возвращаются
 * вызывающему (см. MxWarmSession). Подписка на ae02 и её слушатель снимаются —
 * транспорт настраивает свои. Старое поведение (закрыть сессию) — обёртка
 * detectMxGattFamily ниже.
 */
export async function detectMxGattFamilyEx(
  device: BtDevice,
  log?: HprtLogFn
): Promise<MxDetectResult> {
  if (!device.gatt) return MX_DETECT_NO_SESSION;
  log?.(`${stamp()} ⟲ определяю семейство принтера: ${device.name ?? device.id}`);
  let server: BtServer;
  try {
    server = await gattConnectRetry(device.gatt, log);
  } catch {
    return MX_DETECT_NO_SESSION;
  }
  const closeQuietly = () => {
    try {
      server.disconnect();
    } catch {
      /* уже разорвано */
    }
  };
  try {
    let svc: BtService | null = null;
    for (const s of [0xae30, 0xaf30]) {
      try {
        svc = await server.getPrimaryService(s);
        break;
      } catch {
        /* сервиса нет — пробуем следующий */
      }
    }
    if (!svc) {
      log?.(`${stamp()} · ae30/af30 нет — семейство cat (серийные профили ab00/ff00/ae00…)`);
      closeQuietly();
      return MX_DETECT_NO_SESSION;
    }
    let tx: BtCharacteristic | null = null;
    try {
      tx = await svc.getCharacteristic(0xae01);
    } catch {
      tx = null;
    }
    if (!tx || !(tx.properties.write || tx.properties.writeWithoutResponse)) {
      log?.(`${stamp()} · ae01 (write) не найден — семейство cat`);
      closeQuietly();
      return MX_DETECT_NO_SESSION;
    }
    let rx: BtCharacteristic | null = null;
    try {
      rx = await svc.getCharacteristic(0xae02);
    } catch {
      rx = null;
    }
    if (!rx) {
      // MXW01-драйверу обязателен канал статуса ae02 — без него путь MXW01
      // невозможен в принципе, а cat-транспорт работает и без notify:
      // тёплую сессию с tx передаём, rx = null (v1.0.67)
      log?.(`${stamp()} · ae02 (notify) не найден — семейство cat (сессия передана без notify)`);
      return {
        family: "cat",
        server,
        serviceUuid: svc.uuid,
        tx,
        rx: null,
      };
    }
    let answer: Uint8Array | null = null;
    const onNotify = (ev: Event) => {
      if (answer) return;
      const dv = (ev.target as { value?: DataView } | null)?.value;
      if (!dv || dv.byteLength < 2) return;
      answer = new Uint8Array(dv.buffer, dv.byteOffset, dv.byteLength);
    };
    let subscribed = false;
    try {
      rx.addEventListener("characteristicvaluechanged", onNotify);
      await rx.startNotifications();
      subscribed = true;
    } catch {
      subscribed = false;
    }
    try {
      if (subscribed) {
        const t0 = Date.now();
        try {
          await btWrite(tx, MXW01_PROBE);
          log?.(`${stamp()} → зонд MXW01 (22 21 a1 …)`);
        } catch {
          log?.(`${stamp()} ! зонд MXW01 не записался`);
        }
        await sleep(150);
        try {
          await btWrite(tx, CAT_PROBE);
          log?.(`${stamp()} → зонд cat (51 78 a3 …)`);
        } catch {
          log?.(`${stamp()} ! зонд cat не записался`);
        }
        while (!answer && Date.now() - t0 < 1200) await sleep(30);
      }
      if (answer) {
        const a = answer as Uint8Array;
        const family: MxGattFamily = a[0] === 0x51 && a[1] === 0x78 ? "cat" : "mxw01";
        log?.(
          `${stamp()} ✓ ответ на зонд: ${Array.from(a.subarray(0, Math.min(a.length, 6)))
            .map((b) => b.toString(16).padStart(2, "0"))
            .join(" ")} — семейство ${family === "cat" ? "cat (MX10 и родня)" : "MXW01"}`
        );
        return { family, server, serviceUuid: svc.uuid, tx, rx };
      }
      // Тишина на статус-зонд MXW01: живой MXW01 отвечает всегда, значит
      // перед нами «котиковый» (или неработающий MXW01 — cat-путь честнее)
      log?.(`${stamp()} · тишина на зонды — семейство cat`);
      return { family: "cat", server, serviceUuid: svc.uuid, tx, rx };
    } finally {
      // v1.0.67: свою подписку на ae02 снимаем, НО GATT-сессию сохраняем —
      // транспорт получает готовые server/tx/rx без переподключения
      try {
        rx.removeEventListener("characteristicvaluechanged", onNotify);
        if (subscribed) await rx.stopNotifications();
      } catch {
        /* подписка детекта снята — не критично */
      }
    }
  } catch (e) {
    // Неожиданная ошибка GATT-обхода: сессию закрываем — транспорт
    // подключится сам с нуля (старое поведение)
    closeQuietly();
    return MX_DETECT_NO_SESSION;
  }
}

/**
 * Упрощённая обёртка (старое поведение v1.0.66): определить семейство и
 * закрыть GATT-сессию за собой. Осталась для совместимости (тесты,
 * диагностика); объединённая кнопка использует detectMxGattFamilyEx —
 * тёплую передачу сессии cat-транспорту.
 */
export async function detectMxGattFamily(device: BtDevice, log?: HprtLogFn): Promise<MxGattFamily> {
  const res = await detectMxGattFamilyEx(device, log);
  if (res.server) {
    try {
      res.server.disconnect();
    } catch {
      /* уже разорвано */
    }
  }
  return res.family;
}
