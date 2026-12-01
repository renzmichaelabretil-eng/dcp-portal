import json
import re
import sqlite3
from pathlib import Path
import pandas as pd

source = Path(r"C:\Users\Renz Michael\Downloads\DCP Recepients (2022-2025).xlsx")
database = Path(r"C:\xampp\htdocs\dcp-portal\data\dcp_monitor.sqlite")
xls = pd.ExcelFile(source)
conn = sqlite3.connect(database)
db_ids = {row[0] for row in conn.execute("SELECT school_id FROM schools")}

print(f"sheets={xls.sheet_names}")
for sheet in xls.sheet_names:
    raw = pd.read_excel(source, sheet_name=sheet, header=None, dtype=str).fillna("")
    header_row = None
    for index, row in raw.iterrows():
        values = [str(v).strip() for v in row.tolist()]
        if "School ID" in values:
            header_row = index
            break
    if header_row is None:
        print(f"\n{sheet}: no School ID header found shape={raw.shape}")
        continue
    frame = pd.read_excel(source, sheet_name=sheet, header=header_row, dtype=str).fillna("")
    frame.columns = [str(c).strip() for c in frame.columns]
    frame["School ID"] = frame["School ID"].str.replace(r"\.0$", "", regex=True).str.strip()
    frame = frame[frame["School ID"].str.fullmatch(r"\d+")]
    year_columns = [c for c in frame.columns if re.search(r"\b20(?:1[8-9]|2[0-9])\b", c) and "NO DCP" not in c.upper()]
    marks = {}
    for column in year_columns:
        marks[column] = int((frame[column].astype(str).str.strip() != "").sum())
    name_column = next((c for c in frame.columns if "SCHOOL" in c.upper() and "ID" not in c.upper()), None)
    unmatched_columns = ["School ID"] + ([name_column] if name_column else [])
    unmatched = frame[~frame["School ID"].isin(db_ids)][unmatched_columns].drop_duplicates()
    duplicate_ids = frame[frame.duplicated(["School ID"], keep=False)]["School ID"].nunique()
    print(f"\n{sheet}: shape={raw.shape} header_row={header_row+1}")
    print(f"columns={frame.columns.tolist()}")
    print(f"valid_rows={len(frame)} unique_ids={frame['School ID'].nunique()} duplicate_ids={duplicate_ids}")
    print(f"year_marks={json.dumps(marks)}")
    print(f"unmatched_ids={len(unmatched)}")
    if not unmatched.empty:
        print("unmatched_details=" + json.dumps(unmatched.to_dict(orient="records"), ensure_ascii=False))
