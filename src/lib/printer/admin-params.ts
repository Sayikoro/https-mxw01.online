/**
 * ============================================================================
 *  КРИТИЧЕСКИЕ ПАРАМЕТРЫ ПЕЧАТИ ИЗ АДМИНКИ (v1.0.68).
 * ============================================================================
 *  Параметры протоколов печати («критические» — ошибка в них ломает печать)
 *  больше не настраиваются в «Настройках» сайта: их задаёт владелец сайта
 *  в админке (/admin → Настройки → «Печать — критические параметры»), они
 *  хранятся на сервере (admin/data/config.php) и отдаются публичным JSON:
 *
 *      GET /admin/?api=params → { ok: true, v: "1.0.68", printer: {…} }
 *
 *  Правила:
 *    1. Значения с сервера — АВТОРИТЕТНЫЕ: localStorage-настройки этих
 *       параметров больше не читаются и не пишутся (контексты берут значения
 *       из этого стора). Так конфигурация единая для всех посетителей.
 *    2. Если админка не отвечает (офлайн-версия, статика без PHP, сбой
 *       сети) — используются заводские значения по умолчанию либо последний
 *       кеш из localStorage (mxw01-admin-params, живёт 7 дней).
 *    3. Обновление после сохранения в админке — при следующей загрузке
 *       страницы (кеш refetch 10 минут), без перезапуска приложения.
 *    4. Стор — useSyncExternalStore по образцу modules.ts: SSR-снимок
 *       детерминированный (дефолты), иначе React даёт бесконечный цикл
 *       рендера.
 * ============================================================================
 */
import { useSyncExternalStore } from "react";

export interface AdminPrinterParams {
  /** MX-серия (cat): скорость 1…127 (меньше — качественнее) */
  catSpeed: number;
  /** MX-серия (cat): энергия 1000…65535 */
  catEnergy: number;
  /** MX-серия (cat): прогон после печати 0…1000 */
  catFeed: number;
  /** HPRT: плотность TSPL 0…15 */
  hprtDensity: number;
  /** HPRT: язык команд */
  hprtProtocol: "tspl" | "escpos";
  /** HPRT: инверсия канваса */
  hprtInvert: boolean;
  /** HPRT: чёткая печать (гамма-усиление) */
  hprtHq: boolean;
  /** POS-USB: DPI головки 203|300|600 */
  usbDpi: number;
  /** POS-USB: инверсия канваса */
  usbInvert: boolean;
}

/** Заводские значения (совпадают с дефолтами драйверов и админки) */
export const ADMIN_PARAMS_DEFAULTS: AdminPrinterParams = {
  catSpeed: 45,
  catEnergy: 24000,
  catFeed: 100,
  hprtDensity: 8,
  hprtProtocol: "tspl",
  hprtInvert: false,
  hprtHq: false,
  usbDpi: 203,
  usbInvert: false,
};

const CACHE_KEY = "mxw01-admin-params";
const CHANGE_EVENT = "mxw01:admin-params";
/** Повторный запрос к админке не чаще раза в 10 минут */
const REFETCH_MS = 10 * 60 * 1000;
/** Кеш старше 7 дней не доверяем (заводские дефолты надёжнее) */
const CACHE_TTL_MS = 7 * 24 * 60 * 60 * 1000;

interface CacheShape {
  t: number;
  p: Partial<AdminPrinterParams>;
}

/* ------------------------- валидация значений ------------------------- */

function clampInt(v: unknown, min: number, max: number, fallback: number): number {
  const n = Math.round(typeof v === "number" ? v : Number(v));
  if (!Number.isFinite(n)) return fallback;
  return Math.min(max, Math.max(min, n));
}

function clampBool(v: unknown, fallback: boolean): boolean {
  return typeof v === "boolean" ? v : fallback;
}

