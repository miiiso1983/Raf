# RafGo — Google Play & App Store Preparation

Version 1.0 · Phase 7. One app for workers and for business members (account chooser). The listing text below is ready. The owner must provide the accounts, the legal pages and the final artwork (OD-01).

## 1. Done in code (Phase 7)
| Item | State |
|---|---|
| App name | Android `@string/app_name`: "رف غو" (ar) and "RafGo" (default). iOS display name "RafGo" |
| Permissions (Android) | `INTERNET`, `ACCESS_FINE_LOCATION` and `ACCESS_COARSE_LOCATION` (check-in at the task location), `CAMERA` (evidence photos, QR check-in, ID photo). Camera hardware is optional |
| iOS usage texts (ar + en) | Camera (ID, evidence, QR), location when in use (check-in), photo library (documents) |
| Release signing | `android/key.properties` + upload keystore (git-ignored). Without it, release builds are debug-signed and must not be uploaded |
| Version | `pubspec.yaml` `version: 0.1.0+1`. Raise the build number on every upload |
| Data in transit | HTTPS only in production builds (`RAFGO_API` is set at build time) |

**Confirm before the first upload (cannot be changed after publishing):** the Android `applicationId` is `iq.rafgo.rafgo_mobile`. A cleaner id such as `iq.rafgo.app` depends on the domain decision (OD-14).

## 2. Accounts and items the owner provides
- **Google Play Console** (organization account, D-U-N-S number) and an **Apple Developer Program** membership (organization).
- **Privacy policy URL and terms URL** (RISK-01 legal review). Both stores require these before review.
- **Support email and website** for the listing.
- **Final icon and feature graphic** (OD-01). The current launcher icon is the Flutter default and must be replaced.
- **Review demo accounts:** one worker phone and one business phone with fixed OTP codes on a review-only environment. Apple and Google cannot receive Iraqi SMS.

## 3. Listing text
**Name:** رف غو — مهام ميدانية · RafGo — Field Tasks
**Short description (80):**
- ar: مهام ميدانية قريبة منك، احجز ونفّذ بإثبات واضح، ودخل مرن بثقة.
- en: Field tasks near you: book, work with clear proof, earn with trust.

**Full description (ar):**
> رف غو يربط العاملين الميدانيين بالشركات ومحلات التجزئة في العراق. ابحث عن مهام قريبة منك مثل ترتيب الرفوف والجرد والترويج، واحجز بضغطة، وسجّل حضورك في الموقع، وصوّر العمل داخل التطبيق، وتابع مستحقاتك.
> • مهام قريبة مع الأجر والمدة والشروط قبل الحجز
> • تسجيل حضور بالموقع أو رمز QR
> • أدلة مصوّرة ونماذج عمل واضحة
> • مستحقاتك ودفعاتك مع تأكيد الاستلام
> • تقييم متبادل عادل، أكاديمية وشهادات، وجواز عامل يوثّق خبرتك
> • للشركات: اعتماد العمل والموافقات من الهاتف
> رف غو لا يحتفظ بأموالك ولا ينقلها؛ الدفع يتم مباشرة بينك وبين الجهة.

**Full description (en):**
> RafGo connects field workers with brands and retailers in Iraq. Find nearby tasks such as shelf merchandising, stock counts and promotions, book in one tap, check in on site, capture evidence in the app, and follow your earnings.
> • Nearby tasks with pay, duration and terms shown before you book
> • Check-in by location or QR code
> • In-app evidence photos and clear work forms
> • Earnings and payment records with receipt confirmation
> • Fair two-way ratings, an academy with certificates, and a worker passport
> • For companies: approve work and requests from your phone
> RafGo never holds or moves your money; you are paid directly by the organization.

**Category:** Business · **Content rating:** Everyone / 4+ (no user-generated public content, no gambling, no violence)

## 4. Google Play Data safety form (answers)
| Data type | Collected | Shared | Purpose | Optional |
|---|---|---|---|---|
| Phone number | Yes | No | Account, sign-in (OTP) | No |
| Name, birth date, gender, governorate | Yes | With organizations the worker books with (name only) | Account, verification | No |
| Precise location | Yes, only during check-in and when the feed is opened | No | App functionality (check-in, nearby tasks) | No for check-in |
| Photos | Yes (evidence, ID document) | Evidence with the organization of that task; ID with RafGo verification staff only | App functionality, fraud prevention | No |
| Messages | Yes (in-app chat) | With the other party of the conversation | App functionality | Yes |
| Device id | Yes (hashed) | No | Security, fraud prevention | No |
| Financial info | Payment records (amounts, dates). No card or bank data | With the paying organization | App functionality | No |

Encrypted in transit: yes. Deletion request: yes, through support (retention rules in SECURITY_POLICY §8, legal review pending).

## 5. App Store privacy labels
- **Data linked to the user:** contact info (phone), identifiers, location (precise), user content (photos, messages), other (verification data).
- **Tracking:** none, and there is no third-party advertising SDK.

## 6. Review notes (paste into both consoles)
> RafGo is a B2B field-work marketplace for Iraq. Sign in with the demo phone numbers below. The code is fixed on this review environment. The worker account shows nearby demo tasks; the business account shows the approval screen. Location is requested only when checking in at a task. Payments happen outside the app; RafGo records them but never processes money.

## 7. Screenshots to capture (per store, ar first)
Phone 6.7" and 6.5" for iOS, phone for Play:
1. Nearby tasks
2. Task details with terms
3. Check-in
4. Evidence photos
5. Earnings
6. Worker passport
7. Academy certificate
8. Business approvals

The Phase 6 web-build screenshots show the layouts. Final store shots must come from a signed release build on a real device.

## 8. Release tracks
1. **Internal testing** (team).
2. **Closed testing:** pilot workers and companies (PILOT_READINESS.md).
3. **Production.**

iOS: TestFlight internal → external → App Store review.
