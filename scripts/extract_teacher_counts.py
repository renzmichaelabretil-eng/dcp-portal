import json
from pathlib import Path
import pandas as pd

source = Path(r"C:\Users\Renz Michael\Downloads\total number of teacher.xlsx")
target = Path(r"C:\xampp\htdocs\dcp-portal\data\teacher_counts.json")
updated_as_of = "2026-07-30"

frame = pd.read_excel(source, sheet_name="Sheet2", dtype={"School ID": str}).fillna("")
frame["School ID"] = frame["School ID"].astype(str).str.replace(r"\.0$", "", regex=True).str.strip()
frame["Total Teacher Inventory"] = pd.to_numeric(frame["Total Teacher Inventory"], errors="coerce")
frame = frame[frame["School ID"].str.fullmatch(r"\d+") & frame["Total Teacher Inventory"].notna()]

records = []
for school_id, group in frame.groupby("School ID", sort=False):
    records.append(
        {
            "school_id": school_id,
            "school_name": " / ".join(dict.fromkeys(group["School Name"].astype(str))),
            "teacher_count": int(group["Total Teacher Inventory"].sum()),
        }
    )

target.write_text(
    json.dumps(
        {
            "source": source.name,
            "updated_as_of": updated_as_of,
            "records": records,
        },
        ensure_ascii=False,
        indent=2,
    ),
    encoding="utf-8",
)
print(f"teacher_count_records={len(records)}")
print(f"total_teachers={sum(r['teacher_count'] for r in records)}")
