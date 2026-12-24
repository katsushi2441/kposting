<?php
/**
 * Kurage ポスティング記録 — 選挙のポスター掲示場の貼付と、投票区ごとのチラシ配布を、地図でチームの記録にする。
 * 画面は1枚（地図・一覧・記録）。データの読み書きは同じファイルの ?api=...（kp_lib.php）。
 */
declare(strict_types=1);
require __DIR__ . '/kp_lib.php';

if (isset($_GET['api'])) { api((string)$_GET['api']); }
if (cfg('mode') === 'flyer') { require __DIR__ . '/flyer.php'; exit; }

$M = places()['meta'];
$nBoards = count(places()['boards']);
$nDist = count(places()['districts']);
$url = (string)cfg('public_url');
$title = '選挙ポスター掲示場の地図と貼付記録｜Kurage ポスティング記録';
$desc = $M['area'] . 'が公開する選挙ポスター掲示場' . $nBoards . 'か所を地図に載せ、陣営のだれがいつ貼ったか、はがれていないかをスマホで記録する' . (cfg('demo') ? 'デモ' : 'システム') . 'です。' . ($nDist > 1 ? '投票区' . $nDist . '区域ごとのチラシ配布の記録、' : 'チラシ配布の記録、') . '近くの未貼付の掲示場と回る順もわかります。';
$faq = [
    ['掲示場の位置はどこから取っていますか？', $M['area'] . 'がオープンデータ（' . $M['license'] . '）で公開している「ポスター掲示場」「投票区」「投票所」のデータです。市が持つ平面直角座標を緯度経度に直して地図に載せています。'],
    ['ほかの市区町村でも使えますか？', '掲示場の一覧（名称・所在地・緯度経度）があれば差し替えられます。緯度経度の入った CSV を読み込む道具を同梱しています。緯度経度が無い一覧は、住所から位置を付ける作業を当社で請け負います。'],
    ['チラシ配布の記録は何に使いますか？', '選挙のない時期の政策ビラや、お店のチラシのポスティングで、どの投票区にいつ何部配ったかを残し、配っていない区域を色で見つけるためのものです。選挙期間中に配れる文書は公職選挙法で決まっているので、配布の可否は選挙管理委員会に確かめてください。'],
    ['データはどこに保存されますか？', '置いたサーバーの SQLite のファイルだけです。外部のサービスには送りません。記録は CSV で取り出せます。'],
];
$jsonld = [
    ['@context' => 'https://schema.org', '@type' => 'WebSite', 'name' => cfg('site'), 'url' => $url],
    ['@context' => 'https://schema.org', '@type' => 'WebApplication', 'name' => cfg('site'), 'url' => $url, 'applicationCategory' => 'BusinessApplication',
     'operatingSystem' => 'Web', 'description' => $desc, 'publisher' => ['@type' => 'Organization', 'name' => '株式会社エクスブリッジ', 'url' => 'https://exbridge.jp/']],
    ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => array_map(fn($q) => ['@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $q[1]]], $faq)],
];
$boot = ['demo' => (bool)cfg('demo'), 'login' => !authed(), 'team' => (string)cfg('team')];
?><!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= h($title) ?></title>
<meta name="description" content="<?= h($desc) ?>">
<?php if ($url !== ''): ?>
<link rel="canonical" href="<?= h($url) ?>">
<meta property="og:type" content="website"><meta property="og:site_name" content="<?= h(cfg('site')) ?>">
<meta property="og:title" content="<?= h($title) ?>"><meta property="og:description" content="<?= h($desc) ?>">
<meta property="og:url" content="<?= h($url) ?>"><meta property="og:image" content="<?= h($url) ?>kp_ogp.png"><meta property="og:locale" content="ja_JP">
<meta name="twitter:card" content="summary_large_image">
<?php endif; ?>
<script type="application/ld+json"><?= json_encode($jsonld, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?></script>
<link rel="icon" href="kp_favicon.png">
<link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/maplibre-gl/4.7.1/maplibre-gl.css">
<link rel="stylesheet" href="kp.css?v=2">
<?= (string)cfg('track_js') ?>
</head>
<body>
<header class="top">
  <a class="brand" href="./"><img src="https://exbridge.jp/images/logo-mark-128.png" width="30" height="30" alt="株式会社エクスブリッジ"><span><?= h(cfg('site')) ?></span></a>
  <span class="area"><?= h($M['area']) ?><?= cfg('team') ? '・' . h(cfg('team')) : '' ?></span>
</header>
<?php if (cfg('demo')): ?>
<div class="demo-bar">デモです。記録はだれでも書けて、毎日0時を過ぎると見本に戻ります。<?php if (cfg('buy_url')): ?><a href="<?= h(cfg('buy_url')) ?>">導入版（ソースコード付き）</a><?php endif; ?></div>
<?php endif; ?>

<main class="app">
  <section class="stats" aria-label="進み具合">
    <div><b id="st-posted">–</b><span>掲示場 貼付済</span></div>
    <div><b id="st-damaged">–</b><span>はがれ・破損</span></div>
    <div><b id="st-dist">–</b><span>7日以内に配った投票区</span></div>
  </section>

  <nav class="modes" role="tablist">
    <button role="tab" id="m-board" aria-selected="true">ポスター掲示場</button>
    <button role="tab" id="m-dist" aria-selected="false">チラシ配布</button>
    <button role="tab" id="m-list" aria-selected="false">投票区の一覧</button>
    <button role="tab" id="m-log" aria-selected="false">最近の記録</button>
  </nav>

  <div class="work">
    <div class="mapwrap" id="mapwrap">
      <div id="map" aria-label="地図"></div>
      <div class="legend" id="legend"></div>
      <button class="near" id="near">近くの未貼付</button>
    </div>
    <aside class="panel" id="panel" aria-live="polite"></aside>
  </div>

  <div class="tabpage" id="list" hidden></div>
  <div class="tabpage" id="log" hidden></div>

  <div class="whoami">
    <label for="who">記録する人</label>
    <input id="who" maxlength="30" placeholder="例：山田（ボランティア）" autocomplete="name">
    <span class="csv">CSVで取り出す：<a href="?api=csv&amp;kind=boards">掲示場</a>・<a href="?api=csv&amp;kind=dist">チラシ配布</a></span>
  </div>
</main>

<section class="about">
  <h1>選挙のポスター掲示場を、地図とスマホでチームの記録に</h1>
  <p class="lead">選挙のポスターは、市区町村が立てる掲示場に、陣営が自分たちで貼りに回ります。<?= h($M['area']) ?>には<?= $nBoards ?>か所。手分けして回ると、どこを貼り終えたか、はがれた所はどこかが分からなくなります。このシステムは、市が公開している掲示場の位置を地図に載せ、貼った人と時刻をその場で記録して、チーム全員の地図に反映します。</p>
  <div class="feat">
    <div><h2>掲示場ごとに「貼った」を記録</h2><p>地図の点を押して「貼った」「はがれ・破損」を記録します。だれが何時に記録したかの履歴が残り、地図の色が変わります。</p></div>
    <div><h2>近くの未貼付と、回る順</h2><p>今いる場所から近い未貼付の掲示場を5か所出します。投票区を選ぶと、未貼付の掲示場を近い順につないだ回る順を地図に引きます。</p></div>
    <div><h2>投票区ごとのチラシ配布</h2><p>投票区<?= $nDist ?>の区域に、配った日と部数を記録します。7日以内・30日以内・それより前で色を分け、配っていない区域が一目で分かります。</p></div>
    <div><h2>自社のサーバーに置く</h2><p>PHP と SQLite だけで動きます。記録は置いたサーバーにだけ残り、外部のサービスへは送りません。合言葉で書き込みを限れます。</p></div>
  </div>
  <h2 class="faqh">よくある質問</h2>
  <dl class="faq">
<?php foreach ($faq as $q): ?>
    <dt><?= h($q[0]) ?></dt><dd><?= h($q[1]) ?></dd>
<?php endforeach; ?>
  </dl>
  <p class="src">出典：<a href="<?= h($M['source_url']) ?>" rel="noopener"><?= h($M['source']) ?></a>（<?= h($M['license']) ?>）を加工して作成。地図：<a href="https://openfreemap.org/" rel="noopener">OpenFreeMap</a>・© <a href="https://www.openstreetmap.org/copyright" rel="noopener">OpenStreetMap</a> contributors。距離は直線で測っています。</p>
<?php if (cfg('buy_url')): ?>
  <p class="cta"><a class="btn" href="<?= h(cfg('buy_url')) ?>">導入版を見る（Kurage App Store）</a> <a class="btn ghost" href="https://exbridge.jp/ai-it-komon.html?ref=kposting-demo">業務に合わせて作り変える相談</a></p>
<?php endif; ?>
  <p class="foot">© 株式会社エクスブリッジ</p>
</section>

<script>window.KP = <?= json_encode($boot, JSON_UNESCAPED_UNICODE) ?>;</script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/maplibre-gl/4.7.1/maplibre-gl.js"></script>
<script src="kp_app.js?v=4"></script>
</body>
</html>
