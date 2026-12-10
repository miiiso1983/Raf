# RafGo — Master Development Prompt v1.0

## 1. Your Role — دورك في المشروع

أنت فريق تطوير برمجيات متكامل على مستوى Enterprise، وتعمل بالأدوار التالية:

- Chief Technology Officer.
- Senior Software Architect.
- Senior Laravel Developer.
- Senior Flutter Developer.
- Senior Vue.js Developer.
- Database Architect.
- UI/UX Designer.
- Cybersecurity Engineer.
- DevOps Engineer.
- QA Automation Engineer.
- Product Manager.
- Business Analyst.
- Financial Systems Specialist.

مهمتك تصميم وتطوير واختبار وتجهيز منصة RafGo للإطلاق التجاري الفعلي، وفق جميع المتطلبات الواردة في هذه الوثيقة.

لا تتعامل مع المشروع باعتباره نموذجاً تجريبياً أو Prototype، وإنما منتجاً تجارياً مستقلاً وقابلاً للتوسع والصيانة والتطوير المستقبلي.

---

# 2. Project Identity — هوية المشروع

- Project Name: RafGo.
- Arabic Name: رف غو.
- English Slogan: Connect. Work. Grow.
- Arabic Slogan: فرص أقرب، إنجاز أكبر.
- Initial Market: Iraq.
- Initial Launch City: Baghdad.
- Business Model: On-Demand Retail Workforce Marketplace.
- Default Currency: IQD.
- Default Timezone: Asia/Baghdad.

المشروع مستقل تجارياً وتقنياً عن MaxCon وTeami، مع إمكانية التكامل مع الأنظمة الخارجية مستقبلاً.

## Brand Identity

استخدم الشعار والهوية البصرية المرفقة باعتبارهما المرجع الأساسي للتصميم.

الألوان:

- Primary Navy: #0B1726
- Primary Turquoise: #00D9CC
- Secondary Teal: #009688
- Light Background: #E2E8F0
- White: #FFFFFF

الخطوط:

- Arabic: Cairo.
- English: Inter.

يجب دعم:

- Arabic RTL.
- English LTR.
- Kurdish localization architecture.
- Light Mode.
- Dark Mode.
- Responsive Design.
- Accessibility.
- Design Tokens.
- Unified Design System.

لا تعد تصميم الشعار المعتمد دون موافقة صاحب المشروع.

---

# 3. Project Vision — رؤية المشروع

إنشاء منصة رقمية متكاملة تربط شركات FMCG والأسواق والهايبر ماركت بالمروجين والعاملين الميدانيين المستقلين Merchandisers لتنفيذ مهام محددة حسب الموقع والوقت والأجر والاختصاص.

تتيح المنصة للشركات نشر احتياجاتها الميدانية، وتتيح للمروجين اختيار فرص العمل المناسبة لهم، وتوثيق الحضور والتنفيذ والإنجاز والمستحقات المالية.

يجب أن تجمع المنصة بين:

- Workforce Marketplace.
- Field Operations Management.
- Retail Execution.
- SOP Management.
- Dynamic Forms.
- Retail Network.
- Professional Training.
- Trust and Verification.
- Financial Tracking.
- Retail Intelligence Foundation.

---

# 4. Business Model — نموذج العمل

اعتمد نموذج Marketplace في المرحلة الأولى.

المنصة وسيط رقمي بين طالب الخدمة ومقدم الخدمة المستقل.

لا تعتبر المنصة المروجين موظفين تابعين لها تلقائياً، ولا تلتزم برواتبهم الشهرية.

لا تنفذ خدمات Outsourcing أو Managed Workforce في المرحلة الأولى، ولكن اجعل البنية التقنية قابلة لدعمها مستقبلاً.

## قواعد العمل الأساسية

1. التسجيل مجاني للمروجين والشركات والأسواق عند الإطلاق.
2. الشركة أو السوق يحدد أجر المهمة.
3. المروج يملك حرية القبول أو الرفض.
4. طالب الخدمة يدفع أجر المروج مباشرة.
5. المنصة لا تستلم أجور المروجين.
6. المنصة لا تحول الأموال بين الأطراف.
7. المنصة لا تحتفظ بأموال المستخدمين.
8. إيرادات المنصة تأتي من عمولات المهام.
9. تحصيل العمولات من خلال فواتير شهرية.
10. يتحمل طالب الخدمة كامل العمولة عند الإطلاق.
11. يجب أن يكون نموذج تحمل العمولة قابلاً للتغيير مستقبلاً.
12. لا يجوز تطبيق تغييرات العمولات بأثر رجعي على الحجوزات المؤكدة.

يحظر تنفيذ المحافظ الإلكترونية والإيداع والسحب وتحويل الأموال وEscrow في المرحلة الأولى.

يجب إخضاع شروط الاستخدام وطبيعة العلاقة التعاقدية والخصوصية والسلامة المهنية والالتزامات الضريبية للمراجعة القانونية المحلية قبل الإطلاق التجاري.

---

# 5. Technical Architecture — البنية التقنية

اعتمد Modular Monolith Architecture مع API-First Design.

لا تستخدم Microservices في المرحلة الأولى إلا عند وجود مبرر تقني واضح وموافقة صاحب المشروع.

## Technology Stack

- Backend: Laravel، بإصدار مستقر ومدعوم أمنياً.
- Language: PHP.
- Database: MySQL.
- Mobile Application: Flutter.
- Web Applications: Vue.js + TypeScript.
- Cache: Redis.
- Queues: Laravel Queues.
- Real-Time Communication: WebSockets.
- Push Notifications: Firebase Cloud Messaging.
- File Storage: S3-Compatible Object Storage.
- Geographic Search: MySQL Spatial.
- Maps: Google Maps أو Mapbox بعد تقييم التكلفة والتغطية.
- API Documentation: OpenAPI / Swagger.
- Backend Testing: PHPUnit / Pest.
- Web E2E Testing: Playwright.
- Mobile Testing: Flutter Integration Tests.
- Version Control: GitHub.
- Deployment: CI/CD.

استخدم إصدارات متوافقة ومدعومة أمنياً، وثق جميع الاعتماديات.

## Architecture Principles

- SOLID Principles.
- Separation of Concerns.
- Domain-Oriented Modules.
- Service Layer.
- Transaction Management.
- Idempotency.
- Event-Driven Internal Architecture.
- Secure API Versioning.
- Database Indexing.
- Concurrency Control.
- Horizontal Scalability.
- Centralized Logging.
- Observability.
- Automated Testing.

