# RafGo — Business Rules Catalog

Version 0.1 · Phase 0. Each rule has an ID `BR-<AREA>-<NN>`, the source, and whether its **value** is `APPROVED` (stated as a decision in MDP) or `PROPOSED` (suggested default, owner must confirm). All values live in the Settings Engine (`settings.key` shown).

## 1. Marketplace and accounts

| ID | Rule | Source | Setting key | Value | Status |
|---|---|---|---|---|---|
| BR-ACC-01 | Registration is free for all parties at launch | §4.1 | `billing.registration_fee_iqd` | 0 | APPROVED |
| BR-ACC-02 | Minimum worker age | §8, §44 | `workers.min_age` | 18 | APPROVED |
| BR-ACC-03 | Unverified worker cannot book/apply; unverified org cannot publish | §8 | — (hard rule) | — | APPROVED |
| BR-ACC-04 | One personal account per verified phone | §7 | — | — | APPROVED |
| BR-ACC-05 | Orientation course required before first booking | §28 | `academy.orientation_required` | true | PROPOSED |
| BR-ACC-06 | Account deletion grace period | §31 | `privacy.deletion_grace_days` | 30 | PROPOSED |

## 2. Tasks and booking

| ID | Rule | Source | Setting key | Value | Status |
|---|---|---|---|---|---|
| BR-TSK-01 | Requester sets the pay per worker | §4.2 | — | — | APPROVED |
| BR-TSK-02 | Minimum pay per hour floor (to prevent abuse) | — | `tasks.min_pay_per_hour_iqd` | none | PROPOSED (OD-15) |
| BR-TSK-03 | All terms, pay and due date shown before acceptance; terms hash stored | §10, §18 | — | — | APPROVED |
| BR-TSK-04 | Pay/duration cannot change unilaterally after booking | §17 | — | — | APPROVED |
| BR-TSK-05 | Recurring generation horizon | — | `tasks.recurring_horizon_days` | 14 | PROPOSED |
| BR-BKG-01 | No double booking; never exceed required workers | §11 | — | — | APPROVED |
| BR-BKG-02 | Travel-time buffer between bookings | §11 | `booking.min_travel_buffer_min` | 30 | PROPOSED |
| BR-BKG-03 | Direct offer expiry | §11 | `booking.offer_expiry_min` | 120 | PROPOSED |
| BR-BKG-04 | Application selection hold expiry | §11 | `booking.selection_hold_min` | 60 | PROPOSED |
| BR-BKG-05 | Waitlist hold | §11 | `booking.waitlist_hold_min` | 10 | PROPOSED |
| BR-BKG-06 | Declining offers is never penalized | §27 | — | — | APPROVED |
| BR-BKG-07 | Phone numbers hidden until booking confirmed | §26 | — | — | APPROVED |

## 3. Matching

| ID | Rule | Source | Setting key | Value | Status |
|---|---|---|---|---|---|
| BR-MAT-01 | Notification waves 1/3/5/10 km at 0/5/10/20 min, wider at 30 min | §12 | `matching.waves` | `[[0,1000],[5,3000],[10,5000],[20,10000],[30,null]]` | PROPOSED (MDP says "initial suggested") |
| BR-MAT-02 | No continuous worker tracking outside active tasks | §12 | — | — | APPROVED |
| BR-MAT-03 | New workers are not excluded for lack of ratings; neutral prior 4.0 and exploration share 20% | §12 | `matching.new_worker_prior`, `matching.exploration_share` | 4.0 / 0.20 | PROPOSED |
| BR-MAT-04 | Matching weights | §12 | `matching.weights` | distance .30, skills .20, availability .15, rating .10, reliability .15, experience .05, training .05 | PROPOSED |

## 4. Attendance and execution

| ID | Rule | Source | Setting key | Value | Status |
|---|---|---|---|---|---|
| BR-ATT-01 | Geofence radius | §14, §44 | `attendance.geofence_radius_m` | 20 | APPROVED (default, adjustable) |
| BR-ATT-02 | Early check-in window | §14, §44 | `attendance.early_checkin_min` | 15 | PROPOSED |
| BR-ATT-03 | GPS accuracy cap accepted | — | `attendance.max_accuracy_m` | 50 | PROPOSED |
| BR-ATT-04 | No-show grace after start | §17 | `attendance.no_show_grace_min` | 30 | PROPOSED |
| BR-ATT-05 | GPS mismatch alone ≠ fraud | §14 | — | — | APPROVED |
| BR-ATT-06 | Site-caused delays not charged to worker | §14 | — | — | APPROVED |
| BR-ATT-07 | Dynamic QR TTL | §14 | `attendance.qr_ttl_sec` | 30 | PROPOSED |
| BR-EVD-01 | Submission blocked until mandatory evidence complete | §15 | — | — | APPROVED |
| BR-EVD-02 | Gallery uploads disabled for required evidence | §15 | `evidence.allow_gallery` | false | PROPOSED |

## 5. Review

| ID | Rule | Source | Setting key | Value | Status |
|---|---|---|---|---|---|
| BR-REV-01 | Auto-approval window | §16, §44 | `review.auto_approve_hours` | 24 | APPROVED (default, adjustable) |
| BR-REV-02 | Auto-approval guards (evidence, fields, no dispute, no risk hold) | §16 | — | — | APPROVED |
| BR-REV-03 | Max correction rounds | §16 | `review.max_correction_rounds` | 2 | PROPOSED |
| BR-REV-04 | Resubmission review window | §16 | `review.resubmission_window_hours` | 12 | PROPOSED |
| BR-REV-05 | No self-approval | §7 | — | — | APPROVED |

