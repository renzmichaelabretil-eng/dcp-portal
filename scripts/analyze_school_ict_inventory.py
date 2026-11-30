from __future__ import annotations

import json
import sys
from pathlib import Path
from openpyxl import load_workbook

SOURCE = Path(r"C:\Users\Renz Michael\Downloads\120883-Bagacay Elementary School_ict-equipment-inventory.xlsx")
sys.stdout.reconfigure(encoding="utf-8")

wb_formula = load_workbook(SOURCE, data_only=False, read_only=False)
wb_values = load_workbook(SOURCE, data_only=True, read_only=False)

result: dict[str, object] = {"file": SOURCE.name, "sheets": []}
for ws in wb_formula.worksheets:
    value_ws = wb_values[ws.title]
    rows = []
    formulas = []
    nonempty = []
    for row in ws.iter_rows():
        values = []
        row_has_value = False
        for cell in row:
            value = cell.value
            if value is not None:
                row_has_value = True
                nonempty.append(cell.coordinate)
                if isinstance(value, str) and value.startswith("="):
                    formulas.append(
                        {
                            "cell": cell.coordinate,
                            "formula": value,
                            "cached_value": value_ws[cell.coordinate].value,
                        }
                    )
            values.append(value)
        if row_has_value:
            rows.append({"row": row[0].row, "values": values})

    result["sheets"].append(
        {
            "name": ws.title,
            "max_row": ws.max_row,
            "max_column": ws.max_column,
            "merged_cells": [str(rng) for rng in ws.merged_cells.ranges],
            "freeze_panes": str(ws.freeze_panes) if ws.freeze_panes else None,
            "auto_filter": ws.auto_filter.ref,
            "tables": list(ws.tables.keys()),
            "nonempty_range": [nonempty[0], nonempty[-1]] if nonempty else None,
            "formulas": formulas,
            "rows": rows,
        }
    )

print(json.dumps(result, ensure_ascii=False, default=str, indent=2))
