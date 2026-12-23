<?php
/**
 * ============================================================================
 *  АДМИН-ПАНЕЛЬ ОБНОВЛЕНИЙ САЙТА ПЕЧАТИ MXW01 (/update).          PHP 7.4+
 * ============================================================================
 *  Живёт в папке /update сайта (кладётся туда деплой-китом). Позволяет
 *  обновлять статический сайт на обычном PHP-хостинге без FTP/SSH:
 *
 *   1. Первый визит — создаёте пароль (хранится хешем в update/data/config.php);
 *   2. Вход по паролю (сессия + CSRF-токен);
 *   3. Загружаете mxw01-deploy-kit.zip новой версии — панель показывает
 *      версию из архива (version.json) и число файлов;
 *   4. «Установить» — панель делает резервную копию текущего сайта
 *      (update/data/backups/, хранятся последние 3), затем распаковывает
 *      кит в корень сайта. Папка update/ НЕ перезаписывается — обновитель
 *      переживает любые обновления (галочка «обновить также панель»);
 *   5. Резервные копии можно восстановить или удалить прямо из панели;
 *   6. Обновление с GitHub (v1.0.57): панель спрашивает releases/latest
 *      у репозитория, качает zip-кит релиза и ставит его тем же путём
 *      (проверка → резервная копия → установка). Для приватного репозитория
 *      сохраняется токен (update/data/git.php, папка закрыта .htaccess);
 *      публичному репозиторию токен не нужен.
 *
 *  Безопасность:
 *   - пароль только хешем (password_hash/verify), брендфорс замедлен (sleep 1с);
 *   - все действия — POST + CSRF-токен;
 *   - пути из zip проверяются на выход за корень сайта (zip-атом);
 *   - update/data/ закрыта .htaccess (Apache); для nginx добавьте
 *     location ^~ /update/data/ { deny all; } — см. README-УСТАНОВКА.md.
 * ============================================================================
 */
declare(strict_types=1);
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0'); /* - ошибки не в HTML-ответе — только в лог хостинга (аудит v1.0.69) - */

session_name('mxw01upd');
/* - secure: cookie сессии не уходит по открытому HTTP (сайт живёт на HTTPS;
   за reverse-proxy HTTPS распознаётся по X-Forwarded-Proto; находка аудита v1.0.69) - */
$sec = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'lifetime' => 0, 'secure' => $sec]);
session_start();

define('ROOT', rtrim(str_replace('\\', '/', dirname(__DIR__)), '/')); /* - корень сайта: папка, в которой лежит update/ - */
define('DATA', __DIR__ . '/data');
define('BACKUPS', DATA . '/backups');
define('MAX_BACKUPS', 3);
define('CONFIG', DATA . '/config.php');
define('GITCONF', DATA . '/git.php');
/* База GitHub API; переопределяется только в тестах (MXW01_GH_API). */
define('GH_API', rtrim((string)(getenv('MXW01_GH_API') ?: 'https://api.github.com'), '/'));
/* Веб-хостинг GitHub: 302-редирект релиза и raw-ссылки дерева тега.
   Канал «как в Лакомке»: архив качается из ДЕРЕВА ТЕГА по raw-ссылке —
   такие запросы не имеют лимитов api.github.com (анонимный лимит API —
   60 запросов/час на IP, на shared-хостингах он кончается почти всегда).
   Тестам можно подменить (MXW01_GH_WEB). */
define('GH_WEB', rtrim((string)(getenv('MXW01_GH_WEB') ?: 'https://github.com'), '/'));
/* Папка архива в дереве тега и префикс имени: updates/mxw01-update-<версия>.zip */
define('UPDATES_DIR', 'updates');
define('ARCHIVE_PREFIX', 'mxw01-update-');
/* Кеш проверки релиза на диске: 60 с; при недоступности GitHub показывается
   прошлая проверка с пометкой «устаревшие данные» (не отдаём ложное «нет обновлений»).
   Файл — PHP, возвращающий массив: при прямом открытии ничего не выводит
   (тот же паттерн, что у git.php/config.php). */
define('CACHEF', DATA . '/github-release-cache.php');
define('CACHE_TTL', 60);
/* - преднастроенный репозиторий обновлений: настройки панели (update/data/git.php)
   имеют приоритет, но Git-кнопка работает и без ручной настройки - */
define('DEFAULT_REPO', 'Sayikoro/https-mxw01.online');
/* - версия самой панели (показывается внизу страницы, чтобы отличать старую панель от новой) - */
define('PANEL_VERSION', '1.0.70');
/* - блокировка подбора пароля (как в админке /admin): 5 неудачных попыток →
   15 минут тишины для этого IP; состояние — update/data/lock.php, ключ —
   солёный хеш IP (аудит v1.0.69: в панели обновлений блокировки не было) - */
define('MAX_FAILS', 5);
define('LOCK_SECONDS', 900);
define('SALTFILE', DATA . '/salt.php');

/* ------------------------------ помощники ------------------------------ */

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function human_size(int $b): string {
    if ($b >= 1048576) return sprintf('%.1f МБ', $b / 1048576);
    if ($b >= 1024) return sprintf('%.0f КБ', $b / 1024);
    return $b . ' Б';
}

function ensure_data_dirs(): void {
    if (!is_dir(DATA)) mkdir(DATA, 0755, true);
    if (!is_dir(BACKUPS)) mkdir(BACKUPS, 0755, true);
    /* - .htaccess закрывает данные панели (пароль, бэкапы) от прямых ссылок на Apache;
         на nginx — см. README-УСТАНОВКА.md - */
    $ht = DATA . '/.htaccess';
    if (!file_exists($ht)) {
        @file_put_contents($ht, "Require all denied\nDeny from all\n");
    }
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_ok(?string $t): bool {
    return is_string($t) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $t);
}

function is_authed(): bool { return !empty($_SESSION['mxw01_upd_auth']); }

function flash(string $type, string $msg): void { $_SESSION['flash'] = ['type' => $type, 'msg' => $msg]; }

function flash_take(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

function redirect(string $to = './'): void { header('Location: ' . $to); exit; }

/** Сообщение об ошибке без внутренних путей сервера (ROOT → «корень сайта/») */
function safe_err(string $msg): string {
    return str_replace(ROOT . '/', '', $msg);
}

/* ---------- блокировка подбора пароля (как в /admin, v1.0.70) ---------- */

/** Солёный хеш IP: сырой IP нигде не сохраняется (соль — update/data/salt.php) */
function ip_hash(): string {
    return substr(hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''), salt()), 0, 10);
}

function salt(): string {
    if (file_exists(SALTFILE)) {
        $c = @include SALTFILE;
        if (is_array($c) && isset($c['salt']) && is_string($c['salt']) && $c['salt'] !== '') return $c['salt'];
    }
    $s = bin2hex(random_bytes(16));
    @file_put_contents(SALTFILE, "<?php\n/* - соль блокировки подбора пароля панели /update (автосоздано) - */\nreturn " . var_export(['salt' => $s], true) . ";\n", LOCK_EX);
    if (function_exists('opcache_invalidate')) @opcache_invalidate(SALTFILE, true);
    return $s;
}

function load_lock(): array {
    $f = DATA . '/lock.php';
    if (!file_exists($f)) return [];
    $l = @include $f;
    return is_array($l) ? $l : [];
}

function save_lock(array $l): void {
    $f = DATA . '/lock.php';
    @file_put_contents($f, "<?php return " . var_export($l, true) . ";\n", LOCK_EX);
    if (function_exists('opcache_invalidate')) @opcache_invalidate($f, true);
}

/** Остаток блокировки в секундах (0 — не заблокирован); чистит протухшее ПОЛНОСТЬЮ */
function lock_wait(): int {
    $k = ip_hash();
    $l = load_lock();
    $now = time();
    foreach ($l as $kk => $v) {
        $u = (int)($v['u'] ?? 0);
        $a = (int)($v['a'] ?? $u);
        if ($u > 0 && $now >= $u + LOCK_SECONDS) unset($l[$kk]);
        elseif ($u === 0 && $a + 86400 < $now) unset($l[$kk]);
    }
    $u = (int)($l[$k]['u'] ?? 0);
    if ($u > 0 && $now < $u + LOCK_SECONDS) { save_lock($l); return $u + LOCK_SECONDS - $now; }
    save_lock($l);
    return 0;
}

