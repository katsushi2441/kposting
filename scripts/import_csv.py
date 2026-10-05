#!/usr/bin/env python3
"""緯度経度の入った掲示場の CSV から、画面が読む php/data/places.json（と areas.geojson）を作る。

    /usr/bin/python3 scripts/import_csv.py 掲示場.csv --area 石川県金沢市 \
        --id NO --name ポスター掲示場名称 --addr 所在地 --lat 緯度 --lon 経度 \
        [--district 投票区の列] [--areas 投票区.geojson --areas-key 投票区の属性名] \
        [--source "金沢市 選挙ポスター掲示場一覧" --source-url https://... --license "CC BY 4.0"]

投票区の分け方は次のどれか:
  --district   CSV に投票区の列がある
  --areas      投票区の区域（GeoJSON・緯度経度）があれば、掲示場がどの区域に入るかで分ける
  どちらも無い  全部を「1」にまとめる（チラシ配布は市全体で1区域になる）
文字コードは UTF-8（BOM 付き可）か Shift_JIS。
"""
import argparse
import csv
import io
import json
import os

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, 'php', 'data')


def read_csv(path):
    raw = open(path, 'rb').read()
    for enc in ('utf-8-sig', 'cp932'):
        try:
            return list(csv.DictReader(io.StringIO(raw.decode(enc))))
        except UnicodeDecodeError:
            continue
    raise SystemExit('文字コードが読めません（UTF-8 か Shift_JIS にしてください）')


def in_ring(x, y, ring):
    inside = False
    for i in range(len(ring)):
        x1, y1 = ring[i - 1][:2]
        x2, y2 = ring[i][:2]
        if (y1 > y) != (y2 > y) and x < (x2 - x1) * (y - y1) / (y2 - y1) + x1:
            inside = not inside
    return inside


def in_geom(x, y, g):
    polys = [g['coordinates']] if g['type'] == 'Polygon' else g['coordinates']
    return any(in_ring(x, y, p[0]) and not any(in_ring(x, y, h) for h in p[1:]) for p in polys)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('csv')
    ap.add_argument('--area', required=True, help='画面に出す地域名（例: 石川県金沢市）')
    for k in ('id', 'name', 'addr', 'lat', 'lon'):
        ap.add_argument('--' + k, required=True, help=f'{k} の列名')
    ap.add_argument('--district')
    ap.add_argument('--areas')
    ap.add_argument('--areas-key')
    ap.add_argument('--source', default='')
    ap.add_argument('--source-url', default='')
    ap.add_argument('--license', default='')
    ap.add_argument('--out', default=OUT, help='書き出し先（既定: php/data）')
    a = ap.parse_args()

    areas = []
    if a.areas:
        if not a.areas_key:
            raise SystemExit('--areas には --areas-key（投票区の番号の属性名）も要ります')
        areas = [{'type': 'Feature', 'properties': {'d': str(f['properties'][a.areas_key])}, 'geometry': f['geometry']}
                 for f in json.load(open(a.areas, encoding='utf-8'))['features']]

    boards, skipped = [], 0
    for r in read_csv(a.csv):
        try:
            lat, lon = float(r[a.lat]), float(r[a.lon])
        except (KeyError, ValueError):
            skipped += 1
            continue
        if a.district:
            d = str(r[a.district]).strip()
        elif areas:
            d = next((f['properties']['d'] for f in areas if in_geom(lon, lat, f['geometry'])), '0')
        else:
            d = '1'
        bid = str(r[a.id]).strip()
        boards.append({'id': bid if '-' in bid or not (a.district or areas) else f'{d}-{bid}', 'd': d,
                       'name': r[a.name].strip(), 'addr': r[a.addr].strip(), 'lon': round(lon, 6), 'lat': round(lat, 6)})
    if len({b['id'] for b in boards}) != len(boards):
        raise SystemExit('掲示場の番号が重なっています（--id の列を確かめてください）')

    def key(s):
        return (0, int(s)) if s.isdigit() else (1, s)
    districts = []
    for d in sorted({b['d'] for b in boards}, key=key):
        bs = [b for b in boards if b['d'] == d]
        districts.append({'d': d, 'station': '' if d != '0' else '区域の外', 'lon': None, 'lat': None, 'boards': len(bs),
                          'has_area': any(f['properties']['d'] == d for f in areas)})
    lons, lats = [b['lon'] for b in boards], [b['lat'] for b in boards]
    meta = {'area': a.area, 'center': [sum(lons) / len(lons), sum(lats) / len(lats)], 'zoom': 11,
            'source': a.source, 'source_url': a.source_url, 'license': a.license}
    OUTD = a.out
    os.makedirs(OUTD, exist_ok=True)
    json.dump({'meta': meta, 'boards': boards, 'districts': districts},
              open(os.path.join(OUTD, 'places.json'), 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':'))
    json.dump({'type': 'FeatureCollection', 'features': areas},
              open(os.path.join(OUTD, 'areas.geojson'), 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':'))
    print(f'{a.area}: 掲示場 {len(boards)}（読めなかった行 {skipped}） / 投票区 {len(districts)} → {OUTD}')


if __name__ == '__main__':
    main()
