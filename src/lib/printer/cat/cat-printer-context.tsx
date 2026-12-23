"use client";
/**
 * ============================================================================
 *  КОНТЕКСТ CAT-ПЕЧАТИ (MX10 и родственные принтеры по Bluetooth).
 * ============================================================================
 *  Четвёртый транспорт (v1.0.61) рядом с BLE (MXW01), HPRT и POS-USB:
 *    1. протокол — cat-protocol.ts (порт проверенного thermy: кадры
 *       51 78 …, CRC-8 poly 0x07, решётка BITMAP 0xa2, 384 точки);
 *    2. BLE-транспорт — переиспользован HprtBleTransport (автопрофиль GATT
 *       по известным сервисам AE00/FF00/AB00…, чанки, паузы, журнал);
 *    3. printCanvas(canvas) — тот же ч/б конвейер, что у POS-USB/HPRT
 *       (бинарный холст → ресемпл до 384 точек → обрезка пустых полей →
 *       задание cat: prepare + строки + finish);
 *    4. настройки в localStorage (mxw01-cat-*): размер чанка и пауза
 *       (диагностика). Скорость/энергия/прогон — КРИТИЧЕСКИЕ параметры,
 *       с v1.0.68 задаются в админке (admin-params.ts, ?api=params).
 *  Ошибки бросаются как Error с ГОТОВЫМ переводом (t()) — вкладки просто
 *  показывают e.message в тосте (как в hprt/usb-printer-context).
 * ============================================================================
 */
import React, {
  createContext,
  useCallback,
  useContext,
  useEffect,
  useMemo,
  useRef,
  useState,
} from "react";
import type { Translator } from "@/lib/printer/i18n";
import {
  HprtBleError,
  HprtBleTransport,
  clampChunk,
  clampDelay,
  type BleProfileInfo,
  type BtDevice,
  type DiscoveredService,
  type MxWarmSession,
} from "@/lib/printer/hprt/ble-transport";
import {
  isBinaryRgba,
  resampleBinary,
  trimBlankRows,
} from "@/lib/printer/usb/raster";
import { useAdminPrinterParams } from "@/lib/printer/admin-params";
import {
  buildCatFrameSequence,
  CAT_ENERGY_DEFAULT,
  CAT_EXTRA_FEED_DEFAULT,
  CAT_SPEED_DEFAULT,
  CAT_TOP_RUNUP,
  CAT_WIDTH,
  catStateSummary,
} from "./cat-protocol";

/* ------------------------------- Типы ---------------------------------- */

export type CatStatus =
  | "unsupported"
  | "disconnected"
  | "connecting"
  | "connected"
  | "printing";

/* --------------------------- localStorage ------------------------------ */

const CHUNK_KEY = "mxw01-cat-chunk";
const DELAY_KEY = "mxw01-cat-delay";

/** Flush-буфер по умолчанию: kitty-web копит кадры в буфер 200 Байт */
const CAT_CHUNK_DEFAULT = 200;
/** Пауза после каждого flush: kitty-web flush(): await delay(20) */
const CAT_DELAY_DEFAULT = 20;

function readLsNumber(key: string, fallback: number): number {
  try {
    const raw = window.localStorage.getItem(key);
    if (raw !== null) {
      const n = Number(raw);
      if (Number.isFinite(n) && n >= 0) return n;
    }
  } catch {
    /* нет localStorage — берём значение по умолчанию */
  }
  return fallback;
}

function writeLs(key: string, value: string): void {
  try {
    window.localStorage.setItem(key, value);
  } catch {
    /* переполнение — настройка живёт до перезагрузки */
  }
}

/** URL-параметры диагностики (?nobt=1) — как в printer/hprt-контекстах */
function urlHas(name: string): boolean {
  try {
    return typeof window !== "undefined" && new URLSearchParams(window.location.search).has(name);
  } catch {
    return false;
  }
}

function clampSpeed(n: number): number {
  if (!Number.isFinite(n)) return CAT_SPEED_DEFAULT;
  return Math.min(127, Math.max(1, Math.round(n)));
}

function clampEnergy(n: number): number {
  if (!Number.isFinite(n)) return CAT_ENERGY_DEFAULT;
  return Math.min(0xffff, Math.max(1000, Math.round(n)));
}