function lock_fail(): void {
    $k = ip_hash();
    $l = load_lock();
    $f = (int)($l[$k]['f'] ?? 0) + 1;
    if ($f >= MAX_FAILS) { $l[$k] = ['f' => 0, 'u' => time(), 'a' => time()]; }
    else { $l[$k] = ['f' => $f, 'u' => 0, 'a' => time()]; }
    save_lock($l);
}

function lock_clear(): void {
    $k = ip_hash();
    $l = load_lock();
    unset($l[$k]);
    save_lock($l);
}

/** Версия установленного сайта из version.json в корне (пусто — не найден) */
function current_version(): string {
    $f = ROOT . '/version.json';
    if (!file_exists($f)) return '';
    $j = json_decode((string)file_get_contents($f), true);
    return is_array($j) && isset($j['version']) ? (string)$j['version'] : '';
}

/**
 * Безопасная распаковка zip в корень сайта.
 * - пропускает: папки, macOS-мусор, dot-файлы и саму папку update/ (обновитель не трогаем);
 * - проверяет, что каждый целевой путь остаётся внутри ROOT (анти zip-атом);
 * возвращает число записанных файлов; $log — пояснения пропусков.
 */
function safe_extract(string $zipPath, array &$log, bool $allowUpdater = false): int {
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) throw new RuntimeException('Не удалось открыть zip-архив');
    $rootReal = realpath(ROOT);
    if ($rootReal === false) throw new RuntimeException('Корень сайта недоступен');
    /* - ПОГОЛОЧНАЯ проверка Zip Slip (канал «как в Лакомке»): один плохой
         путь = отказ ВСЕЙ операции, ничего не распаковывается - */
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = str_replace('\\', '/', (string)$zip->getNameIndex($i));
        if ($n === '') continue;
        if ($n[0] === '/' || strpos($n, "\0") !== false
            || preg_match('#(?:^|/)\.\.(?:/|$)#', $n) || preg_match('#^[A-Za-z]:#', $n)) {
            $zip->close();
            throw new RuntimeException('Архив содержит небезопасный путь (Zip Slip): ' . $n);
        }
    }
    $count = 0;
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $name = $zip->getNameIndex($i);
        if ($name === false || $name === '') continue;
        $name = str_replace('\\', '/', $name);
        if (substr($name, -1) === '/') continue;
        if (strpos($name, '__MACOSX/') === 0 || strpos($name, '.DS_Store') !== false) continue;
        if ($name === 'update' || strpos($name, 'update/') === 0) {
            if ($allowUpdater && $name === 'update/index.php') {
                /* - разрешено галочкой «обновить также панель» - */
            } else {
                $log[] = 'пропущено (обновитель): ' . $name;
                continue;
            }
        }
        $base = basename($name);
        if ($base === '' || $base[0] === '.') continue;
        $dest = $rootReal . '/' . $name;
        $destDir = dirname($dest);
        if (!is_dir($destDir) && !mkdir($destDir, 0755, true) && !is_dir($destDir)) {
            $zip->close();
            throw new RuntimeException('Не удалось создать папку: ' . $destDir);
        }
        $dirReal = realpath($destDir);
        if ($dirReal === false || strpos($dirReal . '/', $rootReal . '/') !== 0) {
            $zip->close();
            throw new RuntimeException('Путь из архива вне корня сайта: ' . $name);
        }
        $in = $zip->getStream($name);
        if (!$in) { $zip->close(); throw new RuntimeException('Чтение из архива не удалось: ' . $name); }
        $out = @fopen($dest, 'wb');
        if (!$out) { fclose($in); $zip->close(); throw new RuntimeException('Запись не удалась: ' . $dest); }
        while (!feof($in)) fwrite($out, (string)fread($in, 65536));
        fclose($in);
        fclose($out);
        $count++;
    }
    $zip->close();
    return $count;
}

/** Резервная копия текущего сайта (без update/; с $withUpdater — и update/index.php) в update/data/backups; возвращает имя файла */
function make_backup(string $curVer, bool $withUpdater = false): string {
    if (!is_dir(BACKUPS)) mkdir(BACKUPS, 0755, true);
    $safe = $curVer !== '' ? preg_replace('/[^A-Za-z0-9.\-]/', '', $curVer) : '';
    $name = 'backup-' . ($safe !== '' ? $safe : 'unknown') . '-' . date('Ymd-His') . '.zip';
    $path = BACKUPS . '/' . $name;
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Не удалось создать резервную копию');
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(ROOT, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $f) {
        $rel = ltrim(str_replace('\\', '/', substr((string)$f->getPathname(), strlen(ROOT))), '/');
        if ($rel === 'update' || strpos($rel, 'update/') === 0) continue;
        $zip->addFile($f->getPathname(), $rel);
    }
    if ($withUpdater && file_exists(ROOT . '/update/index.php')) {
        /* - старая панель попадает в копию — откат работает и для неё - */
        $zip->addFile(ROOT . '/update/index.php', 'update/index.php');
    }
    $zip->close();
    /* - ретеншн: храним только последние MAX_BACKUPS копий - */
    $all = glob(BACKUPS . '/backup-*.zip') ?: [];
    sort($all);
    while (count($all) > MAX_BACKUPS) @unlink(array_shift($all));
    return $name;
}

/** Метаданные кита: версия (version.json в корне архива) и число файлов */
function kit_meta(string $zipPath): array {
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) throw new RuntimeException('Это не zip-архив');
    $ver = '';
    $count = 0;
    $idx = $zip->locateName('version.json', ZipArchive::FL_NODIR);
    if ($idx !== false) {
        $j = json_decode((string)$zip->getFromIndex($idx), true);
        if (is_array($j) && isset($j['version'])) $ver = (string)$j['version'];
    }
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $n = (string)$zip->getNameIndex($i);
        if (substr($n, -1) === '/' || strpos($n, '__MACOSX/') === 0) continue;
        if (basename($n) !== '' && basename($n)[0] === '.') continue;
        $count++;
    }
    $zip->close();
    return ['version' => $ver, 'files' => $count];
}

function upload_error_text(int $code): string {
    switch ($code) {
        case UPLOAD_ERR_INI_SIZE: return 'файл больше upload_max_filesize хостинга';
        case UPLOAD_ERR_FORM_SIZE: return 'файл больше лимита формы';
        case UPLOAD_ERR_PARTIAL: return 'файл загрузился частично';
        case UPLOAD_ERR_NO_FILE: return 'файл не выбран';
        default: return 'ошибка загрузки №' . $code;
    }
}

/* ------------------------ GitHub-обновления (v1.0.57) ------------------------ */

/** Настройки Git-обновлений: репозиторий owner/repo и (опционально) токен приватного репо */
function load_git_conf(): array {
    if (!file_exists(GITCONF)) return ['repo' => '', 'token' => ''];
    $c = @include GITCONF;
    if (!is_array($c)) return ['repo' => '', 'token' => ''];
    return ['repo' => (string)($c['repo'] ?? ''), 'token' => (string)($c['token'] ?? '')];
}

function save_git_conf(array $c): bool {
    $php = "<?php\n/* - настройки GitHub-обновлений панели /update (создано автоматически) - */\nreturn " . var_export($c, true) . ";\n";
    return file_put_contents(GITCONF, $php, LOCK_EX) !== false;
}

/** Активный репозиторий: сохранённый в настройках или преднастроенный */
function active_repo(array $conf): string {
    return $conf['repo'] !== '' ? $conf['repo'] : DEFAULT_REPO;
}

/**
 * HTTP GET для api.github.com: cURL, а без него — file_get_contents.
 * Возвращает [тело, код ответа]; при недоступности транспорта — RuntimeException.
 */
