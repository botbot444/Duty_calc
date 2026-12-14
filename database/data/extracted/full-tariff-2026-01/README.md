# The rest of the ZRA tariff book – machine extract, January 2026

One product per tariff line of the main tariff (First Schedule) that DutyCalc did not already have, with the import
rates that could be read safely. Made by `docs/tariff-extract/build_full_tariff.py` from the machine extract
`docs/tariff-extract/hs_codes_2026-01.csv` (see that folder's README). `php artisan migrate:fresh --seed` loads it last
(`ExtractedTariffSeeder`); on an existing database run `php artisan db:seed --class=ExtractedTariffSeeder` once.

**Status: read from the PDF by a script, NOT checked by a person.** Every line and customs/excise rule cites the source
"ZRA Customs and Excise Tariff, January 2026 (machine extract, not checked)", so these rows are easy to find in the
admin portal. Check a product against its printed page before relying on it, then move it to `../../verified/`.

| File | Rows |
| --- | --- |
| `tariff_sources.csv` | 1 (the machine-extract source) |
| `tariff_lines.csv` | 6,206 |
| `catalogue_items.csv` | 6,206 (`CAT-` + the 8-digit code, e.g. `CAT-84713000` laptops) |
| `tariff_rules.csv` | 12,249 |
| `skipped.csv` | 515 lines left out, each with the reason |

## What was taken, and what was not

- **Customs duty**: "n%" as a percentage of the customs value, "free" as a sourced 0%.
- **Starred duties** (`*`, `**`, `***`): the rate is in a footnote, often "n% or K x/kg, whichever is greater".
  The script does not guess it: **125 lines have no rules at all**, so an estimate for them answers `unsupported`
  (VAT and excise are charged on top of the duty, so they cannot be added alone).
- **Excise**: a percentage (on CIF + duty), or a kwacha amount per litre or per tonne on lines counted in that unit.
  Lines whose excise could not be read as a rate for their unit are left out (18), because an estimate without it
  would be too low.
- **VAT**: S (and S*) = 16% from ZRA's VAT page, like the other folders; E (exempt) and Z (zero-rated) = 0% citing
  the book's page.
- **Units**: as printed. Lines with no unit in the book ("-") are counted in pieces; lines in decalitres, quintals or
  "per 100" are left out (45).
- **Left out**: lines already in DutyCalc (263), motor vehicles and motorcycles (138, out of scope), lines with no
  readable rate (41), and codes printed twice in the book (10).
- **No export duty**: these lines are not in the Ninth Schedule, so export estimates for them answer `unsupported`.
- **No search words** (`product_aliases.csv`): product names are the book's wording, so typed searches for everyday
  words ("laptop", "earphones") may not find them yet. Photo identification finds them by HS heading.

## Known weak spots

- Names and descriptions come from text that wraps across lines and pages in the PDF; some are cut short or merged
  with a neighbour. Rates were read by what each column may contain, so they are more reliable than names.
- Page numbers are the printed numbers, which repeat in places in the book; `skipped.csv` and the extract also give
  the PDF page.
