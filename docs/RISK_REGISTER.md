# RafGo — Risk Register

Version 0.1 · Phase 0. Likelihood (L) and Impact (I) 1–5; Score = L×I. Review at end of every phase.

| ID | Risk | Cat. | L | I | Score | Mitigation | Owner | Status |
|---|---|---|---|---|---|---|---|---|
| RISK-01 | Legal: worker classification, platform liability, tax on commission, privacy/data residency not reviewed before launch | Legal | 4 | 5 | 20 | Engage Iraqi counsel during Phases 1–3; launch gate in Phase 7; ToS/Privacy drafts by counsel | Owner | Open |
| RISK-02 | Requesters don't pay commission invoices (collections risk, no payment rails) | Financial | 4 | 4 | 16 | Credit limits, block on exceed, small default limit, aging alerts, requester ratings for payment reliability, optional prepayment | Owner/Finance | Open |
| RISK-03 | Platform disintermediation: parties move off-platform after first match | Business | 4 | 4 | 16 | Value beyond matching (evidence, SOPs, reports, receivable records, reputation), favorites feature, fair commission | Owner | Open |
| RISK-04 | Double booking / overfill under concurrency | Technical | 3 | 5 | 15 | Row locks + unique constraints + MySQL concurrency tests in CI | Tech lead | Mitigation designed |
| RISK-05 | GPS weak/inaccurate inside malls & hypermarkets → false check-in failures | Technical/Ops | 5 | 3 | 15 | Accuracy-aware geofence, QR/OTP/supervisor fallbacks, never fraud by GPS alone | Product | Mitigation designed |
| RISK-06 | Fraud: fake check-ins (mock GPS), recycled photos, collusion between requester staff and workers | Trust | 4 | 4 | 16 | Integrity signals, pHash, conflict-of-interest rules, risk review queue | Risk mgr | Mitigation designed |
| RISK-07 | Worker payment disputes / non-payment by requester damages trust | Trust | 4 | 4 | 16 | Receipt confirmation, overdue flags, payment reliability rating, dispute center, credit restrictions on chronic late payers (policy) | Ops | Open |
| RISK-08 | Cross-tenant data leakage via API/exports/websockets | Security | 2 | 5 | 10 | Tenant scopes, 404 on foreign, generated cross-tenant tests, audits | Security | Mitigation designed |
| RISK-09 | ID document breach | Security | 2 | 5 | 10 | Private bucket, encryption, access logging, minimal roles, retention purge | Security | Mitigation designed |
| RISK-10 | SMS OTP delivery and cost in Iraq (carriers Zain, Asiacell, Korek); SMS pumping fraud | Technical | 3 | 4 | 12 | Choose local-capable provider (OD-05), WhatsApp OTP fallback option, velocity limits | Tech lead | Open |
| RISK-11 | Scope size: release 1 = 7 phases of enterprise features; time/cost overrun | Delivery | 4 | 4 | 16 | Pilot cut (OD-02), phase gates, strict RTM, no gold-plating | Owner | Open |
| RISK-12 | Offline sync conflicts corrupt or lose field data | Technical | 3 | 4 | 12 | Append-only events, idempotent ops, server-authoritative states, device-side encrypted outbox, sync tests | Mobile lead | Mitigation designed |
| RISK-13 | Brand assets incomplete (no vector/app icons); trademark not registered | Brand/Legal | 4 | 3 | 12 | OD-01: commission vector master; trademark filing in Iraq | Owner | Open |
| RISK-14 | Maps API cost at scale | Financial | 3 | 3 | 9 | Evaluate Mapbox vs Google (OD-04), cache geocoding, server-side distance in MySQL | Tech lead | Open |
| RISK-15 | Low connectivity/older Android devices among workers | Technical | 4 | 3 | 12 | Lightweight app, image compression for display copies, offline-first execution, test on low-end devices | Mobile lead | Open |
| RISK-16 | Commission/financial calculation errors (rounding, retroactivity, double counting) | Financial | 2 | 5 | 10 | Integer money, snapshots, unique constraints, property tests | Tech lead | Mitigation designed |
| RISK-17 | Arabic PDF rendering (shaping, RTL) quality for invoices | Technical | 3 | 2 | 6 | Spike in Phase 4 (OD-12), Chromium-based rendering | Tech lead | Open |
| RISK-18 | Vendor lock-in / hosting availability in region; data residency requirements | Infra/Legal | 3 | 3 | 9 | S3-compatible abstraction, containers, IaC; OD-06 | DevOps | Open |
| RISK-19 | Over-penalization of workers by automated signals → unfairness and churn | Trust | 3 | 4 | 12 | Human review for penalties, appeals, no penalty for declining | Product | Mitigation designed |
| RISK-20 | Single developer/AI dependency; knowledge loss | Delivery | 3 | 3 | 9 | AGENTS.md, decision log, docs-as-code, tests as spec | Owner | Open |
| RISK-21 | App store rejection (location permissions, account deletion, UGC moderation) | Delivery | 3 | 3 | 9 | In-app account deletion, clear location purpose strings (only during tasks), message reporting/blocking | Mobile lead | Open |
