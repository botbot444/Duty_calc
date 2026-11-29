# Common import goods – ZRA tariff book, January 2026

31 everyday goods small traders bring into Zambia from DR Congo and Tanzania, with their import charges (customs
duty, excise, VAT) and export duty, read from `docs/Customs-Tariff-Book.pdf`. `php artisan migrate:fresh --seed` loads
them (`VerifiedTariffSeeder`, after the export and import folders). By hand: the admin **Import CSV** page with all four
files, after `../../sample/tariff_sources.csv` (the two sources these rows cite).

**Status: taken from the book, not yet checked by a second person. The product list was chosen by Claude as a
starting point; the team should confirm it with traders at Kasumbalesa and Nakonde (EXPORT_PLAN Q2).**

| File | Rows |
| --- | --- |
| `tariff_lines.csv` | 31 |
| `catalogue_items.csv` | 31 (`CAT-2001` to `CAT-2031`) |
| `product_aliases.csv` | 88 English search words |
| `tariff_rules.csv` | 95: export duty, customs duty, VAT for every line, plus excise on shampoo and cement |

## The goods

Pages are printed page numbers, with the PDF page in brackets. **The book's printed numbering repeats** (printed 371
is both PDF 409, roofing sheets, and PDF 502, static converters), so use the PDF page to find a row.

| ID | Product | HS code | Unit | Customs duty | Excise | VAT | Page |
| --- | --- | --- | --- | --- | --- | --- | --- |
| CAT-2001 | Maize meal (mealie meal) | 1102.20.00 | kg | 25% or K1.00/kg, greater | – | exempt | 76 (PDF 76), footnote 77 (PDF 77) |
| CAT-2002 | Wheat flour | 1101.00.00 | kg | 25% or K1.00/kg, greater | – | 16% (S*) | 76 (PDF 76), footnote 77 (PDF 77) |
| CAT-2003 | Maize grain | 1005.90.90 | kg | 15% | – | exempt | 73 (PDF 73) |
| CAT-2004 | Beans (dried) | 0713.33.90 | kg | 25% | – | 16% | 61 (PDF 61) |
| CAT-2005 | Dried fish (e.g. kapenta) | 0305.59.00 | kg | 40% | – | exempt | 47 (PDF 47) |
| CAT-2006 | Onions | 0703.10.00 | kg | 25% | – | exempt | 58 (PDF 58) |
| CAT-2007 | Eggs (chicken) | 0407.21.00 | kg | 15% | – | exempt | 53 (PDF 53) |
| CAT-2008 | Salt (packed) | 2501.00.90 | kg | 15% | – | 16% | 97 (PDF 115) |
| CAT-2009 | Cooking oil (palm) | 1511.90.90 | kg | 25% or K4.00/kg, greater | – | 16% | 86 (PDF 86), footnote 88 (PDF 88) |
| CAT-2010 | Spaghetti and macaroni | 1902.19.00 | kg | 25% | – | 16% | 86 (PDF 97) |
| CAT-2011 | Biscuits (sweet) | 1905.31.00 | kg | 25% | – | 16% | 87 (PDF 98) |
| CAT-2012 | Sweets | 1704.90.00 | kg | 25% or K2.00/kg, greater | – | 16% | 94 (PDF 94), footnote 94 (PDF 94) |
| CAT-2013 | Washing powder and detergent | 3402.50.00 | kg | 25% | – | 16% | 179 (PDF 200) |
| CAT-2014 | Petroleum jelly | 3304.99.10 | kg | 25% | – | 16% | 175 (PDF 196) |
| CAT-2015 | Shampoo | 3305.10.00 | kg | 25% | 20% | 16% | 175 (PDF 196) |
| CAT-2016 | Wig (synthetic) | 6704.11.00 | u | 25% | – | 16% | 341 (PDF 373) |
| CAT-2017 | Human hair extensions and wigs | 6704.20.00 | u | 25% | – | 16% | 341 (PDF 373) |
| CAT-2018 | Toilet paper | 4818.10.00 | kg | 25% | – | 16% | 266 (PDF 287) |
| CAT-2019 | Plastic plates, cups and kitchenware | 3924.10.10 | kg | 25% | – | 16% | 224 (PDF 245) |
| CAT-2020 | Pots and pans (stainless steel) | 7323.93.00 | kg | 25% | – | 16% | 385 (PDF 423) |
| CAT-2021 | Blankets (synthetic) | 6301.40.00 | kg | 25% | – | 16% | 329 (PDF 361) |
| CAT-2022 | Second-hand clothes (salaula) | 6309.00.00 | kg | 25% or K2.50/kg, greater | – | 16% | 333 (PDF 365), footnote on the same page |
| CAT-2023 | Shoes, plastic or rubber (pairs) | 6402.99.00 | u | 25% | – | 16% | 335 (PDF 367) |
| CAT-2024 | Leather shoes (pairs) | 6403.99.00 | u | 25% | – | 16% | 336 (PDF 368) |
| CAT-2025 | Smartphone | 8517.13.00 | kg | free | – | 16% | 376 (PDF 507) |
| CAT-2026 | Solar panel | 8541.43.00 | kg | 10% | – | 16% (S*) | 387 (PDF 518) |
| CAT-2027 | Batteries (dry cells) | 8506.10.00 | u | 15% | – | 16% | 372 (PDF 503) |
| CAT-2028 | Electric iron | 8516.40.00 | u | 25% | – | 16% | 375 (PDF 506) |
| CAT-2029 | Bicycle | 8712.00.00 | u | 15% | – | 16% | 405 (PDF 536) |
| CAT-2030 | Cement | 2523.29.00 | t | 5% | K40.00/t | 16% | 100 (PDF 118) |
| CAT-2031 | Roofing sheets (galvanised, corrugated) | 7210.41.00 | t | 30% | – | 16% | 371 (PDF 409) |

## How the rows were made

- Same rules as the other folders: customs duty on CIF (`customs_value`), excise on CIF + duty (or per unit), VAT on
  CIF + duty (+ excise), sequence 1, 2, 3. Every line and rule starts on `2026-01-01`.
- **"Greater of" rates** are chapter footnotes and cite the footnote page: chapter 11 (page 77), 15 (page 88,
  Act No. 18 of 2015), 17 (page 94) and 63 (page 333). The trader is asked for the quantity in kg for these.
- **VAT:** "exempt" (E) is a 0 rate citing the line's page. 16% comes from ZRA's Tax Information page.
  **S\*** ("eligible for VAT zero rating": wheat flour, solar panels) is entered as 16%, because zero rating depends
  on conditions the app does not ask about.
- **Units** are the book's: pairs of shoes and pieces ("No.") are `u`; wigs have no unit in the book ("-") and are
  counted in pieces; smartphones and solar panels are counted in kg in the book (their rates are percentages, so the
  trader is not asked for a quantity).
- **Export duty:** none of these goods is in the Ninth Schedule (pages 543–550), so each has a sourced 0% export duty
  citing page 543, like the starter products. Confirm with ZRA. Export bans and permits (for example on maize) are not
  checked by the app.

## Left out on purpose

- **Toilet soap (3401.11):** chapter 34 has two different "*" footnotes (25% or K2.50/kg, and 25% or K2/kg) and
  the book does not say which line each belongs to; soap is also counted in quintals.
- **Chitenge / printed cotton fabric (5208.52):** "**" is K1.82 per kg, but the line is counted in square metres.
- **Beer, spirits and cigarettes:** high excise with several footnotes; add them once the team wants them.
- **Vehicles and motorcycles:** out of scope.
