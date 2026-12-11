#!/usr/bin/env python3
"""Build the Requirements Traceability Matrix.

Sources:
  docs/SRS.md        - requirement tables: | REQ-XXX-NNN | text | priority |
  docs/TEST_PLAN.md  - acceptance tables:  | AT-NN | scenario | REQ list | levels | phase |
Outputs:
  docs/REQUIREMENTS_TRACEABILITY_MATRIX.md
  docs/traceability/rtm.csv
Run: python3 scripts/build_rtm.py   (exits 1 if a test references an unknown REQ)
"""
import csv
import re
import sys
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
SRS = ROOT / "docs" / "SRS.md"
TP = ROOT / "docs" / "TEST_PLAN.md"
OUT_MD = ROOT / "docs" / "REQUIREMENTS_TRACEABILITY_MATRIX.md"
OUT_CSV = ROOT / "docs" / "traceability" / "rtm.csv"

# area -> (phase, backend module(s), MDP section)
AREAS = {
    "ACC": ("1", "Identity", "§7, §8, §31"),
    "TEN": ("1", "Tenancy", "§7"),
    "RBAC": ("1", "Access", "§9"),
    "VER": ("1", "Verification, Workers", "§8"),
    "RTL": ("1", "RetailNetwork", "§23"),
    "TSK": ("2", "Tasks", "§10"),
    "ASG": ("2", "Booking", "§11"),
    "MAT": ("2", "Matching", "§12"),
    "ATT": ("3", "FieldOps", "§14"),
    "EVD": ("3", "Evidence", "§15"),
    "SOP": ("3", "Forms", "§25"),
    "OFF": ("3", "Sync + mobile offline", "§32"),
    "REV": ("3", "Review", "§16"),
    "OVT": ("3", "Cancellation (extensions)", "§17"),
    "CAN": ("3", "Cancellation", "§17"),
    "FIN": ("4", "Receivables", "§18"),
    "COM": ("4", "Commission", "§19"),
    "BIL": ("4", "Billing", "§20"),
    "CMP": ("5", "Campaigns, Budgets", "§21"),
    "APR": ("5", "Approvals", "§22"),
    "PRD": ("5", "Catalog", "§24"),
    "RPT": ("5", "Reports", "§37"),
    "NTF": ("2", "Notifications", "§26"),
    "MSG": ("6", "Messaging", "§26"),
    "RAT": ("6", "Ratings", "§27"),
    "ACD": ("6", "Academy", "§28"),
    "PSP": ("6", "Passport", "§29"),
    "DSP": ("6", "Disputes", "§30"),
    "RSK": ("6", "Risk", "§31"),
    "REF": ("6", "Growth (referrals)", "§36"),
    "CRM": ("6", "Growth (CRM)", "§36"),
    "ADM": ("1-6", "Admin web, Business web", "§33, §34"),
    "SET": ("1", "Settings", "§44"),
    "AUD": ("1", "Audit", "§31, §39"),
    "NFR": ("1-7", "Cross-cutting", "§5, §31, §40"),
}
# Some requirements are delivered earlier than their area default (pilot needs).
PHASE_OVERRIDES = {"REQ-ACD-003": "6 (pilot: pulled into 3)", "REQ-DSP-003": "3-6", "REQ-DSP-004": "3",
                   "REQ-MSG-002": "2", "REQ-CAN-004": "3", "REQ-OVT-002": "2"}

req_re = re.compile(r"^\|\s*(REQ-([A-Z]+)-\d{3})\s*\|\s*(.+?)\s*\|\s*([MPSF])\s*\|\s*$")
at_re = re.compile(r"^\|\s*(AT-\d{2})\s*\|\s*(.+?)\s*\|\s*(.+?)\s*\|\s*(.+?)\s*\|\s*(.+?)\s*\|\s*$")

reqs = {}
for line in SRS.read_text(encoding="utf-8").splitlines():
    m = req_re.match(line)
    if m:
        rid, area, text, pri = m.groups()
        if rid in reqs:
            sys.exit(f"Duplicate requirement id {rid}")
        reqs[rid] = {"area": area, "text": text, "pri": pri, "ats": [], "levels": set()}

ats = {}
errors = []
for line in TP.read_text(encoding="utf-8").splitlines():
    m = at_re.match(line)
    if not m:
        continue
    at, scen, covers, levels, phase = m.groups()
    ids = re.findall(r"REQ-[A-Z]+-\d{3}", covers)
    ats[at] = {"scenario": scen, "reqs": ids, "levels": levels, "phase": phase}
    for rid in ids:
        if rid not in reqs:
            errors.append(f"{at} references unknown {rid}")
            continue
        reqs[rid]["ats"].append(at)
        for lv in re.split(r",\s*", levels):
            reqs[rid]["levels"].add(lv.strip())

if errors:
    print("\n".join(errors))
    sys.exit(1)

unknown_areas = sorted({r["area"] for r in reqs.values()} - AREAS.keys())
if unknown_areas:
    sys.exit(f"Unmapped areas: {unknown_areas}")