function clampFeed(n: number): number {
  if (!Number.isFinite(n)) return CAT_EXTRA_FEED_DEFAULT;
  return Math.min(1000, Math.max(0, Math.round(n)));
}

/* ------------------------------ Контекст ------------------------------- */

interface CatPrinterContextValue {
  /** Web Bluetooth доступен (Chrome/Edge/Opera, beacio для Safari) */
  supported: boolean;
  status: CatStatus;
  deviceName: string | null;
  /** Найденный GATT-профиль (после подключения) */
  profile: BleProfileInfo | null;
  lastError: string | null;
  /** Журнал подключения/отправки (последние 400 строк) */
  logs: string[];
  connect: () => Promise<void>;
  /** v1.0.66: подключить УЖЕ выбранное объединённой кнопкой устройство
   *  (пикер открывается один раз, семейство уже определено).
   *  v1.0.67: warm — тёплая GATT-сессия детекта (detectMxGattFamilyEx):
   *  транспорт принимает готовые server/tx/rx без переподключения. */
  connectPreset: (device: BtDevice, warm?: MxWarmSession | null) => Promise<void>;
  disconnect: () => Promise<void>;
  /** Карта сервисов/характеристик подключённого принтера */
  enumerate: () => Promise<DiscoveredService[]>;
  /** Raw-консоль диагностики: отправить сырые байты */
  sendRaw: (bytes: Uint8Array) => Promise<void>;
  clearLogs: () => void;
  /** Печать canvas; ошибки — Error с готовым переводом */
  printCanvas: (canvas: HTMLCanvasElement, opts?: CatPrintCanvasOptions) => Promise<void>;
  /** Прогресс отправки последней печати 0…1 */
  progress: number;
  /* Настройки: критические (скорость/энергия/прогон) приходят из админки
   * (admin-params.ts) — сеттеров у них больше нет; чанк/пауза — диагностика */
  speed: number;
  energy: number;
  extraFeed: number;
  chunkSize: number;
  setChunkSize: (n: number) => void;
  chunkDelayMs: number;
  setChunkDelayMs: (n: number) => void;
}

export interface CatPrintCanvasOptions {
  /** Прогресс отправки 0…1 */
  onProgress?: (p: number) => void;
}

const CatPrinterContext = createContext<CatPrinterContextValue | null>(null);