function gh_http(string $url, ?string $token, string $accept, int $timeout = 300): array {
    $headers = ['User-Agent: MXW01-updater/1.0', 'Accept: ' . $accept];
    if ($token !== null && $token !== '') $headers[] = 'Authorization: Bearer ' . $token;

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) throw new RuntimeException('Сеть недоступна: ' . $err);
        return [(string)$body, $code];
    }
    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => [
            'method' => 'GET', 'header' => implode("\r\n", $headers),
            'timeout' => $timeout, 'ignore_errors' => true,
        ]]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) throw new RuntimeException('Сеть недоступна (allow_url_fopen)');
        $code = 0;
        foreach (($http_response_header ?? []) as $hl) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$hl, $m)) $code = (int)$m[1];
        }
        return [$body, $code];
    }
    throw new RuntimeException('На хостинге нет cURL и выключен allow_url_fopen — внешние запросы недоступны');
}

/** GET JSON от GitHub API с понятными сообщениями об ошибках */
function gh_json(string $path, ?string $token): array {
    [$body, $code] = gh_http(GH_API . $path, $token, 'application/vnd.github+json', 60);
    if ($code === 404) throw new RuntimeException('GitHub: не найдено (404) — проверьте owner/repo; для приватного репозитория сохраните токен');
    if ($code === 401) throw new RuntimeException('GitHub: токен отклонён (401) — проверьте сохранённый токен');
    if ($code === 403 || $code === 429) throw new RuntimeException('GitHub: лимит запросов (' . $code . ') — повторите позже или сохраните токен');
    if ($code !== 200) throw new RuntimeException('GitHub вернул код ' . $code);
    $j = json_decode($body, true);
    if (!is_array($j)) throw new RuntimeException('GitHub вернул неожиданный ответ');
    return $j;
}

/** Скачивание zip-кита релиза (asset, Accept: octet-stream) в файл */
function gh_download(string $url, ?string $token, string $dest): void {
    if (function_exists('curl_init')) {
        $headers = ['User-Agent: MXW01-updater/1.0', 'Accept: application/octet-stream'];
        if ($token !== null && $token !== '') $headers[] = 'Authorization: Bearer ' . $token;
        $fh = fopen($dest, 'wb');
        if (!$fh) throw new RuntimeException('Не удалось создать файл для скачивания');
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_FILE => $fh,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => 600,
        ]);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        fclose($fh);
        if ($ok === false || $code >= 400) {
            @unlink($dest);
            throw new RuntimeException('Скачивание не удалось (код ' . $code . ')');
        }
        return;
    }
    [$body, $code] = gh_http($url, $token, 'application/octet-stream', 600);
    if ($code >= 400 || $body === '') throw new RuntimeException('Скачивание не удалось (код ' . $code . ')');
    if (file_put_contents($dest, $body) === false) throw new RuntimeException('Не удалось сохранить скачанный архив');
}

/** Выбор кита среди ассетов релиза: *deploy-kit*.zip, иначе первый .zip */
function pick_kit_asset(array $release): ?array {
    $zips = [];
    foreach (($release['assets'] ?? []) as $a) {
        if (!is_array($a) || empty($a['name']) || empty($a['url'])) continue;
        if (!preg_match('/\.zip$/i', (string)$a['name'])) continue;
        $zips[] = $a;
    }
    foreach ($zips as $a) {
        if (stripos((string)$a['name'], 'deploy-kit') !== false) return $a;
    }
    return $zips[0] ?? null;
}

/* ------------- канал обновлений «как в Лакомке» (v1.0.69) ------------- */

/** Имя архива обновления в дереве тега: mxw01-update-<версия>.zip */
function update_archive_name(string $ver): string {
    return ARCHIVE_PREFIX . preg_replace('/[^A-Za-z0-9._\-]/', '', $ver) . '.zip';
}

/** Raw-ссылка архива в дереве тега (без лимитов api.github.com) */
function gh_raw_url(string $repo, string $tag, string $ver): string {
    return GH_WEB . '/' . $repo . '/raw/' . $tag . '/' . UPDATES_DIR . '/' . update_archive_name($ver);
}

/**
 * HEAD-запрос (размер и существование архива): cURL, а без него —
 * stream-контекст с методом HEAD. Возвращает [код, размер].
 */
function gh_head(string $url, ?string $token, int $timeout = 20): array {
    $headers = ['User-Agent: MXW01-updater/1.0'];
    if ($token !== null && $token !== '') $headers[] = 'Authorization: Bearer ' . $token;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $opts = [
            CURLOPT_HTTPHEADER => $headers, CURLOPT_NOBODY => true,
            CURLOPT_FOLLOWLOCATION => true, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $timeout,
        ];
        if ($token !== null && $token !== '') $opts[CURLOPT_USERPWD] = 'x-access-token:' . $token;
        curl_setopt_array($ch, $opts);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $size = (int)curl_getinfo($ch, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);
        curl_close($ch);
        return [$code, $size > 0 ? $size : 0];
    }
    if (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => [
            'method' => 'HEAD', 'header' => implode("\r\n", $headers),
            'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 1,
        ]]);
        @file_get_contents($url, false, $ctx);
        $code = 0; $size = 0;
        foreach (($http_response_header ?? []) as $hl) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string)$hl, $m)) $code = (int)$m[1];
            if (preg_match('#^Content-Length:\s*(\d+)#i', (string)$hl, $m)) $size = (int)$m[1];
        }
        return [$code, $size];
    }
    throw new RuntimeException('На хостинге нет cURL и выключен allow_url_fopen — внешние запросы недоступны');
}

/**
 * Последний релиз БЕЗ api.github.com: 302-редирект
 * github.com/<repo>/releases/latest → тег в Location → размер — HEAD
 * raw-ссылки дерева тега. Работает при исчерпанном анонимном лимите API.
 */
function gh_latest_via_redirect(string $repo, ?string $token): array {
    $url = GH_WEB . '/' . $repo . '/releases/latest';
    $loc = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => ['User-Agent: MXW01-updater/1.0'],
            CURLOPT_NOBODY => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => 20,
        ]);
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $loc = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        curl_close($ch);
        if (!in_array($code, [301, 302, 303, 307], true)) {
            throw new RuntimeException('GitHub (web) вернул код ' . $code . ' вместо 302-редиректа');
        }
    } elseif (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => [
            'method' => 'HEAD', 'header' => "User-Agent: MXW01-updater/1.0\r\n",
            'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        @file_get_contents($url, false, $ctx);
        foreach (($http_response_header ?? []) as $hl) {
            if (preg_match('#^Location:\s*(\S+)#i', (string)$hl, $m)) $loc = (string)$m[1];
        }
        if ($loc === '') throw new RuntimeException('GitHub (web) не отдал 302-редирект на последний релиз');
    } else {
        throw new RuntimeException('На хостинге нет cURL и выключен allow_url_fopen — внешние запросы недоступны');
    }
    if (!preg_match('#/releases/tag/(v?[0-9][A-Za-z0-9._\-]*)/?$#', $loc, $m)) {
        throw new RuntimeException('Не удалось определить тег последнего релиза по редиректу');
    }
    $tag = (string)$m[1];
    $ver = ltrim($tag, "vV \t\n\r\0\x0B");
    if ($ver === '') throw new RuntimeException('Пустой тег релиза');
    [$code, $size] = gh_head(gh_raw_url($repo, $tag, $ver), $token);
    if ($code !== 200) {
        throw new RuntimeException('Архива ' . update_archive_name($ver) . ' нет в дереве тега ' . $tag . ' (код ' . $code . ')');
    }
    return ['ok' => true, 'tag' => $tag, 'version' => $ver, 'title' => '',
            'name' => update_archive_name($ver), 'size' => $size, 'date' => '',
            'url' => '', 'download' => 'raw'];
}

/** Кеш проверки релиза на диске (живёт между визитами — нужен для stale) */
function gh_cache_read(): ?array {
    if (!file_exists(CACHEF)) return null;
    $c = @include CACHEF;
    return (is_array($c) && isset($c['t'], $c['d']) && is_array($c['d'])) ? $c : null;
}

function gh_cache_write(array $info): void {
    $php = "<?php\n/* - кеш проверки релиза GitHub (создано автоматически; прямое открытие ничего не выводит) - */\n"
        . "return array('t' => " . time() . ", 'd' => json_decode('" . addslashes(json_encode($info, JSON_UNESCAPED_UNICODE)) . "', true));\n";
    @file_put_contents(CACHEF, $php, LOCK_EX);
}

