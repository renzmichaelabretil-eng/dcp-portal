"""Verify the committed import against its audit and pre-import snapshot."""
import json
import sqlite3
from pathlib import Path

root=Path(__file__).resolve().parents[1]
out=root/'outputs/ao-masterlist-2026'
reports=sorted(out.glob('applied-*.json'))
assert reports,'No committed import to verify'
report=json.loads(reports[-1].read_text(encoding='utf-8'))
before=sqlite3.connect(Path(report['backup']).as_uri()+'?mode=ro',uri=True)
after=sqlite3.connect((root/'data/dcp_monitor.sqlite').as_uri()+'?mode=ro',uri=True)
before.row_factory=after.row_factory=sqlite3.Row
old={p['id']:dict(p) for p in before.execute('SELECT * FROM school_personnel')}
new={p['id']:dict(p) for p in after.execute('SELECT * FROM school_personnel')}
changed={r['id'] for r in report['audit']}
editable={'school_id','full_name','position','inactive','updated_at'}
for pid,p in old.items():
    assert pid in new,'Deleted existing personnel'
    if pid not in changed:
        assert p==new[pid],f'Unrelated record changed: {pid}'
    else:
        for field,value in p.items():
            if field not in editable:
                assert new[pid][field]==value,f'Existing detail changed: {pid}/{field}'
assert not after.execute('PRAGMA foreign_key_check').fetchall()
assert after.execute('PRAGMA integrity_check').fetchone()[0]=='ok'
for r in report['audit']:
    p=new[r['id']]
    school=after.execute('SELECT school_id FROM schools WHERE id=?',(p['school_id'],)).fetchone()[0]
    assert str(school)==r['school_id'] and p['full_name']==r['name'] and p['inactive']==0
    assert p['position']=='Administrative Officer II'
    assignment=after.execute('SELECT final_item_assignment FROM ao_masterlist_assignments WHERE personnel_id=? AND school_id=?',(p['id'],p['school_id'])).fetchone()
    assert assignment and assignment[0]==r['item']
print(f"PASS: {len(report['audit'])} assignments; all existing contact/employee details preserved; unrelated rows unchanged; database integrity OK.")
print(f'Personnel records before: {len(old)}; after: {len(new)}; added: {len(new)-len(old)}')
