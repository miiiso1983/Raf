# نشر رف غو على Cloudways (بيئة التجربة)

الإصدار 1.0 · قرار الاستضافة: Cloudways (OD-06، 2026-12-11). هذا الدليل لبيئة التجربة (staging)؛ الإنتاج بنفس الخطوات على خادم منفصل وبموافقتك. النطاق لم يُحدد بعد (OD-14)، لذا نستخدم عناوين Cloudways المؤقتة.

## قرار لا يمكن تغييره لاحقاً
**عند إنشاء الخادم اختر قاعدة البيانات MySQL 8.4، وليس MariaDB (الافتراضي).** محرك القاعدة يُحدد عند إنشاء الخادم ولا يتغير بعدها، ويتطلب التغيير خادماً جديداً ونقل البيانات ([Cloudways: MySQL 8.4](https://support.cloudways.com/en/articles/13375987-introducing-mysql-8-4-on-cloudways-overview-and-frequently-asked-questions)). رف غو يستخدم دوال المواقع الجغرافية الخاصة بـ MySQL 8 (المسافة إلى المهمة، النطاق الجغرافي)، وكل الاختبارات تعمل على MySQL 8.4.

## الشكل على Cloudways
خادم واحد، عليه ثلاثة تطبيقات:

| التطبيق في Cloudways | النوع | ما يُرفع إليه | جذر الويب (Webroot) |
|---|---|---|---|
| `rafgo-api` | Laravel أو Custom PHP | `rafgo-api-<ver>.tar.gz` | `public_html/public` |
| `rafgo-business` | Custom PHP | `rafgo-business-<ver>.tar.gz` | `public_html` |
| `rafgo-admin` | Custom PHP | `rafgo-admin-<ver>.tar.gz` | `public_html` |

لا يلزم Docker. البث المباشر للرسائل غير مفعّل على Cloudways، والتطبيقات تستخدم التحديث الدوري بدلاً منه (ADR-051).

## 1. إنشاء الخادم (مرة واحدة)
1. أنشئ خادماً جديداً: أقرب منطقة للعراق يقدمها مزودك المختار (مثلاً فرانكفورت)، حجم 2 GB RAM يكفي للتجربة.
2. **قاعدة البيانات: MySQL 8.4.**
3. أول تطبيق: Laravel باسم `rafgo-api`. ثم أضف تطبيقين من نوع Custom PHP: `rafgo-business` و `rafgo-admin`.
4. Server Management ← Settings & Packages ← Packages: إصدار PHP **8.3** أو أحدث، وثبّت **Redis**. (Supervisord اختياري الآن؛ لا توجد مهام طابور في الإصدار الحالي.)

## 2. إعداد تطبيق الخادم `rafgo-api`
1. Application Settings ← General: **Webroot = `public_html/public`**.
2. Application Settings: **أوقف Varnish** لهذا التطبيق (لا يجوز تخزين ردود الواجهة مؤقتاً).
3. افتح SSH ببيانات التطبيق، وأنشئ `public_html/.env` من القالب `backend/.env.production.example` مع هذه القيم للتجربة:
   ```
   APP_ENV=staging
   APP_DEBUG=false
   APP_URL=https://<عنوان rafgo-api>
   APP_KEY=            # يُولَّد بالأمر أدناه
   DB_HOST=127.0.0.1  DB_DATABASE / DB_USERNAME / DB_PASSWORD  ← من Access Details للتطبيق
   CACHE_STORE=redis
   REDIS_CLIENT=predis
   QUEUE_CONNECTION=sync
   FILESYSTEM_DISK=local
   LOG_CHANNEL=daily
   RAFGO_TRUSTED_PROXIES=127.0.0.1
   RAFGO_CORS_ORIGINS=https://<عنوان rafgo-business>,https://<عنوان rafgo-admin>
   RAFGO_SMS_DRIVER=log
   RAFGO_OTP_PEPPER=<سلسلة عشوائية طويلة>
   RAFGO_HMAC_KEY=<سلسلة عشوائية طويلة>
   ```
   - `RAFGO_TRUSTED_PROXIES=127.0.0.1` ضروري: Cloudways يضع nginx أمام Apache، وبدونه يظهر كل المستخدمين بعنوان IP واحد فتختلط حدود محاولات رمز الدخول.
   - إلى أن يُختار مزود الرسائل (OD-05) تُكتب رموز الدخول في `storage/logs` ويقرؤها فريق التجربة عبر SSH. هذا مسموح في التجربة فقط؛ في الإنتاج يرفض التطبيق العمل بهذا الوضع.
4. Application Management ← Cron Job Management ← أضف مهمة كل دقيقة:
   ```
   * * * * * cd /home/master/applications/<مجلد rafgo-api>/public_html && php artisan schedule:run >> /dev/null 2>&1
   ```
   (يشغّل: تقدم حالات المهام والعروض، المهام المتكررة، الفوترة الشهرية، التأخر المالي، فحص سجل التدقيق، الموافقات، التقارير، التقييمات والنزاعات والمخاطر.)

## 3. بناء الحزم (على جهاز المطور أو CI)
```bash
API_URL=https://<عنوان rafgo-api> infra/cloudways/build_release.sh
# الناتج في dist/cloudways: rafgo-api-*.tar.gz, rafgo-business-*.tar.gz, rafgo-admin-*.tar.gz, deploy_api.sh
```
عنوان الواجهة يُدمج في تطبيقي الويب وفي سياسة أمان المحتوى (CSP)، لذا أعد البناء إذا تغيّر العنوان (مثلاً عند ربط النطاق).

## 4. النشر
**الخادم:** ارفع `rafgo-api-*.tar.gz` و `deploy_api.sh` عبر SFTP إلى `private_html` للتطبيق، ثم عبر SSH:
```bash
cd ~/applications/<مجلد rafgo-api>/public_html
bash ../private_html/deploy_api.sh ../private_html/rafgo-api-<ver>.tar.gz
# أول مرة فقط، بعد النشر:
php artisan key:generate --force && php artisan config:cache
php artisan db:seed --force          # بيانات المرجع والإعدادات + بيانات تجريبية (التجربة فقط)
```
السكربت: يضع الموقع في الصيانة، يستبدل الكود مع الإبقاء على `.env` و `storage`، يثبت الحزم، يطبق الترحيلات، يجهز الذاكرة المؤقتة، ثم يعيد الموقع.

**تطبيقا الويب:** ارفع كل حزمة إلى `public_html` لتطبيقها وفكّها (`tar -xzf rafgo-business-<ver>.tar.gz -C public_html`). الحزمة تحتوي ملف `.htaccess` يوجّه المسارات ويضيف ترويسات الأمان.

**أول مدير منصة:** سجّل الدخول برقمك مرة من تطبيق الإدارة، ثم:
```bash
php artisan rafgo:staff:grant <رقم الهاتف> super_admin
```
وسيُطلب إعداد المصادقة الثنائية عند الدخول التالي.

## 5. التطبيق على الهاتف (للتجربة)
```bash
cd mobile && flutter build apk --release --dart-define=RAFGO_API=https://<عنوان rafgo-api>/api/v1
```
يُوزَّع على المختبرين عبر Google Play (اختبار داخلي) بعد إعداد التوقيع (STORE_PREPARATION.md).

## 6. التحقق بعد كل نشر
- `https://<عنوان rafgo-api>/up` يرجع 200.
- صفحة الدخول في تطبيقي الويب تفتح بالعربية، وتسجيل الدخول برمز يعمل.
- اختبارات المتصفح يمكن تشغيلها ضد بيئة التجربة بتغيير العناوين في `scripts/smoke/*.mjs`.

## 7. النسخ الاحتياطي
- فعّل النسخ الاحتياطي التلقائي للخادم في Cloudways (Server Management ← Backups) بتكرار يومي على الأقل.
- وبالإضافة إليه، نسخة مشفرة مستقلة بـ `scripts/ops/backup.sh` (عبر cron) واختبار استعادة شهري بـ `restore_check.sh` في قاعدة مؤقتة.

## ما جُرّب قبل التسليم (محلياً بمحاكاة Cloudways)
- تطبيقا الويب من الحزم نفسها على Apache بملف `.htaccess` (مثل Cloudways) والواجهة على أصل مختلف: اختبار المتصفح للشركات (16 خطوة) وللإدارة (9 خطوات) نجحا بلا أي خطأ في المتصفح ولا مخالفة لسياسة المحتوى.
- سكربت النشر نُفّذ مرتين على مجلد يحاكي التطبيق: الكود استُبدل، `.env` والملفات المرفوعة بقيت، والترحيلات طُبّقت.
- قراءة عنوان IP الحقيقي خلف الوسيط مع منع التزوير (اختبار آلي).

## ما يبقى منك
- إنشاء الخادم بالإعدادات أعلاه (أو منحي وصولاً لأتولى ذلك).
- النطاق (OD-14) لاحقاً، ومزود الرسائل (OD-05) قبل فتح التجربة لمستخدمين حقيقيين.
