"""Turn the machine extract of the tariff book (hs_codes_2026-01.csv) into DutyCalc import CSVs.

Usage: python -I build_full_tariff.py <project root>
Writes database/data/extracted/full-tariff-2026-01/{tariff_sources,tariff_lines,catalogue_items,tariff_rules}.csv
and skipped.csv (every line left out, with the reason).

Rules (never guess a rate, CLAUDE.md rule 2):
- Lines already in DutyCalc (sample or verified folders) are left alone.
- Customs duty: "n%" -> ad valorem, "free"/"0%" -> 0. Starred rates (*, **, ***) depend on footnotes:
  the line is added with no rules at all (VAT and excise are charged on top of the duty), so the app
  answers `unsupported` instead of a lower estimate.
- Excise: "-" none; "n%" ad valorem on CIF + duty; "Kn/l" on a litre line or "Kn/ton" on a tonne line ->
  specific ZMW per unit. Anything else -> the whole line is skipped (an estimate without it would be too low).
- VAT: S, S*, *S -> 16% (ZRA VAT page); E or Z -> 0% (the book's page).
- Units the app has no unit for (dk/litre, quintal, per 100) -> skipped. "-" (no unit in the book) -> pieces.
"""
import csv
import re
import sys
from pathlib import Path

root = Path(sys.argv[1])
extract = root / "docs/tariff-extract/hs_codes_2026-01.csv"
out = root / "database/data/extracted/full-tariff-2026-01"
out.mkdir(parents=True, exist_ok=True)

BOOK = "ZRA Customs and Excise Tariff, January 2026 (machine extract, not checked)"
VAT_PAGE = "ZRA website: Tax Information, Value Added Tax"
FROM = "2026-01-01"

UNITS = {"kg": "kg", "no.": "u", "no": "u", "-": "u", "litre": "l", "tonne": "t", "m3": "m3", "g": "g",
         "m2": "m2", "pair": "pair"}

existing = set()
for folder in ["sample", "verified/export-tariff-2026-01", "verified/import-goods-2026-01"]:
    path = root / "database/data" / folder / "tariff_lines.csv"
    if path.exists():
        for r in csv.DictReader(open(path, encoding="utf-8-sig")):
            existing.add(r["hs_code"])


LAW = re.compile(r"\(?\b(?:Act|S\.?I\.?)\s*(?:No\.?\s*)?\d+\s*of\s*\d{4}\)?;?", re.I)

# Out of scope (CLAUDE.md): vehicle imports. Tractors, buses, cars, lorries, special vehicles, motorcycles.
VEHICLES = ("8701", "8702", "8703", "8704", "8705", "8711")


def tidy(text):
    text = LAW.sub(" ", text or "")
    text = re.sub(r"\s+", " ", text).strip(" :;,.-–")
    text = re.sub(r"^(?:-\s*)+", "", text).strip()
    return text[:1].upper() + text[1:] if text else text


def short(text, limit=70):
    text = tidy(text)
    if len(text) <= limit:
        return text
    cut = re.split(r"[;(]| including | whether | other than ", text)[0].strip(" ,")
    if 8 <= len(cut) <= limit:
        return cut
    return text[:limit].rsplit(" ", 1)[0] + "…"


GENERIC = re.compile(r"^(other|others|parts|in bulk|of [a-z ]{2,30}|not [a-z ]+|for [a-z ]{2,30}|"
                     r"weighing .*|containing .*|with .*|exceeding .*|unworked|new|used)$", re.I)


def names(r):
    heading = short(r["heading_description"], 60)
    parents = [tidy(p) for p in r["parents"].split(" > ") if tidy(p)]
    own = tidy(r["description"]) or (parents[-1] if parents else heading) or f"HS {r['hs_code']}"
    context = parents[-1] if parents and tidy(parents[-1]).lower() != own.lower() else ""
    if GENERIC.match(own) or len(own) < 30:
        lead = context or heading
        if context and heading and len(context) < 25:
            lead = f"{heading}: {context}"
        display = f"{lead} – {own}" if lead else own
    else:
        display = own
    official = ": ".join(x for x in [tidy(r["heading_description"]), *parents, own] if x)
    return display[:250], (official or display)[:2000]


def rule(code, tax, seq, method, rate="", amount="", currency="", combine="", base="customs_value", source=BOOK, page=""):
    return {"hs_code": code, "tax_type": tax, "sequence": seq, "method": method, "rate": rate,
            "specific_amount": amount, "specific_currency": currency, "combine": combine,
            "base_components": base, "origin_country": "", "effective_from": FROM, "effective_to": "",
            "source_name": source, "source_page": page}


