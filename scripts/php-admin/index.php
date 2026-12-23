<?php
/**
 * ============================================================================
 *  ПАНЕЛЬ УПРАВЛЕНИЯ САЙТА ПЕЧАТИ MXW01 (/admin).                PHP 7.4+
 * ============================================================================
 *  v1.0.68 — админка переработана в ВКЛАДКИ (запрос пользователя: «Обновление
 *  будет вкладкой в админке, переиначим дизайн админки, критические настройки
 *  с фронта — в админку»):
 *
 *    ▪ ДАШБОРД   — накопительная статистика посещений по дням (срез на
 *      момент загрузки страницы, БЕЗ реального времени);
 *    ▪ ОБНОВЛЕНИЕ — версии (сайт/админка/панель /update/PWA), проверка релиза
 *      на GitHub, УСТАНОВКА ОБНОВЛЕНИЯ САЙТА целиком (резервная копия →
 *      распаковка кита → атомарная замена admin/index.php), обновление только
 *      админки, история обновлений;
 *    ▪ НАСТРОЙКИ — критические параметры ПЕЧАТИ (переехали с фронта: скорость/
 *      энергия/прогон MX-серии, плотность/протокол/инверсия/HQ HPRT, DPI/
 *      инверсия POS-USB), безопасность (пароль, соль), часовой пояс и хранение,
 *      обслуживание, журнал действий (аудит).
 *
 *  Критические параметры печати отдаются сайту публичным JSON:
 *    GET /admin/?api=params → {"ok":true,"v":"…","printer":{…}}
 *  Сайт (v1.0.68+) забирает их при загрузке и использует как настройки
 *  протоколов печати (localStorage-настройки этих параметров больше не читаются).
 *
 *  Аналитика (без внешних сервисов и без БД):
 *   1. Первый визит — создаёте пароль (только хеш в admin/data/config.php);
 *   2. Вход по паролю (сессия + CSRF, замедление перебора, блокировка после
 *      5 неудачных попыток на 15 минут);
 *   3. Сайт отправляет хиты на admin/hit.php — они пишутся в
 *      admin/data/hits/YYYYMMDD.jsonl (сырой IP не хранится — только
 *      солёный HMAC-хеш; vid — случайный localStorage-идентификатор);
 *   4. Статистика — НЕ реального времени (запрос пользователя: «раз в день
 *      собирать, просто пускай копится»): хиты собираются по дням и копятся,
 *      дашборд показывает срез на момент загрузки — KPI, графики SVG и топы
 *      рендерит сервер (PHP), JS на дашборде не нужен;
 *   5. Обновление админки с GitHub: кнопка «Проверить обновление GIT»
 *      (вкладка «Обновление») сама проверяет последний релиз, скачивает
 *      деплой-кит, извлекает из него ТОЛЬКО admin/index.php и заменяет
 *      ЭТОТ файл (резервная копия — в admin/data/backups/).
 *   6. Обновление САЙТА с GitHub: кнопка «Установить обновление сайта» —
 *      тот же кит распаковывается в корень (update/ и admin/data/ не
 *      затрагиваются, резервная копия сайта — там же в backups/).
 *
 *  Безопасность и приватность:
 *   - пароль хранится ТОЛЬКО хешем (password_hash), нигде не показывается
 *     и не пишется в логи/аудит (в аудит идёт «••••••»);
 *   - соль показывается замаскированной (первые 2 + … + последние 2 симв.);
 *   - все действия POST + CSRF-токен; сессия отваливается после 60 мин простоя;
 *   - заголовки X-Frame-Options/CSP/nosniff; данные закрыты .htaccess
 *     (Apache), для nginx — location ^~ /admin/data/ { deny all; }.
 * ============================================================================
 */
declare(strict_types=1);
error_reporting(E_ALL & ~E_DEPRECATED);
ini_set('display_errors', '0'); /* - ошибки не в HTML/JSON ответе — только в лог хостинга (аудит v1.0.69) - */

/* ------------------- константы ------------------- */

define('ROOT', rtrim(str_replace('\\', '/', dirname(__DIR__)), '/'));
define('DATA', __DIR__ . '/data');
define('HITS', DATA . '/hits');
define('CONF', DATA . '/config.php');
define('SALTFILE', DATA . '/salt.php');
define('LOCKF', DATA . '/lock.php');
define('AUDITF', DATA . '/audit.jsonl');
define('IDLE_SECONDS', 3600);      /* простой сессии */
define('MAX_FAILS', 5);            /* неудачных входов до блокировки */
define('LOCK_SECONDS', 900);       /* блокировка подбора, сек */
define('DEFAULT_TZ', 'Asia/Sakhalin');

/* Версия ЭТОГО файла (показывается на вкладке «Обновление»; по ней сравнивается релиз) */
define('ADMIN_VERSION', '1.0.70');
/* База GitHub API; переопределяется только в тестах (MXW01_GH_API). */
define('GH_API', rtrim((string)(getenv('MXW01_GH_API') ?: 'https://api.github.com'), '/'));
/* Веб-хостинг GitHub: 302-редирект релиза и raw-ссылки дерева тега.
   Канал «как в Лакомке» (v1.0.69): архив качается из ДЕРЕВА ТЕГА
   (updates/mxw01-update-<версия>.zip) — такие запросы не имеют лимитов
   api.github.com. Тестам можно подменить (MXW01_GH_WEB). */
define('GH_WEB', rtrim((string)(getenv('MXW01_GH_WEB') ?: 'https://github.com'), '/'));
define('UPDATES_DIR', 'updates');
define('ARCHIVE_PREFIX', 'mxw01-update-');
/* Кеш проверки релиза на диске: 60 с; при недоступности GitHub — прошлая
   проверка с пометкой «устаревшие данные» (ложное «нет обновлений» исключено).
   Файл — PHP, возвращающий массив: при прямом открытии ничего не выводит. */
define('CACHEF', DATA . '/github-release-cache.php');
define('CACHE_TTL', 60);
/* Преднастроенный репозиторий обновлений (как в панели /update). */
define('DEFAULT_REPO', 'Sayikoro/https-mxw01.online');
/* Конфиг Git-обновлений: сначала собственный (admin/data/git.php),
   затем соседней панели обновлений (update/data/git.php — репозиторий
   и токен уже сохранены там, дублировать секреты не нужно). */
define('GITCONF', DATA . '/git.php');
define('UPD_GITCONF', ROOT . '/update/data/git.php');
/* Резервные копии (admin/index.php и сайт) — внутри data/ (закрыта .htaccess) */
define('BACKUPS', DATA . '/backups');
define('MAX_ADMIN_BACKUPS', 3);
define('MAX_SITE_BACKUPS', 3);

/* ------------------- критические параметры печати (v1.0.68) -------------------
 * Переехали из «Настроек» сайта в админку: это параметры ПРОТОКОЛОВ печати,
 * которые легко испортить печать («критические»). Хранятся в opts['printer']
 * admin/data/config.php, отдаются сайту через ?api=params. */

/** Дефолты = заводские значения протоколов (совпадают с дефолтами драйверов) */
function default_printer_params(): array {
    return [
        'catSpeed'     => 45,      /* MX-серия: скорость (меньше — качественнее) */
        'catEnergy'    => 24000,   /* MX-серия: энергия */
        'catFeed'      => 100,     /* MX-серия: прогон после печати */
        'hprtDensity'  => 8,       /* HPRT: плотность TSPL 0…15 */
        'hprtProtocol' => 'tspl',  /* HPRT: язык команд tspl|escpos */
        'hprtInvert'   => false,   /* HPRT: инверсия канваса */
        'hprtHq'       => false,   /* HPRT: чёткая печать (гамма) */
        'usbDpi'       => 203,     /* POS-USB: DPI головки 203|300|600 */
        'usbInvert'    => false,   /* POS-USB: инверсия канваса */
    ];
}

/** Читает параметры из конфига с валидацией/клампом каждого ключа */
function load_printer_params(array $conf): array {
    $d = default_printer_params();
    $p = is_array($conf['opts']['printer'] ?? null) ? $conf['opts']['printer'] : [];
    $int = function (string $k, int $min, int $max) use ($p, $d): int {
        $v = (int)round((float)($p[$k] ?? $d[$k]));
        return max($min, min($max, $v));
    };
    $d['catSpeed']     = $int('catSpeed', 1, 127);
    $d['catEnergy']    = $int('catEnergy', 1000, 65535);
    $d['catFeed']      = $int('catFeed', 0, 1000);
    $d['hprtDensity']  = $int('hprtDensity', 0, 15);
    $d['usbDpi']       = in_array((int)($p['usbDpi'] ?? 203), [203, 300, 600], true) ? (int)$p['usbDpi'] : 203;
    $d['hprtProtocol'] = (($p['hprtProtocol'] ?? '') === 'escpos') ? 'escpos' : 'tspl';
    foreach (['hprtInvert', 'hprtHq', 'usbInvert'] as $k) {
        $d[$k] = (bool)($p[$k] ?? $d[$k]);
    }
    return $d;
}

/** Сохраняет параметры из POST (save_printer) в conf['opts']['printer'] */
function apply_printer_post(array $conf): array {
    $p = load_printer_params($conf); /* стартуем от текущих — отсутствующие поля не сбрасываем */
    $num = function (string $k) { return (int)round((float)str_replace(',', '.', (string)($_POST[$k] ?? ''))); };
    if (isset($_POST['catSpeed']))    $p['catSpeed']     = max(1, min(127, $num('catSpeed')));
    if (isset($_POST['catEnergy']))   $p['catEnergy']    = max(1000, min(65535, $num('catEnergy')));
    if (isset($_POST['catFeed']))     $p['catFeed']      = max(0, min(1000, $num('catFeed')));
    if (isset($_POST['hprtDensity'])) $p['hprtDensity']  = max(0, min(15, $num('hprtDensity')));
    if (isset($_POST['usbDpi']))      $p['usbDpi']       = in_array($num('usbDpi'), [203, 300, 600], true) ? $num('usbDpi') : 203;
    if (isset($_POST['hprtProtocol'])) $p['hprtProtocol'] = ($_POST['hprtProtocol'] === 'escpos') ? 'escpos' : 'tspl';
    $p['hprtInvert'] = !empty($_POST['hprtInvert']);
    $p['hprtHq']     = !empty($_POST['hprtHq']);
    $p['usbInvert']  = !empty($_POST['usbInvert']);
    $conf['opts']['printer'] = $p;
    return $conf;
}

/* ------------------------------ помощники ------------------------------ */

function h(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }

function ensure_dirs(): void {
    if (!is_dir(DATA)) @mkdir(DATA, 0755, true);
    if (!is_dir(HITS)) @mkdir(HITS, 0755, true);
    if (!is_dir(BACKUPS)) @mkdir(BACKUPS, 0755, true);
    $ht = DATA . '/.htaccess';
    if (!file_exists($ht)) @file_put_contents($ht, "Require all denied\nDeny from all\n");
}

function csrf_token(): string {
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
    return $_SESSION['csrf'];
}

function csrf_ok(?string $t): bool {
    return is_string($t) && !empty($_SESSION['csrf']) && hash_equals($_SESSION['csrf'], $t);
}

function is_authed(): bool { return !empty($_SESSION['mxw01adm_auth']); }

function flash(string $type, string $msg): void { $_SESSION['flash'] = ['type' => $type, 'msg' => $msg]; }

function flash_take(): ?array {
    if (empty($_SESSION['flash'])) return null;
    $f = $_SESSION['flash'];
    unset($_SESSION['flash']);
    return $f;
}