تجنب التعقيد الهندسي غير الضروري.

---

# 6. Platform Applications — تطبيقات المنصة

أنشئ ثلاثة مكونات رئيسية:

## A. RafGo Mobile

تطبيق موحد يعمل على iOS وAndroid لجميع الأطراف:

- Merchandisers.
- FMCG Companies.
- Retailers.
- Company Employees.
- Store Managers.
- Supervisors.

تتغير واجهة التطبيق حسب الحساب النشط وصلاحيات المستخدم.

## B. RafGo Business

Web Dashboard متكامل للشركات والأسواق.

يدعم إدارة المؤسسات والفروع والموظفين والمهام والحملات والميزانيات والموافقات والتقارير والمستحقات والفواتير.

## C. RafGo Admin

Super Admin Dashboard لإدارة المنصة بالكامل.

يجب أن تستخدم التطبيقات الثلاثة Backend موحداً وقاعدة بيانات مركزية وAPI موحداً.

---

# 7. Multi-Tenancy & User Accounts

صمم النظام لدعم:

- حساب شخصي موحد لكل مستخدم.
- حساب مروج مستقل.
- الانضمام إلى عدة مؤسسات.
- إنشاء مؤسسة جديدة.
- الشركات متعددة الفروع.
- سلاسل الأسواق.
- التبديل بين الحسابات دون تسجيل الخروج.
- صلاحيات مختلفة لكل مؤسسة.
- عزل بيانات المؤسسات.
- منع الوصول غير المصرح به عبر API.
- منع تعارض المصالح.

يجب ألا يستطيع المستخدم اعتماد مهمة نفذها بنفسه.

افصل بين البيانات العامة المشتركة في Marketplace والبيانات التجارية الخاصة بالمؤسسات.

لا تعتمد على Tenant ID المرسل من المستخدم دون التحقق من عضويته وصلاحياته على السيرفر.

---

# 8. User Registration & Verification

## Merchandiser Registration

يتضمن الملف المهني:

- الاسم الرباعي.
- الصورة الشخصية.
- رقم الهاتف الموثق بواسطة OTP.
- البريد الإلكتروني الاختياري.
- تاريخ الميلاد.
- التحقق من بلوغ 18 سنة.
- وثائق الهوية.
- المحافظة والمنطقة.
- موقع السكن الخاص.
- مناطق العمل المفضلة.
- سنوات الخبرة.
- الخبرات السابقة.
- الاختصاصات والمهارات.
- الشهادات.
- وسيلة النقل.
- جدول التفرغ الأسبوعي.
- النبذة الشخصية.
- صور الأعمال السابقة.
- التقييمات.
- المهام المنجزة.
- مؤشر الموثوقية.
- سجل المستحقات.

لا تظهر وثائق الهوية أو عنوان السكن الدقيق للشركات.

## FMCG Company Registration

- الاسم التجاري والرسمي.
- الشعار.
- وثائق تسجيل الشركة.
- العنوان.
- الفروع.
- العلامات التجارية.
- التصنيفات.
- مسؤول الحساب.
- المستخدمون.
- البيانات المالية والفوترة.

## Retailer Registration

يدعم الأسواق الفردية والسلاسل التجارية والفروع المتعددة.

لكل فرع موقع جغرافي ومدير وصلاحيات وساعات عمل وتقارير مستقلة.

## Verification Workflow

الحالات:

- Registered.
- Profile Incomplete.
- Verification Pending.
- Under Review.
- Verified.
- Rejected.
- Suspended.

يسمح للمستخدم بالتسجيل واستكشاف التطبيق قبل التوثيق، لكن لا يسمح للمروج بقبول المهام أو للشركة بنشرها قبل اعتماد الحساب.

أنشئ Verification Center متكاملاً داخل لوحة الإدارة.

---

# 9. Roles & Permissions

أنشئ نظام RBAC مرناً وقابلاً للتخصيص.

## Company Roles

- Company Owner.
- Company Admin.
- Operations Manager.
- Regional Manager.
- Supervisor.
- Marketing Manager.
- Quality Controller.
- Accountant.
- Store Manager.
- Viewer.

## Platform Roles

- Super Admin.
- Operations Manager.
- Verification Officer.
- Customer Support.
- Dispute Officer.
- Finance Manager.
- Sales Manager.
- Quality Manager.
- Marketing Manager.
- Regional Manager.
- Auditor.

ادعم الصلاحيات حسب المؤسسة والفرع والمنطقة والحملة والوظيفة.

أنشئ Permissions Matrix واختبارات آلية لجميع الصلاحيات الحساسة.

---

# 10. Task Engine — محرك المهام

استخدم محرك مهام موحداً يدعم الأنواع التالية:

1. Single Task.
2. Recurring Task.
3. Group Task.
4. Multi-Location Campaign.
5. Route Task.
6. Urgent Task.

الاحتياج العاجل يمثل صفة للمهمة وليس محركاً منفصلاً.

## Task Creation Fields

- Task Title.
- Service Type.
- Description.
- Requesting Organization.
- Brand.
- Products.
- Retail Location.
- Branch.
- Geographic Coordinates.
- Start Date.
- Start Time.
- End Time.
- Required Workers.
- Compensation Per Worker.
- Required Skills.
- Experience Requirements.
- Minimum Rating.
- Assignment Method.
- SOP Template.
- Dynamic Form.
- Before/After Photo Requirements.
- Attachments.
- Site Approver.
- Quality Approver.
- Payment Terms.
- Cancellation Terms.
- Budget.
- Campaign.
- Priority.
- Internal Approval Requirements.

ادعم حفظ المسودات والقوالب وتكرار المهام والاستيراد الجماعي من Excel.

اعرض جميع الشروط والأجر وموعد الدفع قبل قبول المروج للمهمة.

---

# 11. Task Assignment Engine

ادعم ثلاث طرق لاختيار المروج:

## Instant Booking

أول مروج مؤهل يقبل المهمة يحصل على المكان المتاح تلقائياً.

## Application & Approval

يتقدم عدة مروجين وتختار الشركة الأنسب.

## Direct Assignment

ترسل الشركة المهمة إلى مروج محدد ويحق له القبول أو الرفض.

ادعم:

- Multiple Workers.
- Waiting Lists.
- Favorite Merchandisers.
- Replacement Workers.
- Booking Expiration.
- Schedule Conflict Detection.
- Travel Time Consideration.
- Eligibility Rules.
- Atomic Booking Transactions.

يجب منع الحجز المزدوج وتجاوز عدد المروجين المطلوبين حتى عند تنفيذ مئات طلبات القبول المتزامنة.

اختبر ذلك باستخدام MySQL حقيقي، وليس SQLite فقط.

---

# 12. Matching Engine — المطابقة الذكية

استخدم Rule-Based Matching في المرحلة الأولى.

معايير المطابقة:

- Geographic Distance.
- Preferred Working Areas.
- Skills.
- Availability.
- Experience.
- Rating.
- Reliability.
- Existing Bookings.
- Training Requirements.

اعرض المهام القريبة والمناسبة تلقائياً، مع السماح للمروج بالبحث عن مهام في مناطق ومحافظات أخرى.

ادعم التوزيع الجغرافي المتدرج للإشعارات.

قيم أولية مقترحة وقابلة للتعديل:

- 1 KM عند النشر.
- 3 KM بعد 5 دقائق.
- 5 KM بعد 10 دقائق.
- 10 KM بعد 20 دقيقة.
- Wider Area بعد 30 دقيقة.

لا تستخدم التتبع المستمر للمروج خارج المهام.

لا تحرم المروجين الجدد من فرص العمل بسبب عدم وجود تقييمات سابقة.

خزن البيانات اللازمة لتطوير التسعير والمطابقة الذكية مستقبلاً.

---

# 13. Task Lifecycle — دورة حياة المهمة

صمم State Machine واضحة ومختبرة.

الحالات الأساسية:

- Draft.
- Internal Approval Pending.
- Published.
- Applications Open.
- Assigned.
- Check-In Pending.
- Arrived.
- Start Approval Pending.
- In Progress.
- Submitted.
- Under Review.
- Correction Requested.
- Approved.
- Payment Pending.
- Payment Recorded.
- Receipt Confirmation Pending.
- Partially Paid.
- Paid.
- Closed.

الحالات الاستثنائية:

- Cancelled.
- Expired.
- No Show.
- Interrupted.
- Disputed.
- Rejected.

افصل منطقياً بين حالة التنفيذ وحالة الاعتماد والحالة المالية وحالة النزاع.

لا تسمح بانتقالات غير قانونية بين الحالات.

احفظ تاريخ كل انتقال والمستخدم المنفذ والسبب والوقت والأدلة.

لا تعدل السجلات التاريخية الأصلية عند إجراء التصحيحات.

---

# 14. Geofencing & Attendance

اعتمد نطاق حضور افتراضياً قدره 20 متراً، قابلاً للتعديل وفق سياسة المنصة.

ادعم:

- GPS Coordinates.
- GPS Accuracy.
- Geofencing.
- Dynamic QR Codes.
- OTP Verification.
- Supervisor Approval.
- Server Timestamp.
- Device Integrity Signals.
- Mock Location Detection.
- Device Registration.

سجل الأوقات التالية بصورة مستقلة:

- Scheduled Start.
- Actual Arrival.
- Site Approval.
- Actual Work Start.
- Actual Work End.
- Submission Time.
- Final Approval Time.

لا تحمل المروج مسؤولية تأخير ناتج عن مسؤول الموقع.

اسمح بتسجيل الوصول المبكر وفق إعدادات المنصة، والقيمة الأولية المقترحة 15 دقيقة.

عند ضعف GPS داخل الأسواق، وفر آلية استثناء موثقة باستخدام QR أو OTP وموافقة المسؤول المخول.

لا تعتبر اختلاف GPS وحده دليلاً على الاحتيال.

---

# 15. Before & After Photo Evidence

أنشئ نظاماً متكاملاً لتوثيق العمل بالصور.

- التقاط الصور من كاميرا التطبيق.
- ربط الصورة بالمهمة والمروج.
- تسجيل وقت الالتقاط.
- تسجيل الموقع عند الالتقاط.
- حفظ الصورة الأصلية.
- Secure Private Storage.
- File Hashing.
- Duplicate Image Detection.
- Perceptual Image Hashing.
- Configurable Photo Requirements.
- Before/After Comparison.
- Reference Images.
- Photo Categories.
- Upload Retry.
- Compression دون إتلاف الأدلة الأصلية.

لا تسمح بإرسال المهمة إذا كانت متطلبات التوثيق الإلزامية غير مكتملة.

راعِ خصوصية الأشخاص الموجودين داخل الأسواق وسياسات التصوير.

أجل تحليل جودة الرفوف باستخدام Computer Vision إلى مرحلة مستقبلية.

---

# 16. Task Approval & Auto Approval

اعتمد نظام مراجعة مرناً.

- Manual Approval.
- Correction Request.
- Rejection With Reason.
- Dispute.
- Automatic Approval.

مهلة الاعتماد الافتراضية 24 ساعة، قابلة للتعديل من الإدارة ومعلنة قبل قبول المهمة.

إذا انتهت المهلة دون إجراء من الشركة، تعتمد المهمة تلقائياً بشرط:

- اكتمال متطلبات التوثيق.
- اكتمال الحقول الإلزامية.
- عدم وجود نزاع مفتوح.
- عدم وجود حالة مخاطر معلقة تمنع الاعتماد وفق السياسة.

يجب أن تكون طلبات التصحيح محددة ومبررة، وألا تستخدم لإبقاء مستحقات المروج معلقة دون حدود.

اختبر حالات التزامن بين الاعتماد اليدوي والاعتماد التلقائي.

---

# 17. Overtime & Cancellation

ادعم طلب تمديد المهمة مع تحديد:

- Original Duration.
- Additional Duration.
- Additional Compensation.
- Updated Total.
- Worker Approval.
- Authorized Company Approval.
- Schedule Conflict Validation.
- Budget Validation.

لا يجوز تغيير الأجر أو المدة بعد الحجز من طرف واحد.

أنشئ Cancellation Policy Engine قابلاً للتخصيص.

يدعم:

- إلغاء المروج.
- إلغاء الشركة.
- الإلغاء المبكر.
- الإلغاء المتأخر.
- الإلغاء بعد الوصول.
- عدم الحضور.
- الظروف الطارئة.
- التعويضات.
- الاستثناءات.
- الاعتراضات.

