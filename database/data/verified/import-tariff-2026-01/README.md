# Zambian import charges – ZRA tariff book, January 2026

Import rates for the catalogue lines added by `../export-tariff-2026-01/`. `php artisan migrate:fresh --seed` loads them
last (`VerifiedTariffSeeder`). By hand, **load that folder first**: these rules attach to its tariff lines. Both sources
they cite (the tariff book and ZRA's VAT page) are in `../../sample/tariff_sources.csv`.

| File | Rows | What it adds |
| --- | --- | --- |
| `tariff_rules.csv` | 452 | Customs duty and VAT for 226 lines (2 rules each) |

**Status: taken from the book, not yet checked by a second person.**

## Where each value comes from

- **Customs duty**: the "Cust. Duty Rate" column of the main tariff (`docs/Customs-Tariff-Book.pdf`), on the printed
  page given in `source_page`. "free" is a sourced `0` rate. Charged on the customs value (CIF):
  `customs_value`.
- **Excise**: none of these 226 lines has an excise rate in the book ("-"), so there are no excise rules.
  Excise is charged only where a line has a rule (`config/dutycalc.php`).
- **VAT**: the book only marks each line S (standard), E (exempt) or Z (zero-rated). The letter is on the same page
  as the line's customs duty, so the customs duty rule's page is also where to check it. **All 226 lines are S.**
  The standard rate, 16%, is not printed in the book; it comes from ZRA's
  [Tax Information page](https://www.zra.org.zm/tax-information/) (Value Added Tax: "supplies that attract VAT at the
  prescribed standard rate 16%"), retrieved 2026-11-29 and recorded as page 1. VAT is charged on CIF + customs
  duty (`customs_value|customs_duty`), sequence 3.
- **Dates:** every rule starts on `2026-01-01`, the month of the tariff edition, like the export rules.
- Page numbers are the printed page numbers at the foot of each page. They are not the PDF viewer's page, and the
  gap between the two changes through the book.

## Points to check

1. **No import rules** for 8106.10.00, 8106.90.00 (bismuth scrap) and 8109.30.00 (zirconium scrap): the main tariff
   has no such lines (it uses 8106.10.10 / 8106.90.10 and 8109.31.00 / 8109.39.00). Import estimates for these three
   products answer `unsupported` until the right codes are agreed.
2. **7108.20.00 monetary gold** is marked `S*`, "eligible for VAT zero rating". It is entered as standard rated (16%);
   zero rating needs conditions the app does not ask about. The book also notes gold bullion supplied to a bank is
   VAT exempt.
3. Trade preferences (COMESA, SADC) are out of scope: these are the standard rates.
4. The tariff lines' units come from the Ninth Schedule. For some ores the main tariff counts in kg where the
   schedule says tonnes; it does not matter here because every import rule is a percentage.
