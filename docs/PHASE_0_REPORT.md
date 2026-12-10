# RafGo — Phase 0 Report / تقرير المرحلة صفر

**Date:** 2026-12-10 · **Phase:** 0 — Planning & Documentation · **Status:** Complete, awaiting owner approval

## الملخص بالعربية

أُنجزت المرحلة صفر بالكامل وفق القسم 46 من وثيقة التطوير: تم تحليل الوثيقة وهوية العلامة، وإنشاء جميع الوثائق المطلوبة في القسم 43، ومصفوفة تتبع المتطلبات، ونظام التصميم مع ملفات الألوان والخطوط الجاهزة للويب وFlutter، وهيكل المستودع. لم يُنشأ مستودع GitHub ولم يُرفع أي شيء، لأن الوثيقة تشترط موافقتك أولاً. لا يوجد كود تطبيق بعد؛ يبدأ في المرحلة الأولى بعد اعتمادك.

**المطلوب منك:** مراجعة هذا التقرير، والرد على القرارات المفتوحة ذات الأولوية P1 (القسم 6)، والموافقة على إنشاء المستودع وبدء المرحلة الأولى.

## 1. What was delivered (MDP §46 steps)

| # | Step | Result | File(s) |
|---|---|---|---|
| 1–3 | Inspect environment, check for an existing project, touch no other project | No prior RafGo project or repository existed; created a fresh `RafGo/` folder only | — |
| 4 | Analyse all requirements | MDP (46 sections) + Brand PDF (5 pages) analysed; 185 atomic requirements | `docs/SRS.md` |
| 5 | Requirements Traceability Matrix | Generated (requirement → MDP section → phase → module → acceptance tests → test levels); CSV + Markdown | `docs/REQUIREMENTS_TRACEABILITY_MATRIX.md`, `docs/traceability/rtm.csv`, `scripts/build_rtm.py` |
| 6 | Master PRD + SRS | Done | `docs/MASTER_PRD.md`, `docs/SRS.md` |
| 7 | Technical architecture | Modular monolith, 34 modules, concurrency/idempotency/tenancy designs | `docs/ARCHITECTURE.md` |
| 8 | Detailed ERD | ~110 tables, keys, unique constraints, indexes, delete & retention policies | `docs/DATABASE_ERD.md` |
| 9 | Roles & permissions matrix | 10 org roles, 11 platform roles, 🔴 sensitive permissions flagged for mandatory tests, privacy visibility table | `docs/PERMISSIONS_MATRIX.md` |
| 10 | Workflow diagrams | 5 state machines + 14 workflows (Mermaid, all render) | `docs/TASK_LIFECYCLE.md`, `docs/WORKFLOWS.md` |
| 11 | Design system from brand | Token JSON → generated CSS & Flutter ThemeData, contrast gate, component spec, navigation, status system | `docs/UI_UX_DESIGN_SYSTEM.md`, `docs/BRAND_GUIDELINES.md`, `packages/design-tokens/` |
| 12 | Development & test plans | 7-phase roadmap with estimates + pilot cut; test plan with 62 acceptance scenarios (52 MDP + 10 added) | `docs/DEVELOPMENT_ROADMAP.md`, `docs/TEST_PLAN.md` |
| 13 | Open decisions | 24 decisions with recommendations, prioritized | `docs/OPEN_DECISIONS.md` |
| 14 | Repository skeleton | Monorepo layout, README, AGENTS.md, CHANGELOG, PR template, CI workflow, .gitignore | repo root |
| 15 | Phase 0 report | This document | `docs/PHASE_0_REPORT.md` |

Also delivered (MDP §43): BUSINESS_MODEL, BUSINESS_RULES, FINANCIAL_RULES, SECURITY_POLICY, API_SPECIFICATION + OpenAPI 3.1, DEPLOYMENT_GUIDE, RISK_REGISTER, DECISION_LOG, PROJECT_STATUS.

## 2. Evidence (checks actually run)

