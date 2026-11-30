"""Extract assignment cells using the photographed table's actual grid boundaries."""
import json
import re
from pathlib import Path
from PIL import Image

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'outputs/ao-masterlist-2026'

def boundaries(image, left, right):
    pixels = image.load()
    ys = [y for y in range(150, image.height - 60)
          if sum(max(pixels[x, y][:3]) < 120 for x in range(left, right)) > (right-left)*.85]
    groups = []
    for y in ys:
        if not groups or y > groups[-1][-1]+1:
            groups.append([])
        groups[-1].append(y)
    return [sum(g)/len(g) for g in groups]

def cell(words, left, right, top, bottom):
    selected = [w for w in words if left < w['x']+w['w']/2 < right and top < w['y']+w['h']/2 < bottom]
    return ' '.join(w['text'] for w in sorted(selected, key=lambda w:(round(w['y']/10),w['x'])))

rows = []
for page in range(2,31):
    source = OUT/f'page-{page}-scaled.json'
    if not source.exists():
        source = OUT/f'page-{page}.json'
    doc = json.loads(source.read_text(encoding='utf-8-sig'))
    original = json.loads((OUT/f'page-{page}.json').read_text(encoding='utf-8-sig'))
    im = Image.open(doc['source']).convert('RGB')
    grid = boundaries(im, 275, 520)
    name_grid = boundaries(im, 550, 850)
    district = ''
    for top,bottom in zip(grid,grid[1:]):
        sid = cell(doc['words'],185,257,top,bottom)
        school = cell(doc['words'],257,535,top,bottom)
        if re.fullmatch(r'\d{6}',sid):
            center=(top+bottom)/2
            nt = max((y for y in name_grid if y<center),default=top)
            nb = min((y for y in name_grid if y>center),default=bottom)
            name = cell(doc['words'],535,863,nt,nb)
            item = cell(original['words'],863,1125,nt,nb)
            rows.append(dict(page=page,school_id=sid,school=school,district=district,name=name,item=item,top=top,bottom=bottom,name_top=nt,name_bottom=nb))
        else:
            heading=cell(doc['words'],114,535,top,bottom)
            if heading and not heading.lower().startswith('area'):
                district=heading
            if sid and any(c.isdigit() for c in sid):
                print('UNPARSED', page,top,repr(sid),repr(school))
(OUT/'extracted.json').write_text(json.dumps(rows,ensure_ascii=False,indent=2),encoding='utf-8')
for row in rows:
    if '--verbose' in __import__('sys').argv:
        print(f"{row['page']:02} {row['school_id']} | {row['name']} | {row['item']}")
print('TOTAL',len(rows))
