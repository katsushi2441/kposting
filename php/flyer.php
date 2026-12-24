<?php
/** 商用のチラシ配布の画面（kp_config.php の mode が flyer のとき、index.php から読む）。社内で使う画面なので検索には載せない */
declare(strict_types=1);
if (!function_exists('cfg')) { http_response_code(404); exit; }
header('X-Robots-Tag: noindex, nofollow');
$M = places()['meta'];
$login = !authed();   // セッションは HTML を出し始める前に確かめる
?><!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow">
<title>チラシ配布の記録｜<?= h(cfg('site')) ?></title>
<link rel="icon" href="kp_favicon.png">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/maplibre-gl/4.7.1/maplibre-gl.css">
<link rel="stylesheet" href="kp.css?v=2">
<style>.jobbar{display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-bottom:10px}.jobbar select{border:1px solid var(--line);border-radius:8px;padding:6px 8px;background:#fff;max-width:100%;font:inherit}.jobbar a,.jobbar button{font-size:14px}.jobbar button{border:1px solid var(--line);background:#fff;border-radius:8px;padding:6px 12px;cursor:pointer}</style>
</head>
<body>
<header class="top"><a class="brand" href="./"><img src="https://exbridge.jp/images/logo-mark-128.png" width="30" height="30" alt=""><span><?= h(cfg('site')) ?></span></a>
<span class="area"><?= h($M['area']) ?><?= cfg('team') ? '・' . h(cfg('team')) : '' ?></span></header>
<main class="app">
  <div class="jobbar"><label for="job">案件</label><select id="job"></select><button id="newjob">案件を足す</button><a id="report" target="_blank" rel="noopener" hidden>お客様に見せる報告</a><a id="csv" hidden>CSV</a></div>
  <section class="stats" aria-label="進み具合">
    <div><b id="st-qty">–</b><span>配った部数／予定</span></div><div><b id="st-area">–</b><span>配った区域／予定の区域</span></div><div><b id="st-back">–</b><span>持ち帰った部数</span></div>
  </section>
  <nav class="modes" role="tablist"><button role="tab" id="m-map" aria-selected="true">地図</button><button role="tab" id="m-list" aria-selected="false">区域の一覧</button><button role="tab" id="m-log" aria-selected="false">配布の記録</button></nav>
  <div class="work"><div class="mapwrap"><div id="map" aria-label="地図"></div><div class="legend" id="legend"></div><button class="near" id="addno">投函しない場所を足す</button></div><aside class="panel" id="panel" aria-live="polite"></aside></div>
  <div class="tabpage" id="list" hidden></div><div class="tabpage" id="log" hidden></div>
  <div class="whoami"><label for="who">記録する人</label><input id="who" maxlength="30" placeholder="例：配布員3" autocomplete="off"></div>
  <p class="src">区域と世帯数：<a href="<?= h($M['source_url']) ?>" rel="noopener"><?= h($M['source']) ?></a>を加工して作成。地図：<a href="https://openfreemap.org/" rel="noopener">OpenFreeMap</a>・© <a href="https://www.openstreetmap.org/copyright" rel="noopener">OpenStreetMap</a> contributors。世帯数は調査時点の値で、配れる戸数ではありません。</p>
</main>
<script>window.KP = <?= json_encode(['login' => $login], JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/maplibre-gl/4.7.1/maplibre-gl.js"></script>
<script src="kp_flyer.js?v=1"></script>
</body>
</html>
