# HS codes extracted from the ZRA Customs Tariff Book

`hs_codes_2026-01.csv` lists every 8-digit HS code in the **First Schedule (main tariff)** of
`docs/Customs-Tariff-Book.pdf` ("Last updated in January 2026"), PDF pages 30–586, with the rates printed beside it.

**This is a machine extraction, not verified data.** Do not load it into the app as it is. Use it to find codes and
rates quickly, then copy the rows you need into `database/data/verified/` after checking each one against the book's
printed page (rule 6: every row needs a source and page number; a second person checks it).

## Columns

| Column | Meaning |
|---|---|
| `hs_code` | 8-digit national tariff code, e.g. `6109.10.00` |
| `heading` | 4-digit HS heading, taken from the code (e.g. `61.09`) |
| `heading_description` | Heading text from the book; blank where the layout hid it |
| `parents` | The dashed lines above the row, joined with ` > ` (e.g. `Buffalo > Pure-bred breeding animals`) |
| `description` | The row's own description |
| `unit` | Statistical unit of quantity (`kg`, `No.`, `litre`, `m2`, …) |
| `customs_duty` | Customs duty rate as printed (`15%`, `free`, `*`, `**`, `***`) |
| `excise_duty` | Excise rate as printed (`-` means none; `K2.00/l` is a specific rate) |
| `vat` | `S` standard-rated, `E` exempt, `Z` zero-rated; `S*` as printed (see the book's notes) |
| `remarks` | Remarks column, e.g. `Act 18 of 2025` |
| `pdf_page` / `printed_page` | Where the row is; cite `printed_page` |
| `needs_check` | `yes` where no rate could be read (42 rows); read those from the book |

Stars in the duty columns (`*`, `**`, `***`) point to notes or specific rates in the book. They are not percentages:
look them up before using the row.

## Known limits

- 6,721 rows, 6,715 distinct codes. Six codes appear twice in the book itself
  (`0804.20.10`, `0805.21.20`, `3902.90.11`, `4114.10.00`, `4114.20.00`, `4407.99.00`).
- Descriptions that wrap around a page break or sit beside the heading number can be cut short or merged with
  the next line. Rates were matched by content (units, `%`, `free`, VAT letters), so they are more reliable than
  the descriptions, but still check them.
- The later schedules are **not** included: Second (excise tariff), Third (used motor vehicles), Fourth (surtax),
  Eighth, and Ninth (export tariff, already used in `database/data/verified/export-tariff-2026-01/`).

## Re-running

The PDF stays out of Git. With Git for Windows' `pdftotext` (xpdf 4):

```powershell
& "C:\Program Files\Git\mingw64\bin\pdftotext.exe" -table -enc UTF-8 docs\Customs-Tariff-Book.pdf $env:TEMP\tariff_table.txt
python -I docs\tariff-extract\extract_hs_codes.py $env:TEMP\tariff_table.txt docs\tariff-extract\hs_codes_2026-01.csv
```
