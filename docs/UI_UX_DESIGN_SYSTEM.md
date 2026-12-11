# RafGo — UI/UX Design System

Version 0.1 · Phase 0 · Based on Brand Identity v1.0 (p.3–5) and MDP §2, §35. Tokens: `packages/design-tokens/tokens.json` → generated `build/tokens.css` (Vue) and `build/rafgo_tokens.dart` (Flutter) by `node packages/design-tokens/build.mjs`, which also **fails if any required text/background pair is below WCAG AA**. Current report: 22/22 pairs pass (`packages/design-tokens/build/contrast-report.txt`).

## 1. Principles

1. **Money, place, time first.** Every task card leads with pay (IQD), location/distance, shift time and payment due date (Brand PDF p.4).
2. **Simple by default, powerful when enabled.** A small market sees a simple UI; enterprise modules appear when turned on (MDP §34).
3. **Truthful UI.** No fake data, no dead buttons; disabled actions explain why (permission, verification, credit limit, offline).
4. **Arabic first, bilingual always.** Design in RTL first, verify LTR.
5. **Field-ready.** One-hand use, sunlight-readable contrast, large targets, offline clarity.
6. **Flat and calm.** Flat surfaces, subtle borders, restrained shadows; no decorative 3D (Brand PDF p.4).

## 2. Foundations

### Colour roles
| Role | Light | Dark |
|---|---|---|
| Page background | `#F8FAFC` (proposed slate-50) | `#0B1726` navy |
| Card/surface | `#FFFFFF` | `#13243A` (proposed lighter navy) |
| Alt surface / border | `#E2E8F0` | `#1C3350` / `#2A4567` |
| Text | navy `#0B1726` | white |
| Muted text | `#64748B` | `#94A3B8` |
| Primary action bg / label | turquoise `#00D9CC` / **navy** label | turquoise / navy label |
| Accent text & links | teal-700 `#00796B` | turquoise |
| Navigation (sidebar/top bar) | navy + white | navy-800 + white |
| Focus ring | teal-700, 2 px + 2 px offset | turquoise |
| Status success/warning/danger/info | `#15803D` / `#B45309` / `#B91C1C` / `#1D4ED8` | `#4ADE80` / `#FBBF24` / `#F87171` / `#60A5FA` |

Rules: never white text on turquoise; never turquoise text on white; never colour alone for status (always label + icon).

