"""Generate a repeatable MySQL personnel patch from the verified local import."""
import pathlib, sqlite3
root=pathlib.Path(__file__).resolve().parents[1]
db=sqlite3.connect(root/'data/dcp_monitor.sqlite'); db.row_factory=sqlite3.Row
before=sqlite3.connect(root/'data/dcp_monitor-before-pdms-20261031-203223.sqlite');before.row_factory=sqlite3.Row
old={r['id']:dict(r) for r in before.execute('SELECT * FROM school_personnel')}
fields=['position','deped_email','mobile_1','date_hired','fund_source','plantilla_item_number']
def q(v):
    if v is None: return 'NULL'
    # Hex literals avoid SQL-mode-dependent escaping and preserve Unicode.
    return "CONVERT(0x"+str(v).encode('utf-8').hex()+" USING utf8mb4)" if str(v) else "''"
out=root/'outputs/hostinger-pdms-update-20261031';out.mkdir(parents=True,exist_ok=True)
lines=['-- PDMS personnel update. Back up the live database before import.',
"SET @dcp_has_plantilla = (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='school_personnel' AND COLUMN_NAME='plantilla_item_number');",
"SET @dcp_ddl = IF(@dcp_has_plantilla=0, 'ALTER TABLE school_personnel ADD COLUMN plantilla_item_number VARCHAR(255) NULL', 'SELECT 1');",
'PREPARE dcp_stmt FROM @dcp_ddl; EXECUTE dcp_stmt; DEALLOCATE PREPARE dcp_stmt;',
'START TRANSACTION;']
updates=adds=0
for row in db.execute('SELECT p.*,s.school_id school_code FROM school_personnel p JOIN schools s ON s.id=p.school_id ORDER BY p.id'):
    r=dict(row); prior=old.get(r['id'])
    if prior:
        changed=[f for f in fields if (r.get(f) or '')!=(prior.get(f) or '')]
        if not changed: continue
        assignments=','.join('p.'+f+'='+q(r[f]) for f in changed)
        # Apply each field only if the live value still matches the pre-import value.
        # This preserves intervening live edits; each field is checked independently.
        for f in changed:
            lines.append('UPDATE school_personnel p JOIN schools s ON s.id=p.school_id SET p.'+f+'='+q(r[f])+',p.updated_at=CURRENT_TIMESTAMP WHERE s.school_id='+q(r['school_code'])+' AND p.employee_id='+q(r['employee_id'])+' AND COALESCE(p.'+f+",'')="+q(prior.get(f) or '')+';')
        updates+=1
    else:
        cols=['employee_id','last_name','first_name','middle_name','suffix','full_name']+fields
        lines.append('INSERT INTO school_personnel (school_id,'+','.join(cols)+') SELECT s.id,'+','.join(q(r[c]) for c in cols)+' FROM schools s WHERE s.school_id='+q(r['school_code'])+' AND NOT EXISTS (SELECT 1 FROM school_personnel p WHERE p.school_id=s.id AND (p.employee_id='+q(r['employee_id'])+(' OR LOWER(TRIM(p.deped_email))=LOWER('+q(r['deped_email'])+')' if r['deped_email'] else '')+'));')
        adds+=1
lines+=['COMMIT;',"SELECT COUNT(*) AS personnel_with_plantilla FROM school_personnel WHERE COALESCE(plantilla_item_number,'')<>'';"]
path=out/'personnel-update.sql';path.write_text('\n'.join(lines)+'\n',encoding='utf-8')
print(f'Prepared {updates} changed personnel and {adds} insert candidates; {path.stat().st_size} bytes')