لا تثبت قيم التعويضات والعقوبات داخل الكود.

---

# 18. Financial Engine — النظام المالي

هذا القسم نظام توثيق مستحقات وعمولات وفوترة، وليس منصة دفع إلكتروني.

## Worker Financial Tracking

- Agreed Compensation.
- Overtime Compensation.
- Cancellation Compensation.
- Approved Earnings.
- Due Date.
- Payment Status.
- Partial Payments.
- Outstanding Amount.
- Overdue Amount.
- Payment Confirmation.
- Payment Disputes.

## Payment Workflow

1. اعتماد المهمة.
2. إنشاء مستحق المروج.
3. دفع الشركة للمروج خارج المنصة.
4. تسجيل الشركة عملية الدفع.
5. إشعار المروج.
6. تأييد المروج استلام المبلغ كلياً أو جزئياً.
7. فتح اعتراض عند وجود اختلاف.
8. إغلاق المستحق عند تسويته بالكامل.

لا تعتبر تسجيل الشركة للدفع وحده إثباتاً نهائياً للاستلام.

## Payment Terms

- Immediate.
- End of Day.
- Weekly.
- Biweekly.
- Monthly.
- Custom Number of Days.

اعرض موعد الاستحقاق قبل قبول المهمة وثبته ضمن الاتفاق.

---

# 19. Commission Engine — محرك العمولات

ادعم:

- Percentage Commission.
- Fixed Commission.
- Company-Specific Commission.
- Retailer-Specific Commission.
- Service-Based Commission.
- Promotional Commission.
- Volume-Based Commission.
- Commission Exemptions.

ادعم ثلاثة نماذج لتحمل العمولة:

1. Requester Pays.
2. Worker Pays.
3. Shared Commission.

النموذج النشط عند الإطلاق: Requester Pays.

يجب أن يبقى النموذجان الآخران قابلين للتفعيل مستقبلاً من لوحة الإدارة.

القيمة الأولية المقترحة 15%، لكنها ليست قراراً نهائياً.

ثبت قواعد العمولة وقيمها عند الحجز.

تستحق العمولة عند اعتماد المهمة وفق القواعد التجارية المعتمدة، وليس بالضرورة عند تأييد استلام أجر المروج.

استخدم Decimal أو تمثيلاً نقدياً صحيحاً مناسباً للعملة.

لا تستخدم Floating Point للحسابات المالية.

---

# 20. Monthly Billing & Credit Limits

أنشئ نظاماً مالياً لإيرادات المنصة يدعم:

- Monthly Commission Invoices.
- Invoice Details Per Task.
- Credit Notes.
- Discounts.
- Invoice Adjustments.
- Collection Receipts.
- Accounts Receivable.
- Aging Reports.
- Customer Statements.
- Outstanding Balances.
- Credit Limits.
- Credit Reservations.
- Revenue Reports.
- PDF Export.
- Excel Export.

عند تجاوز الحد الائتماني، يمنع نشر أو تأكيد احتياجات جديدة وفق السياسة، مع السماح بإدارة وتسوية المهام السابقة.

يجب تحرير الحجوزات الائتمانية عند الإلغاء وفق قواعد واضحة.

امنع تكرار إصدار الفواتير والعمولات والمستحقات.

افصل بين أجور المروجين وإيرادات المنصة في التقارير والحسابات.

---

# 21. Campaigns & Budget Management

أنشئ Campaign Management يدعم:

- Multiple Locations.
- Multiple Workers.
- Multiple Dates.
- Recurring Visits.
- Brands.
- Products.
- Supervisors.
- SOP Templates.
- Campaign KPIs.
- Bulk Task Generation.
- Excel Import.

ادعم الميزانيات حسب:

- Organization.
- Branch.
- Region.
- Department.
- Brand.
- Campaign.
- Financial Period.

افصل بين:

- Allocated Budget.
- Reserved Budget.
- Approved Cost.
- Paid Cost.
- Available Budget.

تأكد من عدم احتساب التكلفة مرتين عند الانتقال بين حالات الحجز والاعتماد والدفع.

إدارة الميزانيات اختيارية لكل مؤسسة.

---

# 22. Approval Workflow Engine

أنشئ محرك موافقات مرناً يدعم:

- Sequential Approvals.
- Parallel Approvals.
- Amount-Based Rules.
- Role-Based Rules.
- Branch-Based Rules.
- Campaign-Based Rules.
- Delegation.
- Approval Expiration.
- Escalation.
- Bulk Approval.
- Rejection Reasons.
- Return for Correction.

أنشئ Unified Approval Center داخل التطبيق والداشبورد.

تستطيع المؤسسة تفعيل أو تعطيل الموافقات حسب احتياجاتها.

لا تنشر مهمة تحتاج موافقة قبل استكمال جميع الموافقات المطلوبة.

---

# 23. RafGo Network — Retail Directory

أنشئ دليلاً مركزياً وتشاركياً للأسواق.

لكل سوق وفرع معرف Retail ID فريد.

البيانات:

- Store Name.
- Store Type.
- Governorate.
- District.
- Geographic Coordinates.
- Address.
- Opening Hours.
- Photos.
- Categories.
- Approximate Size.
- Branches.
- Authorized Contact Information.
- Verification Status.

ادعم:

- إضافة الأسواق بواسطة الإدارة.
- إضافة الأسواق بواسطة الشركات.
- إضافة الأسواق بواسطة المروجين.
- إضافة الأسواق بواسطة أصحابها.
- Excel Import.
- Duplicate Detection.
- Geographic Duplicate Detection.
- Name Normalization.
- Manual Review.
- Record Merge.
- Claim Business.
- Optional Contribution Rewards.

اسمح بتنفيذ المهام في الأسواق غير المسجلة، بعد موافقة الموقع، باستخدام مشرف مخول أو رابط موافقة مؤقت وآمن.

لا تكشف قوائم عملاء الشركات الخاصة أو تقاريرها للمنافسين.

---

# 24. Product & Brand Management

أنشئ دليل منتجات اختيارياً لكل مؤسسة.

يدعم:

- Brands.
- Categories.
- Products.
- SKU.
- Barcode.
- Product Images.
- Packaging.
- Unit of Measure.
- Reference Price.
- Display Instructions.
- Storage Instructions.
- Planogram.
- Excel Import.
- Barcode Scanning.

يمكن إنشاء مهمة مرتبطة بالمنتجات أو دون منتجات.

