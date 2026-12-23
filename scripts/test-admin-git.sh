#!/usr/bin/env bash
# ============================================================================
# Проверка самообновления админки с GitHub (v1.0.66): кнопка
# «Проверить обновление GIT» в /admin — обновляет ТОЛЬКО admin/index.php.
# Запуск: bash scripts/test-admin-git.sh
# Требует PHP CLI с zip+curl (в песочнице — work/bin/php; на хосте — php).
#
# Стенд: сайт v1.0.0 + админка «старой версии» (маркер TEST-OLD-ADMIN,
# ADMIN_VERSION=1.0.0); рядом панель /update с сохранённым репозиторием
# и токеном (админка переиспользует их конфиг); мок api.github.com
# (php -S), админка смотрит туда через MXW01_GH_API.
#
# Сценарий:
#   1. git_update БЕЗ настроек → уходит в преднастроенный репозиторий,
#      мок отвечает 404 → честная ошибка, файл не менялся;
#   2. создаём update/data/git.php (repo+token) → git_update: релиз
#      найден, кит скачан, admin/index.php заменён (маркер исчез,
#      версия 9.9.9-test), резервная копия со старым маркером создана;
#   3. сайт (version.json, index.html) и панель /update НЕ тронуты;
#   4. gh-kit-*.zip удалён; данные админки живы (сессия работает);
#   5. повторный git_update → «Обновление не требуется» (версии равны);
#   6. аудит содержит git_update; токен не светится в HTML;
#   7. CSRF: git_update с чужим токеном отклонён;
#   8. recovery: копия из data/backups возвращает старую админку.
# ============================================================================
set -u
cd "$(dirname "$0")/.."
PHP="work/bin/php"
command -v php >/dev/null 2>&1 && PHP="$(command -v php)"
[ -x "$PHP" ] || { echo "✗ PHP CLI не найден"; exit 1; }

GH_BASE="http://127.0.0.1:8102"
BASE="http://127.0.0.1:8103"
DIR="work/admin-git-test"
SITE="$DIR/site"
JAR="$DIR/cookies.txt"
TOKEN="ghp_TESTTOKEN1234567890"

passed=0; failed=0
ok()  { passed=$((passed+1)); echo "  ✓ $1"; }
bad() { failed=$((failed+1)); echo "  ✗ $1"; }
check(){ if [ -n "$2" ] && [ "$2" != "0" ]; then ok "$1"; else bad "$1"; fi; }

# ---------- подготовка стенда ----------
rm -rf "$DIR" "$JAR"
mkdir -p "$SITE/admin" "$SITE/update/data"
# «старая» админка: маркер + заниженная версия (имитируем прошлый релиз)
sed -e "s|^<?php\$|<?php\n/* TEST-OLD-ADMIN */|" \
    -e "s|define('ADMIN_VERSION', '1.0.70')|define('ADMIN_VERSION', '1.0.0')|" \
    scripts/php-admin/index.php > "$SITE/admin/index.php"
cp scripts/php-admin/hit.php "$SITE/admin/hit.php"
cp scripts/php-update/index.php "$SITE/update/index.php"
OLD_HASH=$(sha256sum "$SITE/admin/index.php" | cut -d' ' -f1)
printf '<html><body>OLD SITE 1.0.0</body></html>' > "$SITE/index.html"
printf '{"app":"mxw01-print","version":"1.0.0"}' > "$SITE/version.json"
# «новая» админка для кита: та же, но версия 9.9.9-test
sed "s|define('ADMIN_VERSION', '1.0.70')|define('ADMIN_VERSION', '9.9.9-test')|" \
    scripts/php-admin/index.php > "$DIR/admin-new.php"

