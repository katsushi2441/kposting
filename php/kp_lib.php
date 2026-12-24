<?php
/**
 * Kurage ポスティング記録 — 共通部品（設定・DB・API）。
 *
 * PHP 8 と SQLite だけで動く（常駐プロセスなし）。レンタルサーバーに置けば動く。
 * 設定は同じフォルダの kp_config.php（無ければ既定値）。
 * 掲示場・投票区のデータは data/places.json と data/areas.geojson（scripts/build_data.py が作る）。
 */
declare(strict_types=1);
date_default_timezone_set('Asia/Tokyo');   // 記録の日時は日本時間

$KP = [
    'site'       => 'Kurage ポスティング記録',
    'mode'       => 'election',                          // election: 選挙の掲示場と投票区／flyer: 案件ごとの商用チラシ配布（flyer.php）
    'team'       => '',                                  // 画面の右上に出す陣営・団体の名前
    'team_pass'  => '',                                  // 合言葉。空ならだれでも記録できる（社内LANや Basic 認証の内側に置くとき）
    'db'         => __DIR__ . '/kp_data/kposting.sqlite',
    'demo'       => false,                               // true: 見本の記録を入れ、毎日0時を過ぎたら初期化する（当社の公開デモ用）
    'public_url' => '',
    'track_js'   => '',
    'buy_url'    => '',                                  // 当社の公開デモだけ：導入版（商品ページ）へのリンク
];
if (is_file(__DIR__ . '/kp_config.php')) { $KP = array_merge($KP, (array)require __DIR__ . '/kp_config.php'); }

const KP_BOARD_STATUS = ['posted' => '貼った', 'damaged' => 'はがれ・破損', 'none' => '未貼付'];

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function cfg(string $k) { global $KP; return $KP[$k] ?? null; }
function now(): string { return date('Y-m-d H:i:s'); }

function places(): array
{
    static $p = null;
    if ($p === null) { $p = json_decode((string)file_get_contents(__DIR__ . '/data/places.json'), true); }
    return $p;
}
function board_ids(): array { static $s = null; return $s ??= array_fill_keys(array_column(places()['boards'], 'id'), true); }
function district_ids(): array { static $s = null; return $s ??= array_fill_keys(array_column(places()['districts'], 'd'), true); }