| Check | Command | Result |
|---|---|---|
| Design tokens + WCAG AA contrast | `node packages/design-tokens/build.mjs` | 22/22 pairs pass |
| Traceability consistency | `python3 scripts/build_rtm.py` | 185 REQ, 62 AT, 0 dangling references |
| API contract | `npx @redocly/cli lint packages/api-contract/openapi.yaml` | valid, 0 errors / 0 warnings |
| Diagrams | mermaid-cli 11 render of 20 diagrams | 20/20 |

Not done (by design): no application code, no GitHub repo, no push, no CI run on GitHub, no deployment.

## 3. Key design choices to review

1. **Five linked state machines** instead of one long task status (MDP §13 asks to separate execution, approval, finance and dispute). Payment states live on each worker's receivable, because one task can have several workers paid separately.
2. **Booking correctness** via MySQL row locks + unique constraints on generated columns, tested with real MySQL under hundreds of concurrent requests.
3. **Money** as whole IQD in `BIGINT`, no floats anywhere; commission rule snapshotted at booking; every financial record created exactly once and never edited.
4. **Settings engine**: every business value (15%, 20 m, 24 h, …) is a setting tagged *approved* or *proposed*.
5. **Privacy**: ID documents and home location never leave verification; phone hidden until booking.
6. **Colour accessibility**: turquoise buttons always use navy labels; a derived teal `#00796B` is proposed for accent text on white because turquoise on white is only 1.78:1.

## 4. Findings and gaps in the source documents

| # | Finding | Handling |
|---|---|---|
| F1 | MDP §13 state list mixes task, slot, payment and dispute states | Split into machines (I-001, I-002) |
| F2 | Correction requests could stall pay; MDP says bound them but gives no limits | Proposed max 2 rounds + windows (BR-REV-03/04) |
| F3 | Due date anchor unspecified; slow approval would delay pay | OD-18 |
| F4 | Brand board calls turquoise "secondary", MDP calls it "primary" | Tokens use roles (navy primary, turquoise accent); no visual change |
| F5 | Brand assets are raster only; logo's white emblem cannot sit on white | Use on navy surfaces only until OD-01 |
| F6 | MDP lists 10–11 mobile destinations | 5 tabs + More proposed (OD-22) |
| F7 | Cancellation compensation values not given | Proposed table (OD-16) |
| F8 | Legal review required before commercial launch | RISK-01, launch gate |

## 5. Estimates

Full release 1 (Phases 1–7): roughly 42–55 weeks. Pilot (Phases 1–4 + minimal messaging/disputes/ratings/orientation): roughly 28–34 weeks from Phase 1 start. These are planning estimates, not commitments.

## 6. Decisions needed now (P1)

| ID | Question | Recommendation |
|---|---|---|
| OD-03 | May I create the private GitHub repo `RafGo`? Under your personal account or a new organization? | New org, private repo; Phase 0 pushed as first PR |
| OD-25 | Accept proposed default values in BUSINESS_RULES as initial (editable) settings? | Yes |
| OD-24 | Keep 15% commission as staging default? | Yes, final rate before pilot |
| OD-02 | Run a limited Baghdad pilot after Phases 1–4? | Yes |
| OD-06 | Hosting / data residency | AWS Middle East, pending counsel |
| OD-05 | SMS OTP provider for Iraqi numbers | Infobip or local aggregator + WhatsApp fallback |
| OD-14 | Domain | `.iq` + `.app`/`.com` |

The full list of 24 is in `docs/OPEN_DECISIONS.md`.

## 7. Next step after approval

Phase 1 — Core Foundation (`docs/DEVELOPMENT_ROADMAP.md` §3): repo + CI, Laravel/Vue/Flutter scaffolds, OTP auth, tenancy, RBAC, verification center, settings, audit, localization, retail directory, admin/business/mobile foundations. Exit = AT-01…05, 46–48, 52–55, 60–62 green on CI with real MySQL.