# «кит» релиза 9.9.9-test: сайт + version.json + манифест канала + новая админка + новая панель
KIT="$DIR/kit.zip"
python3 - "$KIT" "$DIR/admin-new.php" "$SITE/update/index.php" <<'EOF'
import json, sys, zipfile
kit, admin, upd = sys.argv[1], sys.argv[2], sys.argv[3]
with zipfile.ZipFile(kit, "w", zipfile.ZIP_DEFLATED) as z:
    z.writestr("version.json", json.dumps({"app": "mxw01-print", "version": "9.9.9-test"}))
    z.writestr("update-manifest.json", json.dumps({"type": "update", "version": "9.9.9-test", "built_at": "2026-11-08T00:00:00Z", "git": "testsha2"}))
    z.writestr("index.html", "<html><body>NEW SITE 9.9.9-test</body></html>")
    z.writestr("_next/static/a.js", "new js")
    z.write(admin, "admin/index.php")
    z.write(upd, "update/index.php")
EOF

# ---------- мок api.github.com + веб-канала (дерево тега) ----------
cat > "$DIR/mock-gh.php" <<EOF
<?php
// Мок GitHub: /repos/testuser/mxw01 — «приватный репозиторий» API (Bearer $TOKEN);
// флаг api403 — лимит API (403). Веб-канал (как в Лакомке):
// /testuser/mxw01/releases/latest — 302 на тег, /testuser/mxw01/raw/<тег>/updates/… — архив;
// флаг webdown — веб-канал лежит.
\$uri = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
\$priv = (strpos(\$uri, '/repos/testuser/mxw01') === 0);
if (\$priv && (\$_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer $TOKEN') {
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['message' => 'Bad credentials']);
    exit;
}
if (\$uri === '/repos/testuser/mxw01/releases/latest') {
    if (file_exists('$DIR/api403')) {
        http_response_code(403);
        header('Content-Type: application/json');
        echo json_encode(['message' => 'API rate limit exceeded']);
        exit;
    }
    header('Content-Type: application/json');
    echo json_encode([
        'tag_name' => 'v9.9.9-test',
        'published_at' => '2026-11-08T00:00:00Z',
        'assets' => [[
            'name' => 'mxw01-deploy-kit.zip',
            'size' => filesize('$KIT'),
            'url' => '$GH_BASE/repos/testuser/mxw01/assets/123',
        ]],
    ]);
    exit;
}
if (\$uri === '/repos/testuser/mxw01/assets/123') {
    header('Content-Type: application/octet-stream');
    readfile('$KIT');
    exit;
}
if (\$uri === '/testuser/mxw01/releases/latest') {
    if (file_exists('$DIR/webdown')) { http_response_code(500); exit; }
    header('Location: $GH_BASE/testuser/mxw01/releases/tag/v9.9.9-test', true, 302);
    exit;
}
if (\$uri === '/testuser/mxw01/raw/v9.9.9-test/updates/mxw01-update-9.9.9-test.zip') {
    if (file_exists('$DIR/webdown')) { http_response_code(404); exit; }
    header('Content-Type: application/zip');
    readfile('$KIT');
    exit;
}
http_response_code(404);
header('Content-Type: application/json');
echo json_encode(['message' => 'Not Found']);
EOF

# ---------- серверы ----------
MXW01_GH_API="$GH_BASE" MXW01_GH_WEB="$GH_BASE" "$PHP" -S 127.0.0.1:8102 "$DIR/mock-gh.php" >/dev/null 2>&1 &
MOCK=$!
MXW01_GH_API="$GH_BASE" MXW01_GH_WEB="$GH_BASE" "$PHP" -S 127.0.0.1:8103 -t "$SITE" >/dev/null 2>&1 &
SRV=$!
trap 'kill $MOCK $SRV 2>/dev/null' EXIT
for i in $(seq 1 40); do curl -s -o /dev/null "$BASE/admin/" && break; sleep 0.25; done

get_csrf() { curl -s -b "$JAR" -c "$JAR" "$BASE/admin/" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -1; }
post() { local csrf; csrf="$(get_csrf)"; curl -s -L -b "$JAR" -c "$JAR" --data-urlencode "csrf=$csrf" "$@" "$BASE/admin/"; }

