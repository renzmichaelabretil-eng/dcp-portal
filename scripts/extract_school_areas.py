import json
from pathlib import Path
import pandas as pd

source = Path(r"C:\Users\Renz Michael\Documents\LIST OF ALL SCHOOL PER AREA.xlsx")
target = Path(r"C:\xampp\htdocs\dcp-portal\data\school_areas.json")

records = []
seen = {}
conflicts = []

for sheet_name in pd.ExcelFile(source).sheet_names:
    area = sheet_name.removeprefix("Area ").strip()
    frame = pd.read_excel(source, sheet_name=sheet_name, dtype={"School ID": str})
    if "School ID" not in frame.columns:
        continue
    name_column = "Elementary" if "Elementary" in frame.columns else "School Name"
    for _, row in frame.iterrows():
        school_id = str(row.get("School ID", "")).replace(".0", "").strip()
        if not school_id or school_id.lower() == "nan":
            continue
        record = {
            "school_id": school_id,
            "area": area,
            "district": str(row.get("District", "")).strip(),
            "school_name": str(row.get(name_column, "")).strip(),
        }
        if school_id in seen and seen[school_id] != area:
            conflicts.append({"school_id": school_id, "areas": [seen[school_id], area]})
            continue
        seen[school_id] = area
        records.append(record)

target.write_text(
    json.dumps({"source": source.name, "records": records, "conflicts": conflicts}, ensure_ascii=False, indent=2),
    encoding="utf-8",
)
print(f"assignments={len(records)}")
print(f"unique_school_ids={len(seen)}")
print(f"area_conflicts={len(conflicts)}")
