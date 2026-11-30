import pandas as pd, re, collections, pathlib
source=r'D:\Users\renzn\Downloads\Leyte Division Directory for 2026 - PSDS, School Head & NTP - View Only (1).xlsx'
def clean(v): return '' if pd.isna(v) else re.sub(r'\s+',' ',str(v)).strip()
assignments=collections.defaultdict(dict)
for sheet,namecol,header,role in [('AOII DEPLOYMENT','AOII COMPLETE NAME.1',2,'AO II'),('SCHOOL HEAD','AO II NAME',0,'School Head'),('Bookkeeper','AO II NAME',0,'Bookkeeper'),('Disbursing','AO II NAME',0,'Disbursing Officer')]:
    data=pd.read_excel(source,sheet_name=sheet,header=header,dtype=str)
    for _,row in data.iterrows():
        code=clean(row.get('School I.D.'));name=clean(row.get(namecol));school=clean(row.get('Name of School'))
        if not re.fullmatch(r'\d{6}',code) or not name or re.search(r'vacan|unfilled|no assignment',name,re.I) or name.lower() in ['none','n/a','-']: continue
        assignments[(role,name.upper())][code]=school
lines=['# Personnel listed at multiple schools','', 'Based on current AOII deployment and school-head/bookkeeper/disbursing sheets. These are proposed assignments for review; no database changes have been made.','']
count=0
for (role,name),schools in sorted(assignments.items()):
    if len(schools)<2:continue
    count+=1
    lines += [f'## {name} — {role}', '']+[f'- {code} — {school}' for code,school in schools.items()]+['']
out=pathlib.Path('outputs/directory-multiple-school-assignments.md');out.write_text('\n'.join(lines),encoding='utf-8')
print('MULTI SCHOOL PERSONNEL',count)
print('BY ROLE',dict(collections.Counter(role for (role,name),schools in assignments.items() if len(schools)>1)))
for (role,name),schools in sorted(assignments.items()):
    if len(schools)>1: print(role+' | '+name+' | '+'; '.join(code+' '+school for code,school in schools.items()))