echo "== 0. Первый запуск и вход =="
csrf="$(get_csrf)"
curl -s -L -b "$JAR" -c "$JAR" -d "csrf=$csrf" -d "action=setup" -d "password=adminpass99" -d "password2=adminpass99" "$BASE/admin/" >/dev/null
page=$(curl -s -L -b "$JAR" -c "$JAR" -d "csrf=$csrf" -d "action=login" -d "password=adminpass99" "$BASE/admin/")
check "вход выполнен, дашборд отрисовался (вкладка по умолчанию)" "$(echo "$page" | rg -c 'Просмотры сегодня' | head -1)"
upd=$(curl -s -b "$JAR" "$BASE/admin/?tab=update")
check "вкладка «Обновление» открывается" "$(echo "$upd" | rg -c 'Обновление с GitHub' | head -1)"
check "кнопка «Проверить обновление GIT» на вкладке Обновление" "$(echo "$upd" | rg -c 'Проверить обновление GIT' | head -1)"
check "версия админки показана (v1.0.0)" "$(echo "$upd" | rg -c 'Админка</td><td><b>v1\.0\.0' | head -1)"
check "по умолчанию показан преднастроенный репозиторий" "$(echo "$upd" | rg -c 'Sayikoro/https-mxw01\.online' | head -1)"
settab=$(curl -s -b "$JAR" "$BASE/admin/?tab=settings")
check "вкладка «Настройки»: критические параметры печати" "$(echo "$settab" | rg -c 'Печать — критические параметры' | head -1)"
check "на вкладке Настроек есть salt-маска и пароль-точки" "$(echo "$settab" | rg -c '•••••••• — хранится только хеш' | head -1)"
params=$(curl -s "$BASE/admin/?api=params")
check "?api=params публичный JSON с дефолтами" "$(echo "$params" | python3 -c "import json,sys; d=json.load(sys.stdin); assert d['ok'] is True and d['printer']['catSpeed']==45 and d['printer']['usbDpi']==203; print(1)" 2>/dev/null)"

echo "== 1. git_update без настроек: преднастроенный репозиторий, мок 404 =="
noRepo=$(post -d "action=git_update")
check "честная ошибка 404 (репо не найдено)" "$(echo "$noRepo" | rg -c 'не найдено \(404\)' | head -1)"
NOW_HASH=$(sha256sum "$SITE/admin/index.php" | cut -d' ' -f1)
check "admin/index.php НЕ менялся при ошибке" "$([ "$OLD_HASH" = "$NOW_HASH" ] && echo 1)"

echo "== 2. Конфиг панели /update (repo+token) → git_update =="
cat > "$SITE/update/data/git.php" <<EOF
<?php
/* - настройки GitHub-обновлений панели /update (тестовый стенд) - */
return array('repo' => 'testuser/mxw01', 'token' => '$TOKEN');
EOF
UPD_HASH=$(sha256sum "$SITE/update/index.php" | cut -d' ' -f1)
VER_BEFORE=$(cat "$SITE/version.json")
inst=$(post -d "action=git_update")
check "флеш: админка обновлена с GitHub (testuser/mxw01)" "$(echo "$inst" | rg -c 'Админка обновлена с GitHub \(testuser/mxw01\)' | head -1)"
check "флеш: v1.0.0 → v9.9.9-test" "$(echo "$inst" | rg -c 'v1\.0\.0 → v9\.9\.9-test' | head -1)"
check "маркер TEST-OLD-ADMIN исчез" "$([ -z "$(rg -c 'TEST-OLD-ADMIN' "$SITE/admin/index.php")" ] && echo 1)"
check "новая версия 9.9.9-test в файле" "$(rg -c '9\.9\.9-test' "$SITE/admin/index.php")"
check "резервная копия создана в data/backups" "$([ -n "$(ls "$SITE/admin/data/backups/"admin-index-*.php 2>/dev/null | head -1)" ] && echo 1)"
BAK=$(ls -1 "$SITE/admin/data/backups/"admin-index-*.php 2>/dev/null | head -1)
check "в копии — СТАРАЯ версия (TEST-OLD-ADMIN)" "$(rg -c 'TEST-OLD-ADMIN' "$BAK")"

