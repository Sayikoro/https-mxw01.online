/**
 * ============================================================================
 *  МОДУЛЬНЫЙ РЕЕСТР ПРИЛОЖЕНИЯ (v1.0.67).
 * ============================================================================
 *  Программа собрана из модулей — самодостаточных функциональных блоков:
 *  вкладки редактора (Лента, Ценник, Изображение) и транспорты печати
 *  (HPRT, POS-USB). Ядро приложения — объединённая Bluetooth-кнопка MX-серии
 *  (MXW01 + cat) — несущее и всегда включено: без него программа теряет смысл.
 *
 *  Правила модульности:
 *    1. Отключение модуля скрывает ТОЛЬКО его интерфейс: вкладки, пункты
 *       списка типов принтера и секции настроек. Контексты, данные и
 *       localStorage НЕ трогаются — включение модуля возвращает всё как было.
 *    2. Отключение модуля не должно ломать остальное: если активная вкладка
 *       или транспорт принадлежит отключённому модулю, приложение само
 *       переходит на доступные (см. page.tsx и TransportSelect).
 *    3. Новый модуль добавляется одной записью в MODULE_DEFS + условный
 *       рендер по isEnabled() — без правок остальной логики.
 *
 *  Состояние хранится в localStorage (mxw01-modules) как { id: boolean };
 *  отсутствующий ключ = значение по умолчанию (все вкладки включены,
 *  POS-USB выключен — он и так за экспериментальным свитчем).
 * ============================================================================
 */
import { useSyncExternalStore } from "react";

/** Идентификаторы модулей. Ядро (mx-ble) модулем НЕ является. */
export type ModuleId = "tape" | "pricetag" | "image" | "hprt" | "pos-usb";

export interface AppModuleDef {
  id: ModuleId;
  /** Ключ локали: название модуля */
  labelKey: string;
  /** Ключ локали: описание (подпись под свитчем) */
  descKey: string;
  /** Включён по умолчанию (и после сброса настроек) */
  default: boolean;
}

/** Порядок = порядок в разделе «Модули» настроек */
export const MODULE_DEFS: readonly AppModuleDef[] = [
  {
    id: "tape",
    labelKey: "mod.tape",
    descKey: "mod.tapeDesc",
    default: true,
  },
  {
    id: "pricetag",
    labelKey: "mod.pricetag",
    descKey: "mod.pricetagDesc",
    default: true,
  },
  {
    id: "image",
    labelKey: "mod.image",
    descKey: "mod.imageDesc",
    default: true,
  },
  {
    id: "hprt",
    labelKey: "mod.hprt",
    descKey: "mod.hprtDesc",
    default: true,
  },
  {
    id: "pos-usb",
    labelKey: "mod.pos",
    descKey: "mod.posDesc",
    default: false,
  },
];

export type ModuleState = Record<ModuleId, boolean>;

const MODULES_KEY = "mxw01-modules";
const CHANGE_EVENT = "mxw01:modules";

/** Значения по умолчанию (детерминированные для SSR) */
export function defaultModules(): ModuleState {
  const out = {} as ModuleState;
  for (const d of MODULE_DEFS) out[d.id] = d.default;
  return out;
}

/** Прочитать состояние из localStorage (безопасно вне браузера) */
export function readModules(): ModuleState {
  const base = defaultModules();
  if (typeof window === "undefined") return base;
  try {
    const raw = window.localStorage.getItem(MODULES_KEY);
    if (!raw) return base;
    const parsed = JSON.parse(raw) as Partial<Record<ModuleId, boolean>>;
    for (const d of MODULE_DEFS) {
      if (typeof parsed[d.id] === "boolean") base[d.id] = parsed[d.id] as boolean;
    }
  } catch {
    /* битый JSON / нет localStorage — дефолты */
  }
  return base;
}

function writeModules(state: ModuleState): void {
  try {
    window.localStorage.setItem(MODULES_KEY, JSON.stringify(state));
  } catch {
    /* нет localStorage — состояние только на сессию */
  }
}

/* --- внешний стор для useSyncExternalStore --- */
const listeners = new Set<() => void>();
let cache: ModuleState | null = null;

function snapshot(): ModuleState {
  if (!cache) cache = readModules();
  return cache;
}

/** SSR-снимок — детерминированные дефолты. ОБЯЗАТЕЛЬНО один экземпляр
 *  на всё время жизни модуля: React требует кэшированный getServerSnapshot
 *  («The result of getServerSnapshot should be cached») — новый объект
 *  каждый вызов даёт бесконечный цикл рендера. */
const SERVER_SNAPSHOT: ModuleState = defaultModules();

function serverSnapshot(): ModuleState {
  return SERVER_SNAPSHOT;
}

function subscribe(listener: () => void): () => void {
  listeners.add(listener);
  return () => listeners.delete(listener);
}

function notify(): void {
  cache = null;
  for (const l of listeners) l();
  try {
    window.dispatchEvent(new Event(CHANGE_EVENT));
  } catch {
    /* не браузер */
  }
}

/** Включить/выключить модуль (скрытие интерфейса — по isEnabled в UI) */
export function setModuleEnabled(id: ModuleId, enabled: boolean): void {
  const state = { ...snapshot(), [id]: enabled };
  writeModules(state);
  notify();
}

/** Вернуть все модули к значениям по умолчанию */
export function resetModules(): void {
  writeModules(defaultModules());
  notify();
}

/** Хук компонента: текущее состояние модулей + управление */
export function useAppModules(): {
  modules: ModuleState;
  setModule: (id: ModuleId, enabled: boolean) => void;
  reset: () => void;
  isEnabled: (id: ModuleId) => boolean;
} {
  const modules = useSyncExternalStore(subscribe, snapshot, serverSnapshot);
  return {
    modules,
    setModule: setModuleEnabled,
    reset: resetModules,
    isEnabled: (id: ModuleId) => modules[id],
  };
}