export function CatPrinterProvider({
  children,
  t,
}: {
  children: React.ReactNode;
  /** Переводчик приходит ЧЕРЕЗ ПРОПС от корня страницы (см. AppRoot) */
  t: Translator;
}) {
  const transportRef = useRef<HprtBleTransport | null>(null);
  const [supported, setSupported] = useState(false);
  const [status, setStatus] = useState<CatStatus>("disconnected");
  const [deviceName, setDeviceName] = useState<string | null>(null);
  const [profile, setProfile] = useState<BleProfileInfo | null>(null);
  const [lastError, setLastError] = useState<string | null>(null);
  const [logs, setLogs] = useState<string[]>([]);
  const [progress, setProgress] = useState(0);
  const [chunkSize, setChunkSizeState] = useState(CAT_CHUNK_DEFAULT);
  const [chunkDelayMs, setChunkDelayMsState] = useState(CAT_DELAY_DEFAULT);
  const printingRef = useRef(false);

  /* --- v1.0.68: критические параметры — из админки (авторитетные значения
   * сервера; сеттеров нет, localStorage этих параметров больше не читается).
   * Хук подписан на стор: после fetch ?api=params значения обновятся сами. --- */
  const adminParams = useAdminPrinterParams();
  const speed = clampSpeed(adminParams.catSpeed);
  const energy = clampEnergy(adminParams.catEnergy);
  const extraFeed = clampFeed(adminParams.catFeed);

  /* --- v1.0.66: батчинг журнала ------------------------------------------------
   * Каждая строка журнала раньше означала немедленный setLogs → перерисовку
   * всего дерева. Во время длинной печати транспорт и обработчик нотификаций
   * генерируют строки десятки раз в секунду: главный поток голодал,
   * BLE-записи и опрос паузы запаздывали — принтер печатал рывками
   * («по 1-2 мм в 1-10 секунд» на длинных ценниках). Теперь строки копятся
   * в ref-буфере и сбрасываются одним setLogs не чаще раза в 250 мс. */
  const logBufRef = useRef<string[]>([]);
  const logTimerRef = useRef<ReturnType<typeof setTimeout> | null>(null);
  /** Время последнего обновления прогресса (троттлинг 4 Гц, v1.0.66) */
  const lastProgressRef = useRef(0);

  const log = useCallback((line: string) => {
    logBufRef.current.push(line);
    if (logTimerRef.current !== null) return;
    logTimerRef.current = setTimeout(() => {
      logTimerRef.current = null;
      const batch = logBufRef.current;
      logBufRef.current = [];
      if (batch.length === 0) return;
      setLogs((prev) => {
        const next = prev.length + batch.length >= 400 ? prev.slice(prev.length + batch.length - 400) : prev.slice();
        for (const l of batch) next.push(l);
        return next;
      });
    }, 250);
  }, []);

  /* Финальный сброс буфера журнала при размонтировании */
  useEffect(
    () => () => {
      if (logTimerRef.current !== null) clearTimeout(logTimerRef.current);
    },
    []
  );

  /* --- localStorage и живая проверка Web Bluetooth (после монтирования) ---
   * SSR-разметка детерминирована: supported ставится только после mount. */
  useEffect(() => {
    try {
      setChunkSizeState(clampChunk(readLsNumber(CHUNK_KEY, CAT_CHUNK_DEFAULT)));
      setChunkDelayMsState(clampDelay(readLsNumber(DELAY_KEY, CAT_DELAY_DEFAULT)));
    } catch {
      /* нет localStorage — дефолты */
    }
    const check = () => setSupported(!urlHas("nobt") && webBluetoothOk());
    check();
    const iv = setInterval(check, 1000);
    const onChange = () => check();
    window.addEventListener("focus", onChange);
    document.addEventListener("visibilitychange", onChange);
    return () => {
      clearInterval(iv);
      window.removeEventListener("focus", onChange);
      document.removeEventListener("visibilitychange", onChange);
    };
  }, []);

  useEffect(() => {
    if (!supported) {
      setStatus((prev) => (prev === "disconnected" ? "unsupported" : prev));
      return;
    }
    setStatus((prev) => (prev === "unsupported" ? "disconnected" : prev));
  }, [supported]);

  const ensureTransport = useCallback((): HprtBleTransport => {
    if (!transportRef.current) {
      transportRef.current = new HprtBleTransport();
      // Обрыв соединения (принтер выключили) — честный статус без перезагрузки
      transportRef.current.onDisconnected = () => {
        setStatus("disconnected");
        setProfile(null);
        setDeviceName(null);
      };
      // Кадры состояния 51 78 … 01 (бумага/крышка/пауза) — в журнал
      // диагностики: без них «молчаливый» принтер необъясним
      transportRef.current.onCatState = (state) => {
        log(`принтер: ${catStateSummary(state)}`);
      };
    }
    return transportRef.current;
  }, [log]);

  const translateError = useCallback(
    (key: HprtBleError["key"]): string => {
      const map: Record<HprtBleError["key"], string> = {
        cancelled: t("cat.err.cancelled"),
        noApi: t("cat.unsupported"),
        noGatt: t("cat.err.connectFailed"),
        noProfile: t("cat.err.noProfile"),
        notConnected: t("cat.err.notConnected"),
        busy: t("cat.err.busy"),
        failed: t("cat.err.transferFailed"),
        paper: t("cat.err.paper"),
        cover: t("cat.err.cover"),
        overheat: t("cat.err.overheat"),
        lowPower: t("cat.err.lowPower"),
        pause: t("cat.err.pause"),
      };
      return map[key] ?? key;
    },
    [t]
  );

  const connectInner = useCallback(
    async (preset?: BtDevice, warm?: MxWarmSession | null) => {
      if (!supported) throw new Error(t("cat.unsupported"));
      if (status === "connecting" || status === "connected" || status === "printing") return;
      setLastError(null);
      setStatus("connecting");
      const tr = ensureTransport();
      try {
        const name = await tr.connect(log, preset, warm);
        setDeviceName(name || "MX10");
        setProfile(tr.profile);
        setStatus("connected");
        log(`${name || "MX10"} — готов к печати (cat-протокол)`);
        const st = tr.lastCatState();
        if (st) log(`принтер: ${catStateSummary(st)}`);
      } catch (e) {
        setStatus("disconnected");
        if (e instanceof HprtBleError) {
          const msg = translateError(e.key);
          setLastError(msg);
          throw new Error(msg);
        }
        const msg = (e as Error)?.message ?? t("cat.err.connectFailed");
        setLastError(msg);
        throw new Error(msg);
      }
    },
    [ensureTransport, log, status, supported, t, translateError]
  );

  const connect = useCallback(() => connectInner(), [connectInner]);

  /** v1.0.66: подключение к устройству, выбранному объединённой BLE-кнопкой.
   *  v1.0.67: warm — тёплая GATT-сессия детекта (без переподключения). */
  const connectPreset = useCallback(
    (device: BtDevice, warm?: MxWarmSession | null) => connectInner(device, warm),
    [connectInner]
  );

  const disconnect = useCallback(async () => {
    const tr = transportRef.current;
    if (tr) {
      try {
        await tr.disconnect();
      } catch {
        /* уже разорвано */
      }
    }
    setStatus(supported ? "disconnected" : "unsupported");
    setProfile(null);
    setDeviceName(null);
  }, [supported]);

  const enumerate = useCallback(async (): Promise<DiscoveredService[]> => {
    const tr = transportRef.current;
    if (!tr) throw new Error(t("cat.err.notConnected"));
    return tr.enumerateServices();
  }, [t]);

  const sendRaw = useCallback(
    async (bytes: Uint8Array) => {
      const tr = transportRef.current;
      if (!tr) throw new Error(t("cat.err.notConnected"));
      await tr.send(bytes, { chunkSize, chunkDelayMs, log });
    },
    [chunkDelayMs, chunkSize, log, t]
  );

  const clearLogs = useCallback(() => setLogs([]), []);

  const printCanvas = useCallback(
    async (canvas: HTMLCanvasElement, opts?: CatPrintCanvasOptions) => {
      if (!supported) throw new Error(t("cat.unsupported"));
      if (printingRef.current) throw new Error(t("cat.err.busy"));
      const tr = ensureTransport();
      // Принтер не подключён — подключаем прямо из этого клика (user gesture)
      if (!tr.isConnected()) {
        await connect();
      }
      const srcCtx = canvas.getContext("2d");
      if (!srcCtx) throw new Error(t("pc.canvasUnavailable"));
      const srcImg = srcCtx.getImageData(0, 0, canvas.width, canvas.height);
      const binary = isBinaryRgba(srcImg.data);
      // Печатная ширина MX10 — CAT_WIDTH точек: бинарный растр ресемплим
      // (box/nearest), полутоновый — канвасом; пустые поля сверху/снизу
      // срезаем (чистый расход ленты), как у HPRT/POS
      let img = binary
        ? resampleBinary(
            { data: srcImg.data, width: srcImg.width, height: srcImg.height },
            CAT_WIDTH
          )
        : rasterizeToWidth(canvas, CAT_WIDTH, t);
      if (binary) {
        img = trimBlankRows(img);
      }
      setStatus("printing");
      printingRef.current = true;
      lastProgressRef.current = 0;
      try {
        // Модель kitty-web: кадры задания (с превращением пустых строк в
        // feed) уходят буферами по 200 Байт целыми кадрами, пауза 20 мс
        // после каждой записи и ожидание снятия паузы подачи
        const seq = buildCatFrameSequence(img.data, img.width, img.height, {
          speed,
          energy,
          extraFeed,
        });
        log(
          `cat: задание ${img.width}×${img.height}: ${seq.bitmapLines} строк BITMAP (вкл. разгон ${CAT_TOP_RUNUP}), ${seq.fedLines} пустых → feed, ${seq.frames.length} кадров, ${seq.totalBytes} Б (speed ${speed}, energy ${energy})`
        );
        await tr.sendFrames(seq.frames, {
          flushMtu: chunkSize,
          flushDelayMs: chunkDelayMs,
          log,
          // v1.0.66: прогресс — не чаще 4 Гц (каждый flush — это сотни
          // вызовов на длинном задании; каждый setProgress рендерил всё
          // дерево и душил BLE-конвейер). Финальное 1 — всегда.
          onProgress: (p) => {
            const now = Date.now();
            if (p < 1 && now - lastProgressRef.current < 250) return;
            lastProgressRef.current = now;
            setProgress(p);
            opts?.onProgress?.(p);
          },
        });
        setProgress(1);
        opts?.onProgress?.(1);
        setStatus("connected");
        log("cat: задание отправлено");
      } catch (e) {
        setStatus("connected");
        if (e instanceof HprtBleError) {
          const msg = translateError(e.key);
          setLastError(msg);
          throw new Error(msg);
        }
        const msg = (e as Error)?.message ?? t("cat.err.transferFailed");
        setLastError(msg);
        throw new Error(msg);
      } finally {
        printingRef.current = false;
      }
    },
    [chunkDelayMs, chunkSize, connect, energy, ensureTransport, extraFeed, log, speed, supported, t, translateError]
  );

  /* Сеттеры с записью в localStorage (чанк/пауза — параметры диагностики) */
  const setChunkSize = useCallback((n: number) => {
    const v = clampChunk(n);
    setChunkSizeState(v);
    writeLs(CHUNK_KEY, String(v));
  }, []);
  const setChunkDelayMs = useCallback((n: number) => {
    const v = clampDelay(n);
    setChunkDelayMsState(v);
    writeLs(DELAY_KEY, String(v));
  }, []);

  const value = useMemo<CatPrinterContextValue>(
    () => ({
      supported,
      status,
      deviceName,
      profile,
      lastError,
      logs,
      connect,
      connectPreset,
      disconnect,
      enumerate,
      sendRaw,
      clearLogs,
      printCanvas,
      progress,
      speed,
      energy,
      extraFeed,
      chunkSize,
      setChunkSize,
      chunkDelayMs,
      setChunkDelayMs,
    }),
    [
      supported,
      status,
      deviceName,
      profile,
      lastError,
      logs,
      connect,
      connectPreset,
      disconnect,
      enumerate,
      sendRaw,
      clearLogs,
      printCanvas,
      progress,
      speed,
      energy,
      extraFeed,
      chunkSize,
      setChunkSize,
      chunkDelayMs,
      setChunkDelayMs,
    ]
  );

  return <CatPrinterContext.Provider value={value}>{children}</CatPrinterContext.Provider>;
}