echo "== 2b. git_check: карточка релиза с каналом «в дереве тега» =="
chk=$(post -d "action=git_check")
check "карточка: архив в дереве тега (mxw01-update-9.9.9-test.zip)" "$(echo "$chk" | rg -c 'mxw01-update-9\.9\.9-test\.zip' | head -1)"
check "карточка: канал — архив в дереве тега (raw)" "$(echo "$chk" | rg -c 'архив в дереве тега — raw-ссылка, без лимитов API' | head -1)"
check "карточка: строка «Архив обновления»" "$(echo "$chk" | rg -c 'Архив обновления' | head -1)"

echo "== 3. Сайт и панель /update не тронуты =="
check "version.json прежний (1.0.0)" "$([ "$(cat "$SITE/version.json")" = "$VER_BEFORE" ] && echo 1)"
check "index.html прежний (OLD SITE)" "$(rg -c 'OLD SITE 1\.0\.0' "$SITE/index.html")"
UPD_HASH2=$(sha256sum "$SITE/update/index.php" | cut -d' ' -f1)
check "update/index.php байт-в-байт тот же" "$([ "$UPD_HASH" = "$UPD_HASH2" ] && echo 1)"
check "hit.php не тронут" "$([ -f "$SITE/admin/hit.php" ] && echo 1)"

echo "== 4. Чистота и живость данных =="
check "gh-kit-*.zip удалён после установки" "$([ -z "$(ls "$SITE/admin/data/"gh-kit-*.zip 2>/dev/null)" ] && echo 1)"
dashg=$(curl -s -b "$JAR" "$BASE/admin/")
check "сессия жива, дашборд со статистикой отрисовался" "$(echo "$dashg" | rg -c 'Статистика собирается по дням' | head -1)"

echo "== 5. Повторный git_update: обновление не требуется =="
again=$(post -d "action=git_update")
check "флеш: «Обновление не требуется» (9.9.9-test = 9.9.9-test)" "$(echo "$again" | rg -c 'Обновление не требуется' | head -1)"

echo "== 5b. site_install: установка обновления САЙТА из кита =="
KIT_UPD_HASH=$(sha256sum "$SITE/update/index.php" | cut -d' ' -f1)
inst2=$(post -d "action=site_install")
check "флеш: сайт обновлён с GitHub (testuser/mxw01)" "$(echo "$inst2" | rg -c 'Сайт обновлён с GitHub \(testuser/mxw01\)' | head -1)"
check "version.json стал 9.9.9-test" "$(rg -c '9\.9\.9-test' "$SITE/version.json")"
check "index.html заменён (NEW SITE)" "$(rg -c 'NEW SITE 9\.9\.9-test' "$SITE/index.html")"
check "статика кита появилась (_next/static/a.js)" "$([ -f "$SITE/_next/static/a.js" ] && echo 1)"
KIT_UPD_HASH2=$(sha256sum "$SITE/update/index.php" | cut -d' ' -f1)
check "update/index.php НЕ тронут (без галочки)" "$([ "$KIT_UPD_HASH" = "$KIT_UPD_HASH2" ] && echo 1)"
check "данные админки живы (config.php на месте)" "$([ -f "$SITE/admin/data/config.php" ] && echo 1)"
check "копия САЙТА создана (site-backup-*)" "$([ -n "$(ls "$SITE/admin/data/backups/"site-backup-*.zip 2>/dev/null | head -1)" ] && echo 1)"
SBAK=$(ls -1 "$SITE/admin/data/backups/"site-backup-*.zip 2>/dev/null | head -1)
SB_OK=$(python3 - "$SBAK" <<'PYEOF'
import zipfile, sys
z = zipfile.ZipFile(sys.argv[1])
print(1 if b'OLD SITE 1.0.0' in z.read('index.html') else 0)
PYEOF
)
check "в копии сайта — СТАРАЯ версия (OLD SITE)" "$SB_OK"
check "gh-kit-*.zip удалён после установки сайта" "$([ -z "$(ls "$SITE/admin/data/"gh-kit-*.zip 2>/dev/null)" ] && echo 1)"
again2=$(post -d "action=site_install")
check "повторный site_install → обновление не требуется" "$(echo "$again2" | rg -c 'Обновление сайта не требуется' | head -1)"
check "аудит содержит site_update" "$(rg -c '"ev":"site_update"' "$SITE/admin/data/audit.jsonl")"
upd2=$(curl -s -b "$JAR" "$BASE/admin/?tab=update")
check "история обновлений показывает site_update" "$(echo "$upd2" | rg -c 'обновление сайта \(GitHub\)' | head -1)"

