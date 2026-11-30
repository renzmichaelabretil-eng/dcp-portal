"""Import the approved PDMS export into the local SQLite personnel registry."""
import collections, datetime, json, pathlib, sqlite3, sys
import pandas as pd

root = pathlib.Path(__file__).resolve().parents[1]
source = pathlib.Path(sys.argv[1])
frame = pd.read_excel(source, dtype=object)
def text(value):
    if pd.isna(value): return ''
    if isinstance(value, (int, float)): return str(int(value)) if float(value).is_integer() else str(value)
    return str(value).strip()
rows = [{str(k).strip(): text(v) for k,v in row.items()} for row in frame.to_dict('records')]
counts = collections.Counter((r['School ID'], r['Employee ID']) for r in rows)
db = sqlite3.connect(root/'data/dcp_monitor.sqlite')
db.row_factory = sqlite3.Row
stamp = datetime.datetime.now().strftime('%Y%m%d-%H%M%S')
backup = root/'data'/f'dcp_monitor-before-pdms-{stamp}.sqlite'
with sqlite3.connect(backup) as target: db.backup(target)
schools = {r['school_id']:r['id'] for r in db.execute('SELECT id,school_id FROM schools')}
stats = collections.Counter()
skips = []
with db:
    if 'plantilla_item_number' not in {r['name'] for r in db.execute('PRAGMA table_info(school_personnel)')}:
        db.execute('ALTER TABLE school_personnel ADD COLUMN plantilla_item_number TEXT')
    for rownum,r in enumerate(rows,2):
        key = (r['School ID'],r['Employee ID'])
        reason = 'unknown_school' if key[0] not in schools else 'missing_employee_id' if not key[1] else 'duplicate_source_key' if counts[key]>1 else ''
        if reason:
            stats[reason]+=1; skips.append({'row':rownum,'reason':reason}); continue
        school = schools[key[0]]
        existing = db.execute('SELECT * FROM school_personnel WHERE school_id=? AND employee_id=?',(school,key[1])).fetchall()
        if len(existing)>1:
            stats['ambiguous_database_match']+=1; continue
        current = dict(existing[0]) if existing else {}
        # Name fields in parts of PDMS are shifted: retain established names on matches.
        values = {'position':r['Position Title'],'deped_email':r['Email Address'],'mobile_1':r['Mobile Number'],'date_hired':r['Original Appointment Date'],'fund_source':r['Source of Fund'],'plantilla_item_number':r['Plantilla Item Number']}
        if values['mobile_1'].isdigit() and len(values['mobile_1'])==10: values['mobile_1']='0'+values['mobile_1']
        values = {k:v for k,v in values.items() if v}
        if existing:
            changes={k:v for k,v in values.items() if str(current.get(k) or '')!=v}
            if changes:
                db.execute('UPDATE school_personnel SET '+','.join(k+'=?' for k in changes)+',updated_at=CURRENT_TIMESTAMP WHERE id=?',list(changes.values())+[current['id']]);stats['updated']+=1
            else: stats['unchanged']+=1
        else:
            # Resolve an exact email identity before inserting a duplicate at the same school.
            emailmatches=db.execute('SELECT id FROM school_personnel WHERE school_id=? AND LOWER(TRIM(deped_email))=?',(school,r['Email Address'].lower())).fetchall() if r['Email Address'] else []
            if emailmatches:
                stats['email_identity_review']+=1;skips.append({'row':rownum,'reason':'email_identity_review'});continue
            values.update(school_id=school,employee_id=key[1],full_name=r['Account Name'],last_name=r['Last Name'],first_name=r['First Name'],middle_name=r['Middle Name'],suffix=r['Extension Name'])
            if not values['full_name']: stats['missing_name']+=1;continue
            db.execute('INSERT INTO school_personnel ('+','.join(values)+') VALUES ('+','.join('?' for _ in values)+')',list(values.values()));stats['added']+=1
    assert db.execute('PRAGMA integrity_check').fetchone()[0]=='ok'
report={'source':source.name,'backup':str(backup),'counts':dict(stats),'total_personnel':db.execute('SELECT COUNT(*) FROM school_personnel').fetchone()[0],'with_plantilla':db.execute("SELECT COUNT(*) FROM school_personnel WHERE COALESCE(plantilla_item_number,'')<>''").fetchone()[0],'skipped_rows':skips}
output=root/'data'/f'pdms-import-{stamp}.json'
output.write_text(json.dumps(report,indent=2),encoding='utf-8')
print(json.dumps({k:v for k,v in report.items() if k!='skipped_rows'},indent=2))