/* ------------------------------ Хелперы -------------------------------- */

/** Доступ к Web Bluetooth (тот же критерий, что в hprt-транспорте) */
function webBluetoothOk(): boolean {
  if (typeof navigator === "undefined") return false;
  try {
    const bt = (navigator as { bluetooth?: { requestDevice?: unknown } }).bluetooth;
    return typeof bt?.requestDevice === "function";
  } catch {
    return false;
  }
}

/** Полутоновый холст → канвас шириной target (как hprt rasterize) */
function rasterizeToWidth(
  canvas: HTMLCanvasElement,
  target: number,
  t: Translator
): { data: Uint8ClampedArray; width: number; height: number } {
  const srcCtx = canvas.getContext("2d");
  if (!srcCtx) throw new Error(t("pc.canvasUnavailable"));
  if (canvas.width === target) {
    const img = srcCtx.getImageData(0, 0, canvas.width, canvas.height);
    return { data: img.data, width: img.width, height: img.height };
  }
  const off = document.createElement("canvas");
  off.width = target;
  off.height = Math.max(1, Math.round((canvas.height * target) / canvas.width));
  const octx = off.getContext("2d");
  if (!octx) throw new Error(t("pc.canvasUnavailable"));
  octx.imageSmoothingEnabled = true;
  octx.imageSmoothingQuality = "high";
  octx.fillStyle = "#ffffff";
  octx.fillRect(0, 0, off.width, off.height);
  octx.drawImage(canvas, 0, 0, off.width, off.height);
  const img = octx.getImageData(0, 0, off.width, off.height);
  return { data: img.data, width: img.width, height: img.height };
}

export function useCatPrinter(): CatPrinterContextValue {
  const ctx = useContext(CatPrinterContext);
  if (!ctx) throw new Error("useCatPrinter must be used within CatPrinterProvider");
  return ctx;
}
