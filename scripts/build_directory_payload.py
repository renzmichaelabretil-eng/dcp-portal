import pathlib,collections,re,json
import pandas as pd
root=pathlib.Path(__file__).resolve().parents[1]
source=r'D:\Users\renzn\Downloads\Leyte Division Directory for 2026 - PSDS, School Head & NTP - View Only (1).xlsx'
def clean(v):return '' if pd.isna(v) else re.sub(r'\s+',' ',str(v)).strip()
records=[]
for sheet,col,header,role in [('AOII DEPLOYMENT','AOII COMPLETE NAME.1',2,'Administrative Officer II'),('SCHOOL HEAD','AO II NAME',0,'School Head'),('Bookkeeper','AO II NAME',0,'Senior Bookkeeper'),('Disbursing','AO II NAME',0,'Disbursing Officer II')]:
 for _,r in pd.read_excel(source,sheet_name=sheet,header=header,dtype=str).iterrows():
  code=clean(r.get('School I.D.'));name=clean(r.get(col))
  if not re.fullmatch(r'\d{6}',code) or not name or re.search(r'vacan|unfilled',name,re.I):continue
  records.append(dict(name=name,school=code,role=role,position=clean(r.get('Position Title')) or role,plantilla=clean(r.get('ITEM NUMBER' if header==2 else 'Plantilla No.')),email=clean(r.get('Email')),mobile=clean(r.get('CONTACT NO..1' if header==2 else 'Contact No.'))))
for _,r in pd.read_excel(source,sheet_name='PSDS',dtype=str).iterrows():
 name=clean(r.get('CURRENT PSDS')) or clean(r.get('PSDS NAME'))
 name=re.sub(r'^(HI\s+)?(MAAM|SIR)\s+','',name,flags=re.I)
 if name and not re.search('vacan',name,re.I):records.append(dict(name=name,district=clean(r.get('No.')),role='Public Schools District Supervisor',position='Public Schools District Supervisor'))
(root/'data/directory-deployment-update.json').write_text(json.dumps(records,ensure_ascii=False),encoding='utf-8')
print(len(records),'directory assignments prepared')