### Typography scale
| Token | Size/line | Weight | Use |
|---|---|---|---|
| display | 32/40 | 700 | Page titles (web) |
| h1 | 28/36 | 700 | Screen titles |
| h2 | 24/32 | 600 | Section headings |
| h3 | 20/28 | 600 | Card titles |
| body | 16/24 (Arabic 16/26) | 400 | Body |
| small | 14/20 | 400–500 | Secondary text, table cells |
| caption | 12/16 | 500 | Meta, chips |
Money and KPIs use `tabular-nums`. Almarai for every language (ADR-046); web layout and components follow ADR-046, mobile ADR-047. Respect system text scaling up to 200% without clipping (wrap, don't truncate money).

### Spacing, radius, elevation
8-pt grid with 4-pt half-steps (`space.1`=4 … `space.16`=64). Card radius 12 (mobile) / 16 (web hero cards); inputs/buttons 12; chips pill. Shadows `sm`/`md` only.

### Iconography
Consistent outline icon set (proposal: **Lucide** for web and `lucide_icons` for Flutter, MIT) at 20/24 px. Directional icons (arrows, chevrons, back) mirror in RTL; non-directional (clock, check, camera) never mirror.

### Breakpoints (web)
`sm 640 · md 768 · lg 1024 · xl 1280 · 2xl 1536`. Sidebar collapses to icon rail < lg, to drawer < md.

## 3. Localization and direction

- Locales: `ar` (default, RTL), `en` (LTR), `ku` (Sorani, RTL — architecture ready, translations Phase 7+).
- Use logical properties only (`margin-inline-start`, `padding-inline-end`, `inset-inline-start`); Flutter `EdgeInsetsDirectional`, `AlignmentDirectional`.
- Numbers: user preference for Arabic-Indic (٠١٢) or Western (012) digits (OD-17); phone numbers and IDs always LTR-isolated (`<bdi>` / `Directionality(ltr)`).
- Dates: Gregorian, `Asia/Baghdad`; relative times ("خلال ٣ ساعات").
- Currency: `12,500 IQD` / `١٢٬٥٠٠ د.ع`. No decimals for IQD.
- Brand artwork never mirrors (Brand PDF p.4).

## 4. Components (shared spec for Vue `packages/ui-web` and Flutter `lib/core/ui`)

| Component | Variants / states | Notes |
|---|---|---|
| Button | primary (turquoise/navy label), secondary (outline navy/teal-700), tertiary (text), danger, icon; sizes md (44) / lg (52); loading, disabled-with-reason tooltip | Min 44×44 target |
| Input | text, number, money (IQD formatter), phone (+964 prefix, LTR), OTP (6 boxes), date/time, searchable select, multi-select, textarea, file/photo | Label always visible; inline error with icon |
| Card | task card, KPI card, list card | Task card anatomy below |
| Task status chip | one per state dimension; colour + icon + label | See §6 |
| Table (web) | sortable, filterable, column chooser, bulk select + bulk actions, sticky header, pagination, responsive → card list on < md, export | Server-side pagination |
| Filters bar | date range, governorate/area, org/branch, brand, campaign, service type, status | Saved views |
| Dialog | confirm (neutral), confirm-financial (shows amount, party, due date, irreversible note, requires explicit tap), destructive (type-to-confirm for bulk) | MDP §35 clear confirmations |
| Toast/snackbar | success, error, info, offline | Never the only error channel for forms |
| Empty state | illustration-free icon + text + primary action | |
| Skeleton | list, card, detail | Shown > 300 ms |
| Error state | retry, contact support, error code | User-friendly copy, no stack traces |
| Offline banner | offline, syncing n items, sync failed (tap to view) | Persistent while offline |
| Pending-sync badge | on records created offline (provisional) | Distinguish from server-confirmed |
| Permission-denied state | explains missing permission / verification / credit limit | |
| Photo evidence | capture tile (category, required count), thumbnail grid, upload progress, retry, before/after compare slider | Original never edited |
| Map | task pins, clusters, geofence circle, distance band (never exact worker home) | |
| Navigation | mobile bottom bar (5) + "More"; web sidebar (grouped) + top bar with account switcher, notifications, language, theme | |
| Account switcher | avatar + context name + role; lists worker profile and orgs | Switch without logout |
| KPI tile | value (tabular), delta, sparkline optional | Data from real queries only |
| Stepper / form renderer | dynamic form fields per SOP schema, conditional logic, progress | Same JSON schema on all clients |
| Rating input | 5 criteria × 1–5 stars + comment | |
| Timeline | task state history with actor, time, reason | |

### Task card anatomy (worker)
```
[Service icon] Title                                  [Urgent chip]
💰 25,000 IQD  ·  ⏱ 4h  ·  📍 2.3 km — Zayouna, Baghdad
🗓 Thu 14 Jan, 10:00–14:00
💳 Due: End of day after approval   ⭐ min 4.0 (new workers welcome)
[Brand logo]  Company name (verified ✓)          [View] [Accept]
```

## 5. Navigation

### Mobile — Worker shell
Bottom bar: **Home · Explore (list/map toggle) · My Tasks · Earnings · More**. "More": Calendar, Messages (also badge on Home header), Academy, Passport, Profile, Settings. *(MDP lists 10 destinations; 5-slot bar + More is proposed for usability — OD-22.)*

### Mobile — Business shell
Bottom bar: **Dashboard · Tasks · Create (+) · Approvals · More**. "More": Applications, Workers, Campaigns, Payments, Messages, Reports, Profile.

### Web — Business sidebar groups
Overview · Operations (Tasks, Campaigns, Applications, Approvals, Field Reports) · People (Merchandisers, Favorites, Employees, Roles, Training) · Network (Retail Locations, Brands, Products) · Builders (SOP, Forms) · Finance (Budgets, Payments Tracking, Platform Invoices) · Messages · Notifications · Settings.

### Web — Admin sidebar groups
Overview · Accounts (Companies, Retailers, Merchandisers, Verification Center) · Network · Operations (Tasks, Campaigns, Live Ops, Quality) · Finance (Finance, Invoices, Collections, Credit Limits) · Trust (Disputes, Risk Center) · Content (Academy, SOP Templates, Notifications, Marketing, Referrals, CRM) · Reports · System (Settings, Roles & Permissions, Audit Log, System Health, Backups).

## 6. Status presentation

| Dimension | State | Colour | Icon |
|---|---|---|---|
| Execution | assigned | info | calendar-check |
| | check-in pending | warning | map-pin |
| | in progress | accent (turquoise) | play |
| | submitted | info | upload |
| | no show / interrupted | danger / warning | user-x / pause |
| Review | under review | warning | hourglass |
| | correction requested | warning | pencil |
| | approved | success | check-circle |
| | rejected | danger | x-circle |
| Finance | payment pending | warning | clock |
| | payment recorded / confirmation pending | info | receipt |
| | partially paid | warning | split |
| | paid | success | badge-check |
| | overdue (flag) | danger | alert-triangle |
| Dispute | open | danger | scale |

## 7. Interaction states checklist (every screen)
Loading · Empty · Error · Offline · Pending sync · Disabled (with reason) · Success · Permission denied (Brand PDF p.4).

## 8. Accessibility
WCAG 2.2 AA; contrast enforced by token build; visible focus; keyboard operable web; screen reader labels (Arabic & English); 44 pt targets; no colour-only meaning; reduced-motion respect; captions for Academy videos (S).

## 9. Key screens to design first (Phase 1–2 Figma/prototype backlog)
1. Splash, onboarding, phone/OTP, choose role.
2. Worker profile wizard + verification status.
3. Account switcher.
4. Worker Home & Explore (list/map), task detail with full terms, accept confirmation.
5. Business Create Task (stepper) + publish blockers (verification/credit/budget).
6. Applicants list & selection; direct offer.
7. Day-of: check-in (GPS/QR/OTP), SOP runner, photo capture, submit.
8. Review screen with before/after compare.
9. Earnings (receivables) + confirm receipt; Business payments tracking + record payment.
10. Admin Verification Center; Admin settings (policy values with approved/proposed tags).

## 10. Design deliverables status
| Item | Status |
|---|---|
| Token spec + generated CSS/Dart + contrast check | ✅ Done (Phase 0) |
| Component spec (this doc) | ✅ Draft |
| Figma library / high-fidelity mockups | ⏳ Not started — needs decision on design tool (OD-23) |
| Vector logo, light-background logo, app icons | ⛔ Blocked on brand production (OD-01) |
