#!/usr/bin/env bash
# Визуальный стенд админки: сайт v1.0.68 + админка, пароль adminpass99,
# скриншоты трёх вкладок (dash/update/settings) + мобильная ширина.
set -euo pipefail
cd "$(dirname "$0")/.."
PHP="work/bin/php"
command -v php >/dev/null 2>&1 && PHP="$(command -v php)"
[ -x "$PHP" ] || { echo "✗ PHP CLI не найден"; exit 1; }

BASE="http://127.0.0.1:8105"
DIR="work/admin-vis"
SITE="$DIR/site"
rm -rf "$DIR"
mkdir -p "$SITE/admin"
cp scripts/php-admin/index.php "$SITE/admin/index.php"
cp scripts/php-admin/hit.php "$SITE/admin/hit.php"
printf '<html><body>MXW01 SITE</body></html>' > "$SITE/index.html"
printf '{"app":"mxw01-print","version":"1.0.68"}' > "$SITE/version.json"

export MXW01_ADMIN_DELAY=0
"$PHP" -S 127.0.0.1:8105 -t "$SITE" >/dev/null 2>&1 &
SRV=$!
trap 'kill $SRV 2>/dev/null' EXIT
for i in $(seq 1 40); do curl -s -o /dev/null "$BASE/admin/" && break; sleep 0.25; done

JAR="$DIR/cookies.txt"
get_csrf() { curl -s -b "$JAR" -c "$JAR" "$BASE/admin/" | sed -n 's/.*name="csrf" value="\([^"]*\)".*/\1/p' | head -1; }
csrf="$(get_csrf)"
curl -s -L -b "$JAR" -c "$JAR" -d "csrf=$csrf" -d "action=setup" -d "password=adminpass99" -d "password2=adminpass99" "$BASE/admin/" > /dev/null
# пара хитов, чтобы дашборд был живым
curl -s -o /dev/null -A "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/125.0.0.0 Safari/537.36" -H 'Content-Type: text/plain' --data '{"type":"page","vid":"vis11111111111111","p":"/","ref":"https://yandex.ru/search","lang":"ru","w":1920,"h":1080}' "$BASE/admin/hit.php"
curl -s -o /dev/null -H 'Content-Type: text/plain' --data '{"type":"ping","vid":"vis11111111111111","p":"/"}' "$BASE/admin/hit.php"

NODE_PATH=$(npm root -g) node - <<'EOF'
const { chromium } = require("playwright");
(async () => {
  const browser = await chromium.launch();
  const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
  await page.goto("http://127.0.0.1:8105/admin/", { waitUntil: "networkidle" });
  // вход в админке (у браузера своя сессия, не curl-джар)
  await page.fill('input[name="password"]', "adminpass99");
  await page.click('button:has-text("Войти")');
  await page.waitForSelector("#v-live", { timeout: 10000 });
  await page.waitForTimeout(1200);
  await page.screenshot({ path: "work/v168-admin-dash.png", fullPage: false });
  await page.goto("http://127.0.0.1:8105/admin/?tab=update", { waitUntil: "networkidle" });
  await page.waitForTimeout(500);
  await page.screenshot({ path: "work/v168-admin-update.png", fullPage: true });
  await page.goto("http://127.0.0.1:8105/admin/?tab=settings", { waitUntil: "networkidle" });
  await page.waitForTimeout(500);
  await page.screenshot({ path: "work/v168-admin-settings.png", fullPage: true });
  const m = await browser.newPage({ viewport: { width: 390, height: 844 } });
  await m.goto("http://127.0.0.1:8105/admin/?tab=update", { waitUntil: "networkidle" });
  await m.waitForTimeout(500);
  await m.screenshot({ path: "work/v168-admin-mobile.png", fullPage: false });
  await browser.close();
  console.log("shots done");
})();
EOF
echo "готово: work/v168-admin-{dash,update,settings,mobile}.png"
