<?php
/**
 * お客様に見せる配布の報告（読むだけ）。案件ごとの長いアドレスを知っている人だけが開ける。
 * 記録した人の名前・メモ・持ち帰った理由・投函しない場所は出さない（社内の記録）。
 */
declare(strict_types=1);
require __DIR__ . '/kp_lib.php';
require __DIR__ . '/kp_flyer_lib.php';
header('X-Robots-Tag: noindex, nofollow'); header('Referrer-Policy: no-referrer'); header('Cache-Control: no-store');
$J = cfg('mode') === 'flyer' ? flyer_job((int)($_GET['job'] ?? 0)) : null;
$t = $_GET['t'] ?? '';
if (!$J || !is_string($t) || !hash_equals($J['token'], $t)) { http_response_code(404); exit('このページはありません'); }
$A = flyer_areas((int)$J['id']); $M = places()['meta']; $name = [];
foreach (places()['districts'] as $x) { $name[$x['d']] = $x; }
$plan = array_sum(array_column($A, 'plan')); $qty = array_sum(array_column($A, 'qty'));
$days = array_filter(array_merge(array_column($A, 'first'), array_column($A, 'last')));
// 案件の区域とその周りだけの地図（外部の地図は読まない）
$geo = json_decode((string)file_get_contents(__DIR__ . '/data/areas.geojson'), true)['features'];
$rings = []; $b = [999, 999, -999, -999];
foreach ($geo as $f) {
    $d = $f['properties']['d']; $polys = $f['geometry']['type'] === 'Polygon' ? [$f['geometry']['coordinates']] : $f['geometry']['coordinates'];
    foreach ($polys as $p) { foreach ($p as $r) {
        $rings[] = [$d, $r];
        if (isset($A[$d])) { foreach ($r as $q) { $b = [min($b[0], $q[0]), min($b[1], $q[1]), max($b[2], $q[0]), max($b[3], $q[1])]; } }
    } }
}
$w = 720; $k = cos(deg2rad(($b[1] + $b[3]) / 2)); $sc = $A ? min($w / max(1e-9, ($b[2] - $b[0]) * $k * 1.1), 900 / max(1e-9, ($b[3] - $b[1]) * 1.1)) : 0; $hh = $A ? (int)min(900, max(200, ($b[3] - $b[1]) * 1.1 * $sc)) : 0;
$px = fn($q) => round((($q[0] - ($b[0] + $b[2]) / 2) * $k) * $sc + $w / 2, 1) . ',' . round((($b[1] + $b[3]) / 2 - $q[1]) * $sc + $hh / 2, 1);
?><!doctype html>
<html lang="ja"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>チラシ配布の報告｜<?= h($J['title']) ?></title>
<style>body{margin:0;background:#fff;color:#14213d;font:15px/1.7 "Hiragino Sans","Noto Sans JP",system-ui,sans-serif}main{max-width:760px;margin:0 auto;padding:24px 16px}h1{font-size:22px;margin:0 0 4px}.meta{color:#5b6676;margin:0 0 16px}.sum{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin:0 0 16px}.sum div{border:1px solid #dde3ea;border-radius:10px;padding:8px 12px}.sum b{display:block;font-size:20px}.sum b.day{font-size:14px;white-space:nowrap}.sum span{font-size:12px;color:#5b6676}svg{width:100%;height:auto;border:1px solid #dde3ea;border-radius:10px;background:#f6f8fb}table{border-collapse:collapse;width:100%;margin-top:16px;font-size:14px}th,td{border-bottom:1px solid #dde3ea;padding:6px 8px;text-align:left}td.n,th.n{text-align:right}.src{font-size:12px;color:#5b6676}@media print{main{padding:0}}</style></head><body><main>
<h1>チラシ配布の報告</h1>
<p class="meta"><?= h($J['client']) ?> 様／<?= h($J['title']) ?><br>予定の期間 <?= h($J['from_day']) ?> 〜 <?= h($J['to_day']) ?>・<?= h($M['area']) ?>・<?= h(date('Y-m-d H:i')) ?> 時点</p>
<section class="sum"><div><b><?= number_format($qty) ?></b><span>配った部数</span></div><div><b><?= number_format($plan) ?></b><span>予定の部数</span></div><div><b class="day"><?= $days ? h(min($days)) . '<br>〜 ' . h(max($days)) : '—' ?></b><span>配った日</span></div></section>
<?php if ($A): ?><svg viewBox="0 0 <?= $w ?> <?= $hh ?>" role="img" aria-label="配布した区域の地図"><?php foreach ($rings as [$d, $r]):
    $a = $A[$d] ?? null; $c = !$a ? '#ffffff' : (!$a['qty'] ? '#fcd9a0' : ($a['plan'] && $a['qty'] < $a['plan'] ? '#a9cdfb' : '#7c9aea')); ?><polygon points="<?= implode(' ', array_map($px, $r)) ?>" fill="<?= $c ?>" stroke="#8a94a3" stroke-width="0.7"/><?php endforeach; ?></svg>
<p class="src">濃い青＝予定まで配った／薄い青＝途中／橙＝予定・まだ</p><?php endif; ?>
<table><thead><tr><th>区域</th><th class="n">予定</th><th class="n">配った部数</th><th>配った日</th></tr></thead><tbody>
<?php foreach ($A as $d => $a): ?><tr><td><?= h($name[$d]['station'] ?? $d) ?></td><td class="n"><?= number_format($a['plan']) ?></td><td class="n"><?= number_format($a['qty']) ?></td><td><?= $a['last'] ? h($a['first'] === $a['last'] ? $a['last'] : $a['first'] . ' 〜 ' . $a['last']) : '—' ?></td></tr>
<?php endforeach; ?></tbody></table>
<p class="src">部数は、配布した者が区域ごとに入れた記録を合計したものです。来店や問い合わせの数を示すものではありません。<br>区域の形：<?= h($M['source']) ?>（<?= h($M['source_url']) ?>）を加工して作成。</p>
</main></body></html>
