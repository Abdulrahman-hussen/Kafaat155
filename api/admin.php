<?php
// Owner's dashboard API (POST JSON {action, ...}). One account: the owner's password, created once with the
// setup code from kafaat_data/setup_code.txt (Hostinger File Manager), stored only as a bcrypt hash.
require __DIR__ . '/_lib.php';
const EASY_SETUP_UNTIL = 1797022800;   // 2026-12-12 00:00 Riyadh time (UTC+3)
if ($_SERVER['REQUEST_METHOD'] !== 'POST') fail(405, 'POST only');
$dir = data_dir();
start_session();
$in = json_decode((string)file_get_contents('php://input'), true) ?: [];
$action = $in['action'] ?? '';
$adminFile = "$dir/admin.json";
$hasAdmin = is_file($adminFile);

switch ($action) {
case 'state':
    // first visit before a password exists: make the one-time setup code (only the hosting account can read it)
    if (!$hasAdmin && !is_file("$dir/setup_code.txt")) {
        $code = strtoupper(substr(bin2hex(random_bytes(8)), 0, 10));
        file_put_contents("$dir/setup_code.txt", $code . "\n");
        @chmod("$dir/setup_code.txt", 0600);
    }
    send(['ok' => true, 'setup' => !$hasAdmin, 'needCode' => time() > EASY_SETUP_UNTIL, 'loggedIn' => is_admin(), 'csrf' => $_SESSION['csrf']]);

case 'setup':
    if ($hasAdmin) fail(400, 'كلمة السر موجودة من قبل');
    if (($w = locked_for($dir))) fail(429, 'محاولات كثيرة، حاول بعد ' . ceil($w / 60) . ' دقيقة');
    // owner 2026-12-10: no File Manager step -> until EASY_SETUP_UNTIL the first password needs no code; after that
    // (if still no password) the one-time code from kafaat_data/setup_code.txt is required again
    if (time() > EASY_SETUP_UNTIL) {
        $code = trim((string)@file_get_contents("$dir/setup_code.txt"));
        if ($code === '' || !hash_equals($code, strtoupper(trim((string)($in['code'] ?? ''))))) { note_fail($dir); fail(403, 'رمز الإعداد غير صحيح'); }
    }
    $pw = (string)($in['password'] ?? '');
    if (mb_strlen($pw) < 8) fail(400, 'كلمة السر لازم تكون 8 أحرف أو أكثر');
    write_json($adminFile, ['hash' => password_hash($pw, PASSWORD_DEFAULT), 'created' => date('c')]);
    @unlink("$dir/setup_code.txt");
    clear_fails($dir);
    session_regenerate_id(true);
    $_SESSION['auth'] = true; $_SESSION['seen'] = time();
    send(['ok' => true, 'csrf' => $_SESSION['csrf']]);

case 'login':
    if (!$hasAdmin) fail(400, 'ما فيه كلمة سر بعد');
    if (($w = locked_for($dir))) fail(429, 'محاولات كثيرة، حاول بعد ' . ceil($w / 60) . ' دقيقة');
    $a = read_json($adminFile, []);
    if (!password_verify((string)($in['password'] ?? ''), $a['hash'] ?? '')) { note_fail($dir); fail(403, 'كلمة السر غير صحيحة'); }
    clear_fails($dir);
    session_regenerate_id(true);
    $_SESSION['auth'] = true; $_SESSION['seen'] = time();
    send(['ok' => true, 'csrf' => $_SESSION['csrf']]);

case 'logout':
    $_SESSION = [];
    session_destroy();
    send(['ok' => true]);

case 'save':
    require_admin();
    $live = clean_live($in['data'] ?? []);
    $live['updated'] = date('c');
    $cur = "$dir/live.json";
    if (is_file($cur)) {                                            // keep the previous version
        copy($cur, "$dir/history/live-" . date('Ymd-His') . '.json');
        $h = glob("$dir/history/live-*.json"); sort($h);
        foreach (array_slice($h, 0, max(0, count($h) - 50)) as $old) @unlink($old);
    }
    write_json($cur, $live);
    send(['ok' => true, 'updated' => $live['updated']]);

case 'password':
    require_admin();
    $a = read_json($adminFile, []);
    if (!password_verify((string)($in['old'] ?? ''), $a['hash'] ?? '')) fail(403, 'كلمة السر الحالية غير صحيحة');
    $pw = (string)($in['new'] ?? '');
    if (mb_strlen($pw) < 8) fail(400, 'كلمة السر الجديدة لازم تكون 8 أحرف أو أكثر');
    write_json($adminFile, ['hash' => password_hash($pw, PASSWORD_DEFAULT), 'created' => $a['created'] ?? date('c'), 'changed' => date('c')]);
    send(['ok' => true]);

default:
    fail(400, 'طلب غير معروف');
}