## 6. Cancellation (values all PROPOSED — OD-16)

| Case | Worker effect | Requester effect |
|---|---|---|
| Worker cancels ≥ 24 h before start | none | slot reopens |
| Worker cancels 2–24 h before | reliability event (minor) | slot reopens, urgent re-wave |
| Worker cancels < 2 h / no-show | reliability event (major) | replacement flow |
| Requester cancels ≥ 24 h | — | none |
| Requester cancels 2–24 h | compensation 25% of pay **[PROPOSED]** | requester-side reliability |
| Requester cancels < 2 h | compensation 50% **[PROPOSED]** | |
| Requester cancels after worker arrival | compensation 100% of scheduled pay **[PROPOSED]** or pro-rata whichever higher | |
| Emergency (documented) either side | waived after review | waived after review |

Compensation becomes a receivable line; no money moves through RafGo.

## 7. Finance & billing

| ID | Rule | Source | Setting key | Value | Status |
|---|---|---|---|---|---|
| BR-FIN-01 | Platform never receives/transfers/holds money | §4 | `features.wallet`, `features.money_transfer` | false | APPROVED |
| BR-FIN-02 | Requester record of payment is not proof; worker confirmation needed | §18 | — | — | APPROVED |
| BR-FIN-03 | Payment terms: immediate, end of day, weekly, biweekly, monthly, custom days | §18 | — | — | APPROVED |
| BR-FIN-04 | Due-date anchor = approval time (Asia/Baghdad), weekly = next configured weekday (default Thursday) | — | `finance.weekly_due_weekday` | 4 | PROPOSED |
| BR-COM-01 | Commission payer at launch = requester | §19, §44 | `commission.payer_model` | requester | APPROVED |
| BR-COM-02 | Commission rate | §19, §44 | `commission.default_rate_pct` | 15 | PROPOSED |
| BR-COM-03 | Commission snapshot at booking; no retroactive change | §4.12, §19 | — | — | APPROVED |
| BR-COM-04 | Commission earned at approval | §19 | — | — | APPROVED |
| BR-COM-05 | Rounding | §19 | `commission.rounding` | half_up to 1 IQD | PROPOSED (OD-08) |
| BR-BIL-01 | Billing cycle monthly | §4.9, §44 | `billing.cycle` | monthly | APPROVED |
| BR-BIL-02 | Invoice due days after issue | — | `billing.invoice_due_days` | 15 | PROPOSED |
| BR-BIL-03 | Over credit limit → block publish & new confirmations, allow settlement | §20 | `billing.over_limit_policy` | block_publish_and_confirm | APPROVED (behaviour) |
| BR-BIL-04 | Default credit limit for new verified org | §20 | `billing.default_credit_limit_iqd` | 2,000,000 | PROPOSED |

## 8. Ratings, reliability, levels

| ID | Rule | Setting key | Value | Status |
|---|---|---|---|---|
| BR-RAT-01 | Double-blind reveal | — | — | APPROVED |
| BR-RAT-02 | Rating window | `ratings.window_days` | 7 | PROPOSED |
| BR-RAT-03 | Company payment record shown to workers: rolling window, minimum sample | `trust.payment_window_days`, `trust.payment_min_sample` | 180 / 3 | PROPOSED |
| BR-REL-01 | Reliability uses facts only; no penalty for declining or inactivity | — | — | APPROVED |
| BR-REL-02 | Reliability formula (rolling 90 days, Bayesian smoothed) | `reliability.formula` | v1 in §10 below | PROPOSED |
| BR-LVL-01 | Levels Trainee→Platinum thresholds | `academy.levels` | Bronze: 5 tasks + orientation; Silver: 25 tasks, rel ≥ 85; Gold: 75, rel ≥ 90, 1 pro course; Platinum: 200, rel ≥ 95, 3 courses | PROPOSED |

## 9. Risk

| ID | Rule | Status |
|---|---|---|
| BR-RSK-01 | Rule violations (e.g. outside geofence without exception) are auto-blocked | APPROVED |
| BR-RSK-02 | Suspicion → human review; no financial penalty or permanent ban from unconfirmed automated signals | APPROVED |
| BR-REF-01 | Referral rewards only after qualification (e.g., referee completes 3 approved slots / org pays first invoice) | APPROVED (behaviour), thresholds PROPOSED |

## 10. Reliability score v1 (PROPOSED)

Window: last 90 days of booked slots, minimum effective sample via Bayesian prior.

```
events (weight): completed_on_time (+1.0), completed_late_worker_caused (+0.6),
                 worker_cancel_early (0), worker_cancel_late (-0.5), worker_cancel_very_late (-1.0),
                 no_show_confirmed (-2.0), correction_needed (-0.2), receipt_confirmed_on_time (org side)
raw  = Σ weights / booked_slots
score = 100 × (prior_n × prior + Σ positive_contrib) / (prior_n + n)   with prior = 0.85, prior_n = 5
```
Excluded: declined offers, inactivity, site-caused delays, cancellations upheld as emergencies, disputed events until decided.