/**
 * Проверка последнего релиза, канал «как в Лакомке»:
 *   1) api.github.com releases/latest — архив ищется в дереве тега (HEAD
 *      raw-ссылки); если в дереве его нет (старый релиз) — ассет релиза;
 *   2) фолбэк без API: 302-редирект github.com/<repo>/releases/latest → тег →
 *      HEAD raw-ссылки (лимитов нет);
 *   3) GitHub недоступен → прошлая проверка из кеша с пометкой stale
 *      (сайт не показывает ложное «нет обновлений»).
 * Кеш на диске CACHE_TTL секунд; свежая проверка — $fresh.
 */
function gh_check_update(string $repo, ?string $token, bool $fresh = false): array {
    $cached = gh_cache_read();
    if (!$fresh && is_array($cached) && (time() - (int)$cached['t']) < CACHE_TTL) {
        $d = $cached['d'];
        $d['stale'] = false; $d['cached'] = true;
        return $d;
    }
    $err = '';
    try {
        $rel = gh_json('/repos/' . $repo . '/releases/latest', $token);
        $tag = (string)($rel['tag_name'] ?? '');
        $ver = ltrim($tag, "vV \t\n\r\0\x0B");
        if ($ver === '') throw new RuntimeException('У релиза пустой тег');
        $asset = pick_kit_asset($rel);
        /* Основной канал — архив в дереве тега; ассет — резервный (старые релизы) */
        $rawOk = false; $hsize = 0;
        try {
            [$hcode, $hsize] = gh_head(gh_raw_url($repo, $tag, $ver), $token);
            $rawOk = ($hcode === 200);
        } catch (Throwable $ex) {
            $err = $ex->getMessage();
        }
        if (!$rawOk && $asset === null) {
            throw new RuntimeException('В релизе нет ни архива в дереве тега, ни zip-ассета');
        }
        $info = [
            'ok' => true, 'repo' => $repo, 'tag' => $tag, 'version' => $ver,
            'title' => (string)($rel['name'] ?? ''),
            'name' => $rawOk ? update_archive_name($ver) : (string)($asset['name'] ?? ''),
            'size' => $rawOk ? $hsize : (int)($asset['size'] ?? 0),
            'date' => substr((string)($rel['published_at'] ?? ''), 0, 10),
            'url' => (string)($asset['url'] ?? ''),
            'download' => $rawOk ? 'raw' : ($asset !== null ? 'asset' : ''),
            'stale' => false, 'cached' => false,
        ];
        gh_cache_write($info);
        return $info;
    } catch (Throwable $apiEx) {
        $err = $apiEx->getMessage();
    }
    /* Фолбэк без API: 302-редирект + HEAD raw-ссылки */
    try {
        $info = gh_latest_via_redirect($repo, $token);
        $info['repo'] = $repo;
        $info['stale'] = false; $info['cached'] = false;
        gh_cache_write($info);
        return $info;
    } catch (Throwable $webEx) {
        $err = ($err !== '' ? $err . '; ' : '') . $webEx->getMessage();
    }
    /* GitHub недоступен: прошлая проверка с пометкой «устаревшие данные» */
    if (is_array($cached)) {
        $d = $cached['d'];
        $d['stale'] = true; $d['cached'] = true;
        $d['last_error'] = $err;
        return $d;
    }
    throw new RuntimeException($err !== '' ? $err : 'GitHub недоступен');
}

/** GET в файл (cURL → true/false; без cURL — через gh_http в память) */
function gh_fetch_to(string $url, ?string $token, string $dest): bool {
    if (function_exists('curl_init')) {
        $fh = fopen($dest, 'wb');
        if (!$fh) throw new RuntimeException('Не удалось создать файл для скачивания');
        $ch = curl_init($url);
        $opts = [
            CURLOPT_HTTPHEADER => ['User-Agent: MXW01-updater/1.0', 'Accept: application/octet-stream'],
            CURLOPT_FILE => $fh, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 15, CURLOPT_TIMEOUT => 600,
        ];
        if ($token !== null && $token !== '') $opts[CURLOPT_USERPWD] = 'x-access-token:' . $token;
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        fclose($fh);
        if ($ok === false || $code >= 400) { @unlink($dest); return false; }
        return true;
    }
    try {
        [$body, $code] = gh_http($url, $token, 'application/octet-stream', 600);
    } catch (Throwable $ex) {
        return false;
    }
    if ($code >= 400 || $body === '') return false;
    if (file_put_contents($dest, $body) === false) throw new RuntimeException('Не удалось сохранить скачанный архив');
    return true;
}

/**
 * Скачивание архива обновления (канал «как в Лакомке»):
 *   1) raw-ссылка дерева тега github.com/<repo>/raw/<tag>/updates/<имя>;
 *   2) фолбэк — ассет релиза (старые публикации);
 *   3) фолбэк — tar.gz всего тега → PharData → updates/<имя>.
 * Приватному репозиторию нужен токен (basic-аутентификация raw-хоста).
 */
function gh_download_update(array $rel, ?string $token, string $dest): void {
    $name = (string)($rel['name'] ?? '');
    $repo = (string)($rel['repo'] ?? '');
    $tag = (string)($rel['tag'] ?? '');
    if ($name === '' || !preg_match('/^' . preg_quote(ARCHIVE_PREFIX, '/') . '[A-Za-z0-9._\-]+\.zip$/', $name)
        || !preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $repo)
        || !preg_match('/^v?[A-Za-z0-9._\-]+$/', $tag)) {
        throw new RuntimeException('Некорректные параметры архива обновления');
    }
    if (gh_fetch_to(gh_raw_url($repo, $tag, ltrim($tag, "vV \t\n\r\0\x0B")), $token, $dest)) return;
    if (!empty($rel['url']) && gh_fetch_to((string)$rel['url'], $token, $dest)) return;
    /* Фолбэк: tar.gz всего тега */
    $tgz = $dest . '.tgz';
    if (gh_fetch_to(GH_WEB . '/' . $repo . '/archive/refs/tags/' . $tag . '.tar.gz', $token, $tgz)) {
        try {
            if (!class_exists('PharData')) throw new RuntimeException('на хостинге нет PharData');
            $phar = new PharData($tgz);
            $inner = UPDATES_DIR . '/' . $name;
            if (!isset($phar[$inner])) throw new RuntimeException('в tar.gz нет ' . $inner);
            if (file_put_contents($dest, (string)$phar[$inner]) === false) {
                throw new RuntimeException('не удалось сохранить ' . $name);
            }
            @unlink($tgz);
            return;
        } catch (Throwable $ex) {
            @unlink($tgz);
            throw new RuntimeException('Не удалось извлечь архив из tar.gz тега: ' . $ex->getMessage());
        }
    }
    @unlink($tgz);
    throw new RuntimeException('Ни raw-ссылка, ни ассет, ни tar.gz тега недоступны');
}

/** Манифест канала обновлений из архива; [] — нет или битый */
function update_manifest(string $zipPath): array {
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) throw new RuntimeException('Это не zip-архив');
    try {
        $idx = $zip->locateName('update-manifest.json', ZipArchive::FL_NODIR);
        if ($idx === false) return [];
        $j = json_decode((string)$zip->getFromIndex($idx), true);
        return is_array($j) ? $j : [];
    } finally {
        $zip->close();
    }
}

/* --------------------------- обработка действий --------------------------- */

ensure_data_dirs();
$hasZip = class_exists('ZipArchive');

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !empty($_POST) && !csrf_ok($_POST['csrf'] ?? null)) {
    flash('err', 'Сессия устарела (CSRF) — обновите страницу и попробуйте снова');
    redirect('./');
}

/* - пост без полей = превышен post_max_size хостинга - */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && empty($_POST) && empty($_FILES)) {
    flash('err', 'Запрос слишком большой — увеличьте post_max_size на хостинге или загружайте меньший файл');
    redirect('./');
}

