<?php
// Редактор многоуровневых списков (PHP 5.4+). Все пути — от папки этого файла.
define('DATA_DIR', __DIR__ . '/data');
define('USERS_DIR', __DIR__ . '/users');            // fix59: данные каждого пользователя — в users/NNNN/
define('LEG_PAGES_DIR', DATA_DIR . '/pages');       // старое расположение (до обновления №59)
define('LEG_UP_DIR', __DIR__ . '/uploads');         // старое расположение (до обновления №59)
define('AUTH_FILE', DATA_DIR . '/auth.json');
define('USERS_FILE', DATA_DIR . '/users.json');
define('SESS_FILE', DATA_DIR . '/sessions.json');
define('SITE_FILE', DATA_DIR . '/site.json');
define('SITE_DIR', DATA_DIR . '/site');
define('KEY_FILE', DATA_DIR . '/secret.key');
define('APK_DIR', DATA_DIR . '/apps');
define('APK_FILE', DATA_DIR . '/apps.json');
define('APK_MAX', 80 * 1024 * 1024);
define('CHANGELOG_FILE', DATA_DIR . '/changelog.json');
define('DEF_OWNER', 2); // документы, созданные до появления пользователей, принадлежат пользователю one
define('SESS_COOKIE', 'ed_s');
define('SESS_TTL', 30 * 86400);
define('LANG_COOKIE', 'lists_lang');

if (is_dir(LEG_PAGES_DIR) && (array)glob(LEG_PAGES_DIR . '/*.json') && !is_dir(USERS_DIR)) {
    header('Content-Type: text/html; charset=utf-8');
    die('Данные ещё в старой структуре. Запустите файл обновления №59.');
}
if (!is_dir(USERS_DIR)) @mkdir(USERS_DIR, 0755, true);

/* ---------- fix59: у каждого пользователя своя папка users/NNNN/ ----------
 *   users/NNNN/documents/<id>.json  — документы пользователя
 *   users/NNNN/uploads/<имя>        — загруженные фото и файлы
 *   users/NNNN/categories.json      — папки документов
 *   users/NNNN/board.json           — страница «Вид»
 *   users/NNNN/views.json           — окна редактора
 * Прямой доступ к users/ закрыт; фото и файлы отдаёт index.php?api=up&n=ИМЯ. */
function ensureDir($d) { if (is_dir($d)) return true; $ok = @mkdir($d, 0755, true); return $ok || is_dir($d); }
function usersGuard() {
    $ht = USERS_DIR . '/.htaccess';
    if (!is_file($ht)) {
        ensureDir(USERS_DIR);
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n");
    }
    if (!is_file(USERS_DIR . '/index.html')) @file_put_contents(USERS_DIR . '/index.html', '');
}
function userDir($uid) { return USERS_DIR . '/' . sprintf('%04d', (int)$uid); }
function userFile($uid, $name) { usersGuard(); $d = userDir($uid); ensureDir($d); return $d . '/' . $name; }
function pagesDirOf($uid) { return userDir($uid) . '/documents'; }
function upDirOf($uid) { return userDir($uid) . '/uploads'; }
function allPageFiles() { return (array)glob(USERS_DIR . '/*/documents/*.json'); }
function myPageFiles() { return (array)glob(pagesDirOf((int)$GLOBALS['UID']) . '/*.json'); }
/** Путь к загруженному файлу по имени: своя папка, затем папки всех пользователей (общие документы), затем старая uploads/ */
function upFind($name) {
    $name = (string)$name;
    if (!preg_match('/^[A-Za-z0-9_]+\.[a-z0-9]{1,8}$/', $name)) return '';
    static $c = array();
    if (isset($c[$name]) && is_file($c[$name])) return $c[$name];
    $uid = (int)$GLOBALS['UID'];
    if ($uid > 0) { $p = upDirOf($uid) . '/' . $name; if (is_file($p)) return $c[$name] = $p; }
    foreach ((array)glob(USERS_DIR . '/*/uploads/' . $name) as $f) return $c[$name] = $f;
    $p = LEG_UP_DIR . '/' . $name;
    if (is_file($p)) return $c[$name] = $p;
    return '';
}
/** Отдача загруженного файла (фото и вложения) вошедшему пользователю; поддерживает Range и кэш. */
function upServe($name) {
    if ((int)$GLOBALS['UID'] < 1) { http_response_code(401); exit; }
    $f = upFind($name);
    if ($f === '') { http_response_code(404); exit; }
    $ext = strtolower(pathinfo($f, PATHINFO_EXTENSION));
    $T = array('jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif', 'webp' => 'image/webp',
        'bmp' => 'image/bmp', 'heic' => 'image/heic', 'heif' => 'image/heif', 'pdf' => 'application/pdf',
        'txt' => 'text/plain; charset=utf-8', 'csv' => 'text/plain; charset=utf-8', 'md' => 'text/plain; charset=utf-8',
        'log' => 'text/plain; charset=utf-8', 'json' => 'application/json; charset=utf-8',
        'mp3' => 'audio/mpeg', 'wav' => 'audio/wav', 'ogg' => 'audio/ogg', 'm4a' => 'audio/mp4',
        'mp4' => 'video/mp4', 'webm' => 'video/webm', 'mov' => 'video/quicktime');
    $inline = isset($T[$ext]);
    $ct = $inline ? $T[$ext] : 'application/octet-stream';
    $size = (int)filesize($f);
    $mt = (int)filemtime($f);
    $etag = '"' . md5($name . '|' . $size . '|' . $mt) . '"';
    while (ob_get_level() > 0) @ob_end_clean();
    header_remove('Pragma'); header_remove('Expires');
    header('Cache-Control: private, max-age=604800');
    header('ETag: ' . $etag);
    header('Last-Modified: ' . gmdate('D, d M Y H:i:s', $mt) . ' GMT');
    header('X-Content-Type-Options: nosniff');
    header('Accept-Ranges: bytes');
    if (isset($_SERVER['HTTP_IF_NONE_MATCH']) && trim($_SERVER['HTTP_IF_NONE_MATCH']) === $etag) { http_response_code(304); exit; }
    $start = 0; $end = $size - 1;
    if ($size > 0 && isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=(\d*)-(\d*)$/', trim($_SERVER['HTTP_RANGE']), $m) && ($m[1] !== '' || $m[2] !== '')) {
        if ($m[1] === '') { $start = max(0, $size - (int)$m[2]); }
        else { $start = (int)$m[1]; if ($m[2] !== '') $end = min($end, (int)$m[2]); }
        if ($start > $end || $start >= $size) { http_response_code(416); header('Content-Range: bytes */' . $size); exit; }
        http_response_code(206);
        header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
    }
    header('Content-Type: ' . $ct);
    header('Content-Disposition: ' . ($inline ? 'inline' : 'attachment') . "; filename*=UTF-8''" . rawurlencode(basename($f)));
    header('Content-Length: ' . ($end - $start + 1));
    $fp = @fopen($f, 'rb');
    if ($fp) {
        if ($start > 0) fseek($fp, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($fp)) { $chunk = fread($fp, min(262144, $left)); if ($chunk === false || $chunk === '') break; echo $chunk; $left -= strlen($chunk); flush(); }
        fclose($fp);
    }
    exit;
}

/** Язык интерфейса — только русский. */
function lang() { return 'ru'; }
function T($ru, $en = '') { return $ru; }

