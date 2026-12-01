import json
from pathlib import Path
import pandas as pd

source = Path(r"C:\Users\Renz Michael\Downloads\DCP Recepients (2022-2025).xlsx")
target = Path(r"C:\xampp\htdocs\dcp-portal\data\dcp_recipients_2022_2025.json")

package_info = {
    "E-Learning Cart (eLC)": {
        "quantity": 1,
        "remarks": "Bundle contents: 45 learner laptops, 1 teacher laptop, and 1 Smart TV.",
    },
    "Smart TV Package": {
        "quantity": 5,
        "remarks": "Default contents: 5 Smart TVs.",
    },
    "Laptop for Teacher (L4T)": {
        "quantity": 5,
        "remarks": "Default contents: 5 teacher laptops.",
    },
}

records = {}

def add_record(school_id, school_name, year, package_type, source_remark=""):
    school_id = str(school_id).replace(".0", "").strip()
    if not school_id.isdigit():
        return
    key = (school_id, int(year), package_type)
    remarks = package_info[package_type]["remarks"]
    if source_remark:
        remarks += f" Source remarks: {source_remark}"
    if key not in records:
        records[key] = {
            "school_id": school_id,
            "school_name": str(school_name).strip(),
            "program_year": int(year),
            "package_type": package_type,
            "quantity": package_info[package_type]["quantity"],
            "funding_source": f"DCP {year}",
            "status": "Received",
            "remarks": remarks,
        }

elc = pd.read_excel(source, sheet_name="eLC - Secondary", header=1, dtype=str).fillna("")
for _, row in elc.iterrows():
    for year in (2022, 2023, 2024):
        if str(row.get(f"DCP {year}", "")).strip():
            add_record(row.get("School ID", ""), row.get("School Name", ""), year, "E-Learning Cart (eLC)", row.get("Remarks", ""))

stv = pd.read_excel(source, sheet_name="sTV - Elementary", header=1, dtype=str).fillna("")
for _, row in stv.iterrows():
    for year in (2022, 2023, 2024, 2025):
        if str(row.get(f"DCP {year}", "")).strip():
            add_record(row.get("School ID", ""), row.get("School Name", ""), year, "Smart TV Package", row.get("Remarks", ""))

l4t = pd.read_excel(source, sheet_name="Laptop 4 Teacher", header=0, dtype=str).fillna("")
for _, row in l4t.iterrows():
    for year in (2023, 2024, 2025):
        if str(row.get(year, "")).strip():
            add_record(row.get("School ID", ""), row.get("Scool Name", ""), year, "Laptop for Teacher (L4T)")

payload = {
    "source": source.name,
    "records": list(records.values()),
    "authoritative_l4t_years": [2023, 2024, 2025],
}
target.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")

counts = {}
for record in records.values():
    key = f"{record['program_year']}|{record['package_type']}"
    counts[key] = counts.get(key, 0) + 1
print(f"receipt_records={len(records)}")
print("record_counts=" + json.dumps(counts, sort_keys=True))