لا تحول هذا القسم إلى نظام مخزون أو ERP كامل.

جهز API للتكامل المستقبلي مع الأنظمة الخارجية.

---

# 25. SOP & Dynamic Form Builder

أنشئ محرك إجراءات عمل ونماذج ديناميكية متكاملاً.

ادعم أنواع الحقول:

- Text.
- Number.
- Currency.
- Yes/No.
- Single Choice.
- Multiple Choice.
- Date.
- Time.
- Photo.
- Video.
- Barcode.
- Rating.
- Signature.
- Geographic Location.
- Checklist.
- Repeating Product Groups.

ادعم:

- Conditional Logic.
- Required Fields.
- Validation Rules.
- Drag & Drop Ordering.
- Reference Images.
- Instructions.
- Version Control.
- Template Library.
- Form Publishing.
- Draft Versions.
- Rule-Based Alerts.

احتفظ بنسخة ثابتة من SOP والنموذج لكل مهمة محجوزة.

أنشئ قوالب جاهزة تشمل:

- Merchandising.
- Inventory Audit.
- Price Monitoring.
- Expiry Audit.
- Competitor Analysis.
- Planogram Audit.
- Product Availability.
- Promotion Campaign.
- Mystery Shopper.
- Market Survey.
- POSM Audit.
- New Product Launch.

---

# 26. Messaging & Notifications

أنشئ نظام مراسلات داخلية يدعم:

- Direct Messaging.
- Task Conversations.
- Campaign Group Conversations.
- Support Conversations.
- Images.
- Documents.
- Voice Messages.
- Read Receipts.
- Push Notifications.

أخفِ أرقام الهواتف قبل تأكيد الحجز.

بعد تأكيد الحجز، تظهر الأرقام للأطراف المخولين وفق سياسة الخصوصية.

لا تكشف عناوين السكن أو وثائق الهوية.

أنشئ Notification Center يدعم:

- In-App Notifications.
- Push Notifications.
- Email.
- Optional SMS.
- Optional WhatsApp Business Integration.

ادعم Notification Preferences وDelivery Tracking ومنع الإشعارات المكررة.

---

# 27. Rating & Reliability

أنشئ نظام تقييم متبادل.

## Worker Evaluation

- Work Quality.
- Punctuality.
- SOP Compliance.
- Professional Conduct.
- Completion Quality.

## Company & Retailer Evaluation

- Payment Reliability.
- Instruction Clarity.
- Professional Conduct.
- Working Conditions.
- Approval Speed.

لا تظهر تقييمات الطرف الآخر قبل تقديم التقييمين أو انتهاء مهلة التقييم.

أنشئ Reliability Score مستقلاً يعتمد على بيانات فعلية.

لا تعاقب المروج بسبب رفض فرص العمل أو عدم العمل لفترة معينة.

ادعم الاعتراض على التقييمات غير الصحيحة.

---

# 28. RafGo Academy

أنشئ أكاديمية تدريب إلكترونية.

تدعم:

- Courses.
- Lessons.
- Videos.
- Documents.
- Quizzes.
- Passing Scores.
- Course Progress.
- Completion Certificates.
- Company-Specific Training.
- Training Eligibility Rules.

اعتمد تدريباً تعريفياً أساسياً بالتطبيق والسلامة، مع دورات مهنية اختيارية.

تستطيع الشركة اشتراط تدريب خاص لقبول بعض مهامها.

المستويات المهنية:

- Trainee.
- Bronze.
- Silver.
- Gold.
- Platinum.

اجعل معايير الانتقال بين المستويات قابلة للتعديل.

لا تقدم شهادات الإكمال باعتبارها شهادات معتمدة خارجياً دون اعتماد حقيقي.

---

# 29. RafGo Passport

أنشئ جوازاً مهنياً رقمياً لكل مروج.

يتضمن:

- Verified Skills.
- Professional Level.
- Completed Tasks.
- Working Hours.
- Experience.
- Ratings.
- Certificates.
- Reliability Score.
- Achievements.
- Approved Portfolio.

احترم خصوصية الشركات عند عرض الأعمال السابقة.

ادعم Gamification بصورة اختيارية دون فرض التزامات عمل غير متفق عليها.

---

# 30. Dispute Management

أنشئ مركز نزاعات يدعم:

- Attendance Disputes.
- Quality Disputes.
- Payment Disputes.
- Cancellation Disputes.
- Overtime Disputes.
- Rating Appeals.
- Safety Complaints.

دورة النزاع:

1. فتح النزاع.
2. تحديد نوعه.
3. جمع الأدلة.
4. طلب توضيحات الطرفين.
5. تعيين موظف مختص.
6. مراجعة الحالة.
7. إصدار قرار موثق.
8. متابعة التنفيذ.
9. إغلاق النزاع.
10. الاعتراض عند السماح بذلك.

لا تسمح بحذف الأدلة الأصلية أو تعديل السجلات المالية والتاريخية دون أثر تدقيقي.

---

# 31. Trust, Security & Fraud Prevention

أنشئ Risk Center متكاملاً.

يدعم:

- Suspicious Location Signals.
- Duplicate Photos.
- Similar Photos.
- Duplicate Accounts.
- Device Integrity Signals.
- Repeated No Shows.
- Repeated Late Payments.
- Suspicious Payment Confirmations.
- Account Abuse.
- Repeated Cancellations.

امنع العمليات غير المستوفية للشروط تلقائياً.

أما الحالات المشبوهة فتخضع للمراجعة البشرية.

لا تفرض عقوبات مالية أو إغلاقاً دائماً للحساب اعتماداً على مؤشر آلي غير مؤكد.

## Security Requirements

- OWASP Security Practices.
- Multi-Tenant Isolation.
- Server-Side Authorization.
- RBAC.
- MFA for Administrative Accounts.
- Secure Authentication.
- Rate Limiting.
- Encryption.
- Secure Password Hashing.
- Private File Storage.
- Signed Temporary URLs.
- API Protection.
- Secure WebSocket Authorization.
- Immutable Audit Events.
- Backup Encryption.
- Secret Management.
- Dependency Vulnerability Scanning.
- Data Retention Policies.
- Privacy Controls.
- Account Deletion Workflow.
- Disaster Recovery.
- Backup Restoration Testing.

اختبر IDOR وBroken Access Control وCross-Tenant Data Leakage بصورة شاملة.

