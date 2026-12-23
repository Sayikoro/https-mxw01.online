#!/usr/bin/env python3
"""Проверка деплой-кита: объединение MX-кнопки + вкладки админки + параметры.

- НОВОЕ (должно быть): маркеры автодетекта семейства, нового описания
  Bluetooth, вкладок админки, критических параметров печати и ?api=params.
- СТАРОЕ (не должно быть): удалённые ключи локалей (баннер v1.0.62 и
  перенесённые в админку настройки v1.0.68).
"""
import sys
import zipfile

KIT = "download/mxw01-deploy-kit.zip"

# Маркеры нового кода (объединение MX-серии)
NEW_MARKS = {
    "описание BT «протокол определится сам» (RU)": "протокол определится сам",
    "описание BT «protocol auto-detected» (EN)": "protocol auto-detected",
    "лог автодетекта «определяю семейство принтера»": "определяю семейство принтера",
    "лог «семейство cat (MX10 и родня)»": "MX10 и родня",
    "новое имя блока настроек «MX-серия (cat-протокол)»": "MX-серия (cat-протокол)",
}
# Маркеры v1.0.68 (вкладки админки + критические параметры печати)
ADMIN_MARKS = {
    "вкладка «Обновление» в админке": "Обновление с GitHub",
    "вкладка «Настройки» в админке": "Печать — критические параметры",
    "кнопка установки обновления сайта": "Установить обновление сайта",
    "публичный JSON параметров (?api=params)": "api=params",
    "фронтовый стор admin-params": "mxw01-admin-params",
    "крит-блок на фронте (testid)": "crit-params",
}
# Маркеры v1.0.69 (канал обновления «как в Лакомке»)
UPDATE_MARKS = {
    "манифест канала в ките (в файле update-manifest.json)": '"type": "update"',
    "канал в панели /update: проверка gh_check_update": "gh_check_update",
    "канал в админке: проверка gh_check_update": "gh_check_update",
    "raw-ссылка дерева тега в обеих панелях": "'/' . UPDATES_DIR . '/' . update_archive_name",
    "фолбэк 302-редирект в панели /update": "gh_latest_via_redirect",
    "фолбэк 302-редирект в админке": "gh_latest_via_redirect",
    "в браузере манифеста (версия = релизу)": "update_manifest",
    "поголовная проверка Zip Slip в панели /update": "Zip Slip",
    "stale-кеш проверки в панели /update": "github-release-cache.php",
    "скачивание резервных копий в панели /update": "api=backup",
}
# Маркеры удалённого кода (не должны встречаться)
OLD_MARKS = {
    "ключ баннера v1.0.62 pc.maybeCatBanner": "maybeCatBanner",
    "ключ кнопки pc.maybeCatSwitch": "maybeCatSwitch",
    "ключ закрытия pc.maybeCatClose": "maybeCatClose",
    "ключ старого пункта dock.typeCat": "dock.typeCat",
    "ключ set.printUsbTitle (переехал в админку)": "printUsbTitle",
    "ключ usb.dpiHint (переехал в админку)": "dpiHint",
    "ключ cat.speedHint (переехал в админку)": "speedHint",
    "ключ hprt.protocol (переехал в админку)": '"hprt.protocol"',
}
# Панели PHP (проверка версии; ключ — путь внутри кита)
PHP_MARKS = {
    "admin/index.php": "1.0.70",
    "update/index.php": "1.0.70",
}
# Аудит v1.0.69 (правки безопасности; маркеры — PHP-исходники, они не минифицируются)
AUDIT_MARKS = {
    "админка: secure-cookie по X-Forwarded-Proto": "'secure' => $sec",
    "админка: display_errors выключен": "ini_set('display_errors', '0')",
    "админка: safe_err (пути не светятся в flash)": "function safe_err(string $msg)",
    "админка: чистка протухших записей lock.php": "$a + 86400 < $now",
    "админка: энергия MX до 65535 (форма)": 'max="65535"',
    "/update: блокировка подбора пароля": "function lock_fail(): void",
    "/update: secure-cookie по X-Forwarded-Proto": "'secure' => $sec",
    "/update: замедление перебора отключается в тестах": "MXW01_UPDATE_DELAY",
    "hit.php: кап 400 vid/мин в rate-limit": "count($rl['c']) >= 400",
}


def main() -> int:
    zf = zipfile.ZipFile(KIT)
    names = zf.namelist()
    js_blob = []
    php_ver_ok = []
    for n in names:
        if n.endswith((".js", ".html", ".txt", ".json", ".css", ".php")):
            js_blob.append(zf.read(n).decode("utf-8", "replace"))
    blob = "\n".join(js_blob)

    fails = 0
    print(f"Кит: {KIT} ({len(names)} файлов)")
    for label, mark in NEW_MARKS.items():
        ok = mark in blob
        print(f"  [{'OK' if ok else 'FAIL'}] НОВОЕ: {label}")
        fails += 0 if ok else 1
    for label, mark in ADMIN_MARKS.items():
        ok = mark in blob
        print(f"  [{'OK' if ok else 'FAIL'}] АДМИНКА/ПАРАМЕТРЫ: {label}")
        fails += 0 if ok else 1
    for label, mark in UPDATE_MARKS.items():
        ok = mark in blob
        print(f"  [{'OK' if ok else 'FAIL'}] КАНАЛ ОБНОВЛЕНИЯ: {label}")
        fails += 0 if ok else 1
    for label, mark in AUDIT_MARKS.items():
        ok = mark in blob
        print(f"  [{'OK' if ok else 'FAIL'}] АУДИТ v1.0.69: {label}")
        fails += 0 if ok else 1
    # Манифест обновления обязан существовать как ФАЙЛ кита
    has_manifest = "update-manifest.json" in names
    print(f"  [{'OK' if has_manifest else 'FAIL'}] КАНАЛ ОБНОВЛЕНИЯ: файл update-manifest.json в ките")
    fails += 0 if has_manifest else 1
    for label, mark in OLD_MARKS.items():
        bad = mark in blob
        print(f"  [{'OK' if not bad else 'FAIL'}] СТАРОЕ отсутствует: {label}")
        fails += 1 if bad else 0
    for path, ver in PHP_MARKS.items():
        # в ките панели лежат по своим путям (admin/index.php, update/index.php)
        cand = [n for n in names if n == path]
        if not cand:
            # запасной поиск по суффиксу
            cand = [n for n in names if n.endswith("/" + path)]
        ok = bool(cand)
        if ok:
            data = zf.read(cand[0]).decode("utf-8", "replace")
            ok = ver in data
        print(f"  [{'OK' if ok else 'FAIL'}] Панель {path} → версия {ver} ({len(cand)} файл(ов))")
        php_ver_ok.append(ok)
        fails += 0 if ok else 1

    print("ИТОГ:", "ВСЁ ОК" if fails == 0 else f"ПРОБЛЕМ: {fails}")
    return 0 if fails == 0 else 1


if __name__ == "__main__":
    sys.exit(main())
