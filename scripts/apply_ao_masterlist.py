"""Apply the reviewed SY 2026-2027 source to local SQLite, with a consistent backup.

Default: dry run. Use --apply to commit. Run only after prepare_ao_masterlist.py.
Keeps unrelated personnel and unresolved source entries unchanged.
"""
import collections
import datetime
import hashlib
import html
import json
import re
import sqlite3
import sys
from pathlib import Path

ROOT=Path(__file__).resolve().parents[1]
OUT=ROOT/'outputs/ao-masterlist-2026'
sys.stdout.reconfigure(encoding='utf-8')

def run():
    apply='--apply' in sys.argv
    rows=json.loads((OUT/'prepared.json').read_text(encoding='utf-8'))
    stamp=datetime.datetime.now().strftime('%Y%m%d-%H%M%S')
    db=sqlite3.connect(ROOT/'data/dcp_monitor.sqlite')
    db.row_factory=sqlite3.Row
    db.execute('PRAGMA foreign_keys=ON')
    backup=None
    if apply:
        backup=OUT/f'before-ao-update-{stamp}.sqlite'
        with sqlite3.connect(backup) as dest:
            db.backup(dest)
    original={p['id']:dict(p) for p in db.execute('SELECT * FROM school_personnel')}
    schools={str(s['school_id']):s['id'] for s in db.execute('SELECT id,school_id FROM schools')}
    columns=[p['name'] for p in db.execute('PRAGMA table_info(school_personnel)')]
    ready=[r for r in rows if r['status']=='ready']
    assert len(rows)==1247 and len(ready)>=1100, 'Unexpected or incomplete extraction'
    assert len({r['school_id'] for r in ready})==len(ready),'Conflicting target schools'
    for r in ready:
        assert schools.get(r['school_id'])==r['school_db_id'], 'School changed since review'
        assert not r['item'] or re.fullmatch(r'OSEC-DECSB-ADOF2-\d{6}-\d{4}',r['item']), r
        if r['match_id']:
            assert r['match_id'] in original, 'Matched personnel missing'
    db.execute('BEGIN IMMEDIATE')
    audit=[]
    try:
        db.execute('''CREATE TABLE IF NOT EXISTS ao_masterlist_assignments (
            school_year TEXT NOT NULL, school_id INTEGER NOT NULL, full_name TEXT NOT NULL,
            final_item_assignment TEXT, source_page INTEGER NOT NULL, personnel_id INTEGER NOT NULL,
            updated_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY(school_year,school_id),
            FOREIGN KEY(school_id) REFERENCES schools(id),
            FOREIGN KEY(personnel_id) REFERENCES school_personnel(id))''')
        # Reuse a person's existing row on a destination; clone only for extra shared assignments.
        targets=collections.defaultdict(list)
        for r in ready:
            targets[r['match_id'] or ('new:'+r['name'])].append(r)
        claimed=set()
        for group,assignments in targets.items():
            base=original.get(group,{})
            for r in sorted(assignments,key=lambda r:0 if base.get('school_id')==r['school_db_id'] else 1):
                existing=db.execute('SELECT personnel_id FROM ao_masterlist_assignments WHERE school_year=? AND school_id=?',('2026-2027',r['school_db_id'])).fetchone()
                if existing:
                    previous=db.execute('SELECT * FROM school_personnel WHERE id=?',(existing[0],)).fetchone()
                    if previous and previous['full_name']==r['name'] and previous['school_id']==r['school_db_id']:
                        audit.append(dict(school_id=r['school_id'],name=r['name'],item=r['item'],page=r['page'],action='unchanged',id=previous['id']))
                        continue
                    raise RuntimeError('Previously imported assignment was edited; review before reapplying: '+r['school_id'])
                source=dict(base)
                person_id=base.get('id') if base.get('id') not in claimed else None
                if person_id:
                    # A matched row may have been claimed through another source assignment.
                    claimed.add(person_id)
                    before=dict(original[person_id])
                    db.execute('UPDATE school_personnel SET school_id=?, full_name=?, position=?, inactive=0, updated_at=CURRENT_TIMESTAMP WHERE id=?',
                        (r['school_db_id'],r['name'],'Administrative Officer II',person_id))
                    action='updated' if before['school_id']==r['school_db_id'] else 'transferred'
                else:
                    before=None
                    source.update(school_id=r['school_db_id'],full_name=r['name'],position='Administrative Officer II',inactive=0)
                    source.pop('id',None)
                    source.pop('updated_at',None)
                    # Full name is authoritative. Do not guess first/middle/last name boundaries for new hires.
                    keys=[k for k in source if k in columns]
                    db.execute('INSERT INTO school_personnel ('+','.join(keys)+') VALUES ('+','.join('?' for _ in keys)+')',[source[k] for k in keys])
                    person_id=db.execute('SELECT last_insert_rowid()').fetchone()[0]
                    action='shared assignment added' if base else 'new personnel added'
                db.execute('INSERT INTO ao_masterlist_assignments (school_year,school_id,full_name,final_item_assignment,source_page,personnel_id) VALUES (?,?,?,?,?,?)',
                    ('2026-2027',r['school_db_id'],r['name'],r['item'],r['page'],person_id))
                audit.append(dict(school_id=r['school_id'],name=r['name'],item=r['item'],page=r['page'],action=action,id=person_id,before=before))
        # Every imported assignment must resolve to the active AO II at the right school.
        for r in ready:
            actual=db.execute('''SELECT p.* FROM ao_masterlist_assignments a JOIN school_personnel p ON p.id=a.personnel_id
                WHERE a.school_year='2026-2027' AND a.school_id=?''',(r['school_db_id'],)).fetchone()
            assert actual and actual['school_id']==r['school_db_id'] and actual['full_name']==r['name'] and actual['inactive']==0, r
        assert not db.execute('PRAGMA foreign_key_check').fetchall(),'Foreign key validation failed'
        counts=dict(collections.Counter(a['action'] for a in audit))
        if apply:
            db.commit()
        else:
            db.rollback()
        report={'applied':apply,'backup':str(backup) if backup else None,'counts':counts,'processed':len(audit),'source_rows':len(rows),'audit':audit,
            'pending':[r for r in rows if r['status']!='ready'],'source_sha256':hashlib.sha256((OUT/'prepared.json').read_bytes()).hexdigest()}
        report_name=f'applied-{stamp}' if apply else 'dry-run'
        (OUT/f'{report_name}.json').write_text(json.dumps(report,ensure_ascii=False,indent=2),encoding='utf-8')
        def esc(v): return html.escape(str(v))
        body='<!doctype html><meta charset="utf-8"><title>AO II masterlist update</title><style>body{font:15px system-ui;margin:32px;color:#172c42}table{border-collapse:collapse;width:100%;margin:20px 0}th,td{text-align:left;padding:9px;border-bottom:1px solid #ddd}th{background:#edf4fa}h1{font-size:25px}small{color:#536579}</style>'
        body+=f'<h1>AO II masterlist · SY 2026–2027</h1><p>{"Applied to local database" if apply else "Dry run"}: {esc(counts)}</p><p>Pages 2–30: {len(rows)} source rows. Page 1 was not supplied. Vacancies and unresolved rows were not imported as people.</p>'
        body+='<h2>Entries needing review</h2><table><tr><th>Page</th><th>School ID</th><th>School</th><th>Officer</th><th>Reason</th></tr>'
        for r in report['pending']:
            detail=r['status']
            if detail=='review: possible existing person':
                detail+=': '+r['candidate']['name']
            body+='<tr>'+''.join('<td>'+esc(v)+'</td>' for v in [r['page'],r['school_id'],r.get('registry_school',r['school']),r['name'],detail])+'</tr>'
        body+='</table><h2>Processed assignments</h2><table><tr><th>Page</th><th>School ID</th><th>Officer</th><th>Final item assignment</th><th>Action</th></tr>'
        for a in audit:
            body+='<tr>'+''.join('<td>'+esc(a[k])+'</td>' for k in ['page','school_id','name','item','action'])+'</tr>'
        body+='</table>'
        (OUT/f'{report_name}.html').write_text(body,encoding='utf-8')
        print(json.dumps({k:v for k,v in report.items() if k not in ('audit','pending')},indent=2))
    except BaseException:
        db.rollback()
        raise
    finally:
        db.close()

if __name__=='__main__':
    run()