/* - JSON API авто-проверки релиза (?api=release): только для вошедших;
   JS панели дёргает его при открытии, показывает последний релиз и кнопку
   «Установить обновление» (только когда релиз новее установленного).
   v1.0.69: канал «как в Лакомке» — gh_check_update (API → 302-редирект →
   stale-кеш), кеш на диске 60 с; ?refresh=1 игнорирует кеш - */
if (isset($_GET['api']) && $_GET['api'] === 'release') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    if (!is_authed()) {
        http_response_code(403);
        echo json_encode(['error' => 'требуется вход в панель']);
        exit;
    }
    if (!(function_exists('curl_init') || (bool)ini_get('allow_url_fopen'))) {
        http_response_code(503);
        echo json_encode(['error' => 'на хостинге нет cURL и allow_url_fopen выключен']);
        exit;
    }
    try {
        $conf = load_git_conf();
        $repo = active_repo($conf);
        $info = gh_check_update($repo, $conf['token'] !== '' ? $conf['token'] : null, isset($_GET['refresh']));
        $d = [
            'ok' => (bool)($info['ok'] ?? false),
            'version' => (string)($info['version'] ?? ''),
            'name' => (string)($info['name'] ?? ''),
            'size' => (int)($info['size'] ?? 0),
            'date' => (string)($info['date'] ?? ''),
            'download' => (string)($info['download'] ?? ''),
            'stale' => !empty($info['stale']),
        ];
        $d['repo'] = $repo;
        $d['current'] = current_version();
        /* - обновление доступно, если релиз строго новее (при отсутствии
           version.json считаем обновление доступным — сравнить не с чем) - */
        $d['available'] = $d['ok'] && ($d['current'] === '' || version_compare($d['version'], $d['current'], '>'));
        echo json_encode($d);
    } catch (Throwable $ex) {
        http_response_code(502);
        echo json_encode(['error' => $ex->getMessage()]);
    }
    exit;
}

/* - Скачивание резервной копии (?api=backup&name=…): потоковое, как снапшоты
   в эталонной системе; только для вошедших, имя строго по маске - */
if (isset($_GET['api']) && $_GET['api'] === 'backup') {
    if (!is_authed()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['error' => 'требуется вход в панель']);
        exit;
    }
    $name = basename((string)($_GET['name'] ?? ''));
    if (!preg_match('/^backup-[A-Za-z0-9.\-]+\.zip$/', $name) || !file_exists(BACKUPS . '/' . $name)) {
        http_response_code(404);
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        echo json_encode(['error' => 'резервная копия не найдена']);
        exit;
    }
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . (string)filesize(BACKUPS . '/' . $name));
    header('X-Content-Type-Options: nosniff');
    readfile(BACKUPS . '/' . $name);
    exit;
}

$cfgExists = file_exists(CONFIG);

/* - первый запуск: ещё нет пароля — принимаем форму создания - */
if (!$cfgExists && $hasZip && ($_POST['action'] ?? '') === 'setup') {
    $p1 = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    if (strlen($p1) < 6) {
        flash('err', 'Пароль должен быть не короче 6 символов');
    } elseif ($p1 !== $p2) {
        flash('err', 'Пароли не совпадают');
    } else {
        $php = "<?php\n/* - хеш пароля панели /update (сгенерирован автоматически) - */\nreturn " . var_export(['hash' => password_hash($p1, PASSWORD_DEFAULT)], true) . ";\n";
        if (file_put_contents(CONFIG, $php, LOCK_EX) === false) {
            flash('err', 'Не удалось записать ' . h(basename(CONFIG)) . ' — проверьте права на папку update/');
        } else {
            @chmod(CONFIG, 0644);
            flash('ok', 'Пароль создан — войдите');
        }
    }
    redirect('./');
}

if ($cfgExists && ($_POST['action'] ?? '') === 'login') {
    /* - блокировка подбора: 5 неудачных попыток с одного IP → 15 минут (v1.0.70) - */
    $wait = lock_wait();
    if ($wait > 0) {
        flash('err', 'Слишком много неудачных попыток — подождите ' . ceil($wait / 60) . ' мин');
        redirect('./');
    }
    $cfg = @include CONFIG;
    if (!is_array($cfg) || empty($cfg['hash'])) {
        /* - битый конфиг: разрешаем пересоздать пароль - */
        @unlink(CONFIG);
        flash('err', 'Файл пароля повреждён — задайте пароль заново');
    } elseif (password_verify((string)($_POST['password'] ?? ''), (string)$cfg['hash'])) {
        session_regenerate_id(true);
        $_SESSION['mxw01_upd_auth'] = true;
        unset($_SESSION['fails']);
        lock_clear();
        redirect('./');
    } else {
        /* - замедляем перебор пароля; в тестах отключается MXW01_UPDATE_DELAY=0 - */
        if (getenv('MXW01_UPDATE_DELAY') !== '0') sleep(1);
        lock_fail();
        $_SESSION['fails'] = (int)($_SESSION['fails'] ?? 0) + 1;
        flash('err', 'Неверный пароль (неудачных попыток: ' . $_SESSION['fails'] . ')');
    }
    redirect('./');
}

if (is_authed() && ($_POST['action'] ?? '') === 'logout') {
    unset($_SESSION['mxw01_upd_auth']);
    redirect('./');
}