/** Сообщение об ошибке без внутренних путей сервера (ROOT → «корень сайта/») */
function safe_err(string $msg): string {
    return str_replace(ROOT . '/', '', $msg);
}

function redirect(string $to = './'): void { header('Location: ' . $to); exit; }

/** Маскирование секрета: видно максимум 2+2 крайних символа */
function mask_secret(string $s): string {
    $n = strlen($s);
    if ($n <= 8) return '••••••••';
    return mb_substr($s, 0, 2) . '••••••••' . mb_substr($s, -2);
}

/** Человекочитаемый размер */
function human_size(int $b): string {
    if ($b >= 1048576) return sprintf('%.1f МБ', $b / 1048576);
    if ($b >= 1024) return sprintf('%.0f КБ', $b / 1024);
    return $b . ' Б';
}

/** Солёный хеш IP (сырой IP нигде не сохраняется) */
function ip_hash(): string {
    return substr(hash_hmac('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? ''), salt()), 0, 10);
}

function salt(): string {
    if (file_exists(SALTFILE)) {
        $c = @include SALTFILE;
        if (is_array($c) && isset($c['salt']) && is_string($c['salt']) && $c['salt'] !== '') return $c['salt'];
    }
    $s = bin2hex(random_bytes(16));
    @file_put_contents(SALTFILE, "<?php\n/* - соль IP-хешей (автосоздано) - */\nreturn " . var_export(['salt' => $s], true) . ";\n", LOCK_EX);
    if (function_exists('opcache_invalidate')) @opcache_invalidate(SALTFILE, true);
    return $s;
}

/** Аудит: журнал действий. Пароли/секреты сюда НЕ пишутся никогда. */
function audit(string $ev, string $note = ''): void {
    $line = json_encode(['t' => time(), 'ev' => $ev, 'note' => $note], JSON_UNESCAPED_UNICODE);
    @file_put_contents(AUDITF, $line . "\n", FILE_APPEND | LOCK_EX);
    /* - не даём журналу разрастаться: последние 1000 записей - */
    $size = @filesize(AUDITF);
    if ($size !== false && $size > 200000) {
        $lines = @file(AUDITF, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        if (count($lines) > 1000) @file_put_contents(AUDITF, implode("\n", array_slice($lines, -1000)) . "\n", LOCK_EX);
    }
}

function load_conf(): array {
    $d = ['hash' => '', 'created' => 0, 'opts' => ['retention' => 90, 'tz' => DEFAULT_TZ, 'printer' => default_printer_params()]];
    if (!file_exists(CONF)) return $d;
    $c = @include CONF;
    if (!is_array($c)) return $d;
    $d['hash'] = (string)($c['hash'] ?? '');
    $d['created'] = (int)($c['created'] ?? 0);
    $o = is_array($c['opts'] ?? null) ? $c['opts'] : [];
    $d['opts']['retention'] = max(3, min(730, (int)($o['retention'] ?? 90)));
    $tz = (string)($o['tz'] ?? DEFAULT_TZ);
    $d['opts']['tz'] = in_array($tz, timezone_identifiers_list(), true) ? $tz : DEFAULT_TZ;
    $d['opts']['printer'] = load_printer_params(['opts' => $o]);
    return $d;
}

function save_conf(array $c): bool {
    $php = "<?php\n/* - конфиг админки /admin (хеш пароля; создано автоматически) - */\nreturn " . var_export($c, true) . ";\n";
    $ok = file_put_contents(CONF, $php, LOCK_EX) !== false;
    /* - opcache кеширует include ~2 с (revalidate_freq) — без инвалидации
       следующий запрос прочитает СТАРЫЙ хеш и «старый» пароль пройдёт - */
    if ($ok && function_exists('opcache_invalidate')) @opcache_invalidate(CONF, true);
    return $ok;
}

/** Блокировка подбора пароля: состояние в lock.php, ключ — солёный хеш IP */
function load_lock(): array {
    if (!file_exists(LOCKF)) return [];
    $l = @include LOCKF;
    return is_array($l) ? $l : [];
}

function save_lock(array $l): void {
    @file_put_contents(LOCKF, "<?php return " . var_export($l, true) . ";\n", LOCK_EX);
    if (function_exists('opcache_invalidate')) @opcache_invalidate(LOCKF, true);
}

/** Возвращает остаток блокировки в секундах (0 — не заблокирован); чистит протухшее */
function lock_wait(): int {
    $k = ip_hash();
    $l = load_lock();
    $now = time();
    /* - чистим протухшее ПОЛНОСТЬЮ: и истекшие блокировки, и остывшие
         счётчики попыток (раньше записи с f>0 жили в lock.php вечно —
         файл рос бесконечно; находка аудита v1.0.69) - */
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
    if ($f >= MAX_FAILS) { $l[$k] = ['f' => 0, 'u' => time(), 'a' => time()]; audit('lock', 'IP ' . $k . ': ' . MAX_FAILS . ' неудачных входов'); }
    else { $l[$k] = ['f' => $f, 'u' => 0, 'a' => time()]; }
    save_lock($l);
}

function lock_clear(): void {
    $k = ip_hash();
    $l = load_lock();
    unset($l[$k]);
    save_lock($l);
}

/** Версия сайта из корневого version.json */
function site_version(): string {
    $f = ROOT . '/version.json';
    if (!file_exists($f)) return '';
    $j = json_decode((string)file_get_contents($f), true);
    return is_array($j) && isset($j['version']) ? (string)$j['version'] : '';
}

/** Версия панели /update: PANEL_VERSION из update/index.php (если панель стоит) */
function panel_version(): string {
    $f = ROOT . '/update/index.php';
    if (!file_exists($f)) return '';
    $src = (string)@file_get_contents($f);
    if (!preg_match("/define\\('PANEL_VERSION',\\s*'([0-9][0-9A-Za-z.\\-]*)'\\)/", $src, $m)) return '';
    return (string)$m[1];
}

/** Версия PWA-кеша из sw.js (mxw01-pwa-vNN) */
function sw_version(): string {
    $f = ROOT . '/sw.js';
    if (!file_exists($f)) return '';
    $src = (string)@file_get_contents($f);
    if (!preg_match('/mxw01-pwa-v\d+/', $src, $m)) return '';
    return $m[0];
}

/* ---------------- v1.0.66: обновление админки с GitHub ---------------- */

/**
 * Git-настройки админки: собственный admin/data/git.php имеет приоритет;
 * если его нет — читаем конфиг соседней панели обновлений
 * (update/data/git.php: те же репозиторий и токен); иначе — дефолт.
 */
function admin_git_conf(): array {
    foreach ([GITCONF, UPD_GITCONF] as $f) {
        if (!file_exists($f)) continue;
        $c = null;
        try {
            $c = @include $f; /* битый/чужой конфиг не должен валить админку */
        } catch (Throwable $e) {
            $c = null;
        }
        if (is_array($c) && ((string)($c['repo'] ?? '') !== '' || (string)($c['token'] ?? '') !== '')) {
            return ['repo' => (string)($c['repo'] ?? ''), 'token' => (string)($c['token'] ?? '')];
        }
    }
    return ['repo' => '', 'token' => ''];
}

/** Репозиторий для проверки: сохранённый или преднастроенный */
function admin_active_repo(array $conf): string {
    return $conf['repo'] !== '' ? $conf['repo'] : DEFAULT_REPO;
}

/**
 * HTTP GET (GitHub): cURL, а без него — file_get_contents.
 * Возвращает [тело, код ответа]; транспорт недоступен — RuntimeException.
 */
function gh_http(string $url, ?string $token, string $accept, int $timeout = 300): array {
    $headers = ['User-Agent: MXW01-admin/' . ADMIN_VERSION, 'Accept: ' . $accept];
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
    throw new RuntimeException('На хостинге нет cURL и выключен allow_url_fopen — обновите админку по FTP');
}

/** GET JSON от GitHub API с понятными сообщениями об ошибках */
function gh_json(string $path, ?string $token): array {
    [$body, $code] = gh_http(GH_API . $path, $token, 'application/vnd.github+json', 60);
    if ($code === 404) throw new RuntimeException('GitHub: не найдено (404) — проверьте owner/repo; для приватного репозитория сохраните токен в панели /update');
    if ($code === 401) throw new RuntimeException('GitHub: токен отклонён (401) — проверьте токен в панели /update');
    if ($code === 403 || $code === 429) throw new RuntimeException('GitHub: лимит запросов (' . $code . ') — повторите позже или сохраните токен в панели /update');
    if ($code !== 200) throw new RuntimeException('GitHub вернул код ' . $code);
    $j = json_decode($body, true);
    if (!is_array($j)) throw new RuntimeException('GitHub вернул неожиданный ответ');
    return $j;
}

/** Скачивание zip-кита релиза (asset, octet-stream) в файл */
function gh_download(string $url, ?string $token, string $dest): void {
    if (function_exists('curl_init')) {
        $headers = ['User-Agent: MXW01-admin/' . ADMIN_VERSION, 'Accept: application/octet-stream'];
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

/* ------- канал обновлений «как в Лакомке» (v1.0.69; как в панели /update) ------- */

/** Имя архива обновления в дереве тега: mxw01-update-<версия>.zip */
function update_archive_name(string $ver): string {
    return ARCHIVE_PREFIX . preg_replace('/[^A-Za-z0-9._\-]/', '', $ver) . '.zip';
}

/** Raw-ссылка архива в дереве тега (без лимитов api.github.com) */
function gh_raw_url(string $repo, string $tag, string $ver): string {
    return GH_WEB . '/' . $repo . '/raw/' . $tag . '/' . UPDATES_DIR . '/' . update_archive_name($ver);
}

/** HEAD-запрос (размер и существование архива): возвращает [код, размер] */
function gh_head(string $url, ?string $token, int $timeout = 20): array {
    $headers = ['User-Agent: MXW01-admin/' . ADMIN_VERSION];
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
    throw new RuntimeException('На хостинге нет cURL и выключен allow_url_fopen — обновите админку по FTP');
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
            CURLOPT_HTTPHEADER => ['User-Agent: MXW01-admin/' . ADMIN_VERSION],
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
            'method' => 'HEAD', 'header' => 'User-Agent: MXW01-admin/' . ADMIN_VERSION . "\r\n",
            'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
        ]]);
        @file_get_contents($url, false, $ctx);
        foreach (($http_response_header ?? []) as $hl) {
            if (preg_match('#^Location:\s*(\S+)#i', (string)$hl, $m)) $loc = (string)$m[1];
        }
        if ($loc === '') throw new RuntimeException('GitHub (web) не отдал 302-редирект на последний релиз');
    } else {
        throw new RuntimeException('На хостинге нет cURL и выключен allow_url_fopen — обновите админку по FTP');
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
 * API → 302-редирект без API → stale-кеш. Архив ищется в дереве тега;
 * ассет релиза — резервный канал (старые публикации).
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
    try {
        $info = gh_latest_via_redirect($repo, $token);
        $info['repo'] = $repo;
        $info['stale'] = false; $info['cached'] = false;
        gh_cache_write($info);
        return $info;
    } catch (Throwable $webEx) {
        $err = ($err !== '' ? $err . '; ' : '') . $webEx->getMessage();
    }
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
            CURLOPT_HTTPHEADER => ['User-Agent: MXW01-admin/' . ADMIN_VERSION, 'Accept: application/octet-stream'],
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
 *   1) raw-ссылка дерева тега; 2) фолбэк — ассет релиза;
 *   3) фолбэк — tar.gz всего тега → PharData → updates/<имя>.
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

/**
 * Валидация скачанного admin/index.php: это PHP, это НАША админка,
 * в ней есть версия. Возвращает строку версии (например '1.0.68').
 */