function noCache() {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('Expires: 0');
}
function out($d, $code = 200) {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($d);
    exit;
}
function g($arr, $key, $def = null) { return (is_array($arr) && isset($arr[$key])) ? $arr[$key] : $def; }
function jenc($d) {
    $f = 0;
    if (defined('JSON_UNESCAPED_UNICODE')) $f |= JSON_UNESCAPED_UNICODE;
    if (defined('JSON_PRETTY_PRINT')) $f |= JSON_PRETTY_PRINT;
    return json_encode($d, $f);
}
function jsOut($d) {
    $f = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
    if (defined('JSON_UNESCAPED_UNICODE')) $f |= JSON_UNESCAPED_UNICODE;
    return json_encode($d, $f);
}
function rdj($f) { $d = json_decode(@file_get_contents($f), true); return is_array($d) ? $d : array(); }
// Чтение-изменение-запись JSON-файла под блокировкой
function ftx($file, $fn) {
    $fp = @fopen($file, 'c+');
    if (!$fp) { $d = array(); return $fn($d); }
    flock($fp, LOCK_EX);
    $d = json_decode(stream_get_contents($fp), true);
    if (!is_array($d)) $d = array();
    $res = $fn($d);
    ftruncate($fp, 0); rewind($fp); fwrite($fp, jenc($d)); fflush($fp);
    flock($fp, LOCK_UN); fclose($fp);
    return $res;
}
function rnd() { return function_exists('random_bytes') ? bin2hex(random_bytes(16)) : md5(uniqid(mt_rand(), true)) . md5(mt_rand()); }
function pwHash($p) {
    if (function_exists('password_hash')) return password_hash($p, PASSWORD_DEFAULT);
    $s = md5(uniqid(mt_rand(), true));
    return 'sha:' . $s . ':' . hash('sha256', $s . $p);
}
function hashOk($h, $p) {
    $h = (string)$h;
    if ($h === '') return false;
    if (substr($h, 0, 4) === 'sha:') { $x = explode(':', $h); return count($x) === 3 && hash('sha256', $x[1] . $p) === $x[2]; }
    return function_exists('password_verify') && password_verify($p, $h);
}
function pinOk($p) { return (bool)preg_match('/^\d{3,8}$/', (string)$p); }
function h($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function low($s) { $s = trim((string)$s); return function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s); }
function slen($s) { return function_exists('mb_strlen') ? mb_strlen((string)$s, 'UTF-8') : strlen((string)$s); }
function isHttps() {
    return (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && $_SERVER['HTTP_X_FORWARDED_PROTO'] === 'https');
}
function baseDir() { return rtrim(str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'])), '/') . '/'; }
function siteUrl() { return (isHttps() ? 'https' : 'http') . '://' . $_SERVER['HTTP_HOST'] . baseDir(); }

// ---------- пароли для писем восстановления ----------
// Хэш служит для входа; зашифрованная копия нужна только чтобы отправить пароль на почту при восстановлении.
function secretKey() {
    if (!is_file(KEY_FILE)) @file_put_contents(KEY_FILE, rnd() . rnd());
    return hash('sha256', (string)@file_get_contents(KEY_FILE), true);
}
function encPw($p) {
    if (!function_exists('openssl_encrypt')) return '';
    $iv = function_exists('random_bytes') ? random_bytes(16) : md5(uniqid(mt_rand(), true), true);
    $c = openssl_encrypt((string)$p, 'aes-256-cbc', secretKey(), OPENSSL_RAW_DATA, $iv);
    return $c === false ? '' : base64_encode($iv . $c);
}
function decPw($s) {
    if ((string)$s === '' || !function_exists('openssl_decrypt')) return '';
    $r = base64_decode((string)$s, true);
    if ($r === false || strlen($r) < 17) return '';
    $p = openssl_decrypt(substr($r, 16), 'aes-256-cbc', secretKey(), OPENSSL_RAW_DATA, substr($r, 0, 16));
    return $p === false ? '' : $p;
}

// ---------- пользователи ----------
function userNew($id, $nick, $email, $pw, $role, $pinHash = '') {
    return array('id' => (int)$id, 'nick' => $nick, 'email' => $email, 'hash' => pwHash($pw), 'enc' => encPw($pw),
        'pin' => $pinHash !== '' ? $pinHash : pwHash('550'), 'pinOn' => false, 'role' => $role, 'off' => false, 'created' => time());
}
function pinOn($u) { return is_array($u) && !empty($u['pinOn']); }
if (!is_file(USERS_FILE)) {
    $old = json_decode(@file_get_contents(AUTH_FILE), true);
    @file_put_contents(USERS_FILE, jenc(array('next' => 3, 'list' => array(
        userNew(1, 'admin', 'admin@admin.com', 'admin', 'admin'),
        userNew(2, 'one', 'one@one.com', '0233', 'user', (string)g($old, 'hash', '')),
    ))), LOCK_EX);
}
function users() { $d = rdj(USERS_FILE); return (isset($d['list']) && is_array($d['list'])) ? $d['list'] : array(); }
function userById($id) { foreach (users() as $u) if ((int)$u['id'] === (int)$id) return $u; return null; }
function userByLogin($l) {
    $l = low($l);
    if ($l === '') return null;
    foreach (users() as $u) if (low($u['nick']) === $l || low($u['email']) === $l) return $u;
    return null;
}
// Изменение записи пользователя под блокировкой: $fn(&$u, $list) возвращает текст ошибки или null
function userUpd($id, $fn) {
    return ftx(USERS_FILE, function (&$d) use ($id, $fn) {
        if (!isset($d['list']) || !is_array($d['list'])) return 'Нет списка пользователей';
        foreach ($d['list'] as $k => $u) {
            if ((int)$u['id'] !== (int)$id) continue;
            $r = $fn($d['list'][$k], $d['list']);
            return $r === null ? '' : $r;
        }
        return 'Пользователь не найден';
    });
}
function taken($list, $field, $val, $except) {
    foreach ($list as $u) if ((int)$u['id'] !== (int)$except && low($u[$field]) === low($val)) return true;
    return false;
}
function nickErr($n) {
    if (slen($n) < 3) return 'Ник — минимум 3 символа';
    if (slen($n) > 32) return 'Ник — не длиннее 32 символов';
    if (!preg_match('/^[\p{L}\p{N}_.\- ]+$/u', $n)) return 'В нике допустимы буквы, цифры, пробел, точка, дефис и подчёркивание';
    return '';
}
function mailErr($m) { return filter_var($m, FILTER_VALIDATE_EMAIL) ? '' : 'Укажите правильный адрес почты'; }
function pwErr($p) { return strlen($p) < 3 ? 'Пароль — минимум 3 символа' : (strlen($p) > 100 ? 'Пароль слишком длинный' : ''); }

// ---------- сессии аккаунта (cookie, 30 дней) ----------
function sessCookie($v, $exp) {
    if (PHP_VERSION_ID >= 70300) {
        setcookie(SESS_COOKIE, $v, array('expires' => $exp, 'path' => baseDir(), 'secure' => isHttps(), 'httponly' => true, 'samesite' => 'Lax'));
    } else {
        setcookie(SESS_COOKIE, $v, $exp, baseDir() . '; samesite=Lax', '', isHttps(), true);
    }
}
function sessStart($uid) {
    $tok = rnd(); $hh = hash('sha256', $tok);
    ftx(SESS_FILE, function (&$d) use ($hh, $uid) {
        $now = time();
        foreach ($d as $k => $s) if (!is_array($s) || $now - (int)g($s, 't', 0) > SESS_TTL) unset($d[$k]);
        $ipS = clientIp(); $uaS = substr(isset($_SERVER['HTTP_USER_AGENT']) ? (string)$_SERVER['HTTP_USER_AGENT'] : '', 0, 300);
        foreach ($d as $k => $s) if ((int)g($s, 'u', 0) === (int)$uid && (string)g($s, 'ip', '') === $ipS && (string)g($s, 'ua', '') === $uaS) unset($d[$k]);   // fix61: повторный вход с того же устройства не плодит записей
        $d[$hh] = array('u' => (int)$uid, 't' => $now, 'pw' => 1, 'ask' => 1, 'c' => $now, 'seen' => $now, 'ip' => $ipS, 'ua' => $uaS);
    });
    sessCookie($tok, time() + SESS_TTL);
}
function sessRow() {
    $tok = sessTok();
    if ($tok === '') return array();
    $s = g(rdj(SESS_FILE), hash('sha256', $tok));
    return is_array($s) ? $s : array();
}
function sessPw() { return !empty(sessRow()['pw']); }
function sessAsk() { return !empty(sessRow()['ask']); }
function sessPatch($fn) {
    $tok = sessTok();
    if ($tok === '') return;
    $hh = hash('sha256', $tok);
    ftx(SESS_FILE, function (&$d) use ($hh, $fn) { if (isset($d[$hh]) && is_array($d[$hh])) $fn($d[$hh]); });
}
function sessTok() {
    $t = isset($_COOKIE[SESS_COOKIE]) ? (string)$_COOKIE[SESS_COOKIE] : '';
    return preg_match('/^[a-f0-9]{32,64}$/', $t) ? $t : '';
}
function sessUser() {
    $tok = sessTok();
    if ($tok === '') return null;
    $hh = hash('sha256', $tok);
    $all = rdj(SESS_FILE);
    $s = g($all, $hh);
    if (!is_array($s) || time() - (int)g($s, 't', 0) > SESS_TTL) return null;
    $u = userById((int)g($s, 'u', 0));
    if (!$u || !empty($u['off'])) return null;
    $nowT = time();
    $needSeen = ($nowT - (int)g($s, 'seen', 0) > 60) || !isset($s['ip']);   // fix61: «последний раз в сети», IP и устройство
    if ($nowT - (int)$s['t'] > 3600 || $needSeen) {
        $ipN = clientIp(); $uaN = substr(isset($_SERVER['HTTP_USER_AGENT']) ? (string)$_SERVER['HTTP_USER_AGENT'] : '', 0, 300);
        ftx(SESS_FILE, function (&$d) use ($hh, $nowT, $ipN, $uaN) {
            if (!isset($d[$hh])) return null;
            if (!isset($d[$hh]['c'])) $d[$hh]['c'] = (int)g($d[$hh], 't', $nowT);
            if ($nowT - (int)g($d[$hh], 't', 0) > 3600) $d[$hh]['t'] = $nowT;
            $d[$hh]['seen'] = $nowT;
            if ($ipN !== '') $d[$hh]['ip'] = $ipN;
            if ($uaN !== '') $d[$hh]['ua'] = $uaN;
            return null;
        });
        if ($nowT - (int)$s['t'] > 3600) sessCookie($tok, $nowT + SESS_TTL);
    }
    return $u;
}
function sessEnd() {
    $tok = sessTok();
    if ($tok !== '') { $hh = hash('sha256', $tok); ftx(SESS_FILE, function (&$d) use ($hh) { unset($d[$hh]); }); }
    sessCookie('', time() - 3600);
}
function sessKillUser($uid) {
    ftx(SESS_FILE, function (&$d) use ($uid) { foreach ($d as $k => $s) if ((int)g($s, 'u', 0) === (int)$uid) unset($d[$k]); });
    @unlink(userDir($uid) . '/views.json');
}
/* ---------- fix61: устройства с авторизацией и удаление аккаунта ---------- */
/** Понятное имя устройства по User-Agent: «Браузер · система». */
function uaName($ua) {
    $ua = (string)$ua;
    if ($ua === '') return 'Устройство не определено';
    $os = '';
    if (preg_match('/Android\s[\d.]+;\s*([^;)]+)/', $ua, $m)) {
        $mod = trim(preg_replace('/\sBuild.*$/', '', $m[1]));
        $os = 'Android' . (($mod !== '' && $mod !== 'K' && $mod !== 'wv') ? ' ' . $mod : '');
    }
    elseif (strpos($ua, 'Android') !== false) $os = 'Android';
    elseif (strpos($ua, 'iPhone') !== false) $os = 'iPhone';
    elseif (strpos($ua, 'iPad') !== false) $os = 'iPad';
    elseif (strpos($ua, 'Windows') !== false) $os = 'Windows';
    elseif (strpos($ua, 'CrOS') !== false) $os = 'Chromebook';
    elseif (strpos($ua, 'Mac OS X') !== false || strpos($ua, 'Macintosh') !== false) $os = 'Mac';
    elseif (strpos($ua, 'Linux') !== false || strpos($ua, 'X11') !== false) $os = 'Linux';
    $br = '';
    if (preg_match('/;\s*wv\)/', $ua) || strpos($ua, 'EditorOk') !== false) $br = 'Приложение';
    elseif (strpos($ua, 'YaBrowser') !== false) $br = 'Яндекс Браузер';
    elseif (strpos($ua, 'Edg/') !== false || strpos($ua, 'EdgA/') !== false || strpos($ua, 'EdgiOS/') !== false) $br = 'Edge';
    elseif (strpos($ua, 'OPR/') !== false || strpos($ua, 'Opera') !== false) $br = 'Opera';
    elseif (strpos($ua, 'SamsungBrowser') !== false) $br = 'Samsung Internet';
    elseif (strpos($ua, 'Firefox/') !== false || strpos($ua, 'FxiOS/') !== false) $br = 'Firefox';
    elseif (strpos($ua, 'Chrome/') !== false || strpos($ua, 'CriOS/') !== false) $br = 'Chrome';
    elseif (strpos($ua, 'Safari/') !== false) $br = 'Safari';
    if ($br === '' && $os === '') return 'Неизвестное устройство';
    return $br !== '' && $os !== '' ? $br . ' · ' . $os : ($br !== '' ? $br : $os);
}
// регион IP из кэша; новых запросов к сервису геолокации — не больше $budget за вызов
function ipRegionLim($ip, &$budget) {
    if ($ip === '') return '';
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return 'локальный адрес';
    $c = rdj(DATA_DIR . '/ipgeo.json');
    if (isset($c[$ip]['r']) && (int)g($c[$ip], 't', 0) > time() - 604800) return (string)$c[$ip]['r'];
    if ($budget <= 0) return '';
    $budget--;
    return ipRegion($ip);
}
// рекурсивное удаление папки пользователя (только внутри users/)
function rmTree($dir) {
    $base = realpath(USERS_DIR); $rp = realpath($dir);
    if ($base === false || $rp === false || $rp === $base || strpos($rp, $base . DIRECTORY_SEPARATOR) !== 0) return false;
    foreach ((array)scandir($rp) as $f) {
        if ($f === '.' || $f === '..') continue;
        $p = $rp . '/' . $f;
        if (is_dir($p) && !is_link($p)) rmTree($p); else @unlink($p);
    }
    return @rmdir($rp);
}

// ---------- настройки сайта (кабинет admin) ----------
function siteDef() {
    return array(
        'slogan' => 'Editor-Ok', 'copy' => '© ' . date('Y') . ' Editor-Ok',
        'loginHtml' => '', 'regHtml' => '', 'logo' => '', 'logoV' => 0, 'fav' => '', 'favV' => 0,
        'appIcon' => '', 'appIconV' => 0,
        'smtp' => array('host' => '', 'port' => 465, 'sec' => 'ssl', 'user' => '', 'pass' => '', 'from' => '', 'name' => 'Редактор списков'),
        'mail' => array(
            'regSubj' => 'Регистрация в редакторе списков',
            'regBody' => "Здравствуйте, {nick}!\n\nВы зарегистрированы в редакторе списков.\n\nID: {id}\nНик: {nick}\nПочта: {email}\nПароль: {password}\nПИН-код редактора по умолчанию: 550\n\nВход: {site}",
            'recSubj' => 'Данные для входа в редактор списков',
            'recBody' => "Здравствуйте, {nick}!\n\nВаши данные для входа:\n\nID: {id}\nНик: {nick}\nПочта: {email}\nПароль: {password}\n{pin_line}\nВход: {site}",
        ),
        'twa' => array('pkg' => 'site.kentok.lists', 'sha' => array()),
        'tg' => array('on' => false, 'tokenEnc' => '', 'token' => '', 'chat' => '', 'evVisit' => true, 'evReg' => true),
        'metrika' => '',
    );
}
// Digital Asset Links для Android-приложения без адресной строки (Trusted Web Activity).
// Chrome читает файл только с корня домена: https://editor-ok.kent-ok.site/.well-known/assetlinks.json
function twaPkg($S = null) {
    if (!$S) $S = site();
    $p = trim((string)g(g($S, 'twa', array()), 'pkg', 'site.kentok.lists'));
    return preg_match('/^[a-z][a-z0-9_]*(\.[a-zA-Z][a-zA-Z0-9_]*)+$/', $p) ? $p : 'site.kentok.lists';
}
function twaShaList($S = null) {
    if (!$S) $S = site();
    $raw = g(g($S, 'twa', array()), 'sha', array());
    if (!is_array($raw)) $raw = preg_split('/[\s,;]+/', (string)$raw);
    $out = array();
    foreach ($raw as $h) {
        $h = strtoupper(preg_replace('/[^0-9A-Fa-f]/', '', (string)$h));
        if (strlen($h) === 64) $out[] = implode(':', str_split($h, 2));
    }
    return array_values(array_unique($out));
}
function twaJson($S = null) {
    $arr = array(array(
        'relation' => array('delegate_permission/common.handle_all_urls'),
        'target' => array('namespace' => 'android_app', 'package_name' => twaPkg($S), 'sha256_cert_fingerprints' => twaShaList($S)),
    ));
    $f = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES;
    if (defined('JSON_UNESCAPED_UNICODE')) $f |= JSON_UNESCAPED_UNICODE;
    return json_encode($arr, $f);
}
function twaRoot() { return __DIR__; }
function twaFile() { return twaRoot() . '/.well-known/assetlinks.json'; }
function twaUrl() {
    $host = isset($_SERVER['HTTP_HOST']) ? preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST']) : 'editor-ok.kent-ok.site';
    return 'https://' . $host . '/.well-known/assetlinks.json';
}
function twaWrite($S = null) {
    if (!twaShaList($S)) return false;
    $json = twaJson($S);
    @file_put_contents(__DIR__ . '/assetlinks.json', $json);
    $dir = twaRoot() . '/.well-known';
    if (!is_dir($dir)) @mkdir($dir, 0755, true);
    $path = twaFile();
    $w = @file_put_contents($path, $json);
    if ($w !== false) @chmod($path, 0644);
    return $w !== false && is_file($path);
}
function site() {
    $s = rdj(SITE_FILE);
    foreach (siteDef() as $k => $v) {
        if (!isset($s[$k])) $s[$k] = $v;
        elseif (is_array($v)) $s[$k] = (is_array($s[$k]) ? $s[$k] : array()) + $v;
    }
    return $s;
}
function siteSave($s) { return @file_put_contents(SITE_FILE, jenc($s), LOCK_EX) !== false; }
/* ---------- fix60: код Яндекс Метрики и страница «Инструкция» ---------- */
define('GUIDE_FILE', DATA_DIR . '/guide.json');
/** Код счётчика из кабинета admin: выводится в <head> всех страниц, которые видят пользователи. */
function metrikaHtml($S = null) {
    if (!$S) $S = site();
    $m = trim((string)g($S, 'metrika', ''));
    return $m === '' ? '' : "\n" . $m . "\n";
}
function guideLoad() {
    $d = is_file(GUIDE_FILE) ? json_decode((string)@file_get_contents(GUIDE_FILE), true) : null;
    return is_array($d) ? $d : null;
}
/** Дерево инструкции {t,d,k} -> плоский список строк редактора (номерная строка = пункт, строка без номера = описание). */
function guideToItems($tree, $l = 0) {
    $o = array();
    foreach ((array)$tree as $n) {
        if (!is_array($n)) continue;
        $o[] = array('t' => (string)g($n, 't', ''), 'h' => true, 'l' => $l);
        $d = (string)g($n, 'd', '');
        if ($d !== '') $o[] = array('t' => $d, 'h' => true, 'l' => $l + 1, 'n' => true);
        foreach (guideToItems(g($n, 'k', array()), $l + 1) as $x) $o[] = $x;
    }
    return $o;
}
function guideConv($nodes) {
    $r = array();
    foreach ($nodes as $n) $r[] = array('t' => $n->t, 'd' => $n->d, 'k' => guideConv($n->k));
    return $r;
}
/** Строки редактора -> дерево инструкции. */
function guideFromItems($items) {
    $root = array(); $stack = array(); $last = null;
    foreach ((array)$items as $it) {
        $t = trim((string)g($it, 't', ''));
        if ($t === '' || $t === '<br>') continue;
        if (!empty($it['n'])) {
            if ($last === null) {
                $last = (object)array('t' => $t, 'd' => '', 'k' => array());
                $root[] = $last; $stack = array($last);
            } else {
                $last->d .= ($last->d === '' ? '' : '<br>') . $t;
            }
            continue;
        }
        $l = max(0, min((int)g($it, 'l', 0), count($stack)));
        $node = (object)array('t' => $t, 'd' => '', 'k' => array());
        $stack = array_slice($stack, 0, $l);
        if ($l === 0) $root[] = $node; else { $p = $stack[$l - 1]; $p->k[] = $node; }
        $stack[] = $node; $last = $node;
    }
    return guideConv($root);
}
function guideEditDoc() {
    $d = guideLoad();
    $items = array();
    if ($d && !empty($d['items']) && is_array($d['items'])) $items = $d['items'];
    elseif ($d && !empty($d['tree']) && is_array($d['tree'])) $items = guideToItems($d['tree']);
    return array('title' => 'Инструкция', 'rev' => (int)g($d, 'rev', 0), 'items' => $items);
}
/* ---------- fix54: уведомления в Telegram ---------- */
function tgToken($c) {
    $t = decPw((string)g($c, 'tokenEnc', ''));
    return $t !== '' ? $t : (string)g($c, 'token', '');
}
function tgPublic($S) {
    $c = (array)g($S, 'tg', array());
    return array('on' => !empty($c['on']), 'chat' => (string)g($c, 'chat', ''), 'evVisit' => !empty($c['evVisit']), 'evReg' => !empty($c['evReg']), 'hasToken' => tgToken($c) !== '');
}
// @имя, ссылка t.me/имя или числовой Chat ID -> нормализованная строка; false — неверный формат; '' — пусто
function tgChatNorm($s) {
    $s = trim((string)$s);
    if ($s === '') return '';
    $s = preg_replace('#^(https?://)?(www\.)?(t\.me|telegram\.me)/#i', '', $s);
    $s = ltrim($s, '@');
    if (preg_match('/^-?[0-9]{5,20}$/', $s)) return $s;
    if (preg_match('/^[A-Za-z][A-Za-z0-9_]{4,31}$/', $s)) return '@' . $s;
    return false;
}
function tgErrRu($d) {
    $l = strtolower($d);
    if (strpos($l, 'chat not found') !== false) return 'Чат не найден: откройте своего бота в Telegram, нажмите «Start» (или отправьте ему любое сообщение), затем нажмите «Найти Chat ID» (' . $d . ')';
    if (strpos($l, 'unauthorized') !== false || strpos($l, 'not found') !== false) return 'Неверный токен бота — скопируйте его заново из @BotFather (' . $d . ')';
    if (strpos($l, 'blocked') !== false) return 'Вы заблокировали бота — разблокируйте его в Telegram (' . $d . ')';
    if (strpos($l, 'initiate conversation') !== false) return 'Бот не может первым написать этому аккаунту: откройте бота и нажмите «Start» (' . $d . ')';
    if (strpos($l, 'webhook') !== false) return 'У бота включён webhook, поэтому Chat ID найти нельзя — укажите числовой Chat ID вручную (' . $d . ')';
    return 'Telegram: ' . $d;
}
// запрос к Telegram Bot API; возвращает array('ok' => bool, 'result' => ..., 'error' => строка)
function tgApi($token, $method, $params) {
    $url = 'https://api.telegram.org/bot' . $token . '/' . $method;
    $body = http_build_query($params);
    $resp = false;
    $err = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 3);
        curl_setopt($ch, CURLOPT_TIMEOUT, 6);
        $resp = curl_exec($ch);
        if ($resp === false) $err = curl_error($ch);
        curl_close($ch);
    } elseif (ini_get('allow_url_fopen')) {
        $sc = stream_context_create(array('http' => array('method' => 'POST', 'header' => "Content-Type: application/x-www-form-urlencoded\r\n", 'content' => $body, 'timeout' => 6, 'ignore_errors' => true)));
        $resp = @file_get_contents($url, false, $sc);
        if ($resp === false) $err = 'нет соединения';
    } else {
        return array('ok' => false, 'conn' => true, 'error' => 'На хостинге недоступны curl и allow_url_fopen — отправка в Telegram невозможна');
    }
    if ($resp === false) return array('ok' => false, 'conn' => true, 'error' => 'Нет связи с Telegram' . ($err !== '' ? ' (' . $err . ')' : '') . '. Возможно, хостинг блокирует api.telegram.org');
    $j = json_decode($resp, true);
    if (!is_array($j)) return array('ok' => false, 'conn' => true, 'error' => 'Telegram вернул непонятный ответ');
    if (empty($j['ok'])) return array('ok' => false, 'error' => tgErrRu((string)g($j, 'description', 'ошибка')));
    return array('ok' => true, 'result' => g($j, 'result', null));
}
function tgSend($text) {
    $c = (array)g(site(), 'tg', array());
    $token = tgToken($c);
    $chat = (string)g($c, 'chat', '');
    if ($token === '' || $chat === '') return array('ok' => false, 'error' => 'Не заполнены токен бота и аккаунт Telegram');
    return tgApi($token, 'sendMessage', array('chat_id' => $chat, 'text' => $text, 'parse_mode' => 'HTML', 'disable_web_page_preview' => 'true'));
}
function tgEvOn($key) {
    $c = (array)g(site(), 'tg', array());
    return !empty($c['on']) && !empty($c[$key]) && tgToken($c) !== '' && (string)g($c, 'chat', '') !== '';
}
// не более 30 уведомлений в час (защита от наплыва ботов)
function tgThrottle() {
    $ok = true;
    ftx(DATA_DIR . '/tg_rate.json', function (&$d) use (&$ok) {
        $k = date('YmdH');
        if ((string)g($d, 'k', '') !== $k) $d = array('k' => $k, 'n' => 0);
        if ((int)g($d, 'n', 0) >= 30) { $ok = false; return null; }
        $d['n'] = (int)g($d, 'n', 0) + 1;
        return null;
    });
    return $ok;
}
// выполнить после ответа пользователю, чтобы страница не ждала Telegram
function tgAfter($fn) {
    register_shutdown_function(function () use ($fn) {
        @ignore_user_abort(true);
        if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
        @set_time_limit(30);
        try { $fn(); } catch (Exception $e) { } catch (Throwable $e) { }
    });
}
// IP посетителя (учитываем обратный прокси / Cloudflare)
function clientIp() {
    $cands = array();
    foreach (array('HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR') as $hk) {
        if (!empty($_SERVER[$hk])) { $p = explode(',', (string)$_SERVER[$hk]); $cands[] = trim($p[0]); }
    }
    $ra = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
    $cands[] = $ra;
    foreach ($cands as $ip) {
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return $ip;
    }
    return filter_var($ra, FILTER_VALIDATE_IP) ? $ra : '';
}
function httpGetJson($url) {
    $body = false;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
        curl_setopt($ch, CURLOPT_TIMEOUT, 3);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        $body = curl_exec($ch);
        curl_close($ch);
    } elseif (ini_get('allow_url_fopen')) {
        $sc = stream_context_create(array('http' => array('timeout' => 3)));
        $body = @file_get_contents($url, false, $sc);
    }
    if ($body === false || $body === '') return null;
    $j = json_decode($body, true);
    return is_array($j) ? $j : null;
}
function geoJoin($a, $b, $c) {
    $p = array();
    foreach (array($a, $b, $c) as $x) {
        $x = trim((string)$x);
        if ($x !== '' && !in_array($x, $p, true)) $p[] = $x;
    }
    return implode(', ', $p);
}
// регион по IP (страна, регион, город); результат кэшируется на неделю
function ipRegion($ip) {
    if ($ip === '') return '';
    if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return 'локальный адрес';
    $gf = DATA_DIR . '/ipgeo.json';
    $cache = rdj($gf);
    if (isset($cache[$ip]['r']) && (int)g($cache[$ip], 't', 0) > time() - 604800) return (string)$cache[$ip]['r'];
    $r = '';
    $j = httpGetJson('https://ipwho.is/' . rawurlencode($ip) . '?lang=ru&fields=success,country,region,city');
    if (is_array($j) && !empty($j['success'])) $r = geoJoin(g($j, 'country', ''), g($j, 'region', ''), g($j, 'city', ''));
    if ($r === '') {
        $j = httpGetJson('http://ip-api.com/json/' . rawurlencode($ip) . '?lang=ru&fields=status,country,regionName,city');
        if (is_array($j) && (string)g($j, 'status', '') === 'success') $r = geoJoin(g($j, 'country', ''), g($j, 'regionName', ''), g($j, 'city', ''));
    }
    if ($r !== '') {
        ftx($gf, function (&$d) use ($ip, $r) {
            if (count($d) > 500) $d = array();
            $d[$ip] = array('r' => $r, 't' => time());
        });
    }
    return $r;
}
function tgOrigin($o) {
    $o = trim((string)$o);
    if ($o === '' || $o === '-') return 'прямой заход (ввод адреса, закладка или ссылка из мессенджера)';
    return $o;
}
// отправить уведомление: IP, регион IP, имя пользователя, откуда пришёл
function tgNotify($title, $name, $origin) {
    tgAfter(function () use ($title, $name, $origin) {
        $flag = DATA_DIR . '/tg_fail.flag';
        if (is_file($flag) && (int)@filemtime($flag) > time() - 600) return;   // Telegram недоступен — не тормозим сайт повторными попытками
        if (!tgThrottle()) return;
        $ip = clientIp();
        $reg = ipRegion($ip);
        $t = '<b>' . h($title) . '</b>' . "\n"
            . 'Пользователь: ' . h($name) . "\n"
            . 'IP: <code>' . h($ip !== '' ? $ip : 'не определён') . '</code>' . "\n"
            . 'Регион IP: ' . h($reg !== '' ? $reg : 'не определён') . "\n"
            . 'Откуда пришёл: ' . h($origin) . "\n"
            . 'Время: ' . date('d.m.Y H:i') . "\n"
            . h(siteUrl());
        $r = tgSend($t);
        if (!empty($r['ok'])) @unlink($flag);
        elseif (!empty($r['conn'])) @file_put_contents($flag, (string)time());
    });
}
// true, если такой посетитель (IP + браузер) уже попадал в уведомления за последние 6 часов — защита от повторов без cookie
function tgSeen($key) {
    $seen = false;
    ftx(DATA_DIR . '/tg_seen.json', function (&$d) use ($key, &$seen) {
        $now = time();
        foreach ($d as $k => $t) { if ((int)$t < $now - 21600) unset($d[$k]); }
        if (isset($d[$key])) { $seen = true; return null; }
        if (count($d) > 2000) $d = array();
        $d[$key] = $now;
        return null;
    });
    return $seen;
}
// первый заход гостя на сайт (метка в cookie; вошедших и ботов не считаем)
function tgVisit($ME) {
    if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'GET') return;
    foreach (array('api', 'adm', 'apk', 'apps', 'appver') as $k) { if (isset($_GET[$k])) return; }
    if (isset($_COOKIE['eo_v'])) return;
    if (isset($_SERVER['HTTP_SEC_FETCH_DEST']) && $_SERVER['HTTP_SEC_FETCH_DEST'] !== 'document') return;
    $acc = isset($_SERVER['HTTP_ACCEPT']) ? (string)$_SERVER['HTTP_ACCEPT'] : '';
    $ua = isset($_SERVER['HTTP_USER_AGENT']) ? (string)$_SERVER['HTTP_USER_AGENT'] : '';
    if (stripos($acc, 'text/html') === false || $ua === '') return;
    if (preg_match('/bot|crawl|spider|slurp|curl|wget|python|java\/|go-http|monitor|uptime|preview|facebookexternalhit|telegram|whatsapp|headless|scanner|checker|lighthouse/i', $ua)) return;
    $ref = isset($_SERVER['HTTP_REFERER']) ? trim((string)$_SERVER['HTTP_REFERER']) : '';
    $org = '-';
    if ($ref !== '') {
        $rh = strtolower((string)parse_url($ref, PHP_URL_HOST));
        $mh = strtolower(preg_replace('/:[0-9]+$/', '', isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : ''));
        if ($rh !== '' && preg_replace('/^www\./', '', $rh) !== preg_replace('/^www\./', '', $mh)) $org = substr($ref, 0, 300);
    }
    $sec = isHttps();
    @setcookie('eo_v', '1', time() + 31536000, '/', '', $sec, true);   // метка ставится всем, чтобы постоянные пользователи не считались новыми
    @setcookie('eo_ref', $org, time() + 7776000, '/', '', $sec, true);
    if ($ME) return;
    if (!tgEvOn('evVisit')) return;
    if (tgSeen(md5(clientIp() . '|' . $ua))) return;
    tgNotify('Новый посетитель на сайте', 'гость (ещё не вошёл)', tgOrigin($org));
}
function tgReg($nick, $fromApp) {
    if (!tgEvOn('evReg')) return;
    if ($fromApp) {
        $org = 'приложение Android (регистрация в приложении)';
    } else {
        $o = isset($_COOKIE['eo_ref']) ? (string)$_COOKIE['eo_ref'] : '';
        $org = ($o === '') ? 'не определено (нет метки первого захода)' : tgOrigin($o);
    }
    tgNotify('Новая регистрация на сайте', $nick, $org);
}
function apkDir() {
    if (!is_dir(APK_DIR)) @mkdir(APK_DIR, 0755, true);
    $ht = APK_DIR . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\n");
    }
    return APK_DIR;
}
function apkList() {
    $d = rdj(APK_FILE);
    return (isset($d['list']) && is_array($d['list'])) ? $d['list'] : array();
}
/* ---------- fix56: версии APK ---------- */
// сравнение сборок: сначала versionCode, затем versionName (2.7.10 новее 2.7.9)
function apkCmpV($a, $b) {
    $x = (int)g($a, 'vc', 0);
    $y = (int)g($b, 'vc', 0);
    if ($x !== $y) return $x > $y ? 1 : -1;
    return version_compare((string)g($a, 'vn', ''), (string)g($b, 'vn', ''));
}
function apkCmp($a, $b) {
    $c = apkCmpV($a, $b);
    if ($c !== 0) return $c;
    $x = (int)g($a, 't', 0);
    $y = (int)g($b, 't', 0);
    return $x === $y ? 0 : ($x > $y ? 1 : -1);
}
// дата и время сборки для показа: сохранённые при загрузке (по часам администратора), иначе из названия файла, иначе время загрузки
function apkBuiltText($a) {
    $bd = (string)g($a, 'bd', '');
    if (preg_match('/^[0-9]{2}\.[0-9]{2}\.[0-9]{4} [0-9]{2}:[0-9]{2}$/', $bd)) return $bd;
    if (preg_match('/([0-9]{2})\.([0-9]{2})\.([0-9]{2})[ _-]([0-9]{2})[.:]([0-9]{2})/', (string)g($a, 'name', ''), $m)) return $m[1] . '.' . $m[2] . '.20' . $m[3] . ' ' . $m[4] . ':' . $m[5];
    return date('d.m.Y H:i', (int)g($a, 't', time()));
}
function apkLabel($a) {
    $vn = (string)g($a, 'vn', '');
    return 'Версия ' . ($vn !== '' ? $vn : '—') . ' от ' . apkBuiltText($a);
}
// проверка загружаемой сборки относительно текущей: error — отклонить, warn — предупредить
function apkCheckNew($vc, $vn) {
    $r = array('error' => '', 'warn' => '');
    $cur = apkLatest();
    if (!$cur) return $r;
    $new = array('vc' => $vc, 'vn' => $vn);
    $c = apkCmpV($new, $cur);
    $newTxt = ($vn !== '' ? $vn : '—') . ' (versionCode ' . $vc . ')';
    $curTxt = ((string)$cur['vn'] !== '' ? (string)$cur['vn'] : '—') . ' (versionCode ' . (int)$cur['vc'] . ')';
    if ($c < 0) $r['error'] = 'Загружаемая версия ' . $newTxt . ' старее уже загруженной ' . $curTxt . '. Загрузка отменена.';
    elseif ($c === 0) $r['error'] = 'Версия ' . $newTxt . ' уже загружена. Чтобы заменить её, сначала удалите её в списке.';
    elseif ($vc <= (int)$cur['vc']) $r['warn'] = 'versionCode не увеличен (' . $vc . '): приложение не предложит обновление уже установленным копиям. В следующей сборке укажите versionCode больше ' . (int)$cur['vc'] . '.';
    return $r;
}
function apkPublic() {
    $r = array();
    apkDir();
    foreach (apkList() as $a) {
        $file = (string)g($a, 'file', '');
        if (!preg_match('/^[a-z0-9]+\.apk$/', $file) || !is_file(APK_DIR . '/' . $file)) continue;
        $r[] = array(
            'id' => (string)$a['id'],
            'name' => (string)$a['name'],
            'size' => (int)$a['size'],
            't' => (int)$a['t'],
            'vc' => (int)g($a, 'vc', 0),
            'vn' => (string)g($a, 'vn', ''),
            'date' => apkBuiltText($a),
            'label' => apkLabel($a)
        );
    }
    return $r;
}
/** Последняя сборка APK для проверки обновлений в приложении. */
function apkLatest() {
    $best = null;
    foreach (apkPublic() as $a) {
        if ($best === null) { $best = $a; continue; }
        if (apkCmp($a, $best) > 0) $best = $a;/* fix56: versionCode, затем versionName, затем время загрузки */
    }
    return $best;
}
function apkSend($id) {
    if (!preg_match('/^[a-z0-9]{4,16}$/', (string)$id)) { http_response_code(404); exit; }
    apkDir();
    foreach (apkList() as $a) {
        if ((string)$a['id'] !== (string)$id) continue;
        $p = APK_DIR . '/' . $a['file'];
        if (!is_file($p)) { http_response_code(404); exit; }
        $fn = preg_replace('/[\\\\\/:*?"<>|\r\n]+/', '_', (string)$a['name']);
        if ($fn === '') $fn = 'app';
        /* fix56: файл отдаётся без сжатия и буферизации, с поддержкой докачки (Range) — так скачивание в приложении и браузере не обрывается */
        $size = (int)filesize($p);
        @ini_set('zlib.output_compression', '0');
        if (function_exists('apache_setenv')) @apache_setenv('no-gzip', '1');
        while (ob_get_level() > 0) @ob_end_clean();
        @set_time_limit(0);
        @ignore_user_abort(true);
        $start = 0;
        $end = $size - 1;
        $code = 200;
        if (isset($_SERVER['HTTP_RANGE']) && preg_match('/^bytes=([0-9]*)-([0-9]*)$/', trim((string)$_SERVER['HTTP_RANGE']), $rm) && ($rm[1] !== '' || $rm[2] !== '')) {
            if ($rm[1] === '') { $start = max(0, $size - (int)$rm[2]); }
            else { $start = (int)$rm[1]; if ($rm[2] !== '') $end = min($end, (int)$rm[2]); }
            if ($start > $end || $start >= $size) { http_response_code(416); header('Content-Range: bytes */' . $size); exit; }
            $code = 206;
        }
        header('Content-Type: application/vnd.android.package-archive');
        header('Content-Disposition: attachment; filename="' . $fn . '.apk"; filename*=UTF-8\'\'' . rawurlencode($fn . '.apk'));
        header('Content-Encoding: identity');
        header('Accept-Ranges: bytes');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=0');
        if ($code === 206) { http_response_code(206); header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size); }
        header('Content-Length: ' . ($end - $start + 1));
        if (isset($_SERVER['REQUEST_METHOD']) && $_SERVER['REQUEST_METHOD'] === 'HEAD') exit;
        $fp = @fopen($p, 'rb');
        if (!$fp) exit;
        if ($start > 0) fseek($fp, $start);
        $left = $end - $start + 1;
        while ($left > 0 && !feof($fp)) {
            $chunk = fread($fp, min(65536, $left));
            if ($chunk === false || $chunk === '') break;
            echo $chunk;
            $left -= strlen($chunk);
            flush();
        }
        fclose($fp);
        exit;
    }
    http_response_code(404);
    exit;
}
function apkOk($tmp) {
    $fp = @fopen($tmp, 'rb');
    if (!$fp) return false;
    $h = fread($fp, 4);
    fclose($fp);
    return $h === "PK\x03\x04" || $h === "PK\x05\x06" || $h === "PK\x07\x08";
}
/** Журнал обновлений сайта и приложения для кабинета admin. */
function changelog() {
    $d = rdj(CHANGELOG_FILE);
    $site = (isset($d['site']) && is_array($d['site'])) ? $d['site'] : array();
    $app = (isset($d['app']) && is_array($d['app'])) ? $d['app'] : array();
    $norm = function ($list) {
        $r = array();
        foreach ($list as $x) {
            if (!is_array($x)) continue;
            $r[] = array(
                'id' => (string)g($x, 'id', ''),
                'n' => (int)g($x, 'n', 0),
                'title' => (string)g($x, 'title', 'Обновление'),
                'dt' => (string)g($x, 'dt', ''),
                'text' => (string)g($x, 'text', '')
            );
        }
        usort($r, function ($a, $b) {
            if ($a['n'] !== $b['n']) return $b['n'] - $a['n'];
            return strcmp($b['dt'], $a['dt']);
        });
        return $r;
    };
    return array('site' => $norm($site), 'app' => $norm($app));
}
function appDlSvg() {
    return '<svg viewBox="0 0 128 128" width="22" height="22" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
        . '<path d="M36 10h44l22 22v86H36V10z" fill="#fff" stroke="#2d2d2d" stroke-width="7" stroke-linejoin="round"/>'
        . '<path d="M80 10v28h28" fill="none" stroke="#2d2d2d" stroke-width="7" stroke-linejoin="round"/>'
        . '<text x="69" y="64" text-anchor="middle" font-size="22" font-weight="700" font-family="Arial,Helvetica,sans-serif" fill="#2d2d2d">APK</text>'
        . '<path d="M69 72v30M54 88l15 16 15-16" fill="none" stroke="#7cb342" stroke-width="8" stroke-linecap="round" stroke-linejoin="round"/>'
        . '</svg>';
}
function appDlIconHtml($S = null) {
    if (!$S) $S = site();
    $u = assetUrl($S, 'appIcon');
    if ($u !== '') return '<img src="' . h($u) . '" alt="" width="22" height="22">';
    return appDlSvg();
}
function folderDocSvg() {
    return '<svg viewBox="0 0 31.119 31.119" width="22" height="22" fill="currentColor" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
        . '<path d="M26.065 14.984c-.1-.666-.671-1.146-1.343-1.146H13.836l-1.977-2.34A2.16 2.16 0 0 0 10.178 10.7H3.105a1.77 1.77 0 0 0-1.309.622c-.325.387-.464.917-.379 1.414l.188 1.106H1.481c-.396 0-.771.161-1.027.461-.26.301-.373.693-.312 1.084l2.196 14.248c.133.857.871 1.488 1.738 1.488h22.797c.396 0 .771-.174 1.027-.471.257-.3.373-.689.314-1.08l-2.149-13.578z"/>'
        . '<path d="M20.645 4.351H12.13c-.587 0-1.063.53-1.063 1.118s.477 1.118 1.063 1.118h8.515c.589 0 1.064-.53 1.064-1.118s-.475-1.118-1.064-1.118z"/>'
        . '<path d="M30.677 12.186c-.245-.285-.604-.464-.981-.464h-2.416l.55 5.095 1.313 8.901 1.838-12.492c.051-.372-.057-.754-.304-1.04z"/>'
        . '<path d="M9.024 2.055h14.864V12.146h2.056V1.307C25.943.591 25.345 0 24.629 0H8.191C7.405 0 6.789.647 6.789 1.433v7.812h2.235V2.055z"/>'
        . '<path d="M20.645 8.46H12.13c-.511 0-.937.404-1.04.899.729.186 1.392.583 1.891 1.168l.155.168h7.509c.589 0 1.064-.53 1.064-1.118 0-.538-.477-1.067-1.064-1.067z"/>'
        . '</svg>';
}
/** Иконка общего доступа — PNG рядом с папкой документа */
function shareDocSvg() {
    $f = __DIR__ . '/share-folder.png';
    if (is_file($f)) {
        /* fix51: значок встраивается в страницу (data URI) — не зависит от отдельного запроса, кэша и офлайн-режима приложения */
        $raw = @file_get_contents($f);
        if ($raw !== false && $raw !== '' && strlen($raw) < 262144) {
            return '<img src="data:image/png;base64,' . base64_encode($raw) . '" width="22" height="22" alt="" aria-hidden="true">';
        }
        $v = (string)@filemtime($f);
        return '<img src="share-folder.png?v=' . rawurlencode($v) . '" width="22" height="22" alt="" aria-hidden="true">';
    }
    return '<svg viewBox="0 0 24 24" width="22" height="22" fill="currentColor" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">'
        . '<path d="M10 4H4c-1.1 0-2 .9-2 2v12c0 1.1.9 2 2 2h16c1.1 0 2-.9 2-2V8c0-1.1-.9-2-2-2h-8l-2-2z"/>'
        . '<circle cx="9.5" cy="13" r="1.6"/>'
        . '<circle cx="14.5" cy="13" r="1.6"/>'
        . '<path d="M7.2 17.2c.7-1.1 1.9-1.7 3.3-1.7h.2c.5 0 1 .1 1.4.3.4-.2.9-.3 1.4-.3h.2c1.4 0 2.6.6 3.3 1.7-.9.8-2.2 1.3-3.6 1.3h-2.6c-1.4 0-2.7-.5-3.6-1.3z"/>'
        . '</svg>';
}
function appDlCss() {
    return '.copyrow{display:flex;align-items:center;justify-content:center;gap:8px;padding:10px 12px 14px}'
        . '.copyrow .copy{padding:0}'
        . '.appdl{display:inline-flex;align-items:center;justify-content:center;width:32px;height:32px;padding:0;border:0;background:transparent;color:#64748b;cursor:pointer;border-radius:8px}'
        . '.appdl img{width:22px;height:22px;object-fit:contain;display:block}'
        . '.appdl:hover{background:#e2e8f0;color:#1d4ed8}'
        . '.appov{position:fixed;inset:0;background:#0006;display:flex;align-items:center;justify-content:center;z-index:40}'
        . '.appov[hidden]{display:none}'
        . '.appbox{background:#fff;width:min(92vw,400px);max-height:80vh;overflow:auto;border-radius:16px;padding:16px;box-shadow:0 8px 28px #0004}'
        . '.applist{display:flex;flex-direction:column;gap:8px;margin-top:10px}'
        . '.applist a{display:block;text-decoration:none}'
        . '.applist .empty{color:#64748b;font-size:14px;text-align:center;padding:12px}'
        . '.appov .btn{display:block;width:100%;font:inherit;padding:11px;margin:0;border:1px solid #bbb;border-radius:10px;background:#fafafa;color:#222;cursor:pointer;text-align:center;text-decoration:none}'
        . '.appov .btn.sm{display:inline-block;width:auto;padding:7px 12px;font-size:14px}';
}
function appDlHtml() {
    $S = site();
    return '<div class="copyrow"><div class="copy">' . cleanCopy($S['copy']) . '</div>'
        . '<button type="button" class="appdl" id="appDl" title="Скачать приложение">' . appDlIconHtml($S) . '</button></div>'
        . '<div class="appov" id="appov" hidden><div class="appbox"><div class="sh" style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px"><b>Скачать приложение</b><button type="button" class="btn sm" id="appX">✕</button></div><div class="applist" id="applist"></div></div></div>';
}
function appDlJs() {
    return '<script>(function(){var o=document.getElementById("appov"),l=document.getElementById("applist"),b=document.getElementById("appDl");'
        . 'if(!o||!l||!b)return;'
        . 'function close(){o.hidden=true}'
        . 'function sz(n){n=parseInt(n,10)||0;return n>=1048576?(n/1048576).toFixed(1)+" МБ":(Math.max(1,Math.round(n/1024))+" КБ")}'
        . 'function open(){o.hidden=false;l.innerHTML="<div class=\\"empty\\">Загрузка…</div>";'
        . 'fetch("index.php?apps=1").then(function(r){return r.json()}).then(function(j){'
        . 'l.textContent="";var a=j.list||[];if(!a.length){l.innerHTML="<div class=\\"empty\\">Приложения ещё не загружены</div>";return}'
        . 'a.forEach(function(x){var row=document.createElement("a");row.className="btn";row.href="index.php?apk="+encodeURIComponent(x.id);'
        . 'row.textContent=x.name+(x.size?" · "+sz(x.size):"");l.appendChild(row)})'
        . '}).catch(function(){l.innerHTML="<div class=\\"empty\\">Нет связи с сервером</div>"})}'
        . 'b.onclick=function(e){e.preventDefault();open()};'
        . 'var x=document.getElementById("appX");if(x)x.onclick=close;'
        . 'o.onclick=function(e){if(e.target===o)close()};'
        . 'document.addEventListener("keydown",function(e){if(e.key==="Escape"&&!o.hidden)close()})})();</script>';
}
function assetUrl($S, $k) { return (string)g($S, $k, '') !== '' ? 'index.php?asset=' . $k . '&v=' . (int)g($S, $k . 'V', 0) : ''; }
function favHref($S) { $u = assetUrl($S, 'fav'); return $u !== '' ? $u : 'icon-192.png'; }
function cleanCopy($s) {
    $s = strip_tags((string)$s, '<a><b><i><u><s><br><strong><em><span><font>');
    $fonts = array(
        'system-ui' => 'system-ui,-apple-system,Segoe UI,Roboto,sans-serif',
        'sans-serif' => 'system-ui,-apple-system,Segoe UI,Roboto,sans-serif',
        'serif' => 'Georgia,serif',
        'georgia' => 'Georgia,serif',
        'monospace' => '"Courier New",monospace',
        'courier new' => '"Courier New",monospace',
        'arial' => 'Arial,Helvetica,sans-serif',
        'times new roman' => '"Times New Roman",Times,serif',
        'times' => '"Times New Roman",Times,serif',
    );
    return preg_replace_callback('/<(\/?)(a|b|i|u|s|br|strong|em|span|font)\b([^>]*)>/i', function ($m) use ($fonts) {
        $t = strtolower($m[2]);
        if ($m[1] === '/') {
            if ($t === 'br') return '';
            if ($t === 'font') return '</span>';
            return '</' . $t . '>';
        }
        if ($t === 'br') return '<br>';
        if ($t === 'a') {
            if (!preg_match('/href\s*=\s*("|\')(.*?)\1/i', $m[3], $x)) return '<a>';
            $href = html_entity_decode($x[2], ENT_QUOTES, 'UTF-8');
            if (!preg_match('#^(https?://|mailto:)#i', $href)) return '<a>';
            return '<a href="' . h($href) . '" target="_blank" rel="noopener">';
        }
        if ($t === 'b' || $t === 'i' || $t === 'u' || $t === 's' || $t === 'strong' || $t === 'em') return '<' . $t . '>';
        $ff = ''; $fs = 0;
        if ($t === 'font') {
            if (preg_match('/face\s*=\s*("|\')(.*?)\1/i', $m[3], $x)) $ff = strtolower(trim($x[2]));
            if (preg_match('/size\s*=\s*("|\')?([1-7])/i', $m[3], $x)) {
                $map = array(1 => 10, 2 => 12, 3 => 14, 4 => 16, 5 => 18, 6 => 22, 7 => 26);
                $fs = $map[(int)$x[2]];
            }
        } else {
            if (preg_match('/font-family:\s*([^;"\']+)/i', $m[3], $x)) $ff = strtolower(trim($x[1], " \t\"'"));
            if (preg_match('/font-size:\s*(\d{1,2})\s*px/i', $m[3], $x)) $fs = (int)$x[1];
        }
        $st = array();
        $key = preg_replace('/\s+/', ' ', $ff);
        if ($key !== '' && isset($fonts[$key])) $st[] = 'font-family:' . $fonts[$key];
        elseif ($key === 'arial,helvetica,sans-serif') $st[] = 'font-family:Arial,Helvetica,sans-serif';
        elseif ($key === 'georgia,serif') $st[] = 'font-family:Georgia,serif';
        elseif ($key === '"courier new",monospace' || $key === 'courier new,monospace') $st[] = 'font-family:"Courier New",monospace';
        elseif ($key === '"times new roman",times,serif' || $key === 'times new roman,times,serif') $st[] = 'font-family:"Times New Roman",Times,serif';
        elseif ($key === 'system-ui,-apple-system,segoe ui,roboto,sans-serif') $st[] = 'font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif';
        if ($fs >= 10 && $fs <= 28) $st[] = 'font-size:' . $fs . 'px';
        return $st ? '<span style="' . implode(';', $st) . '">' : '<span>';
    }, $s);
}

