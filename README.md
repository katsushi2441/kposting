# Kurage ポスティング記録（kposting）

選挙のポスター掲示場に「だれが・いつ貼ったか」「はがれていないか」を、チームが地図とスマホで記録するシステムです。投票区の区域ごとに、チラシを配った日と部数も記録できます。

- デモ：https://proto.exbridge.jp/kposting/ （東京都町田市のオープンデータ・記録は毎日0時に見本へ戻る）
- PHP 8 と SQLite だけで動きます。常駐プロセスも外部の API も要りません。地図は OpenFreeMap。

## できること

- 掲示場の点を押して「貼った」「はがれ・破損」「未貼付に戻す」。だれが何時に記録したかの履歴が残る
- 近くの未貼付（今の場所から直線距離で近い5か所）
- 投票区を選ぶと、未貼付の掲示場を近い順につないだ回る順を地図に引く（出発点は今の場所、無ければ投票所）
- 投票区ごとのチラシ配布（配った日・部数）。7日以内／30日以内／それより前／記録なしで区域を塗り分け
- 投票区の一覧（貼付の進み具合・最後に配った日・部数の合計）、最近の記録
- CSV で取り出す（掲示場の状態・チラシ配布）。Excel で開ける UTF-8（BOM 付き）
- 合言葉（`team_pass`）で書き込みを限る。30秒ごとに仲間の記録を取り込む

## 置き方

1. `php/` の中身をサーバーの公開フォルダ（例：`/kposting/`）に置く
2. `kp_config.php.example` を `kp_config.php` にして、`team`・`team_pass`・`public_url` を書く
3. `kp_data/` をウェブサーバーが書き込めるようにする（heteml なら FTP で 777）

`.htaccess` で `kp_config.php`・`kp_lib.php`・`kp_data/` は外から読めないようにしてあります。Apache 以外では同じ制限をサーバーの設定で入れてください。

## データの差し替え

画面は `php/data/places.json`（掲示場・投票区）と `php/data/areas.geojson`（投票区の区域）を読みます。

- 町田市：`data/src/` に[町田市オープンデータ「選挙」](https://opendata.city.machida.tokyo.jp/ne/dataset/chizujoho_senkyo)の zip を展開して `/usr/bin/python3 scripts/build_data.py`（ogr2ogr で平面直角座標系 第IX系を緯度経度に直す）
- 緯度経度の入った CSV：`scripts/import_csv.py`。投票区の列か、投票区の区域（GeoJSON）があれば投票区ごとに分ける。例（金沢市の公開データ）：

```
/usr/bin/python3 scripts/import_csv.py 172014_election_poster_place.csv --area 石川県金沢市 \
  --id NO --name ポスター掲示場名称 --addr 所在地 --lat 緯度 --lon 経度 \
  --source "金沢市 選挙ポスター掲示場一覧" --license "CC BY 4.0"
```

## 注意

- 法律の助言ではありません。選挙期間中に配れる文書は公職選挙法で決まっています。配布の可否は選挙管理委員会に確かめてください。
- 距離と回る順は直線で測っています。道順は Google マップへのリンクで見ます。

## ライセンス

MIT（`LICENSE`）。掲示場などのデータは各市区町村のライセンス（町田市は CC BY 4.0）に従い、出典を画面に表示しています。

© 株式会社エクスブリッジ