function validate_admin_php(string $src): string {
    if (strlen($src) < 2000 || strlen($src) > 500000) {
        throw new RuntimeException('Файл админки в ките подозрительного размера (' . strlen($src) . ' Б)');
    }
    if (strncmp(ltrim($src), '<?php', 5) !== 0) {
        throw new RuntimeException('Скачанный файл не PHP — обновление отменено');
    }
    if (strpos($src, 'MXW01') === false || strpos($src, 'hit.php') === false) {
        throw new RuntimeException('В ките чужой admin/index.php — обновление отменено');
    }
    if (!preg_match("/define\\('ADMIN_VERSION',\\s*'([0-9][0-9A-Za-z.\\-]*)'\\)/", $src, $m)) {
        throw new RuntimeException('В скачанной админке нет версии (ADMIN_VERSION) — обновление отменено');
    }
    return (string)$m[1];
}

/**
 * Извлечение из скачанного кита ТОЛЬКО записи admin/index.php.
 * Содержимое читается в память и пишется в фиксированный путь —
 * никакой распаковки на диск, путь- traversal исключён.
 */
function kit_extract_admin(string $zipPath): string {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('На хостинге нет ZipArchive — обновите админку по FTP');
    }
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) {
        throw new RuntimeException('Скачанный файл не открывается как zip — обновление отменено');
    }
    try {
        $idx = -1;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if ((string)$zip->getNameIndex($i) === 'admin/index.php') { $idx = $i; break; }
        }
        if ($idx < 0) throw new RuntimeException('В ките нет admin/index.php — это не деплой-кит сайта');
        $src = (string)$zip->getFromIndex($idx);
    } finally {
        $zip->close();
    }
    validate_admin_php($src); /* бросает при чужом/битом файле */
    return $src;
}

/** Резервная копия текущего admin/index.php; возвращает имя файла копии */
function admin_backup(): string {
    $safeVer = preg_replace('/[^A-Za-z0-9.\-]/', '_', ADMIN_VERSION);
    $name = 'admin-index-v' . $safeVer . '-' . date('Ymd-His') . '.php';
    if (!is_dir(BACKUPS)) @mkdir(BACKUPS, 0755, true);
    if (!@copy(__FILE__, BACKUPS . '/' . $name)) {
        throw new RuntimeException('Не удалось сохранить резервную копию в admin/data/backups/ — обновление отменено');
    }
    /* - храним не более MAX_ADMIN_BACKUPS копий - */
    $old = glob(BACKUPS . '/admin-index-*.php') ?: [];
    sort($old);
    while (count($old) > MAX_ADMIN_BACKUPS) {
        @unlink((string)array_shift($old));
    }
    return $name;
}

/**
 * ПОЛНЫЙ ЦИКЛ самообновления админки (кнопка «Обновить только админку»):
 *   проверка релиза → скачивание кита → извлечение admin/index.php →
 *   сравнение версий → резервная копия → атомарная замена ЭТОГО файла.
 * Обновляется ТОЛЬКО admin/index.php: сайт, панель /update, hit.php и
 * данные (пароль, хиты, аудит) не затрагиваются.
 * Возвращает текст для flash-сообщения; ошибки — RuntimeException.
 */
function admin_git_update(): string {
    $conf = admin_git_conf();
    $repo = admin_active_repo($conf);
    if (!preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $repo)) {
        throw new RuntimeException('Имя репозитория ожидается в виде owner/repo');
    }
    /* - v1.0.69: канал «как в Лакомке» — gh_check_update + gh_download_update
       (raw-ссылка дерева тега → ассет → tar.gz тега) + манифест - */
    $info = gh_check_update($repo, $conf['token'] !== '' ? $conf['token'] : null, true);
    if (empty($info['ok'])) throw new RuntimeException('GitHub не отдал валидный релиз');
    $rel = [
        'repo' => $repo, 'tag' => (string)$info['tag'], 'version' => (string)$info['version'],
        'name' => (string)$info['name'], 'url' => (string)($info['url'] ?? ''),
        'download' => (string)($info['download'] ?? ''),
    ];
    $dest = DATA . '/gh-kit-' . bin2hex(random_bytes(6)) . '.zip';
    gh_download_update($rel, $conf['token'] !== '' ? $conf['token'] : null, $dest);
    try {
        $mf = update_manifest($dest);
        if (!isset($mf['version']) || (string)$mf['version'] !== $rel['version']) {
            throw new RuntimeException('манифест архива (' . (string)($mf['version'] ?? '—') . ') не совпадает с релизом ' . $rel['version']);
        }
        $src = kit_extract_admin($dest);
        $newVer = validate_admin_php($src);
    } catch (Throwable $ex) {
        @unlink($dest);
        throw $ex;
    }
    @unlink($dest);
    if (version_compare($newVer, ADMIN_VERSION, '<=')) {
        audit('git_update', 'обновление не требуется: GitHub ' . $rel['tag'] . ', в админке ' . ADMIN_VERSION);
        return 'Обновление не требуется: админка v' . ADMIN_VERSION
            . ' не старее версии в ките (v' . $newVer . ', релиз ' . $rel['tag'] . ', ' . $repo . ')';
    }
    $backup = admin_backup();
    /* - атомарная замена: пишем рядом временный файл, затем rename - */
    $tmp = __DIR__ . '/index.php.new-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $src, LOCK_EX) === false) {
        @unlink($tmp);
        throw new RuntimeException('Не удалось записать временный файл в папку admin/ — проверьте права');
    }
    @chmod($tmp, 0644);
    if (!@rename($tmp, __FILE__)) {
        @unlink($tmp);
        throw new RuntimeException('Не удалось заменить admin/index.php — проверьте права на папку admin/');
    }
    if (function_exists('opcache_invalidate')) @opcache_invalidate(__FILE__, true);
    audit('git_update', 'v' . ADMIN_VERSION . ' → v' . $newVer . ' (' . $repo . ', релиз ' . $rel['tag'] . ', канал ' . $rel['download'] . '), копия: ' . $backup);
    return 'Админка обновлена с GitHub (' . $repo . '): v' . ADMIN_VERSION . ' → v' . $newVer
        . '. Резервная копия: data/backups/' . $backup
        . '. Сайт и панель /update не затрагивались — обновите страницу.';
}

/* ---------------- v1.0.68: обновление САЙТА с GitHub ---------------- */

/** Метаданные кита: версия (version.json в корне архива) и число файлов */
function kit_meta(string $zipPath): array {
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::RDONLY) !== true) throw new RuntimeException('Это не zip-архив');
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

/**
 * Резервная копия САЙТА (без update/ и admin/data/) в admin/data/backups/.
 * Возвращает имя файла копии; хранятся последние MAX_SITE_BACKUPS.
 */
function site_backup(string $curVer): string {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('На хостинге нет ZipArchive — копия сайта не создана, обновление отменено');
    }
    if (!is_dir(BACKUPS)) @mkdir(BACKUPS, 0755, true);
    $safe = $curVer !== '' ? preg_replace('/[^A-Za-z0-9.\-]/', '', $curVer) : '';
    $name = 'site-backup-' . ($safe !== '' ? $safe : 'unknown') . '-' . date('Ymd-His') . '.zip';
    $path = BACKUPS . '/' . $name;
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Не удалось создать резервную копию сайта');
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(ROOT, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::LEAVES_ONLY
    );
    foreach ($it as $f) {
        $rel = ltrim(str_replace('\\', '/', substr((string)$f->getPathname(), strlen(ROOT))), '/');
        if ($rel === 'update' || strpos($rel, 'update/') === 0) continue;
        if ($rel === 'admin/data' || strpos($rel, 'admin/data/') === 0) continue;
        $zip->addFile($f->getPathname(), $rel);
    }
    $zip->close();
    /* - ретеншн: храним только последние MAX_SITE_BACKUPS копий сайта - */
    $all = glob(BACKUPS . '/site-backup-*.zip') ?: [];
    sort($all);
    while (count($all) > MAX_SITE_BACKUPS) @unlink((string)array_shift($all));
    return $name;
}

/**
 * Безопасная распаковка кита в корень сайта (для «Установить обновление сайта»).
 * Пропускает: папки, macOS-мусор, dot-файлы, admin/data/** (данные админки),
 * update/** (панель обновлений живёт своей жизнью; update/index.php — только
 * с галочкой «обновить также панель»). admin/index.php НЕ пишется напрямую —
 * извлекается во временный файл рядом, путь возвращается в $selfTmp:
 * вызывающий код заменяет его АТОМАРНО (tmp+rename) после всех файлов.
 * Каждый целевой путь проверяется на выход за ROOT (анти zip-атом).
 */