echo "== 5c. save_printer: критические параметры печати =="
sav=$(post -d "action=save_printer" -d "catSpeed=60" -d "catEnergy=12000" -d "catFeed=40" -d "hprtDensity=12" -d "hprtProtocol=escpos" -d "hprtInvert=1" -d "usbDpi=300")
check "флеш: параметры печати сохранены" "$(echo "$sav" | rg -c 'Параметры печати сохранены' | head -1)"
check "параметры в конфиге (catSpeed=60)" "$(rg -c "'catSpeed' => 60" "$SITE/admin/data/config.php")"
params2=$(curl -s "$BASE/admin/?api=params")
check "?api=params отдаёт сохранённое" "$(echo "$params2" | python3 -c "import json,sys; d=json.load(sys.stdin); p=d['printer']; assert p['catSpeed']==60 and p['hprtProtocol']=='escpos' and p['hprtInvert'] is True and p['usbDpi']==300 and p['usbInvert'] is False; print(1)" 2>/dev/null)"
check "кламп: catSpeed=999 → 127" "$(post -d "action=save_printer" -d "catSpeed=999" -d "catEnergy=12000" -d "catFeed=40" >/dev/null; rg -c "'catSpeed' => 127" "$SITE/admin/data/config.php")"

echo "== 6. Аудит и приватность =="
audit=$(cat "$SITE/admin/data/audit.jsonl")
check "аудит содержит git_update" "$(echo "$audit" | rg -c 'git_update' | head -1)"
check "токен НЕ попал в аудит" "$([ -z "$(echo "$audit" | rg -c "$TOKEN")" ] && echo 1)"
page2=$(curl -s -b "$JAR" "$BASE/admin/?tab=update")
check "токен не светится в HTML" "$([ -z "$(echo "$page2" | rg -c "$TOKEN")" ] && echo 1)"
check "в HTML показан репозиторий testuser/mxw01" "$(echo "$page2" | rg -c 'testuser/mxw01' | head -1)"

echo "== 7. CSRF =="
evil=$(curl -s -L -b "$JAR" -c "$JAR" -d "csrf=deadbeef" -d "action=git_update" "$BASE/admin/")
check "git_update с чужим CSRF отклонён" "$(echo "$evil" | rg -c 'CSRF' | head -1)"

echo "== 8. Восстановление из резервной копии =="
cp "$BAK" "$SITE/admin/index.php"
REST_HASH=$(sha256sum "$SITE/admin/index.php" | cut -d' ' -f1)
check "копия возвращает исходную админку байт-в-байт" "$([ "$OLD_HASH" = "$REST_HASH" ] && echo 1)"

kill $MOCK $SRV 2>/dev/null
echo
echo "Итог: $passed прошло, $failed упало"
[ "$failed" = 0 ]
