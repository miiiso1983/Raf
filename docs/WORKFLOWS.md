# RafGo — Workflow Diagrams

Version 0.1 · Phase 0. Diagrams are Mermaid (render on GitHub). State machines are in `TASK_LIFECYCLE.md`.

## WF-01 Worker registration and verification

```mermaid
sequenceDiagram
  actor W as Worker
  participant M as Mobile
  participant API
  participant VO as Verification Officer
  W->>M: Enter phone
  M->>API: POST /auth/otp/request
  API-->>W: SMS OTP
  W->>M: Enter OTP
  M->>API: POST /auth/otp/verify (device info)
  API-->>M: token, user (status=registered)
  W->>M: Fill worker profile + upload ID (private)
  M->>API: PUT /me/worker-profile, POST /me/verification/documents
  API->>API: status=verification_pending, age check from DOB
  VO->>API: GET /admin/verification/cases (queue)
  VO->>API: POST /admin/verification/cases/{id}/decision (approve|reject|request_info)
  API-->>W: push + in-app: verified / rejected(reason) / info needed
  Note over W,API: Before verified: browse only. After verified + orientation course: can book.
```

## WF-02 Organization onboarding

```mermaid
flowchart LR
  A["Verified user"] --> B["Create organization: type, names, logo"]
  B --> C["Upload registration docs"]
  C --> D["Add branches with map pin"]
  D --> E["Add brands, categories, billing info"]
  E --> F["Invite members with roles & scopes"]
  F --> G{"Verification Center"}
  G -- approve --> H["Verified: can publish"] --> I["Admin sets credit limit & commission overrides"]
  G -- reject --> J["Rejected with reason → fix & resubmit"]
```

## WF-03 Create and publish task

```mermaid
flowchart TD
  S["Create task / campaign / import Excel"] --> V{"Server validation"}
  V -- errors --> S
  V --> D["Draft saved"]
  D --> AP{"Internal approval enabled & rule matches?"}
  AP -- yes --> AR["Approval requests: sequential/parallel"] -->|all approved| R
  AR -->|returned| D
  AR -->|rejected| X["Rejected"]
  AP -- no --> R{"Reserve budget (if enabled) + credit"}
  R -- insufficient --> B["Blocked: show reason, keep draft"]
  R -- ok --> P["Published"]
  P --> MW["Matching waves job"]
```

## WF-04 Matching notification waves

```mermaid
sequenceDiagram
  participant Sch as Scheduler (1/min)
  participant MT as Matching
  participant N as Notifications
  Sch->>MT: tasks published & not filled
  MT->>MT: current wave by elapsed time (0→1km,5→3km,10→5km,20→10km,30→wider)
  MT->>MT: eligible workers in ring not yet notified, ranked by score, favorites first window
  MT->>N: notify batch (dedup key task+worker)
  N-->>Worker: push + in-app
  Note over MT: Stop when filled, cancelled, or start time reached
```

## WF-05 Booking (three methods)

```mermaid
flowchart TD
  subgraph Instant
   I1["Worker taps Accept after viewing full terms"] --> I2["POST /tasks/{id}/bookings Idempotency-Key"]
   I2 --> I3{"Txn: lock task, eligibility, conflict+travel, free slot"}
   I3 -- ok --> I4["Assignment confirmed, contacts unlocked"]
   I3 -- full --> I5["Offer waitlist"]
   I3 -- ineligible/conflict --> I6["Explain reason"]
  end
  subgraph Application
   A1["Worker applies"] --> A2["Requester reviews applicants"] --> A3["Select → hold with expiry"] --> A4{"Worker confirms in time?"}
   A4 -- yes --> I3
   A4 -- no --> A5["Hold expires → next"]
  end
  subgraph Direct
   D1["Requester offers to worker/favorite"] --> D2{"Worker accepts before expiry?"}
   D2 -- yes --> I3
   D2 -- no/declined --> D3["Offer expired/declined, no penalty"]
  end
```

## WF-06 Day-of execution (check-in, evidence, submit)

```mermaid
sequenceDiagram
  actor W as Worker
  participant M as Mobile (offline-capable)
  participant API
  actor SA as Site approver
  W->>M: Open task (cached SOP/form)
  M->>M: Get GPS + accuracy
  alt within geofence
    M->>API: POST /slots/{id}/check-in (gps)
  else weak GPS
    SA->>M: shows dynamic QR / receives OTP
    M->>API: POST /slots/{id}/check-in (qr|otp)
  end
  API-->>M: arrived (server time)
  opt site approval required
    API-->>SA: push "approve arrival"
    SA->>API: POST /slots/{id}/site-approval
  end
  W->>M: Start → before photos → SOP steps/form → after photos
  M->>M: store encrypted locally, outbox
  M->>API: sync batches (idempotent) + evidence uploads (presigned)
  W->>M: Submit
  M->>API: POST /slots/{id}/submit (server validates completeness)
  API-->>Requester: "Work submitted, review within 24h"
```

## WF-07 Review and auto-approval