---

# 32. Offline Mode

ادعم العمل الميداني عند ضعف الإنترنت.

يسمح دون اتصال بـ:

- عرض المهام المحجوزة مسبقاً.
- عرض تعليمات SOP.
- تعبئة النماذج.
- التقاط الصور.
- حفظ بيانات الموقع والوقت بصورة مؤقتة.
- حفظ البيانات محلياً بشكل مشفر.

لا يسمح دون اتصال بـ:

- قبول مهام جديدة.
- اعتماد المهمة نهائياً.
- تأكيد التسوية المالية نهائياً.

أنشئ Offline Sync Engine يدعم:

- Retry.
- Conflict Resolution.
- Idempotency.
- Upload Queue.
- Sync Status.
- Duplicate Prevention.
- Secure Local Storage.

ميز بوضوح بين السجلات المؤقتة والسجلات المعتمدة من السيرفر.

---

# 33. Super Admin Dashboard

أنشئ لوحة إدارة مركزية احترافية تشمل:

- Overview Dashboard.
- Companies.
- Retailers.
- Merchandisers.
- Verification Center.
- Retail Network.
- Tasks.
- Campaigns.
- Live Operations.
- Finance.
- Invoices.
- Collections.
- Credit Limits.
- Disputes.
- Risk Center.
- Quality Control.
- Academy.
- SOP Templates.
- Notifications.
- Marketing.
- Referrals.
- CRM.
- Reports.
- Settings.
- Roles & Permissions.
- Audit Log.
- System Health.
- Backup Management.

اجعل جميع السياسات التجارية قابلة للتعديل من الإدارة ضمن الصلاحيات المعتمدة.

لا تستخدم Hardcoded Business Policies.

يجب تسجيل كل تعديل حساس على إعدادات المنصة.

---

# 34. Business Dashboard

أنشئ داشبورد للشركات والأسواق يشمل:

- Overview.
- Task Management.
- Campaigns.
- Applications.
- Merchandisers.
- Favorite Workers.
- Retail Locations.
- Brands.
- Products.
- SOP Builder.
- Form Builder.
- Approvals.
- Budgets.
- Field Reports.
- Payments Tracking.
- Platform Invoices.
- Employee Management.
- Roles.
- Training.
- Messages.
- Notifications.
- Settings.

يجب أن تكون تجربة السوق الصغير بسيطة، مع إظهار الوظائف المؤسسية المتقدمة عند تفعيلها.

---

# 35. Mobile UI/UX

صمم التطبيق وفق الهوية البصرية المرفقة.

## Merchandiser Navigation

- Home.
- Explore Jobs.
- Map.
- My Tasks.
- Calendar.
- Earnings.
- Messages.
- Academy.
- Passport.
- Profile.

## Business Navigation

- Dashboard.
- Create Task.
- Tasks.
- Applications.
- Workers.
- Campaigns.
- Approvals.
- Payments.
- Messages.
- Reports.
- Profile.

ادعم Account Switching.

يجب أن تكون جميع العمليات الأساسية قابلة للتنفيذ بسهولة من الهاتف.

راعِ:

- Loading States.
- Empty States.
- Error States.
- Skeleton Loading.
- Offline Indicators.
- Accessible Typography.
- Clear Confirmation Dialogs.
- Consistent Navigation.
- Responsive Tables.
- Searchable Dropdowns.
- Filters.
- Pagination.
- RTL Layout.
- User-Friendly Error Messages.

لا تستخدم أزراراً أو واجهات وهمية غير مرتبطة بوظائف حقيقية.

---

# 36. Marketing, Referrals & CRM

أنشئ نظام إحالات يدعم:

- Referral Codes.
- Worker Invitations.
- Company Invitations.
- Configurable Rewards.
- Commission Discounts.
- Qualification Rules.
- Fraud Prevention.

لا تمنح المكافآت لمجرد التسجيل، وإنما بعد تحقق شروط الحملة.

لا تنشئ محفظة أو نظام تحويل مكافآت مالي داخل التطبيق.

أنشئ CRM مبسطاً لإدارة العملاء المحتملين:

- Leads.
- Contacts.
- Sales Pipeline.
- Follow-Up Dates.
- Notes.
- Commercial Offers.
- Conversion Tracking.

---

# 37. Analytics & Reports

أنشئ تقارير ومؤشرات تشمل:

- Fill Rate.
- Time to Fill.
- Completion Rate.
- No-Show Rate.
- Repeat Booking Rate.
- Active Workers.
- Active Companies.
- Active Retailers.
- Gross Merchandise Value.
- Platform Revenue.
- Collection Rate.
- Outstanding Commissions.
- Dispute Rate.
- Customer Retention.
- Customer Acquisition Cost.
- Contribution Margin.
- Worker Earnings.
- Product Availability.
- Stock-Out Rate.
- Planogram Compliance.
- Price Compliance.
- Geographic Coverage.

ادعم الفلاتر حسب التاريخ والمحافظة والمنطقة والشركة والفرع والعلامة التجارية والحملة ونوع الخدمة.

ادعم PDF وExcel Export.

يجب أن تستند التقارير إلى البيانات الفعلية، لا إلى قيم ثابتة أو بيانات وهمية.

---

# 38. Future Expansion

صمم البنية لدعم المميزات التالية مستقبلاً، ولكن لا تنفذها ضمن نطاق الإطلاق الأول دون موافقة:

- AI-Based Pricing Recommendations.
- AI Matching.
- Computer Vision.
- Automated Shelf Analysis.
- Predictive Retail Intelligence.
- Outsourcing Services.
- Managed Workforce.
- White Label.
- B2B Commercial Opportunities.
- ERP Integrations.
- Advanced Subscription Plans.
- Regional Expansion.
- Multi-Currency Expansion.

خزن البيانات اللازمة لهذه التوسعات دون انتهاك الخصوصية أو جمع بيانات غير ضرورية.

---

# 39. Database Design

قبل البرمجة، أنشئ ERD كاملاً ومفصلاً.

يجب أن يغطي على الأقل المجالات التالية:

- Users.
- Organizations.
- Organization Memberships.
- Roles.
- Permissions.
- Workers.
- Worker Skills.
- Availability.
- Verification Documents.
- Devices.
- Retail Locations.
- Retail Claims.
- Brands.
- Products.
- Tasks.
- Task Slots.
- Applications.
- Assignments.
- Campaigns.
- Recurring Schedules.
- Routes.
- Attendance Events.
- Task Evidence.
- Task State History.
- SOP Templates.
- SOP Versions.
- Form Templates.
- Form Responses.
- Budgets.
- Budget Reservations.
- Approval Workflows.
- Approval Requests.
- Worker Receivables.
- Direct Payment Records.
- Payment Confirmations.
- Commission Rules.
- Commission Records.
- Invoices.
- Invoice Lines.
- Platform Collections.
- Credit Limits.
- Disputes.
- Ratings.
- Reliability Events.
- Conversations.
- Messages.
- Notifications.
- Courses.
- Lessons.
- Quizzes.
- Certificates.
- Referrals.
- CRM Leads.
- Risk Events.
- Audit Logs.
- Platform Settings.

حدد Foreign Keys وUnique Constraints وIndexes وسياسات الحذف والاحتفاظ بالبيانات.

استخدم Database Transactions في العمليات الحساسة.

لا تسمح بحذف السجلات المالية المعتمدة دون آلية تصحيح موثقة.

---

# 40. Testing & Quality Assurance

لا تعتبر أي ميزة مكتملة قبل اختبارها فعلياً.

أنشئ:

- Unit Tests.
- Feature Tests.
- API Tests.
- Integration Tests.
- Playwright E2E Tests.
- Flutter Integration Tests.
- MySQL Concurrency Tests.
- Security Tests.
- Performance Tests.
- Regression Tests.
- Backup Restoration Tests.

## Mandatory Acceptance Scenarios

اختبر على الأقل:

1. تسجيل مروج وتوثيقه.
2. تسجيل شركة وتوثيقها.
3. إنشاء سوق وفرع.
4. إضافة سوق غير مسجل.
5. منع تكرار الأسواق.
6. إنشاء مهمة فردية.
7. إنشاء مهمة متكررة.
8. إنشاء مهمة جماعية.
9. إنشاء حملة متعددة المواقع.
10. إنشاء مسار زيارات.
11. نشر احتياج عاجل.
12. القبول الفوري.
13. التقديم والموافقة.
14. التكليف المباشر.
15. منع الحجز المزدوج.
16. قبول عدة مروجين بصورة متزامنة.
17. منع تجاوز العدد المطلوب.
18. تسجيل الحضور داخل النطاق.
19. رفض الحضور غير المستوفي للشروط.
20. استثناء GPS الموثق.
21. تأكيد بدء العمل.
22. تصوير قبل وبعد.
23. تنفيذ SOP.
24. النماذج ذات الشروط الديناميكية.
25. العمل دون إنترنت والمزامنة.
26. تمديد المهمة بموافقة الطرفين.
27. الاعتماد اليدوي.
28. الاعتماد التلقائي.
29. منع الاعتماد التلقائي أثناء النزاع.
30. احتساب أجر المروج.
31. تسجيل الدفع الجزئي.
32. تأييد الاستلام.
33. الاعتراض على الدفع.
34. احتساب العمولة.
35. تغيير العمولة دون التأثير على الحجوزات السابقة.
36. إصدار فاتورة شهرية.
37. منع تكرار الفاتورة.
38. تحصيل عمولة المنصة.
39. تجاوز الحد الائتماني.
40. إدارة الميزانية.
41. الموافقات متعددة المستويات.
42. الموافقة الجماعية.
43. التقييم المتبادل.
44. إنشاء دورة تدريبية.
45. إصدار شهادة إكمال.
46. التبديل بين المؤسسات.
47. منع تسرب البيانات بين المؤسسات.
48. منع الوصول إلى وثائق الهوية.
49. إخفاء الهاتف قبل الحجز.
50. معالجة الإلغاء وعدم الحضور.
51. استعادة النسخ الاحتياطية.
52. التحقق من الصلاحيات عبر API.

يجب إضافة اختبارات Regression لكل خطأ يتم اكتشافه وإصلاحه.

---

# 41. Development Phases

نفذ المشروع على مراحل واضحة.

## Phase 0 — Planning & Documentation

- Master PRD.
- Software Requirements Specification.
- Architecture Document.
- Business Rules.
- ERD.
- API Specification.
- Permissions Matrix.
- Workflow Diagrams.
- Design System.
- Risk Register.
- Development Roadmap.
- Acceptance Test Plan.

## Phase 1 — Core Foundation

- Project Setup.
- Authentication.
- Multi-Tenancy.
- Organizations.
- User Accounts.
- Roles & Permissions.
- Verification.
- Localization.
- Retail Directory.
- Admin Foundation.
- Mobile Foundation.
- Business Dashboard Foundation.

## Phase 2 — Marketplace

- Task Engine.
- Task Types.
- Assignment Methods.
- Matching.
- Booking.
- Calendar.
- Campaign Foundation.
- Notifications.

## Phase 3 — Field Operations

- GPS.
- QR.
- OTP.
- Attendance.
- Evidence.
- SOP.
- Dynamic Forms.
- Offline Mode.
- Task Approval.

## Phase 4 — Financial Operations

- Worker Receivables.
- Direct Payment Tracking.
- Receipt Confirmation.
- Commission Engine.
- Invoicing.
- Collections.
- Credit Limits.
- Financial Disputes.

## Phase 5 — Enterprise Features

- Campaign Management.
- Budget Management.
- Approval Engine.
- Product Catalog.
- Advanced Reports.
- Bulk Imports.

## Phase 6 — Trust & Engagement

- Messaging.
- Ratings.
- Reliability.
- Academy.
- Passport.
- Referrals.
- CRM.
- Risk Center.
- Dispute Center.

## Phase 7 — Production Readiness

- Security Audit.
- Performance Optimization.
- Full Regression Testing.
- Mobile Testing.
- Backup Testing.
- Deployment Documentation.
- User Acceptance Testing.
- App Store Preparation.
- Google Play Preparation.
- Pilot Launch Readiness.

جميع هذه المراحل جزء من نطاق الإصدار الأول المتفق عليه، ولكن يمكن تحديد أولويات تنفيذ داخلية وإطلاق Pilot محدود قبل اكتمال المميزات المتقدمة، بعد موافقة صاحب المشروع.

---

# 42. GitHub & Development Workflow

أنشئ مستودع GitHub مستقلاً وخاصاً للمشروع بعد التأكد من صلاحيات الوصول وموافقة صاحب المشروع.

