<?php
// Shared helpers for the owner's dashboard (owner 2026-12-10). Not an endpoint: blocked by api/.htaccess too.
//
// Live data lives OUTSIDE the web root, next to public_html, so a GitHub deploy (which rewrites public_html)
// never overwrites what the owner saved:   <domain folder>/kafaat_data/
//   live.json        prices / statuses / shop areas + contact numbers saved from the dashboard
//   admin.json       the owner's password hash (bcrypt)
//   setup_code.txt   one-time code for creating the password (read it in Hostinger's File Manager)
//   history/         the previous live.json of every save (last 50)
//   login_fails.json brute-force lock per IP
if (basename($_SERVER['SCRIPT_FILENAME'] ?? '') === '_lib.php') { http_response_code(404); exit; }

const STATUSES = ['available', 'reserved', 'sold'];
const SESSION_IDLE = 8 * 3600;           // seconds of inactivity before the dashboard asks for the password again
const MAX_FAILS = 5, LOCK_SECONDS = 15 * 60;

function data_dir(): string {
    $d = getenv('KAFAAT_DATA') ?: dirname(rtrim($_SERVER['DOCUMENT_ROOT'], '/\\')) . '/kafaat_data';
    if (!is_dir($d) && !@mkdir($d, 0700, true)) fail(500, 'تعذّر إنشاء مجلد البيانات على السيرفر');
    if (!is_dir("$d/history")) @mkdir("$d/history", 0700);
    if (!file_exists("$d/.htaccess")) @file_put_contents("$d/.htaccess", "Require all denied\n");   // belt and braces
    return $d;
}

function read_json(string $path, $default) {
    if (!is_file($path)) return $default;
    $v = json_decode((string)file_get_contents($path), true);
    return $v === null ? $default : $v;
}

function write_json(string $path, $value): void {
    $tmp = $path . '.tmp' . bin2hex(random_bytes(4));
    $ok = file_put_contents($tmp, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX) !== false
          && rename($tmp, $path);
    if (!$ok) { @unlink($tmp); fail(500, 'تعذّر حفظ الملف على السيرفر'); }
    @chmod($path, 0600);
}

function send($value, int $code = 200): void {
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($value, JSON_UNESCAPED_UNICODE);
    exit;
}

function fail(int $code, string $msg): void { send(['ok' => false, 'error' => $msg], $code); }

function client_ip(): string { return $_SERVER['REMOTE_ADDR'] ?? '0'; }

function start_session(): void {
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_name('kafaat_admin');
    session_set_cookie_params(['lifetime' => 0, 'path' => '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Strict']);
    session_start();
    if (!empty($_SESSION['auth']) && time() - ($_SESSION['seen'] ?? 0) > SESSION_IDLE) { $_SESSION = []; session_regenerate_id(true); }
    if (!empty($_SESSION['auth'])) $_SESSION['seen'] = time();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(16));
}

function is_admin(): bool { return !empty($_SESSION['auth']); }

function require_admin(): void {
    if (!is_admin()) fail(401, 'انتهت الجلسة، سجّل الدخول مرة ثانية');
    if (!hash_equals($_SESSION['csrf'], $_SERVER['HTTP_X_CSRF'] ?? '')) fail(403, 'طلب غير صالح، حدّث الصفحة');
}

// ---- brute-force lock
function locked_for(string $dir): int {
    $f = read_json("$dir/login_fails.json", []);
    $e = $f[client_ip()] ?? null;
    if ($e && $e['n'] >= MAX_FAILS && time() - $e['t'] < LOCK_SECONDS) return LOCK_SECONDS - (time() - $e['t']);
    return 0;
}
function note_fail(string $dir): void {
    $f = read_json("$dir/login_fails.json", []);
    $now = time();
    foreach ($f as $ip => $e) if ($now - $e['t'] > LOCK_SECONDS) unset($f[$ip]);
    $e = $f[client_ip()] ?? ['n' => 0, 't' => $now];
    $f[client_ip()] = ['n' => $e['n'] + 1, 't' => $now];
    write_json("$dir/login_fails.json", $f);
}
function clear_fails(string $dir): void {
    $f = read_json("$dir/login_fails.json", []);
    unset($f[client_ip()]);
    write_json("$dir/login_fails.json", $f);
}

// ---- validation of what the dashboard saves
function clean_live(array $in): array {
    $out = ['units' => [], 'contact' => ['whatsapp' => '', 'phone' => '']];
    $c = $in['contact'] ?? [];
    $wa = preg_replace('/\D/', '', (string)($c['whatsapp'] ?? ''));
    $ph = preg_replace('/[^\d+]/', '', (string)($c['phone'] ?? ''));
    if ($wa !== '' && !preg_match('/^\d{8,15}$/', $wa)) fail(400, 'رقم الواتساب غير صحيح');
    if ($ph !== '' && !preg_match('/^\+?\d{6,15}$/', $ph)) fail(400, 'رقم الاتصال غير صحيح');
    $out['contact'] = ['whatsapp' => $wa, 'phone' => $ph];
    $units = $in['units'] ?? [];
    if (!is_array($units) || count($units) > 500) fail(400, 'بيانات الوحدات غير صالحة');
    foreach ($units as $id => $u) {
        if (!preg_match('/^A-(\d{2}|R|G)-\d{2}$/', (string)$id) || !is_array($u)) fail(400, "وحدة غير معروفة: $id");
        $row = [];
        if (array_key_exists('status', $u)) {
            if (!in_array($u['status'], STATUSES, true)) fail(400, "حالة غير صحيحة للوحدة $id");
            $row['status'] = $u['status'];
        }
        foreach (['price' => 100000000, 'area' => 100000] as $k => $max) {
            if (!array_key_exists($k, $u)) continue;
            $v = $u[$k];
            if ($v === null || $v === '') { $row[$k] = null; continue; }
            if (!is_numeric($v) || $v < 0 || $v > $max) fail(400, "قيمة غير صحيحة ($k) للوحدة $id");
            $row[$k] = $k === 'price' ? (int)round($v) : round((float)$v, 1);
        }
        $out['units'][$id] = $row;
    }
    return $out;
}