function admin_safe_extract(string $zipPath, array &$log, bool $withUpdater, ?string &$selfTmp): int {
    $selfTmp = null;
    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) throw new RuntimeException('Не удалось открыть zip-архив');
    $rootReal = realpath(ROOT);
    if ($rootReal === false) { $zip->close(); throw new RuntimeException('Корень сайта недоступен'); }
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
        $base = basename($name);
        if ($base === '' || $base[0] === '.') continue;
        /* - данные админки (пароль, хиты, аудит, бэкапы) не перезаписываются НИКОГДА - */
        if ($name === 'admin/data' || strpos($name, 'admin/data/') === 0) {
            $log[] = 'пропущено (данные админки): ' . $name;
            continue;
        }
        /* - панель обновлений: не трогаем (переживает любые обновления) - */
        if ($name === 'update' || strpos($name, 'update/') === 0) {
            if ($withUpdater && $name === 'update/index.php') {
                /* - разрешено галочкой «обновить также панель» - */
            } else {
                $log[] = 'пропущено (обновитель): ' . $name;
                continue;
            }
        }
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
        /* - admin/index.php — это МЫ: атомарная замена после всех файлов - */
        if ($name === 'admin/index.php') {
            $selfTmp = __DIR__ . '/index.php.new-' . bin2hex(random_bytes(4));
            $in = $zip->getStream($name);
            $out = @fopen($selfTmp, 'wb');
            if (!$in || !$out) {
                if ($out) fclose($out);
                $zip->close();
                throw new RuntimeException('Чтение из архива не удалось: ' . $name);
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);
            @chmod($selfTmp, 0644);
            $count++;
            continue;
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

/**
 * ПОЛНЫЙ ЦИКЛ «Установить обновление сайта» (v1.0.68, вкладка «Обновление»):
 *   проверка релиза → скачивание кита → валидация → резервная копия сайта →
 *   распаковка (update/ и admin/data/ не затрагиваются) → атомарная замена
 *   admin/index.php. Панель /update обновляется только галочкой.
 * Возвращает текст для flash-сообщения; ошибки — RuntimeException.
 */
function admin_site_update(bool $withUpdater): string {
    if (!class_exists('ZipArchive')) {
        throw new RuntimeException('На хостинге нет ZipArchive — обновите сайт по FTP или через панель /update');
    }
    $conf = admin_git_conf();
    $repo = admin_active_repo($conf);
    if (!preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $repo)) {
        throw new RuntimeException('Имя репозитория ожидается в виде owner/repo');
    }
    /* - v1.0.69: проверка через gh_check_update (API → 302-редирект → stale) - */
    $info = gh_check_update($repo, $conf['token'] !== '' ? $conf['token'] : null, true);
    if (empty($info['ok'])) throw new RuntimeException('GitHub не отдал валидный релиз');
    $rel = [
        'repo' => $repo, 'tag' => (string)$info['tag'], 'version' => (string)$info['version'],
        'name' => (string)$info['name'], 'url' => (string)($info['url'] ?? ''),
        'download' => (string)($info['download'] ?? ''),
    ];
    $cur = site_version();
    if ($cur !== '' && version_compare($rel['version'], $cur, '<=')) {
        audit('site_update', 'обновление не требуется: GitHub ' . $rel['tag'] . ', на сайте ' . $cur);
        return 'Обновление сайта не требуется: установлена v' . $cur . ', на GitHub v' . $rel['version'] . ' (' . $repo . ')';
    }
    $dest = DATA . '/gh-kit-' . bin2hex(random_bytes(6)) . '.zip';
    gh_download_update($rel, $conf['token'] !== '' ? $conf['token'] : null, $dest);
    try {
        $meta = kit_meta($dest);
        if ($meta['version'] === '') throw new RuntimeException('в архиве нет version.json');
        /* - манифест канала обязан совпадать с релизом (как в Лакомке) - */
        $mf = update_manifest($dest);
        if (!isset($mf['version']) || (string)$mf['version'] !== $rel['version']) {
            throw new RuntimeException('манифест архива (' . (string)($mf['version'] ?? '—') . ') не совпадает с релизом ' . $rel['version']);
        }
        /* - валидируем admin/index.php ДО любых изменений на диске - */
        $selfSrc = kit_extract_admin($dest);
        validate_admin_php($selfSrc);
    } catch (Throwable $ex) {
        @unlink($dest);
        throw new RuntimeException('Скачанное — не кит обновления: ' . $ex->getMessage());
    }
    $backup = site_backup($cur);
    $log = [];
    $selfTmp = null;
    $count = admin_safe_extract($dest, $log, $withUpdater, $selfTmp);
    @unlink($dest);
    /* - атомарная замена admin/index.php (временник уже записан) - */
    if ($selfTmp !== null) {
        if (!@rename($selfTmp, __FILE__)) {
            @unlink($selfTmp);
            throw new RuntimeException('Сайт обновлён (' . $count . ' файлов), но заменить admin/index.php не удалось — сделайте это по FTP');
        }
        if (function_exists('opcache_invalidate')) @opcache_invalidate(__FILE__, true);
    }
    if ($withUpdater && file_exists(ROOT . '/update/index.php') && function_exists('opcache_invalidate')) {
        @opcache_invalidate(ROOT . '/update/index.php', true);
    }
    $newVer = site_version();
    audit('site_update', 'v' . ($cur !== '' ? $cur : '—') . ' → v' . ($newVer !== '' ? $newVer : '—')
        . ' (' . $repo . ', релиз ' . $rel['tag'] . ', канал ' . $rel['download'] . '), файлов: ' . $count . ', копия: ' . $backup
        . ($withUpdater ? ', панель /update обновлена' : ''));
    return 'Сайт обновлён с GitHub (' . $repo . '): файлов ' . $count
        . '. Версия: ' . ($cur !== '' ? $cur : '—') . ' → ' . ($newVer !== '' ? $newVer : '—')
        . '. Резервная копия: data/backups/' . $backup
        . ($withUpdater ? '. Панель /update тоже обновлена.' : '. Панель /update не тронута.')
        . (count($log) > 0 ? ' Пропущено: ' . count($log) . '.' : '');
}

/* ----------------------------- агрегация хитов ----------------------------- */

/**
 * Собирает накопительную статистику из admin/data/hits/*.jsonl.
 * Дни/часы — в выбранном часовом поясе; окна: 30 дней (график), 7 дней (топы).
 * Это срез НА МОМЕНТ ВЫЗОВА (загрузка страницы дашборда) — живого опроса нет.
 */
function build_stats(): array {
    $conf = load_conf();
    $opts = $conf['opts'];
    $tz = new DateTimeZone($opts['tz']);
    $now = time();

    $files = glob(HITS . '/*.jsonl') ?: [];
    sort($files);
    if (count($files) > 62) $files = array_slice($files, -62); /* окно памяти: 62 дня */

    $loc = function (int $ts) use ($tz): DateTime {
        $d = new DateTime('@' . $ts);
        $d->setTimezone($tz);
        return $d;
    };

    $today = $loc($now)->format('Y-m-d');
    $yest = $loc($now - 86400)->format('Y-m-d');
    $day7 = $loc($now - 6 * 86400)->format('Y-m-d');

    $viewsByDay = [];      /* Y-m-d → просмотры (type=page) */
    $uniqByDay = [];       /* Y-m-d → [vid => 1] */
    $firstSeen = [];       /* vid → первый день Y-m-d */
    $hourly = array_fill(0, 24, 0);
    $tops = ['pages' => [], 'refs' => [], 'browsers' => [], 'os' => [], 'devices' => [], 'langs' => [], 'screens' => []];
    $viewsTotal = 0;
    $uniq7 = [];

    foreach ($files as $f) {
        $lines = @file((string)$f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $ln) {
            $r = json_decode((string)$ln, true);
            if (!is_array($r) || !isset($r['t'])) continue;
            $ts = (int)$r['t'];
            if ($ts > $now + 120) continue; /* часы хостинга убежали — игнор */
            $dt = $loc($ts);
            $day = $dt->format('Y-m-d');
            $vid = (string)($r['v'] ?? '');
            if (!isset($firstSeen[$vid])) $firstSeen[$vid] = $day;

            /* - пинги (остались только у старых кешированных клиентов) не считаются - */
            if (($r['ty'] ?? '') === 'ping') continue;

            if (!isset($viewsByDay[$day])) { $viewsByDay[$day] = 0; $uniqByDay[$day] = []; }
            $viewsByDay[$day]++;
            $viewsTotal++;
            $uniqByDay[$day][$vid] = 1;

            if ($day === $today) $hourly[(int)$dt->format('G')]++;

            /* - топы и уникальные 7 дней - */
            if ($day >= $day7) {
                $uniq7[$vid] = 1;
                $p = (string)($r['p'] ?? '/');
                if ($p !== '') $tops['pages'][$p] = ($tops['pages'][$p] ?? 0) + 1;
                $rf = (string)($r['r'] ?? '');
                $rh = $rf === '' ? '— прямые заходы' : preg_replace('#^(https?://)?([^/]+).*$#su', '$2', $rf);
                $tops['refs'][$rh] = ($tops['refs'][$rh] ?? 0) + 1;
                foreach (['b' => 'browsers', 'o' => 'os', 'd' => 'devices', 'l' => 'langs'] as $k => $bucket) {
                    $v = trim((string)($r[$k] ?? ''));
                    if ($v !== '') $tops[$bucket][$v] = ($tops[$bucket][$v] ?? 0) + 1;
                }
                $w = (int)($r['w'] ?? 0); $hh = (int)($r['h'] ?? 0);
                if ($w > 0 && $hh > 0) { $scr = $w . '×' . $hh; $tops['screens'][$scr] = ($tops['screens'][$scr] ?? 0) + 1; }
            }

        }
    }

    /* - график 30 дней: от (today-29) до today, пропуски — нули - */
    $dlabels = []; $dviews = []; $duniq = [];
    for ($i = 29; $i >= 0; $i--) {
        $d = $loc($now - $i * 86400)->format('Y-m-d');
        $dlabels[] = $loc($now - $i * 86400)->format('d.m');
        $dviews[] = $viewsByDay[$d] ?? 0;
        $duniq[] = isset($uniqByDay[$d]) ? count($uniqByDay[$d]) : 0;
    }

    $topN = function (array $a, int $n = 8): array {
        arsort($a);
        $out = [];
        foreach (array_slice($a, 0, $n, true) as $k => $v) $out[] = [(string)$k, (int)$v];
        return $out;
    };

    /* «новые сегодня»: первые события сегодня И был хотя бы один просмотр страницы */
    $newToday = 0;
    $todayViews = $uniqByDay[$today] ?? [];
    foreach ($firstSeen as $vid => $day) {
        if ($day === $today && isset($todayViews[$vid])) $newToday++;
    }

    return [
        'now' => $now,
        'tz' => $opts['tz'],
        'ver' => site_version(),
        'kpi' => [
            'vt' => $viewsByDay[$today] ?? 0,
            'vy' => $viewsByDay[$yest] ?? 0,
            'ut' => isset($uniqByDay[$today]) ? count($uniqByDay[$today]) : 0,
            'nt' => $newToday,
            'v7' => array_sum(array_filter($viewsByDay, fn($v, $k) => $k >= $day7, ARRAY_FILTER_USE_BOTH)),
            'u7' => count($uniq7),
            'tot' => $viewsTotal,
        ],
        'hourly' => $hourly,
        'daily' => ['l' => $dlabels, 'v' => $dviews, 'u' => $duniq],
        'tops' => array_map($topN, $tops),
        'window_days' => count($files),
    ];
}

/* --------------------- серверная отрисовка дашборда ---------------------- */

/** Число в русском формате (12 345) — рисуется на сервере, без JS */
function fmt_n(int $n): string { return number_format($n, 0, ',', ' '); }

/** Внутренности столбчатой диаграммы: rect-ы + подписи (статичный SVG) */
function svg_bars_inner(array $vals, int $H, int $base, array $labels, array $tips): string {
    $n = max(1, count($vals));
    $bw = 600 / $n;
    $max = max(1, (int)max($vals));
    $out = '';
    foreach (array_values($vals) as $i => $v) {
        $bh = (int)round(($H - $base) * $v / $max);
        $out .= '<rect class="b" rx="2" x="' . round($i * $bw + 1, 1) . '" width="' . round(max(1, $bw - 2), 1) . '" y="' . ($H - $base - $bh) . '" height="' . ($v > 0 ? max(2, $bh) : 0) . '"><title>' . h($tips[$i] ?? (string)$v) . '</title></rect>';
    }
    foreach ($labels as $i => $l) {
        if ((string)$l === '') continue;
        $out .= '<text text-anchor="middle" x="' . round($i * $bw + $bw / 2, 1) . '" y="' . ($H - 2) . '">' . h((string)$l) . '</text>';
    }
    return $out;
}

/** «Сегодня по часам» */
function svg_hours(array $hourly): string {
    $labels = []; $tips = [];
    foreach ($hourly as $i => $v) { $labels[$i] = $i % 3 === 0 ? (string)$i : ''; $tips[$i] = $i . ':00 — ' . fmt_n((int)$v); }
    return '<svg viewBox="0 0 600 166" role="img" aria-label="Просмотры по часам">' . svg_bars_inner($hourly, 166, 16, $labels, $tips) . '</svg>';
}

/** 30 дней: столбцы просмотров + линия уникальных посетителей */
function svg_daily(array $d): string {
    $v = $d['v']; $u = $d['u'];
    $labels = []; $tips = [];
    foreach ($d['l'] as $i => $s) {
        $labels[$i] = $i % 5 === 0 ? $s : '';
        $tips[$i] = $s . ': ' . fmt_n((int)$v[$i]) . ' просмотров, ' . fmt_n((int)$u[$i]) . ' посетителей';
    }
    $H = 190; $base = 16; $bw = 600 / max(1, count($v));
    $maxU = max(1, (int)max($u));
    $pts = [];
    foreach ($u as $i => $val) $pts[] = round($i * $bw + $bw / 2, 1) . ',' . round($H - $base - ($H - $base - 6) * $val / $maxU, 1);
    return '<svg viewBox="0 0 600 ' . $H . '" role="img" aria-label="Просмотры и посетители за 30 дней">'
        . svg_bars_inner($v, $H, $base, $labels, $tips)
        . '<polyline points="' . implode(' ', $pts) . '"/></svg>';
}