// ---------- почта ----------
/** ПИН для письма восстановления: только если вход по ПИН включён и код известен */
function recoverPin($u) {
    if (!pinOn($u)) return '';
    $p = decPw(g($u, 'pinEnc', ''));
    if ($p !== '' && pinOk($p)) return $p;
    // старые аккаунты без pinEnc — часто ещё действует ПИН по умолчанию
    if (hashOk(g($u, 'pin', ''), '550')) return '550';
    return '';
}
function tpl($s, $u, $pw, $pin = '') {
    $pinLine = $pin !== '' ? ('ПИН-код редактора: ' . $pin . "\n") : '';
    return strtr((string)$s, array(
        '{id}' => $u['id'], '{nick}' => $u['nick'], '{email}' => $u['email'],
        '{password}' => $pw, '{pin}' => $pin, '{pin_line}' => $pinLine, '{site}' => siteUrl(),
    ));
}
function recoverMail($u, $pw) {
    $pin = recoverPin($u);
    $S = site();
    $subj = tpl($S['mail']['recSubj'], $u, $pw, $pin);
    $body = tpl($S['mail']['recBody'], $u, $pw, $pin);
    // кастомный шаблон без {pin}/{pin_line} — дописать ПИН в конец
    if ($pin !== '' && strpos((string)$S['mail']['recBody'], '{pin') === false) {
        $body .= "\nПИН-код редактора: " . $pin;
    }
    return array($subj, $body);
}
function rememberPinEnc($uid, $pin) {
    if (!pinOk($pin)) return;
    userUpd($uid, function (&$u) use ($pin) { $u['pinEnc'] = encPw($pin); });
}
// Возвращает '' при успехе или текст ошибки
function sendMail($to, $subj, $body) {
    $c = g(site(), 'smtp', array());
    $host = trim((string)g($c, 'host', ''));
    $sec = (string)g($c, 'sec', 'ssl');
    $from = trim((string)g($c, 'from', ''));
    if ($from === '') $from = trim((string)g($c, 'user', ''));
    if ($from === '') $from = 'noreply@' . preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST']);
    $name = (string)g($c, 'name', '');
    $enc = function ($s) { return '=?UTF-8?B?' . base64_encode($s) . '?='; };
    $fromH = ($name !== '' ? $enc($name) . ' ' : '') . '<' . $from . '>';
    $msg = chunk_split(base64_encode(str_replace("\n", "\r\n", str_replace("\r\n", "\n", (string)$body))));
    $mime = "MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n";
    if ($host === '') {
        $ok = @mail($to, $enc($subj), $msg, 'From: ' . $fromH . "\r\n" . rtrim($mime));
        return $ok ? '' : 'Почта не отправлена: заполните SMTP в кабинете admin';
    }
    $port = (int)g($c, 'port', 0);
    if ($port <= 0) $port = $sec === 'ssl' ? 465 : 587;
    $dom = strpos($from, '@') !== false ? substr($from, strpos($from, '@') + 1) : 'localhost';
    $hdr = 'Date: ' . date('r') . "\r\nFrom: " . $fromH . "\r\nTo: <" . $to . ">\r\nSubject: " . $enc($subj)
         . "\r\nMessage-ID: <" . rnd() . '@' . $dom . ">\r\n" . $mime;
    $ctx = stream_context_create(array('ssl' => array('verify_peer' => true, 'verify_peer_name' => true)));
    $fp = @stream_socket_client(($sec === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port, $en, $es, 20, STREAM_CLIENT_CONNECT, $ctx);
    if (!$fp) return 'Нет соединения с SMTP-сервером: ' . $es;
    stream_set_timeout($fp, 20);
    $rd = function () use ($fp) {
        $r = '';
        while (($l = fgets($fp, 1024)) !== false) { $r .= $l; if (strlen($l) < 4 || $l[3] === ' ') break; }
        return $r;
    };
    $cmd = function ($line, $codes) use ($fp, $rd) {
        if ($line !== null) fwrite($fp, $line . "\r\n");
        $r = $rd();
        if (!in_array((int)substr($r, 0, 3), $codes)) throw new Exception(trim($r) !== '' ? trim($r) : 'сервер не ответил');
        return $r;
    };
    try {
        $cmd(null, array(220));
        $ehlo = 'EHLO ' . (isset($_SERVER['SERVER_NAME']) ? $_SERVER['SERVER_NAME'] : 'localhost');
        $cmd($ehlo, array(250));
        if ($sec === 'tls') {
            $cmd('STARTTLS', array(220));
            if (!stream_socket_enable_crypto($fp, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) throw new Exception('не удалось включить TLS');
            $cmd($ehlo, array(250));
        }
        if ((string)g($c, 'user', '') !== '') {
            $cmd('AUTH LOGIN', array(334));
            $cmd(base64_encode((string)$c['user']), array(334));
            $cmd(base64_encode((string)g($c, 'pass', '')), array(235));
        }
        $cmd('MAIL FROM:<' . $from . '>', array(250));
        $cmd('RCPT TO:<' . $to . '>', array(250, 251));
        $cmd('DATA', array(354));
        $cmd($hdr . "\r\n" . $msg . "\r\n.", array(250));
        @fwrite($fp, "QUIT\r\n");
        fclose($fp);
        return '';
    } catch (Exception $e) {
        @fclose($fp);
        return 'Ошибка SMTP: ' . $e->getMessage();
    }
}

// ---------- документы ----------
function pagePath($id) {
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string)$id)) out(array('error' => 'bad id'), 400);
    static $pc = array();
    if (isset($pc[$id]) && is_file($pc[$id])) return $pc[$id];
    $uid = (int)$GLOBALS['UID'];
    if ($uid > 0) { $mine = pagesDirOf($uid) . '/' . $id . '.json'; if (is_file($mine)) return $pc[$id] = $mine; }
    foreach ((array)glob(USERS_DIR . '/*/documents/' . $id . '.json') as $f) return $pc[$id] = $f;
    return pagesDirOf($uid > 0 ? $uid : DEF_OWNER) . '/' . $id . '.json';   // новый документ — в папку текущего пользователя
}
function pageOwner($d) { return (int)g($d, 'owner', DEF_OWNER); }
function pageShareList($d) {
    $r = array();
    foreach ((array)g($d, 'share', array()) as $s) {
        if (!is_array($s)) continue;
        $uid = (int)g($s, 'uid', 0);
        if ($uid < 1) continue;
        $r[] = array('uid' => $uid, 'edit' => !empty($s['edit']));
    }
    return $r;
}
/** owner | edit | view | none */
function pageAccess($id, $d = null) {
    $uid = (int)$GLOBALS['UID'];
    if ($uid < 1) return 'none';
    if ($d === null) {
        $p = pagePath($id);
        if (!is_file($p)) return 'none';
        $d = json_decode(file_get_contents($p), true);
    }
    if (!is_array($d)) return 'none';
    if (pageOwner($d) === $uid) return 'owner';
    foreach (pageShareList($d) as $s) {
        if ($s['uid'] === $uid) return $s['edit'] ? 'edit' : 'view';
    }
    return 'none';
}
function canEditAccess($acc) { return $acc === 'owner' || $acc === 'edit'; }
function canViewAccess($acc) { return $acc === 'owner' || $acc === 'edit' || $acc === 'view'; }
// Путь при праве просмотра/редактирования; иначе 404
function accessPath($id, $needEdit = false) {
    $p = pagePath($id);
    if (!is_file($p)) out(array('error' => 'not found'), 404);
    $d = json_decode(file_get_contents($p), true);
    $acc = pageAccess($id, $d);
    if ($needEdit && !canEditAccess($acc)) out(array('error' => 'forbidden', 'canEdit' => false), 403);
    if (!$needEdit && !canViewAccess($acc)) out(array('error' => 'not found'), 404);
    return $p;
}
/** @deprecated use accessPath — совместимость вызовов */
function ownPath($id) { return accessPath($id, true); }
function cmpUpd($x, $y) { return $y['updated'] - $x['updated']; }
function okImg($n) { return preg_match('/^[a-z0-9_]+\.(jpg|png|gif|webp)$/', (string)$n); }
/* fix50: вложения-файлы в строках (uploads/f_*) */
function okAtt($n) { return preg_match('/^f_[0-9]{8}_[0-9]{6}_[a-f0-9]{12}\.[a-z0-9]{1,8}$/', (string)$n); }
function usedAtts($except) {
    $u = array();
    foreach (allPageFiles() as $f) {
        if (basename($f, '.json') === $except) continue;
        $d = json_decode(file_get_contents($f), true);
        foreach ((array)g($d, 'items', array()) as $it) {
            $a = g($it, 'at', null);
            $n = is_array($a) ? (string)g($a, 'n', '') : '';
            if ($n !== '') $u[$n] = 1;
        }
    }
    return $u;
}
define('DOCLOCK_DIR', DATA_DIR . '/doclocks');
define('DOCLOCK_TTL', 90);
function docLockPath($id) {
    if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', (string)$id)) return '';
    if (!is_dir(DOCLOCK_DIR)) @mkdir(DOCLOCK_DIR, 0755, true);
    return DOCLOCK_DIR . '/' . $id . '.json';
}
function docLockRead($id) {
    $f = docLockPath($id);
    if ($f === '' || !is_file($f)) return null;
    $d = json_decode(@file_get_contents($f), true);
    if (!is_array($d) || (int)g($d, 'uid', 0) < 1) return null;
    if (time() - (int)g($d, 't', 0) > DOCLOCK_TTL) {
        @unlink($f);
        return null;
    }
    return $d;
}
function docLockClaim($id, $force = false) {
    $uid = (int)$GLOBALS['UID'];
    $nick = isset($GLOBALS['ME']['nick']) ? (string)$GLOBALS['ME']['nick'] : '';
    $cur = docLockRead($id);
    if ($cur && (int)$cur['uid'] !== $uid && !$force) return $cur;
    $f = docLockPath($id);
    if ($f === '') return null;
    $d = array('uid' => $uid, 'nick' => $nick, 't' => time());
    @file_put_contents($f, jenc($d), LOCK_EX);
    return null;
}
function docLockTouch($id) {
    $uid = (int)$GLOBALS['UID'];
    $cur = docLockRead($id);
    if (!$cur || (int)$cur['uid'] !== $uid) return false;
    $f = docLockPath($id);
    $cur['t'] = time();
    if (isset($GLOBALS['ME']['nick'])) $cur['nick'] = (string)$GLOBALS['ME']['nick'];
    @file_put_contents($f, jenc($cur), LOCK_EX);
    return true;
}
function docLockRelease($id) {
    $uid = (int)$GLOBALS['UID'];
    $f = docLockPath($id);
    if ($f === '' || !is_file($f)) return;
    $d = json_decode(@file_get_contents($f), true);
    if (is_array($d) && (int)g($d, 'uid', 0) === $uid) @unlink($f);
}
/* fix55: снять все блокировки пользователя (выход из редактора на страницу ПИН-кода, выход из аккаунта) */
function docLockReleaseAll() {
    $uid = (int)$GLOBALS['UID'];
    if ($uid < 1 || !is_dir(DOCLOCK_DIR)) return;
    foreach ((array)glob(DOCLOCK_DIR . '/*.json') as $f) {
        $d = json_decode(@file_get_contents($f), true);
        if (is_array($d) && (int)g($d, 'uid', 0) === $uid) @unlink($f);
    }
}
function openedByMeta($id) {
    $L = docLockRead($id);
    if (!$L) return null;
    if ((int)$L['uid'] === (int)$GLOBALS['UID']) return null;
    return array('uid' => (int)$L['uid'], 'nick' => (string)g($L, 'nick', ''));
}
function ownerNickOf($d) {
    $u = userById(pageOwner($d));
    return $u ? (string)$u['nick'] : '';
}
function normalizeShareIn($list) {
    $r = array(); $seen = array();
    foreach ((array)$list as $s) {
        if (!is_array($s)) continue;
        $uid = (int)g($s, 'uid', 0);
        if ($uid < 1 || $uid === (int)$GLOBALS['UID'] || isset($seen[$uid])) continue;
        if (!userById($uid)) continue;
        $seen[$uid] = 1;
        $r[] = array('uid' => $uid, 'edit' => !empty($s['edit']));
    }
    return $r;
}
function sharePublicList($share) {
    $r = array();
    foreach ($share as $s) {
        $u = userById($s['uid']);
        if (!$u || !empty($u['off'])) continue;
        $r[] = array(
            'uid' => $s['uid'],
            'nick' => (string)$u['nick'],
            'email' => (string)$u['email'],
            'edit' => !empty($s['edit']),
        );
    }
    return $r;
}
function cleanHtml($s) {
    $s = (string)$s;
    // font/span color → <span data-c="#rrggbb">
    $s = preg_replace_callback('/<font\b[^>]*\bcolor\s*=\s*["\']?(#[0-9a-fA-F]{6}|#[0-9a-fA-F]{3})["\']?[^>]*>/i', function ($m) {
        $c = strtoupper($m[1]);
        if (strlen($c) === 4) $c = '#' . $c[1] . $c[1] . $c[2] . $c[2] . $c[3] . $c[3];
        return '<span data-c="' . $c . '">';
    }, $s);
    $s = preg_replace('/<\/font>/i', '</span>', $s);
    $s = preg_replace_callback('/<span\b([^>]*)style\s*=\s*["\'][^"\']*color\s*:\s*(#[0-9a-fA-F]{6}|#[0-9a-fA-F]{3})\b[^"\']*["\']([^>]*)>/i', function ($m) {
        $c = strtoupper($m[2]);
        if (strlen($c) === 4) $c = '#' . $c[1] . $c[1] . $c[2] . $c[2] . $c[3] . $c[3];
        return '<span data-c="' . $c . '">';
    }, $s);
    $s = strip_tags($s, '<b><i><u><s><strike><br><a><span>');
    return preg_replace_callback('/<(\/?)(b|i|u|s|strike|br|a|span)\b([^>]*)>/i', function ($m) {
        $t = strtolower($m[2]);
        if ($t === 'a') {
            if ($m[1] === '/') return '</a>';
            return preg_match('/data-d="([A-Za-z0-9_-]{1,64})"/', $m[3], $x) ? '<a data-d="' . $x[1] . '">' : '';
        }
        if ($t === 'span') {
            if ($m[1] === '/') return '</span>';
            return preg_match('/data-c="(#[0-9a-fA-F]{6})"/i', $m[3], $x) ? '<span data-c="' . strtoupper($x[1]) . '">' : '';
        }
        return '<' . $m[1] . $t . '>';
    }, $s);
}
function catFile() { return userFile((int)$GLOBALS['UID'], 'categories.json'); }
function catList() { $c = json_decode(@file_get_contents(catFile()), true); return is_array($c) ? $c : array(); }
function catIds() { $r = array(); foreach (catList() as $c) $r[] = $c['id']; return $r; }
// страница «Вид»: секции с документом, цветом, примечанием и напоминанием — у каждого пользователя свои
function boardFile() { return userFile((int)$GLOBALS['UID'], 'board.json'); }
function boardList() { $d = rdj(boardFile()); return (isset($d['tiles']) && is_array($d['tiles'])) ? $d['tiles'] : array(); }
function writePage($p, $d, $mt = null) {
    usersGuard(); ensureDir(dirname($p));
    // Не перезаписывать владельца при сохранении shared-edit
    if (is_file($p)) {
        $old = json_decode(@file_get_contents($p), true);
        if (is_array($old) && isset($old['owner'])) $d['owner'] = (int)$old['owner'];
        elseif (!isset($d['owner'])) $d['owner'] = $GLOBALS['UID'];
    } else {
        if (!isset($d['owner'])) $d['owner'] = $GLOBALS['UID'];
    }
    if (isset($d['share'])) $d['share'] = pageShareList($d);
    $ok = file_put_contents($p, jenc($d), LOCK_EX);
    if ($mt) @touch($p, $mt);
    return $ok !== false;
}
function myPages() {
    $r = array();
    $uid = (int)$GLOBALS['UID'];
    foreach (myPageFiles() as $f) {
        $d = json_decode(file_get_contents($f), true);
        if (is_array($d) && pageOwner($d) === $uid) $r[$f] = $d;
    }
    return $r;
}
/** Свои + shared страницы: path => data */
function accessiblePages() {
    $r = array();
    foreach (allPageFiles() as $f) {
        $d = json_decode(file_get_contents($f), true);
        if (!is_array($d)) continue;
        $acc = pageAccess(basename($f, '.json'), $d);
        if (canViewAccess($acc)) $r[$f] = $d;
    }
    return $r;
}
function usedImgs($except) {
    $u = array();
    foreach (allPageFiles() as $f) {
        if (basename($f, '.json') === $except) continue;
        $d = json_decode(file_get_contents($f), true);
        foreach ((array)g($d, 'items', array()) as $it) { $n = g($it, 'img', ''); if ($n) $u[$n] = 1; }
    }
    return $u;
}

// ---------- окна редактора: ПИН-код запрашивается при каждом открытии редактора ----------
// Каждый вход по ПИН-коду создаёт «окно» (view) и делает его активным. Остальные окна этого пользователя
// становятся неактивными: они сохраняют изменения и переходят на страницу ввода ПИН-кода.
function viewsDef() { return array('active' => '', 'views' => array(), 'tickets' => array()); }
function viewsTx($fn) {
    $fp = @fopen($GLOBALS['VIEWS_FILE'], 'c+');
    if (!$fp) { $d = viewsDef(); return $fn($d); }
    flock($fp, LOCK_EX);
    $d = json_decode(stream_get_contents($fp), true);
    if (!is_array($d)) $d = array();
    $d += viewsDef();
    foreach (array('views', 'tickets') as $k) if (!is_array($d[$k])) $d[$k] = array();
    $res = $fn($d);
    ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($d)); fflush($fp);
    flock($fp, LOCK_UN); fclose($fp);
    return $res;
}
function vent($e) { return is_array($e) ? $e + array('t' => 0, 'r' => 0) : array('t' => (int)$e, 'r' => 0); }
function viewNew() {
    return viewsTx(function (&$d) {
        $now = time(); $id = rnd(); $wait = array();
        foreach ($d['views'] as $k => $e) {
            $e = vent($e);
            if ($now - $e['t'] > 86400 || ($e['r'] && $now - $e['t'] > 3600)) { unset($d['views'][$k]); continue; }
            if (!$e['r'] && $now - $e['t'] <= 20) $wait[] = $k;
        }
        $d['views'][$id] = array('t' => $now, 'r' => 0, 'wait' => $wait, 'total' => count($wait));
        $d['active'] = $id;
        return $id;
    });
}
// 0 — недействительно, 1 — действительно, но не активно (открыт другой редактор), 2 — активно
function viewCheck($v) {
    return viewsTx(function (&$d) use ($v) {
        $now = time();
        if (!isset($d['views'][$v])) return 0;
        $e = vent($d['views'][$v]);
        if ($now - $e['t'] > 86400) return 0;
        if ($now - $e['t'] >= 2) { $e['t'] = $now; $d['views'][$v] = $e; }
        return $d['active'] === $v ? 2 : 1;
    });
}
function viewRelease($v) {
    viewsTx(function (&$d) use ($v) {
        if (isset($d['views'][$v])) { $e = vent($d['views'][$v]); $e['r'] = 1; $d['views'][$v] = $e; }
    });
}
function viewSync($v) {
    return viewsTx(function (&$d) use ($v) {
        $me = isset($d['views'][$v]) ? vent($d['views'][$v]) : array();
        $w = (isset($me['wait']) && is_array($me['wait'])) ? $me['wait'] : array();
        $left = 0; $now = time();
        foreach ($w as $wid) {
            if (!isset($d['views'][$wid])) continue;
            $e = vent($d['views'][$wid]);
            if (!$e['r'] && $now - $e['t'] <= 20) $left++;
        }
        return array('ok' => true, 'total' => (int)g($me, 'total', 0), 'left' => $left);
    });
}

