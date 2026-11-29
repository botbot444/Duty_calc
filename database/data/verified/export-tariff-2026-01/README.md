# Zambian export duties – ZRA tariff book, January 2026

These files hold every line of the **Ninth Schedule (Section 72A), Export Tariff** in
`docs/Customs-Tariff-Book.pdf` ("Last updated in January 2026"), on printed pages 543–550.
`php artisan migrate:fresh --seed` loads them (`VerifiedTariffSeeder`). By hand: the admin **Import CSV** page (choose all
four files at once) or `TariffCsvImporter::importDirectory()`, after `../../sample/tariff_sources.csv`, which holds the
tariff-book source these rows cite. The importer validates everything first and saves nothing if any row is wrong.

| File | Rows | What it adds |
| --- | --- | --- |
| `tariff_lines.csv` | 229 | One line per 8-digit HS code, with the book's wording and unit |
| `catalogue_items.csv` | 229 | `CAT-1001` to `CAT-1229`, one plain-English product per line |
| `tariff_rules.csv` | 229 | One `export_duty` rule per line |
| `product_aliases.csv` | 33 | A few common English search words (charcoal, timber, copper scrap, gold, …) |

**Status: taken from the book, not yet checked by a second person.** The plan asks for a second check of every
row before real use (`docs/IMPLEMENTATION_PLAN.md`, "Verified tariff data"). Leave `verified_by` blank until then.

## How the rows were made

- **Page numbers are the printed page numbers** (the number at the foot of each page), not the PDF viewer's page.
  PDF page = printed page + 131.
- **Rules** cite the Ninth Schedule page. **Lines** cite the page their wording comes from: the schedule itself, or the main
  tariff where the schedule gives only a 4-digit heading (see below).
- **Dates:** the book gives no start date for the schedule, so every line and rule starts on `2026-01-01`, the month of this
  edition. Change this if ZRA or the Act gives a different date.
- **Value:** every rule is charged on `declared_value` (FOB), the default for open question Q1 in `docs/EXPORT_PLAN.md`.
- **Rates:** `10%` is `0.10`; `free` (zinc concentrates 2608.00.21 and 2608.00.29) is a sourced `0` rate.
- **Footnote rates** (page 550) are `compound` rules with `combine = max`:
  - `*` "25% or K80 per tonne, whichever is greater" (7204.41, 7204.49, 7204.50)
  - `**` "25% or K1,000 per tonne, whichever is greater" (other ferrous scrap, copper scrap and the chapter 75–81 waste and scrap)

  Where the schedule's unit is **kg**, the per-tonne amount is divided exactly by 1,000 (K80/t = K0.0800/kg,
  K1,000/t = K1.0000/kg), so the trader enters kilograms as the book says. Where the unit is tonnes
  (7404.00.00 copper scrap, 8106 bismuth scrap) the amount stays K1,000 per tonne.
- **Units** follow the schedule: `t` tonne, `kg`, `m3` (timber), `u` for "No." (raw pig and goat skins). `t`, `m3` and `g`
  were added to `App\Enums\StatUnit` for this.

## Headings expanded to 8-digit lines

For hides (41.01, 41.02), wood (44.01–44.13) and pearls, stones and precious metals (71.01–71.12), the schedule gives only the
4-digit heading with one rate. The app needs 8-digit codes, so each heading is expanded into every 8-digit line listed under it
in the main tariff (printed pages 235, 244–249 and 356–358). Each line takes the heading's export rate and unit.

- The schedule gives **no unit** ("-") for 71.01–71.12. The main tariff unit is used where it has one (`g` for silver, gold,
  platinum and scrap; `kg` for 7102.10, 7102.21 and 7102.29). Pearls and the other stones have no unit anywhere in the book,
  so **`g` was chosen**. This does not change the duty (all are percentage rates), only the unit shown to the trader.
- 4407.99.00 appears twice in the main tariff (page 247); it is one line here.

## Points to check

1. **Codes that are not in the main tariff.** The schedule prints 8106.10.00, 8106.90.00 (bismuth scrap) and 8109.30.00
   (zirconium scrap). The main tariff has 8106.10.10 / 8106.90.10 ("Waste and scrap of bismuth") and 8109.31.00 / 8109.39.00
   instead. The codes are kept as printed in the schedule; ask ZRA which code a trader declares.
2. **"Ex" codes** (8103.30.00, 8111.00.00, 8112.31.00, 8112.39.00, 8112.41.00, 8112.49.00): the duty covers only part of
   the code (the waste and scrap). The line description ends in "(Ex)" and the product names say "scrap".
3. **Remark "Act No. 25 of 2022"** is printed beside heading 26.08 (zinc), next to the zinc concentrate lines that are free.
   It is not stored; the source page is enough to find it.
4. **Goods not in the schedule** have no export rule here. The app answers `unsupported` for them; it never assumes 0%.
5. The display names are written for traders (for example "Tropical hardwood logs (e.g. mukula, mukwa)"). The official
   wording is in `tariff_lines.csv`.
6. Bemba and Swahili search words are not included; the language specialist should add them.
7. **Catalogue IDs start at CAT-1001** so they do not clash with the sample items (CAT-0001 to CAT-0008) or items added by hand.