def pct(text):
    t = text.strip().lower()
    if t in ("free", "0%"):
        return "0"
    m = re.fullmatch(r"(\d+(?:\.\d+)?)%", t)
    if not m:
        return None
    value = m.group(1)
    return format(float(value) / 100, ".4f").rstrip("0").rstrip(".") if "." in value or value else None


lines, items, rules, skipped = [], [], [], []
seen = set()
rows = list(csv.DictReader(open(extract, encoding="utf-8-sig")))
dupes = {c for c in (r["hs_code"] for r in rows) if sum(1 for x in rows if x["hs_code"] == c) > 1}

for r in rows:
    code = r["hs_code"].replace(".", "")
    why = None
    unit = UNITS.get(r["unit"].strip().lower())
    excise_text = r["excise_duty"].strip()
    if code in existing:
        why = "already in DutyCalc"
    elif code.startswith(VEHICLES):
        why = "vehicle imports are out of scope"
    elif r["hs_code"] in dupes:
        why = "code printed twice in the book; check which row is right"
    elif r["needs_check"]:
        why = "no rate could be read from the page"
    elif unit is None:
        why = f"unit '{r['unit']}' has no DutyCalc unit"
    elif not r["printed_page"]:
        why = "no printed page number"
    if why is None and excise_text not in ("-", "_", "", "free", "Free"):
        if pct(excise_text) is None and not (
                (unit == "l" and re.fullmatch(r"K\d+(?:\.\d+)?/l(?:tr|itre)?", excise_text))
                or (unit == "t" and re.fullmatch(r"K\d+(?:\.\d+)?/ton(?:ne)?", excise_text))):
            why = f"excise '{excise_text}' cannot be read as a rate for this unit"
    if why is None and code in seen:
        why = "repeated"
    if why:
        skipped.append({"hs_code": code, "description": tidy(r["description"])[:120], "reason": why,
                        "printed_page": r["printed_page"], "pdf_page": r["pdf_page"]})
        continue
    seen.add(code)

    display, official = names(r)
    page = r["printed_page"]
    lines.append({"hs_code": code, "official_description": official, "stat_unit": unit, "valid_from": FROM,
                  "valid_to": "", "source_name": BOOK, "source_page": page})
    items.append({"id": f"CAT-{code}", "hs_code": code, "display_name": display, "active": "1"})

    duty = pct(r["customs_duty"])
    if duty is None:
        continue   # starred (footnote) duty: VAT and excise are charged on top of it, so the line gets no rules
    rules.append(rule(code, "customs_duty", 1, "ad_valorem", rate=duty, page=page))

    has_excise = False
    if excise_text not in ("-", "_", "", "free", "Free"):
        has_excise = True
        if pct(excise_text) is not None:
            rules.append(rule(code, "excise", 2, "ad_valorem", rate=pct(excise_text), base="customs_value|customs_duty", page=page))
        else:
            amount = re.search(r"\d+(?:\.\d+)?", excise_text).group(0)
            rules.append(rule(code, "excise", 2, "specific", amount=format(float(amount), ".2f"), currency="ZMW", page=page))

    vat_base = "customs_value|customs_duty" + ("|excise" if has_excise else "")
    vat = r["vat"].replace("*", "").strip().upper()
    if vat == "S":
        rules.append(rule(code, "vat", 3, "ad_valorem", rate="0.16", base=vat_base, source=VAT_PAGE, page="1"))
    elif vat in ("E", "Z"):
        rules.append(rule(code, "vat", 3, "ad_valorem", rate="0", base=vat_base, page=page))


def write(name, fields, data):
    with open(out / name, "w", newline="", encoding="utf-8") as f:
        w = csv.DictWriter(f, fieldnames=fields)
        w.writeheader()
        w.writerows(data)


write("tariff_sources.csv", ["name", "document_url", "edition", "published_on", "retrieved_on", "verified_by"],
      [{"name": BOOK, "document_url": "https://www.zra.org.zm/", "edition": "January 2026", "published_on": "",
        "retrieved_on": "", "verified_by": ""}])
write("tariff_lines.csv", list(lines[0]), lines)
write("catalogue_items.csv", list(items[0]), items)
write("tariff_rules.csv", list(rules[0]), rules)
write("skipped.csv", list(skipped[0]), skipped)

no_duty = sum(1 for l in lines if not any(x["hs_code"] == l["hs_code"] and x["tax_type"] == "customs_duty" for x in rules))
print(f"lines {len(lines)}  items {len(items)}  rules {len(rules)}  skipped {len(skipped)}  without customs duty {no_duty}")
from collections import Counter
print("skipped:", Counter(s["reason"].split(" '")[0] for s in skipped).most_common())
print("units:", Counter(l["stat_unit"] for l in lines).most_common())
