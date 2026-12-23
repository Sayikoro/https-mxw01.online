#!/usr/bin/env bash
# Стенд для скриншота панели /update: сайт 1.0.0 + мок api.github.com (релиз 9.9.9-test).
set -u
cd "$(dirname "$0")/.."
PHP="work/bin/php-cli"; command -v php >/dev/null 2>&1 && PHP="$(command -v php)"
DIR="work/update-shot"
rm -rf "$DIR"; mkdir -p "$DIR/site/_next/static" "$DIR/site/update"
cp scripts/php-update/index.php "$DIR/site/update/index.php"
printf '<html><body>OLD SITE 1.0.0</body></html>' > "$DIR/site/index.html"
printf 'old css' > "$DIR/site/_next/static/a.css"
printf '{"app":"mxw01-print","version":"1.0.0"}' > "$DIR/site/version.json"
KIT="$DIR/kit.zip"
cp scripts/php-update/index.php "$DIR/panel-new.php"
python3 - "$KIT" "$DIR/panel-new.php" <<'EOF'
import json, sys, zipfile
kit, panel = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(kit, "w", zipfile.ZIP_DEFLATED) as z:
    z.writestr("version.json", json.dumps({"app": "mxw01-print", "version": "9.9.9-test"}))
    z.writestr("index.html", "<html><body>NEW SITE 9.9.9-test</body></html>")
    z.writestr("_next/static/a.js", "new js")
    z.writestr("mxw01-offline.html", "<html>offline</html>")
    z.write(panel, "update/index.php")
EOF
cat > "$DIR/mock-gh.php" <<EOF
<?php
\$uri = parse_url(\$_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
if ((\$_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer ghp_TESTTOKEN1234567890') { http_response_code(401); exit; }
if (\$uri === '/repos/testuser/mxw01/releases/latest') {
    header('Content-Type: application/json');
    echo json_encode([
        'tag_name' => 'v9.9.9-test',
        'name' => 'MX10: конвейер длинных ценников + GIT-самообновление',
        'published_at' => '2026-11-07T12:00:00Z',
        'assets' => [['name' => 'mxw01-deploy-kit.zip', 'size' => filesize('$KIT'), 'url' => 'http://127.0.0.1:8098/repos/testuser/mxw01/assets/123']],
    ]);
    exit;
}
if (\$uri === '/repos/testuser/mxw01/assets/123') { header('Content-Type: application/octet-stream'); readfile('$KIT'); exit; }
http_response_code(404);
EOF
MXW01_GH_API="http://127.0.0.1:8098" "$PHP" -S 127.0.0.1:8098 "$DIR/mock-gh.php" >/dev/null 2>&1 &
MOCK=$!
MXW01_GH_API="http://127.0.0.1:8098" "$PHP" -S 127.0.0.1:8099 -t "$DIR/site" >/dev/null 2>&1 &
SRV=$!
trap 'kill $MOCK $SRV 2>/dev/null' EXIT
for i in $(seq 1 40); do curl -s -o /dev/null http://127.0.0.1:8099/update/ && break; sleep 0.25; done
NODE_PATH=$(npm root -g) node scripts/shot-update-panel.js "$DIR/shot.png"