/* - всё, что ниже, требует входа и рабочего ZipArchive - */
if (is_authed() && $hasZip) {
    @set_time_limit(300); /* - скачивание и распаковка кита на медленном хостинге - */
    try {
        switch ($_POST['action'] ?? '') {
            case 'upload': {
                $e = $_FILES['zip'] ?? null;
                if (!is_array($e) || ($e['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                    throw new RuntimeException(upload_error_text((int)($e['error'] ?? UPLOAD_ERR_NO_FILE)));
                }
                if (filesize($e['tmp_name']) < 100) throw new RuntimeException('Файл слишком мал — это не деплой-кит');
                $meta = kit_meta($e['tmp_name']); /* - валидация: это наш zip с version.json - */
                if ($meta['version'] === '') throw new RuntimeException('В архиве нет version.json — это не деплой-кит сайта');
                $name = 'upload-' . bin2hex(random_bytes(6)) . '.zip';
                if (!move_uploaded_file($e['tmp_name'], DATA . '/' . $name)) {
                    throw new RuntimeException('Не удалось сохранить загруженный файл');
                }
                $_SESSION['upload'] = [
                    'file' => $name,
                    'version' => $meta['version'],
                    'files' => $meta['files'],
                    'size' => (int)filesize(DATA . '/' . $name),
                ];
                flash('ok', 'Архив загружен — проверьте данные и подтвердите установку');
                redirect('./');
            }
            case 'cancel': {
                if (!empty($_SESSION['upload']['file'])) @unlink(DATA . '/' . $_SESSION['upload']['file']);
                unset($_SESSION['upload']);
                flash('ok', 'Загрузка отменена');
                redirect('./');
            }
            case 'install': {
                if (empty($_SESSION['upload']['file'])) throw new RuntimeException('Сначала загрузите архив');
                $zipPath = DATA . '/' . basename((string)$_SESSION['upload']['file']);
                if (!file_exists($zipPath)) { unset($_SESSION['upload']); throw new RuntimeException('Загруженный архив не найден — загрузите снова'); }
                $curVer = current_version();
                $withUpd = !empty($_POST['with_upd']);
                $log = [];
                $backup = make_backup($curVer, $withUpd);
                $count = safe_extract($zipPath, $log, $withUpd);
                @unlink($zipPath);
                unset($_SESSION['upload'], $_SESSION['gitrel']);
                $newVer = current_version();
                flash('ok', 'Установлено: файлов ' . $count . '. Версия: ' . ($curVer !== '' ? $curVer : '—') . ' → ' . ($newVer !== '' ? $newVer : '—') . '. Резервная копия: ' . $backup);
                redirect('./');
            }
            case 'restore': {
                $name = basename((string)($_POST['name'] ?? ''));
                if (!preg_match('/^backup-[A-Za-z0-9.\-]+\.zip$/', $name) || !file_exists(BACKUPS . '/' . $name)) {
                    throw new RuntimeException('Резервная копия не найдена');
                }
                $log = [];
                $count = safe_extract(BACKUPS . '/' . $name, $log, true); /* в копии может быть и update/index.php */
                flash('ok', 'Восстановлено из ' . $name . ': файлов ' . $count . '. Текущая версия: ' . (current_version() ?: '—'));
                redirect('./');
            }
            case 'delbackup': {
                $name = basename((string)($_POST['name'] ?? ''));
                if (preg_match('/^backup-[A-Za-z0-9.\-]+\.zip$/', $name) && file_exists(BACKUPS . '/' . $name)) {
                    @unlink(BACKUPS . '/' . $name);
                    flash('ok', 'Копия удалена: ' . $name);
                }
                redirect('./');
            }
            case 'git_save': {
                $repo = trim((string)($_POST['gh_repo'] ?? ''));
                if ($repo !== '' && !preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $repo)) {
                    throw new RuntimeException('Имя репозитория ожидается в виде owner/repo');
                }
                $cur = load_git_conf();
                $token = trim((string)($_POST['gh_token'] ?? ''));
                if ($token === '' && !empty($cur['token']) && empty($_POST['gh_token_clear'])) {
                    $token = (string)$cur['token']; /* пустое поле = оставить прежний токен */
                }
                if (!empty($_POST['gh_token_clear'])) $token = '';
                save_git_conf(['repo' => $repo, 'token' => $token]);
                unset($_SESSION['gitrel']);
                flash('ok', 'Настройки GitHub сохранены' . ($repo !== '' ? ': ' . $repo : ' (репозиторий очищен)'));
                redirect('./');
            }
            case 'git_check': {
                /* - v1.0.69: канал «как в Лакомке» — gh_check_update
                   (API → 302-редирект → stale-кеш, архив в дереве тега) - */
                $conf = load_git_conf();
                $repo = active_repo($conf); /* - без настроек используется преднастроенный репозиторий - */
                if (!preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $repo)) {
                    throw new RuntimeException('Имя репозитория ожидается в виде owner/repo');
                }
                $info = gh_check_update($repo, $conf['token'] !== '' ? $conf['token'] : null, isset($_GET['fresh']));
                $_SESSION['gitrel'] = [
                    'repo' => $repo,
                    'tag' => (string)$info['tag'],
                    'version' => (string)$info['version'],
                    'title' => (string)($info['title'] ?? ''),
                    'name' => (string)$info['name'],
                    'size' => (int)($info['size'] ?? 0),
                    'date' => (string)($info['date'] ?? ''),
                    'url' => (string)($info['url'] ?? ''),
                    'download' => (string)($info['download'] ?? ''),
                    'stale' => !empty($info['stale']),
                ];
                $curVer = current_version();
                $staleNote = !empty($info['stale']) ? ' (данные прошлой проверки — GitHub недоступен)' : '';
                if ($curVer !== '' && version_compare((string)$info['version'], $curVer, '>')) {
                    flash('ok', 'Доступна новая версия ' . $info['version'] . ' (установлена ' . $curVer . ') — нажмите «Установить обновление»' . $staleNote);
                } elseif ($curVer !== '' && version_compare((string)$info['version'], $curVer, '=')) {
                    flash('ok', 'На GitHub последняя версия совпадает с установленной (' . $curVer . ')' . $staleNote);
                } else {
                    flash('ok', 'На GitHub ' . $info['version'] . ', установленная ' . ($curVer !== '' ? $curVer : '—') . ' — кит можно скачать, но это откат');
                }
                redirect('./');
            }
            case 'git_fetch': {
                $rel = $_SESSION['gitrel'] ?? null;
                if (!is_array($rel) || empty($rel['version'])) throw new RuntimeException('Сначала проверьте релиз — кнопка «Проверить обновление GIT»');
                $conf = load_git_conf();
                $dest = DATA . '/gh-' . bin2hex(random_bytes(6)) . '.zip';
                gh_download_update($rel, $conf['token'] !== '' ? $conf['token'] : null, $dest);
                try {
                    $meta = kit_meta($dest);
                    if ($meta['version'] === '') throw new RuntimeException('в архиве нет version.json');
                    /* - манифест канала должен совпадать с релизом (как в Лакомке) - */
                    $mf = update_manifest($dest);
                    if (!isset($mf['version']) || (string)$mf['version'] !== (string)$rel['version']) {
                        throw new RuntimeException('манифест архива (' . (string)($mf['version'] ?? '—') . ') не совпадает с релизом ' . (string)$rel['version']);
                    }
                } catch (Throwable $ex) {
                    @unlink($dest);
                    throw new RuntimeException('Скачанное — не кит обновления: ' . $ex->getMessage());
                }
                $_SESSION['upload'] = [
                    'file' => basename($dest),
                    'version' => $meta['version'],
                    'files' => $meta['files'],
                    'size' => (int)filesize($dest),
                ];
                $chText = (string)($rel['download'] ?? '') === 'raw' ? 'архив из дерева тега' : 'ассет релиза';
                flash('ok', 'Кит ' . $meta['version'] . ' скачан (' . $chText . ') — проверьте данные и подтвердите установку');
                redirect('./');
            }
            case 'git_install': {
                /* - ОДНА кнопка: проверка релиза → скачивание архива из дерева тега
                   (фолбэки: ассет → tar.gz тега) → манифест → резервная копия →
                   установка. Кит — наш собственный релиз, поэтому обновляется
                   и сама панель /update (старая уходит в резервную копию). - */
                $conf = load_git_conf();
                $repo = active_repo($conf);
                if (!preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $repo)) {
                    throw new RuntimeException('Имя репозитория ожидается в виде owner/repo');
                }
                $info = gh_check_update($repo, $conf['token'] !== '' ? $conf['token'] : null, true);
                if (empty($info['ok'])) throw new RuntimeException('GitHub не отдал валидный релиз');
                $rel = [
                    'repo' => $repo, 'tag' => (string)$info['tag'], 'version' => (string)$info['version'],
                    'name' => (string)$info['name'], 'url' => (string)($info['url'] ?? ''),
                    'download' => (string)($info['download'] ?? ''),
                ];
                $dest = DATA . '/gh-' . bin2hex(random_bytes(6)) . '.zip';
                gh_download_update($rel, $conf['token'] !== '' ? $conf['token'] : null, $dest);
                try {
                    $meta = kit_meta($dest);
                    if ($meta['version'] === '') throw new RuntimeException('в архиве нет version.json');
                    $mf = update_manifest($dest);
                    if (!isset($mf['version']) || (string)$mf['version'] !== $rel['version']) {
                        throw new RuntimeException('манифест архива (' . (string)($mf['version'] ?? '—') . ') не совпадает с релизом ' . $rel['version']);
                    }
                } catch (Throwable $ex) {
                    @unlink($dest);
                    throw new RuntimeException('Скачанное — не кит обновления: ' . $ex->getMessage());
                }
                $curVer = current_version();
                $log = [];
                $backup = make_backup($curVer, true);
                $count = safe_extract($dest, $log, true);
                @unlink($dest);
                unset($_SESSION['upload'], $_SESSION['gitrel']);
                $newVer = current_version();
                flash('ok', 'Обновлено с GitHub (' . $repo . '): файлов ' . $count
                    . '. Версия: ' . ($curVer !== '' ? $curVer : '—') . ' → ' . ($newVer !== '' ? $newVer : '—')
                    . '. Резервная копия: ' . $backup
                    . (count($log) > 0 ? '. Пропущено: ' . count($log) : ''));
                redirect('./');
            }
        }
    } catch (Throwable $ex) {
        flash('err', safe_err($ex->getMessage()));
        redirect('./');
    }
}

