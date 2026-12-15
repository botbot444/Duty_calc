# Everyday goods with search words – January 2026

162 everyday goods (`CAT-3001` to `CAT-3162`) under the names traders type, with 542 English search words, so typed
search finds "toothpaste" and not only the book's "Dentifrices". `php artisan migrate:fresh --seed` loads them last
(`EverydayGoodsSeeder`); on an existing database run `php artisan db:seed --class=EverydayGoodsSeeder` once.

**Status: the goods and their HS codes were chosen by Claude and are not checked by a second person.** Most goods share
a tariff line already in DutyCalc (nearly all from `../full-tariff-2026-01/`) and use its rates. The same line is also
listed under the book's own wording.

## Added here from the book

- **New lines** (the extract skipped them for their unit or an unclear rate): toothbrushes 9603.21, razors 8212.10,
  matches 3605.00, liquid soap 3401.30, bar soap 3401.11.90 and 3401.19.90, ballpoint pens 9608.10, refined sunflower
  oil 1512.19. The book counts some in tens, hundreds or quintals; here they are in pieces or kg. Their rates are
  percentages, so the unit does not change a charge.
- **"Greater of" rates** from a chapter footnote that can only mean one thing: butter (25% or K0.85/kg, page 53),
  margarine (25% or K4/kg, page 88), chewing gum (25% or K2/kg, page 94), car tyres (25% or K3/kg, page 233), bottled water (25% or K0.65/l, page 90, plus
  excise K1/l, page 89).

## Found by search, but no estimate yet

These have no rates, so an estimate answers `unsupported`:

| Goods | Why |
| --- | --- |
| Bath soap, laundry soap, candles | "*", and chapter 34 has two different "*" footnotes (K2.50/kg and K2/kg) |
| Chitenge (5208.52) | "**" is K1.82 per kg, but the line is counted in square metres |
| Ballpoint pens | the book prints both 15 and 25% |
| Cooking oil (sunflower) | the book's VAT cell is blank |

## Not included in any import estimate

The book's Fourth Schedule (from printed page 483) adds a **surtax** of mostly 5% or 10% on many imported goods,
including toothpaste (10%). DutyCalc does not calculate it yet.
