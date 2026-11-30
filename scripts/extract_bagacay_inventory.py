from __future__ import annotations

import json
import sys
from collections import Counter, defaultdict
from pathlib import Path
from openpyxl import load_workbook

SOURCE = Path(r"C:\Users\Renz Michael\Downloads\120883-Bagacay Elementary School_ict-equipment-inventory.xlsx")
sys.stdout.reconfigure(encoding="utf-8")
wb = load_workbook(SOURCE, data_only=True, read_only=False)

def row_values(ws, row_number: int) -> list:
    return [ws.cell(row_number, column).value for column in range(1, ws.max_column + 1)]

def records_from_sheet(sheet_name: str, key_row: int, start_row: int, identity_keys: tuple[str, ...]) -> tuple[list[str], list[dict]]:
    ws = wb[sheet_name]
    keys = [str(value).strip() if value not in (None, "") else f"column_{i}" for i, value in enumerate(row_values(ws, key_row), 1)]
    records = []
    for row_number in range(start_row, ws.max_row + 1):
        values = row_values(ws, row_number)
        record = {keys[i]: value for i, value in enumerate(values) if value not in (None, "")}
        if any(record.get(key) not in (None, "", 0) for key in identity_keys):
            record["_row"] = row_number
            records.append(record)
    return keys, records

equipment_keys, equipment = records_from_sheet("Equipment", 1, 6, ("property_no", "serial_number"))
personnel_keys, personnel = records_from_sheet("Personnel", 1, 4, ("employee_number", "name", "full_name"))
isp_keys, isp_accounts = records_from_sheet("ISP Account", 1, 4, ("isp", "isp_billing_account_no"))
speed_keys, speed_tests = records_from_sheet("ISP Speed Test Results", 1, 4, ("isp", "isp_billing_account_number"))

package_summary: dict[str, dict] = defaultdict(lambda: {"items": 0, "item_types": Counter(), "total_cost": 0.0, "years": Counter()})
condition_summary = Counter()
for item in equipment:
    package = str(item.get("dcp_package") or "Non-DCP / Unspecified")
    item_type = str(item.get("item") or "Unspecified")
    year = str(item.get("dcp_year") or "Unspecified")
    cost = item.get("acquisition_cost") or 0
    try:
        cost_value = float(cost)
    except (TypeError, ValueError):
        cost_value = 0.0
    package_summary[package]["items"] += 1
    package_summary[package]["item_types"][item_type] += 1
    package_summary[package]["years"][year] += 1
    package_summary[package]["total_cost"] += cost_value
    for key in ("non_functional", "erquipment_condition", "disposition_status"):
        if item.get(key) not in (None, ""):
            condition_summary[str(item[key])] += 1

stakeholder_ws = wb["Stakeholder Profile"]
stakeholder_nonempty = []
for row in stakeholder_ws.iter_rows():
    values = [cell.value for cell in row]
    if any(value not in (None, "") for value in values):
        stakeholder_nonempty.append({"row": row[0].row, "values": values})

internet_ws = wb["Internet Connectivity"]
internet_answers = []
for row in range(3, internet_ws.max_row + 1):
    question = internet_ws.cell(row, 3).value
    label = internet_ws.cell(row, 4).value
    answer = internet_ws.cell(row, 5).value
    if question not in (None, "") or (label not in (None, "") and answer not in (None, "")):
        internet_answers.append({"row": row, "question": question, "label": label, "answer": answer})

output = {
    "stakeholder_profile": stakeholder_nonempty,
    "equipment_headers": {
        "machine": equipment_keys,
        "display": row_values(wb["Equipment"], 3),
    },
    "equipment_count": len(equipment),
    "equipment_records": equipment,
    "package_summary": {
        package: {
            "items": values["items"],
            "item_types": dict(values["item_types"]),
            "years": dict(values["years"]),
            "total_cost": values["total_cost"],
        }
        for package, values in package_summary.items()
    },
    "condition_summary": dict(condition_summary),
    "personnel_count": len(personnel),
    "personnel_records": personnel,
    "internet_connectivity": internet_answers,
    "isp_accounts": isp_accounts,
    "speed_tests": speed_tests,
}

print(json.dumps(output, ensure_ascii=False, default=str, indent=2))
