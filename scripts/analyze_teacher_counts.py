import json
import sqlite3
from pathlib import Path
import pandas as pd

source = Path(r"C:\Users\Renz Michael\Downloads\total number of teacher.xlsx")
database = Path(r"C:\xampp\htdocs\dcp-portal\data\dcp_monitor.sqlite")
conn = sqlite3.connect(database)
db_ids = {row[0] for row in conn.execute("SELECT school_id FROM schools")}

sheet2 = pd.read_excel(source, sheet_name="Sheet2", dtype={"School ID": str}).fillna("")
sheet2["School ID"] = sheet2["School ID"].astype(str).str.replace(r"\.0$", "", regex=True).str.strip()
sheet2 = sheet2[sheet2["School ID"].str.fullmatch(r"\d+")]
sheet2["Total Teacher Inventory"] = pd.to_numeric(sheet2["Total Teacher Inventory"], errors="coerce")

sheet1 = pd.read_excel(source, sheet_name="Sheet1", header=3, dtype={"School ID": str}).fillna("")
sheet1.columns = [str(c).strip() for c in sheet1.columns]
sheet1["School ID"] = sheet1["School ID"].astype(str).str.replace(r"\.0$", "", regex=True).str.strip()
sheet1 = sheet1[sheet1["School ID"].str.fullmatch(r"\d+")]
sheet1["No. of Actual Teachers in School"] = pd.to_numeric(
    sheet1["No. of Actual Teachers in School"], errors="coerce"
)

sheet2_ids = set(sheet2["School ID"])
sheet1_ids = set(sheet1["School ID"])
unmatched_sheet2 = sheet2[~sheet2["School ID"].isin(db_ids)][["School ID", "School Name"]].drop_duplicates()
missing_db = sorted(db_ids - sheet2_ids)
duplicates2 = sheet2[sheet2.duplicated("School ID", keep=False)].sort_values("School ID")
comparison = sheet2[["School ID", "Total Teacher Inventory"]].merge(
    sheet1[["School ID", "No. of Actual Teachers in School"]], on="School ID", how="inner"
)
comparison["difference"] = (
    comparison["Total Teacher Inventory"] - comparison["No. of Actual Teachers in School"]
)

print(f"database_schools={len(db_ids)}")
print(f"sheet2_rows={len(sheet2)} unique_ids={sheet2['School ID'].nunique()}")
print(f"sheet2_valid_counts={sheet2['Total Teacher Inventory'].notna().sum()}")
print(f"sheet2_duplicate_ids={duplicates2['School ID'].nunique()}")
print(f"sheet2_unmatched_ids={len(unmatched_sheet2)}")
print(f"database_ids_missing_from_sheet2={len(missing_db)}")
print(f"sheet1_rows={len(sheet1)} unique_ids={sheet1['School ID'].nunique()}")
print(f"overlap_sheet1_sheet2={len(comparison)}")
print(f"different_teacher_counts={(comparison['difference'] != 0).sum()}")
if not unmatched_sheet2.empty:
    print("sheet2_unmatched=" + json.dumps(unmatched_sheet2.to_dict(orient="records"), ensure_ascii=False))
if missing_db:
    placeholders = ",".join("?" for _ in missing_db)
    missing_details = conn.execute(
        f"SELECT school_id,school_name,district,area FROM schools WHERE school_id IN ({placeholders})",
        missing_db,
    ).fetchall()
    print("database_missing_details=" + json.dumps(missing_details, ensure_ascii=False))
if not duplicates2.empty:
    print("sheet2_duplicates=" + json.dumps(
        duplicates2[["School ID", "School Name", "Total Teacher Inventory"]].to_dict(orient="records"),
        ensure_ascii=False,
    ))
