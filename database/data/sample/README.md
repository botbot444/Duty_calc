# Base data and starter products

Loaded first by `SampleTariffSeeder` (then `VerifiedTariffSeeder` loads `../verified/`). Since 2026-11-29 the
**tariff rates here come from the ZRA tariff book** (`docs/Customs-Tariff-Book.pdf`, January 2026) with their printed
page numbers. They have **not yet been checked by a second person**. The folder keeps its old name.

| File | What it holds | From the book? |
| --- | --- | --- |
| `tariff_sources.csv` | The tariff book, and ZRA's Tax Information page for the 16% VAT rate. The `verified/` folders cite both. | Sources |
| `countries.csv`, `trade_routes.csv` | Zambia, DR Congo, Tanzania; imports via Kasumbalesa and Nakonde, exports via Kasumbalesa. Mokambo and Kipushi are listed as not supported, so the `unsupported` route message can be tried. | No (to be confirmed) |
| `tariff_lines.csv`, `catalogue_items.csv`, `tariff_rules.csv` | The 8 starter products (CAT-0001 to CAT-0008) | **Yes** |
| `product_aliases.csv` | Search words. Bemba and Swahili ones are placeholders; the language specialist must confirm them. | No |
| `exchange_rates.csv` | **SAMPLE** USD rate, invented. Live rates replace it daily when the API answers. ZMW needs no row. | No |

## The starter products

| HS code | Item(s) | Customs duty | Excise | VAT | Export duty | Pages |
| --- | --- | --- | --- | --- | --- | --- |
| 6109.10.00 | CAT-0001 T-shirt, CAT-0002 vest | 25% | – | 16% (S) | none (0%) | 318 |
| 1006.30.00 | CAT-0003 rice | 15% | – | **exempt (E)**, entered as 0% | none | 74 |
| 1701.99.00 | CAT-0004 sugar | 25% | – | 16% | none | 93 |
| **2202.10.20** | CAT-0005 soft drink | 25% or K0.65 per litre, whichever is greater | **K2.00 per litre** | 16% on CIF + duty + excise | none | 89, footnote 90 |
| 8504.40.00 | CAT-0006 phone charger | free | – | 16% | none | 371 |
| 8528.72.00 | CAT-0007 colour TV | 25% | – | 16% | none | 381 |
| 1507.90.00 | CAT-0008 cooking oil (soya) | 25% or K4.00 per kg, whichever is greater | – | 16% | none | 85, footnote 88 |

- **Import duty** is charged on CIF (`customs_value`); VAT on CIF + customs duty (+ excise); sequence 1, 2, 3.
- The **"*" rates** are chapter footnotes: page 88 for chapter 15 (Act No. 18 of 2015), page 90 for chapter 22.
  Those rules cite the footnote page; the line cites the page where the line is printed.
- **The soft drink moved from 2202.10.00 to 2202.10.20.** The book has no 2202.10.00: heading 2202.10 is split into
  2202.10.10 (waters, not aerated) and 2202.10.20 (aerated waters). Its excise (Act No. 11 of 2025) is per litre, so
  the trader is asked for the quantity in litres.
- **VAT:** the letter (S, E or Z) is on the line's page. The 16% standard rate is not printed in the book and comes from
  ZRA's Tax Information page (page 1). Rice is E (exempt), so its VAT rule is a 0 rate citing page 74.
- **Export duty:** none of these goods is listed in the Ninth Schedule (Export Tariff, pages 543–550), so each has a
  0% export duty rule citing page 543, the schedule's first page. The app needs a sourced row for "no duty" and never
  treats a missing rule as zero. **Check this reading with ZRA**: it assumes goods not listed in the schedule carry
  no export duty.
- **Units** are the book's: T-shirts are counted in kg (they were in pieces before), the charger and TV in pieces.
- Dates: every line and rule starts on `2026-01-01`, the month of the tariff edition.

## File format

Loaded in this order by `App\Services\TariffData\TariffCsvImporter`; each file is optional.
Blank cells mean null. Booleans: `1/0`, `true/false` or `yes/no`.

1. `tariff_sources.csv` – name, document_url, edition, published_on, retrieved_on, verified_by
2. `countries.csv` – iso2, name, is_origin, is_destination
3. `trade_routes.csv` – origin_iso2, destination_iso2, border_post, supported, notes
4. `tariff_lines.csv` – hs_code, official_description, stat_unit (kg/u/l/t/m3/g), valid_from, valid_to, source_name, source_page
5. `catalogue_items.csv` – id (CAT-0000), hs_code, display_name, active
6. `product_aliases.csv` – catalogue_item_id, alias, language (en/bem/sw)
7. `tariff_rules.csv` – hs_code, tax_type, sequence, method, rate, specific_amount, specific_currency, combine,
   base_components (pipe-separated: value components `declared_value`, `freight`, `insurance` or `customs_value`
   (= all three), plus tax types charged earlier, e.g. `declared_value|freight`), origin_country, effective_from, effective_to,
   source_name, source_page
8. `exchange_rates.csv` – currency, rate_to_zmw, effective_from, effective_to, source

Rows refer to sources by exact `name` and to tariff lines by `hs_code` (the line valid on the rule's start date).
Rates are fractions: `0.16` means 16%. End dates are inclusive.
