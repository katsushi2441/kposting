<?php
/**
 * 商用のチラシ配布（mode=flyer）の API。案件（お客様・チラシ・期間）ごとに、区域の予定部数と配った記録を分ける。
 * 投函しない場所（お断りの建物など）は案件に関係なく全員の地図に出す。
 */
declare(strict_types=1);

function flyer_jobs(): array { return db()->query('SELECT id,client,title,from_day,to_day,token FROM jobs ORDER BY id DESC')->fetchAll(); }
function flyer_job(int $id): ?array { $s = db()->prepare('SELECT * FROM jobs WHERE id=?'); $s->execute([$id]); return $s->fetch() ?: null; }

/** 1つの案件の区域ごとの予定・配った部数・持ち帰った部数・最初と最後の日 */
function flyer_areas(int $job): array
{
    $out = [];
    $s = db()->prepare('SELECT d,plan FROM job_area WHERE job=?'); $s->execute([$job]);
    foreach ($s as $r) { $out[$r['d']] = ['plan' => (int)$r['plan'], 'qty' => 0, 'back' => 0, 'n' => 0, 'first' => null, 'last' => null]; }
    $s = db()->prepare('SELECT d,SUM(qty) qty,SUM(back) back,COUNT(*) n,MIN(day) first,MAX(day) last FROM dist_log WHERE job=? AND gone IS NULL GROUP BY d'); $s->execute([$job]);
    foreach ($s as $r) {
        $out[$r['d']] = ['plan' => $out[$r['d']]['plan'] ?? 0, 'qty' => (int)$r['qty'], 'back' => (int)$r['back'], 'n' => (int)$r['n'], 'first' => $r['first'], 'last' => $r['last']];
    }
    ksort($out);
    return $out;
}

function flyer_state(int $job): array
{
    $jobs = flyer_jobs();
    if (!$job && $jobs) { $job = (int)$jobs[0]['id']; }
    $s = db()->prepare('SELECT id,d,day,qty,back,who,memo,at FROM dist_log WHERE job=? AND gone IS NULL ORDER BY id DESC LIMIT 60'); $s->execute([$job]);
    return ['jobs' => $jobs, 'job' => $job, 'areas' => flyer_areas($job) ?: new stdClass(), 'log' => $s->fetchAll(),
            'nopost' => db()->query('SELECT id,lat,lon,label,reason,who,at FROM no_post WHERE gone IS NULL ORDER BY id')->fetchAll(), 'today' => date('Y-m-d')];
}

function flyer_api(string $a, bool $post, array $in): void
{
    $job = (int)($in['job'] ?? 0); $p = db(); $who = clip((string)($in['who'] ?? ''), 30);
    if ($a === 'state') { json_out(flyer_state($job)); }
    if ($a === 'job' && $post) {
        $c = clip((string)($in['client'] ?? ''), 60); $t = clip((string)($in['title'] ?? ''), 60);
        $f = (string)($in['from_day'] ?? ''); $e = (string)($in['to_day'] ?? '');
        if ($c === '' || $t === '') { json_out(['error' => 'お客様とチラシの名前を入れてください'], 400); }
        if (!valid_day($f) || !valid_day($e) || $f > $e) { json_out(['error' => '配る期間の日付が正しくありません'], 400); }
        $p->prepare('INSERT INTO jobs(client,title,from_day,to_day,token,at) VALUES(?,?,?,?,?,?)')->execute([$c, $t, $f, $e, bin2hex(random_bytes(16)), now()]);
        json_out(flyer_state((int)$p->lastInsertId()));
    }
    if ($a === 'nopost' && $post) {
        $lat = (float)($in['lat'] ?? 0); $lon = (float)($in['lon'] ?? 0); $l = clip((string)($in['label'] ?? ''), 60);
        if ($lat < 20 || $lat > 46 || $lon < 122 || $lon > 154 || $l === '') { json_out(['error' => '場所と名前を入れてください'], 400); }
        if ($who === '') { json_out(['error' => '記録する人の名前を入れてください'], 400); }
        $p->prepare('INSERT INTO no_post(lat,lon,label,reason,who,at) VALUES(?,?,?,?,?,?)')->execute([$lat, $lon, $l, clip((string)($in['reason'] ?? ''), 200), $who, now()]);
        json_out(flyer_state($job));
    }
    if ($a === 'nopost_off' && $post) {
        if ($who === '') { json_out(['error' => '記録する人の名前を入れてください'], 400); }
        $p->prepare('UPDATE no_post SET gone=? WHERE id=? AND gone IS NULL')->execute([now() . ' ' . $who, (int)($in['id'] ?? 0)]);
        json_out(flyer_state($job));
    }
    if (in_array($a, ['plan', 'dist', 'csv'], true)) {
        $J = flyer_job($job);
        if (!$J) { json_out(['error' => '案件を選んでください'], 400); }
        $d = (string)($in['d'] ?? '');
        if ($a !== 'csv' && !isset(district_ids()[$d])) { json_out(['error' => '区域が正しくありません'], 400); }
        if ($a === 'plan' && $post) {
            $n = (int)($in['plan'] ?? 0);
            if ($n < 0 || $n > 100000) { json_out(['error' => '部数は0〜100,000で入れてください'], 400); }
            if ($n === 0) { $p->prepare('DELETE FROM job_area WHERE job=? AND d=?')->execute([$job, $d]); }
            else { $p->prepare('INSERT OR REPLACE INTO job_area(job,d,plan) VALUES(?,?,?)')->execute([$job, $d, $n]); }
            json_out(flyer_state($job));
        }
        if ($a === 'dist' && $post) {
            $day = (string)($in['day'] ?? ''); $q = (int)($in['qty'] ?? 0); $b = (int)($in['back'] ?? 0);
            if (!valid_day($day) || $day > date('Y-m-d')) { json_out(['error' => '配った日は今日までの日付で入れてください'], 400); }
            if ($q < 0 || $q > 100000 || $b < 0 || $b > 100000 || $q + $b === 0) { json_out(['error' => '配った部数か持ち帰った部数を入れてください'], 400); }
            if ($who === '') { json_out(['error' => '記録する人の名前を入れてください'], 400); }
            $p->prepare('INSERT INTO dist_log(d,day,qty,back,who,memo,at,job) VALUES(?,?,?,?,?,?,?,?)')->execute([$d, $day, $q, $b, $who, clip((string)($in['memo'] ?? ''), 200), now(), $job]);
            json_out(flyer_state($job));
        }
        if ($a === 'csv') {
            $name = array_column(places()['districts'], 'station', 'd');
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="haifu-' . $job . '-' . date('Ymd') . '.csv"');
            $o = fopen('php://output', 'w'); fwrite($o, "\xEF\xBB\xBF");
            fputcsv($o, ['お客様', 'チラシ', '区域', '配った日', '配った部数', '持ち帰った部数', '記録した人', 'メモ', '記録日時']);
            $s = $p->prepare('SELECT * FROM dist_log WHERE job=? AND gone IS NULL ORDER BY d,day,id'); $s->execute([$job]);
            foreach ($s as $r) { fputcsv($o, [cell($J['client']), cell($J['title']), $name[$r['d']] ?? $r['d'], $r['day'], $r['qty'], $r['back'], cell($r['who']), cell($r['memo']), $r['at']]); }
            exit;
        }
    }
    if ($a !== 'dist_del') { json_out(['error' => 'unknown api'], 404); }
}
