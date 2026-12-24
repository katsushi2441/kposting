#!/usr/bin/env python3
"""選挙向け（election）とチラシ向け（flyer）の API・お客様向けの報告を、写しのフォルダと空のデータベースで確かめる。

    /usr/bin/python3 scripts/test_api.py                          # php の内蔵サーバーを自分で起動して試す

手元の kp_config.php と kp_data は使わない（写しに含めない）。見本の区域は、この中で作る4つの四角。
"""
import datetime
import http.cookiejar
import json
import os
import shutil
import socket
import sqlite3
import subprocess
import sys
import tempfile
import time
import urllib.error
import urllib.request

PHP = os.path.join(os.path.dirname(os.path.dirname(os.path.abspath(__file__))), 'php')
TODAY = datetime.date.today()
DAY = lambda n: (TODAY - datetime.timedelta(days=n)).isoformat()
NG = []


def ok(name, v):
    print(('OK  ' if v else 'NG  ') + name)
    if not v:
        NG.append(name)


def client(base):
    o = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(http.cookiejar.CookieJar()))

    def c(path, body=None, head=None, full=False):
        h = {'Content-Type': 'application/json', 'X-KP': '1', **(head or {})}
        r = urllib.request.Request(base + path, json.dumps(body).encode() if body is not None else None, h)
        try:
            x = o.open(r)
        except urllib.error.HTTPError as e:
            x = e
        t = x.read().decode('utf-8-sig')
        if full:
            return x.status, t, x.headers
        try:
            return x.status, json.loads(t)
        except ValueError:
            return x.status, t
    return c


def put(root, name, conf, areas=False):
    d = os.path.join(root, name)
    shutil.copytree(PHP, d, ignore=shutil.ignore_patterns('kp_config.php', '*.sqlite*', '*.bak'))
    open(os.path.join(d, 'kp_config.php'), 'w').write('<?php return ' + conf + ';')
    if areas:
        ds, fs = [], []
        for i, (n, hh) in enumerate((('一丁目', 131), ('二丁目', 242), ('三丁目', 173), ('四丁目', 0))):
            x, y = 136.84 + i * 0.01, 35.17
            ds.append({'d': f'00{i}', 'station': '見本町' + n, 'pop': hh * 2, 'households': hh, 'lon': x, 'lat': y, 'boards': 0, 'has_area': True})
            fs.append({'type': 'Feature', 'properties': {'d': f'00{i}'}, 'geometry': {'type': 'Polygon', 'coordinates': [[[x, y], [x + .01, y], [x + .01, y + .01], [x, y + .01], [x, y]]]}})
        meta = {'area': '見本市', 'bounds': [136.84, 35.17, 136.88, 35.18], 'center': [136.86, 35.175], 'zoom': 12, 'source': '見本', 'source_url': 'https://example.com/', 'license': '見本'}
        json.dump({'meta': meta, 'boards': [], 'districts': ds}, open(os.path.join(d, 'data/places.json'), 'w'))
        json.dump({'type': 'FeatureCollection', 'features': fs}, open(os.path.join(d, 'data/areas.geojson'), 'w'))
    return d