/** Топ-строки: подпись | бар | число */
function tops_html(array $rows): string {
    if (!$rows) return '<div class="muted">Пока нет данных — появятся с первыми визитами.</div>';
    $max = max(1, (int)$rows[0][1]);
    $out = '';
    foreach ($rows as $row) {
        $out .= '<div class="trow"><span class="tl">' . h((string)$row[0]) . '</span><span class="tbar"><i style="width:' . round((int)$row[1] / $max * 100, 1) . '%"></i></span><span class="tn">' . fmt_n((int)$row[1]) . '</span></div>';
    }
    return $out;
}

/* --------------------------- обработка действий --------------------------- */

/* - v1.0.68: публичный JSON критических параметров печати — ДО сессий и
   защитных заголовков: сайт дёргает его на каждой загрузке страницы,
   заводить PHP-сессию каждому посетителю не нужно. Параметры не секретны
   (это настройки протоколов печати), читать их можно без входа. - */
if (($_GET['api'] ?? '') === 'params') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode([
        'ok' => true,
        'v' => ADMIN_VERSION,
        'printer' => load_printer_params(load_conf()),
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* - защитные заголовки (до любого вывода) - */
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Robots-Tag: noindex, nofollow');
header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; script-src 'unsafe-inline'; connect-src 'self'; img-src 'self' data:; base-uri 'none'; form-action 'self'");

session_name('mxw01adm');
/* - secure: cookie сессии не уходит по открытому HTTP (сайт живёт на HTTPS;
   за reverse-proxy HTTPS распознаётся по X-Forwarded-Proto; находка аудита v1.0.69) - */
$sec = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
ini_set('session.use_strict_mode', '1');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'lifetime' => 0, 'path' => '/', 'secure' => $sec]);
session_start();

ensure_dirs();
$conf = load_conf();
$cfgExists = $conf['hash'] !== '';
$nowTz = new DateTimeZone($conf['opts']['tz']);

/* - простой сессии: 60 минут - */
if (is_authed()) {
    if (time() - (int)($_SESSION['t'] ?? 0) > IDLE_SECONDS) {
        audit('logout_idle');
        unset($_SESSION['mxw01adm_auth']);
        flash('err', 'Сессия завершена после часа простоя — войдите снова');
        redirect('./');
    }
    $_SESSION['t'] = time();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !csrf_ok($_POST['csrf'] ?? null)) {
    flash('err', 'Сессия устарела (CSRF) — обновите страницу и попробуйте снова');
    redirect('./');
}

/* - первый запуск: создание пароля - */
if (!$cfgExists && ($_POST['action'] ?? '') === 'setup') {
    $p1 = (string)($_POST['password'] ?? '');
    $p2 = (string)($_POST['password2'] ?? '');
    if (strlen($p1) < 8) {
        flash('err', 'Пароль должен быть не короче 8 символов');
    } elseif ($p1 !== $p2) {
        flash('err', 'Пароли не совпадают');
    } else {
        $ok = save_conf([
            'hash' => password_hash($p1, PASSWORD_DEFAULT),
            'created' => time(),
            'opts' => $conf['opts'],
        ]);
        if ($ok) {
            @chmod(CONF, 0644);
            session_regenerate_id(true);
            $_SESSION['mxw01adm_auth'] = true;
            $_SESSION['t'] = time();
            audit('setup');
            flash('ok', 'Пароль создан — добро пожаловать');
            redirect('./');
        }
        flash('err', 'Не удалось записать config.php — проверьте права на папку admin/');
    }
    redirect('./');
}

/* - вход - */
if ($cfgExists && ($_POST['action'] ?? '') === 'login') {
    $wait = lock_wait();
    if ($wait > 0) {
        flash('err', 'Слишком много неудачных попыток — подождите ' . ceil($wait / 60) . ' мин');
        audit('login_locked', 'IP ' . ip_hash());
    } elseif (password_verify((string)($_POST['password'] ?? ''), $conf['hash'])) {
        session_regenerate_id(true);
        $_SESSION['mxw01adm_auth'] = true;
        $_SESSION['t'] = time();
        lock_clear();
        audit('login_ok', 'IP ' . ip_hash());
        redirect('./');
    } else {
        /* - замедляем перебор пароля; в тестах отключается MXW01_ADMIN_DELAY=0 - */
        if (getenv('MXW01_ADMIN_DELAY') !== '0') sleep(1);
        lock_fail();
        audit('login_fail', 'IP ' . ip_hash());
        $l = load_lock();
        $left = MAX_FAILS - (int)($l[ip_hash()]['f'] ?? 0);
        flash('err', 'Неверный пароль' . ($left > 0 && $left < MAX_FAILS ? ' (осталось попыток: ' . $left . ')' : ''));
    }
    redirect('./');
}

if (is_authed() && ($_POST['action'] ?? '') === 'logout') {
    audit('logout');
    unset($_SESSION['mxw01adm_auth']);
    session_regenerate_id(true);
    redirect('./');
}

/* - действия после входа - */
if (is_authed()) {
    switch ($_POST['action'] ?? '') {
        case 'pass_change': {
            $cur = (string)($_POST['cur'] ?? '');
            $p1 = (string)($_POST['password'] ?? '');
            $p2 = (string)($_POST['password2'] ?? '');
            if (!password_verify($cur, $conf['hash'])) {
                flash('err', 'Текущий пароль неверен');
                audit('pass_change_fail');
            } elseif (strlen($p1) < 8) {
                flash('err', 'Новый пароль должен быть не короче 8 символов');
            } elseif ($p1 !== $p2) {
                flash('err', 'Новые пароли не совпадают');
            } else {
                $conf['hash'] = password_hash($p1, PASSWORD_DEFAULT);
                if (save_conf($conf)) {
                    audit('pass_change', '•••••• (хеш обновлён, сам пароль нигде не сохраняется)');
                    flash('ok', 'Пароль изменён');
                } else {
                    flash('err', 'Не удалось записать config.php');
                }
            }
            redirect('./?tab=settings');
        }
        case 'save_opts': {
            $ret = max(3, min(730, (int)($_POST['retention'] ?? 90)));
            $tz = (string)($_POST['tz'] ?? DEFAULT_TZ);
            if (!in_array($tz, timezone_identifiers_list(), true)) {
                flash('err', 'Неизвестный часовой пояс: ' . h($tz));
            } else {
                $conf['opts']['retention'] = $ret;
                $conf['opts']['tz'] = $tz;
                save_conf($conf);
                audit('save_opts', 'retention=' . $ret . ', tz=' . $tz);
                flash('ok', 'Настройки сохранены');
            }
            redirect('./?tab=settings');
        }
        case 'save_printer': {
            /* - v1.0.68: критические параметры печати (переехали с фронта) - */
            $conf = apply_printer_post($conf);
            if (save_conf($conf)) {
                $p = $conf['opts']['printer'];
                audit('save_printer', 'cat ' . $p['catSpeed'] . '/' . $p['catEnergy'] . '/' . $p['catFeed']
                    . ', hprt ' . $p['hprtDensity'] . '/' . $p['hprtProtocol'] . ($p['hprtInvert'] ? '/inv' : '')
                    . ($p['hprtHq'] ? '/hq' : '') . ', usb ' . $p['usbDpi'] . 'dpi' . ($p['usbInvert'] ? '/inv' : ''));
                flash('ok', 'Параметры печати сохранены — сайт подхватит их при следующей загрузке (кеш до 10 минут)');
            } else {
                flash('err', 'Не удалось записать config.php');
            }
            redirect('./?tab=settings');
        }
        case 'regen_salt': {
            @file_put_contents(SALTFILE, "<?php\n/* - соль IP-хешей (перегенерирована) - */\nreturn " . var_export(['salt' => bin2hex(random_bytes(16))], true) . ";\n", LOCK_EX);
            if (function_exists('opcache_invalidate')) @opcache_invalidate(SALTFILE, true);
            audit('regen_salt', 'IP-хеши в старых хитах больше не сравнимы с новыми');
            flash('ok', 'Соль перегенерирована');
            redirect('./?tab=settings');
        }
        case 'clear_hits': {
            foreach (glob(HITS . '/*.jsonl') ?: [] as $f) @unlink((string)$f);
            audit('clear_hits');
            flash('ok', 'Данные посещений удалены');
            redirect('./?tab=settings');
        }
        case 'git_check': {
            /* - v1.0.69: канал «как в Лакомке» — gh_check_update
               (API → 302-редирект → stale-кеш, архив в дереве тега) - */
            try {
                $gconf = admin_git_conf();
                $repo = admin_active_repo($gconf);
                if (!preg_match('#^[A-Za-z0-9_.\-]+/[A-Za-z0-9_.\-]+$#', $repo)) {
                    throw new RuntimeException('Имя репозитория ожидается в виде owner/repo');
                }
                $info = gh_check_update($repo, $gconf['token'] !== '' ? $gconf['token'] : null, isset($_GET['fresh']));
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
                $curVer = site_version();
                $staleNote = !empty($info['stale']) ? ' (данные прошлой проверки — GitHub недоступен)' : '';
                if ($curVer === '' || version_compare((string)$info['version'], $curVer, '>')) {
                    flash('ok', 'Доступна новая версия ' . $info['version'] . ' (установлена ' . ($curVer !== '' ? $curVer : '—') . ') — нажмите «Установить обновление сайта»' . $staleNote);
                } elseif (version_compare((string)$info['version'], $curVer, '=')) {
                    flash('ok', 'На GitHub последняя версия совпадает с установленной (' . $curVer . ')' . $staleNote);
                } else {
                    flash('ok', 'На GitHub ' . $info['version'] . ', установленная ' . $curVer . ' — кит можно скачать, но это откат');
                }
            } catch (Throwable $ex) {
                unset($_SESSION['gitrel']);
                flash('err', safe_err($ex->getMessage()));
                audit('git_check_fail', $ex->getMessage());
            }
            redirect('./?tab=update');
        }
        case 'git_update': {
            /* - обновление ТОЛЬКО админки (admin/index.php из кита релиза) - */
            @set_time_limit(300); /* - скачивание кита на медленном хостинге - */
            try {
                flash('ok', admin_git_update());
            } catch (Throwable $ex) {
                flash('err', safe_err($ex->getMessage()));
                audit('git_update_fail', $ex->getMessage());
            }
            redirect('./?tab=update');
        }
        case 'site_install': {
            /* - v1.0.68: УСТАНОВКА ОБНОВЛЕНИЯ САЙТА целиком (кит релиза) - */
            @set_time_limit(600);
            try {
                flash('ok', admin_site_update(!empty($_POST['with_upd'])));
            } catch (Throwable $ex) {
                flash('err', safe_err($ex->getMessage()));
                audit('site_update_fail', $ex->getMessage());
            }
            redirect('./?tab=update');
        }
    }
}