/** Из произвольного JSON — только знакомые ключи, с клампом диапазонов */
export function sanitizeAdminParams(raw: unknown): AdminPrinterParams {
  const d = ADMIN_PARAMS_DEFAULTS;
  if (typeof raw !== "object" || raw === null) return { ...d };
  const o = raw as Record<string, unknown>;
  return {
    catSpeed: clampInt(o.catSpeed, 1, 127, d.catSpeed),
    catEnergy: clampInt(o.catEnergy, 1000, 65535, d.catEnergy),
    catFeed: clampInt(o.catFeed, 0, 1000, d.catFeed),
    hprtDensity: clampInt(o.hprtDensity, 0, 15, d.hprtDensity),
    hprtProtocol: o.hprtProtocol === "escpos" ? "escpos" : "tspl",
    hprtInvert: clampBool(o.hprtInvert, d.hprtInvert),
    hprtHq: clampBool(o.hprtHq, d.hprtHq),
    usbDpi: o.usbDpi === 300 || o.usbDpi === 600 || o.usbDpi === "300" || o.usbDpi === "600" ? Number(o.usbDpi) : d.usbDpi,
    usbInvert: clampBool(o.usbInvert, d.usbInvert),
  };
}

/* ------------------------------ хранилище ----------------------------- */

const listeners = new Set<() => void>();
let cache: AdminPrinterParams | null = null;
let fetchedAt = 0;
let fetchInFlight = false;

/** Снимок для клиента: кеш localStorage → дефолты (fetch догонит асинхронно) */
function snapshot(): AdminPrinterParams {
  if (cache) return cache;
  const base = { ...ADMIN_PARAMS_DEFAULTS };
  if (typeof window !== "undefined") {
    try {
      const raw = window.localStorage.getItem(CACHE_KEY);
      if (raw) {
        const c = JSON.parse(raw) as CacheShape;
        if (typeof c?.t === "number" && Date.now() - c.t < CACHE_TTL_MS) {
          Object.assign(base, sanitizeAdminParams(c.p));
        }
      }
    } catch {
      /* битый кеш — дефолты */
    }
  }
  cache = base;
  return cache;
}

/** SSR-снимок — детерминированные дефолты (кэшированный экземпляр) */
const SERVER_SNAPSHOT: AdminPrinterParams = { ...ADMIN_PARAMS_DEFAULTS };

function serverSnapshot(): AdminPrinterParams {
  return SERVER_SNAPSHOT;
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  ensureAdminParamsFetch();
  return () => listeners.delete(listener);
}

function notify(): void {
  for (const l of listeners) l();
  try {
    window.dispatchEvent(new Event(CHANGE_EVENT));
  } catch {
    /* не браузер */
  }
}

function persist(p: AdminPrinterParams): void {
  try {
    window.localStorage.setItem(CACHE_KEY, JSON.stringify({ t: Date.now(), p } satisfies CacheShape));
  } catch {
    /* нет localStorage — значения только на сессию */
  }
}

/**
 * Один общий запрос ?api=params (same-origin /admin/). Безопасно вызывать
 * сколько угодно раз: повтор не чаще REFETCH_MS, параллельный — один.
 * Ошибки тихие: админка может отсутствовать (офлайн-версия, статика).
 */
export function ensureAdminParamsFetch(): void {
  if (typeof window === "undefined" || fetchInFlight) return;
  if (Date.now() - fetchedAt < REFETCH_MS) return;
  fetchInFlight = true;
  fetch("/admin/?api=params", { cache: "no-store" })
    .then(async (res) => {
      if (!res.ok) throw new Error(String(res.status));
      const j = (await res.json()) as { ok?: boolean; printer?: unknown };
      if (!j || j.ok !== true) throw new Error("bad payload");
      const next = sanitizeAdminParams(j.printer);
      fetchedAt = Date.now();
      const prev = snapshot();
      cache = next;
      persist(next);
      if (JSON.stringify(prev) !== JSON.stringify(next)) notify();
    })
    .catch(() => {
      /* админка недоступна — живём на дефолтах/кеше; следующий шанс — REFETCH_MS */
      fetchedAt = Date.now();
    })
    .finally(() => {
      fetchInFlight = false;
    });
}

/** Хук компонента: текущие критические параметры печати */
export function useAdminPrinterParams(): AdminPrinterParams {
  return useSyncExternalStore(subscribe, snapshot, serverSnapshot);
}

/** Прямое чтение без подписки (для эффектов и не-React кода) */
export function getAdminPrinterParams(): AdminPrinterParams {
  return snapshot();
}