def election(base, root):
    c = client(base)
    ok('合言葉で入れる', c('/a/?api=login', {'pass': 'pass-a'})[0] == 200 and c('/a/?api=state')[0] == 200)
    ok('同じホストの別の置き場所には入れない', c('/b/?api=state')[0] == 401)
    x = client(base)
    codes = [x('/b/?api=login', {'pass': 'z'})[0] for _ in range(11)]
    ok('合言葉の間違いは10回まで', codes == [403] * 10 + [429])
    ck = lambda h: client(base)('/a/?api=login', {'pass': 'pass-a'}, h, True)[2].get_all('Set-Cookie')[-1].lower()
    ok('https のときだけ Cookie に Secure', 'secure' in ck({'X-Forwarded-Proto': 'https'}) and 'secure' not in ck({}))
    ok('入る前とあとの画面に PHP の警告が出ない', all('Warning' not in k('/a/')[1] for k in (c, client(base))))
    ok('無い日付は断る', c('/a/?api=dist', {'d': '1', 'day': '2026-02-31', 'qty': 1, 'who': 'a'})[0] == 400)
    s, j = c('/a/?api=dist', {'d': '1', 'day': DAY(1), 'qty': 300, 'who': '=1+1'})
    ok('投票区の配布を記録', s == 200 and j['dist']['1']['qty'] == 300)
    ok('CSV は式にならない', "'=1+1" in c('/a/?api=csv&kind=dist')[1])
    ok('名前なしでは消せない', c('/a/?api=dist_del', {'id': 1})[0] == 400)
    s, j = c('/a/?api=dist_del', {'id': 1, 'who': 'b'})
    ok('消すと合計・記録・CSV から外れる', s == 200 and not j['dist'] and "'=1+1" not in c('/a/?api=csv&kind=dist')[1])
    r = sqlite3.connect(os.path.join(root, 'a/kp_data/kposting.sqlite')).execute('SELECT qty,gone_who FROM dist_log WHERE id=1').fetchone()
    ok('だれが消したかはデータベースに残る', r == (300, 'b'))
    bid = json.load(open(os.path.join(PHP, 'data/places.json')))['boards'][0]['id']
    ok('掲示場の記録', c('/a/?api=board', {'id': bid, 'status': 'posted', 'who': 'a'})[1]['boards'][bid][0] == 'posted')
    ok('選挙向けでは報告のページは無い', c('/a/report.php?job=1&t=')[0] == 404)


def old_db(base, root):
    """前の版のデータベース（案件・取り消しの列が無い）が、そのまま開ける"""
    p = os.path.join(root, 'old/kp_data/kposting.sqlite')
    q = sqlite3.connect(p)
    q.executescript("""CREATE TABLE meta(k TEXT PRIMARY KEY, v TEXT);
CREATE TABLE board_state(id TEXT PRIMARY KEY, status TEXT NOT NULL, who TEXT, at TEXT, memo TEXT);
CREATE TABLE board_log(id INTEGER PRIMARY KEY, board TEXT NOT NULL, status TEXT NOT NULL, who TEXT, memo TEXT, at TEXT);
CREATE TABLE dist_log(id INTEGER PRIMARY KEY, d TEXT NOT NULL, day TEXT NOT NULL, qty INTEGER NOT NULL DEFAULT 0, who TEXT, memo TEXT, at TEXT);
INSERT INTO dist_log(d,day,qty,who,memo,at) VALUES('1','2026-01-10',120,'前の人','前のメモ','2026-01-10 10:00:00');""")
    q.commit(); q.close()
    c = client(base)
    s, j = c('/old/?api=state')
    ok('前の版の記録がそのまま出る', s == 200 and j['dist']['1'] == {'last': '2026-01-10', 'qty': 120, 'n': 1})
    s, j = c('/old/?api=dist', {'d': '1', 'day': DAY(0), 'qty': 30, 'who': '今の人'})
    ok('前の版の記録に続けて足せる', s == 200 and j['dist']['1']['qty'] == 150)


