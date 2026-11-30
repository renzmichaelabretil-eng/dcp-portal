from __future__ import annotations

import json
import sys
from pathlib import Path
from openpyxl import load_workbook

SOURCE = Path(r"C:\Users\Renz Michael\Downloads\120883-Bagacay Elementary School_ict-equipment-inventory.xlsx")
sys.stdout.reconfigure(encoding="utf-8")
wb = load_workbook(SOURCE, data_only=True, read_only=False)

summary = []
for ws in wb.worksheets:
    samples = []
    meaningful_rows = 0
    nonempty_cells = 0
    for row in ws.iter_rows():
        values = [cell.value for cell in row]
        compact = [value for value in values if value not in (None, "")]
        nonempty_cells += len(compact)
        if len(compact) >= 2:
            meaningful_rows += 1
            if len(samples) < 12:
                samples.append(
                    {
                        "row": row[0].row,
                        "values": [str(value)[:160] if value is not None else None for value in values[:25]],
                    }
                )
    summary.append(
        {
            "sheet": ws.title,
            "dimensions": ws.calculate_dimension(),
            "max_row": ws.max_row,
            "max_column": ws.max_column,
            "nonempty_cells": nonempty_cells,
            "meaningful_rows": meaningful_rows,
            "samples": samples,
        }
    )

print(json.dumps(summary, ensure_ascii=False, indent=2))
