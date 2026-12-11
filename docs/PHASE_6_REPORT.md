# Phase 6 Report — Trust & Engagement

**Date:** 2026-12-11 · **Status:** Complete in code, awaiting owner review · **Repository:** local only (OD-03, owner chose "not now")

## What was built

### Backend (new `Trust`, `Academy`, `Messaging`, `Growth` modules)
- **Ratings:** mutual double-blind ratings after approved work. Workers rate the company on payment reliability, instruction clarity, working conditions and approval speed. Companies rate the worker on quality, punctuality, instruction compliance, conduct and completion. Both ratings appear together when both sides have rated, or one appears alone when the window closes (`ratings.window_days`, 7). Only revealed ratings count in averages.
- **Reliability v1:** a score from facts only, using the formula in ADR-046 over 90 days. Declined offers, inactivity, early cancellations and events under an open or upheld dispute never count. The worker sees the counted events by kind.
- **Levels:** trainee → bronze → silver → gold → platinum. Criteria are a setting, and levels only go up automatically (ADR-047). Bronze needs the orientation course once one is published.
- **Dispute Center:** handles attendance, quality, payment, cancellation, overtime, rating appeal and safety. The lifecycle runs from open to awaiting parties or under review, then to a documented decision with enforcement, then closed, with one appeal to a different officer. Every step is an append-only event. Payment disputes keep the Phase 4 money path.
- **Risk Center:** signals cover location, duplicate or similar photos, shared devices, ID duplicates, device integrity, repeated no-shows and repeated late payments. A weekly scan feeds cases, and cases have notes and an outcome. A restriction happens only after a person confirms a case, and it is time-limited (ADR-049).
- **Messaging:**
  - Task, campaign, direct and support conversations, with read receipts and private attachments.
  - Bodies are encrypted at rest.
  - Phone numbers are masked until a confirmed booking (ADR-050).
  - Private live channels carry ids only, with polling as the fallback (ADR-051).
- **Academy:** company and platform courses with text, video and document lessons and a quiz. Passing issues a certificate with a public verification code. Published courses are frozen. Tasks can require courses, and the eligibility reason is `training_required`. Quiz attempts are limited per day.
- **Worker Passport:** shows level, completed tasks, rating, reliability, certificates, skills and recent work. A company's name appears in the passport only when that company opts in. Gamification can be switched off.
- **Referrals:** codes for workers and companies. A referral qualifies after real activity. Rewards are non-cash only, and shared devices send the referral to review (ADR-052).
- **CRM:** leads, contacts, pipeline stages, follow-ups, notes, commercial offers and conversion to an organization.
- OpenAPI 0.7.0, 266 API routes.

### Business web
- A rating panel on work review, with a link to open a dispute and to message the worker.
- Pages for disputes, messages, the company course editor, and the worker passport.
- The referral page.
- The ratings summary and the passport-visibility switch on the overview.
- A required-courses option when creating a task.

### Admin web
Dispute Center (case, timeline, decision, enforcement, appeal), Risk Center (signals, scan, cases, confirm or dismiss), portfolio review, Academy (platform courses), support desk, referral programs, CRM.

### Worker mobile app
- Trust section on the account screen with Passport, Academy, Messages, Disputes and Invite a friend.
- Academy:
  - course list with progress;
  - course lessons;
  - a quiz, one question per screen;
  - a result screen that shows the certificate code.
- Passport: level, next-level checklist, reliability breakdown, certificates and the gamification switch.
- Messages: conversations, chat with read receipts and a masked-number notice, and a new support conversation.
- Rating: double-blind company rating from a completed booking, with an appeal of a revealed rating.
- Disputes: list, detail with timeline, reply, appeal, and opening a dispute from a completed booking.
- Referral: code with copy, current program, applying a friend's code, and people invited.

## Test results (run on 2026-12-11)
| Check | Result |
|---|---|
| Backend PHPUnit on MySQL 8.4 | **133 / 133 passed**, 3,479 assertions (18 new Phase 6 tests) |
| Pint | Pass |
| Web: typecheck / vitest / build | 0 errors · 7 / 7 · both apps built |
| Browser smoke | Business: all steps, including the new trust step (double-blind rating, task chat, dispute, company course, referral code, worker passport). Admin: all steps, including the new trust step (dispute decision, risk scan, academy course, referral program, CRM lead). 0 console errors |
| Flutter analyze / test | No issues · 16 / 16 (new: rating with appeal, passport, referral, string parity, every used string exists) |
| Worker app on the real API (web build, 390×844) | Passport, academy course → lesson → quiz → certificate issued, task chat, dispute timeline, referral: all work, 0 console errors |
| RTM | 185 requirements; all Phase 6 requirements are implemented and tested except the items listed below |

## Bugs found and fixed
1. The mobile screen loader threw when it reloaded, because `setState` returned a Future. The new widget tests caught it.
2. The business rating panel did not show "hidden until both ratings appear" when the other side had not rated yet. The browser test caught it.
3. Level names on the web did not match the backend levels.
4. Two app strings were missing (quiz retake, first support message); a new test now fails on any missing string.

## Decisions taken (recommended answers, can be changed)
ADR-046 to ADR-053 in `DECISION_LOG.md`:
- the reliability formula;
- levels only go up;
- dispute events are append-only;
- a restriction needs human confirmation;
- phone masking;
- realtime carries ids only;
- referral rewards are non-cash;
- device integrity is a signal only.

## Needs the owner (unchanged, not blocking development)
- **OD-19** legal entity details for invoices · **OD-24** commission rate.
- Content for the orientation course and the first professional courses. The structure is ready; the content is the owner's.

## Not done in this phase (moved forward)
- Voice messages and push delivery: these need the push provider (FCM/APNs) and a realtime server at deployment (Phase 7).
- Face-photo similarity for duplicate accounts is not built (marked **[F]** in the SRS).
- Device attestation (Play Integrity / App Attest): the app does not send integrity data yet (ADR-053, Phase 7).