function db(): PDO
{
    static $pdo = null;
    if ($pdo) { return $pdo; }
    $f = cfg('db');
    if (!is_dir(dirname($f))) { mkdir(dirname($f), 0775, true); }
    $pdo = new PDO('sqlite:' . $f, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA journal_mode=WAL; PRAGMA busy_timeout=3000;');
    $pdo->exec(<<<SQL
CREATE TABLE IF NOT EXISTS meta(k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE IF NOT EXISTS board_state(id TEXT PRIMARY KEY, status TEXT NOT NULL, who TEXT, at TEXT, memo TEXT);
CREATE TABLE IF NOT EXISTS board_log(id INTEGER PRIMARY KEY, board TEXT NOT NULL, status TEXT NOT NULL, who TEXT, memo TEXT, at TEXT);
CREATE TABLE IF NOT EXISTS dist_log(id INTEGER PRIMARY KEY, d TEXT NOT NULL, day TEXT NOT NULL, qty INTEGER NOT NULL DEFAULT 0, who TEXT, memo TEXT, at TEXT);
CREATE INDEX IF NOT EXISTS dist_log_d ON dist_log(d, day);
CREATE TABLE IF NOT EXISTS login_try(ip TEXT, at INTEGER);
CREATE TABLE IF NOT EXISTS jobs(id INTEGER PRIMARY KEY, client TEXT NOT NULL, title TEXT NOT NULL, from_day TEXT, to_day TEXT, token TEXT NOT NULL, at TEXT);
CREATE TABLE IF NOT EXISTS job_area(job INTEGER NOT NULL, d TEXT NOT NULL, plan INTEGER NOT NULL, PRIMARY KEY(job, d));
CREATE TABLE IF NOT EXISTS no_post(id INTEGER PRIMARY KEY, lat REAL NOT NULL, lon REAL NOT NULL, label TEXT NOT NULL, reason TEXT, who TEXT, at TEXT, gone TEXT);
SQL);
    // 前の版の表に列を足す（案件・持ち帰った部数・取り消した日時と人）
    $cols = array_column($pdo->query('PRAGMA table_info(dist_log)')->fetchAll(), 'name');
    foreach (['job' => 'INTEGER NOT NULL DEFAULT 0', 'back' => 'INTEGER NOT NULL DEFAULT 0', 'gone' => 'TEXT', 'gone_who' => 'TEXT'] as $c => $t) {
        if (!in_array($c, $cols, true)) { $pdo->exec("ALTER TABLE dist_log ADD COLUMN $c $t"); }
    }
    if (cfg('demo')) { demo_reset_if_old($pdo); }
    return $pdo;
}

/** デモ：日付が変わったら記録を消して、見本を入れ直す */
function demo_reset_if_old(PDO $p): void
{
    $today = date('Y-m-d');
    $v = $p->query("SELECT v FROM meta WHERE k='seeded'")->fetchColumn();
    if ($v === $today) { return; }
    $p->beginTransaction();
    $p->exec('DELETE FROM board_state; DELETE FROM board_log; DELETE FROM dist_log;');
    seed_demo($p);
    $p->prepare("INSERT OR REPLACE INTO meta(k,v) VALUES('seeded',?)")->execute([$today]);
    $p->commit();
}

function seed_demo(PDO $p): void
{
    mt_srand(20261005);   // 毎日同じ見本にする
    $who = ['デモ 佐藤', 'デモ 鈴木', 'デモ 高橋', 'デモ 田中'];
    $st = $p->prepare('INSERT OR REPLACE INTO board_state(id,status,who,at,memo) VALUES(?,?,?,?,?)');
    $lg = $p->prepare('INSERT INTO board_log(board,status,who,memo,at) VALUES(?,?,?,?,?)');
    $base = strtotime('yesterday 09:00');   // 見本は前日の記録にする（朝に開いても未来の時刻にならない）
    $i = 0;
    foreach (places()['boards'] as $b) {
        $d = (int)$b['d'];
        // 南（1〜14区）はほぼ貼り終え、中央（15〜24区）は途中、それより北はまだ
        $rate = $d <= 14 ? 0.95 : ($d <= 24 ? 0.45 : 0.0);
        if (mt_rand() / mt_getrandmax() >= $rate) { continue; }
        $at = date('Y-m-d H:i:s', $base + ($i++) * 97);
        $w = $who[$d % 4];
        $lg->execute([$b['id'], 'posted', $w, '', $at]);
        $status = 'posted'; $memo = '';
        if (in_array($b['id'], ['3-4', '9-2', '17-5'], true)) {
            $status = 'damaged'; $memo = '端がはがれていた。テープを持って再訪';
            $at2 = date('Y-m-d H:i:s', strtotime($at) + 3 * 3600);
            $lg->execute([$b['id'], 'damaged', $who[($d + 1) % 4], $memo, $at2]);
            $at = $at2; $w = $who[($d + 1) % 4];
        }
        $st->execute([$b['id'], $status, $w, $at, $memo]);
    }
    // チラシ配布：南は今週、中央は先月
    $dl = $p->prepare('INSERT INTO dist_log(d,day,qty,who,memo,at) VALUES(?,?,?,?,?,?)');
    foreach (places()['districts'] as $x) {
        $d = (int)$x['d'];
        if ($d <= 12) { $ago = 1 + $d % 5; }
        elseif ($d <= 30) { $ago = 12 + $d % 15; }
        elseif ($d % 7 === 0) { $ago = 45; }
        else { continue; }
        $day = date('Y-m-d', strtotime("-$ago day"));
        $dl->execute([$x['d'], $day, 200 + ($d * 37) % 600, $who[$d % 4], '', $day . ' 18:00:00']);
    }
}

function json_out($v, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/** ログインの記憶は、置いたフォルダと合言葉ごとに分ける（同じホストに2つ置いても混ざらない・合言葉を変えると入り直し） */
function kp_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) { return; }
    session_name('kp_' . substr(hash('sha256', __DIR__ . '|' . (string)cfg('team_pass')), 0, 16));
    // https のときだけ Cookie に Secure を付ける（手前の中継が https を受ける置き方も含む）
    $https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    session_start(['cookie_httponly' => true, 'cookie_samesite' => 'Lax', 'cookie_secure' => $https]);
}

/** 合言葉の間違いは、1つの IP から10分に10回まで */
function login_blocked(bool $failed = false): bool
{
    $p = db(); $ip = (string)($_SERVER['REMOTE_ADDR'] ?? ''); $t = time();
    if ($failed) { $p->prepare('INSERT INTO login_try(ip,at) VALUES(?,?)')->execute([$ip, $t]); }
    $p->prepare('DELETE FROM login_try WHERE at<?')->execute([$t - 600]);
    $st = $p->prepare('SELECT COUNT(*) FROM login_try WHERE ip=?'); $st->execute([$ip]);
    return (int)$st->fetchColumn() >= 10;
}

function valid_day(string $d): bool
{
    return (bool)preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $d, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/** CSV を表計算ソフトで開いたとき、式として動かさない */
function cell($s): string { $s = (string)$s; return preg_match('/^[=+\-@\t\r]/', $s) ? "'" . $s : $s; }

function authed(): bool
{
    if ((string)cfg('team_pass') === '') { return true; }
    kp_session();
    return !empty($_SESSION['kp_ok']);
}

function clip(string $s, int $n): string { return mb_substr(trim(preg_replace('/[\x00-\x1F\x7F]/u', ' ', $s) ?? ''), 0, $n); }

function state(): array
{
    $p = db();
    $boards = [];
    foreach ($p->query('SELECT id,status,who,at,memo FROM board_state') as $r) { $boards[$r['id']] = [$r['status'], $r['who'], $r['at'], $r['memo']]; }
    $dist = [];
    foreach ($p->query('SELECT d, MAX(day) last, SUM(qty) qty, COUNT(*) n FROM dist_log WHERE gone IS NULL GROUP BY d') as $r) {
        $dist[$r['d']] = ['last' => $r['last'], 'qty' => (int)$r['qty'], 'n' => (int)$r['n']];
    }
    $log = $p->query("SELECT 'b' k, board ref, status, who, memo, at FROM board_log
                      UNION ALL SELECT 'd', d, CAST(qty AS TEXT), who, memo, at FROM dist_log WHERE gone IS NULL
                      ORDER BY at DESC LIMIT 40")->fetchAll();
    return ['boards' => $boards ?: new stdClass(), 'dist' => $dist ?: new stdClass(), 'log' => $log, 'today' => date('Y-m-d')];
}

/** ?api=... の受け口。index.php の先頭から呼ぶ */
function api(string $a): void
{
    $post = $_SERVER['REQUEST_METHOD'] === 'POST';
    $in = $post ? (array)json_decode((string)file_get_contents('php://input'), true) : $_GET;
    // 別サイトのフォームから書き込ませない（独自ヘッダはブラウザが別オリジンから付けられない）
    if ($post && ($_SERVER['HTTP_X_KP'] ?? '') !== '1') { json_out(['error' => 'bad request'], 400); }

    if ($a === 'login') {
        if (!$post) { json_out(['error' => 'POST only'], 405); }
        kp_session();
        if (login_blocked()) { json_out(['ok' => false, 'error' => '間違いが続いたので、10分ほど待ってください'], 429); }
        $ok = (string)cfg('team_pass') !== '' && hash_equals((string)cfg('team_pass'), (string)($in['pass'] ?? ''));
        if ($ok) { session_regenerate_id(true); $_SESSION['kp_ok'] = 1; } else { login_blocked(true); }
        json_out(['ok' => $ok], $ok ? 200 : 403);
    }
    if (!authed()) { json_out(['error' => '合言葉を入れてください', 'login' => true], 401); }

    if (cfg('mode') === 'flyer') { require_once __DIR__ . '/kp_flyer_lib.php'; flyer_api($a, $post, $in); }

    if ($a === 'state') { json_out(state()); }

    if ($a === 'board' && $post) {
        $id = (string)($in['id'] ?? ''); $s = (string)($in['status'] ?? '');
        $who = clip((string)($in['who'] ?? ''), 30); $memo = clip((string)($in['memo'] ?? ''), 200);
        if (!isset(board_ids()[$id]) || !isset(KP_BOARD_STATUS[$s])) { json_out(['error' => '掲示場の番号か状態が正しくありません'], 400); }
        if ($who === '') { json_out(['error' => '記録する人の名前を入れてください'], 400); }
        $p = db(); $at = now();
        $p->prepare('INSERT INTO board_log(board,status,who,memo,at) VALUES(?,?,?,?,?)')->execute([$id, $s, $who, $memo, $at]);
        if ($s === 'none') { $p->prepare('DELETE FROM board_state WHERE id=?')->execute([$id]); }
        else { $p->prepare('INSERT OR REPLACE INTO board_state(id,status,who,at,memo) VALUES(?,?,?,?,?)')->execute([$id, $s, $who, $at, $memo]); }
        json_out(state());
    }

    if ($a === 'board_log') {
        $id = (string)($in['id'] ?? '');
        $st = db()->prepare('SELECT status,who,memo,at FROM board_log WHERE board=? ORDER BY at DESC, id DESC LIMIT 20');
        $st->execute([$id]);
        json_out(['log' => $st->fetchAll()]);
    }

    if ($a === 'dist' && $post) {
        $d = (string)($in['d'] ?? ''); $day = (string)($in['day'] ?? '');
        $qty = (int)($in['qty'] ?? 0);
        $who = clip((string)($in['who'] ?? ''), 30); $memo = clip((string)($in['memo'] ?? ''), 200);
        if (!isset(district_ids()[$d])) { json_out(['error' => '投票区が正しくありません'], 400); }
        if (!valid_day($day) || $day > date('Y-m-d')) { json_out(['error' => '配った日は今日までの日付で入れてください'], 400); }
        if ($qty < 0 || $qty > 100000) { json_out(['error' => '部数は0〜100,000で入れてください'], 400); }
        if ($who === '') { json_out(['error' => '記録する人の名前を入れてください'], 400); }
        db()->prepare('INSERT INTO dist_log(d,day,qty,who,memo,at) VALUES(?,?,?,?,?,?)')->execute([$d, $day, $qty, $who, $memo, now()]);
        json_out(state());
    }

    if ($a === 'dist_log') {
        $st = db()->prepare('SELECT id,day,qty,who,memo,at FROM dist_log WHERE d=? AND gone IS NULL ORDER BY day DESC, id DESC LIMIT 30');
        $st->execute([(string)($in['d'] ?? '')]);
        json_out(['log' => $st->fetchAll()]);
    }

    if ($a === 'dist_del' && $post) {
        // 消した記録も、だれがいつ消したかと一緒に残す（画面と CSV には出さない）
        $who = clip((string)($in['who'] ?? ''), 30);
        if ($who === '') { json_out(['error' => '消す人の名前を入れてください'], 400); }
        db()->prepare('UPDATE dist_log SET gone=?, gone_who=? WHERE id=? AND gone IS NULL')->execute([now(), $who, (int)($in['id'] ?? 0)]);
        json_out(cfg('mode') === 'flyer' ? flyer_state((int)($in['job'] ?? 0)) : state());
    }

    if ($a === 'csv') {
        $kind = (string)($in['kind'] ?? 'boards');
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="kposting-' . ($kind === 'dist' ? 'chirashi' : 'keijijo') . '-' . date('Ymd') . '.csv"');
        $o = fopen('php://output', 'w');
        fwrite($o, "\xEF\xBB\xBF");   // Excel で文字化けさせない
        if ($kind === 'dist') {
            $st = places()['districts'];
            $name = array_column($st, 'station', 'd');
            fputcsv($o, ['投票区', '投票所', '配った日', '部数', '記録した人', 'メモ', '記録日時']);
            foreach (db()->query('SELECT d,day,qty,who,memo,at FROM dist_log WHERE gone IS NULL ORDER BY CAST(d AS INTEGER), day') as $r) {
                fputcsv($o, [$r['d'], $name[$r['d']] ?? '', $r['day'], $r['qty'], cell($r['who']), cell($r['memo']), $r['at']]);
            }
        } else {
            $s = state()['boards'];
            fputcsv($o, ['掲示場', '投票区', '設置場所', '所在地', '状態', '記録した人', '記録日時', 'メモ', '緯度', '経度']);
            foreach (places()['boards'] as $b) {
                $x = $s[$b['id']] ?? ['none', '', '', ''];
                fputcsv($o, [$b['id'], $b['d'], $b['name'], $b['addr'], KP_BOARD_STATUS[$x[0]] ?? $x[0], cell($x[1]), $x[2], cell($x[3]), $b['lat'], $b['lon']]);
            }
        }
        exit;
    }
    json_out(['error' => 'unknown api'], 404);
}
