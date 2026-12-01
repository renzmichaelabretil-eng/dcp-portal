import json
from collections import OrderedDict
from pathlib import Path
import pdfplumber

source = Path(r"C:\Users\Renz Michael\Downloads\Leyte - L4T DCP 2025.pdf")
target = Path(r"C:\xampp\htdocs\dcp-portal\data\l4t_2024_recipients.json")

records = OrderedDict()
raw_rows = 0
with pdfplumber.open(source) as pdf:
    for page in pdf.pages:
        for table in page.extract_tables():
            for row in table:
                if len(row) < 7:
                    continue
                school_id = str(row[2] or "").strip()
                if not school_id.isdigit():
                    continue
                school_name = str(row[3] or "").strip()
                try:
                    packages = int(str(row[4] or "0").strip())
                    laptops = int(str(row[5] or "0").strip())
                except ValueError:
                    continue
                remarks = str(row[6] or "").strip()
                raw_rows += 1
                if school_id not in records:
                    records[school_id] = {
                        "school_id": school_id,
                        "school_name": school_name,
                        "packages": 0,
                        "laptops": 0,
                        "source_rows": 0,
                        "source_names": [],
                        "source_remarks": [],
                    }
                # Repeated School IDs in this PDF are aliases for the same delivery,
                # not additional packages. Keep one delivery using the largest values.
                records[school_id]["packages"] = max(records[school_id]["packages"], packages)
                records[school_id]["laptops"] = max(records[school_id]["laptops"], laptops)
                records[school_id]["source_rows"] += 1
                if school_name and school_name not in records[school_id]["source_names"]:
                    records[school_id]["source_names"].append(school_name)
                if remarks and remarks not in records[school_id]["source_remarks"]:
                    records[school_id]["source_remarks"].append(remarks)

payload = {
    "source": source.name,
    "program_year": 2024,
    "package_type": "Laptop for Teacher (L4T)",
    "raw_rows": raw_rows,
    "unique_schools": len(records),
    "total_packages": sum(r["packages"] for r in records.values()),
    "total_laptops": sum(r["laptops"] for r in records.values()),
    "records": list(records.values()),
}
target.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")
print(f"raw_rows={payload['raw_rows']}")
print(f"unique_schools={payload['unique_schools']}")
print(f"total_packages={payload['total_packages']}")
print(f"total_laptops={payload['total_laptops']}")
duplicates = [r for r in records.values() if r["source_rows"] > 1]
print(f"duplicate_source_ids={len(duplicates)}")
for record in duplicates:
    print(f"duplicate={record['school_id']}|rows={record['source_rows']}|names={' / '.join(record['source_names'])}")