/* ------------------------------- страница ------------------------------- */
$flash = flash_take();
$curVer = current_version();
$upload = $_SESSION['upload'] ?? null;
$backups = is_dir(BACKUPS) ? array_reverse(glob(BACKUPS . '/backup-*.zip') ?: []) : [];
$limits = [ini_get('upload_max_filesize') ?: '?', ini_get('post_max_size') ?: '?'];
$gitConf = load_git_conf();
$gitRel = is_array($_SESSION['gitrel'] ?? null) ? $_SESSION['gitrel'] : null;
$ghTransportOk = function_exists('curl_init') || (bool)ini_get('allow_url_fopen');
?>
<!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>Обновление сайта MXW01</title>
<style>
  :root { --ink:#0f172a; --mut:#64748b; --line:#e2e8f0; --ok:#059669; --err:#dc2626; --amber:#b45309; }
  * { box-sizing: border-box; }
  body { font: 14px/1.5 -apple-system, "Segoe UI", Roboto, sans-serif; color: var(--ink); background: #f8fafc; margin: 0; }
  .wrap { max-width: 720px; margin: 0 auto; padding: 28px 16px 48px; }
  header { display: flex; align-items: center; justify-content: space-between; gap: 12px; flex-wrap: wrap; margin-bottom: 18px; }
  h1 { font-size: 18px; margin: 0; }
  .badge { display: inline-block; background: #eef2ff; color: #4338ca; border-radius: 999px; padding: 2px 10px; font-size: 12px; font-weight: 600; }
  .card { background: #fff; border: 1px solid var(--line); border-radius: 12px; padding: 16px; margin-bottom: 14px; }
  .card h2 { font-size: 14px; margin: 0 0 10px; }
  .muted { color: var(--mut); font-size: 12px; }
  .flash { border-radius: 10px; padding: 10px 12px; margin-bottom: 14px; font-size: 13px; }
  .flash.ok { background: #ecfdf5; color: var(--ok); border: 1px solid #a7f3d0; }
  .flash.err { background: #fef2f2; color: var(--err); border: 1px solid #fecaca; }
  input[type=password], input[type=text] { width: 100%; padding: 8px 10px; border: 1px solid var(--line); border-radius: 8px; font-size: 14px; margin-bottom: 8px; }
  button, .btn { background: #0f172a; color: #fff; border: 0; border-radius: 8px; padding: 8px 14px; font-size: 13px; font-weight: 600; cursor: pointer; text-decoration: none; display: inline-block; }
  button.ghost, .btn.ghost { background: #f1f5f9; color: var(--ink); border: 1px solid var(--line); }
  button.danger { background: #fef2f2; color: var(--err); border: 1px solid #fecaca; }
  .row { display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
  table { width: 100%; border-collapse: collapse; font-size: 13px; }
  td, th { padding: 6px 4px; border-bottom: 1px solid var(--line); text-align: left; vertical-align: middle; }
  td.act { white-space: nowrap; }
  code { background: #f1f5f9; border-radius: 4px; padding: 1px 5px; font-size: 12px; }
  .warn { background: #fffbeb; border: 1px solid #fde68a; color: var(--amber); border-radius: 8px; padding: 8px 10px; font-size: 12px; margin-top: 8px; }
  ul.log { margin: 6px 0 0; padding-left: 18px; color: var(--mut); font-size: 12px; }
</style>
</head>
<body>
<div class="wrap">
  <header>
    <h1>Обновление сайта MXW01 <?php if ($curVer !== ''): ?><span class="badge">v<?= h($curVer) ?></span><?php endif; ?></h1>
    <?php if (is_authed()): ?>
    <form method="post" action="./">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="logout">
      <button class="ghost" type="submit">Выйти</button>
    </form>
    <?php endif; ?>
  </header>

  <?php if ($flash): ?><div class="flash <?= h($flash['type']) ?>"><?= h($flash['msg']) ?></div><?php endif; ?>

  <?php if (!$hasZip): ?>
    <div class="card">
      <h2>Нет расширения zip</h2>
      <p class="muted">Для работы обновителя PHP-расширение <code>zip</code> (ZipArchive) должно быть включено.
      Обратитесь в поддержку хостинга или включите <code>extension=zip</code> в php.ini.</p>
    </div>
  <?php elseif (!$cfgExists): ?>
    <!-- - первый запуск: создаём пароль - -->
    <div class="card">
      <h2>Первый запуск — задайте пароль</h2>
      <p class="muted">Пароль защищает панель обновления. Он сохраняется хешем в <code>update/data/config.php</code>.</p>
      <form method="post" action="./">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="setup">
        <input type="password" name="password" placeholder="Пароль (минимум 6 символов)" required minlength="6" autofocus>
        <input type="password" name="password2" placeholder="Повторите пароль" required minlength="6">
        <button type="submit">Создать пароль</button>
      </form>
    </div>
  <?php elseif (!is_authed()): ?>
    <!-- - вход - -->
    <div class="card">
      <h2>Вход</h2>
      <form method="post" action="./">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="login">
        <input type="password" name="password" placeholder="Пароль панели обновлений" required autofocus>
        <button type="submit">Войти</button>
      </form>
      <p class="muted">Забыли пароль? Удалите <code>update/data/config.php</code> по FTP — панель предложит создать новый.</p>
      <p class="muted">Нет карточки «Обновление с GitHub» после входа? Значит, стоит панель из старого кита: сама она не обновится — залейте <code>update/index.php</code> из нового деплой-кита в папку <code>update/</code> по FTP/файловому менеджеру. Версия панели указана внизу страницы.</p>
    </div>
  <?php else: ?>

    <!-- - загруженный кит: подтверждение установки - -->
    <?php if ($upload): ?>
      <div class="card">
        <h2>Загруженный архив — проверьте и установите</h2>
        <table>
          <tr><th>Версия в архиве</th><td><b>v<?= h($upload['version']) ?></b></td></tr>
          <tr><th>Файлов в архиве</th><td><?= (int)$upload['files'] ?></td></tr>
          <tr><th>Размер</th><td><?= h(human_size((int)$upload['size'])) ?></td></tr>
          <tr><th>Текущая версия</th><td><?= $curVer !== '' ? 'v' . h($curVer) : 'неизвестно' ?></td></tr>
        </table>
        <?php if ($curVer !== '' && version_compare($upload['version'], $curVer, '<=')): ?>
          <div class="warn">Версия в архиве не новее установленной — установка возможна, но проверьте, тот ли это кит.</div>
        <?php endif; ?>
        <p class="muted">Перед установкой будет создана резервная копия текущего сайта (последние <?= MAX_BACKUPS ?> хранятся). Папка <code>update/</code> не перезаписывается.</p>
        <div class="row">
          <form method="post" action="./">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="install">
            <label class="muted" style="display:block;margin-bottom:8px"><input type="checkbox" name="with_upd" value="1"> обновить также панель /update (если кит содержит её новую версию)</label>
            <button type="submit">Установить</button>
          </form>
          <form method="post" action="./">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="cancel">
            <button class="ghost" type="submit">Отменить</button>
          </form>
        </div>
      </div>
    <?php endif; ?>

    <!-- - загрузка нового кита - -->
    <div class="card">
      <h2>Загрузить деплой-кит</h2>
      <form method="post" action="./" enctype="multipart/form-data">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="upload">
        <p><input type="file" name="zip" accept=".zip" required></p>
        <button type="submit">Загрузить</button>
      </form>
      <p class="muted">Загружайте <code>mxw01-deploy-kit.zip</code> новой версии. Лимиты хостинга: upload <?= h($limits[0]) ?>, POST <?= h($limits[1]) ?>.</p>
    </div>

    <!-- - обновление с GitHub - -->
    <div class="card">
      <h2>Обновление с GitHub</h2>
      <?php if (!$ghTransportOk): ?>
        <p class="muted">Хостинг не умеет внешние HTTP-запросы (нет cURL, allow_url_fopen выключен) — Git-обновления недоступны, обновляйте кит вручную.</p>
      <?php else: ?>
        <?php if (is_array($gitRel)): ?>
          <?php $gitRelVer = (string)($gitRel['version'] ?? '');
                $gitNewer = $curVer === '' || ($gitRelVer !== '' && version_compare($gitRelVer, $curVer, '>')); ?>
          <table>
            <tr><th>Последний релиз на GitHub</th><td><b>v<?= h($gitRelVer !== '' ? $gitRelVer : '?') ?></b><?= (string)($gitRel['title'] ?? '') !== '' ? ' · ' . h((string)$gitRel['title']) : '' ?></td></tr>
            <tr><th>Архив обновления</th><td><?= h((string)($gitRel['name'] ?? '')) ?> · <?= h((string)($gitRel['date'] ?? '') !== '' ? $gitRel['date'] : '—') ?> · <?= h(human_size((int)($gitRel['size'] ?? 0))) ?></td></tr>
            <tr><th>Канал</th><td><?= (string)($gitRel['download'] ?? '') === 'raw' ? 'архив в дереве тега — raw-ссылка, без лимитов API' : 'ассет релиза (резервный канал)' ?><?= !empty($gitRel['stale']) ? ' · <b>устаревшие данные</b>' : '' ?></td></tr>
            <tr><th>Установлена</th><td><?= $curVer !== '' ? 'v' . h($curVer) : 'неизвестно (нет version.json)' ?></td></tr>
            <tr><th>Репозиторий</th><td><code><?= h((string)($gitRel['repo'] ?? '')) ?></code></td></tr>
          </table>
          <div class="row" style="margin-top:10px">
            <?php if ($gitNewer): ?>
              <!-- - кнопка установки только когда релиз на GitHub новее установленной версии - -->
              <form method="post" action="./">
                <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="git_install">
                <button type="submit">Установить обновление</button>
              </form>
            <?php endif; ?>
            <form method="post" action="./">
              <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action" value="git_fetch">
              <button class="ghost" type="submit">Только скачать кит</button>
            </form>
          </div>
          <?php if (!$gitNewer): ?>
            <p class="muted">Релиз на GitHub не новее установленной версии — обновление не требуется (кит можно скачать для отката).</p>
          <?php endif; ?>
          <p class="muted">Установка в один клик: кит скачается с GitHub, перед установкой будет создана резервная копия, обновится и сама панель.</p>
        <?php else: ?>
          <p class="muted" id="gh-status">Проверяю обновления на GitHub…</p>
          <form method="post" action="./" id="gh-once" style="display:none;margin-top:8px">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="git_install">
            <button type="submit">Установить обновление</button>
          </form>
        <?php endif; ?>
        <form method="post" action="./" style="margin-top:8px">
          <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="git_check">
          <p class="muted" style="margin-bottom:6px">Репозиторий: <code><?= h(active_repo($gitConf)) ?></code><?= $gitConf['token'] !== '' ? ' · токен сохранён' : '' ?></p>
          <button class="ghost" type="submit">Проверить обновление GIT</button>
        </form>
        <details style="margin-top:10px">
          <summary class="muted" style="cursor:pointer">Настройки репозитория и токена</summary>
          <form method="post" action="./" style="margin-top:8px">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="git_save">
            <input type="text" name="gh_repo" placeholder="owner/repo (по умолчанию <?= h(DEFAULT_REPO) ?>)" value="<?= h((string)$gitConf['repo']) ?>">
            <input type="password" name="gh_token" autocomplete="off" placeholder="<?= $gitConf['token'] !== '' ? 'Токен сохранён — оставьте пустым, чтобы не менять' : 'Токен (нужен только приватному репозиторию)' ?>">
            <?php if ($gitConf['token'] !== ''): ?>
              <label class="muted" style="display:block;margin-bottom:8px"><input type="checkbox" name="gh_token_clear" value="1"> стереть сохранённый токен</label>
            <?php endif; ?>
            <button type="submit">Сохранить</button>
          </form>
          <p class="muted">Токен хранится в <code>update/data/git.php</code> (папка закрыта .htaccess) и отправляется только на api.github.com. Публичному репозиторию токен не нужен.</p>
        </details>
      <?php endif; ?>
    </div>

    <!-- - резервные копии - -->
    <div class="card">
      <h2>Резервные копии <span class="muted">(хранится <?= MAX_BACKUPS ?>)</span></h2>
      <?php if (!$backups): ?>
        <p class="muted">Пока пусто — копия создаётся автоматически перед каждой установкой.</p>
      <?php else: ?>
        <table>
          <?php foreach ($backups as $b):
              $bn = basename((string)$b); ?>
          <tr>
            <td><code><?= h($bn) ?></code></td>
            <td><?= h(human_size((int)filesize((string)$b))) ?></td>
            <td><?= h(date('d.m.Y H:i', (int)filemtime((string)$b))) ?></td>
            <td class="act">
              <a class="btn ghost" style="display:inline-block;margin-right:6px" href="?api=backup&amp;name=<?= h($bn) ?>">Скачать</a>
              <form method="post" action="./" style="display:inline">
                <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="restore">
                <input type="hidden" name="name" value="<?= h($bn) ?>">
                <button class="ghost" type="submit" onclick="return confirm('Восстановить сайт из <?= h($bn) ?>?')">Восстановить</button>
              </form>
              <form method="post" action="./" style="display:inline">
                <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
                <input type="hidden" name="action" value="delbackup">
                <input type="hidden" name="name" value="<?= h($bn) ?>">
                <button class="danger" type="submit" onclick="return confirm('Удалить <?= h($bn) ?>?')">Удалить</button>
              </form>
            </td>
          </tr>
          <?php endforeach; ?>
        </table>
      <?php endif; ?>
    </div>

    <div class="card">
      <h2>Сервисная информация</h2>
      <table>
        <tr><th>PHP</th><td><?= h(PHP_VERSION) ?>, zip <?= $hasZip ? 'есть' : 'нет' ?></td></tr>
        <tr><th>Корень сайта</th><td><code><?= h(ROOT) ?></code></td></tr>
        <tr><th>Версия сайта</th><td><?= $curVer !== '' ? 'v' . h($curVer) : 'version.json не найден (старая поставка)' ?></td></tr>
        <tr><th>GitHub-обновления</th><td><code><?= h(active_repo($gitConf)) ?></code><?= $gitConf['token'] !== '' ? ' · токен сохранён' : ' · публичный репозиторий, токен не нужен' ?> · <?= $ghTransportOk ? 'транспорт есть' : 'нет cURL/allow_url_fopen' ?></td></tr>
        <tr><th>Версия панели</th><td>v<?= h(PANEL_VERSION) ?></td></tr>
        <tr><th>Ссылки</th><td><a href="../">открыть сайт</a> · <a href="../mxw01-offline.html">офлайн-версия</a> · <a href="../admin/">аналитика</a></td></tr>
      </table>
    </div>

  <?php endif; ?>

  <?php if (is_authed() && $hasZip && $ghTransportOk && !is_array($gitRel)): ?>
  <script>
  /* Автопроверка релиза при открытии панели: ?api=release (кеш 5 мин на сервере).
     Показываем последний релиз; кнопка «Установить обновление» — только если
     релиз новее установленной версии (обычная POST-форма, работает и без JS
     через «Проверить обновление GIT»). */
  (function () {
    var st = document.getElementById('gh-status');
    if (!st) return;
    fetch('?api=release', { headers: { 'Accept': 'application/json' } })
      .then(function (r) {
        return r.json().then(function (d) { return { code: r.status, d: d }; });
      })
      .then(function (x) {
        if (x.code !== 200 || !x.d || x.d.error) {
          st.textContent = x.d && x.d.error ? 'GitHub: ' + x.d.error : 'Не удалось проверить обновления на GitHub';
          return;
        }
        var d = x.d;
        var staleN = d.stale ? ' (данные прошлой проверки — GitHub недоступен)' : '';
        if (d.available) {
          st.textContent = 'Последний релиз на GitHub: v' + d.version
            + (d.current ? ' (установлена v' + d.current + ')' : '')
            + ' — доступно обновление:' + staleN;
          st.style.color = '#059669';
          var f = document.getElementById('gh-once'); if (f) f.style.display = '';
        } else if (d.ok) {
          st.textContent = 'Последний релиз на GitHub: v' + d.version
            + ' (установлена v' + d.current + ') — обновление не требуется' + staleN;
        } else {
          st.textContent = 'В последнем релизе GitHub нет zip-кита';
        }
      })
      .catch(function () { st.textContent = 'GitHub недоступен — нажмите «Проверить обновление GIT»'; });
  })();
  </script>
  <?php endif; ?>
  <p class="muted">MXW01 updater v<?= h(PANEL_VERSION) ?> · деплой-кит поставляется с этой панелью · обновитель в <code>update/</code> переживает обновления сайта</p>
</div>
</body>
</html>