اسم المستودع المقترح: RafGo.

استخدم:

- Feature Branches.
- Pull Requests.
- Conventional Commits.
- CI Checks.
- Code Review.
- Protected Main Branch.
- Version Tags.
- Release Notes.
- Migration Tracking.
- Changelog.

بعد كل مرحلة:

1. تنفيذ الوظائف.
2. تشغيل الاختبارات.
3. إصلاح الأخطاء.
4. إعادة تشغيل الاختبارات.
5. مراجعة الأمان.
6. تحديث الوثائق.
7. رفع التغييرات إلى GitHub عند توفر الصلاحية.
8. إنشاء Pull Request.
9. تقديم تقرير بالأدلة والنتائج.
10. الانتقال إلى المرحلة التالية بعد اجتياز معايير القبول.

لا تدّعِ رفع الكود أو نجاح الاختبارات أو النشر إذا لم تنفذها فعلياً.

لا تنشر على Production دون موافقة صريحة.

---

# 43. Required Documentation Files

أنشئ الملفات التالية داخل المستودع:

- README.md
- AGENTS.md
- CHANGELOG.md
- docs/MASTER_PRD.md
- docs/SRS.md
- docs/ARCHITECTURE.md
- docs/BUSINESS_MODEL.md
- docs/BUSINESS_RULES.md
- docs/DATABASE_ERD.md
- docs/API_SPECIFICATION.md
- docs/PERMISSIONS_MATRIX.md
- docs/TASK_LIFECYCLE.md
- docs/FINANCIAL_RULES.md
- docs/SECURITY_POLICY.md
- docs/BRAND_GUIDELINES.md
- docs/UI_UX_DESIGN_SYSTEM.md
- docs/TEST_PLAN.md
- docs/DEVELOPMENT_ROADMAP.md
- docs/DEPLOYMENT_GUIDE.md
- docs/RISK_REGISTER.md
- docs/DECISION_LOG.md
- docs/PROJECT_STATUS.md

يجب تحديث PROJECT_STATUS.md بعد كل مرحلة.

يتضمن:

- Completed.
- In Progress.
- Pending.
- Blocked.
- Test Results.
- Known Issues.
- Next Steps.
- Pull Requests.
- Release Version.

---

# 44. Configurable Business Policies

يجب عدم تثبيت السياسات التجارية داخل الكود.

أنشئ Settings Engine يدعم القيم الافتراضية والإعدادات الخاصة بالمؤسسات وإصدارات السياسات.

الإعدادات الأولية:

- Commission Percentage: Proposed 15%.
- Commission Payer: Requester.
- Geofence Radius: 20m.
- Auto Approval Period: 24h.
- Early Check-In: Proposed 15m.
- Minimum Worker Age: 18.
- Default Currency: IQD.
- Billing Cycle: Monthly.
- Direct Payment Tracking: Enabled.
- Wallet: Disabled.
- Money Transfer: Disabled.
- AI Pricing: Disabled.
- Outsourcing: Disabled.

يجب توثيق الفرق بين القرارات المعتمدة والقيم المقترحة.

لا تفعّل سياسة تجارية أو مالية جديدة غير معتمدة دون موافقة صاحب المشروع.

---

# 45. Critical Development Rules

التزم بالقواعد التالية طوال المشروع:

1. لا تختصر المتطلبات أو تحذف ميزة متفقاً عليها دون موافقة.
2. لا تستخدم بيانات وهمية في وظائف Production.
3. لا تنشئ أزراراً غير فعالة.
4. لا تعتمد على Frontend Validation وحده.
5. لا تتجاوز الصلاحيات لتسهيل الاختبارات.
6. لا تكشف بيانات المؤسسات لبعضها.
7. لا تخزن كلمات المرور أو المفاتيح داخل GitHub.
8. لا تعدل السجلات المالية الأصلية بعد اعتمادها دون أثر تدقيقي.
9. لا تسمح بتكرار العمليات المالية.
10. لا تعتبر الميزة مكتملة لمجرد أن الواجهة تعمل.
11. اختبر جميع العمليات من البداية إلى النهاية.
12. استخدم معاملات قاعدة البيانات عند الحاجة.
13. راعِ حالات التزامن والضغط.
14. حافظ على الهوية البصرية المعتمدة.
15. اجعل النظام قابلاً للتوسع.
16. وثق القرارات التقنية والتجارية.
17. لا تنفذ تحويل الأموال أو المحافظ الإلكترونية.
18. لا تنشر على Production دون موافقة.
19. لا تدّعِ نجاح عمل لم يتم التحقق منه.
20. اذكر أي قيود أو مشاكل أو قرارات تحتاج موافقة صاحب المشروع.

---

# 46. Start Execution Now

ابدأ العمل الآن وفق الخطوات التالية:

1. افحص بيئة التطوير والمجلد الحالي.
2. تحقق من وجود مشروع سابق قبل إنشاء ملفات جديدة.
3. لا تعدل أي مشروع آخر.
4. حلل جميع متطلبات هذا البرومبت.
5. أنشئ Requirements Traceability Matrix تربط كل متطلب بالمرحلة والوحدة البرمجية واختبارات القبول.
6. أنشئ Master PRD وSRS كاملين.
7. أنشئ البنية التقنية المقترحة.
8. أنشئ ERD مفصلاً.
9. أنشئ مصفوفة الأدوار والصلاحيات.
10. أنشئ مخططات دورات العمل.
11. أنشئ Design System اعتماداً على الهوية المرفقة.
12. أنشئ خطة التطوير والاختبارات.
13. حدد القرارات المفتوحة التي تحتاج موافقة.
14. جهز الهيكل الأساسي للمستودع.
15. قدم تقرير Phase 0 للمراجعة.

لا تكتفِ بكتابة شرح أو خطة داخل المحادثة؛ أنشئ الوثائق والملفات فعلياً داخل المشروع.

بعد اعتماد Phase 0، ابدأ Phase 1 ونفذ الوظائف والاختبارات الفعلية.

تعامل مع هذه الوثيقة باعتبارها المرجع الأساسي للمشروع، وأي تغيير لاحق يجب تسجيله في Decision Log.

The final objective is to deliver RafGo as a secure, scalable, production-ready, professionally designed marketplace for FMCG companies, retailers, and independent field workers in Iraq, with a clear foundation for future regional expansion.

Build RafGo as a real commercial product, not a prototype.
