import json
import pandas as pd
from pathlib import Path

source = Path(r"C:\Users\Renz Michael\Documents\LIST OF ALL SCHOOL V1.xlsx")
target = Path(r"C:\xampp\htdocs\dcp-portal\data\schools.json")

df = pd.read_excel(source, sheet_name="ALL", dtype={"School ID": str})
df = df.rename(columns={
    "District": "district",
    "School ID": "school_id",
    "Elementary": "school_name",
    "Attended": "attended",
})
df = df[["district", "school_id", "school_name", "attended"]].copy()
df["district"] = df["district"].fillna("").astype(str).str.strip()
df["school_id"] = df["school_id"].fillna("").astype(str).str.replace(r"\.0$", "", regex=True).str.strip()
df["school_name"] = df["school_name"].fillna("").astype(str).str.strip()
df["attended"] = df["attended"].fillna(False).astype(bool)
df = df[(df["school_id"] != "") & (df["school_name"] != "")]
df = df.drop_duplicates(subset=["school_id"], keep="first")

target.parent.mkdir(parents=True, exist_ok=True)
target.write_text(json.dumps(df.to_dict(orient="records"), ensure_ascii=False, indent=2), encoding="utf-8")
print(f"Extracted {len(df)} schools to {target}")
