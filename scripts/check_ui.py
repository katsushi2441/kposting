#!/usr/bin/env python3
"""画面を端末幅で撮り、横はみ出し・JSのエラー・主な操作を確かめる。

    /usr/bin/python3 scripts/check_ui.py http://127.0.0.1:18394/ outputs/shots
"""
import os
import sys

from playwright.sync_api import sync_playwright

base, out = sys.argv[1], sys.argv[2]
os.makedirs(out, exist_ok=True)
with sync_playwright() as p:
    br = p.chromium.launch(args=['--use-gl=angle', '--use-angle=swiftshader', '--enable-unsafe-swiftshader'])
    for w in (320, 390, 1280):
        pg = br.new_page(viewport={'width': w, 'height': 860 if w > 500 else 780}, device_scale_factor=1)
        errs = []
        pg.on('pageerror', lambda e: errs.append(str(e)))
        pg.on('console', lambda m: m.type == 'error' and errs.append(m.text))
        pg.goto(base, wait_until='networkidle')
        pg.wait_for_timeout(2500)
        sw = pg.evaluate('document.documentElement.scrollWidth')
        pg.screenshot(path=f'{out}/{w}-top.png')
        pg.fill('#who', 'テスト')
        pg.click('#panel .rlist button')               # 未貼付が多い投票区
        pg.wait_for_timeout(1200)
        pg.click('#d-route')
        pg.wait_for_timeout(1500)
        route = pg.inner_text('#d-route-note')
        pg.screenshot(path=f'{out}/{w}-district.png', full_page=w > 500)
        pg.click('#d-boards button')                   # 回る順の1番目の掲示場
        pg.wait_for_timeout(1200)
        pg.click('#panel .acts .ok')                   # 貼った
        pg.wait_for_timeout(1200)
        badge = pg.inner_text('#panel .badge')
        pg.screenshot(path=f'{out}/{w}-board.png', full_page=w > 500)
        pg.click('#m-dist')
        pg.wait_for_timeout(1500)
        pg.screenshot(path=f'{out}/{w}-dist.png')
        pg.click('#m-list')
        pg.wait_for_timeout(500)
        sw2 = pg.evaluate('document.documentElement.scrollWidth')
        pg.screenshot(path=f'{out}/{w}-list.png')
        print(f'{w}px: scrollWidth={sw}/{sw2} route="{route}" badge={badge} errors={errs[:3]}')
        pg.close()
    br.close()
