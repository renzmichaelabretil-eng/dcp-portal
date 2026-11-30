"""Prepare a reviewed import and match candidates without modifying the database."""
import collections
import difflib
import json
import re
import sqlite3
import unicodedata
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT/'outputs/ao-masterlist-2026'
sys.stdout.reconfigure(encoding='utf-8')
def norm(value):
    value = re.sub(r'\b(?:N/+A|NONE)\b','',value,flags=re.I)
    value = unicodedata.normalize('NFKD', value.upper())
    value = ''.join(c for c in value if not unicodedata.combining(c))
    value = re.sub(r'\s*-\s*\d+\s*$', '', value)
    return re.sub('[^A-Z]', '', value)
def key(value):
    value = re.sub(r'\b(?:N/+A|NONE)\b','',value,flags=re.I)
    value = unicodedata.normalize('NFKD', value.upper())
    value = ''.join(c for c in value if not unicodedata.combining(c))
    value = re.sub(r'\s*-\s*\d+\s*$', '', value)
    return ' '.join(sorted(re.findall('[A-Z]+',value)))

corrections = {}
for line in (ROOT/'scripts/ao_masterlist_name_corrections.txt').read_text(encoding='utf-8').splitlines():
    if line and not line.startswith('#'):
        sid,name = line.split('|',1)
        corrections[sid] = name.upper()
rows = json.loads((OUT/'extracted.json').read_text(encoding='utf-8'))
db = sqlite3.connect((ROOT/'data/dcp_monitor.sqlite').as_uri()+'?mode=ro',uri=True)
db.row_factory = sqlite3.Row
schools = {str(r['school_id']):dict(r) for r in db.execute('SELECT id,school_id,school_name,district FROM schools')}
all_people = [dict(p) for p in db.execute('SELECT * FROM school_personnel')]
people = [p for p in all_people if re.search(r'\b(?:ADMINISTRATIVE OFFICER|AO)\s*(?:II|2)\b',str(p['position']).upper())]
ao_ids={p['id'] for p in people}
other_keys=collections.defaultdict(list)
for p in all_people:
    if p['id'] not in ao_ids:
        other_keys[key(p['full_name'])].append(p)
for p in people:
    p['_name'] = ' '.join(str(p.get(k) or '') for k in ('first_name','middle_name','last_name','suffix')).strip() or p['full_name']
    p['_key'] = key(p['_name'])
    p['_norm'] = norm(p['_name'])
    p['_tokens'] = set(p['_key'].split())
counts = collections.Counter(r['school_id'] for r in rows)
decisions = {}
decision_file = ROOT/'scripts/ao_masterlist_matches.txt'
if decision_file.exists():
    for line in decision_file.read_text(encoding='utf-8').splitlines():
        if line and not line.startswith('#'):
            sid,person_id=line.split('|')
            decisions[sid]=int(person_id)
review=[]
for r in rows:
    r['name'] = corrections.get(r['school_id'],r['name']).upper()
    if r['school_id']=='121650' and r['name'].startswith('IRENE'):
        r['name']='IRENE MAY A. DE VEYRA'
    r['item'] = re.sub(r'(?<=ADOF2-)S(?=\d{5})','5',r['item'])
    school=schools.get(r['school_id'])
    r['school_db_id']=school['id'] if school else None
    r['status']='ready'
    r['match_id']=None
    if 'VACANCY' in r['name']:
        r['status']='vacancy'
    elif r['school_id']=='121415':
        r['status']='review: source has school name in officer name cell'
    elif r['school_id']=='121891':
        r['status']='review: Sambulawan school ID belongs to Tabango; source says San Isidro I'
    elif counts[r['school_id']]>1:
        r['status']='review: school has conflicting officers in source'
    elif not school:
        r['status']='review: school ID not in registry'
    elif not r['name'] or not re.fullmatch(r"[A-ZÑ ./'-]+",r['name']):
        r['status']='review: name needs visual check'
    rk=key(r['name'])
    rn=norm(r['name'])
    tokens=set(rk.split())
    shortlist=sorted(people,key=lambda p:len(tokens & p['_tokens']),reverse=True)[:25]
    candidates = sorted(((difflib.SequenceMatcher(None,rk,p['_key']).ratio(),p) for p in shortlist),key=lambda x:x[0],reverse=True)
    score,p=candidates[0]
    exact=[p for p in people if p['_key']==rk or p['_norm']==rn]
    local=[p for p in exact if p['school_id']==r['school_db_id']]
    if len(local)==1:
        r['match_id']=local[0]['id']
    elif len(local)>1:
        r['status']='review: duplicate current personnel'
    elif len(exact)==1:
        r['match_id']=exact[0]['id']
    elif exact:
        ids={p['employee_id'] for p in exact if p['employee_id']}
        if len(ids)<=1:
            r['match_id']=exact[0]['id']
        else:
            r['status']='review: multiple identities match name'
    elif score>=.62 and r['status']=='ready':
        r['status']='review: possible existing person'
    if r['school_id'] in decisions and r['status']=='review: possible existing person':
        r['match_id']=decisions[r['school_id']] or None
        r['status']='ready'
    if r['status']=='ready' and r['match_id'] is None:
        other=other_keys.get(rk,[])
        if other:
            r['other_matches']=[{'id':p['id'],'name':p['full_name'],'position':p['position'],'school_db_id':p['school_id']} for p in other]
            if len(other)==1:
                r['match_id']=other[0]['id']
            else:
                r['status']='review: matching name with another position'
    if school:
        r['registry_school']=school['school_name']
        school_similarity=difflib.SequenceMatcher(None,norm(r['school']),norm(school['school_name'])).ratio()
        if school_similarity < .65 and r['school_id'] not in {'305862','121259','502438','121222','121983','313334','303343'} and r['status']=='ready':
            r['status']='review: source and registry school names differ'
        r['registry_district']=school['district']
    if r['status']=='ready' and r['match_id']:
        matched=next(p for p in all_people if p['id']==r['match_id'])
        employee=str(matched.get('employee_id') or '').strip()
        conflicts=[p for p in all_people if employee and p['id']!=matched['id'] and p['school_id']==r['school_db_id'] and p.get('employee_id')==employee]
        if conflicts:
            r['status']='review: employee ID already exists at destination'
            r['employee_conflicts']=[{'id':p['id'],'name':p['full_name']} for p in conflicts]
    r['candidate']={'id':p['id'],'name':p['_name'],'score':round(score,3),'school_db_id':p['school_id']}
    if r['status'].startswith('review'):
        review.append(r)
(OUT/'prepared.json').write_text(json.dumps(rows,ensure_ascii=False,indent=2),encoding='utf-8')
(OUT/'review.json').write_text(json.dumps(review,ensure_ascii=False,indent=2),encoding='utf-8')
print(dict(collections.Counter(r['status'] for r in rows)))
for r in review:
    print(f"{r['page']} {r['school_id']} | {r['name']} | {r['candidate']['id']}:{r['candidate']['name']} ({r['candidate']['score']}) | {r['status']}")
