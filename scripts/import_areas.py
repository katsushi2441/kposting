#!/usr/bin/env python3
"""国勢調査の小地域（町丁・字等）の境界データから、商用のチラシ配布（mode=flyer）で使う区域のデータを作る。

    ogr2ogr -f GeoJSON -t_srs EPSG:4326 --config SHAPE_ENCODING CP932 towns.geojson r2ka23105.shp
    /usr/bin/python3 scripts/import_areas.py towns.geojson --area 愛知県名古屋市中村区 --out php/data

境界データは政府統計の総合窓口（e-Stat）「境界データダウンロード」の「小地域（町丁・字等）」（shape 形式・世界測地系緯度経度）。
町名（S_NAME）・人口（JINKO）・世帯数（SETAI）が入っている。世帯数は調査時点の値で、配れる戸数ではない。
"""
import argparse
import json
import os


def rounded(c):
    if isinstance(c[0], (int, float)):
        return [round(c[0], 6), round(c[1], 6)]
    out = [rounded(x) for x in c]
    if isinstance(c[0][0], (int, float)):           # 同じ点の続きを落とす
        out = [p for i, p in enumerate(out) if i == 0 or p != out[i - 1]]
    return out


def points(c):
    if isinstance(c[0], (int, float)):
        yield c
    else:
        for x in c:
            yield from points(x)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('geojson')
    ap.add_argument('--area', required=True)
    ap.add_argument('--out', required=True)
    ap.add_argument('--source', default='政府統計の総合窓口（e-Stat）令和2年国勢調査 小地域（町丁・字等）の境界データ')
    ap.add_argument('--source-url', default='https://www.e-stat.go.jp/gis')
    ap.add_argument('--license', default='政府統計の総合窓口（e-Stat）利用規約')
    a = ap.parse_args()
    by, feats, skipped = {}, [], 0
    for f in json.load(open(a.geojson, encoding='utf-8'))['features']:
        p = f['properties']
        if not p.get('S_NAME') or not f.get('geometry'):
            skipped += 1
            continue
        d = str(p['KEY_CODE'])
        geom = {'type': f['geometry']['type'], 'coordinates': rounded(f['geometry']['coordinates'])}
        feats.append({'type': 'Feature', 'properties': {'d': d}, 'geometry': geom})
        x = by.setdefault(d, {'d': d, 'station': p['S_NAME'], 'pop': 0, 'households': 0, 'lon': p['X_CODE'], 'lat': p['Y_CODE'], 'boards': 0, 'has_area': True})
        x['pop'] += int(p.get('JINKO') or 0)        # 飛び地で図形が2つに分かれている町丁は足し合わせる
        x['households'] += int(p.get('SETAI') or 0)
    ds = [by[k] for k in sorted(by)]
    pts = [q for f in feats for q in points(f['geometry']['coordinates'])]
    b = [min(q[0] for q in pts), min(q[1] for q in pts), max(q[0] for q in pts), max(q[1] for q in pts)]
    meta = {'area': a.area, 'bounds': b, 'center': [(b[0] + b[2]) / 2, (b[1] + b[3]) / 2], 'zoom': 12,
            'source': a.source, 'source_url': a.source_url, 'license': a.license}
    os.makedirs(a.out, exist_ok=True)
    for name, v in (('places.json', {'meta': meta, 'boards': [], 'districts': ds}), ('areas.geojson', {'type': 'FeatureCollection', 'features': feats})):
        json.dump(v, open(os.path.join(a.out, name), 'w', encoding='utf-8'), ensure_ascii=False, separators=(',', ':'))
    print(f'{a.area}: 区域 {len(ds)}（名前か形の無い図形 {skipped}） / 人口 {sum(x["pop"] for x in ds):,} / 世帯 {sum(x["households"] for x in ds):,} → {a.out}')


if __name__ == '__main__':
    main()
