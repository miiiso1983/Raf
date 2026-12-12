# نشر رف كو على Cloudways (بيئة التجربة)

الإصدار 1.1 (تطبيق واحد + النشر من GitHub) · قرار الاستضافة: Cloudways (OD-06، 2026-12-11). هذا الدليل لبيئة التجربة (staging)؛ الإنتاج بنفس الخطوات على خادم منفصل وبموافقتك. النطاق لم يُحدد بعد (OD-14)، لذا نستخدم عناوين Cloudways المؤقتة.

## قرار لا يمكن تغييره لاحقاً
> تحديث: خادم التجربة الحالي أُنشئ بـ MariaDB 10.11، والمشروع صار يدعمها (ADR-058، كل الاختبارات تعمل عليها). لا تضغط Modify على MariaDB. MySQL 8.4 يبقى الخيار المفضل للإنتاج.

**عند إنشاء الخادم اختر قاعدة البيانات MySQL 8.4، وليس MariaDB (الافتراضي).** محرك القاعدة يُحدد عند إنشاء الخادم ولا يتغير بعدها، ويتطلب التغيير خادماً جديداً ونقل البيانات ([Cloudways: MySQL 8.4](https://support.cloudways.com/en/articles/13375987-introducing-mysql-8-4-on-cloudways-overview-and-frequently-asked-questions)). رف كو يستخدم دوال المواقع الجغرافية الخاصة بـ MySQL 8 (المسافة إلى المهمة، النطاق الجغرافي)، وكل الاختبارات تعمل على MySQL 8.4.

## الشكل على Cloudways
خادم واحد، عليه **تطبيق واحد** (اسمه `Rafgo`) يخدم كل شيء على عنوان واحد (ADR-057):

| المسار | ما يخدمه |
|---|---|
| `/api/v1/...` و `/up` | الخادم (Laravel) |
| `/app/` | واجهة الشركات (`public/app`) |
| `/admin/` | لوحة الإدارة (`public/admin`) |
| `/` | تحويل إلى `/app/` |

لأن الواجهة والخادم على أصل واحد، لا حاجة لإعدادات CORS. قبل الإنتاج يُفضّل نقل لوحة الإدارة إلى نطاق فرعي مستقل (عزل أقوى)؛ يكفي بناؤها بـ `VITE_BASE=/`.

## 1. إنشاء الخادم (مرة واحدة)
1. خادم جديد بقاعدة **MySQL 8.4**، في أقرب منطقة للعراق.
2. تطبيق واحد من نوع Laravel أو Custom PHP. **PHP 8.3** (من Application Settings ← PHP Settings ← PHP Version) مع امتداد GD (مفعّل افتراضياً في Cloudways؛ مطلوب لمعالجة الصور).

## 2. إعداد التطبيق
1. Application Settings ← General: **Webroot = `public_html/public`**.
2. Application Settings: **أوقف Varnish** لهذا التطبيق (لا يجوز تخزين ردود الواجهة مؤقتاً).
3. افتح SSH ببيانات التطبيق، وأنشئ `public_html/.env` من القالب `backend/.env.production.example` مع هذه القيم للتجربة:
   ```
   APP_ENV=staging
   APP_DEBUG=false
   APP_URL=https://<عنوان التطبيق>
   APP_KEY=            # يُولَّد بالأمر أدناه
   DB_HOST=127.0.0.1  DB_DATABASE / DB_USERNAME / DB_PASSWORD  ← من Access Details للتطبيق
   CACHE_STORE=redis
   REDIS_CLIENT=predis
   QUEUE_CONNECTION=sync
   FILESYSTEM_DISK=local
   LOG_CHANNEL=daily
   RAFGO_TRUSTED_PROXIES=127.0.0.1
   RAFGO_SMS_DRIVER=log
   RAFGO_OTP_PEPPER=<سلسلة عشوائية طويلة>
   RAFGO_HMAC_KEY=<سلسلة عشوائية طويلة>
   ```
   - `RAFGO_TRUSTED_PROXIES=127.0.0.1` ضروري: Cloudways يضع nginx أمام Apache، وبدونه يظهر كل المستخدمين بعنوان IP واحد فتختلط حدود محاولات رمز الدخول.
   - إلى أن يُختار مزود الرسائل (OD-05) تُكتب رموز الدخول في `storage/logs` ويقرؤها فريق التجربة عبر SSH. هذا مسموح في التجربة فقط؛ في الإنتاج يرفض التطبيق العمل بهذا الوضع.
4. Application Management ← Cron Job Management ← أضف مهمة كل دقيقة:
   ```
   * * * * * cd /home/master/applications/<مجلد التطبيق>/public_html && php artisan schedule:run >> /dev/null 2>&1
   ```
   (يشغّل: تقدم حالات المهام والعروض، المهام المتكررة، الفوترة الشهرية، التأخر المالي، فحص سجل التدقيق، الموافقات، التقارير، التقييمات والنزاعات والمخاطر.)

## 3. النشر من GitHub (الطريقة المعتمدة)
المستودع: `miiiso1983/Raf`. مسار العمل `.github/workflows/deploy-staging.yml` يبني الحزمة ويرفعها عبر SSH ويشغّل `deploy_api.sh` على الخادم، ثم يفحص `/up` و `/app/` و `/admin/`.

**إعداد مرة واحدة** في المستودع (Settings ← Secrets and variables ← Actions):
- Secrets: `CW_SSH_HOST` (IP الخادم)، `CW_SSH_USER` (مستخدم Master)، `CW_SSH_KEY` (المفتاح الخاص للنشر)، `CW_DB_PASS` (كلمة مرور قاعدة بيانات التطبيق من Access Details، تُستخدم في أول نشر فقط).
- Variables: `CW_APP` (اسم مجلد التطبيق من Access Details)، `APP_URL` (عنوان التطبيق بلا `/` في النهاية).
- في Cloudways: Server ← Master Credentials ← SSH Public Keys ← أضف المفتاح العام المقابل.

**رموز الدخول عبر Infobip (ADR-059):** Secrets: `INFOBIP_BASE_URL` و `INFOBIP_API_KEY`. Variables: `SMS_DRIVER=infobip`، و `INFOBIP_SMS_SENDER` (اختياري)، وللواتساب `INFOBIP_WA_SENDER` و `INFOBIP_WA_TEMPLATE` و `INFOBIP_WA_LANGUAGE`. تُكتب في `.env` على الخادم مع كل نشر.

**البريد الإلكتروني لرموز التسجيل ونسيت كلمة المرور (ADR-060):** Secrets: `MAIL_USERNAME` و `MAIL_PASSWORD`. Variables: `MAIL_HOST` و `MAIL_PORT` (587 افتراضياً، 465 للاتصال المشفّر) و `MAIL_FROM_ADDRESS` و `MAIL_FROM_NAME` (اختياريان). يُفعَّل SMTP فقط عند وجود المضيف والاسم وكلمة المرور. قبل ذلك تُكتب الرموز في سجل الخادم ويعرضها `Staging tools` بخيار `otp`.

**أول نشر** ينشئ ملف `.env` للتجربة تلقائياً (مفاتيح عشوائية جديدة، اسم القاعدة = اسم مجلد التطبيق أو `CW_DB_NAME`)، ثم يطبق الترحيلات والبيانات الأولية. النشرات التالية لا تلمس `.env` إلا لتحديث `APP_URL` والإعدادات القادمة من GitHub.

**التشغيل:** Actions ← Deploy staging ← Run workflow. للنشر التلقائي مع كل دفع إلى `main` أضف المتغير `STAGING_AUTO_DEPLOY=on`. الإنتاج لا يُنشر من هنا أبداً.

## 4. النشر يدوياً (بديل)
```bash
infra/cloudways/build_release.sh        # الناتج: dist/cloudways/rafgo-<ver>.tar.gz و deploy_api.sh
```
ارفع الملفين عبر SFTP إلى `private_html` للتطبيق، ثم عبر SSH:
```bash
bash ~/applications/<مجلد التطبيق>/private_html/deploy_api.sh ~/applications/<مجلد التطبيق>/private_html/rafgo-<ver>.tar.gz
```
**أول مرة فقط**، بعد أول نشر (من مجلد `public_html`):
```bash
php artisan key:generate --force && php artisan config:cache
php artisan db:seed --force          # بيانات المرجع والإعدادات + بيانات تجريبية (التجربة فقط)
```
السكربت: يضع الموقع في الصيانة، يستبدل الكود مع الإبقاء على `.env` و `storage`، يثبت الحزم، يطبق الترحيلات، يجهز الذاكرة المؤقتة، ثم يعيد الموقع.

**أول مدير منصة:** سجّل الدخول برقمك مرة من تطبيق الإدارة، ثم:
```bash
php artisan rafgo:staff:grant <رقم الهاتف> super_admin
```
وسيُطلب إعداد المصادقة الثنائية عند الدخول التالي.

## ربط النطاق rafgoapp.com
كل شيء على عنوان واحد: `https://rafgoapp.com/api/v1` و `/app/` و `/admin/`. تطبيقا الويب يستخدمان مساراً نسبياً (`/api/v1`) فلا يلزم إعادة بنائهما.
1. **GoDaddy ← DNS:** سجل `A` للاسم `@` يشير إلى IP الخادم (Cloudways ← Servers ← Public IP)، وسجل `CNAME` للاسم `www` يشير إلى `rafgoapp.com`. احذف سجل `A` الافتراضي (Parked) وسجل `www` القديم إن وُجدا.
2. **Cloudways ← التطبيق ← Domain Management:** أضف `rafgoapp.com` و `www.rafgoapp.com` واجعل `rafgoapp.com` الأساسي. العنوان القديم `*.cloudwaysapps.com` يبقى يعمل.
3. **SSL Certificate:** Let's Encrypt للنطاقين، بعد أن يظهر سجل DNS (عادة خلال ساعة).
4. **GitHub ← Variables:** غيّر `APP_URL` إلى `https://rafgoapp.com` ثم Run workflow. النشر يكتب العنوان الجديد في `.env`.
5. **التطبيق على الهاتف:** نسخة الإصدار تستخدم `https://rafgoapp.com/api/v1` تلقائياً (يمكن تجاوزه بـ `--dart-define=RAFGO_API=...`). النسخ المنشورة سابقاً تبقى على العنوان القديم، لذا لا يُلغى.

## 5. التطبيق على الهاتف (للتجربة)
```bash
cd mobile && flutter build apk --release --dart-define=RAFGO_API=https://<عنوان التطبيق>/api/v1
```
يُوزَّع على المختبرين عبر Google Play (اختبار داخلي) بعد إعداد التوقيع (STORE_PREPARATION.md).

## 6. التحقق بعد كل نشر
- `https://<عنوان التطبيق>/up` يرجع 200، و `/app/` و `/admin/` تفتحان.
- صفحة الدخول في تطبيقي الويب تفتح بالعربية، وتسجيل الدخول برمز يعمل.
- اختبارات المتصفح تعمل ضد أي بيئة عبر `BUSINESS_URL` و `ADMIN_URL` و `API_URL` و `BACKEND_DIR`.

## 7. النسخ الاحتياطي
- فعّل النسخ الاحتياطي التلقائي للخادم في Cloudways (Server Management ← Backups) بتكرار يومي على الأقل.
- وبالإضافة إليه، نسخة مشفرة مستقلة بـ `scripts/ops/backup.sh` (عبر cron) واختبار استعادة شهري بـ `restore_check.sh` في قاعدة مؤقتة.

## ما جُرّب قبل التسليم (محلياً بمحاكاة Cloudways)
- الحزمة الواحدة نفسها على Apache + PHP 8.3 بملفات `.htaccess` وجذر `public`: `/up` 200، `/app/...` و `/admin/...` تعرض الواجهة لأي مسار، الملفات الثابتة بتخزين سنة، `.map` يرجع 404 و `.htaccess` يرجع 403.
- اختبار المتصفح للشركات (16 خطوة) وللإدارة (9 خطوات) نجحا بلا أي خطأ في المتصفح.
- اكتُشف وأُصلح: طلب الواجهة بلا ترويسة JSON كان يرجع 500 بدل 401 (أُضيف اختبار).
- سكربت النشر نُفّذ مرتين على مجلد يحاكي التطبيق: الكود استُبدل، `.env` والملفات المرفوعة بقيت.
- مسار GitHub Actions لم يُشغَّل على الخادم الحقيقي بعد.

## ما يبقى منك
- مستخدم Master للخادم، اسم مجلد التطبيق وعنوانه، وإضافة المفتاح العام للنشر في Cloudways.
- النطاق (OD-14) لاحقاً، ومزود الرسائل (OD-05) قبل فتح التجربة لمستخدمين حقيقيين.
