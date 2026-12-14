"""Parse `pdftotext -table` output of the ZRA Customs Tariff Book into a CSV of HS codes.

Usage: python -I extract_hs.py <tariff_table.txt> <out.csv>
"""
import csv
import re
import sys
from collections import Counter

src, out = sys.argv[1], sys.argv[2]
text = open(src, encoding="utf-8").read()
pages = text.split("\f")

CODE = re.compile(r"^\s*(\d{4}\.\d{2}\.\d{2})\s+(.*)$")
HEADING = re.compile(r"^\s*(\d{2}\.\d{2})\s{2,}(\S.*)$")
PAGENO = re.compile(r"^\s*(\d{1,3})\s*$")
LAST_MAIN_PAGE = 586   # the First Schedule (main tariff) ends here; later pages are other schedules

# Columns are matched by what they may contain, not by spacing (the book's justified text has wide gaps).
UNIT = r"(?:kg|Kg|KG|No\.?|m2|m3|m|tonne|Tonne|litre|Litre|l|g|pairs?|[Dd]k/l(?:i?tre)?|[Qq]uintal|per\s100|u|kWh|1000\s?kWh|carats?|ct/l|-)"
RATE = r"(?:[Ff]ree%?|\d+(?:\.\d+)?%-?|\*{1,3}|-|_|K\d[\d.,]*/\S+)"
VAT = r"(?:\*?[SEZsez]\*?)"
REMARK_CONT = re.compile(r"^(\(?Act\b.*|No\.?\s*\d+.*|of\s+\d{4}.*|\d{4}\)?[;.]?.*)$")
TRAILING_HEADING = re.compile(r"\s*\b(\d{2}\.\d{2})\s*$")


def split_remarks(rem):
    """Remarks text, and a heading number that spilled onto the end of the line (or "")."""
    rem = squash(rem or "")
    m = TRAILING_HEADING.search(rem)
    return (rem[:m.start()].strip(), m.group(1)) if m else (rem, "")
RATES = re.compile(
    r"^(?P<desc>.*?)(?:(?<=\s)|^)(?P<unit>" + UNIT + r")\s+(?P<duty>" + RATE + r")\s+(?:(?P<excise>" + RATE + r")\s+)?"
    r"(?P<vat>" + VAT + r")(?=\s|$)(?P<rem>.*)$"
)


def squash(s):
    return re.sub(r"\s+", " ", s).strip()


def dash_level(s):
    m = re.match(r"^((?:-\s*)+)", s)
    return (m.group(1).count("-"), s[m.end():].strip()) if m else (0, s.strip())


rows = []
heading, heading_desc = "", ""
stack = {}          # dash level -> text of the nearest open hierarchy line
current = None      # last code row, may still need rates / continuation text

for pdf_page, page in enumerate(pages, start=1):
    if pdf_page > LAST_MAIN_PAGE:
        break
    lines = page.split("\n")
    printed = ""
    for ln in lines:
        m = PAGENO.match(ln)
        if m:
            printed = m.group(1)
    for raw in lines:
        if not raw.strip() or PAGENO.match(raw):
            continue
        m = CODE.match(raw)
        if m:
            code, rest = m.group(1), m.group(2)
            r = RATES.match(rest)
            desc = r.group("desc") if r else rest
            lvl, own = dash_level(squash(desc))
            for k in [k for k in stack if k >= lvl]:
                del stack[k]
            rem, next_heading = split_remarks(r.group("rem")) if r else ("", "")
            current = {
                "hs_code": code,
                "heading": heading,
                "heading_description": heading_desc,
                "parents": " > ".join(stack[k] for k in sorted(stack) if k < lvl),
                "description": own,
                "level": lvl,
                "unit": r.group("unit").strip() if r else "",
                "customs_duty": r.group("duty") if r else "",
                "excise_duty": (r.group("excise") or "") if r else "",
                "vat": r.group("vat").upper() if r else "",
                "remarks": rem,
                "pdf_page": pdf_page,
                "printed_page": printed,
            }
            rows.append(current)
            if next_heading:
                heading, heading_desc, stack, current = next_heading, "", {}, None
            continue
        m = HEADING.match(raw)
        if m:
            heading, heading_desc = m.group(1), squash(m.group(2))
            stack, current = {}, None
            continue
        line = squash(raw)
        r = RATES.match(raw.strip()) if current is not None and not current["vat"] else None
        if r:   # rates printed on a wrapped line under the code row
            rem, next_heading = split_remarks(r.group("rem"))
            current.update(unit=r.group("unit").strip(), customs_duty=r.group("duty"),
                           excise_duty=r.group("excise") or "", vat=r.group("vat").upper(), remarks=rem)
            extra = squash(r.group("desc"))
            if extra:
                current["description"] = squash(current["description"] + " " + extra)
            if next_heading:
                heading, heading_desc, stack, current = next_heading, "", {}, None
            continue
        if current is not None and current["remarks"] and REMARK_CONT.match(line):
            current["remarks"] = squash(current["remarks"] + " " + line)
            continue
        lvl, own = dash_level(line)
        if lvl:
            for k in [k for k in stack if k >= lvl]:
                del stack[k]
            stack[lvl] = own.rstrip(":")
            current = None
        elif current is not None and (not current["vat"] or line[:1].islower()):
            current["description"] = squash(current["description"] + " " + line)
        elif stack:
            top = max(stack)
            stack[top] = squash(stack[top] + " " + line).rstrip(":")
        elif heading and len(heading_desc) < 400:
            heading_desc = squash(heading_desc + " " + line)

for r in rows:
    # The heading is the code's first four digits; keep the parsed heading text only when it belongs to it.
    derived = r["hs_code"][:2] + "." + r["hs_code"][2:4]
    if r["heading"] != derived:
        r["heading"], r["heading_description"] = derived, ""
    r["description"] = r["description"].rstrip(":")
    r["needs_check"] = "yes" if not (r["vat"] and r["customs_duty"]) else ""

fields = ["hs_code", "heading", "heading_description", "parents", "description", "unit", "customs_duty",
          "excise_duty", "vat", "remarks", "pdf_page", "printed_page", "needs_check"]
with open(out, "w", newline="", encoding="utf-8-sig") as f:
    w = csv.DictWriter(f, fieldnames=fields, extrasaction="ignore")
    w.writeheader()
    w.writerows(rows)

codes = Counter(r["hs_code"] for r in rows)
print("rows", len(rows), "distinct codes", len(codes), "needs_check", sum(1 for r in rows if r["needs_check"]))
print("duplicates", sum(1 for c in codes.values() if c > 1))
print("vat", Counter(r["vat"] for r in rows).most_common())
print("units", Counter(r["unit"] for r in rows).most_common(25))
print("pdf pages", min(r["pdf_page"] for r in rows), max(r["pdf_page"] for r in rows))
