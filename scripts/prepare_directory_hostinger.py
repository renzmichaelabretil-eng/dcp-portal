"""Prepare the deployment delta; requires the earlier PDMS SQL import first."""
import pathlib,sqlite3
root=pathlib.Path(__file__).resolve().parents[1]
before=sqlite3.connect(root/'data/dcp_monitor-before-directory-20261031-210116.sqlite');before.row_factory=sqlite3.Row
db=sqlite3.connect(root/'data/dcp_monitor.sqlite');db.row_factory=sqlite3.Row
old={r['id']:dict(r) for r in before.execute('SELECT p.*,s.school_id school_code FROM school_personnel p JOIN schools s ON s.id=p.school_id')}
new={r['id']:dict(r) for r in db.execute('SELECT p.*,s.school_id school_code FROM school_personnel p JOIN schools s ON s.id=p.school_id')}
def q(v):
    if v is None:return 'NULL'
    return 'CONVERT(0x'+str(v).encode().hex()+' USING utf8mb4)' if str(v) else "''"
def identity(r,alias='p'):
    return alias+'.employee_id='+q(r['employee_id']) if r['employee_id'] else "COALESCE("+alias+".employee_id,'')='' AND "+alias+'.full_name='+q(r['full_name'])
def locate(r):
    return 'SELECT p.id FROM school_personnel p JOIN schools s ON s.id=p.school_id WHERE s.school_id='+q(r['school_code'])+' AND '+identity(r)
fields=['employee_id','last_name','first_name','middle_name','suffix','full_name','position','is_oic','oic_office','mobile_1','mobile_2','deped_email','personal_email','date_hired','fund_source','inactive','separation_date','separation_cause','transferred_from','transferred_to','plantilla_item_number']
lines=['-- Import the PDMS personnel update first. Back up the live database.', 'START TRANSACTION;']
counts={'update':0,'insert':0,'remove':0,'review':0}
for pid,r in new.items():
    prior=old.get(pid)
    if prior:
        changed=[f for f in fields if (r.get(f) or '')!=(prior.get(f) or '')]
        moved=r['school_code']!=prior['school_code']
        if not changed and not moved:continue
        # Exactly one matching old identity is required; divergent live records are skipped.
        lines+=['SET @dcp_person=(SELECT IF(COUNT(*)=1,MIN(x.id),NULL) FROM ('+locate(prior)+') x);']
        assignments=['p.'+f+'='+q(r[f]) for f in changed]
        if moved:assignments.append('p.school_id=s.id')
        lines+=['UPDATE school_personnel p JOIN schools s ON s.school_id='+q(r['school_code'])+' SET '+','.join(assignments)+',p.updated_at=CURRENT_TIMESTAMP WHERE p.id=@dcp_person;']
        counts['update']+=1
    else:
        cols=['school_id']+fields
        lines+=['INSERT INTO school_personnel ('+','.join(cols)+') SELECT s.id,'+','.join(q(r.get(f)) for f in fields)+' FROM schools s WHERE s.school_id='+q(r['school_code'])+' AND NOT EXISTS (SELECT 1 FROM school_personnel p WHERE p.school_id=s.id AND ('+identity(r)+(' OR LOWER(TRIM(p.deped_email))=LOWER('+q(r['deped_email'])+')' if r['deped_email'] else '')+'));']
        counts['insert']+=1
for pid,r in old.items():
    if pid in new:continue
    # Locate a retained assignment by employee ID or exact name; remap references before removal.
    candidates=[n for n in new.values() if (r['employee_id'] and n['employee_id']==r['employee_id']) or n['full_name']==r['full_name']]
    if not candidates:counts['review']+=1;continue
    target=candidates[0]
    lines+=['SET @dcp_old=(SELECT IF(COUNT(*)=1,MIN(x.id),NULL) FROM ('+locate(r)+') x);','SET @dcp_current=(SELECT IF(COUNT(*)=1,MIN(x.id),NULL) FROM ('+locate(target)+') x);']
    for table,col in [('teacher_laptops','assigned_personnel_id'),('teacher_laptop_assignments','personnel_id')]:
        statement='UPDATE '+table+' SET '+col+'=@dcp_current WHERE '+col+'=@dcp_old AND @dcp_current IS NOT NULL AND @dcp_current<>@dcp_old'
        lines += ["SET @dcp_optional_sql = IF(EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='"+table+"' AND COLUMN_NAME='"+col+"'), '"+statement+"', 'SELECT 1');", 'PREPARE dcp_optional_stmt FROM @dcp_optional_sql;', 'EXECUTE dcp_optional_stmt;', 'DEALLOCATE PREPARE dcp_optional_stmt;']
    lines+=['DELETE FROM school_personnel WHERE id=@dcp_old AND @dcp_current IS NOT NULL AND @dcp_current<>@dcp_old;']
    counts['remove']+=1
lines+=['COMMIT;']
out=root/'outputs/hostinger-directory-update-20261031-identity-fixed.sql';out.write_text('\n'.join(lines)+'\n',encoding='utf-8')
print(counts);print(out)
