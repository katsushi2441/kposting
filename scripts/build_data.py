#!/usr/bin/env python3
"""町田市のオープンデータ（選挙：ポスター掲示場・投票区・投票所）から、画面が読む JSON を作る。

    /usr/bin/python3 scripts/build_data.py            # data/src/ のシェープファイル → php/data/*.json

元データ: 町田市オープンデータ「選挙」 https://opendata.city.machida.tokyo.jp/ne/dataset/chizujoho_senkyo
  （CC BY 4.0・平面直角座標系 第IX系 EPSG:6677）。ogr2ogr で緯度経度（EPSG:4326）に直してから詰める。

ほかの市区町村のデータに差し替えるときは、同じ形の JSON を作ればよい（README の「データの差し替え」）。
緯度経度の入った CSV なら scripts/import_csv.py が使える。
"""
import json
import os
import subprocess
import tempfile

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
SRC = os.path.join(ROOT, 'data', 'src')
OUT = os.path.join(ROOT, 'php', 'data')
SRS = 'EPSG:6677'


def to_geojson(shp, simplify=None):
    with tempfile.TemporaryDirectory() as td:
        out = os.path.join(td, 'x.geojson')
        cmd = ['ogr2ogr', '-f', 'GeoJSON', '-s_srs', SRS, '-t_srs', 'EPSG:4326',
               '-lco', 'COORDINATE_PRECISION=6', out, shp]
        if simplify:
            cmd[1:1] = ['-simplify', str(simplify)]
        subprocess.run(cmd, check=True)
        return json.load(open(out, encoding='utf-8'))['features']


def clean(s):
    return (s or '').replace('　', ' ').strip()


def main():
    os.makedirs(OUT, exist_ok=True)
    stations = {}
    for f in to_geojson(os.path.join(SRC, '投票所', '投票所.shp')):
        p = f['properties']
        lon, lat = f['geometry']['coordinates']
        stations[str(int(p['投票区']))] = {'name': clean(p['投票所']), 'lon': lon, 'lat': lat}

    boards = []
    for f in to_geojson(os.path.join(SRC, 'ポスター掲示場', 'ポスター掲示場.shp')):
        p = f['properties']
        lon, lat = f['geometry']['coordinates']
        bid = clean(p['掲示場'])
        d = bid.split('-')[0]
        note = ' '.join(x for x in (clean(p['設置上']), clean(p['備考'])) if x)
        boards.append({'id': bid, 'd': d, 'name': clean(p['設置場']), 'addr': '町田市' + clean(p['設置場2']),
                       'lon': lon, 'lat': lat, **({'note': note} if note else {})})
    boards.sort(key=lambda b: tuple(int(x) for x in b['id'].split('-')))

    polys = []
    for f in to_geojson(os.path.join(SRC, '投票区', '2025年度.shp'), simplify=2):
        no = str(f['properties']['管理番'])
        polys.append({'type': 'Feature', 'properties': {'d': no}, 'geometry': f['geometry']})

    districts = []
    for no in sorted({b['d'] for b in boards} | set(stations), key=int):
        st = stations.get(no, {})
        districts.append({'d': no, 'station': st.get('name', ''), 'lon': st.get('lon'), 'lat': st.get('lat'),
                          'boards': sum(1 for b in boards if b['d'] == no),
                          'has_area': any(x['properties']['d'] == no for x in polys)})

    meta = {
        'area': '東京都町田市',
        'center': [139.4385, 35.5485], 'zoom': 11.2,
        'source': '町田市オープンデータ「選挙」（ポスター掲示場・投票区（2025年度）・投票所）',
        'source_url': 'https://opendata.city.machida.tokyo.jp/ne/dataset/chizujoho_senkyo',
        'license': 'CC BY 4.0',
    }
    json.dump({'meta': meta, 'boards': boards, 'districts': districts},
              open(os.path.join(OUT, 'places.json'), 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':'))
    json.dump({'type': 'FeatureCollection', 'features': polys},
              open(os.path.join(OUT, 'areas.geojson'), 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':'))
    print(f'掲示場 {len(boards)} / 投票区 {len(districts)}（区域の形 {len(polys)}） / 投票所 {len(stations)}')
    missing = [d['d'] for d in districts if not d['has_area']]
    if missing:
        print('区域の形が無い投票区:', ', '.join(missing))


if __name__ == '__main__':
    main()
