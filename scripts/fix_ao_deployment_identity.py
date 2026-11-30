import sqlite3,pathlib,re,collections,datetime,json
import pandas as pd
root=pathlib.Path(__file__).resolve().parents[1]
db=sqlite3.connect(root/'data/dcp_monitor.sqlite');db.row_factory=sqlite3.Row
backup=root/'data'/('dcp_monitor-before-ao-identity-'+datetime.datetime.now().strftime('%Y%m%d-%H%M%S')+'.sqlite')
with sqlite3.connect(backup) as b:db.backup(b)
people=[dict(r) for r in db.execute('SELECT * FROM school_personnel')]
schools={r['school_id']:r['id'] for r in db.execute('SELECT id,school_id FROM schools')}
def tokens(s):
    s=re.sub(r'\s+-\s+\d.*$','',s.upper())
    return re.findall(r'[A-Z]+',s)
def match(a,b):
    a=tokens(a);b=tokens(b)
    if len(a)!=len(b):return False
    remaining=b[:]
    for t in sorted(a,key=len,reverse=True):
        choices=[v for v in remaining if v==t or (min(len(v),len(t))==1 and v[0]==t[0])]
        if not choices:return False
        remaining.remove(choices[0])
    return True
def q(s):return "'"+str(s).replace("'","''")+"'"
frame=pd.read_excel(r'D:\Users\renzn\Downloads\Leyte Division Directory for 2026 - PSDS, School Head & NTP - View Only (1).xlsx',sheet_name='AOII DEPLOYMENT',header=2,dtype=str)
groups=collections.defaultdict(dict)
for _,r in frame.iterrows():
    name=str(r['AOII COMPLETE NAME.1']).strip();code=str(r['School I.D.']).strip()
    if code in schools and name!='nan' and not re.search('vacan',name,re.I):groups[name][code]=str(r['ITEM NUMBER']).strip()
sql=['-- AOII identity reconciliation. Back up the database before importing.','START TRANSACTION;'];fixed=[];review=[]
with db:
 for name,dest in groups.items():
    candidates=[p for p in people if match(name,p['full_name'])]
    ids={p['employee_id'] for p in candidates if p['employee_id']}
    if len(ids)!=1:review.append(name);continue
    eid=next(iter(ids));primary=[p for p in candidates if p['employee_id']==eid]
    # One official record can move directly; multiple coverage stays in the earlier deployment patch.
    if len(dest)!=1 or len(primary)!=1:continue
    if sum(1 for person in people if person['employee_id']==eid)!=1:review.append(name);continue
    code,item=next(iter(dest.items()));p=primary[0]
    occupied=db.execute('SELECT id FROM school_personnel WHERE school_id=? AND employee_id=? AND id<>?',(schools[code],eid,p['id'])).fetchone()
    if occupied:review.append(name);continue
    clones=[c for c in candidates if c['id']!=p['id'] and not c['employee_id'] and c['school_id']==schools[code]]
    for c in clones:
        for table,col in [('teacher_laptops','assigned_personnel_id'),('teacher_laptop_assignments','personnel_id')]:
            db.execute('UPDATE '+table+' SET '+col+'=? WHERE '+col+'=?',(p['id'],c['id']))
        db.execute('DELETE FROM school_personnel WHERE id=?',(c['id'],))
        # Never delete a linked live row; foreign keys will reject rather than lose references.
        sql.append('DELETE p FROM school_personnel p JOIN schools s ON s.id=p.school_id WHERE s.school_id='+q(code)+" AND COALESCE(p.employee_id,'')='' AND p.full_name="+q(c['full_name'])+';')
    db.execute('UPDATE school_personnel SET school_id=?,plantilla_item_number=?,updated_at=CURRENT_TIMESTAMP WHERE id=?',(schools[code],item,p['id']))
    sql.append('SET @ao_matches=(SELECT COUNT(*) FROM school_personnel WHERE employee_id='+q(eid)+');')
    sql.append('UPDATE school_personnel p JOIN schools s ON s.school_id='+q(code)+' SET p.school_id=s.id,p.inactive=0,p.plantilla_item_number='+q(item)+',p.updated_at=CURRENT_TIMESTAMP WHERE p.employee_id='+q(eid)+' AND @ao_matches=1;')
    fixed.append({'name':name,'employee_id':eid,'school':code})
sql+=['COMMIT;',"SELECT p.full_name,p.employee_id,s.school_id,s.school_name FROM school_personnel p JOIN schools s ON s.id=p.school_id WHERE p.employee_id IN ('6297671','6302490');"]
(root/'outputs/hostinger-ao-current-deployment-reconcile.sql').write_text('\n'.join(sql),encoding='utf-8')
print(json.dumps({'reconciled':len(fixed),'examples':[r for r in fixed if 'MARIMAT' in r['name'] or 'FABI' in r['name']],'review':len(review),'integrity':db.execute('PRAGMA integrity_check').fetchone()[0]},indent=2))
