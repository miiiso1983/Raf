# RafGo — Open Decisions Requiring Owner Approval

Version 0.1 · Phase 0 · MDP §44, §45.20, §46.13. Each item has a recommendation. Once decided, move it to `DECISION_LOG.md` with date and decider.

Priority: **P1** = needed before/at Phase 1 start · **P2** = needed during Phases 1–3 · **P3** = needed by Phase 4+.

| ID | Pri | Decision needed | Options | Recommendation |
|---|---|---|---|---|
| OD-03 | P1 | Create private GitHub repo `RafGo` — under which account/org? | Personal account / new GitHub org | New GitHub organization (e.g. `rafgo-iq`) owned by you, private repo `RafGo`; Claude pushes Phase 0 as the first PR |
| OD-25 | P1 | Accept the **PROPOSED** default values in `BUSINESS_RULES.md` as initial settings (editable later in Admin) | Accept all / review individually | Accept all as initial staging values; re-confirm before pilot |
| OD-24 | P1 | Commission default rate (MDP: 15% proposed, not final) | 15% / other / tiered | Keep 15% as staging default; decide pilot rate after 5–10 requester interviews |
| OD-02 | P1 | Pilot cut (launch limited pilot after Phases 1–4 + minimal messaging/disputes/ratings/orientation) | Pilot early / full release 1 first | Pilot early in Baghdad |
| OD-06 ✅ Cloudways (owner) | P1 | Hosting provider & data residency (Iraq data protection; latency) | AWS (me-central-1 UAE / me-south-1 Bahrain), Hetzner/OVH EU, local Iraqi DC | AWS Middle East region with managed MySQL/Redis/S3, subject to counsel's residency advice |
| OD-05 ✅ Infobip (owner) | P1 | SMS OTP provider for Iraqi carriers | Twilio Verify, Vonage, Infobip, local aggregator; WhatsApp OTP | Infobip or local aggregator for delivery/cost, with WhatsApp OTP as fallback; evaluate with test sends |
| OD-14 | P1 | Domain & subdomains | e.g. `rafgo.iq` / `rafgo.app` | Register `.iq` + `.com`/`.app`; api., business., admin. subdomains |
| OD-01 | P2 | Commission brand production: vector logo, transparent & light-background versions, app icons, splash; trademark filing; font licence confirmation | Designer engagement | Engage designer now; trademark filing in Iraq in parallel. Development uses raster refs meanwhile |
| OD-17 | P2 | Digits in Arabic UI | Arabic-Indic ٠١٢ / Western 012 / user choice | Western digits default (common in Iraqi commerce apps), user toggle |
| OD-20 | P2 | MFA mandatory for org Owner/Admin/Accountant | Mandatory / optional | Optional at pilot, mandatory for orgs > 10 members |
| OD-21 | P2 | Kurdish (Sorani) launch timing | Release 1 / later | Architecture now, translations before KRI expansion |
| OD-22 | P2 | Mobile navigation: MDP lists 10 worker + 11 business destinations | All in tabs / 5 tabs + More | 5 tabs + More (UI_UX §5) |
| OD-23 | P2 | Design tool for hi-fi mockups | Figma / code-first prototypes | Figma library mirroring tokens; or code-first if no designer |
| OD-04 | P2 | Maps provider | Google Maps Platform / Mapbox / OSM-based | Evaluate in Phase 2 spike: Baghdad POI coverage + Arabic labels + cost at 10k MAU |
| OD-15 | P2 | Minimum pay floor per hour | None / floor | Soft floor warning only at pilot |
| OD-16 | P2 | Cancellation compensation & penalties values | See BUSINESS_RULES §6 | Accept proposed table for pilot |
| OD-13 | P2 | Error tracking | Sentry SaaS / self-hosted GlitchTip | Sentry SaaS with PII scrubbing |
| OD-12 | P3 | PDF engine for Arabic invoices | Chromium (Browsershot/Gotenberg) / mPDF | Gotenberg (Chromium) after spike |
| OD-07 | P3 | Commission on cancellation compensation | Yes / No | No |
| OD-08 | P3 | Commission rounding | 1 IQD / 250 IQD | 250 IQD half-up on invoice line (cash practicality) — or 1 IQD if invoices settled by transfer |
| OD-09 | P3 | Tax on commission invoices | Per counsel | Fields ready, disabled until counsel advises |
| OD-10 | P3 | Auto-confirm worker receipt after N days of silence | Off / on after N days | Off (worker confirmation stays explicit); send reminders |
| OD-18 | P3 | Due-date anchor | Approval time / min(approval, end + review window) | min(approval, scheduled end + review window) — protects workers from slow approvals |
| OD-19 | P3 | Legal entity details for invoices (name, registration, tax id, bank) | — | Provide before Phase 4 |
| OD-11 | P3 | Online collection of platform commission (not worker wages) via Iraqi payment providers | Later / never | Post-pilot evaluation; stays out of release 1 |

### Already fixed by the MDP (not open)
Marketplace model; no wallets/transfers/escrow; Requester Pays at launch; monthly billing; free registration; 20 m geofence default; 24 h auto-approval default; min age 18; IQD; Asia/Baghdad; Laravel/MySQL/Flutter/Vue stack; modular monolith.
