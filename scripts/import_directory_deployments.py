import collections,datetime,json,pathlib,re,sqlite3,unicodedata
import pandas as pd
root=pathlib.Path(__file__).resolve().parents[1]
source=r'D:\Users\renzn\Downloads\Leyte Division Directory for 2026 - PSDS, School Head & NTP - View Only (1).xlsx'
def clean(v): return '' if pd.isna(v) else re.sub(r'\s+',' ',str(v)).strip()
def key(v):
    v=re.sub(r'\s*-\s*[\w-]+$','',v) if re.search(r' - \d',v) else v
    return ' '.join(sorted(re.findall(r'[A-Z0-9]+',unicodedata.normalize('NFKD',v.upper()))))
db=sqlite3.connect(root/'data/dcp_monitor.sqlite');db.row_factory=sqlite3.Row
stamp=datetime.datetime.now().strftime('%Y%m%d-%H%M%S')
backup=root/'data'/f'dcp_monitor-before-directory-{stamp}.sqlite'
with sqlite3.connect(backup) as target: db.backup(target)
schools={r['school_id']:dict(r) for r in db.execute('SELECT id,school_id,school_name,district FROM schools')}
people=[dict(r) for r in db.execute('SELECT * FROM school_personnel')]
groups={}; review=[];stats=collections.Counter()
for sheet,col,header,role in [('AOII DEPLOYMENT','AOII COMPLETE NAME.1',2,'Administrative Officer II'),('SCHOOL HEAD','AO II NAME',0,'School Head'),('Bookkeeper','AO II NAME',0,'Senior Bookkeeper'),('Disbursing','AO II NAME',0,'Disbursing Officer II')]:
    for _,row in pd.read_excel(source,sheet_name=sheet,header=header,dtype=str).iterrows():
        name=clean(row.get(col));code=clean(row.get('School I.D.'))
        if not re.fullmatch(r'\d{6}',code) or not name or re.search(r'vacan|unfilled|no assignment',name,re.I) or name.lower() in ['none','n/a','-']:continue
        g=groups.setdefault((role,key(name)),{'name':name,'role':role,'assignments':{}})
        g['assignments'][code]={'position':clean(row.get('Position Title')) or role,'plantilla_item_number':clean(row.get('ITEM NUMBER' if sheet=='AOII DEPLOYMENT' else 'Plantilla No.')),'deped_email':clean(row.get('Email')),'mobile_1':clean(row.get('CONTACT NO..1' if sheet=='AOII DEPLOYMENT' else 'Contact No.'))}
# PSDS assignments belong to districts, hence all schools in each assigned district.
for _,r in pd.read_excel(source,sheet_name='PSDS',dtype=str).iterrows():
    name=clean(r.get('CURRENT PSDS')) or clean(r.get('PSDS NAME')); district=clean(r.get('No.'))
    name=re.sub(r'^(HI\s+)?(MAAM|SIR)\s+','',name,flags=re.I)
    if not name or re.search(r'vacan',name,re.I):continue
    candidates=[p for p in people if key(p['full_name'])==key(name)]
    if not candidates:
        review.append({'role':'PSDS','name':name,'reason':'district identity requires review','district':district});continue
    matched=[s for s in schools.values() if key(s['district'])==key(district)]
    if not matched:review.append({'name':name,'reason':'district not matched'});continue
    g=groups.setdefault(('PSDS',key(name)),{'name':name,'role':'Public Schools District Supervisor','assignments':{}})
    for s in matched:g['assignments'][s['school_id']]={'position':'Public Schools District Supervisor'}
with db:
    for (_,identity),g in groups.items():
        desired={schools[c]['id']:v for c,v in g['assignments'].items() if c in schools}
        for c in g['assignments']:
            if c not in schools:review.append({'name':g['name'],'school':c,'reason':'school absent from registry'})
        if not desired:continue
        emails={v.get('deped_email','').lower() for v in desired.values()}-{''}
        matches=[p for p in people if key(p['full_name'])==identity or (p.get('deped_email') or '').strip().lower() in emails]
        employee_ids={p['employee_id'] for p in matches if p['employee_id']}
        if len(employee_ids)>1:
            review.append({'name':g['name'],'reason':'multiple employee identities'});continue
        collision=False
        for sid in desired:
            for eid in employee_ids:
                occupants=db.execute('SELECT id FROM school_personnel WHERE school_id=? AND employee_id=?',(sid,eid)).fetchall()
                if any(o['id'] not in {p['id'] for p in matches} for o in occupants):collision=True
        if collision:
            review.append({'name':g['name'],'reason':'employee ID occupied by a different name at destination'});continue
        current={p['school_id']:p for p in matches};old=[p for p in matches if p['school_id'] not in desired]
        template=matches[0] if matches else {}
        for school,values in desired.items():
            p=current.get(school)
            if not p and old:
                p=old.pop(0);db.execute('UPDATE school_personnel SET school_id=?,updated_at=CURRENT_TIMESTAMP WHERE id=?',(school,p['id']));stats['moved']+=1
            vals={k:v for k,v in values.items() if v};vals['inactive']=0
            if p:
                db.execute('UPDATE school_personnel SET '+','.join(k+'=?' for k in vals)+',updated_at=CURRENT_TIMESTAMP WHERE id=?',list(vals.values())+[p['id']]);stats['updated']+=1
            else:
                vals.update(school_id=school,full_name=g['name'],employee_id=template.get('employee_id'))
                for field in ['first_name','last_name','middle_name','suffix','deped_email','mobile_1','date_hired']:
                    if field not in vals and template.get(field):vals[field]=template[field]
                db.execute('INSERT INTO school_personnel ('+','.join(vals)+') VALUES ('+','.join('?' for _ in vals)+')',list(vals.values()));stats['added_assignments']+=1
        for p in old:
            # Remove former assignment from the personnel list while retaining identity references.
            target=next(iter(desired))
            refs=[]
            for table in ['teacher_laptops','teacher_laptop_assignments']:
                for fk in db.execute('PRAGMA foreign_key_list('+table+')'):
                    if fk['table']=='school_personnel':refs.append((table,fk['from']))
            replacement=db.execute('SELECT id FROM school_personnel WHERE school_id=? AND (employee_id=? OR full_name=?) LIMIT 1',(target,template.get('employee_id'),g['name'])).fetchone()
            if replacement:
                for table,col in refs:db.execute('UPDATE '+table+' SET '+col+'=? WHERE '+col+'=?',(replacement['id'],p['id']))
                db.execute('DELETE FROM school_personnel WHERE id=?',(p['id'],));stats['former_assignments_removed']+=1
            else:review.append({'name':g['name'],'reason':'old assignment requires reference review'})
    assert db.execute('PRAGMA integrity_check').fetchone()[0]=='ok'
report={'backup':str(backup),'counts':dict(stats),'review':review}
path=root/'data'/f'directory-import-{stamp}.json';path.write_text(json.dumps(report,indent=2),encoding='utf-8')
print(json.dumps({'backup':str(backup),'counts':dict(stats),'review_cases':len(review),'report':str(path)},indent=2))
