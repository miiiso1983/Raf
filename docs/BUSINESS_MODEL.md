# RafGo — Business Model

Version 0.1 · Phase 0 · MDP §4, §19, §20, §36, §38.

## 1. Model

RafGo is an **on-demand retail workforce marketplace**. It is a digital intermediary between a **requester** (FMCG company, retailer, chain) and an **independent worker** (merchandiser). It is not an employer, not an outsourcing agency and not a payment institution in release 1.

| Element | Release 1 |
|---|---|
| Registration | Free for workers, companies, retailers |
| Task price | Set by requester; worker free to accept or decline |
| Worker wage flow | Requester → worker directly, off-platform (cash, bank, mobile wallet of their choice). RafGo records it only |
| Platform revenue | Commission per approved task slot |
| Commission payer | Requester (*Requester Pays*) — worker-pays and shared models built but disabled |
| Commission rate | 15% of agreed worker compensation **[PROPOSED — not a decision]** |
| Collection | Monthly invoice to requester; collection receipts recorded by RafGo finance |
| Credit | Per-organization credit limit; exceeding it blocks new publishing/confirmations |
| Prohibited | Wallets, deposits, withdrawals, money transfer, escrow, holding user funds |

## 2. Revenue formula (Requester Pays)

```
commission_iqd = round( agreed_pay_iqd × rate_pct / 100 )      (percentage rule)
               | fixed_iqd                                      (fixed rule)
worker sees:    agreed_pay_iqd (full, no deduction)
requester owes: agreed_pay_iqd to worker (off-platform) + commission_iqd to RafGo (monthly invoice)
```
Overtime approved via extension produces an additional commission record on the overtime pay. Cancellation compensation: commission applicability is a policy (**[PROPOSED]** no commission on compensation — OD-07).

## 3. Future models (designed, not active)

| Model | What changes | Activation |
|---|---|---|
| Worker Pays | Commission deducted conceptually from worker; still no money handling, so invoicing workers would be required → needs legal + product design | Admin flag + owner approval |
| Shared | Split % between requester and worker | Same |
| Subscriptions | Org plans with included volume | Future |
| Outsourcing / managed workforce | RafGo contracts workers | Future, legal |
| Payments integration | Collect commission online (card/ZainCash/Qi) — still not worker wages | Future, OD-11 |

## 4. Unit economics to track

GMV (off-platform recorded wages), take rate, platform revenue, collection rate, days sales outstanding, bad debt, CAC per org/worker, contribution margin per task, fill rate, repeat booking.

## 5. Legal items required before commercial launch (owner + local counsel)

1. Terms of Use and Privacy Policy (Arabic primary, English; Kurdish for KRI expansion).
2. Nature of relationship: independent contractor status of workers under Iraqi Labour Law; platform as intermediary.
3. Occupational safety responsibility at retail sites.
4. Tax treatment of commission invoices; whether RafGo must issue tax invoices; worker income tax responsibilities.
5. Consumer/data protection obligations; data residency (OD-06).
6. Trademark registration for "RafGo / رف غو" and app store names (Brand PDF p.5: unverified).
7. Electronic records validity (receipt confirmations, e-signatures in forms).

Engineering will not mark launch readiness complete while these are open (RISK-01).
