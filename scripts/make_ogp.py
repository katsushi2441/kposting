#!/usr/bin/env python3
"""kposting の OGP（1200×630）と favicon。数は焼き込まない（ほかの市区町村に差し替えても使える）。
    /usr/bin/python3 scripts/make_ogp.py"""
import os
import random

from PIL import Image, ImageDraw, ImageFont

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
OUT = os.path.join(ROOT, 'php')
B = '/usr/share/fonts/opentype/noto/NotoSansCJK-Bold.ttc'
N = '/usr/share/fonts/opentype/noto/NotoSansCJK-Regular.ttc'
NAVY, BLUE, GREEN, ORANGE, SUB = (20, 33, 61), (29, 78, 216), (4, 120, 87), (234, 88, 12), (91, 102, 118)
MASCOT = '/home/kojima/work/kurage_web/images/kurage-mascot-cutout.png'

im = Image.new('RGB', (1200, 630), (246, 248, 251))
d = ImageDraw.Draw(im)
d.rectangle((0, 0, 1200, 12), fill=BLUE)

# 右：投票区の区切りと掲示場の点（貼った=緑・はがれ=橙・未貼付=白）と回る順の点線
d.rounded_rectangle((650, 70, 1150, 560), radius=22, fill=(255, 255, 255), outline=(221, 227, 234), width=2)
cells = [(670, 90, 900, 300), (900, 90, 1130, 330), (670, 300, 880, 540), (880, 330, 1130, 540)]
fills = [(209, 236, 225), (254, 243, 199), (219, 234, 254), (241, 245, 249)]
for c, f in zip(cells, fills):
    d.rectangle(c, fill=f, outline=(100, 116, 139), width=2)
random.seed(7)
pts = []
for i, c in enumerate(cells):
    for _ in range(7):
        x, y = random.randint(c[0] + 25, c[2] - 25), random.randint(c[1] + 25, c[3] - 25)
        s = 'p' if i == 0 or (i == 1 and random.random() < .5) else 'n'
        if (x, y) and random.random() < .04:
            s = 'd'
        pts.append((x, y, s))
route = sorted((p for p in pts[21:] if p[2] != 'p'), key=lambda p: p[0])
for a, b in zip(route, route[1:]):
    for t in range(0, 20, 2):
        x1 = a[0] + (b[0] - a[0]) * t / 20; y1 = a[1] + (b[1] - a[1]) * t / 20
        x2 = a[0] + (b[0] - a[0]) * (t + 1) / 20; y2 = a[1] + (b[1] - a[1]) * (t + 1) / 20
        d.line((x1, y1, x2, y2), fill=BLUE, width=4)
for x, y, s in pts:
    col = {'p': GREEN, 'd': ORANGE, 'n': (255, 255, 255)}[s]
    d.ellipse((x - 11, y - 11, x + 11, y + 11), fill=col, outline=(255, 255, 255) if s == 'p' else NAVY, width=3)

# 左：見出し
logo = Image.open('/home/kojima/work/exbridge_jp/images/logo-mark-128.png').convert('RGBA').resize((56, 56))
im.paste(logo, (60, 52), logo)
d.text((130, 62), 'Kurage ポスティング記録', font=ImageFont.truetype(B, 28), fill=BLUE)
fb = ImageFont.truetype(B, 50)
for k, t in enumerate(('選挙ポスター掲示場を', '地図とスマホで', 'チームの記録に')):
    d.text((60, 150 + k * 70), t, font=fb, fill=NAVY)
f = ImageFont.truetype(N, 25)
for k, t in enumerate(('だれがいつ貼ったか・はがれの報告', '近くの未貼付と、回る順', '投票区ごとのチラシ配布の記録')):
    d.text((60, 384 + k * 42), '・' + t, font=f, fill=(60, 72, 88))
d.text((60, 545), '市区町村のオープンデータ × 自社のサーバー', font=ImageFont.truetype(N, 22), fill=SUB)
if os.path.exists(MASCOT):
    m = Image.open(MASCOT).convert('RGBA')
    m = m.resize((int(m.width * 150 / m.height), 150))
    im.paste(m, (1150 - m.width + 30, 630 - m.height - 4), m)
im.save(os.path.join(OUT, 'kp_ogp.png'), optimize=True)

# favicon：掲示場の点（緑）と白抜きの枠
fv = Image.new('RGBA', (64, 64), (0, 0, 0, 0))
g = ImageDraw.Draw(fv)
g.rounded_rectangle((4, 4, 60, 60), radius=14, fill=NAVY)
g.ellipse((16, 16, 48, 48), fill=GREEN, outline=(255, 255, 255), width=5)
fv.save(os.path.join(OUT, 'kp_favicon.png'))
print('kp_ogp.png / kp_favicon.png')