def flyer(base, root):
    f, out = client(base), client(base)
    ok('合言葉なしでは記録を見られない', f('/f/?api=state')[0] == 401 and f('/f/?api=csv&job=1')[0] == 401)
    ok('入る前の画面', '"login":true' in f('/f/')[1] and 'Warning' not in f('/f/')[1])
    f('/f/?api=login', {'pass': 't1'})
    ok('入ったあとの画面', '"login":false' in f('/f/')[1] and 'Warning' not in f('/f/')[1])
    new = lambda c, t: f('/f/?api=job', {'client': c, 'title': t, 'from_day': DAY(5), 'to_day': DAY(0)})[1]
    ja, jb = new('見本の学習塾', '冬期講習<b>'), new('見本の生花店', '年末のチラシ')
    a, b = ja['job'], jb['job']
    tok = {j['id']: j['token'] for j in jb['jobs']}
    ok('報告のアドレスは案件ごとに別の32文字', len(tok[a]) == 32 and tok[a] != tok[b])
    f('/f/?api=plan', {'job': a, 'd': '000', 'plan': 100}); f('/f/?api=plan', {'job': a, 'd': '001', 'plan': 190})
    f('/f/?api=dist', {'job': a, 'd': '000', 'day': DAY(2), 'qty': 100, 'who': '配布員いちろう', 'memo': '社内のメモ書き'})
    f('/f/?api=dist', {'job': a, 'd': '001', 'day': DAY(1), 'qty': 150, 'back': 40, 'who': '配布員じろう'})
    f('/f/?api=dist', {'job': b, 'd': '000', 'day': DAY(1), 'qty': 777, 'who': '配布員じろう'})
    s, j = f('/f/?api=dist', {'job': b, 'd': '000', 'day': DAY(1), 'qty': 555, 'who': '配布員じろう'})
    s, j = f('/f/?api=dist_del', {'job': b, 'id': j['log'][0]['id'], 'who': '配布員じろう'})
    ok('取り消した記録は合計から外れる', j['areas']['000']['qty'] == 777)
    s, j = f(f'/f/?api=state&job={a}')
    ok('2つの案件の部数が混ざらない', j['areas']['000']['qty'] == 100 and j['areas']['001'] == {'plan': 190, 'qty': 150, 'back': 40, 'n': 1, 'first': DAY(1), 'last': DAY(1)})
    s, j = f('/f/?api=nopost', {'job': a, 'lat': 35.1715, 'lon': 136.8443, 'label': '見本マンション', 'reason': 'はり紙で投函お断り', 'who': '配布員いちろう'})
    ok('投函しない場所はどの案件にも出る', len(j['nopost']) == 1 and len(f(f'/f/?api=state&job={b}')[1]['nopost']) == 1)
    csv = f(f'/f/?api=csv&job={a}')[1]
    ok('CSV は選んだ案件だけ', '見本の学習塾' in csv and '生花店' not in csv and '777' not in csv)
    s, r, h = out(f'/f/report.php?job={a}&t={tok[a]}', full=True)
    ok('報告は合言葉なしで、長いアドレスで開く', s == 200 and '<polygon' in r and '見本町一丁目' in r and '>250<' in r)
    ok('報告に、人の名前・メモ・投函しない場所・理由・ほかの案件・持ち帰りが出ない',
       all(w not in r for w in ('配布員', 'いちろう', 'メモ書き', '見本マンション', 'はり紙', '生花店', '年末', '777', '555', '持ち帰', tok[b])))
    ok('報告は文字をそのまま出す（タグにしない）', '冬期講習&lt;b&gt;' in r and '冬期講習<b>' not in r)
    ok('報告は検索に載せない・残さない', 'noindex' in h['X-Robots-Tag'] and 'no-store' in h['Cache-Control'] and h['Referrer-Policy'] == 'no-referrer')
    bad = [f'job={b}&t={tok[a]}', f'job={a}', f'job={a}&t=', f'job={a}&t={tok[a][:-1]}', f'job={a}&t[]={tok[a]}', f't={tok[a]}', f'job=99&t={tok[a]}']
    ok('長いアドレスを知らないと開けない', all(out(f'/f/report.php?{q}')[0] == 404 for q in bad))
    ok('チラシの画面のファイルを直接は開けない', out('/f/flyer.php')[0] in (403, 404))


def main():
    root = tempfile.mkdtemp(prefix='kposting_test_')
    put(root, 'a', "['team_pass'=>'pass-a']"); put(root, 'b', "['team_pass'=>'pass-b']"); put(root, 'old', '[]')
    put(root, 'f', "['mode'=>'flyer','team_pass'=>'t1']", True); put(root, 'demo', "['demo'=>true]")
    with socket.socket() as s:
        s.bind(('127.0.0.1', 0)); port = s.getsockname()[1]
    p = subprocess.Popen(['php', '-d', 'output_buffering=0', '-d', 'display_errors=1', '-S', f'127.0.0.1:{port}', '-t', root], stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL)
    try:
        time.sleep(1); base = f'http://127.0.0.1:{port}'
        election(base, root); old_db(base, root); flyer(base, root)
        s, j = client(base)('/demo/?api=state')
        ok('デモは見本の記録で始まる', s == 200 and len(j['dist']) > 0 and len(j['boards']) > 0)
    finally:
        p.terminate(); p.wait(); shutil.rmtree(root)
    print('NG ' + str(len(NG)) if NG else 'すべて OK')
    return 1 if NG else 0


if __name__ == '__main__':
    sys.exit(main())