// ---------- экспорт в Word (.docx) ----------
function xe($s) { return htmlspecialchars((string)$s, ENT_QUOTES | ENT_XML1, 'UTF-8'); }
function zipStore($files) {
    $out = ''; $cd = ''; $n = 0;
    foreach ($files as $name => $data) {
        $crc = crc32($data); $len = strlen($data); $off = strlen($out); $nl = strlen($name);
        $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0x0800, 0, 0, 0x21, $crc, $len, $len, $nl, 0) . $name . $data;
        $cd .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0x0800, 0, 0, 0x21, $crc, $len, $len, $nl, 0, 0, 0, 0, 0, $off) . $name;
        $n++;
    }
    return $out . $cd . pack('VvvvvVVv', 0x06054b50, 0, 0, $n, $n, strlen($cd), strlen($out), 0);
}
function docxRpr($rp, $st) {
    $r = '<w:rPr>';
    if ($rp['font'] !== '') $r .= '<w:rFonts w:ascii="' . $rp['font'] . '" w:hAnsi="' . $rp['font'] . '" w:eastAsia="' . $rp['font'] . '" w:cs="' . $rp['font'] . '"/>';
    if (!empty($st['b'])) $r .= '<w:b/>';
    if (!empty($st['i'])) $r .= '<w:i/>';
    if (!empty($st['s'])) $r .= '<w:strike/>';
    $col = !empty($st['a']) ? '2563EB' : $rp['col'];
    if ($col !== '') $r .= '<w:color w:val="' . $col . '"/>';
    $r .= '<w:sz w:val="' . $rp['sz'] . '"/><w:szCs w:val="' . $rp['sz'] . '"/>';
    if (!empty($st['u']) || !empty($st['a'])) $r .= '<w:u w:val="single"/>';
    return $r . '</w:rPr>';
}
function docxRuns($html, $rp) {
    $out = ''; $st = array('b' => 0, 'i' => 0, 'u' => 0, 's' => 0, 'a' => 0);
    $colStack = array();
    foreach (preg_split('/(<[^>]*>)/', (string)$html, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) as $p) {
        if ($p[0] === '<') {
            if (!preg_match('/^<(\/?)\s*([a-z]+)/i', $p, $m)) continue;
            $t = strtolower($m[2]);
            if ($t === 'strike') $t = 's';
            if ($t === 'br') { $out .= '<w:r><w:br/></w:r>'; continue; }
            if ($t === 'span') {
                if ($m[1] === '/') { array_pop($colStack); continue; }
                if (preg_match('/data-c="(#[0-9a-fA-F]{6})"/i', $p, $cm)) $colStack[] = strtoupper(substr($cm[1], 1));
                continue;
            }
            if (isset($st[$t])) $st[$t] = max(0, $st[$t] + ($m[1] === '/' ? -1 : 1));
            continue;
        }
        $txt = html_entity_decode($p, ENT_QUOTES, 'UTF-8');
        if ($txt !== '') {
            $rp2 = $rp;
            if ($colStack) $rp2['col'] = end($colStack);
            $out .= '<w:r>' . docxRpr($rp2, $st) . '<w:t xml:space="preserve">' . xe($txt) . '</w:t></w:r>';
        }
    }
    return $out;
}
function docxImg($name, &$media, &$rels, $maxPx, $wantPx) {
    $f = okImg($name) ? upFind($name) : '';
    if ($f === '') return '';
    $inf = @getimagesize($f);
    if (!$inf || $inf[0] < 1 || $inf[1] < 1) return '';
    $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    $data = file_get_contents($f);
    if ($ext === 'webp') {
        if (!function_exists('imagecreatefromwebp') || !($im = @imagecreatefromwebp($f))) return '';
        ob_start(); imagepng($im); $data = ob_get_clean(); imagedestroy($im); $ext = 'png';
    }
    if ($ext === 'jpg') $ext = 'jpeg';
    $n = count($media) + 1;
    $media['word/media/image' . $n . '.' . $ext] = $data;
    $rels[] = '<Relationship Id="rIdImg' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="media/image' . $n . '.' . $ext . '"/>';
    $w = min($wantPx > 0 ? $wantPx : $inf[0], max(40, $maxPx));
    $cx = (int)round($w * 9525); $cy = (int)round($w * $inf[1] / $inf[0] * 9525);
    return '<w:r><w:drawing><wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="' . $cx . '" cy="' . $cy . '"/>'
        . '<wp:docPr id="' . $n . '" name="Picture ' . $n . '"/><a:graphic><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
        . '<pic:pic><pic:nvPicPr><pic:cNvPr id="' . $n . '" name="image' . $n . '"/><pic:cNvPicPr/></pic:nvPicPr>'
        . '<pic:blipFill><a:blip r:embed="rIdImg' . $n . '"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
        . '<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="' . $cx . '" cy="' . $cy . '"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr>'
        . '</pic:pic></a:graphicData></a:graphic></wp:inline></w:drawing></w:r>';
}
function docxBuild($title, $items, $nums) {
    $FM = array('' => '', 'sans' => 'Segoe UI', 'serif' => 'Georgia', 'mono' => 'Courier New', 'arial' => 'Arial', 'times' => 'Times New Roman');
    $media = array(); $rels = array();
    $body = '<w:p><w:pPr><w:spacing w:after="240"/></w:pPr><w:r><w:rPr><w:b/><w:sz w:val="36"/><w:szCs w:val="36"/></w:rPr><w:t xml:space="preserve">' . xe($title) . '</w:t></w:r></w:p>';
    foreach ($items as $k => $it) {
        if (!is_array($it)) continue;
        $l = max(0, min(20, (int)g($it, 'l', 0)));
        $f = (string)g($it, 'f', '');
        $font = isset($FM[$f]) ? $FM[$f] : '';
        $s = (int)g($it, 's', 0);
        $sz = ($s >= 8 && $s <= 72) ? (int)round($s * 1.5) : 24;
        $col = preg_match('/^#([0-9a-fA-F]{6})$/', (string)g($it, 'col', ''), $m) ? strtoupper($m[1]) : '';
        $rp = array('font' => $font, 'sz' => $sz, 'col' => $col);
        $num = !empty($it['n']) ? '' : (string)g($nums, $k, '');
        $p = '<w:p><w:pPr><w:ind w:left="' . ($l * 390) . '"/></w:pPr>';
        if ($num !== '') $p .= '<w:r>' . docxRpr(array('font' => $font, 'sz' => $sz, 'col' => '2563EB'), array('b' => 1)) . '<w:t xml:space="preserve">' . xe($num) . ' </w:t></w:r>';
        $ip = (string)g($it, 'ip', 'below');
        $iw = (int)g($it, 'iw', 0);
        $img = (string)g($it, 'img', '') !== '' ? docxImg($it['img'], $media, $rels, 642 - 26 * $l, $iw > 0 ? $iw : ($ip === 'inline' ? 220 : 0)) : '';
        $txt = docxRuns(cleanHtml(g($it, 't', '')), $rp);
        $br = '<w:r><w:br/></w:r>';
        if ($img === '') $p .= $txt;
        elseif ($ip === 'above') $p .= $img . ($txt !== '' ? $br . $txt : '');
        elseif ($ip === 'inline') $p .= $img . '<w:r><w:t xml:space="preserve"> </w:t></w:r>' . $txt;
        else $p .= $txt . ($txt !== '' ? $br : '') . $img;
        $body .= $p . '</w:p>';
    }
    $W = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';
    $xml = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n";
    $doc = $xml . '<w:document xmlns:w="' . $W . '" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
        . ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"'
        . ' xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><w:body>' . $body
        . '<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="709" w:footer="709" w:gutter="0"/></w:sectPr></w:body></w:document>';
    $styles = $xml . '<w:styles xmlns:w="' . $W . '"><w:docDefaults><w:rPrDefault><w:rPr><w:rFonts w:ascii="Segoe UI" w:hAnsi="Segoe UI" w:eastAsia="Segoe UI" w:cs="Segoe UI"/>'
        . '<w:sz w:val="24"/><w:szCs w:val="24"/><w:lang w:val="ru-RU"/></w:rPr></w:rPrDefault><w:pPrDefault><w:pPr><w:spacing w:after="80" w:line="276" w:lineRule="auto"/></w:pPr></w:pPrDefault></w:docDefaults></w:styles>';
    $ct = $xml . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
        . '<Default Extension="jpeg" ContentType="image/jpeg"/><Default Extension="png" ContentType="image/png"/><Default Extension="gif" ContentType="image/gif"/>'
        . '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
        . '<Override PartName="/word/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.styles+xml"/></Types>';
    $R = 'http://schemas.openxmlformats.org/package/2006/relationships';
    $root = $xml . '<Relationships xmlns="' . $R . '"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>';
    $drel = $xml . '<Relationships xmlns="' . $R . '"><Relationship Id="rIdStyles" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>' . implode('', $rels) . '</Relationships>';
    return zipStore(array('[Content_Types].xml' => $ct, '_rels/.rels' => $root, 'word/document.xml' => $doc, 'word/styles.xml' => $styles, 'word/_rels/document.xml.rels' => $drel) + $media);
}