def default_levels(r):
    # Every requirement gets at least feature-level tests even without a named AT scenario.
    return "Unit/Feature (to be written in phase)"

# Status from code and test references (Phase 1+): a REQ id in a code comment marks it Implemented,
# a REQ id in an automated test marks it Tested. Ids are matched literally, so tag code and tests with them.
import re as _re
def _scan(dirs, exts):
    found = set()
    for d in dirs:
        base = ROOT / d
        if not base.exists():
            continue
        for f in base.rglob("*"):
            if f.is_file() and f.suffix in exts and "node_modules" not in f.parts and "vendor" not in f.parts:
                found |= set(_re.findall(r"REQ-[A-Z]+-\d{3}", f.read_text(encoding="utf-8", errors="ignore")))
    return found
CODE_REFS = _scan(["backend/app", "backend/routes", "backend/database", "apps", "packages/web-core/src", "mobile/lib"], {".php", ".ts", ".vue", ".dart"})
TEST_REFS = _scan(["backend/tests", "mobile/test", "scripts/security", "scripts/perf", "scripts/ops", "scripts/smoke"], {".php", ".dart", ".sh", ".js", ".mjs"})

def status_of(rid):
    if rid in TEST_REFS and rid in CODE_REFS:
        return "Implemented + tested"
    if rid in TEST_REFS:
        return "Tested"
    if rid in CODE_REFS:
        return "Implemented"
    return "Specified"

rows = []
for rid, r in reqs.items():
    phase, module, mdp = AREAS[r["area"]]
    phase = PHASE_OVERRIDES.get(rid, phase)
    rows.append({
        "req_id": rid, "requirement": r["text"], "priority": r["pri"], "mdp_section": mdp,
        "phase": phase, "module": module,
        "acceptance_tests": " ".join(r["ats"]) or "—",
        "test_levels": ", ".join(sorted(r["levels"])) if r["levels"] else default_levels(r),
        "status": status_of(rid),
    })

OUT_CSV.parent.mkdir(parents=True, exist_ok=True)
with OUT_CSV.open("w", newline="", encoding="utf-8") as f:
    w = csv.DictWriter(f, fieldnames=list(rows[0].keys()))
    w.writeheader()
    w.writerows(rows)

total = len(rows)
with_at = sum(1 for r in rows if r["acceptance_tests"] != "—")
by_pri = {p: sum(1 for r in rows if r["priority"] == p) for p in "PMSF"}
pilot_no_at = [r["req_id"] for r in rows if r["priority"] == "P" and r["acceptance_tests"] == "—"]

def esc(s):
    return s.replace("|", "\\|")

md = [
    "# RafGo — Requirements Traceability Matrix (RTM)",
    "",
    "Generated by `python3 scripts/build_rtm.py` from `docs/SRS.md` and `docs/TEST_PLAN.md`. Do not edit by hand. CSV: `docs/traceability/rtm.csv`.",
    "",
    "Each requirement maps to: MDP section → delivery phase → backend module → acceptance scenarios (AT) → test levels. "
    "Status: Specified → Implemented (REQ id referenced in application code) → Implemented + tested (also referenced by an automated test). "
    "Owner acceptance (Verified) is recorded per phase in the phase report, not here.",
    "",
    "## Summary",
    "",
    f"- Requirements: **{total}** (P pilot-critical {by_pri['P']}, M must {by_pri['M']}, S should {by_pri['S']}, F future {by_pri['F']})",
    f"- Acceptance scenarios: **{len(ats)}** (AT-01…AT-52 from MDP §40 + RafGo additions)",
    f"- Requirements linked to ≥1 acceptance scenario: **{with_at}/{total}**; the rest are verified by unit/feature tests written in their phase.",
    f"- Pilot-critical requirements without a named AT (covered by feature tests): {len(pilot_no_at)}",
    "",
    "## Matrix",
    "",
    "| REQ | Requirement | Pri | MDP | Phase | Module | Acceptance tests | Test levels | Status |",
    "|---|---|---|---|---|---|---|---|---|",
]
for r in rows:
    text = r["requirement"]
    if len(text) > 140:
        text = text[:137].rstrip() + "…"
    md.append(f"| {r['req_id']} | {esc(text)} | {r['priority']} | {r['mdp_section']} | {r['phase']} | {r['module']} | {r['acceptance_tests']} | {r['test_levels']} | {r['status']} |")

md += ["", "## Acceptance scenarios → requirements", "", "| AT | Scenario | Requirements | Phase |", "|---|---|---|---|"]
for at, a in ats.items():
    md.append(f"| {at} | {esc(a['scenario'])} | {', '.join(a['reqs'])} | {a['phase']} |")

OUT_MD.write_text("\n".join(md) + "\n", encoding="utf-8")
print(f"RTM: {total} requirements, {len(ats)} acceptance scenarios, {with_at} linked. Wrote {OUT_MD.relative_to(ROOT)} and {OUT_CSV.relative_to(ROOT)}")
