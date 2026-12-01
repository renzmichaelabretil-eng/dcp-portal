import json
import re
from pathlib import Path
import pandas as pd

source = Path(r"C:\Users\Renz Michael\Downloads\Consolidated-Report-on-Equipments-Received(2020-2024).xlsx")
target = Path(r"C:\xampp\htdocs\dcp-portal\data\consolidated_receipts_2020_2024.json")

df = pd.read_excel(source, sheet_name="FINAL Report", header=4, dtype={"School ID": str})
df.columns = ["school_id", "school_name", "equipment", "batch", "feedback"]
for column in df.columns:
    df[column] = df[column].fillna("").astype(str).str.strip()
df["school_id"] = df["school_id"].str.replace(r"\.0$", "", regex=True)
df = df[df["school_id"].str.fullmatch(r"\d+")]

package_rules = {
    "L4T": ("Laptop for Teacher (L4T)", 5, "Default contents: 5 teacher laptops."),
    "ELC": (
        "E-Learning Cart (eLC)",
        1,
        "Bundle contents: 45 learner laptops, 1 teacher laptop, and 1 Smart TV.",
    ),
    "STV": ("Smart TV Package", 5, "Default contents: 5 Smart TVs."),
    "DCP": ("DCP Equipment Package", 1, "Package quantity: 1."),
}

pending_terms = (
    "incomplete",
    "lacking",
    "no group photo",
    "no individual",
    "no selfie",
    "follow instruction",
)

records = []
seen = set()
for source_row, row in enumerate(df.to_dict(orient="records"), start=6):
    segments = [segment.strip() for segment in re.split(r"\s*/\s*", row["batch"]) if segment.strip()]
    for segment in segments:
        years = re.findall(r"\b(20(?:1[8-9]|2[0-9]))\b", segment)
        if not years:
            continue
        upper = segment.upper()
        program = "L4T" if "L4T" in upper else "ELC" if "ELC" in upper else "STV" if "STV" in upper else "DCP"
        package_type, quantity, default_contents = package_rules[program]
        for year_text in years:
            year = int(year_text)
            key = (row["school_id"], year, package_type)
            if key in seen:
                continue
            seen.add(key)
            remarks = [default_contents]
            if row["equipment"]:
                remarks.append(f"Reported equipment: {row['equipment']}.")
            if row["feedback"]:
                remarks.append(f"Teacher feedback: {row['feedback']}")
            feedback_lower = row["feedback"].lower()
            status = "Pending Documentation" if any(term in feedback_lower for term in pending_terms) else "Received"
            records.append(
                {
                    "school_id": row["school_id"],
                    "school_name": row["school_name"],
                    "program_year": year,
                    "package_type": package_type,
                    "quantity": quantity,
                    "funding_source": f"DCP {year}",
                    "status": status,
                    "remarks": " ".join(remarks),
                    "source_row": source_row,
                    "source_batch": row["batch"],
                }
            )

new_school_parent_map = {
    "313310": "500233",
    "344674": "303421",
    "121407": "502717",
    "344766": "303382",
    "344695": "303417",
    "344690": "306023",
    "344765": "303434",
}

payload = {
    "source": source.name,
    "source_rows": len(df),
    "records": records,
    "new_school_parent_map": new_school_parent_map,
}
target.write_text(json.dumps(payload, ensure_ascii=False, indent=2), encoding="utf-8")

counts = {}
for record in records:
    key = f"{record['program_year']}|{record['package_type']}"
    counts[key] = counts.get(key, 0) + 1
print(f"source_rows={len(df)}")
print(f"receipt_records={len(records)}")
print(f"unique_schools={df['school_id'].nunique()}")
print(f"record_counts={json.dumps(counts, sort_keys=True)}")