// ---------- общие части страниц входа, регистрации, ПИН-кода и кабинета ----------
function pubHead($title, $wide = false, $metrika = true) {
    $S = site();
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="' . h(lang()) . '"><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">'
       . '<title>' . h($title) . '</title><link rel="manifest" href="manifest.json">'
       . '<meta name="theme-color" content="#0f172a">'
       . '<meta name="mobile-web-app-capable" content="yes">'
       . '<meta name="apple-mobile-web-app-capable" content="yes">'
       . '<meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">'
       . '<meta name="apple-mobile-web-app-title" content="Editor-Ok">'
       . '<link rel="icon" href="' . h(favHref($S)) . '"><link rel="apple-touch-icon" href="icon-192.png">'
       . '<style>*{box-sizing:border-box}html{min-height:100%;background:#0f172a}body{min-height:100%;font:16px system-ui,-apple-system,Segoe UI,Roboto,sans-serif;background:linear-gradient(#0f172a 0,#0f172a env(safe-area-inset-top),#f4f5f7 env(safe-area-inset-top));color:#222;margin:0;display:flex;flex-direction:column;align-items:center;padding:env(safe-area-inset-top) 0 env(safe-area-inset-bottom);overscroll-behavior:none}'
       . '@media (display-mode:standalone),(display-mode:fullscreen){html,body{height:100%;overscroll-behavior:none}}'
       . '.wrap{width:min(94vw,' . ($wide ? '920px' : '400px') . ');margin:auto 0;padding:24px 0}'
       . '.wrap.wide{width:min(94vw,920px)}.wrap.wide>.card{width:min(100%,400px);margin-left:auto;margin-right:auto}'
       . '.card{background:#fff;padding:22px;border-radius:16px;box-shadow:0 2px 10px #0002;margin-bottom:14px}'
       . '.brand{text-align:center;margin-bottom:14px}.brand img{max-width:180px;max-height:96px}.brand .sl{color:#475569;margin-top:6px}'
       . 'h1{font-size:20px;margin:0 0 12px}h2{font-size:17px;margin:0 0 10px}'
       . '.f{display:block;width:100%;font:inherit;padding:11px;margin-top:10px;border:1px solid #bbb;border-radius:10px;background:#fff}'
       . '.btn{display:block;width:100%;font:inherit;padding:11px;margin-top:10px;border:1px solid #bbb;border-radius:10px;background:#fafafa;color:#222;cursor:pointer;text-align:center;text-decoration:none}'
       . '.btn.p{background:#2563eb;color:#fff;border-color:#1d4ed8}.btn.sm{display:inline-block;width:auto;padding:7px 12px;font-size:14px;margin:6px 6px 0 0}'
       . '.row2{display:flex;gap:8px}.row2 .btn{flex:1;font-size:14px}'
       . '.acts{display:flex;justify-content:center;flex-wrap:wrap;gap:8px;margin:12px 0 2px}'
       . '.b3d{display:inline-flex;align-items:center;gap:7px;height:30px;padding:0 5px 0 11px;border:0;border-radius:999px;color:#fff;font:700 11px/1 system-ui,sans-serif;letter-spacing:.02em;text-decoration:none;cursor:pointer;white-space:nowrap;'
       . 'box-shadow:inset 0 1px 0 rgba(255,255,255,.45),0 3px 0 rgba(0,0,0,.2),0 5px 10px rgba(0,0,0,.14)}'
       . '.b3d .b3di{width:20px;height:20px;border-radius:50%;background:rgba(255,255,255,.22);display:inline-flex;align-items:center;justify-content:center;flex:none}'
       . '.b3d .b3di svg{width:11px;height:11px;fill:#fff}'
       . '.b3d.reg{background:linear-gradient(#9a9a9a,#4a4a4a)}'
       . '.b3d.rec{background:linear-gradient(#5aa7ff,#1d4ed8)}'
       . '.b3d.in{display:flex;width:100%;height:auto;min-height:44px;margin-top:10px;padding:11px 8px 11px 16px;justify-content:center;font-size:16px;letter-spacing:.04em;background:linear-gradient(#3f3f3f,#111)}'
       . '.b3d.in .b3di{width:26px;height:26px}.b3d.in .b3di svg{width:14px;height:14px}'
       . '.b3d:active{transform:translateY(2px);box-shadow:inset 0 1px 0 rgba(255,255,255,.35),0 1px 0 rgba(0,0,0,.2),0 2px 6px rgba(0,0,0,.12)}'
       . '.e{color:#b91c1c;margin-top:10px;text-align:center;min-height:1.2em}.e[hidden]{display:none}.m{color:#15803d;margin-top:10px;text-align:center}.i{color:#64748b;font-size:13px;margin:0 0 10px}'
       . '.sec{background:#fff;border-radius:16px;padding:16px;box-shadow:0 1px 4px #0001;margin-bottom:14px;overflow:auto}'
       . '.copy{font-size:11px;color:#94a3b8;text-align:center;padding:10px 12px 14px}.copy a{color:#64748b}'
       . '.ov{position:fixed;inset:0;background:#0006;display:flex;align-items:center;justify-content:center;z-index:9}.ov[hidden]{display:none}.ov .card{width:min(92vw,380px)}'
       . appDlCss()
       . '</style>' . ($metrika ? metrikaHtml($S) : '') . '</head><body>';
}
function pubFoot() {
    echo appDlHtml()
       . appDlJs()
       . '<script>if("serviceWorker" in navigator)navigator.serviceWorker.register("sw.js").catch(function(){});</script>'
       . '</body></html>';
    exit;
}
function brandHtml() {
    $S = site();
    $logo = assetUrl($S, 'logo');
    return '<div class="brand"><img src="' . h($logo !== '' ? $logo : 'icon-192.png') . '" alt="Editor-Ok">'
         . ((string)$S['slogan'] !== '' ? '<div class="sl">' . h($S['slogan']) . '</div>' : '') . '</div>';
}
function loginPage($err = '', $msg = '', $login = '') {
    $S = site();
    pubHead('Editor-Ok — вход');
    echo '<div class="wrap' . ((string)$S['loginHtml'] !== '' ? ' wide' : '') . '"><div class="card">' . brandHtml()
       . '<form method="post" action="index.php"><input type="hidden" name="act" value="login">'
       . '<input class="f" name="login" placeholder="Ник или почта" autocomplete="username" value="' . h($login) . '" required>'
       . '<input class="f" type="password" name="password" placeholder="Пароль" autocomplete="current-password" required>'
       . ($err !== '' ? '<div class="e">' . h($err) . '</div>' : '') . ($msg !== '' ? '<div class="m">' . h($msg) . '</div>' : '')
       . '<div class="acts"><a class="b3d reg" href="index.php?p=reg">Регистрация<span class="b3di"><svg viewBox="0 0 24 24"><path d="M12 12a4 4 0 1 0-4-4 4 4 0 0 0 4 4zm0 2c-3.3 0-8 1.7-8 4v1h10.2a6 6 0 0 1-.2-1.5A5.9 5.9 0 0 1 16 15.1C14.9 14.4 13.5 14 12 14zm7 1v2h-2v2h2v2h2v-2h2v-2h-2v-2z"/></svg></span></a>'
       . '<button class="b3d rec" type="button" id="rcOpen">Восстановление пароля<span class="b3di"><svg viewBox="0 0 24 24"><path d="M17 8h-1V6a4 4 0 0 0-8 0v2H7a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2zM9 6a3 3 0 0 1 6 0v2H9zm3 9.5A1.5 1.5 0 1 1 13.5 14 1.5 1.5 0 0 1 12 15.5z"/></svg></span></button></div>'
       . '<button class="b3d in" type="submit">Вход<span class="b3di"><svg viewBox="0 0 24 24"><path d="M17 8h-1V6a4 4 0 0 0-7.8-1.2l1.6 1.2A2 2 0 0 1 16 6v2H7a2 2 0 0 0-2 2v8a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-8a2 2 0 0 0-2-2zm-5 7.5A1.5 1.5 0 1 1 13.5 14 1.5 1.5 0 0 1 12 15.5z"/></svg></span></button></form></div>'
       . ((string)$S['loginHtml'] !== '' ? '<div class="sec">' . $S['loginHtml'] . '</div>' : '')
       . '</div>'
       . '<div class="ov" id="rc" hidden><form class="card" method="post" action="index.php"><input type="hidden" name="act" value="recover">'
       . '<h2>Восстановление пароля</h2><div class="i">Данные для входа будут отправлены на почту аккаунта.</div>'
       . '<input class="f" name="login" placeholder="Ник или почта" required>'
       . '<div class="row2"><button class="btn" type="button" id="rcClose">Отмена</button><button class="btn p" type="submit">OK</button></div></form></div>'
       . '<script>var rc=document.getElementById("rc");document.getElementById("rcOpen").onclick=function(){rc.hidden=false;rc.querySelector("input[name=login]").focus()};'
       . 'document.getElementById("rcClose").onclick=function(){rc.hidden=true};rc.onclick=function(e){if(e.target===rc)rc.hidden=true};'
       . 'try{localStorage.setItem("lists_lang","ru")}catch(e){}'
       . 'if(window.caches)caches.keys().then(function(k){k.forEach(function(n){caches.delete(n)})});</script>';
    pubFoot();
}
function regPage($err = '', $v = array()) {
    $S = site();
    pubHead('Editor-Ok — регистрация');
    echo '<div class="wrap"><div class="card">' . brandHtml() . '<h1>Регистрация</h1>'
       . '<form method="post" action="index.php?p=reg"><input type="hidden" name="act" value="register">'
       . '<input class="f" name="nick" placeholder="Ник (минимум 3 символа)" minlength="3" maxlength="32" autocomplete="username" value="' . h(g($v, 'nick', '')) . '" required>'
       . '<input class="f" type="email" name="email" placeholder="Почта" autocomplete="email" value="' . h(g($v, 'email', '')) . '" required>'
       . '<input class="f" type="password" name="password" placeholder="Пароль (минимум 3 символа)" minlength="3" autocomplete="new-password" required>'
       . ($err !== '' ? '<div class="e">' . h($err) . '</div>' : '')
       . '<button class="btn p" type="submit">Зарегистрироваться</button><a class="btn" href="index.php">Уже есть аккаунт — вход</a></form></div>'
       . ((string)$S['regHtml'] !== '' ? '<div class="sec">' . $S['regHtml'] . '</div>' : '')
       . '</div>';
    pubFoot();
}
/* fix57: версия приложения на странице ввода ПИН-кода (последняя опубликованная сборка) */
function pinVerHtml() {
    $L = apkLatest();
    if (!$L || (string)g($L, 'vn', '') === '') return '';
    return '<div class="card" style="text-align:center;color:#64748b;font-size:13px;margin-top:10px">Версия приложения: <b>' . h((string)$L['vn']) . '</b>'
        . ((int)g($L, 'vc', 0) > 0 ? ' (' . (int)$L['vc'] . ')' : '') . '</div>';
}
function pinPage($ME, $err = '') {
    pubHead('Editor-Ok — ПИН');
    $info = '';
    if (isset($_GET['k'])) $info = $_GET['k'] === '2'
        ? '<div class="i">Выполнен автоматический выход. Документы сохранены.</div>'
        : '<div class="i">Редактор открыт в другом окне. Изменения в этом окне сохранены.</div>';
    $pinPh = 'ПИН-код';
    $pinErr = 'ПИН-код — от 3 до 8 цифр';
    $enter = 'Войти';
    $acc = 'Аккаунт:';
    $logout = 'Выйти из аккаунта';
    echo '<style>.dots{min-height:48px;text-align:center;font-size:32px;letter-spacing:10px;font-weight:700;border:1px solid #bbb;border-radius:12px;padding:4px 8px;background:#f8fafc}'
       . '.dots:empty::before{content:"' . h($pinPh) . '";color:#94a3b8;letter-spacing:0;font-size:16px;font-weight:500;line-height:40px}'
       . '.pad{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-top:12px}'
       . '.pad button{height:56px;font:600 22px system-ui,sans-serif;border:1px solid #bbb;border-radius:12px;background:#fafafa;cursor:pointer}'
       . '.pad button:active{background:#dbe5ff}.pad .go{grid-column:1 / -1;background:#2563eb;color:#fff;border-color:#1d4ed8;font-size:16px;height:48px}'
       . '.who{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-top:14px;color:#475569;font-size:14px}.who form{margin:0}.who .btn{margin:0}</style>'
       . '<div class="wrap"><form class="card" method="post" action="index.php" id="f" autocomplete="off"><h1>Editor-Ok</h1>' . $info
       . '<div class="dots" id="show"></div>'
       . '<div class="e" id="err"' . ($err !== '' ? '>' . h($err) : ' hidden>') . '</div>'
       . '<input type="hidden" name="pin" id="pin" value=""><div class="pad" id="pad"></div></form>'
       . '<div class="card who"><span>' . h($acc) . ' <b>' . h($ME['nick']) . '</b></span>'
       . '<form method="post" action="index.php"><input type="hidden" name="act" value="logout">'
       . '<button class="btn sm" type="submit">' . h($logout) . '</button></form></div>' . pinVerHtml() . '</div>'
       . '<script>var pin="",PIN_ERR=' . jsOut($pinErr) . ',PIN_GO=' . jsOut($enter) . ';'
       . 'try{localStorage.setItem("lists_lang","ru")}catch(e){}'
       . 'function draw(){document.getElementById("show").textContent=pin.replace(/./g,"*")}'
       . 'function setErr(t){var e=document.getElementById("err");e.hidden=!t;e.textContent=t||""}'
       . 'function add(d){if(pin.length>=8)return;pin+=d;setErr("");draw();if(pin.length===4)go()}'
       . 'function bs(){pin=pin.slice(0,-1);draw()}'
       . 'function go(){if(!/^\\d{3,8}$/.test(pin)){setErr(PIN_ERR);return}document.getElementById("pin").value=pin;document.getElementById("f").submit()}'
       . 'var pad=document.getElementById("pad");'
       . '"123456789".split("").forEach(function(d){var b=document.createElement("button");b.type="button";b.textContent=d;b.onclick=function(){add(d)};pad.appendChild(b)});'
       . '[["C",function(){pin="";setErr("");draw()}],["0",function(){add("0")}],["\\u232b",bs]].forEach(function(x){var b=document.createElement("button");b.type="button";b.textContent=x[0];b.onclick=x[1];pad.appendChild(b)});'
       . 'var ok=document.createElement("button");ok.type="button";ok.className="go";ok.textContent=PIN_GO;ok.onclick=go;pad.appendChild(ok);'
       . 'document.addEventListener("keydown",function(e){if(/^[0-9]$/.test(e.key)){add(e.key);e.preventDefault()}else if(e.key==="Backspace"){bs();e.preventDefault()}else if(e.key==="Enter"){go();e.preventDefault()}});'
       . 'if(!/[?&]k=/.test(location.search)){try{localStorage.setItem("lists_kick",String(Date.now()))}catch(e){}}'
       . 'if(window.caches)caches.keys().then(function(k){k.forEach(function(n){caches.delete(n)})});</script>';
    pubFoot();
}
function adminPage($ME) {
    pubHead('Editor-Ok — кабинет admin', true, false);
?>
<style>
.ah{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}.ah form{margin:0}
.lb{display:block;margin-top:10px;font-size:14px;color:#475569}.lb .f{margin-top:4px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:0 12px}
.code{width:100%;min-height:160px;font:13px/1.45 ui-monospace,Menlo,Consolas,monospace;border:1px solid #bbb;border-radius:10px;padding:10px;margin-top:6px}
.ce{min-height:60px;border:1px solid #bbb;border-radius:10px;padding:10px;margin-top:6px;outline:none}.ce:focus{border-color:#2563eb}.ce a{color:#2563eb}
.tb{display:flex;gap:6px;flex-wrap:wrap}.tb button{font:inherit;font-size:14px;padding:5px 10px;border:1px solid #bbb;border-radius:8px;background:#fafafa;cursor:pointer}
.hint{font-size:13px;color:#64748b;margin:6px 0 0}.st{font-size:14px;margin-left:6px}.st.ok{color:#15803d}.st.bad{color:#b91c1c}
.prev{display:flex;align-items:center;gap:12px;min-height:60px}.prev img{max-width:160px;max-height:80px;border:1px dashed #cbd5e1;border-radius:8px;padding:4px}
.tw{overflow-x:auto}table{border-collapse:collapse;width:100%;font-size:14px}th,td{text-align:left;padding:7px 8px;border-bottom:1px solid #e2e8f0;white-space:nowrap}tr.off td{color:#94a3b8}
textarea.f{min-height:120px;font:14px/1.4 system-ui,sans-serif}
.ulist{display:flex;flex-direction:column;gap:6px;margin-top:8px;max-height:320px;overflow:auto}
.urow{display:flex;align-items:stretch;gap:8px;width:100%}
.urowm{flex:1;display:flex;align-items:flex-start;justify-content:space-between;gap:10px;text-align:left;padding:10px 12px;border:1px solid #e2e8f0;border-radius:10px;background:#f8fafc;cursor:pointer;font:inherit;color:#0f172a}
.urowm:hover{border-color:#93c5fd;background:#eff6ff}
.urow .ut{font-weight:600;font-size:14px;line-height:1.35}
.urow .ud{font-size:12px;color:#64748b;white-space:nowrap;flex:none}
.urow .urb{flex:none;align-self:center}
.uov{position:fixed;inset:0;background:#0006;display:flex;align-items:center;justify-content:center;z-index:50;padding:16px}
.uov[hidden]{display:none}
.ubox{background:#fff;width:min(92vw,560px);max-height:85vh;overflow:auto;border-radius:16px;padding:18px;box-shadow:0 10px 36px #0004}
.ubox h3{margin:0 0 6px;font-size:18px}.ubox .umt{font-size:13px;color:#64748b;margin:0 0 12px}
.ubox .ubody{font-size:15px;line-height:1.5;white-space:pre-wrap;color:#1e293b}
</style>
<div class="wrap">
<div class="card ah"><a class="btn sm" href="index.php">← В редактор</a><b>Кабинет admin</b>
<form method="post" action="index.php"><input type="hidden" name="act" value="logout"><button class="btn sm" type="submit">Выйти</button></form></div>

<div class="card"><h2>Логотип и слоган</h2>
<div class="prev"><img id="lgImg" alt="" hidden><span id="lgNone" class="hint">Логотип не загружен — на странице входа показывается значок редактора.</span></div>
<input type="file" id="lgFile" accept="image/*" hidden>
<button class="btn sm" id="lgPick">Загрузить логотип</button><button class="btn sm" id="lgDel">Убрать логотип</button><span class="st" id="lgSt"></span>
<label class="lb">Слоган под логотипом<input class="f" id="slogan" maxlength="200"></label>
<button class="btn p sm" id="slSave">Сохранить слоган</button><span class="st" id="slSt"></span></div>

<div class="card"><h2>Копирайт в подвале</h2>
<p class="hint">Текст подвала на сайте и на странице входа: шрифт, начертание и ссылки.</p>
<button class="btn p sm" id="cpOpen">Редактировать копирайт</button><span class="st" id="cpSt"></span>
<div id="cpPrev" class="ce" style="margin-top:10px;background:#f8fafc;min-height:36px;pointer-events:none"></div></div>

<div class="card"><h2>Иконка скачивания приложения</h2>
<p class="hint">Значок рядом с копирайтом в подвале. Открывает список APK.</p>
<div class="prev"><span id="aiPrev" style="display:inline-flex;align-items:center;justify-content:center;width:40px;height:40px;border:1px dashed #cbd5e1;border-radius:8px"></span>
<span class="hint" id="aiNone">Стандартная иконка APK</span></div>
<button class="btn sm" id="aiOpen">Изменить иконку</button><span class="st" id="aiSt"></span></div>

<div class="card"><h2>Яндекс Метрика</h2>
<p class="hint">Вставьте код счётчика целиком (вместе с тегами &lt;script&gt;). Он добавляется в &lt;head&gt; всех страниц, которые видят пользователи: вход, регистрация, ПИН-код и редактор. В кабинете admin и на странице правки инструкции счётчик не работает, чтобы не считать ваши заходы. Пустое поле — счётчика нет.</p>
<textarea id="metrika" class="code" spellcheck="false" placeholder="<!-- Yandex.Metrika counter -->&#10;<script type=&quot;text/javascript&quot;>…</script>"></textarea>
<button class="btn p sm" id="mtSave">Сохранить код</button><span class="st" id="mtSt"></span></div>

<div class="card"><h2>Инструкция</h2>
<p class="hint">Страница «Инструкция» из меню редактора. Кнопка откроет её в окне редактора: текст правится как обычный документ. Внизу окна — «Сохранить и выйти» и «Выйти без сохранения».</p>
<button class="btn p sm" id="guideEdit" onclick="location.href='index.php?guide=edit'">Редактировать страницу «Инструкция»</button></div>

<div class="card"><h2>Секция на странице входа</h2>
<p class="hint">Код HTML выводится под формой входа. Пустое поле — секция не показывается.</p>
<textarea id="loginHtml" class="code" spellcheck="false"></textarea>
<button class="btn p sm" id="liSave">Сохранить секцию</button><span class="st" id="liSt"></span></div>

<div class="card"><h2>Секция на странице регистрации</h2>
<p class="hint">Код HTML выводится отдельной секцией под формой регистрации.</p>
<textarea id="regHtml" class="code" spellcheck="false"></textarea>
<button class="btn p sm" id="rgSave">Сохранить секцию</button><span class="st" id="rgSt"></span></div>

<div class="card"><h2>SMTP</h2>
<div class="grid">
<label class="lb">Сервер<input class="f" id="sm_host" placeholder="smtp.example.ru"></label>
<label class="lb">Порт<input class="f" id="sm_port" type="number" min="1" max="65535"></label>
<label class="lb">Защита<select class="f" id="sm_sec"><option value="ssl">SSL (обычно порт 465)</option><option value="tls">STARTTLS (обычно порт 587)</option><option value="none">Без шифрования</option></select></label>
<label class="lb">Логин<input class="f" id="sm_user" autocomplete="off"></label>
<label class="lb">Пароль<input class="f" id="sm_pass" type="password" autocomplete="new-password"></label>
<label class="lb">Адрес отправителя<input class="f" id="sm_from" placeholder="по умолчанию — логин"></label>
<label class="lb">Имя отправителя<input class="f" id="sm_name"></label>
</div>
<p class="hint">Если сервер не указан, письма отправляются функцией mail() хостинга.</p>
<button class="btn p sm" id="smSave">Сохранить SMTP</button><span class="st" id="smSt"></span>
<label class="lb">Тестовое письмо<input class="f" id="tsTo" type="email" placeholder="адрес (по умолчанию почта admin)"></label>
<button class="btn sm" id="tsSend">Отправить тестовое письмо</button><span class="st" id="tsSt"></span></div>

<div class="card"><h2>Уведомления в Telegram</h2>
<p class="hint">Сайт будет писать вам в Telegram о новых посетителях и регистрациях: IP, регион IP, имя пользователя и откуда пришёл человек. Нужен бот: создайте его у @BotFather, вставьте токен, затем откройте своего бота в Telegram и нажмите «Start».</p>
<div class="grid">
<label class="lb">Токен бота<input class="f" id="tg_token" type="password" autocomplete="new-password"></label>
<label class="lb">Аккаунт Telegram (@имя или Chat ID)<input class="f" id="tg_chat" placeholder="@ваш_ник или 123456789" autocomplete="off"></label>
</div>
<label class="lb"><input type="checkbox" id="tg_on"> Уведомления включены</label>
<label class="lb"><input type="checkbox" id="tg_visit"> Новый посетитель — первый заход гостя на сайт (имени ещё нет, в сообщении «гость»)</label>
<label class="lb"><input type="checkbox" id="tg_reg"> Новая регистрация — с именем пользователя</label>
<p class="hint">Бот не может написать по одному @имени: ему нужен числовой Chat ID, он появляется после «Start». Впишите свой @ник и нажмите «Найти Chat ID» — число подставится само. Токен хранится на сервере в зашифрованном виде и в браузер не возвращается.</p>
<button class="btn p sm" id="tgSave">Сохранить</button> <button class="btn sm" id="tgFind">Найти Chat ID</button> <button class="btn sm" id="tgTest">Отправить тест</button><span class="st" id="tgSt"></span></div>

<div class="card"><h2>Тексты писем</h2>
<p class="hint">Подстановки: {id}, {nick}, {email}, {password}, {pin}, {pin_line}, {site}. {pin_line} — строка «ПИН-код…» только если ПИН включён.</p>
<label class="lb">Регистрация — тема<input class="f" id="ml_regSubj"></label>
<label class="lb">Регистрация — текст<textarea class="f" id="ml_regBody"></textarea></label>
<label class="lb">Восстановление пароля — тема<input class="f" id="ml_recSubj"></label>
<label class="lb">Восстановление пароля — текст<textarea class="f" id="ml_recBody"></textarea></label>
<button class="btn p sm" id="mlSave">Сохранить тексты</button><span class="st" id="mlSt"></span></div>

<div class="card"><h2>Пользователи</h2><div class="tw" id="users"></div>
<p class="hint">Отключённый пользователь не может войти, открытые им окна выходят из аккаунта.</p></div>

<div class="card"><h2>Фавикон</h2>
<div class="prev"><img id="fvImg" alt="" style="width:48px;height:48px;object-fit:contain"><span class="hint" id="fvNone">Стандартный значок редактора</span></div>
<input type="file" id="fvFile" accept="image/png,image/x-icon,image/vnd.microsoft.icon,image/jpeg,image/gif,image/webp" hidden>
<button class="btn sm" id="fvPick">Сменить фавикон</button><button class="btn sm" id="fvDel">Вернуть стандартный</button><span class="st" id="fvSt"></span></div>

<div class="card"><h2>Приложение Android без адресной строки</h2>
<p class="hint">Chrome прячет адресную строку только если на сайте есть файл Digital Asset Links и отпечаток совпадает с подписью APK. Пакет приложения: <code>site.kentok.lists</code>. Адрес файла: <a id="twaLink" href="https://editor-ok.kent-ok.site/.well-known/assetlinks.json" target="_blank" rel="noopener">/.well-known/assetlinks.json</a> в корне домена.</p>
<p class="hint" id="twaFile">Файл на домене: не записан</p>
<label class="lb">Пакет приложения (applicationId)<input class="f" id="twaPkg"></label>
<label class="lb">SHA-256 отпечатки подписи (по одному в строке — ключ загрузки и ключ Play App Signing)<textarea class="f" id="twaSha" placeholder="AA:BB:CC:… или aabbcc… без двоеточий" style="min-height:90px;font:13px ui-monospace,Menlo,Consolas,monospace"></textarea></label>
<button class="btn p sm" id="twaSave">Сохранить и записать assetlinks.json</button><span class="st" id="twaSt"></span>
<p class="hint">Отпечаток: Android Studio → Build → Generate Signed App Bundle / APK → после сборки Gradle, либо <code>gradlew signingReport</code>. Для публикации в Play добавьте отпечаток «App signing key certificate» из Play Console.</p></div>

<div class="card"><h2>Загрузка APK</h2>
<p class="hint">Загруженные файлы появляются у копирайта: иконка телефона открывает список для скачивания. Имя файла: <code>editor-ok_ДД.ММ.ГГ_ЧЧ.ММ.apk</code>. Приложение проверяет обновление при запуске по versionCode. Размер до 80 МБ.</p>
<label class="lb">Название в списке (дата и время сборки добавятся сами)<input class="f" id="apkName" placeholder="editor-ok" maxlength="80"></label>
<label class="lb">versionCode — из APK<input class="f" id="apkVc" type="number" readonly placeholder="определится из файла"></label>
<label class="lb">versionName — из APK<input class="f" id="apkVn" readonly placeholder="определится из файла" maxlength="32"></label>
<p class="hint">Версия читается из самого APK (манифест приложения), а дата и время в названии берутся из даты создания файла — вручную их вписывать не нужно. Достаточно при желании указать начало названия, например editor-ok. При загрузке более новой версии старые версии с сайта удаляются автоматически. Чтобы приложение предложило обновление, versionCode новой сборки должен быть больше, чем у установленной.</p>
<input type="file" id="apkFile" accept=".apk,application/vnd.android.package-archive" hidden>
<button class="btn sm" id="apkPick">Загрузить APK</button><span class="st" id="apkSt"></span>
<div class="tw" id="apkList"></div>
</div>

<div class="card"><h2>Обновления</h2>
<p class="hint">Журнал обновлений сайта и приложения. Нажмите строку, чтобы открыть описание. «Откатить» — восстановить предыдущую версию сайта из резервной копии или убрать APK этой версии приложения.</p>
<span class="st" id="chSt"></span>
<h3 style="font-size:15px;margin:14px 0 0">Сайт</h3>
<div class="ulist" id="chSite"></div>
<h3 style="font-size:15px;margin:18px 0 0">Приложение</h3>
<div class="ulist" id="chApp"></div>
</div>
</div>
<div class="uov" id="chOv" hidden>
  <div class="ubox" role="dialog" aria-modal="true">
    <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
      <h3 id="chTitle">Обновление</h3>
      <button type="button" class="btn sm" id="chX">✕</button>
    </div>
    <p class="umt" id="chDt"></p>
    <div class="ubody" id="chText"></div>
  </div>
</div>
<div class="uov" id="cpOv" hidden>
  <div class="ubox" role="dialog" aria-modal="true" style="width:min(94vw,640px)">
    <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
      <h3>Копирайт в подвале</h3>
      <button type="button" class="btn sm" id="cpX">✕</button>
    </div>
    <p class="hint">Выделите фрагмент, затем шрифт, начертание или ссылку.</p>
    <div class="tb" id="cpTb" style="margin-top:8px">
      <select id="cpFont" title="Шрифт" style="font:inherit;padding:5px 8px;border:1px solid #bbb;border-radius:8px">
        <option value="">Шрифт</option>
        <option value="Arial">Arial</option>
        <option value="Georgia">Georgia</option>
        <option value="Times New Roman">Times</option>
        <option value="Courier New">Courier</option>
        <option value="system-ui">Без засечек</option>
      </select>
      <select id="cpSize" title="Размер" style="font:inherit;padding:5px 8px;border:1px solid #bbb;border-radius:8px">
        <option value="">Размер</option>
        <option value="2">Маленький</option>
        <option value="3">Обычный</option>
        <option value="4">Крупнее</option>
        <option value="5">Большой</option>
      </select>
      <button type="button" data-c="bold"><b>Ж</b></button>
      <button type="button" data-c="italic"><i>К</i></button>
      <button type="button" data-c="underline"><u>Ч</u></button>
      <button type="button" data-c="strikeThrough"><s>З</s></button>
      <button type="button" id="cpLink">Ссылка</button>
      <button type="button" id="cpUnlink">Убрать ссылку</button>
    </div>
    <div id="copy" class="ce" contenteditable="true" style="min-height:90px;margin-top:10px"></div>
    <div style="display:flex;gap:8px;margin-top:14px;flex-wrap:wrap">
      <button type="button" class="btn p sm" id="cpSave">Сохранить</button>
      <button type="button" class="btn sm" id="cpCancel">Отмена</button>
      <span class="st" id="cpOvSt"></span>
    </div>
  </div>
</div>
<div class="uov" id="aiOv" hidden>
  <div class="ubox" role="dialog" aria-modal="true">
    <div style="display:flex;justify-content:space-between;gap:10px;align-items:flex-start">
      <h3>Иконка скачивания</h3>
      <button type="button" class="btn sm" id="aiX">✕</button>
    </div>
    <p class="hint">PNG, JPG, GIF, WEBP или ICO, до 5 МБ. Рекомендуется квадрат 64×64 или 128×128.</p>
    <div class="prev" style="margin:12px 0"><span id="aiPrevBig" style="display:inline-flex;align-items:center;justify-content:center;width:72px;height:72px;border:1px dashed #cbd5e1;border-radius:12px;background:#f8fafc"></span></div>
    <input type="file" id="aiFile" accept="image/png,image/jpeg,image/gif,image/webp,image/x-icon,image/vnd.microsoft.icon" hidden>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <button type="button" class="btn p sm" id="aiPick">Загрузить файл</button>
      <button type="button" class="btn sm" id="aiDel">Стандартная иконка</button>
      <button type="button" class="btn sm" id="aiClose">Закрыть</button>
      <span class="st" id="aiOvSt"></span>
    </div>
  </div>
</div>
<script>
const $=id=>document.getElementById(id);let D=null;
async function A(a,body,q){
  try{const r=await fetch('index.php?adm='+a+(q||''),{method:'POST',body:body instanceof FormData?body:JSON.stringify(body||{})});
    if(r.status===401){location.replace('index.php');return {error:'account'}}
    return await r.json()}catch(e){return {error:'Нет связи с сервером'}}
}
function st(id,r,t){const e=$(id);e.className='st '+(r&&r.ok?'ok':'bad');e.textContent=r&&r.ok?(t||'Сохранено'):((r&&r.error)||'Ошибка');clearTimeout(e._t);e._t=setTimeout(()=>{e.textContent=''},5000)}
function pic(img,none,url){img.hidden=!url;none.hidden=!!url;if(url)img.src=url}
async function load(){
  D=await A('get');if(D.error){alert(D.error);return}
  $('slogan').value=D.slogan;$('copy').innerHTML=D.copy;$('cpPrev').innerHTML=D.copy||'';$('loginHtml').value=D.loginHtml;$('regHtml').value=D.regHtml;$('metrika').value=D.metrika||'';
  pic($('lgImg'),$('lgNone'),D.logo);pic($('fvImg'),$('fvNone'),D.fav||'icon.svg');$('fvNone').hidden=!!D.fav;
  aiShow(D.appIcon||'');
  const s=D.smtp;['host','port','user','from','name'].forEach(k=>$('sm_'+k).value=s[k]||'');$('sm_sec').value=s.sec||'ssl';
  $('sm_pass').value='';$('sm_pass').placeholder=s.hasPass?'сохранён — оставьте пустым, чтобы не менять':'пароль почты';
  const tg=D.tg||{};$('tg_on').checked=!!tg.on;$('tg_chat').value=tg.chat||'';$('tg_visit').checked=tg.evVisit!==false;$('tg_reg').checked=tg.evReg!==false;/* fix54 */
  $('tg_token').value='';$('tg_token').placeholder=tg.hasToken?'сохранён — оставьте пустым, чтобы не менять':'123456789:AAH… (от @BotFather)';
  ['regSubj','regBody','recSubj','recBody'].forEach(k=>$('ml_'+k).value=D.mail[k]||'');
  const tw=D.twa||{};$('twaPkg').value=tw.pkg||'site.kentok.lists';$('twaSha').value=tw.sha||'';
  if(tw.url){$('twaLink').href=tw.url;$('twaLink').textContent=tw.url}
  $('twaFile').textContent=tw.file?'Файл на домене записан — проверьте, что открывается без редиректа.':'Файл на домене ещё не записан. Сохраните отпечаток SHA-256 после сборки приложения.';
  users();apkRows(D.apps||[]);chRows(D.changelog||{});
}
function chOpen(x){
  $('chTitle').textContent=x.title||'Обновление';
  $('chDt').textContent=x.dt||'';
  $('chText').textContent=x.text||'Описание недоступно.';
  $('chOv').hidden=false;
}
function chRows(ch){
  function fill(id,list,kind){
    const b=$(id);b.textContent='';
    if(!list||!list.length){b.innerHTML='<p class="hint">Пока нет записей.</p>';return}
    list.forEach(x=>{
      const row=document.createElement('div');row.className='urow';
      const btn=document.createElement('button');btn.type='button';btn.className='urowm';
      const t=document.createElement('div');t.className='ut';t.textContent=x.title||('№'+x.n);
      const d=document.createElement('div');d.className='ud';d.textContent=x.dt||'';
      btn.append(t,d);btn.onclick=()=>chOpen(x);
      const rb=document.createElement('button');rb.type='button';rb.className='btn sm urb';rb.textContent='Откатить';
      rb.onclick=async ev=>{
        ev.stopPropagation();
        const label=x.title||('№'+x.n);
        if(!confirm(kind==='site'
          ?('Откатить сайт к состоянию до «'+label+'»? index.php будет восстановлен из резервной копии.')
          :('Откатить приложение «'+label+'»? APK с versionCode '+x.n+' будет удалён.')))return;
        const r=await A('rollback',{kind:kind,id:x.id||'',n:x.n||0});
        st('chSt',r,'Откат выполнен');
        if(r.ok){if(r.apps)apkRows(r.apps);chRows(r.changelog||ch);if(kind==='site')setTimeout(()=>location.reload(),800)}
      };
      row.append(btn,rb);b.append(row);
    });
  }
  fill('chSite',ch.site||[],'site');fill('chApp',ch.app||[],'app');
}
$('chX').onclick=()=>{$('chOv').hidden=true};
$('chOv').onclick=e=>{if(e.target===$('chOv'))$('chOv').hidden=true};
document.addEventListener('keydown',e=>{if(e.key==='Escape'&&!$('chOv').hidden)$('chOv').hidden=true});
function users(){
  const b=$('users');b.textContent='';const t=document.createElement('table');
  t.innerHTML='<tr><th>ID</th><th>Ник</th><th>Почта</th><th>Роль</th><th>Создан</th><th>Статус</th><th></th></tr>';
  D.users.forEach(u=>{
    const tr=t.insertRow();if(u.off)tr.className='off';
    [u.id,u.nick,u.email,u.role,new Date(u.created*1000).toLocaleDateString('ru'),u.off?'отключён':'активен'].forEach(v=>{tr.insertCell().textContent=v});
    const c=tr.insertCell();if(u.id===D.me)return;
    const btn=document.createElement('button');btn.className='btn sm'+(u.off?' p':'');btn.textContent=u.off?'Включить':'Отключить';
    btn.onclick=async()=>{
      if(!u.off&&!confirm('Отключить пользователя «'+u.nick+'»? Он будет выведен из аккаунта.'))return;
      const r=await A('user',{id:u.id,off:!u.off});if(r.ok){u.off=!u.off;users()}else alert(r.error||'Ошибка');
    };
    c.append(btn);
  });
  b.append(t);
}
function up(kind,input,stId){input.onchange=async()=>{const f=input.files[0];input.value='';if(!f)return;const fd=new FormData();fd.append('f',f);const r=await A(kind,fd);st(stId,r,'Загружено');if(r.ok)load()}}
$('lgPick').onclick=()=>$('lgFile').click();up('logo',$('lgFile'),'lgSt');
$('lgDel').onclick=async()=>{const r=await A('logo',{},'&del=1');st('lgSt',r,'Логотип убран');if(r.ok)load()};
$('fvPick').onclick=()=>$('fvFile').click();up('fav',$('fvFile'),'fvSt');
$('fvDel').onclick=async()=>{const r=await A('fav',{},'&del=1');st('fvSt',r,'Стандартный значок');if(r.ok)load()};
$('slSave').onclick=async()=>st('slSt',await A('site',{slogan:$('slogan').value}));
function aiShow(url){
  const mk=u=>{
    if(u)return '<img src="'+u+'" alt="" style="width:100%;height:100%;object-fit:contain;padding:4px">';
    return <?= json_encode(appDlSvg(), JSON_UNESCAPED_UNICODE) ?>;
  };
  $('aiPrev').innerHTML=mk(url);$('aiPrevBig').innerHTML=mk(url);
  $('aiNone').hidden=!!url;
}
function cpOpen(){$('copy').innerHTML=D.copy||'';$('cpOvSt').textContent='';$('cpOv').hidden=false;$('copy').focus()}
function cpClose(){$('cpOv').hidden=true}
$('cpOpen').onclick=cpOpen;$('cpX').onclick=$('cpCancel').onclick=cpClose;
$('cpOv').onclick=e=>{if(e.target===$('cpOv'))cpClose()};
document.querySelectorAll('#cpTb button').forEach(b=>b.addEventListener('mousedown',e=>e.preventDefault()));
document.querySelectorAll('#cpTb [data-c]').forEach(b=>b.onclick=()=>{$('copy').focus();document.execCommand(b.dataset.c)});
$('cpFont').onchange=()=>{const v=$('cpFont').value;if(!v)return;$('copy').focus();document.execCommand('fontName',false,v);$('cpFont').value=''};
$('cpSize').onchange=()=>{const v=$('cpSize').value;if(!v)return;$('copy').focus();document.execCommand('fontSize',false,v);$('cpSize').value=''};
$('cpLink').onclick=()=>{
  const s=getSelection();if(!s.rangeCount||s.isCollapsed||!$('copy').contains(s.anchorNode))return alert('Выделите текст в копирайте');
  const u=prompt('Адрес ссылки','https://');if(!u||!/^(https?:\/\/|mailto:)/i.test(u.trim()))return;document.execCommand('createLink',false,u.trim());
};
$('cpUnlink').onclick=()=>{$('copy').focus();document.execCommand('unlink')};
$('cpSave').onclick=async()=>{
  const r=await A('site',{copy:$('copy').innerHTML});
  st('cpOvSt',r);st('cpSt',r);
  if(r.ok){D.copy=r.copy;$('copy').innerHTML=r.copy;$('cpPrev').innerHTML=r.copy;cpClose()}
};
function aiOpen(){$('aiOvSt').textContent='';$('aiOv').hidden=false}
function aiClose(){$('aiOv').hidden=true}
$('aiOpen').onclick=aiOpen;$('aiX').onclick=$('aiClose').onclick=aiClose;
$('aiOv').onclick=e=>{if(e.target===$('aiOv'))aiClose()};
$('aiPick').onclick=()=>$('aiFile').click();
$('aiFile').onchange=async()=>{
  const f=$('aiFile').files[0];$('aiFile').value='';if(!f)return;
  const fd=new FormData();fd.append('f',f);
  const r=await A('appIcon',fd);st('aiOvSt',r,'Загружено');st('aiSt',r,'Загружено');
  if(r.ok){D.appIcon=r.url||'';aiShow(D.appIcon)}
};
$('aiDel').onclick=async()=>{
  const r=await A('appIcon',{},'&del=1');st('aiOvSt',r,'Стандартная');st('aiSt',r,'Стандартная');
  if(r.ok){D.appIcon='';aiShow('')}
};
document.addEventListener('keydown',e=>{
  if(e.key!=='Escape')return;
  if(!$('cpOv').hidden)cpClose();
  if(!$('aiOv').hidden)aiClose();
});
$('liSave').onclick=async()=>st('liSt',await A('site',{loginHtml:$('loginHtml').value}));
$('mtSave').onclick=async()=>st('mtSt',await A('site',{metrika:$('metrika').value}));
$('rgSave').onclick=async()=>st('rgSt',await A('site',{regHtml:$('regHtml').value}));
$('smSave').onclick=async()=>{
  const o={};['host','port','sec','user','pass','from','name'].forEach(k=>o[k]=$('sm_'+k).value);
  const r=await A('smtp',o);st('smSt',r);if(r.ok)load();
};
$('tsSend').onclick=async()=>{$('tsSt').textContent='Отправка…';$('tsSt').className='st';st('tsSt',await A('test',{to:$('tsTo').value}),'Письмо отправлено')};
$('mlSave').onclick=async()=>{const o={};['regSubj','regBody','recSubj','recBody'].forEach(k=>o[k]=$('ml_'+k).value);st('mlSt',await A('mail',o))};
$('tgSave').onclick=async()=>{/* fix54 */
  const r=await A('tg_save',{token:$('tg_token').value,chat:$('tg_chat').value,on:$('tg_on').checked,evVisit:$('tg_visit').checked,evReg:$('tg_reg').checked});
  st('tgSt',r);if(r&&r.ok)load();
};
$('tgTest').onclick=async()=>{$('tgSt').textContent='Отправка…';$('tgSt').className='st';st('tgSt',await A('tg_test',{}),'Тестовое сообщение отправлено')};
$('tgFind').onclick=async()=>{
  $('tgSt').textContent='Поиск…';$('tgSt').className='st';
  const r=await A('tg_find',{token:$('tg_token').value,chat:$('tg_chat').value});
  if(r&&r.ok&&r.id){$('tg_chat').value=r.id;st('tgSt',r,'Найдено: '+(r.name||r.id)+' — нажмите «Сохранить»')}else st('tgSt',r);
};
$('twaSave').onclick=async()=>{
  const r=await A('twa',{pkg:$('twaPkg').value,sha:$('twaSha').value});
  st('twaSt',{ok:r.ok&&!r.error,error:r.error||(r.ok?'':'Ошибка')},r.written?'Файл assetlinks.json записан':'Сохранено');
  if(r.ok)load();
};
function apkSz(n){n=parseInt(n,10)||0;return n>=1048576?(n/1048576).toFixed(1)+' МБ':Math.max(1,Math.round(n/1024))+' КБ'}
function apkRows(list){/* fix56: показываем только версию и дату сборки */
  const b=$('apkList');b.textContent='';
  if(!list||!list.length){b.innerHTML='<p class="hint">Пока нет загруженных приложений.</p>';return}
  const t=document.createElement('table');
  t.innerHTML='<tr><th>Версия и дата сборки</th><th></th></tr>';
  list.forEach(x=>{
    const tr=t.insertRow();
    tr.insertCell().textContent=x.label||('Версия '+(x.vn||'—')+(x.date?' от '+x.date:''));
    const c=tr.insertCell();
    const a=document.createElement('a');a.className='btn sm';a.href='index.php?apk='+encodeURIComponent(x.id);a.textContent='Скачать';
    const d=document.createElement('button');d.className='btn sm';d.textContent='Удалить';
    d.onclick=async()=>{if(!confirm('Удалить версию '+(x.vn||'')+'?'))return;const r=await A('apk',{},'&del='+encodeURIComponent(x.id));st('apkSt',r,'Удалено');if(r.ok)apkRows(r.apps)};
    c.append(a,d);
  });
  b.append(t);
}
$('apkPick').onclick=()=>$('apkFile').click();
/* Чтение версии из APK целиком в браузере: ZIP -> AndroidManifest.xml (двоичный XML) -> versionCode/versionName/package */
async function apkInfo(file){
  const u16=(b,o)=>b[o]|(b[o+1]<<8), u32=(b,o)=>(b[o]|(b[o+1]<<8)|(b[o+2]<<16)|(b[o+3]<<24))>>>0;
  const rd=async(a,b)=>new Uint8Array(await file.slice(a,b).arrayBuffer());
  if(typeof DecompressionStream==='undefined')throw new Error('браузер не умеет распаковывать архивы');
  // конец архива: ищем запись EOCD
  const tailLen=Math.min(file.size,65557),tail=await rd(file.size-tailLen,file.size);
  let e=-1;for(let i=tail.length-22;i>=0;i--){if(tail[i]===0x50&&tail[i+1]===0x4b&&tail[i+2]===5&&tail[i+3]===6){e=i;break}}
  if(e<0)throw new Error('это не ZIP/APK');
  const cdSize=u32(tail,e+12),cdOff=u32(tail,e+16);
  if(cdOff===0xffffffff)throw new Error('ZIP64 не поддерживается');
  const cd=await rd(cdOff,cdOff+cdSize);
  let p=0,ent=null;
  while(p+46<=cd.length&&u32(cd,p)===0x02014b50){
    const nl=u16(cd,p+28),el=u16(cd,p+30),cl=u16(cd,p+32);
    const name=new TextDecoder().decode(cd.subarray(p+46,p+46+nl));
    if(name==='AndroidManifest.xml'){ent={method:u16(cd,p+10),csize:u32(cd,p+20),usize:u32(cd,p+24),off:u32(cd,p+42)};break}
    p+=46+nl+el+cl;
  }
  if(!ent)throw new Error('в архиве нет AndroidManifest.xml — это не APK');
  const lh=await rd(ent.off,ent.off+30);
  if(u32(lh,0)!==0x04034b50)throw new Error('повреждён архив');
  const ds=ent.off+30+u16(lh,26)+u16(lh,28);
  let raw=await rd(ds,ds+ent.csize);
  if(ent.method===8){
    const ds2=new Blob([raw]).stream().pipeThrough(new DecompressionStream('deflate-raw'));
    raw=new Uint8Array(await new Response(ds2).arrayBuffer());
  }else if(ent.method!==0)throw new Error('неизвестный способ сжатия');
  // двоичный XML (AXML)
  if(u16(raw,0)!==0x0003)throw new Error('манифест не в двоичном формате Android');
  let off=u16(raw,2),strs=[];
  const readLen16=(o)=>{let l=u16(raw,o);return l&0x8000?[(((l&0x7fff)<<16)|u16(raw,o+2)),o+4]:[l,o+2]};
  const readLen8=(o)=>{let l=raw[o++];if(l&0x80)l=((l&0x7f)<<8)|raw[o++];return [l,o]};
  let res=null;
  while(off+8<=raw.length){
    const type=u16(raw,off),hs=u16(raw,off+2),size=u32(raw,off+4);
    if(type===0x0001){ // пул строк
      const cnt=u32(raw,off+8),flags=u32(raw,off+16),sStart=u32(raw,off+20),utf8=(flags&0x100)!==0;
      for(let i=0;i<cnt;i++){
        let so=off+sStart+u32(raw,off+hs+i*4);
        if(utf8){let [,o]=readLen8(so);let [bl,o2]=readLen8(o);strs.push(new TextDecoder('utf-8').decode(raw.subarray(o2,o2+bl)))}
        else{let [l,o]=readLen16(so);let t='';for(let k=0;k<l;k++)t+=String.fromCharCode(u16(raw,o+k*2));strs.push(t)}
      }
    }else if(type===0x0102){ // начало элемента
      const nameIdx=u32(raw,off+20),attrStart=u16(raw,off+24),attrSize=u16(raw,off+26),attrCount=u16(raw,off+28);
      if(strs[nameIdx]==='manifest'){
        const out={};
        for(let i=0;i<attrCount;i++){
          const a=off+16+attrStart+i*attrSize,an=strs[u32(raw,a+4)],rawV=u32(raw,a+8),dt=raw[a+15],dv=u32(raw,a+16);
          if(an==='versionCode')out.vc=dv;
          else if(an==='versionName')out.vn=dt===3?strs[dv]:(rawV!==0xffffffff?strs[rawV]:'');
          else if(an==='package')out.pkg=rawV!==0xffffffff?strs[rawV]:strs[dv];
        }
        return out;
      }
    }
    if(size<8)break;
    off+=size;
  }
  throw new Error('в манифесте нет сведений о версии');
}
function apkStamp(ms){const d=new Date(ms),p=n=>String(n).padStart(2,'0');return p(d.getDate())+'.'+p(d.getMonth()+1)+'.'+p(d.getFullYear()%100)+'_'+p(d.getHours())+'.'+p(d.getMinutes())}
function apkBd(ms){const d=new Date(ms),p=n=>String(n).padStart(2,'0');return p(d.getDate())+'.'+p(d.getMonth()+1)+'.'+d.getFullYear()+' '+p(d.getHours())+':'+p(d.getMinutes())}/* fix56 */
$('apkFile').onchange=async()=>{/* fix55: версия и дата сборки берутся из самого APK; файл уходит частями (лимит хостинга не мешает) */
  const f=$('apkFile').files[0];$('apkFile').value='';if(!f)return;
  const ss=$('apkSt');ss.className='st';
  if(!/\.apk$/i.test(f.name)){st('apkSt',{error:'Нужен файл .apk'});return}
  ss.textContent='Чтение версии из APK…';
  let info=null,why='';
  try{info=await apkInfo(f)}catch(e){why=(e&&e.message)||'ошибка'}
  if(!info||!(info.vc>0)||!info.vn){st('apkSt',{error:'Не удалось прочитать версию из APK ('+(why||'в манифесте нет versionCode/versionName')+'). Загрузка отменена.'});return}
  $('apkVc').value=String(info.vc);$('apkVn').value=info.vn;
  const ms=f.lastModified>0?f.lastModified:Date.now(),stamp=apkStamp(ms);
  let base=($('apkName').value||f.name.replace(/\.apk$/i,'')).trim();
  base=base.replace(/[\s_-]*\d{1,2}\.\d{1,2}\.\d{2,4}(?:[\s_-]+\d{1,2}[.:]\d{2})?\s*$/,'').trim()||'editor-ok';
  base=base.slice(0,80-stamp.length-1);
  const name=base+'_'+stamp;
  $('apkName').value=name;
  const uid=Array.from(crypto.getRandomValues(new Uint8Array(8))).map(b=>('0'+b.toString(16)).slice(-2)).join('');
  const MIN=96*1024;let off=0,chunk=1024*1024,fails=0,r={error:'Пустой файл'};
  while(off<f.size){
    const end=Math.min(f.size,off+chunk);
    const fd=new FormData();
    fd.append('uid',uid);fd.append('off',String(off));fd.append('total',String(f.size));fd.append('fname',f.name);
    fd.append('name',name);fd.append('vc',String(info.vc));fd.append('vn',info.vn);fd.append('built',String(Math.floor(ms/1000)));fd.append('bd',apkBd(ms));
    fd.append('f',f.slice(off,end),'part.bin');
    ss.textContent='Версия '+info.vn+' ('+info.vc+'). Загрузка… '+Math.floor(off*100/f.size)+'%';
    r=await A('apk_chunk',fd);
    if(r&&r.ok){fails=0;off=(typeof r.got==='number'&&r.got>off)?r.got:end;if(r.done)break;continue}
    const soft=!r||r.retry||r.error==='Нет связи с сервером';
    if(!soft||r.error==='account')break;
    if(chunk<=MIN||++fails>=8){r={error:((r&&r.error&&r.error!=='Нет связи с сервером')?r.error:'Хостинг не принимает даже небольшие фрагменты ('+Math.round(chunk/1024)+' КБ).')};break}
    chunk=Math.max(MIN,chunk>>1);
  }
  st('apkSt',r,'Загружено: версия '+info.vn+' от '+apkBd(ms)+(r&&r.removed?'. Старых файлов удалено: '+r.removed:''));
  if(r&&r.ok&&r.warn){const e=$('apkSt');clearTimeout(e._t);e.className='st bad';e.textContent='Загружено, но ВНИМАНИЕ: '+r.warn}/* fix56: предупреждение не пропадает само */
  if(r&&r.ok&&r.apps){apkRows(r.apps);$('apkName').value=base;$('apkVc').value='';$('apkVn').value=''}
};
load();
</script>
<?php
    pubFoot();
}

// ---------- маршрутизация ----------
if (isset($_GET['asset'])) {
    $S = site();
    $k = in_array($_GET['asset'], array('logo', 'fav', 'appIcon')) ? $_GET['asset'] : '';
    $f = $k !== '' ? (string)g($S, $k, '') : '';
    if ($f === '' || !preg_match('/^(logo|fav|appIcon)\.(png|jpg|gif|webp|ico)$/', $f, $m) || !is_file(SITE_DIR . '/' . $f)) { http_response_code(404); exit; }
    $mt = array('png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon');
    header('Content-Type: ' . $mt[$m[2]]);
    header('Cache-Control: public, max-age=86400');
    readfile(SITE_DIR . '/' . $f);
    exit;
}
if (isset($_GET['apps'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode(array('list' => apkPublic()));
    exit;
}
if (isset($_GET['appver'])) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $L = apkLatest();
    if (!$L) {
        echo json_encode(array('ok' => true, 'update' => false));
        exit;
    }
    echo json_encode(array(
        'ok' => true,
        'update' => true,
        'id' => $L['id'],
        'name' => $L['date'],/* fix56: окно обновления в приложении показывает версию само, а это поле — только дату сборки */
        'label' => $L['label'],
        'size' => (int)$L['size'],
        't' => (int)$L['t'],
        'vc' => (int)$L['vc'],
        'vn' => (string)$L['vn'],
        'url' => 'index.php?apk=' . rawurlencode($L['id'])
    ));
    exit;
}
if (isset($_GET['apk'])) {
    apkSend($_GET['apk']);
}
noCache();

$ME = sessUser();
tgVisit($ME);/* fix54 */
$UID = $ME ? (int)$ME['id'] : 0;
$VIEWS_FILE = $UID > 0 ? userFile($UID, 'views.json') : DATA_DIR . '/views_0.json';
$isApi = isset($_GET['api']);
$act = ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['act'])) ? (string)$_POST['act'] : '';

if ($act === 'logout') {
    docLockReleaseAll();/* fix55 */
    sessEnd();
    header('Location: index.php' . (g($_POST, 'to', '') === 'reg' ? '?p=reg' : ''), true, 303);
    exit;
}
if ($act === 'login') {
    $login = trim((string)g($_POST, 'login', ''));
    $u = userByLogin($login);
    if ($u && hashOk($u['hash'], (string)g($_POST, 'password', ''))) {
        if (!empty($u['off'])) loginPage('Аккаунт отключён администратором', '', $login);
        sessStart($u['id']);
        header('Location: index.php' . ($u['role'] === 'admin' ? '?p=admin' : ''), true, 303);
        exit;
    }
    usleep(700000);
    loginPage('Неверный ник/почта или пароль', '', $login);
}
if ($act === 'register') {
    $nick = trim((string)g($_POST, 'nick', ''));
    $email = trim((string)g($_POST, 'email', ''));
    $pw = (string)g($_POST, 'password', '');
    $err = nickErr($nick);
    if ($err === '') $err = mailErr($email);
    if ($err === '') $err = pwErr($pw);
    $nu = null;
    if ($err === '') {
        $res = ftx(USERS_FILE, function (&$d) use ($nick, $email, $pw) {
            if (!isset($d['list']) || !is_array($d['list'])) $d['list'] = array();
            if (taken($d['list'], 'nick', $nick, 0)) return 'Такой ник уже занят';
            if (taken($d['list'], 'email', $email, 0)) return 'Эта почта уже зарегистрирована';
            $max = 0; foreach ($d['list'] as $x) $max = max($max, (int)$x['id']);
            $id = max((int)g($d, 'next', 1), $max + 1);
            $d['next'] = $id + 1;
            $u = userNew($id, $nick, $email, $pw, 'user');
            $u['pinOn'] = false;
            $d['list'][] = $u;
            return $u;
        });
        if (is_array($res)) $nu = $res; else $err = $res;
    }
    if ($err !== '') regPage($err, array('nick' => $nick, 'email' => $email));
    $S = site();
    sendMail($email, tpl($S['mail']['regSubj'], $nu, $pw), tpl($S['mail']['regBody'], $nu, $pw));
    tgReg($nu['nick'], false);/* fix54 */
    sessStart($nu['id']);
    header('Location: index.php', true, 303);
    exit;
}
if ($act === 'recover') {
    $login = trim((string)g($_POST, 'login', ''));
    $u = userByLogin($login);
    if (!$u) { usleep(700000); loginPage('Пользователь с таким ником или почтой не найден'); }
    if (!empty($u['off'])) loginPage('Аккаунт отключён администратором');
    $pw = decPw(g($u, 'enc', ''));
    if ($pw === '') {
        // старая запись без копии пароля: выдаётся новый пароль
        $pw = (string)mt_rand(100000, 999999);
        userUpd($u['id'], function (&$x) use ($pw) { $x['hash'] = pwHash($pw); $x['enc'] = encPw($pw); });
    }
    list($subj, $body) = recoverMail($u, $pw);
    $e = sendMail($u['email'], $subj, $body);
    if ($e !== '') loginPage('Письмо не отправлено. ' . $e);
    $at = strpos($u['email'], '@');
    loginPage('', 'Данные для входа отправлены на почту ' . substr($u['email'], 0, min(2, $at)) . '***' . substr($u['email'], $at));
}

if (!$ME) {
    $openApi = $isApi && in_array((string)$_GET['api'], array('mobile_login', 'mobile_register', 'mobile_recover', 'ping'), true);
    if (($isApi && !$openApi) || isset($_GET['adm'])) out(array('error' => 'account'), 401);
    if ($openApi) {
        // дальше — блок API (mobile_login / ping)
    } elseif (g($_GET, 'p', '') === 'reg') {
        regPage();
    } else {
        loginPage();
    }
}
if (g($_GET, 'p', '') === 'reg') { header('Location: index.php', true, 303); exit; }

// ---------- fix60: страница «Инструкция» (чтение — всем вошедшим, правка — только admin) ----------
if (isset($_GET['guide'])) {
    $gm = (string)$_GET['guide'];
    if ($gm === 'get') {
        $d = guideLoad();
        header('Cache-Control: no-store');
        out(array('tree' => ($d && !empty($d['tree']) && is_array($d['tree'])) ? $d['tree'] : null, 'rev' => (int)g($d, 'rev', 0)));
    }
    if ($ME['role'] !== 'admin') {
        if ($gm === 'edit') { header('Location: index.php', true, 303); exit; }
        out(array('error' => 'Нет доступа'), 403);
    }
    if ($gm === 'edit') {
        header('Cache-Control: no-store');
        renderEditorShell('', $ME, guideEditDoc());
        exit;
    }
    if ($gm === 'save') {
        $in = json_decode(file_get_contents('php://input'), true);
        if (!is_array($in)) $in = array();
        $items = array();
        foreach ((array)g($in, 'items', array()) as $it) {
            if (!is_array($it)) continue;
            $items[] = array('t' => cleanHtml(g($it, 't', '')), 'h' => true, 'l' => max(0, min(8, (int)g($it, 'l', 0))), 'n' => (bool)g($it, 'n', false));
        }
        $tree = guideFromItems($items);
        if (!$tree) out(array('error' => 'empty'), 400);
        $cur = guideLoad();
        $rev = (int)g($cur, 'rev', 0) + 1;
        if (is_file(GUIDE_FILE)) {
            @mkdir(DATA_DIR . '/backup', 0755, true);
            @copy(GUIDE_FILE, DATA_DIR . '/backup/guide.json.bak_' . date('Ymd_His'));
        }
        $now = time();
        $okW = @file_put_contents(GUIDE_FILE, jenc(array('rev' => $rev, 'updated' => $now, 'items' => $items, 'tree' => $tree)), LOCK_EX) !== false;
        out(array('ok' => $okW, 'rev' => $rev, 'updated' => $now));
    }
    out(array('error' => 'unknown action'), 400);
}

// ---------- кабинет admin ----------
if (isset($_GET['adm']) || g($_GET, 'p', '') === 'admin') {
    if ($ME['role'] !== 'admin') { if (isset($_GET['adm'])) out(array('error' => 'Нет доступа'), 403); header('Location: index.php', true, 303); exit; }
    if (!isset($_GET['adm'])) adminPage($ME);
    $a = (string)$_GET['adm'];
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) $in = array();
    $S = site();
    if ($a === 'get') {
        $sm = $S['smtp']; $sm['hasPass'] = (string)$sm['pass'] !== ''; $sm['pass'] = '';
        $us = array();
        foreach (users() as $u) $us[] = array('id' => (int)$u['id'], 'nick' => $u['nick'], 'email' => $u['email'], 'role' => $u['role'], 'off' => !empty($u['off']), 'created' => (int)g($u, 'created', 0));
        out(array('slogan' => $S['slogan'], 'copy' => cleanCopy($S['copy']), 'loginHtml' => $S['loginHtml'], 'regHtml' => $S['regHtml'],
            'logo' => assetUrl($S, 'logo'), 'fav' => assetUrl($S, 'fav'), 'appIcon' => assetUrl($S, 'appIcon'),
            'smtp' => $sm, 'mail' => $S['mail'], 'users' => $us, 'me' => (int)$ME['id'],
            'twa' => array('pkg' => twaPkg($S), 'sha' => implode("\n", twaShaList($S)), 'url' => twaUrl(), 'file' => is_file(twaFile())),
            'apps' => apkPublic(),
            'tg' => tgPublic($S),
            'metrika' => (string)g($S, 'metrika', ''),
            'changelog' => changelog()));
    }
    if ($a === 'twa') {
        $pkg = trim((string)g($in, 'pkg', 'site.kentok.lists'));
        if (!preg_match('/^[a-z][a-z0-9_]*(\.[a-zA-Z][a-zA-Z0-9_]*)+$/', $pkg)) out(array('error' => 'Пакет приложения: латиница, цифры, точки (например site.kentok.lists)'));
        $sha = twaShaList(array('twa' => array('sha' => preg_split('/[\r\n,;]+/', (string)g($in, 'sha', '')))));
        if (!$sha) out(array('error' => 'Вставьте SHA-256 отпечаток подписи из Android Studio (64 шестнадцатеричных символа, с двоеточиями или без)'));
        $S['twa'] = array('pkg' => $pkg, 'sha' => $sha);
        if (!siteSave($S)) out(array('error' => 'Не удалось сохранить настройки'));
        $w = twaWrite($S);
        out(array('ok' => true, 'written' => $w, 'url' => twaUrl(), 'file' => is_file(twaFile()),
            'error' => $w ? '' : 'Настройки сохранены, но файл в корне домена не записался. Загрузите assetlinks.json в editor-ok.kent-ok.site/.well-known/assetlinks.json'));
    }
    if ($a === 'rollback') {
        $kind = (string)g($in, 'kind', '');
        $n = (int)g($in, 'n', 0);
        $cid = (string)g($in, 'id', '');
        if ($kind === 'site') {
            if ($n < 1) out(array('error' => 'Нет номера обновления'));
            $bk = DATA_DIR . '/backup';
            if (!is_dir($bk)) @mkdir($bk, 0755, true);
            $best = ''; $bt = 0;
            foreach (scandir($bk) as $f) {
                if (!preg_match('/^index\.php\.bak_cursor' . $n . '_/', $f)) continue;
                $p = $bk . '/' . $f;
                $t = (int)@filemtime($p);
                if ($t >= $bt) { $bt = $t; $best = $p; }
            }
            if ($best === '' || !is_file($best)) out(array('error' => 'Нет резервной копии index.php для обновления №' . $n));
            $stamp = date('Ymd_His');
            @copy(__DIR__ . '/index.php', $bk . '/index.php.bak_before_rollback_' . $stamp);
            if (!@copy($best, __DIR__ . '/index.php')) out(array('error' => 'Не удалось восстановить index.php'));
            $histFile = __DIR__ . '/updates.json';
            $hist = rdj($histFile);
            if (is_array($hist)) {
                $keep = array();
                foreach ($hist as $e) {
                    if (is_array($e) && (int)g($e, 'n', 0) === $n) continue;
                    $keep[] = $e;
                }
                @file_put_contents($histFile, jenc($keep), LOCK_EX);
            }
            ftx(CHANGELOG_FILE, function (&$d) use ($n, $cid) {
                if (!isset($d['site']) || !is_array($d['site'])) $d['site'] = array();
                $keep = array();
                foreach ($d['site'] as $x) {
                    if (!is_array($x)) continue;
                    if ($cid !== '' && (string)g($x, 'id', '') === $cid) continue;
                    if ((int)g($x, 'n', 0) === $n) continue;
                    $keep[] = $x;
                }
                $d['site'] = $keep;
            });
            out(array('ok' => true, 'changelog' => changelog()));
        }
        if ($kind === 'app') {
            if ($n < 1) out(array('error' => 'Нет номера обновления приложения'));
            apkDir();
            $removed = 0;
            ftx(APK_FILE, function (&$d) use ($n, &$removed) {
                if (!isset($d['list']) || !is_array($d['list'])) $d['list'] = array();
                $keep = array();
                foreach ($d['list'] as $x) {
                    if (!is_array($x)) continue;
                    if ((int)g($x, 'vc', 0) === $n) {
                        $p = APK_DIR . '/' . g($x, 'file', '');
                        if (is_file($p)) @unlink($p);
                        $removed++;
                        continue;
                    }
                    $keep[] = $x;
                }
                $d['list'] = $keep;
            });
            if ($removed < 1) out(array('error' => 'APK с versionCode ' . $n . ' не найден'));
            ftx(CHANGELOG_FILE, function (&$d) use ($n, $cid) {
                if (!isset($d['app']) || !is_array($d['app'])) $d['app'] = array();
                $keep = array();
                foreach ($d['app'] as $x) {
                    if (!is_array($x)) continue;
                    if ($cid !== '' && (string)g($x, 'id', '') === $cid) continue;
                    if ((int)g($x, 'n', 0) === $n) continue;
                    $keep[] = $x;
                }
                $d['app'] = $keep;
            });
            out(array('ok' => true, 'apps' => apkPublic(), 'changelog' => changelog()));
        }
        out(array('error' => 'Укажите kind=site или kind=app'));
    }
    if ($a === 'apk_chunk') {   /* fix52: загрузка APK частями */
        apkDir();
        $lim = 'лимиты хостинга: upload_max_filesize=' . ini_get('upload_max_filesize') . ', post_max_size=' . ini_get('post_max_size');
        /* если запрос больше post_max_size, PHP обнуляет и $_FILES, и $_POST — поэтому сначала проверяем наличие фрагмента */
        if (!isset($_FILES['f'])) out(array('error' => 'Фрагмент не получен: запрос больше лимита хостинга (' . $lim . ')', 'retry' => 1));
        $fe = (int)$_FILES['f']['error'];
        if ($fe === UPLOAD_ERR_INI_SIZE || $fe === UPLOAD_ERR_FORM_SIZE) out(array('error' => 'Фрагмент больше лимита хостинга (' . $lim . ')', 'retry' => 1));
        if ($fe !== UPLOAD_ERR_OK) out(array('error' => 'Фрагмент не загружен (код ошибки ' . $fe . ')', 'retry' => 1));
        $uid = (string)g($_POST, 'uid', '');
        $off = (int)g($_POST, 'off', -1);
        $total = (int)g($_POST, 'total', 0);
        $orig = (string)g($_POST, 'fname', '');
        if (!preg_match('/^[a-f0-9]{16}$/', $uid) || $off < 0 || $total <= 0) out(array('error' => 'Неверные параметры загрузки'));
        if ($total > APK_MAX) out(array('error' => 'Файл больше 80 МБ'));
        if (!preg_match('/\.apk$/i', $orig)) out(array('error' => 'Нужен файл .apk'));
        $len = (int)$_FILES['f']['size'];
        if ($len <= 0 || $off + $len > $total) out(array('error' => 'Неверный размер фрагмента'));
        $part = APK_DIR . '/up_' . $uid . '.part';
        if ($off === 0) {
            foreach ((array)glob(APK_DIR . '/up_*.part') as $old) {
                if (@filemtime($old) < time() - 86400) @unlink($old);
            }
            @unlink($part);
            if (!apkOk($_FILES['f']['tmp_name'])) out(array('error' => 'Файл не похож на APK (нужен ZIP-архив Android)'));
            $ck0 = apkCheckNew(max(0, (int)g($_POST, 'vc', 0)), trim((string)g($_POST, 'vn', '')));/* fix56: не тратим время на загрузку, если версия не новее */
            if ($ck0['error'] !== '') out(array('error' => $ck0['error']));
        }
        clearstatcache(true, $part);
        $have = is_file($part) ? (int)filesize($part) : 0;
        if ($have < $off) out(array('error' => 'Нарушен порядок фрагментов — загрузите файл заново'));
        if ($have === $off) {
            $hin = @fopen($_FILES['f']['tmp_name'], 'rb');
            $hout = @fopen($part, 'ab');
            if (!$hin || !$hout) out(array('error' => 'Не удалось записать фрагмент на сервер'));
            stream_copy_to_stream($hin, $hout);
            fclose($hin);
            fclose($hout);
            clearstatcache(true, $part);
            $have = (int)filesize($part);
            if ($have !== $off + $len) { @unlink($part); out(array('error' => 'Фрагмент записан не полностью — загрузите файл заново')); }
        }
        if ($have < $total) out(array('ok' => true, 'got' => $have));
        if ($have !== $total || !apkOk($part)) { @unlink($part); out(array('error' => 'Файл повреждён при передаче — загрузите заново')); }
        $name = trim((string)g($_POST, 'name', ''));
        if ($name === '') $name = preg_replace('/\.apk$/i', '', $orig);
        if ($name === '') $name = 'Приложение';
        if (function_exists('mb_substr')) $name = mb_substr($name, 0, 80, 'UTF-8');
        else $name = substr($name, 0, 80);
        $vc0 = max(0, (int)g($_POST, 'vc', 0));
        $vn0 = trim((string)g($_POST, 'vn', ''));
        $chk = apkCheckNew($vc0, $vn0);/* fix56 */
        if ($chk['error'] !== '') { @unlink($part); out(array('error' => $chk['error'])); }
        $id = substr(md5(uniqid(mt_rand(), true)), 0, 8);
        $file = $id . '.apk';
        if (!@rename($part, APK_DIR . '/' . $file)) {
            if (!@copy($part, APK_DIR . '/' . $file)) out(array('error' => 'Не удалось сохранить файл'));
            @unlink($part);
        }
        $size = (int)filesize(APK_DIR . '/' . $file);
        $vc = max(0, (int)g($_POST, 'vc', 0));
        $vn = trim((string)g($_POST, 'vn', ''));
        if (function_exists('mb_substr')) $vn = mb_substr($vn, 0, 32, 'UTF-8');
        else $vn = substr($vn, 0, 32);
        $built = max(0, (int)g($_POST, 'built', 0));
        $bd = trim((string)g($_POST, 'bd', ''));
        if (!preg_match('/^[0-9]{2}\.[0-9]{2}\.[0-9]{4} [0-9]{2}:[0-9]{2}$/', $bd)) $bd = '';
        /* fix56: в списке остаётся только новая версия — старые версии и осиротевшие файлы APK удаляются */
        $rmFiles = array();
        ftx(APK_FILE, function (&$d) use ($id, $file, $name, $size, $vc, $vn, $built, $bd, &$rmFiles) {
            if (!isset($d['list']) || !is_array($d['list'])) $d['list'] = array();
            foreach ($d['list'] as $o) { $rmFiles[] = (string)g($o, 'file', ''); }
            $row = array('id' => $id, 'file' => $file, 'name' => $name, 'size' => $size, 't' => time());
            if ($vc > 0) $row['vc'] = $vc;
            if ($vn !== '') $row['vn'] = $vn;
            if ($built > 0) $row['built'] = $built;
            if ($bd !== '') $row['bd'] = $bd;
            $d['list'] = array($row);
        });
        $removed = 0;
        foreach ($rmFiles as $rf) {
            if (preg_match('/^[a-z0-9]+\.apk$/', $rf) && $rf !== $file && is_file(APK_DIR . '/' . $rf) && @unlink(APK_DIR . '/' . $rf)) $removed++;
        }
        foreach ((array)glob(APK_DIR . '/*.apk') as $pp) {
            if (basename($pp) !== $file && @unlink($pp)) $removed++;
        }
        out(array('ok' => true, 'done' => true, 'apps' => apkPublic(), 'removed' => $removed, 'warn' => $chk['warn']));
    }
    if ($a === 'apk') {
        apkDir();
        if (!empty($_GET['del'])) {
            $id = (string)$_GET['del'];
            if (!preg_match('/^[a-z0-9]{4,16}$/', $id)) out(array('error' => 'Неверный файл'));
            ftx(APK_FILE, function (&$d) use ($id) {
                if (!isset($d['list']) || !is_array($d['list'])) $d['list'] = array();
                $keep = array();
                foreach ($d['list'] as $x) {
                    if ((string)$x['id'] === $id) {
                        $p = APK_DIR . '/' . $x['file'];
                        if (is_file($p)) @unlink($p);
                    } else $keep[] = $x;
                }
                $d['list'] = $keep;
            });
            out(array('ok' => true, 'apps' => apkPublic()));
        }
        if (!isset($_FILES['f']) || $_FILES['f']['error'] !== UPLOAD_ERR_OK) {
            $err = isset($_FILES['f']) ? (int)$_FILES['f']['error'] : -1;
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) out(array('error' => 'Файл больше лимита хостинга (upload_max_filesize)'));
            out(array('error' => 'Файл не загружен'));
        }
        if ($_FILES['f']['size'] > APK_MAX) out(array('error' => 'Файл больше 80 МБ'));
        $orig = (string)$_FILES['f']['name'];
        if (!preg_match('/\.apk$/i', $orig)) out(array('error' => 'Нужен файл .apk'));
        if (!apkOk($_FILES['f']['tmp_name'])) out(array('error' => 'Файл не похож на APK (нужен ZIP-архив Android)'));
        $name = trim((string)g($_POST, 'name', ''));
        if ($name === '') $name = preg_replace('/\.apk$/i', '', $orig);
        if ($name === '') $name = 'Приложение';
        if (function_exists('mb_substr')) $name = mb_substr($name, 0, 80, 'UTF-8');
        else $name = substr($name, 0, 80);
        $id = substr(md5(uniqid(mt_rand(), true)), 0, 8);
        $file = $id . '.apk';
        if (!move_uploaded_file($_FILES['f']['tmp_name'], APK_DIR . '/' . $file)) out(array('error' => 'Не удалось сохранить файл'));
        $size = (int)filesize(APK_DIR . '/' . $file);
        $vc = max(0, (int)g($_POST, 'vc', 0));
        $vn = trim((string)g($_POST, 'vn', ''));
        if (function_exists('mb_substr')) $vn = mb_substr($vn, 0, 32, 'UTF-8');
        else $vn = substr($vn, 0, 32);
        ftx(APK_FILE, function (&$d) use ($id, $file, $name, $size, $vc, $vn) {
            if (!isset($d['list']) || !is_array($d['list'])) $d['list'] = array();
            $row = array('id' => $id, 'file' => $file, 'name' => $name, 'size' => $size, 't' => time());
            if ($vc > 0) $row['vc'] = $vc;
            if ($vn !== '') $row['vn'] = $vn;
            $d['list'][] = $row;
        });
        out(array('ok' => true, 'apps' => apkPublic()));
    }
    if ($a === 'site') {
        if (isset($in['slogan'])) $S['slogan'] = function_exists('mb_substr') ? mb_substr(trim((string)$in['slogan']), 0, 200, 'UTF-8') : substr(trim((string)$in['slogan']), 0, 200);
        if (isset($in['copy'])) $S['copy'] = cleanCopy($in['copy']);
        if (isset($in['loginHtml'])) $S['loginHtml'] = (string)$in['loginHtml'];
        if (isset($in['metrika'])) $S['metrika'] = function_exists('mb_substr') ? mb_substr(trim((string)$in['metrika']), 0, 30000, 'UTF-8') : substr(trim((string)$in['metrika']), 0, 30000);
        if (isset($in['regHtml'])) $S['regHtml'] = (string)$in['regHtml'];
        out(array('ok' => siteSave($S), 'copy' => $S['copy']));
    }
    if ($a === 'smtp') {
        $c = $S['smtp'];
        foreach (array('host', 'user', 'from', 'name') as $k) if (isset($in[$k])) $c[$k] = trim((string)$in[$k]);
        if (isset($in['port'])) $c['port'] = max(0, min(65535, (int)$in['port']));
        if (isset($in['sec']) && in_array($in['sec'], array('ssl', 'tls', 'none'))) $c['sec'] = $in['sec'];
        if (isset($in['pass']) && (string)$in['pass'] !== '') $c['pass'] = (string)$in['pass'];
        if ($c['from'] !== '' && mailErr($c['from']) !== '') out(array('error' => 'Неверный адрес отправителя'));
        $S['smtp'] = $c;
        out(array('ok' => siteSave($S)));
    }
    if ($a === 'tg_save') {   /* fix54 */
        $c = (array)g($S, 'tg', array());
        $tok = trim((string)g($in, 'token', ''));
        if ($tok !== '') {
            if (!preg_match('/^[0-9]{6,12}:[A-Za-z0-9_-]{30,60}$/', $tok)) out(array('error' => 'Токен бота выглядит так: 123456789:AAH… — скопируйте его целиком из @BotFather'));
            $enc = encPw($tok);
            $c['tokenEnc'] = $enc;
            $c['token'] = ($enc === '') ? $tok : '';
        }
        $chat = tgChatNorm((string)g($in, 'chat', ''));
        if ($chat === false) out(array('error' => 'Аккаунт Telegram: укажите @имя_пользователя (от 5 символов) или числовой Chat ID'));
        $c['chat'] = $chat;
        $c['on'] = !empty($in['on']);
        $c['evVisit'] = !empty($in['evVisit']);
        $c['evReg'] = !empty($in['evReg']);
        if ($c['on'] && (tgToken($c) === '' || $c['chat'] === '')) out(array('error' => 'Чтобы включить уведомления, укажите токен бота и аккаунт Telegram'));
        $S['tg'] = $c;
        out(array('ok' => siteSave($S)));
    }
    if ($a === 'tg_test') {
        $r = tgSend('<b>Проверка уведомлений</b>' . "\n" . 'Сообщение отправлено из кабинета admin.' . "\n" . h(siteUrl()));
        out(!empty($r['ok']) ? array('ok' => true) : array('error' => (string)g($r, 'error', 'Ошибка отправки')));
    }
    if ($a === 'tg_find') {
        $c = (array)g($S, 'tg', array());
        $tok = trim((string)g($in, 'token', ''));
        if ($tok === '' || !preg_match('/^[0-9]{6,12}:[A-Za-z0-9_-]{30,60}$/', $tok)) $tok = tgToken($c);
        if ($tok === '') out(array('error' => 'Сначала вставьте токен бота'));
        $wn = tgChatNorm((string)g($in, 'chat', ''));
        $want = ($wn === false || $wn === '') ? '' : strtolower(ltrim($wn, '@'));
        $r = tgApi($tok, 'getUpdates', array('limit' => 100, 'timeout' => 0));
        if (empty($r['ok'])) out(array('error' => (string)g($r, 'error', 'Ошибка Telegram')));
        $found = null;
        $last = null;
        foreach ((array)$r['result'] as $upd) {
            $m = null;
            foreach (array('message', 'channel_post', 'my_chat_member') as $mk) { if (isset($upd[$mk]) && is_array($upd[$mk])) { $m = $upd[$mk]; break; } }
            if (!is_array($m) || !isset($m['chat']['id'])) continue;
            $ch = $m['chat'];
            $fr = (isset($m['from']) && is_array($m['from'])) ? $m['from'] : array();
            $nm = trim((string)g($ch, 'title', '') . ' ' . (string)g($ch, 'first_name', '') . ' ' . (string)g($ch, 'last_name', ''));
            $un = strtolower((string)g($ch, 'username', g($fr, 'username', '')));
            $cand = array('id' => (string)$ch['id'], 'name' => trim($nm), 'un' => $un);
            $last = $cand;
            if ($want !== '' && ($un === $want || $cand['id'] === $want)) $found = $cand;
        }
        if ($found === null && $want === '' && $last !== null) $found = $last;
        if ($found !== null) out(array('ok' => true, 'id' => $found['id'], 'name' => $found['name'] !== '' ? $found['name'] : ($found['un'] !== '' ? '@' . $found['un'] : $found['id'])));
        out(array('error' => 'Чат не найден. Откройте своего бота в Telegram, нажмите «Start» (или отправьте ему любое сообщение) и повторите' . ($want !== '' ? ' (ищу @' . $want . ')' : '')));
    }
    if ($a === 'mail') {
        foreach (array('regSubj', 'regBody', 'recSubj', 'recBody') as $k) if (isset($in[$k])) $S['mail'][$k] = (string)$in[$k];
        out(array('ok' => siteSave($S)));
    }
    if ($a === 'test') {
        $to = trim((string)g($in, 'to', ''));
        if ($to === '') $to = $ME['email'];
        if (mailErr($to) !== '') out(array('error' => 'Неверный адрес'));
        $e = sendMail($to, 'Проверка SMTP', "Тестовое письмо из кабинета admin.\n\n" . siteUrl());
        out($e === '' ? array('ok' => true) : array('error' => $e));
    }
    if ($a === 'user') {
        $id = (int)g($in, 'id', 0); $off = (bool)g($in, 'off', false);
        if ($id === (int)$ME['id']) out(array('error' => 'Нельзя отключить собственный аккаунт'));
        $e = userUpd($id, function (&$u) use ($off) { $u['off'] = $off; });
        if ($e !== '') out(array('error' => $e));
        if ($off) sessKillUser($id);
        out(array('ok' => true));
    }
    if ($a === 'logo' || $a === 'fav' || $a === 'appIcon') {
        $old = (string)g($S, $a, '');
        if (!empty($_GET['del'])) {
            if ($old !== '' && is_file(SITE_DIR . '/' . $old)) @unlink(SITE_DIR . '/' . $old);
            $S[$a] = ''; $S[$a . 'V'] = time();
            out(array('ok' => siteSave($S), 'url' => ''));
        }
        if (!isset($_FILES['f']) || $_FILES['f']['error'] !== UPLOAD_ERR_OK) out(array('error' => 'Файл не загружен'));
        if ($_FILES['f']['size'] > 5 * 1024 * 1024) out(array('error' => 'Файл больше 5 МБ'));
        $inf = @getimagesize($_FILES['f']['tmp_name']);
        $map = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif');
        if (defined('IMAGETYPE_WEBP')) $map[IMAGETYPE_WEBP] = 'webp';
        if (defined('IMAGETYPE_ICO')) $map[IMAGETYPE_ICO] = 'ico';
        if (!$inf || !isset($map[$inf[2]])) out(array('error' => 'Нужен файл PNG, JPG, GIF, WEBP или ICO'));
        if (!is_dir(SITE_DIR)) @mkdir(SITE_DIR, 0755, true);
        $name = $a . '.' . $map[$inf[2]];
        if ($old !== '' && $old !== $name && is_file(SITE_DIR . '/' . $old)) @unlink(SITE_DIR . '/' . $old);
        if (!move_uploaded_file($_FILES['f']['tmp_name'], SITE_DIR . '/' . $name)) out(array('error' => 'Не удалось сохранить файл'));
        $S[$a] = $name; $S[$a . 'V'] = time();
        out(array('ok' => siteSave($S), 'url' => assetUrl($S, $a)));
    }
    out(array('error' => 'unknown action'), 400);
}

// ---------- ПИН-код и окно редактора ----------
$view = '';
$vs = 0;
$v = '';
if ($isApi) {
    $apiName = (string)$_GET['api'];
    // вход приложения и ping не требуют открытого окна редактора
    $apiOpen = in_array($apiName, array('mobile_login', 'mobile_register', 'mobile_recover', 'mobile_pin', 'mobile_view', 'ping'), true);
    $v = isset($_SERVER['HTTP_X_VIEW']) ? $_SERVER['HTTP_X_VIEW'] : g($_GET, 'v', '');
    $vs = preg_match('/^[a-f0-9]{32,64}$/', (string)$v) ? viewCheck($v) : 0;
    if (!$apiOpen) {
        // Cookie без X-View — совместимость. С X-View работает как сайт: одно активное окно.
        if ($vs === 0 && $ME && (string)$v === '') $vs = 2;
        if ($vs === 0) out(array('error' => 'auth'), 401);
        if ($vs === 1 && !in_array($apiName, array('save', 'ping', 'release', 'logout', 'doc_unlock', 'doc_ping'))) out(array('error' => 'superseded'), 409);
    }
} else {
    $err = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['pin'])) {
        $enteredPin = (string)$_POST['pin'];
        if (hashOk($ME['pin'], $enteredPin)) {
            if (decPw(g($ME, 'pinEnc', '')) === '') rememberPinEnc($ME['id'], $enteredPin);
            // вход выполнен: страница редактора загружается заново (GET) по одноразовому билету
            $nv = viewNew(); $tk = rnd();
            viewsTx(function (&$d) use ($tk, $nv) { $d['tickets'][$tk] = array('v' => $nv, 't' => time()); });
            header('Location: index.php?e=' . $tk, true, 303);
            exit;
        }
        usleep(700000); $err = 'Неверный ПИН-код';
    } elseif (isset($_GET['e']) && preg_match('/^[a-f0-9]{32,64}$/', (string)$_GET['e'])) {
        $tkn = (string)$_GET['e'];
        $view = viewsTx(function (&$d) use ($tkn) {
            $o = '';
            if (isset($d['tickets'][$tkn])) {
                $tk = $d['tickets'][$tkn];
                unset($d['tickets'][$tkn]);
                if (time() - $tk['t'] <= 60 && isset($d['views'][$tk['v']]) && $d['active'] === $tk['v']) $o = $tk['v'];
            }
            foreach ($d['tickets'] as $k => $t) if (time() - $t['t'] > 120) unset($d['tickets'][$k]);
            return $o;
        });
    }
    // Android WebView: active view after mobile_pin / mobile_view
    if ($view === '' && (isset($_GET['app']) || isset($_GET['v'])) && preg_match('/^[a-f0-9]{32,64}$/', (string)g($_GET, 'v', ''))) {
        $cand = (string)$_GET['v'];
        $st = viewCheck($cand);
        if ($st === 2) $view = $cand;
        elseif (isset($_GET['app']) && $st === 1) {
            // Вытеснены другим окном — только нативный ПИН, без web pinPage/viewNew
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><meta charset="utf-8"><title>Editor-Ok</title><body>'
               . '<script>try{EditorBridge.onKicked()}catch(e){}</script></body>';
            exit;
        }
    }
    if ($view === '') {
        if (isset($_GET['app']) && $ME) {
            // Нет валидного ?v= — не создаём второе окно и не показываем веб-ПИН (цикл auth)
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><meta charset="utf-8"><title>Editor-Ok</title>'
               . '<body style="margin:0;font:16px/1.45 system-ui,sans-serif;background:#eef2ff;color:#0f172a;'
               . 'display:flex;min-height:100vh;align-items:center;justify-content:center">'
               . '<div style="text-align:center;padding:24px">Открытие редактора…</div></body>';
            exit;
        }
        if (pinOn($ME)) pinPage($ME, $err);
        elseif (sessPw()) $view = viewNew();
        else { sessEnd(); loginPage(); }
    }
}

// ---------- API редактора ----------
if ($isApi) {
    $a = $_GET['api'];
    $in = json_decode(file_get_contents('php://input'), true);
    if (!is_array($in)) $in = array();

    if ($a === 'up') upServe((string)g($_GET, 'n', ''));   /* fix59: фото и файлы из папки пользователя */
    if ($a === 'ping') out(array('ok' => true, 'active' => $vs === 2));
    if ($a === 'release') { if ($vs === 2) docLockReleaseAll(); viewRelease($v); out(array('ok' => true)); }   /* fix55: активный редактор ушёл на ПИН-код — документы больше не «открыты в редакторе» */
    if ($a === 'logout') { docLockReleaseAll(); viewRelease($v); sessEnd(); out(array('ok' => true)); }
    if ($a === 'sync') out(viewSync($v));

    if ($a === 'list') {
        $r = array();
        foreach (accessiblePages() as $f => $d) {
            $id = basename($f, '.json');
            $acc = pageAccess($id, $d);
            $upd = (int)g($d, 'updated', 0);
            if ($upd <= 0) $upd = (int)@filemtime($f);
            $row = array(
                'id' => $id,
                'title' => g($d, 'title', 'Без названия'),
                'cat' => g($d, 'cat', ''),
                'updated' => $upd,
                'rev' => (int)g($d, 'rev', 0),
                'canEdit' => canEditAccess($acc),
                'isOwner' => $acc === 'owner',
            );
            if ($acc !== 'owner') {
                $row['cat'] = 'shared';
                $row['shared'] = true;
                $row['ownerNick'] = ownerNickOf($d);
            }
            $ob = openedByMeta($id);
            if ($ob) $row['openedBy'] = $ob;
            $r[] = $row;
        }
        usort($r, 'cmpUpd');
        out($r);
    }
    if ($a === 'users_search') {
        $q = trim((string)g($in, 'q', g($_GET, 'q', '')));
        if (function_exists('mb_strtolower')) $q = mb_strtolower($q, 'UTF-8');
        else $q = strtolower($q);
        $r = array();
        if (slen($q) >= 1) {
            foreach (users() as $u) {
                if ((int)$u['id'] === (int)$UID) continue;
                if (!empty($u['off'])) continue;
                $nick = (string)$u['nick'];
                $email = (string)$u['email'];
                $hay = function_exists('mb_strtolower')
                    ? (mb_strtolower($nick, 'UTF-8') . ' ' . mb_strtolower($email, 'UTF-8'))
                    : (strtolower($nick) . ' ' . strtolower($email));
                if (strpos($hay, $q) === false) continue;
                $r[] = array('uid' => (int)$u['id'], 'nick' => $nick, 'email' => $email);
                if (count($r) >= 20) break;
            }
        }
        out($r);
    }
    if ($a === 'share_get') {
        $id = (string)g($in, 'id', g($_GET, 'id', ''));
        $p = accessPath($id, false);
        $d = json_decode(file_get_contents($p), true);
        if (pageAccess($id, $d) !== 'owner') out(array('error' => 'forbidden'), 403);
        out(array('ok' => true, 'share' => sharePublicList(pageShareList($d))));
    }
    if ($a === 'share_set') {
        $id = (string)g($in, 'id', '');
        $p = accessPath($id, false);
        $d = json_decode(file_get_contents($p), true);
        if (pageAccess($id, $d) !== 'owner') out(array('error' => 'forbidden'), 403);
        $d['share'] = normalizeShareIn(g($in, 'share', array()));
        out(array('ok' => writePage($p, $d, filemtime($p)), 'share' => sharePublicList($d['share'])));
    }
    if ($a === 'doc_lock') {
        $id = (string)g($in, 'id', g($_GET, 'id', ''));
        accessPath($id, false);
        $blocked = docLockClaim($id);
        if ($blocked) out(array('ok' => false, 'openedBy' => array('uid' => (int)$blocked['uid'], 'nick' => (string)g($blocked, 'nick', ''))));
        out(array('ok' => true));
    }
    if ($a === 'doc_unlock') {
        $id = (string)g($in, 'id', g($_GET, 'id', ''));
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/', $id)) docLockRelease($id);
        out(array('ok' => true));
    }
    if ($a === 'doc_ping') {
        $id = (string)g($in, 'id', g($_GET, 'id', ''));
        $pp = accessPath($id, false);
        $ok = docLockTouch($id);
        if (!$ok && !openedByMeta($id)) {   /* fix55: замок свободен, а редактор держит документ открытым — занимаем снова (если есть право редактировать) */
            $dd = json_decode(@file_get_contents($pp), true);
            if (is_array($dd) && canEditAccess(pageAccess($id, $dd))) { docLockClaim($id); $ok = true; }
        }
        $ob = openedByMeta($id);
        out(array('ok' => $ok, 'openedBy' => $ob));
    }
    // JSON-вход для нативного Android-приложения (cookie-сессия как у формы)
    if ($a === 'mobile_login') {
        $login = trim((string)g($in, 'login', ''));
        $pw = (string)g($in, 'password', '');
        $u = userByLogin($login);
        if ($u && hashOk($u['hash'], $pw)) {
            if (!empty($u['off'])) out(array('ok' => false, 'error' => 'Аккаунт отключён администратором'), 403);
            sessStart($u['id']);
            $po = pinOn($u);
            $outL = array(
                'ok' => true,
                'id' => (int)$u['id'],
                'nick' => $u['nick'],
                'email' => $u['email'],
                'role' => $u['role'],
                'pinOn' => $po,
            );
            // Окно редактора только mobile_pin / mobile_view — иначе refresh login кикает WebView
            out($outL);
        }
        usleep(700000);
        out(array('ok' => false, 'error' => 'Неверный ник/почта или пароль'), 401);
    }
    if ($a === 'mobile_register') {
        $nick = trim((string)g($in, 'nick', ''));
        $email = trim((string)g($in, 'email', ''));
        $pw = (string)g($in, 'password', '');
        $err = nickErr($nick);
        if ($err === '') $err = mailErr($email);
        if ($err === '') $err = pwErr($pw);
        $nu = null;
        if ($err === '') {
            $res = ftx(USERS_FILE, function (&$d) use ($nick, $email, $pw) {
                if (!isset($d['list']) || !is_array($d['list'])) $d['list'] = array();
                if (taken($d['list'], 'nick', $nick, 0)) return 'Такой ник уже занят';
                if (taken($d['list'], 'email', $email, 0)) return 'Эта почта уже зарегистрирована';
                $max = 0; foreach ($d['list'] as $x) $max = max($max, (int)$x['id']);
                $id = max((int)g($d, 'next', 1), $max + 1);
                $d['next'] = $id + 1;
                $u = userNew($id, $nick, $email, $pw, 'user');
                $u['pinOn'] = false;
                $d['list'][] = $u;
                return $u;
            });
            if (is_array($res)) $nu = $res; else $err = $res;
        }
        if ($err !== '') out(array('ok' => false, 'error' => $err), 400);
        $S = site();
        @sendMail($email, tpl($S['mail']['regSubj'], $nu, $pw), tpl($S['mail']['regBody'], $nu, $pw));
        tgReg($nu['nick'], true);/* fix54 */
        sessStart($nu['id']);
        out(array(
            'ok' => true,
            'id' => (int)$nu['id'],
            'nick' => $nu['nick'],
            'email' => $nu['email'],
            'role' => $nu['role'],
            'pinOn' => pinOn($nu),
        ));
    }
    if ($a === 'mobile_recover') {
        $login = trim((string)g($in, 'login', ''));
        $u = userByLogin($login);
        if (!$u) { usleep(700000); out(array('ok' => false, 'error' => 'Пользователь с таким ником или почтой не найден'), 404); }
        if (!empty($u['off'])) out(array('ok' => false, 'error' => 'Аккаунт отключён администратором'), 403);
        $pw = decPw(g($u, 'enc', ''));
        if ($pw === '') {
            $pw = (string)mt_rand(100000, 999999);
            userUpd($u['id'], function (&$x) use ($pw) { $x['hash'] = pwHash($pw); $x['enc'] = encPw($pw); });
        }
        list($subj, $body) = recoverMail($u, $pw);
        $e = sendMail($u['email'], $subj, $body);
        if ($e !== '') out(array('ok' => false, 'error' => 'Письмо не отправлено. ' . $e), 500);
        $at = strpos($u['email'], '@');
        $mask = substr($u['email'], 0, min(2, $at)) . '***' . substr($u['email'], $at);
        out(array('ok' => true, 'message' => 'Данные для входа отправлены на почту ' . $mask));
    }
    if ($a === 'mobile_pin') {
        if (!$ME) out(array('ok' => false, 'error' => 'account'), 401);
        $pin = (string)g($in, 'pin', '');
        if (!preg_match('/^\d{3,8}$/', $pin)) out(array('ok' => false, 'error' => 'ПИН-код — от 3 до 8 цифр'), 400);
        if (hashOk($ME['pin'], $pin)) {
            if (decPw(g($ME, 'pinEnc', '')) === '') rememberPinEnc($ME['id'], $pin);
            $nv = viewNew();
            out(array('ok' => true, 'view' => $nv));
        }
        usleep(700000);
        out(array('ok' => false, 'error' => 'Неверный ПИН-код'), 401);
    }
    if ($a === 'mobile_view') {
        if (!$ME) out(array('ok' => false, 'error' => 'account'), 401);
        // Реактивация уже выданного окна (после mobile_pin) — без второго viewNew (иначе самокик)
        $keep = (string)g($in, 'view', '');
        if (preg_match('/^[a-f0-9]{32,64}$/', $keep)) {
            $okKeep = viewsTx(function (&$d) use ($keep) {
                if (!isset($d['views'][$keep])) return false;
                $e = vent($d['views'][$keep]);
                $e['r'] = 0;
                $e['t'] = time();
                $d['views'][$keep] = $e;
                $d['active'] = $keep;
                return true;
            });
            if ($okKeep) out(array('ok' => true, 'view' => $keep));
        }
        $nv = viewNew();
        out(array('ok' => true, 'view' => $nv));
    }
    if ($a === 'load') {
        $id = (string)g($in, 'id', g($_GET, 'id', ''));
        $p = accessPath($id, false);
        $d = json_decode(file_get_contents($p), true);
        $acc = pageAccess($id, $d);
        $ob = openedByMeta($id);
        /* fix55: замок «открыт в редакторе» ставит только запрос с open=1 (документ открывают в редакторе);
           чтение для списков и синхронизации замок не занимает. Читатели без права редактирования замок не ставят. */
        $wantOpen = ((string)g($_GET, 'open', '') === '1') || ((string)g($in, 'open', '') === '1');
        if (!$ob) {
            if ($wantOpen && canEditAccess($acc)) docLockClaim($id);
            else docLockTouch($id);
        }
        $d['id'] = $id;
        $d['owner'] = pageOwner($d);
        $d['ownerNick'] = ownerNickOf($d);
        $d['rev'] = (int)g($d, 'rev', 0);
        $upd = (int)g($d, 'updated', 0);
        if ($upd <= 0) $upd = (int)@filemtime($p);
        $d['updated'] = $upd;
        $d['canEdit'] = canEditAccess($acc) && !$ob;
        $d['isOwner'] = $acc === 'owner';
        $d['access'] = $acc;
        if ($acc === 'owner') $d['share'] = sharePublicList(pageShareList($d));
        else unset($d['share']);
        if ($ob) $d['openedBy'] = $ob;
        out($d);
    }
    if ($a === 'create') {
        $id = date('Ymd_His') . '_' . substr(md5(uniqid(mt_rand(), true)), 0, 4);
        $now = time();
        $d = array('title' => 'Новая страница', 'cat' => '', 'rev' => 1, 'updated' => $now, 'items' => array(array('t' => '', 'h' => true, 'l' => 0, 'c' => false, 'n' => false)));
        $gr = (string)g($in, 'grid', '');   // fix63: линии, выбранные при создании документа
        if (in_array($gr, array('h', 'v', 'all', 'none'), true)) $d['grid'] = $gr;
        writePage(pagePath($id), $d);
        $d['id'] = $id;
        $d['canEdit'] = true;
        $d['isOwner'] = true;
        $d['owner'] = $UID;
        $d['ownerNick'] = isset($ME['nick']) ? (string)$ME['nick'] : '';
        $d['share'] = array();
        docLockClaim($id);
        out($d);
    }
    if ($a === 'docimport') {   // fix62: импорт документа из файла .edOk (новый документ в аккаунте, доступ других не переносится)
        $dd = g($in, 'doc', null);
        if (!is_array($dd) || !is_array(g($dd, 'items', null)) || !count($dd['items']) || count($dd['items']) > 20000) out(array('error' => 'Файл повреждён или это не документ Editor-Ok'), 400);
        usersGuard(); ensureDir(upDirOf($UID));
        $fl = g($in, 'files', array()); if (!is_array($fl)) $fl = array();
        $imgMap = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif');
        if (defined('IMAGETYPE_WEBP')) $imgMap[IMAGETYPE_WEBP] = 'webp';
        $safeExt = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'heic', 'heif', 'pdf', 'txt', 'csv', 'md', 'json', 'log', 'rtf',
            'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'zip', 'rar', '7z', 'mp3', 'wav', 'ogg', 'm4a', 'mp4', 'webm', 'mov');
        $fmap = array(); $skipped = 0;
        foreach ($fl as $fn => $fi) {
            $fn = (string)$fn;
            if (!is_array($fi) || !(okImg($fn) || okAtt($fn))) { $skipped++; continue; }
            $bin = base64_decode((string)g($fi, 'b64', ''), true);
            if ($bin === false || $bin === '') { $skipped++; continue; }
            if (okImg($fn)) {
                $inf = strlen($bin) <= 10 * 1024 * 1024 ? @getimagesizefromstring($bin) : false;
                if (!$inf || !isset($imgMap[$inf[2]])) { $skipped++; continue; }
                $nn = date('Ymd_His') . '_' . substr(md5(uniqid(mt_rand(), true)), 0, 8) . '.' . $imgMap[$inf[2]];
            } else {
                if (strlen($bin) > 25 * 1024 * 1024) { $skipped++; continue; }
                $ext = strtolower(pathinfo($fn, PATHINFO_EXTENSION));
                if (!in_array($ext, $safeExt, true)) $ext = 'bin';
                if (in_array($ext, array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'), true) && !@getimagesizefromstring($bin)) $ext = 'bin';
                $nn = 'f_' . date('Ymd_His') . '_' . substr(md5(uniqid(mt_rand(), true)), 0, 12) . '.' . $ext;
            }
            if (@file_put_contents(upDirOf($UID) . '/' . $nn, $bin) === false) { $skipped++; continue; }
            $fmap[$fn] = $nn;
        }
        $its = array();
        foreach ($dd['items'] as $it) {
            if (!is_array($it)) continue;
            $im = (string)g($it, 'img', '');
            $it['img'] = isset($fmap[$im]) ? $fmap[$im] : '';
            $a0 = g($it, 'at', null);
            if (is_array($a0)) {
                $an = (string)g($a0, 'n', '');
                if (isset($fmap[$an])) { $a0['n'] = $fmap[$an]; $it['at'] = $a0; } else unset($it['at']);
            }
            $its[] = $it;
        }
        $icat = '';
        $cn = trim((string)g($dd, 'catName', ''));
        if ($cn !== '') {
            $cl = catList();
            foreach ($cl as $c) if (low($c['name']) === low($cn)) $icat = $c['id'];
            if ($icat === '') {
                $icat = 'c' . substr(md5(uniqid(mt_rand(), true)), 0, 8);
                $cl[] = array('id' => $icat, 'name' => function_exists('mb_substr') ? mb_substr($cn, 0, 60, 'UTF-8') : substr($cn, 0, 60));
                @file_put_contents(catFile(), jenc($cl), LOCK_EX);
            }
        }
        $nid = date('Ymd_His') . '_' . substr(md5(uniqid(mt_rand(), true)), 0, 4);
        writePage(pagePath($nid), array('title' => 'Импорт', 'cat' => '', 'rev' => 1, 'updated' => time(), 'items' => array(), 'owner' => (int)$UID));
        $GLOBALS['IMP_SKIPPED'] = $skipped;
        $in = array('id' => $nid, 'title' => (string)g($dd, 'title', 'Без названия'), 'cat' => $icat, 'items' => $its, 'grid' => (string)g($dd, 'grid', ''));
        $a = 'save';   // дальше документ проходит ту же проверку и очистку, что и при обычном сохранении
    }
    if ($a === 'save') {
        $id = (string)g($in, 'id', '');
        $p = accessPath($id, true);
        $ob = openedByMeta($id);
        if ($ob) out(array('error' => 'opened', 'openedBy' => $ob), 423);
        docLockTouch($id);
        // защита от записи устаревших данных: версия документа должна совпадать с текущей на сервере
        $curDoc = is_file($p) ? json_decode(file_get_contents($p), true) : null;
        $curRev = (int)g($curDoc, 'rev', 0);
        if (isset($in['rev']) && is_file($p) && (int)$in['rev'] !== $curRev) out(array('error' => 'conflict', 'rev' => $curRev), 412);
        $fonts = array('sans', 'serif', 'mono', 'arial', 'times');
        $items = array();
        foreach ((array)g($in, 'items', array()) as $it) {
            $f = (string)g($it, 'f', ''); if (!in_array($f, $fonts)) $f = '';
            $col = (string)g($it, 'col', ''); if (!preg_match('/^#[0-9a-fA-F]{6}$/', $col)) $col = '';
            $bg = (string)g($it, 'bg', ''); if (!preg_match('/^#[0-9a-fA-F]{6}$/', $bg)) $bg = '';
            $s = (int)g($it, 's', 0); if ($s < 8 || $s > 72) $s = 0;
            $img = (string)g($it, 'img', ''); if (!okImg($img)) $img = '';
            $iw = (int)g($it, 'iw', 0); if ($iw < 40 || $iw > 2400) $iw = 0;
            $ix = max(-3000, min(3000, (int)g($it, 'ix', 0)));
            $iy = max(-3000, min(3000, (int)g($it, 'iy', 0)));
            $ip = (string)g($it, 'ip', 'below'); if (!in_array($ip, array('below', 'above', 'inline'))) $ip = 'below';
            $at = null;
            $a0 = g($it, 'at', null);
            if (is_array($a0) && okAtt((string)g($a0, 'n', ''))) {
                $ao = str_replace(array('\\', '/', ':', '*', '?', '"', '<', '>', '|'), '_', (string)g($a0, 'o', ''));
                $ao = preg_replace('/[\x00-\x1f\x7f]+/', '', $ao);
                if (function_exists('mb_check_encoding') && !mb_check_encoding($ao, 'UTF-8')) $ao = '';
                $ao = function_exists('mb_substr') ? mb_substr($ao, 0, 120, 'UTF-8') : substr($ao, 0, 120);
                if ($ao === '' || $ao === null) $ao = 'file';
                $at = array('n' => (string)$a0['n'], 'o' => $ao, 's' => max(0, (int)g($a0, 's', 0)));
            }
            $cc = array();
            foreach ((array)g($it, 'cc', array()) as $cell) {
                if (!is_array($cell) || count($cc) >= 48) break;
                $op = (string)g($cell, 'op', '');
                if (!in_array($op, array('', '+', '-', '*', '/', '='), true)) $op = '';
                $m = g($cell, 'm', 'sum') === 'custom' ? 'custom' : 'sum';
                $v = (string)g($cell, 'v', '0');
                $v = function_exists('mb_substr') ? mb_substr($v, 0, 64, 'UTF-8') : substr($v, 0, 64);
                $cc[] = array('v' => $v, 'op' => $op, 'm' => $m, 'up' => (bool)g($cell, 'up', true), 'open' => array_key_exists('open', $cell) ? (bool)$cell['open'] : true);
            }
            $items[] = array('t' => cleanHtml(g($it, 't', '')), 'h' => true, 'l' => max(0, (int)g($it, 'l', 0)), 'c' => (bool)g($it, 'c', false),
                'n' => (bool)g($it, 'n', false), 'nf' => (bool)g($it, 'nf', false), 'cl' => (bool)g($it, 'cl', false),
                'cx' => (bool)g($it, 'cx', false), 'cc' => $cc,
                'f' => $f, 's' => $s, 'col' => $col, 'bg' => $bg, 'img' => $img, 'iw' => $iw, 'ix' => $ix, 'iy' => $iy, 'ip' => $ip);
            if ($at) $items[count($items) - 1]['at'] = $at;
        }
        $title = (string)g($in, 'title', 'Без названия');
        $title = function_exists('mb_substr') ? mb_substr($title, 0, 200, 'UTF-8') : substr($title, 0, 200);
        $acc = pageAccess($id, $curDoc);
        // Категорию меняет только владелец; shared-edit сохраняет cat владельца
        if ($acc === 'owner') {
            $cat = (string)g($in, 'cat', ''); if (!in_array($cat, catIds())) $cat = '';
        } else {
            $cat = (string)g($curDoc, 'cat', '');
        }
        $newRev = $curRev + 1;
        $now = time();
        $payload = array('title' => $title, 'cat' => $cat, 'rev' => $newRev, 'updated' => $now, 'items' => $items);
        $gr = (string)g($in, 'grid', '');   // fix63: линии документа (h, v, all, none)
        if (in_array($gr, array('h', 'v', 'all', 'none'), true)) $payload['grid'] = $gr;
        elseif (is_array($curDoc) && isset($curDoc['grid'])) $payload['grid'] = $curDoc['grid'];
        if (is_array($curDoc) && isset($curDoc['share'])) $payload['share'] = pageShareList($curDoc);
        $okW = writePage($p, $payload);
        out(array('ok' => $okW, 'rev' => $newRev, 'updated' => $now, 'id' => $id, 'skipped' => (int)(isset($GLOBALS['IMP_SKIPPED']) ? $GLOBALS['IMP_SKIPPED'] : 0)));
    }
    if ($a === 'delete') {
        $id = (string)g($in, 'id', '');
        $p = accessPath($id, false);
        $d = json_decode(file_get_contents($p), true);
        if (pageAccess($id, $d) !== 'owner') out(array('error' => 'forbidden'), 403);
        $used = usedImgs($id);
        foreach ((array)g($d, 'items', array()) as $it) {
            $n = g($it, 'img', '');
            if (okImg($n) && !isset($used[$n]) && ($uf = upFind($n)) !== '') @unlink($uf);
        }
        $usedA = usedAtts($id);
        foreach ((array)g($d, 'items', array()) as $it) {
            $a1 = g($it, 'at', null);
            $n = is_array($a1) ? (string)g($a1, 'n', '') : '';
            if ($n !== '' && okAtt($n) && !isset($usedA[$n]) && ($uf = upFind($n)) !== '') @unlink($uf);
        }
        unlink($p);
        $lf = docLockPath($id);
        if ($lf !== '' && is_file($lf)) @unlink($lf);
        out(array('ok' => true));
    }
    if ($a === 'cats') out(catList());
    if ($a === 'board') out(array('tiles' => boardList()));
    if ($a === 'boardsave') {
        $tiles = array();
        foreach ((array)g($in, 'tiles', array()) as $t) {
            if (count($tiles) >= 400) break;
            if (!is_array($t)) $t = array();
            $doc = (string)g($t, 'doc', ''); if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $doc)) $doc = '';
            $col = (string)g($t, 'color', ''); if (!preg_match('/^#[0-9a-fA-F]{6}$/', $col)) $col = '';
            $note = strip_tags((string)g($t, 'note', ''));
            $note = function_exists('mb_substr') ? mb_substr($note, 0, 2000, 'UTF-8') : substr($note, 0, 2000);
            $rem = null; $r = g($t, 'rem', null);
            if (is_array($r)) {
                $type = g($r, 'type', '') === 'week' ? 'week' : 'once';
                $mel = (string)g($r, 'mel', 'm1'); if (!preg_match('/^[a-z0-9]{1,24}$/', $mel)) $mel = 'm1';
                if ($type === 'once') {
                    $at = (string)g($r, 'at', '');
                    if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/', $at)) $rem = array('type' => 'once', 'at' => $at, 'mel' => $mel, 'fired' => (int)g($r, 'fired', 0), 'snooze' => (int)g($r, 'snooze', 0), 'ack' => (int)g($r, 'ack', 0));
                } else {
                    $days = array();
                    foreach ((array)g($r, 'days', array()) as $d) { $d = (int)$d; if ($d >= 0 && $d <= 6 && !in_array($d, $days)) $days[] = $d; }
                    $times = array();
                    foreach ((array)g($r, 'times', array()) as $tm) {
                        $tm = (string)$tm;
                        if (preg_match('/^\d{2}:\d{2}$/', $tm) && !in_array($tm, $times, true) && count($times) < 12) $times[] = $tm;
                    }
                    $time = (string)g($r, 'time', '');
                    if (!$times && preg_match('/^\d{2}:\d{2}$/', $time)) $times[] = $time;
                    if ($times) $time = $times[0];
                    if ($days && $times) $rem = array('type' => 'week', 'days' => $days, 'time' => $time, 'times' => $times, 'mel' => $mel, 'last' => substr((string)g($r, 'last', ''), 0, 20), 'snooze' => (int)g($r, 'snooze', 0), 'ack' => (int)g($r, 'ack', 0));
                }
            }
            $timer = null; $tmr = g($t, 'timer', null);
            if (is_array($tmr)) {
                $sec = max(0, min(86400, (int)g($tmr, 'sec', 0)));
                $mel = (string)g($tmr, 'mel', 'm1'); if (!preg_match('/^[a-z0-9]{1,24}$/', $mel)) $mel = 'm1';
                $end = (int)g($tmr, 'end', 0);
                $fired = (int)g($tmr, 'fired', 0);
                if ($sec > 0 || $end > 0) $timer = array('sec' => $sec > 0 ? $sec : 60, 'mel' => $mel, 'end' => $end, 'fired' => $fired);
            }
            $tiles[] = array('doc' => $doc, 'color' => $col, 'note' => $note, 'rem' => $rem, 'timer' => $timer, 'saved' => (bool)g($t, 'saved', false));
        }
        out(array('ok' => @file_put_contents(boardFile(), jenc(array('tiles' => $tiles)), LOCK_EX) !== false));
    }
    if ($a === 'catsave') {
        $list = array(); $seen = array();
        foreach ((array)g($in, 'cats', array()) as $c) {
            $id = (string)g($c, 'id', ''); $nm = trim((string)g($c, 'name', ''));
            if (!preg_match('/^[a-z0-9_]{1,24}$/', $id) || $nm === '' || isset($seen[$id])) continue;
            $seen[$id] = 1;
            $list[] = array('id' => $id, 'name' => function_exists('mb_substr') ? mb_substr($nm, 0, 60, 'UTF-8') : substr($nm, 0, 60));
        }
        file_put_contents(catFile(), jenc($list), LOCK_EX);
        foreach (myPages() as $f => $d) {
            if (g($d, 'cat', '') !== '' && !isset($seen[$d['cat']])) { $d['cat'] = ''; writePage($f, $d, filemtime($f)); }
        }
        out(array('ok' => true));
    }
    if ($a === 'setcat') {
        $id = (string)g($in, 'id', '');
        $p = accessPath($id, false);
        $d = json_decode(file_get_contents($p), true);
        if (pageAccess($id, $d) !== 'owner') out(array('error' => 'forbidden'), 403);
        $cat = (string)g($in, 'cat', ''); if (!in_array($cat, catIds())) $cat = '';
        $d['cat'] = $cat;
        out(array('ok' => writePage($p, $d, filemtime($p))));
    }
    if ($a === 'passwd') {
        $n = (string)g($in, 'new', '');
        if (!pinOk($n)) out(array('error' => 'short'), 400);
        if (!hashOk($ME['pin'], (string)g($in, 'old', ''))) out(array('error' => 'wrong'), 403);
        $e = userUpd($UID, function (&$u) use ($n) { $u['pin'] = pwHash($n); $u['pinEnc'] = encPw($n); });
        out($e === '' ? array('ok' => true) : array('error' => $e));
    }
    if ($a === 'pinset') {
        $n = (string)g($in, 'pin', '');
        if (!pinOk($n)) out(array('error' => 'short'), 400);
        $e = userUpd($UID, function (&$u) use ($n) { $u['pin'] = pwHash($n); $u['pinEnc'] = encPw($n); $u['pinOn'] = true; });
        sessPatch(function (&$s) { $s['ask'] = 0; });
        out($e === '' ? array('ok' => true, 'pinOn' => true) : array('error' => $e));
    }
    if ($a === 'pinask') {
        sessPatch(function (&$s) { $s['ask'] = 0; });
        out(array('ok' => true));
    }
    if ($a === 'pinon') {
        $on = !empty($in['on']);
        $e = userUpd($UID, function (&$u) use ($on) { $u['pinOn'] = $on; });
        out($e === '' ? array('ok' => true, 'pinOn' => $on) : array('error' => $e));
    }
    if ($a === 'acc') {
        $nick = trim((string)g($in, 'nick', ''));
        $email = trim((string)g($in, 'email', ''));
        $np = (string)g($in, 'pw', '');
        $e = nickErr($nick);
        if ($e === '') $e = mailErr($email);
        if ($e === '' && $np !== '') {
            $e = pwErr($np);
            if ($e === '' && !hashOk($ME['hash'], (string)g($in, 'old', ''))) $e = 'Неверный текущий пароль';
        }
        if ($e === '') $e = userUpd($UID, function (&$u, $list) use ($nick, $email, $np) {
            if (taken($list, 'nick', $nick, $u['id'])) return 'Такой ник уже занят';
            if (taken($list, 'email', $email, $u['id'])) return 'Эта почта уже зарегистрирована';
            $u['nick'] = $nick; $u['email'] = $email;
            if ($np !== '') { $u['hash'] = pwHash($np); $u['enc'] = encPw($np); }
            return null;
        });
        out($e === '' ? array('ok' => true, 'nick' => $nick, 'email' => $email) : array('error' => $e));
    }
    if ($a === 'devs') {   // fix61: список устройств с авторизацией
        $all = rdj(SESS_FILE); $curK = hash('sha256', sessTok()); $nowT = time(); $budget = 4; $rows = array(); $legacy = 0;
        foreach ($all as $k => $s) {
            if (!is_array($s) || (int)g($s, 'u', 0) !== (int)$UID || $nowT - (int)g($s, 't', 0) > SESS_TTL) continue;
            if (!isset($s['seen']) && (string)$k !== $curK) { $legacy++; continue; }   // входы до обновления №61: устройство неизвестно
            $ipD = (string)g($s, 'ip', '');
            $seen = (int)g($s, 'seen', (int)g($s, 't', 0));
            $rows[] = array('id' => substr($k, 0, 16), 'name' => uaName(g($s, 'ua', '')), 'ip' => $ipD,
                'region' => ipRegionLim($ipD, $budget), 'online' => ($nowT - $seen) <= 150, 'seen' => $seen, 'cur' => ($k === $curK));
        }
        usort($rows, function ($x, $y) {
            if ($x['cur'] !== $y['cur']) return $x['cur'] ? -1 : 1;
            if ($x['online'] !== $y['online']) return $x['online'] ? -1 : 1;
            return $y['seen'] - $x['seen'];
        });
        out(array('ok' => true, 'list' => $rows, 'legacy' => $legacy));
    }
    if ($a === 'devdel') {   // fix61: удалить устройство (его вход перестаёт действовать)
        $did = (string)g($in, 'id', '');
        if ($did !== 'legacy' && !preg_match('/^[a-f0-9]{16}$/', $did)) out(array('error' => 'Устройство не найдено'));
        $curK = hash('sha256', sessTok()); $cnt = 0;
        ftx(SESS_FILE, function (&$d) use ($did, $UID, $curK, &$cnt) {
            foreach ($d as $k => $s) {
                if ((int)g($s, 'u', 0) !== (int)$UID || $k === $curK) continue;
                if ($did === 'legacy' ? !isset($s['seen']) : strpos($k, $did) === 0) { unset($d[$k]); $cnt++; }
            }
        });
        out($cnt > 0 ? array('ok' => true) : array('error' => 'Устройство не найдено или это текущее устройство'));
    }
    if ($a === 'accdel') {   // fix61: удаление аккаунта с вводом пароля
        if (!hashOk($ME['hash'], (string)g($in, 'pw', ''))) { usleep(700000); out(array('error' => 'Неверный пароль')); }
        if ($ME['role'] === 'admin') {
            $others = 0;
            foreach (users() as $u) if ($u['role'] === 'admin' && (int)$u['id'] !== (int)$UID && empty($u['off'])) $others++;
            if (!$others) out(array('error' => 'Нельзя удалить единственного администратора сайта'));
        }
        $myId = (int)$UID;
        ftx(USERS_FILE, function (&$d) use ($myId) {
            if (!isset($d['list']) || !is_array($d['list'])) return null;
            $nl = array();
            foreach ($d['list'] as $u) if ((int)$u['id'] !== $myId) $nl[] = $u;
            $d['list'] = $nl;
            return null;
        });
        docLockReleaseAll();
        sessKillUser($myId);
        rmTree(userDir($myId));
        foreach (allPageFiles() as $pf) {   // убрать удалённого пользователя из доступа к чужим документам
            $pd = json_decode((string)@file_get_contents($pf), true);
            if (!is_array($pd) || empty($pd['share'])) continue;
            $ns = array(); $chg = false;
            foreach ((array)$pd['share'] as $s) { if (is_array($s) && (int)g($s, 'uid', 0) === $myId) { $chg = true; continue; } $ns[] = $s; }
            if ($chg) { $pd['share'] = $ns; @file_put_contents($pf, jenc($pd), LOCK_EX); }
        }
        sessEnd();
        out(array('ok' => true));
    }
    if ($a === 'docx') {
        $title = trim((string)g($in, 'title', ''));
        if ($title === '') $title = 'Документ';
        $bin = docxBuild($title, (array)g($in, 'items', array()), (array)g($in, 'nums', array()));
        $fn = preg_replace('/[\\\\\/:*?"<>|\r\n]+/', '_', $title);
        header('Content-Type: application/vnd.openxmlformats-officedocument.wordprocessingml.document');
        header("Content-Disposition: attachment; filename=\"document.docx\"; filename*=UTF-8''" . rawurlencode($fn . '.docx'));
        header('Content-Length: ' . strlen($bin));
        echo $bin;
        exit;
    }
    if ($a === 'upload') {
        if (!isset($_FILES['f']) || $_FILES['f']['error'] !== UPLOAD_ERR_OK) out(array('error' => 'upload error'), 400);
        if ($_FILES['f']['size'] > 10 * 1024 * 1024) out(array('error' => 'too big'), 400);
        $inf = @getimagesize($_FILES['f']['tmp_name']);
        $map = array(IMAGETYPE_JPEG => 'jpg', IMAGETYPE_PNG => 'png', IMAGETYPE_GIF => 'gif');
        if (defined('IMAGETYPE_WEBP')) $map[IMAGETYPE_WEBP] = 'webp';
        if (!$inf || !isset($map[$inf[2]])) out(array('error' => 'not an image'), 400);
        usersGuard(); ensureDir(upDirOf($UID));
        $name = date('Ymd_His') . '_' . substr(md5(uniqid(mt_rand(), true)), 0, 8) . '.' . $map[$inf[2]];
        if (!move_uploaded_file($_FILES['f']['tmp_name'], upDirOf($UID) . '/' . $name)) out(array('error' => 'cannot save'), 500);
        out(array('name' => $name));
    }
    if ($a === 'upload_file') {
        if (!isset($_FILES['f']) || $_FILES['f']['error'] !== UPLOAD_ERR_OK) {
            $ec = isset($_FILES['f']) ? (int)$_FILES['f']['error'] : -1;
            out(array('error' => ($ec === UPLOAD_ERR_INI_SIZE || $ec === UPLOAD_ERR_FORM_SIZE) ? 'too big' : 'upload error'), 400);
        }
        if ($_FILES['f']['size'] > 25 * 1024 * 1024) out(array('error' => 'too big'), 400);
        $orig = isset($_POST['o']) ? (string)$_POST['o'] : (string)$_FILES['f']['name'];
        $ext = strtolower(pathinfo($orig, PATHINFO_EXTENSION));
        // безопасные расширения; всё остальное (html, svg, php, js, exe и т.п.) хранится как .bin и только скачивается
        $safe = array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp', 'heic', 'heif', 'pdf', 'txt', 'csv', 'md', 'json', 'log', 'rtf',
            'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'odt', 'ods', 'odp', 'zip', 'rar', '7z',
            'mp3', 'wav', 'ogg', 'm4a', 'mp4', 'webm', 'mov');
        if (!in_array($ext, $safe, true)) $ext = 'bin';
        if (in_array($ext, array('jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'), true) && !@getimagesize($_FILES['f']['tmp_name'])) $ext = 'bin';
        usersGuard(); ensureDir(upDirOf($UID));
        $name = 'f_' . date('Ymd_His') . '_' . substr(md5(uniqid(mt_rand(), true)), 0, 12) . '.' . $ext;
        if (!move_uploaded_file($_FILES['f']['tmp_name'], upDirOf($UID) . '/' . $name)) out(array('error' => 'cannot save'), 500);
        out(array('name' => $name, 'size' => (int)$_FILES['f']['size']));
    }
    out(array('error' => 'unknown action'), 400);
}
function renderEditorShell($view, $ME, $guide = null) {
    $SITE = site();
    $path = __DIR__ . '/editor-shell.html';
    if (!is_file($path)) {
        header('Content-Type: text/plain; charset=utf-8');
        die('Файл editor-shell.html не найден.');
    }
    $html = file_get_contents($path);
    $me = array(
        'id' => (int)$ME['id'],
        'nick' => $ME['nick'],
        'email' => $ME['email'],
        'role' => $ME['role'],
        'pinOn' => pinOn($ME),
        'pinAsk' => !pinOn($ME) && sessAsk()
    );
    $map = array(
        '__LANG__' => 'ru',
        '__LANG_JSON__' => jsOut('ru'),
        '__FAV_HREF__' => h(favHref($SITE)),
        '__APP_DL_CSS__' => appDlCss(),
        '__COPY_HTML__' => cleanCopy($SITE['copy']),
        '__APP_ICON_HTML__' => appDlIconHtml($SITE),
        '__APP_VER_HTML__' => '',
        '__VIEW_JSON__' => json_encode($view),
        '__ME_JSON__' => jsOut($me),
        '__FOLDER_SVG_JSON__' => jsOut(folderDocSvg()),
        '__SHARE_SVG_JSON__' => jsOut(shareDocSvg()),
        '__GUIDE_MODE__' => $guide === null ? 'false' : 'true',
        '__GUIDE_JSON__' => $guide === null ? 'null' : jsOut($guide),
    );
    $html = strtr($html, $map);
    $mk = $guide === null ? metrikaHtml($SITE) : '';   // fix60: счётчик Метрики — во все страницы пользователей
    if ($mk !== '' && ($hp = strpos($html, '</head>')) !== false) $html = substr($html, 0, $hp) . $mk . substr($html, $hp);
    echo $html;
}

renderEditorShell($view, $ME);