/* ------------------------------- страница ------------------------------- */
$flash = flash_take();
$ver = site_version();
$saltMasked = mask_secret(salt());
/* v1.0.68: git-настройки для вкладки «Обновление» (репо/токен — из панели /update) */
$gitConfPage = admin_git_conf();
$gitRepo = admin_active_repo($gitConfPage);
$gitToken = $gitConfPage['token'] !== '';
$nowLocal = (new DateTime('now', $nowTz))->format('d.m.Y H:i');
$tzList = array_values(array_intersect([
    'Asia/Sakhalin', 'Europe/Moscow', 'Europe/Kaliningrad', 'Europe/Samara', 'Asia/Yekaterinburg',
    'Asia/Novosibirsk', 'Asia/Krasnoyarsk', 'Asia/Irkutsk', 'Asia/Yakutsk', 'Asia/Vladivostok',
    'Asia/Magadan', 'Asia/Kamchatka', 'Asia/Almaty', 'Asia/Tashkent', 'Asia/Tbilisi', 'Europe/Kyiv',
    'Europe/Minsk', 'Europe/Berlin', 'Europe/London', 'Asia/Dubai', 'Asia/Bangkok', 'Asia/Shanghai',
    'Asia/Tokyo', 'America/New_York', 'America/Los_Angeles', 'UTC',
], timezone_identifiers_list()));
$retentionChoices = [14, 30, 60, 90, 180, 365, 730];
$auditLines = [];
if (is_authed() && file_exists(AUDITF)) {
    $lines = @file(AUDITF, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $auditLines = array_slice(array_reverse($lines), 0, 40);
}
$EV_LABELS = [
    'setup' => 'создание пароля', 'login_ok' => 'вход', 'login_fail' => 'неверный пароль',
    'login_locked' => 'блокировка подбора', 'lock' => 'включена блокировка', 'logout' => 'выход',
    'logout_idle' => 'выход по простою', 'pass_change' => 'смена пароля', 'pass_change_fail' => 'ошибка смены пароля',
    'save_opts' => 'настройки сохранены', 'save_printer' => 'параметры печати сохранены',
    'regen_salt' => 'соль перегенерирована', 'clear_hits' => 'данные посещений удалены',
    'git_check' => 'проверка релиза (GitHub)', 'git_check_fail' => 'ошибка проверки релиза',
    'git_update' => 'обновление админки (GitHub)', 'git_update_fail' => 'ошибка обновления админки',
    'site_update' => 'обновление сайта (GitHub)', 'site_update_fail' => 'ошибка обновления сайта',
];
/* вкладки: dash | update | settings */
$tab = (string)($_GET['tab'] ?? 'dash');
if (!in_array($tab, ['dash', 'update', 'settings'], true)) $tab = 'dash';
/* карточка релиза после «Проверить обновление GIT» */
$gitrel = is_authed() && is_array($_SESSION['gitrel'] ?? null) ? $_SESSION['gitrel'] : null;
/* параметры печати для формы */
$pp = $conf['opts']['printer'];
/* резервные копии */
$adminBackups = is_dir(BACKUPS) ? array_reverse(glob(BACKUPS . '/admin-index-*.php') ?: []) : [];
$siteBackups = is_dir(BACKUPS) ? array_reverse(glob(BACKUPS . '/site-backup-*.zip') ?: []) : [];
?><!doctype html>
<html lang="ru">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title>MXW01 — панель управления</title>
</head>
<body>
<div class="wrap">
<style>
  :root{--bg:#0a101e;--card:#121b30;--card2:#0d1526;--line:#22304f;--ink:#e7edf9;--mut:#8497b8;--acc:#6366f1;--acc2:#8b5cf6;--sky:#38bdf8;--ok:#34d399;--err:#f87171;--amber:#fbbf24}
  *{box-sizing:border-box}
  body{font:14px/1.5 -apple-system,"Segoe UI",Roboto,sans-serif;color:var(--ink);background:radial-gradient(1100px 460px at 75% -12%,#1a2749 0%,var(--bg) 55%);margin:0;min-height:100vh}
  a{color:var(--sky);text-decoration:none}a:hover{text-decoration:underline}
  .wrap{max-width:1180px;margin:0 auto;padding:18px 16px 40px}

  /* ---- шапка с вкладками ---- */
  header.top{position:sticky;top:0;z-index:5;background:linear-gradient(180deg,rgba(10,16,30,.97),rgba(10,16,30,.88));backdrop-filter:blur(6px);border-bottom:1px solid var(--line);padding:10px 2px 0;margin:-18px -16px 16px;padding-left:16px;padding-right:16px}
  .toprow{display:flex;align-items:center;gap:10px;flex-wrap:wrap;padding:4px 0 8px}
  h1{font-size:18px;margin:0;font-weight:700;letter-spacing:.2px;display:flex;align-items:center;gap:8px}
  h1 .logo{display:inline-flex;width:26px;height:26px;border-radius:8px;background:linear-gradient(135deg,var(--acc),var(--acc2));align-items:center;justify-content:center;font-size:12px;font-weight:800;color:#fff}
  .badge{background:#1c2a4a;color:#9fb4e8;border-radius:999px;padding:2px 10px;font-size:12px;font-weight:600}
  .spacer{flex:1}
  nav.tabs{display:flex;gap:4px;overflow-x:auto;scrollbar-width:none}
  nav.tabs::-webkit-scrollbar{display:none}
  @media (max-width:480px){nav.tabs{gap:2px}nav.tabs a{padding:8px 10px;font-size:12.5px}nav.tabs svg{display:none}}
  nav.tabs a{display:inline-flex;align-items:center;gap:7px;padding:8px 14px;border-radius:10px 10px 0 0;color:var(--mut);font-size:13px;font-weight:600;border:1px solid transparent;border-bottom:0;white-space:nowrap}
  nav.tabs a:hover{color:var(--ink);text-decoration:none;background:rgba(99,102,241,.08)}
  nav.tabs a.on{color:var(--ink);background:linear-gradient(180deg,rgba(99,102,241,.22),rgba(99,102,241,.06));border-color:var(--line);position:relative}
  nav.tabs a.on::after{content:"";position:absolute;left:12px;right:12px;bottom:-1px;height:2px;background:linear-gradient(90deg,var(--acc),var(--acc2));border-radius:2px}
  nav.tabs svg{width:14px;height:14px;flex:0 0 auto}

  .flash{border-radius:10px;padding:10px 12px;margin-bottom:12px;font-size:13px}
  .flash.ok{background:#0c2b22;color:var(--ok);border:1px solid #14532d}
  .flash.err{background:#2b1414;color:var(--err);border:1px solid #7f1d1d}
  .kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(158px,1fr));gap:10px;margin-bottom:12px}
  .kpi{background:linear-gradient(180deg,var(--card),var(--card2));border:1px solid var(--line);border-radius:14px;padding:12px 14px}
  .kpi .k{color:var(--mut);font-size:12px}
  .kpi .v{font-size:26px;font-weight:700;margin-top:2px;font-variant-numeric:tabular-nums}
  .kpi .sub{font-size:11px;margin-top:2px;color:var(--mut)}
  .kpi .up{color:var(--ok)}.kpi .down{color:var(--err)}
  .dashline{display:flex;align-items:center;gap:10px;flex-wrap:wrap;color:var(--mut);font-size:12.5px;margin-bottom:12px}
  .grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(330px,1fr));gap:12px;align-items:start}
  .card{background:linear-gradient(180deg,var(--card),var(--card2));border:1px solid var(--line);border-radius:14px;padding:14px;margin-bottom:12px}
  .card h2{font-size:12px;margin:0 0 10px;color:var(--mut);font-weight:600;text-transform:uppercase;letter-spacing:.7px}
  .card h3{font-size:12px;margin:14px 0 8px;color:#9fb4e8;font-weight:700;text-transform:uppercase;letter-spacing:.6px}
  .card h3:first-of-type{margin-top:2px}
  svg{width:100%;height:auto;display:block}
  rect.b{fill:var(--acc);opacity:.85;transition:y .45s ease,height .45s ease,opacity .15s}
  rect.b:hover{opacity:1}
  polyline{fill:none;stroke:var(--sky);stroke-width:2}
  text{fill:#5b6f95;font-size:10px}
  .trow{display:grid;grid-template-columns:minmax(90px,40%) 1fr 56px;gap:8px;align-items:center;padding:3px 0;font-size:12.5px}
  .trow .tl{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .tbar{background:#0d1730;border-radius:4px;height:8px;overflow:hidden}
  .tbar i{display:block;height:100%;width:0;background:linear-gradient(90deg,var(--acc),#8b5cf6);border-radius:4px;transition:width .5s ease}
  .trow.o .tbar i{background:linear-gradient(90deg,#0ea5e9,#22d3ee)}
  .tn{text-align:right;color:var(--mut);font-variant-numeric:tabular-nums}
  table.a{width:100%;border-collapse:collapse;font-size:12.5px}
  table.a td{padding:5px 6px;border-bottom:1px solid #16223c;color:var(--mut);vertical-align:top}
  table.a td.e{color:var(--ink);white-space:nowrap}
  table.a tr:last-child td{border-bottom:0}
  input,select{background:#0d1730;border:1px solid var(--line);border-radius:8px;color:var(--ink);padding:8px 10px;font-size:13px;width:100%;margin-bottom:8px}
  input:focus,select:focus{outline:none;border-color:var(--acc)}
  input[type=checkbox]{width:auto;accent-color:var(--acc)}
  input.num{width:110px;margin-bottom:0;text-align:right;font-variant-numeric:tabular-nums}
  button,.btn{background:var(--acc);color:#fff;border:0;border-radius:8px;padding:8px 14px;font-size:13px;font-weight:600;cursor:pointer;text-decoration:none;display:inline-block}
  button:hover,.btn:hover{filter:brightness(1.1);text-decoration:none}
  button.ghost{background:#16223c;color:var(--ink);border:1px solid var(--line)}
  button.danger{background:#2b1414;color:var(--err);border:1px solid #7f1d1d}
  button.big{padding:10px 18px;font-size:13.5px}
  .row{display:flex;gap:8px;align-items:center;flex-wrap:wrap}
  .muted{color:var(--mut);font-size:12px}
  .meter{height:4px;background:#0d1730;border-radius:2px;margin:-4px 0 8px}
  .meter i{display:block;height:100%;width:0;border-radius:2px;background:var(--err);transition:width .3s,background .3s}
  footer{margin-top:14px;color:var(--mut);font-size:12px;display:flex;gap:10px;flex-wrap:wrap;align-items:center}
  code{background:#0d1730;border-radius:4px;padding:1px 5px;font-size:11.5px;color:#9fb4e8}
  .login{max-width:440px;margin:8vh auto 0}
  /* --- строки настроек печати (v1.0.68) --- */
  .prow{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:8px 10px;border:1px solid #16223c;border-radius:10px;margin-bottom:8px;background:rgba(13,23,48,.45)}
  .prow .pl{min-width:0}
  .prow .pt{font-size:13px;font-weight:600}
  .prow .pd{font-size:11.5px;color:var(--mut)}
  .prow select,.prow input.num{margin:0}
  .prow select{width:auto;min-width:120px}
  .check{display:flex;align-items:center;gap:8px;font-size:13px;cursor:pointer;padding:8px 10px;border:1px solid #16223c;border-radius:10px;margin-bottom:8px;background:rgba(13,23,48,.45)}
  .check .cd{color:var(--mut);font-size:11.5px}
  .relcard{border:1px solid #2b3f6b;border-radius:12px;padding:12px;background:rgba(30,45,90,.25);margin-bottom:10px}
  .relcard .rv{font-size:16px;font-weight:700;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
  .relcard .rn{color:var(--mut);font-size:12.5px;margin:2px 0 8px}
  .ver-now{color:var(--ok);font-weight:600}
  .ver-badge{display:inline-block;background:#12335a;border:1px solid #1d4ed8;border-radius:6px;padding:1px 8px;color:#7dd3fc;font-weight:700}
  .upd-new{display:inline-block;background:#3a2410;border:1px solid #b45309;border-radius:6px;padding:1px 8px;color:var(--amber);font-weight:700}
</style>
<?php if ($flash): ?><div class="flash <?= h($flash['type']) ?>"><?= h($flash['msg']) ?></div><?php endif; ?>

<?php if (!$cfgExists): ?>
  <!-- - первый запуск: создаём пароль - -->
  <div class="login card">
    <h1 style="margin-bottom:6px"><span class="logo">M</span>Панель управления MXW01</h1>
    <p class="muted">Первый запуск — задайте пароль админки. Хранится только хеш в <code>admin/data/config.php</code>; сам пароль нигде не сохраняется и не показывается.</p>
    <form method="post" action="./">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="setup">
      <input type="password" class="pw" name="password" placeholder="Пароль (минимум 8 символов)" required minlength="8" autocomplete="new-password" autofocus>
      <div class="meter"><i id="mi"></i></div>
      <input type="password" class="pw" name="password2" placeholder="Повторите пароль" required minlength="8" autocomplete="new-password">
      <button type="submit">Создать пароль</button>
    </form>
  </div>

<?php elseif (!is_authed()): ?>
  <!-- - вход - -->
  <div class="login card">
    <h1 style="margin-bottom:6px"><span class="logo">M</span>Панель управления MXW01 <?= $ver !== '' ? '<span class="badge">v' . h($ver) . '</span>' : '' ?></h1>
    <form method="post" action="./">
      <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
      <input type="hidden" name="action" value="login">
      <input type="password" class="pw" name="password" placeholder="Пароль админки" required autocomplete="current-password" autofocus>
      <button type="submit">Войти</button>
    </form>
    <p class="muted" style="margin-top:8px">Забыли пароль? Удалите <code>admin/data/config.php</code> по FTP — админка предложит создать новый.</p>
  </div>

<?php else: ?>

  <?php $tabs = [
      'dash' => ['Дашборд', '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M2 13.5h12M4 13V8m4 5V4m4 9V6.5"/></svg>'],
      'update' => ['Обновление', '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6"><path d="M8 2v8m0 0 3-3m-3 3L5 7M2.5 12.5h11"/></svg>'],
      'settings' => ['Настройки', '<svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.6"><circle cx="8" cy="8" r="2.2"/><path d="M8 1.8v2m0 8.4v2M1.8 8h2m8.4 0h2M3.6 3.6l1.4 1.4m5.9 5.9 1.5 1.4M12.4 3.6 11 5m-5.9 5.9-1.5 1.5"/></svg>'],
  ]; ?>
  <header class="top">
    <div class="toprow">
      <h1><span class="logo">M</span><span>Панель управления</span> <?= $ver !== '' ? '<span class="badge" id="ver">v' . h($ver) . '</span>' : '' ?></h1>
      <span class="spacer"></span>
      <a class="btn ghost" style="background:#16223c;color:var(--ink);border:1px solid var(--line);border-radius:8px;padding:7px 12px;font-size:13px" href="../">сайт</a>
      <form method="post" action="./" style="display:inline">
        <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
        <input type="hidden" name="action" value="logout">
        <button class="ghost" type="submit">Выйти</button>
      </form>
    </div>
    <nav class="tabs">
      <?php foreach ($tabs as $id => [$label, $icon]): ?>
        <a href="./?tab=<?= h($id) ?>" class="<?= $tab === $id ? 'on' : '' ?>"><?= $icon ?><span><?= h($label) ?></span></a>
      <?php endforeach; ?>
    </nav>
  </header>

  <?php if ($tab === 'dash'):
      /* - накопительная статистика: один срез на момент загрузки страницы - */
      $st = build_stats();
      $vt = (int)$st['kpi']['vt']; $vy = (int)$st['kpi']['vy'];
      if ($vy > 0) {
          $pct = (int)round(($vt - $vy) / $vy * 100);
          $deltaTxt = ($pct >= 0 ? '+' : '') . $pct . '% к вчера';
          $deltaCls = $pct >= 0 ? 'up' : 'down';
      } else { $deltaTxt = $vt > 0 ? 'вчера просмотров не было' : ''; $deltaCls = ''; } ?>

    <div class="dashline">
      <span>Статистика собирается по дням и просто копится · данные на <?= h($nowLocal) ?></span>
      <a class="btn ghost" style="padding:6px 12px;font-size:12.5px" href="./?tab=dash">Обновить</a>
    </div>
    <div class="kpis">
      <div class="kpi"><div class="k">Просмотры сегодня</div><div class="v"><?= fmt_n($vt) ?></div><div class="sub<?= $deltaCls !== '' ? ' ' . $deltaCls : '' ?>"><?= h($deltaTxt) ?></div></div>
      <div class="kpi"><div class="k">Посетители сегодня</div><div class="v"><?= fmt_n((int)$st['kpi']['ut']) ?></div><div class="sub"><?= (int)$st['kpi']['nt'] > 0 ? '+' . fmt_n((int)$st['kpi']['nt']) . ' новых' : '' ?></div></div>
      <div class="kpi"><div class="k">Просмотры вчера</div><div class="v"><?= fmt_n($vy) ?></div><div class="sub">предыдущий день</div></div>
      <div class="kpi"><div class="k">Просмотры за 7 дней</div><div class="v"><?= fmt_n((int)$st['kpi']['v7']) ?></div><div class="sub"><?= fmt_n((int)$st['kpi']['u7']) ?> посетителей</div></div>
      <div class="kpi"><div class="k">Просмотры всего</div><div class="v"><?= fmt_n((int)$st['kpi']['tot']) ?></div><div class="sub">копится · окно <?= (int)$st['window_days'] ?> дн.</div></div>
    </div>

    <div class="grid">
      <div class="card">
        <h2>Сегодня по часам</h2>
        <?= svg_hours($st['hourly']) ?>
      </div>
      <div class="card" style="grid-column:1/-1">
        <h2>30 дней: просмотры (столбцы) и посетители (линия)</h2>
        <?= svg_daily($st['daily']) ?>
      </div>
      <div>
        <div class="card"><h2>Топ страниц</h2><?= tops_html($st['tops']['pages']) ?></div>
        <div class="card"><h2>Источники</h2><?= tops_html($st['tops']['refs']) ?></div>
        <div class="card"><h2>Браузеры</h2><?= tops_html($st['tops']['browsers']) ?></div>
        <div class="card"><h2>Системы</h2><?= tops_html($st['tops']['os']) ?></div>
      </div>
      <div>
        <div class="card"><h2>Устройства</h2><?= tops_html($st['tops']['devices']) ?></div>
        <div class="card"><h2>Языки</h2><?= tops_html($st['tops']['langs']) ?></div>
        <div class="card"><h2>Экраны</h2><?= tops_html($st['tops']['screens']) ?></div>
      </div>
    </div>

  <?php elseif ($tab === 'update'): ?>

    <div class="grid">
      <div class="card">
        <h2>Версии</h2>
        <table class="a">
          <tr><td class="e">Сайт</td><td><?= $ver !== '' ? '<b>v' . h($ver) . '</b> · version.json' : '<span class="muted">— (version.json не найден)</span>' ?></td></tr>
          <tr><td class="e">Админка</td><td><b>v<?= h(ADMIN_VERSION) ?></b> · этот файл (admin/index.php)</td></tr>
          <tr><td class="e">Панель /update</td><td><?= panel_version() !== '' ? '<b>v' . h(panel_version()) . '</b>' : '<span class="muted">— не установлена</span>' ?> · <a href="../update/">открыть</a></td></tr>
          <tr><td class="e">PWA-кеш</td><td><?= sw_version() !== '' ? '<b>' . h(sw_version()) . '</b> · sw.js' : '<span class="muted">— sw.js не найден</span>' ?></td></tr>
          <tr><td class="e">PHP</td><td><?= h(PHP_VERSION) ?></td></tr>
          <tr><td class="e">Репозиторий обновлений</td><td><code><?= h($gitRepo) ?></code><?= $gitToken ? ' · токен сохранён (update/data/git.php)' : ' · публичный репозиторий' ?></td></tr>
        </table>
      </div>

      <div class="card">
        <h2>Обновление с GitHub</h2>
        <form method="post" action="./" style="margin-bottom:10px">
          <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="git_check">
          <button class="ghost" type="submit">Проверить обновление GIT</button>
        </form>
        <?php if (!$gitrel): ?>
          <p class="muted">Проверка спросит у репозитория <code><?= h($gitRepo) ?></code> последний релиз, покажет его здесь и предложит установку. Репозиторий и токен берутся из панели /update (update/data/git.php), там же их можно изменить.</p>
        <?php else: ?>
          <?php $relNewer = $ver === '' || version_compare((string)$gitrel['version'], $ver, '>'); ?>
          <div class="relcard">
            <div class="rv">Релиз <span class="ver-badge">v<?= h($gitrel['version']) ?></span>
              <?php if ($relNewer): ?><span class="upd-new">доступно обновление</span>
              <?php else: ?><span class="ver-now">установлено актуальное</span><?php endif; ?>
              <?php if (!empty($gitrel['stale'])): ?><span class="ver-now">устаревшие данные</span><?php endif; ?>
            </div>
            <div class="rn"><?= $gitrel['title'] !== '' ? h($gitrel['title']) : 'без названия' ?></div>
            <table class="a">
              <tr><td class="e">Архив обновления</td><td><code><?= h($gitrel['name']) ?></code> · <?= h(human_size((int)$gitrel['size'])) ?></td></tr>
              <tr><td class="e">Канал</td><td><?= (string)($gitrel['download'] ?? '') === 'raw' ? 'архив в дереве тега — raw-ссылка, без лимитов API' : 'ассет релиза (резервный канал)' ?></td></tr>
              <tr><td class="e">Опубликовано</td><td><?= h((string)($gitrel['date'] ?? '') !== '' ? $gitrel['date'] : '—') ?></td></tr>
              <tr><td class="e">Установлена</td><td>сайт v<?= $ver !== '' ? h($ver) : '—' ?> · админка v<?= h(ADMIN_VERSION) ?></td></tr>
              <tr><td class="e">Репозиторий</td><td><code><?= h($gitrel['repo']) ?></code></td></tr>
            </table>
          </div>
          <?php if ($relNewer): ?>
            <form method="post" action="./" onsubmit="return confirm('Установить обновление сайта v<?= h($gitrel['version']) ?>?\n\nБудет скачан деплой-кит, создана резервная копия сайта (admin/data/backups/), затем кит распакован в корень сайта.\n\nНе затрагиваются: панель /update (без галочки ниже) и данные admin/data/ (пароль, хиты, аудит, параметры печати).')">
              <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action" value="site_install">
              <label class="check"><input type="checkbox" name="with_upd" value="1">Обновить также панель /update <span class="cd">(иначе панель останется текущей версии)</span></label>
              <button class="big" type="submit">Установить обновление сайта</button>
            </form>
          <?php else: ?>
            <p class="muted" style="margin:0 0 10px">Обновление сайта не требуется: на GitHub v<?= h($gitrel['version']) ?>, установлена v<?= $ver !== '' ? h($ver) : '—' ?>. Кит можно скачать для отката или установки вручную через панель /update.</p>
          <?php endif; ?>
          <div class="row" style="margin-top:10px">
            <form method="post" action="./" onsubmit="return confirm('Проверить GitHub и обновить ТОЛЬКО админку?\n\nОбновляется один файл admin/index.php: сайт, панель /update, hit.php и данные не затрагиваются.\n\nРезервная копия сохранится в admin/data/backups/.')">
              <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action" value="git_update">
              <button class="ghost" type="submit">Обновить только админку</button>
            </form>
            <a class="btn ghost" style="background:#16223c;border:1px solid var(--line)" href="https://github.com/<?= h($gitrel['repo']) ?>/releases/latest/download/<?= rawurlencode((string)$gitrel['name']) ?>">Скачать кит</a>
            <a class="btn ghost" style="background:#16223c;border:1px solid var(--line)" href="../update/">Панель /update (zip вручную)</a>
          </div>
        <?php endif; ?>
      </div>

      <div class="card">
        <h2>Резервные копии (admin/data/backups/)</h2>
        <?php if (!$siteBackups && !$adminBackups): ?>
          <p class="muted">Пока пусто — копии появляются при обновлениях.</p>
        <?php else: ?>
          <table class="a">
            <?php foreach ($siteBackups as $b): ?>
              <tr><td class="e"><code><?= h(basename((string)$b)) ?></code></td><td>сайт целиком · <?= h(human_size((int)@filesize((string)$b))) ?></td></tr>
            <?php endforeach; ?>
            <?php foreach ($adminBackups as $b): ?>
              <tr><td class="e"><code><?= h(basename((string)$b)) ?></code></td><td>админка (index.php)</td></tr>
            <?php endforeach; ?>
          </table>
          <p class="muted" style="margin:8px 0 0">Откат сайта: панель /update («Восстановить») или FTP. Хранятся последние <?= (int)MAX_SITE_BACKUPS ?> копии сайта и <?= (int)MAX_ADMIN_BACKUPS ?> копий админки.</p>
        <?php endif; ?>
      </div>

      <div class="card">
        <h2>История обновлений</h2>
        <?php
        $updLines = [];
        foreach ($auditLines as $ln) {
            $a = json_decode((string)$ln, true);
            if (!is_array($a)) continue;
            if (in_array((string)($a['ev'] ?? ''), ['git_update', 'git_update_fail', 'site_update', 'site_update_fail', 'git_check', 'git_check_fail'], true)) $updLines[] = $a;
        }
        ?>
        <?php if (!$updLines): ?>
          <p class="muted">Пока пусто — здесь появятся проверки и установки обновлений.</p>
        <?php else: ?>
          <table class="a">
            <?php foreach (array_slice($updLines, 0, 12) as $a):
                $t = (int)($a['t'] ?? 0);
                $hm = $t ? (new DateTime('@' . $t))->setTimezone($nowTz)->format('d.m H:i') : '—';
                $ev = (string)($a['ev'] ?? '?'); ?>
            <tr><td class="e"><?= h($hm) ?></td><td><?= h($EV_LABELS[$ev] ?? $ev) ?></td><td><?= h((string)($a['note'] ?? '')) ?></td></tr>
            <?php endforeach; ?>
          </table>
        <?php endif; ?>
      </div>
    </div>

  <?php else: /* settings */ ?>

    <div class="grid">
      <div class="card">
        <h2>Печать — критические параметры</h2>
        <p class="muted" style="margin:0 0 10px">Переехали из «Настроек» сайта (v1.0.68): это параметры протоколов печати, ошибки в них ломают печать. Сайт забирает значения из <code>?api=params</code> при загрузке страницы (кеш до 10 минут); офлайн-версия печатает с заводскими значениями.</p>
        <form method="post" action="./">
          <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
          <input type="hidden" name="action" value="save_printer">

          <h3>MX-серия (cat-протокол)</h3>
          <div class="prow">
            <div class="pl"><div class="pt">Скорость печати</div><div class="pd">шкала обратная: меньше — качественнее и медленнее (45 — баланс, 24…32 — темнее, 60…90 — черновики)</div></div>
            <input class="num" type="number" name="catSpeed" min="1" max="127" value="<?= (int)$pp['catSpeed'] ?>" required>
          </div>
          <div class="prow">
            <div class="pl"><div class="pt">Энергия</div><div class="pd">плотность прогрева головки; больше — темнее (24000 — заводской баланс; диапазон 1000…65535)</div></div>
            <input class="num" type="number" name="catEnergy" min="1000" max="65535" step="250" value="<?= (int)$pp['catEnergy'] ?>" required>
          </div>
          <div class="prow">
            <div class="pl"><div class="pt">Прогон после печати</div><div class="pd">доп. протяжка в точках, чтобы этикетка вышла из механизма</div></div>
            <input class="num" type="number" name="catFeed" min="0" max="1000" value="<?= (int)$pp['catFeed'] ?>" required>
          </div>

          <h3>HPRT (BT-этикетки)</h3>
          <div class="prow">
            <div class="pl"><div class="pt">Плотность TSPL</div><div class="pd">0…15, больше — темнее (8 — по умолчанию)</div></div>
            <select name="hprtDensity">
              <?php foreach ([4, 6, 8, 10, 12] as $d): ?><option value="<?= (int)$d ?>"<?= (int)$d === (int)$pp['hprtDensity'] ? ' selected' : '' ?>><?= (int)$d ?></option><?php endforeach; ?>
            </select>
          </div>
          <div class="prow">
            <div class="pl"><div class="pt">Язык команд</div><div class="pd">TSPL — этикетки; ESC/POS — чековые принтеры</div></div>
            <select name="hprtProtocol">
              <option value="tspl"<?= $pp['hprtProtocol'] === 'tspl' ? ' selected' : '' ?>>TSPL</option>
              <option value="escpos"<?= $pp['hprtProtocol'] === 'escpos' ? ' selected' : '' ?>>ESC/POS</option>
            </select>
          </div>
          <label class="check"><input type="checkbox" name="hprtInvert" value="1"<?= $pp['hprtInvert'] ? ' checked' : '' ?>>Инверсия канваса <span class="cd">(негатив перед бинаризацией)</span></label>
          <label class="check"><input type="checkbox" name="hprtHq" value="1"<?= $pp['hprtHq'] ? ' checked' : '' ?>>Чёткая печать <span class="cd">(гамма-усиление до бинаризации)</span></label>

          <h3>POS-USB (ESC/POS · TSPL)</h3>
          <div class="prow">
            <div class="pl"><div class="pt">Разрешение головки</div><div class="pd">DPI модели принтера: 203 — стандарт MXW01/BP21; влияет на масштаб растра</div></div>
            <select name="usbDpi">
              <?php foreach ([203, 300, 600] as $d): ?><option value="<?= (int)$d ?>"<?= (int)$d === (int)$pp['usbDpi'] ? ' selected' : '' ?>><?= (int)$d ?> dpi</option><?php endforeach; ?>
            </select>
          </div>
          <label class="check"><input type="checkbox" name="usbInvert" value="1"<?= $pp['usbInvert'] ? ' checked' : '' ?>>Инверсия канваса <span class="cd">(негатив перед отправкой)</span></label>

          <button class="big" type="submit">Сохранить параметры печати</button>
        </form>
      </div>

      <div class="card">
        <h2>Безопасность и данные</h2>
        <table class="a" style="margin-bottom:10px">
          <tr><td class="e">Пароль</td><td>•••••••• — хранится только хеш, просмотру не подлежит</td></tr>
          <tr><td class="e">Соль IP-хешей</td><td><code><?= h($saltMasked) ?></code> — маскируется; сырой IP нигде не хранится</td></tr>
          <tr><td class="e">Данные</td><td><code>admin/data/</code> · <?= h($conf['opts']['tz']) ?> · хранить <?= (int)$conf['opts']['retention'] ?> дн. · <?= h($nowLocal) ?></td></tr>
        </table>
        <details>
          <summary class="muted" style="cursor:pointer">Сменить пароль</summary>
          <form method="post" action="./" style="margin-top:8px">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="pass_change">
            <input type="password" name="cur" placeholder="Текущий пароль" required autocomplete="current-password">
            <input type="password" class="pw" name="password" placeholder="Новый пароль (мин. 8)" required minlength="8" autocomplete="new-password">
            <div class="meter"><i id="mi"></i></div>
            <input type="password" class="pw" name="password2" placeholder="Повторите новый" required minlength="8" autocomplete="new-password">
            <button type="submit">Сменить пароль</button>
          </form>
        </details>
        <details style="margin-top:8px">
          <summary class="muted" style="cursor:pointer">Часовой пояс и хранение</summary>
          <form method="post" action="./" style="margin-top:8px">
            <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
            <input type="hidden" name="action" value="save_opts">
            <select name="tz">
              <?php foreach ($tzList as $z): ?><option value="<?= h($z) ?>"<?= $z === $conf['opts']['tz'] ? ' selected' : '' ?>><?= h($z) ?></option><?php endforeach; ?>
            </select>
            <select name="retention">
              <?php foreach ($retentionChoices as $r): ?><option value="<?= (int)$r ?>"<?= (int)$r === (int)$conf['opts']['retention'] ? ' selected' : '' ?>>хранить посещения <?= (int)$r ?> дней</option><?php endforeach; ?>
            </select>
            <button type="submit">Сохранить</button>
          </form>
        </details>
        <details style="margin-top:8px">
          <summary class="muted" style="cursor:pointer">Обслуживание</summary>
          <div class="row" style="margin-top:8px">
            <form method="post" action="./" onsubmit="return confirm('Перегенерировать соль? Статистика по IP-хешам в старых хитах потеряет сравнимость.')">
              <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action" value="regen_salt">
              <button class="ghost" type="submit">Перегенерировать соль</button>
            </form>
            <form method="post" action="./" onsubmit="return confirm('Удалить ВСЕ данные посещений? Отменить нельзя.')">
              <input type="hidden" name="csrf" value="<?= h(csrf_token()) ?>">
              <input type="hidden" name="action" value="clear_hits">
              <button class="danger" type="submit">Очистить данные посещений</button>
            </form>
          </div>
        </details>
      </div>

      <div class="card">
        <h2>Журнал действий (аудит)</h2>
        <?php if (!$auditLines): ?>
          <p class="muted">Пока пусто.</p>
        <?php else: ?>
          <table class="a">
            <?php foreach ($auditLines as $ln):
                $a = json_decode((string)$ln, true);
                if (!is_array($a)) continue;
                $t = (int)($a['t'] ?? 0);
                $ev = (string)($a['ev'] ?? '?');
                $hm = $t ? (new DateTime('@' . $t))->setTimezone($nowTz)->format('d.m H:i') : '—';
                $note = (string)($a['note'] ?? ''); ?>
            <tr><td class="e"><?= h($hm) ?></td><td><?= h($EV_LABELS[$ev] ?? $ev) ?></td><td><?= h($note) ?></td></tr>
            <?php endforeach; ?>
          </table>
        <?php endif; ?>
        <p class="muted" style="margin:8px 0 0">Пароли в журнал не пишутся никогда — только факты и замаскированные IP-хеши.</p>
      </div>
    </div>

  <?php endif; ?>

  <footer>
    <span>MXW01 admin v<?= h(ADMIN_VERSION) ?> · PHP <?= h(PHP_VERSION) ?></span>
    <span>·</span>
    <a href="https://t.me/The_Sovereign_o_f_Dawn" target="_blank" rel="noreferrer">Разработчик: @The_Sovereign_o_f_Dawn</a>
    <span class="spacer"></span>
  </footer>

  <script>
  /* - вся статистика дашборда рендерится СЕРВЕРОМ (срез на момент загрузки,
     «раз в день собирается и копится», живого опроса больше нет) —
     JS остался только для индикатора силы пароля на формах - */
  (function () {
    "use strict";
    document.querySelectorAll(".pw").forEach(function (inp) {
      inp.addEventListener("input", function () {
        var v = inp.value, s = 0;
        if (v.length >= 8) s++;
        if (v.length >= 12) s++;
        if (/[а-яa-z]/.test(v) && /[А-ЯA-Z]/.test(v)) s++;
        if (/\d/.test(v)) s++;
        if (/[^\wа-я]/.test(v)) s++;
        var meter = inp.parentElement.querySelector(".meter i");
        if (!meter) return;
        meter.style.width = (s * 20) + "%";
        meter.style.background = s <= 2 ? "var(--err)" : s === 3 ? "var(--amber)" : "var(--ok)";
      });
    });
  })();
  </script>
<?php endif; ?>
</div>
</body>
</html>