```mermaid
flowchart TD
  S["Submitted"] --> R{"Reviewer action within window?"}
  R -- approve --> A["Approved"]
  R -- correction specific items --> C["Correction requested, round n"] --> W["Worker resubmits"] --> S
  R -- reject + reason --> J["Rejected → worker may dispute"]
  R -- dispute --> D["Dispute open: timer paused"]
  R -- no action --> T{"Auto-approve guards: evidence ok, fields ok, no dispute, no risk hold"}
  T -- pass --> A
  T -- fail --> H["Hold + notify ops"]
  A --> F["Create receivable + commission + budget entry, exactly once"]
```

## WF-08 Direct payment and receipt confirmation

```mermaid
sequenceDiagram
  actor R as Requester (accountant)
  participant API
  actor W as Worker
  API-->>R: Receivable due on <date>
  R->>API: POST /receivables/{id}/payments (amount, method, ref, proof) Idempotency-Key
  API-->>W: "Payment of X IQD recorded — confirm?"
  alt full
    W->>API: POST /receivables/{id}/confirmations (amount=X)
    API->>API: status paid → closed
  else partial
    W->>API: confirmation (amount<X)
    API->>API: partially_paid, outstanding shown
  else not received
    W->>API: POST /disputes (type=payment)
  end
```

## WF-09 Monthly commission billing

```mermaid
flowchart TD
  J["Scheduler 1st of month 02:00 Asia/Baghdad"] --> L["Lock period P (advisory lock)"]
  L --> Q["Select earned, uninvoiced commission_records for P per payer org"]
  Q --> I{"Invoice exists for org+P?"}
  I -- yes --> SKIP["Skip / add to adjustment if late items"]
  I -- no --> N["Create invoice + lines (unique commission_record_id)"] --> PDF["Render PDF ar/en"] --> SEND["Email + in-app"]
  SEND --> COL["Finance records collections → allocate → AR aging"]
  COL --> CL{"Exposure > credit limit?"}
  CL -- yes --> BLK["Block new publish/confirm per policy"]
  CL -- no --> OK["Normal"]
```

## WF-10 Cancellation and no-show

```mermaid
flowchart TD
  C["Cancel request"] --> WHO{"Who? when? reason?"}
  WHO --> POL["Resolve cancellation policy version snapshotted at booking"]
  POL --> OUT["Outcome: compensation line, reliability event, release reservations"]
  OUT --> REP{"Before start?"}
  REP -- yes --> RE["Slot reopens → waitlist / replacement / waves"]
  REP -- no --> CLS["Slot terminal"]
  NS["No check-in by start+grace"] --> NSP["No-show provisional"] --> CONF{"Requester/site confirm or window passes"}
  CONF --> NSF["No-show final → reliability event"] 
  NSP --> CONT["Worker contests → attendance dispute"]
```

## WF-11 Dispute resolution

```mermaid
flowchart LR
  O["Open: type + amount/claim"] --> E["Collect evidence from both parties"] --> CL["Clarification requests"] --> AS["Assign dispute officer"] --> RV["Review"] --> DE["Documented decision"] --> EN["Enforce: create correcting records, never edit originals"] --> CLS["Close"] --> AP{"Appeal allowed?"} -- yes --> RV
```

## WF-12 Retail location contribution and dedupe

```mermaid
flowchart TD
  N["New location: name, pin, type"] --> NORM["Normalize name ar/en"]
  NORM --> DUP{"Candidates within 75m and similarity ≥ threshold?"}
  DUP -- exact within 25m --> BLOCK["Use existing Retail ID"]
  DUP -- possible --> SUG["Show suggestions: use existing or confirm new"]
  DUP -- none --> CR["Create unverified, new Retail ID"]
  SUG --> CR
  CR --> REV["Manual review queue"] --> VER["Verified / merged / rejected"]
  VER --> CLAIM["Owner claims business → retailer org"]
```

## WF-13 Internal approval engine (Phase 5)

```mermaid
flowchart TD
  T["Request: task publish / budget / extension"] --> RULES["Match workflow rules: amount, role, branch, campaign"]
  RULES --> STEPS["Steps: sequential or parallel groups"]
  STEPS --> DEL{"Approver delegated?"} -- yes --> DLG["Route to delegate"]
  STEPS --> EXP{"Step expired?"} -- yes --> ESC["Escalate to next level"]
  STEPS --> DEC{"Decision"}
  DEC -- approve all --> DONE["Approved → continue original action"]
  DEC -- reject --> REJ["Rejected + reason"]
  DEC -- return --> RET["Returned for correction"]
```

## WF-14 Offline sync

```mermaid
sequenceDiagram
  participant App as Mobile outbox
  participant API
  App->>App: queue ops with client_uuid, created_at_device, seq
  loop when online (backoff 2^n, max 1h)
    App->>API: POST /sync/batches {ops[]} Idempotency-Key
    API->>API: per op: idempotency check, validate against current server state
    API-->>App: per-op result: applied | duplicate | conflict(server_state) | rejected(reason)
    App->>App: mark confirmed, show conflicts to user, keep provisional badge until confirmed
  end
```
