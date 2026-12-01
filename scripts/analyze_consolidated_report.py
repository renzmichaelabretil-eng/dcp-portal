import re
import sqlite3
from collections import Counter
from pathlib import Path
import pandas as pd

source = Path(r"C:\Users\Renz Michael\Downloads\Consolidated-Report-on-Equipments-Received(2020-2024).xlsx")
database = Path(r"C:\xampp\htdocs\dcp-portal\data\dcp_monitor.sqlite")

df = pd.read_excel(source, sheet_name="FINAL Report", header=4, dtype={"School ID": str})
df.columns = ["school_id", "school_name", "equipment", "batch", "feedback"]
for column in df.columns:
    df[column] = df[column].fillna("").astype(str).str.strip()
df["school_id"] = df["school_id"].str.replace(r"\.0$", "", regex=True)
df = df[df["school_id"].str.fullmatch(r"\d+")]

batch_counts = Counter(df["batch"])
equipment_counts = Counter(df["equipment"])
year_counts = Counter()
program_counts = Counter()
rows_without_year = []
for row in df.to_dict(orient="records"):
    years = re.findall(r"\b(20(?:1[8-9]|2[0-9]))\b", row["batch"])
    if not years:
        rows_without_year.append(row)
    for year in set(years):
        year_counts[year] += 1
    upper = row["batch"].upper()
    if "L4T" in upper:
        program_counts["L4T"] += 1
    if "ELC" in upper:
        program_counts["ELC"] += 1
    if "DCP" in upper and "L4T" not in upper and "ELC" not in upper:
        program_counts["Generic DCP"] += 1

conn = sqlite3.connect(database)
db_ids = {row[0] for row in conn.execute("SELECT school_id FROM schools")}
unmatched = df[~df["school_id"].isin(db_ids)][["school_id", "school_name"]].drop_duplicates()
duplicate_rows = df[df.duplicated(["school_id"], keep=False)].sort_values("school_id")

print(f"valid_rows={len(df)}")
print(f"unique_school_ids={df['school_id'].nunique()}")
print(f"duplicate_school_rows={len(duplicate_rows)}")
print(f"rows_without_year={len(rows_without_year)}")
print(f"unmatched_school_ids={len(unmatched)}")
print(f"year_counts={dict(sorted(year_counts.items()))}")
print(f"program_markers={dict(program_counts)}")
print("top_batch_patterns:")
for value, count in batch_counts.most_common(25):
    print(f"{count}\t{value}")
print("top_equipment_patterns:")
for value, count in equipment_counts.most_common(20):
    print(f"{count}\t{value}")
if rows_without_year:
    print("rows_without_year_details:")
    for row in rows_without_year[:30]:
        print(row)
if not unmatched.empty:
    print("unmatched_details:")
    for row in unmatched.to_dict(orient="records"):
        print(row)
if not duplicate_rows.empty:
    print("duplicate_school_details:")
    for row in duplicate_rows[["school_id", "school_name", "equipment", "batch"]].to_dict(orient="records")[:40]:
        print(row)
