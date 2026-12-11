import { chromium } from 'playwright'
import { readFileSync } from 'node:fs'
import { execFileSync } from 'node:child_process'
const log = (process.env.BACKEND_DIR ?? new URL('../../backend', import.meta.url).pathname) + '/storage/logs/laravel.log'
const otp = (phone) => { const m = [...readFileSync(log, 'utf8').matchAll(new RegExp(`\\[DEV OTP\\] \\${phone} → (\\d{6})`, 'g'))]; return m.at(-1)[1] }
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH })
const page = await browser.newPage()
const errors = []
page.on('console', (m) => m.type() === 'error' && errors.push(m.text()))
page.on('pageerror', (e) => errors.push(e.message))
const step = async (name, fn) => {
  try {
    await fn()
  } catch (e) {
    const shown = await page.locator('.rg-error:not(:empty), [role=alert]').allTextContents().catch(() => [])
    await page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/business-failed.png`, fullPage: true }).catch(() => {})
    console.error('✕', name, '| on screen:', shown.join(' | '))
    throw e
  }
  console.log('✓', name)
}
const B = process.env.BUSINESS_URL ?? 'http://localhost:5173'
const snap = (n) => page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/business-${n}.png`, fullPage: true })
const tinker = (code) => execFileSync('php', [(process.env.BACKEND_DIR ?? new URL('../../backend', import.meta.url).pathname) + '/artisan', 'tinker', '--execute', code], { encoding: 'utf8' })
let prevStatus = ''
await step('login page renders RTL', async () => {
  await page.goto(B + '/')
  await page.waitForURL('**/login')
  if (await page.getAttribute('html', 'dir') !== 'rtl') throw new Error('not rtl')
})
await step('OTP login', async () => {
  await page.fill('#rg-phone', '07701112233')
  await page.click('text=أرسل الرمز')
  await page.waitForSelector('#rg-code')
  await page.fill('#rg-code', otp('+9647701112233'))
  await page.click('text=تحقق وادخل')
  await page.waitForURL(B + '/')
})
await step('create organization', async () => {
  await page.click('text=إنشاء شركة جديدة')
  await page.fill('#legal', 'شركة الرافدين للتجارة')
  await page.fill('#tn-ar', 'الرافدين')
  await page.selectOption('#gov', 'BGD')
  await page.click('button:has-text("إنشاء الشركة")')
  await page.waitForURL(/\/o\/[0-9A-Z]{26}$/)
  await page.waitForSelector('text=ملف الشركة')
})
await step('verification blocked until profile complete, then submitted', async () => {
  await page.click('text=إرسال طلب التوثيق')
  await page.waitForSelector('.rg-error[role=alert]')
  await page.fill('#rn', 'BGD-123456')
  await page.fill('#ad', 'بغداد، الكرادة')
  await page.click('button:has-text("حفظ")')
  await page.waitForSelector('text=حُفظت التغييرات')
  await page.click('text=إرسال طلب التوثيق')
  await page.waitForSelector('text=أُرسل الطلب')
})
await step('add branch (pasted coordinates split)', async () => {
  await page.click('a:has-text("الفروع")')
  await page.click('text=إضافة فرع')
  await page.fill('#bn-ar', 'فرع الكرادة')
  await page.fill('#lat', '33.3128, 44.4211')
  await page.locator('#lat').blur()
  await page.selectOption('#bgov', 'BGD')
  await page.click('dialog button:has-text("حفظ")')
  await page.waitForSelector('td:has-text("فرع الكرادة")')
})
await step('invite member', async () => {
  await page.click('a:has-text("الفريق والصلاحيات")')
  await page.waitForSelector('td:has-text("+964")')
  await page.click('text=دعوة عضو')
  await page.fill('#mp', '07709998877')
  await page.click('dialog button:has-text("دعوة عضو")')
  await page.waitForSelector('text=أُرسلت الدعوة')
})
await step('retail add, then similar name nearby suggests duplicate', async () => {
  await page.click('a:has-text("شبكة نقاط البيع")')
  const add = async (name, lat) => {
    await page.click('button:has-text("إضافة نقطة بيع")')
    await page.fill('#rn-ar', name)
    await page.fill('#rlat', lat); await page.fill('#rlng', '44.4200')
    await page.selectOption('#rgov', 'BGD')
    await page.click('dialog button:has-text("حفظ")')
  }
  await add('سوبرماركت الرحمة', '33.3120')
  await page.waitForSelector('text=بانتظار المراجعة')
  await add('سوبرماركت الرحمه الجديد', '33.3123')
  await page.waitForSelector('text=وجدنا نقاط بيع مشابهة قريبة')
  await page.click('text=ليس أياً منها، أضف متجراً جديداً')
  await page.waitForFunction(() => document.querySelectorAll('tbody tr').length === 2)
})
await step('task: create in branch, save and publish', async () => {
  // Verification is decided by platform staff (covered by admin.mjs); here we mark the dev org verified directly.
  // The previous status is restored after the task steps so admin.mjs can still review the submission.
  prevStatus = tinker("echo DB::table('organizations')->value('verification_status');").trim()
  tinker("DB::table('organizations')->update(['verification_status' => 'verified', 'verified_at' => now()]);")
  await page.click('a:text-is("المهام")')
  await page.click('text=مهمة جديدة')
  await page.fill('#tt', 'ترتيب رفوف المشروبات')
  await page.selectOption('#tst', 'shelf_merchandising')
  await page.waitForSelector('#tbr option:nth-child(2)', { state: 'attached' })
  await page.selectOption('#tbr', { index: 1 })
  await page.fill('#tw', '3')
  await page.click('button:has-text("حفظ ونشر")')
  await page.waitForURL(/\/tasks\/[0-9A-Z]{26}$/)
  await page.waitForSelector('h1 >> text=منشورة')
  await page.waitForSelector('text=الدفع يتم مباشرة بينكم وبين العامل')
})
await step('task: cancel with reason', async () => {
  await page.click('button:has-text("إلغاء المهمة")')
  await page.fill('#creason', 'تغيّر موعد التوريد')
  await page.click('dialog button:has-text("تأكيد")')
  await page.waitForSelector('h1 >> text=ملغاة')
  await page.click('a:text-is("المهام")')
  await page.selectOption('#tstatus', 'completed,expired,cancelled')
  await page.waitForSelector('td:has-text("ترتيب رفوف المشروبات")')
})
await step('recurring weekly schedule generates occurrences', async () => {
  await page.click('a:has-text("مهمة جديدة")')
  await page.fill('#tt', 'جرد أسبوعي')
  await page.selectOption('#tst', 'inventory_audit')
  await page.waitForSelector('#tbr option:nth-child(2)', { state: 'attached' })
  await page.selectOption('#tbr', { index: 1 })
  await page.check('text=تتكرر أسبوعياً')
  await page.check('label:has-text("السبت") input')
  await page.check('label:has-text("الثلاثاء") input')
  const end = new Date(Date.now() + 21 * 86400000).toISOString().slice(0, 10)
  await page.fill('#tendd', end)
  await page.click('button:has-text("حفظ ونشر")')
  await page.waitForURL(/\/recurring$/)
  await page.waitForSelector('td:has-text("جرد أسبوعي")')
  const n = Number(await page.textContent('tbody tr td:nth-child(4)'))
  if (!(n >= 4)) throw new Error('expected ≥4 occurrences, got ' + n)
  await page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/business-recurring-ar.png`, fullPage: true })
  tinker(`DB::table('organizations')->update(['verification_status' => '${prevStatus}', 'verified_at' => null]);`)
})
const API = process.env.API_URL ?? 'http://localhost:8000/api/v1'
const call = async (method, path, body, headers = {}) => {
  const isForm = body instanceof FormData
  const r = await fetch(API + path, { method, headers: { Accept: 'application/json', ...(isForm ? {} : { 'Content-Type': 'application/json' }), ...headers }, body: isForm ? body : body ? JSON.stringify(body) : undefined })
  const data = r.status === 204 ? null : await r.json()
  if (r.status >= 400) throw new Error(`${method} ${path} → ${r.status} ${JSON.stringify(data)}`)
  return data
}
let workerAuth = {}
let workUrl = ''
let bookingId = ''
await step('field work: worker books, checks in, submits; requester reviews photos and approves', async () => {
  // Task with the merchandising template, published from the UI.
  tinker("DB::table('organizations')->update(['verification_status' => 'verified', 'verified_at' => now()]);")
  await page.click('a:text-is("المهام")')
  await page.click('text=مهمة جديدة')
  await page.fill('#tt', 'ترتيب رفوف الكرادة')
  await page.selectOption('#tst', 'shelf_merchandising')
  await page.waitForSelector('#tbr option:nth-child(2)', { state: 'attached' })
  await page.selectOption('#tbr', { index: 1 })
  await page.selectOption('#tsopt', { label: 'ترتيب الرفوف' })
  await page.click('button:has-text("حفظ ونشر")')
  await page.waitForURL(/\/tasks\/[0-9A-Z]{26}$/)
  const taskId = page.url().split('/').pop()
  await page.waitForSelector('text=قالب العمل')

  // Worker side through the API (the mobile app does the same calls).
  const phone = '+9647705556677'
  await call('POST', '/auth/otp/request', { phone, purpose: 'login' })
  const { token } = await call('POST', '/auth/otp/verify', { phone, code: otp(phone), device: { device_uid: 'smoke-worker', platform: 'android' } })
  const W = { Authorization: `Bearer ${token}`, 'X-RafGo-Context': 'worker' }
  workerAuth = W
  await call('PUT', '/me/worker-profile', { first_name: 'حيدر', father_name: 'علي', grandfather_name: 'كاظم', family_name: 'الساعدي', birth_date: '1999-05-01', governorate_code: 'BGD',
    home_location: { lat: 33.3128, lng: 44.4211 }, transport_mode: 'motorbike', experience_years: 2, skills: ['shelf_merchandising'] }, { Authorization: `Bearer ${token}` })
  tinker("DB::table('worker_profiles')->update(['verification_status' => 'verified']);")
  const { terms_hash } = await call('GET', `/tasks/${taskId}/terms`, null, W)
  const booking = await call('POST', `/tasks/${taskId}/bookings`, { terms_hash }, { ...W, 'Idempotency-Key': crypto.randomUUID() })
  // Bring the booking to "now" so check-in opens (dev database only).
  tinker(`DB::table('tasks')->where('ulid', '${taskId}')->update(['starts_at' => now()->subMinutes(5), 'ends_at' => now()->addHours(3)]); DB::table('assignments')->where('ulid', '${booking.id}')->update(['starts_at' => now()->subMinutes(5), 'ends_at' => now()->addHours(3)]);`)
  await call('POST', `/me/assignments/${booking.id}/check-in`, { method: 'gps', lat: 33.3128, lng: 44.4211, accuracy_m: 8, client_uuid: crypto.randomUUID() }, W)
  for (const [i, category, field] of [[1, 'before', 'before_photos'], [2, 'after', 'after_photos']]) {
    const jpg = execFileSync('php', ['-r', `$i=imagecreatetruecolor(320,240);mt_srand(${i});for($k=0;$k<30;$k++)imagefilledrectangle($i,mt_rand(0,300),mt_rand(0,220),mt_rand(0,320),mt_rand(0,240),imagecolorallocate($i,mt_rand(0,255),mt_rand(0,255),mt_rand(0,255)));imagejpeg($i);`])
    const fd = new FormData()
    fd.append('file', new Blob([jpg], { type: 'image/jpeg' }), `p${i}.jpg`)
    fd.append('category', category); fd.append('form_field_key', field); fd.append('client_uuid', crypto.randomUUID())
    await call('POST', `/me/assignments/${booking.id}/photos`, fd, W)
  }
  await call('POST', `/me/assignments/${booking.id}/submit`, { answers: { shelf_checklist: ['clean', 'face', 'fifo', 'tags'], facings: 18, stock_level: 'empty', notes: 'الرف الثاني يحتاج تعبئة' } }, W)

  // Requester reviews in the browser.
  await page.reload()
  await page.click('a:has-text("عرض العمل")')
  await page.waitForSelector('h1:has-text("حيدر")')
  workUrl = page.url()
  bookingId = booking.id
  await page.waitForSelector('text=قيد المراجعة')
  await page.waitForFunction(() => [...document.querySelectorAll('.rg-photos img')].filter((i) => i.complete && i.naturalWidth > 0).length === 2)
  await page.waitForSelector('text=الرف فارغ')
  await page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/business-work-review-ar.png`, fullPage: true })
  await page.click('button:has-text("اعتماد العمل")')
  await page.waitForSelector('text=اعتُمد العمل')
  await page.waitForSelector('.rg-chip >> text=معتمد')
  tinker(`DB::table('organizations')->update(['verification_status' => '${prevStatus}', 'verified_at' => null]);`)
})
await step('finance: record a payment to the worker, worker confirms, credit summary', async () => {
  await page.click('a:has-text("مستحقات العمال")')
  await page.waitForSelector('td:has-text("حيدر")')
  await page.locator('tr', { hasText: 'حيدر' }).locator('a:has-text("عرض")').click()
  await page.waitForSelector('text=الأجر المتفق عليه')
  await page.click('button:has-text("تسجيل دفعة")')
  await page.click('form button:has-text("حفظ")')
  await page.waitForSelector('text=سُجّلت الدفعة')
  await page.waitForSelector('.rg-chip >> text=بانتظار تأكيد العامل')
  const rid = page.url().split('/').pop()
  await call('POST', `/me/receivables/${rid}/confirmations`, { outcome: 'confirmed_full' }, { ...workerAuth, 'Idempotency-Key': crypto.randomUUID() })
  await page.reload()
  await page.waitForSelector('h1 ~ div >> text=مدفوع ومؤكَّد')
  await page.waitForSelector('text=أكّد استلام')
  await page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/business-receivable-ar.png`, fullPage: true })
  await page.click('a:has-text("الفواتير والرصيد")')
  await page.waitForSelector('[data-testid="credit-available"]')
  await page.waitForSelector('text=لا توجد فواتير بعد')
  await page.click('button:has-text("عرض الكشف")')
  await page.waitForSelector('text=الرصيد الختامي')
})
await step('work templates: copy a platform template, add a field, publish', async () => {
  await page.click('a:has-text("قوالب العمل")')
  await page.waitForSelector('td:has-text("جرد المخزون")')
  await page.locator('tr', { hasText: 'جرد المخزون' }).locator('button:has-text("نسخ وتعديل")').click()
  await page.click('dialog button:has-text("حفظ")')
  await page.waitForURL(/\/sop-templates\/[0-9A-Z]{26}$/)
  await page.locator('button:has-text("إضافة حقل")').nth(1).click()
  await page.locator('section').nth(1).locator('input.rg-input').last().fill('هل الثلاجة نظيفة؟')
  await page.locator('section').nth(1).locator('select').last().selectOption('yes_no')
  await page.click('button:has-text("حفظ المسودة")')
  await page.waitForSelector('text=حُفظت المسودة')
  await page.click('button:has-text("نشر الإصدار")')
  await page.waitForSelector('text=نُشر الإصدار الجديد')
  await page.waitForSelector('h1 >> text=منشورة')
})
await step('enterprise: budget, approval workflow + bulk approval, catalog import, task import check, campaign, reports', async () => {
  const shot = (n) => page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/business-${n}.png`, fullPage: true })
  tinker("DB::table('organizations')->update(['verification_status' => 'verified', 'verified_at' => now()]);")
  const org = page.url().match(/\/o\/([0-9A-Z]{26})/)[1]
  // Budget for the whole company.
  await page.click('a:has-text("الميزانيات")')
  await page.click('[data-testid=new-budget]')
  await page.fill('#bname', 'ميزانية الربع الأول')
  await page.fill('#bto', new Date(Date.now() + 60 * 86_400_000).toISOString().slice(0, 10))
  await page.fill('#balloc', '500000')
  await page.click('[data-testid=save-budget]')
  await page.waitForSelector('td:has-text("ميزانية الربع الأول")')

  // Workflow approved by the company owner (the browser user); a regional manager requests.
  await page.click('a:has-text("الموافقات")')
  await page.click('a:has-text("مسارات الموافقة")')
  await page.click('[data-testid=new-workflow]')
  await page.fill('#wname', 'موافقة المالك')
  await page.fill('#wmin', '100000')
  await page.locator('fieldset.rg-card .rg-checks').first().locator('label', { hasText: 'مدير العمليات' }).locator('input').uncheck()
  await page.locator('fieldset.rg-card .rg-checks').first().locator('label', { hasText: 'مالك الشركة' }).locator('input').check()
  await page.click('[data-testid=save-workflow]')
  await page.waitForSelector('h2:has-text("موافقة المالك")')
  const phone = '+9647701239876'
  await call('POST', '/auth/otp/request', { phone, purpose: 'login' })
  const { token } = await call('POST', '/auth/otp/verify', { phone, code: otp(phone), device: { device_uid: 'smoke-rm', platform: 'web' } })
  tinker(`$o = DB::table('organizations')->where('ulid', '${org}')->value('id'); $u = DB::table('users')->where('phone_e164', '${phone}')->value('id');
    $m = DB::table('organization_memberships')->insertGetId(['ulid' => (string) Str::ulid(), 'organization_id' => $o, 'user_id' => $u, 'status' => 'active', 'joined_at' => now(), 'created_at' => now(), 'updated_at' => now()]);
    DB::table('users')->where('id', $u)->update(['full_name_ar' => 'سارة المدير الإقليمي']);
    DB::table('membership_roles')->insert(['membership_id' => $m, 'role_id' => DB::table('roles')->whereNull('organization_id')->where(['scope_type' => 'organization', 'key' => 'regional_manager'])->value('id'), 'scope_type' => 'organization', 'granted_at' => now()]);`)
  const RM = { Authorization: `Bearer ${token}`, 'X-RafGo-Context': `org:${org}` }
  const day = new Date(Date.now() + 3 * 86_400_000).toISOString().slice(0, 10)
  for (const title of ['زيارة الكرادة', 'زيارة المنصور']) {
    const t = await call('POST', `/organizations/${org}/tasks`, { title, service_type: 'shelf_merchandising', location: { lat: 33.312, lng: 44.42 }, governorate_code: 'BGD',
      starts_at: `${day}T09:00:00+03:00`, ends_at: `${day}T12:00:00+03:00`, required_workers: 4, pay_per_worker_iqd: 25000, assignment_method: 'application', payment_term: 'end_of_day' }, { ...RM, 'Idempotency-Key': crypto.randomUUID() })
    const r = await call('POST', `/organizations/${org}/tasks/${t.id}/publish`, {}, RM)
    if (r.posting_status !== 'internal_approval_pending') throw new Error('expected approval: ' + r.posting_status)
  }
  await page.click('a:has-text("الموافقات")')
  await page.waitForSelector('[data-testid=box-inbox]:has-text("(2)")')
  await page.check('[data-testid=select-all]')
  await shot('approvals-ar')
  await page.click('[data-testid=bulk-submit]')
  await page.waitForSelector('[data-testid=apr-notice]:has-text("تم: 2")')
  await page.click('[data-testid=box-mine]')
  await page.click('[data-testid=box-inbox]')
  await page.waitForSelector('text=لا توجد طلبات بانتظار قرارك')

  // Catalog: brand + product by form, then a CSV import with a dry run.
  await page.click('a:has-text("المنتجات والعلامات")')
  await page.fill('input[placeholder="اسم العلامة"]', 'عصائر الرافدين')
  await page.click('button:has-text("إضافة علامة")')
  await page.waitForSelector('li:has-text("عصائر الرافدين")')
  const csv = '﻿sku,name,barcode,brand,reference_price_iqd\nRJ-1,عصير برتقال 1 لتر,6291234567890,عصائر الرافدين,1500\nRJ-2,عصير تفاح 1 لتر,6291234567891,عصائر الرافدين,1750\n'
  await page.setInputFiles('[data-testid=import-file-products]', { name: 'products.csv', mimeType: 'text/csv', buffer: Buffer.from(csv) })
  await page.click('[data-testid=import-check-products]')
  await page.waitForSelector('[data-testid=import-result-products]:has-text("كلها صحيحة")')
  await page.click('[data-testid=import-run-products]')
  await page.waitForSelector('[data-testid=import-result-products]:has-text("تم استيراد 2")')
  await page.click('button:has-text("بحث")')
  await page.waitForSelector('td:has-text("عصير تفاح 1 لتر")')
  await shot('catalog-ar')

  // Task import: a file with one bad row is refused with the row and column named.
  await page.click('a:has-text("استيراد من Excel")')
  const tasksCsv = `title,service_type,branch,starts_at,ends_at,required_workers,pay_per_worker_iqd\nزيارة 1,shelf_merchandising,فرع الكرادة,${day} 09:00,${day} 12:00,1,25000\nزيارة 2,shelf_merchandising,فرع غير موجود,${day} 09:00,${day} 12:00,1,25000\n`
  await page.setInputFiles('[data-testid=import-file-tasks]', { name: 'tasks.csv', mimeType: 'text/csv', buffer: Buffer.from(tasksCsv) })
  await page.click('[data-testid=import-check-tasks]')
  await page.waitForSelector('[data-testid=import-result-tasks] td:has-text("branch")')
  await shot('import-ar')

  // Campaign over the store added earlier; drafts go for approval when published.
  await page.click('a:has-text("الحملات")')
  await page.click('[data-testid=new-campaign]')
  await page.fill('#cname', 'حملة رمضان')
  await page.fill('[data-testid=store-search]', 'الرحمة')
  await page.press('[data-testid=store-search]', 'Enter')
  await page.locator('button:has-text("إضافة")').first().click()
  await page.fill('#ctitle', 'تنسيق عرض رمضان')
  await page.selectOption('#cst', 'shelf_merchandising')
  await page.fill('#cdate', day)
  await page.click('[data-testid=save-campaign]')
  await page.waitForURL(/\/campaigns\/[0-9A-Z]{26}$/)
  await page.click('[data-testid=publish-campaign]')
  await page.waitForSelector('[data-testid=cmp-notice]')
  await shot('campaign-ar')

  // Reports from the summary table.
  tinker("Artisan::call('rafgo:reports:refresh');")
  await page.click('a:has-text("التقارير")')
  await page.waitForSelector('[data-testid=kpi-slots_posted]')
  const posted = await page.textContent('[data-testid=kpi-slots_posted]')
  if (!(Number(posted) >= 1)) throw new Error('slots_posted ' + posted)
  await page.waitForSelector('text=تحتاج نماذج تدقيق الرفوف')
  await shot('reports-ar')
  tinker(`DB::table('organizations')->update(['verification_status' => '${prevStatus}', 'verified_at' => null]);`)
})
await step('trust: double-blind rating, task chat, dispute, company course, referral code, worker passport', async () => {
  await page.goto(workUrl)
  await page.waitForSelector('[data-testid=rating-form]')
  const sets = page.locator('[data-testid=rating-form] .rg-stars')
  for (let i = 0; i < await sets.count(); i++) await sets.nth(i).locator('label').nth(4).click()
  await page.click('button:has-text("إرسال التقييم")')
  await page.waitForSelector('text=أُرسل التقييم.')
  await page.waitForSelector('text=مخفي حتى يظهر التقييمان معاً')
  await call('POST', `/me/assignments/${bookingId}/rating`, { scores: { payment_reliability: 5, instruction_clarity: 4, conduct: 5, working_conditions: 4, approval_speed: 5 }, comment: 'تعامل ممتاز' }, workerAuth)
  await page.reload()
  await page.waitForSelector('text=“تعامل ممتاز”')

  await page.click('[data-testid=message-worker]')
  await page.waitForURL(/\/messages\?c=/)
  await page.fill('.rg-chat-compose input.rg-input', 'شكراً على العمل، نحتاجك الأسبوع القادم')
  await page.click('.rg-chat-compose button:has-text("إرسال")')
  await page.waitForSelector('.rg-bubble.mine >> text=نحتاجك الأسبوع القادم')
  const conv = new URL(page.url()).searchParams.get('c')
  await call('POST', `/conversations/${conv}/messages`, { body: 'أكيد، أنا متاح' }, workerAuth)
  await page.reload()
  await page.waitForSelector('.rg-bubble:not(.mine) >> text=أكيد، أنا متاح')
  await snap('messages-ar')

  await page.goto(workUrl)
  await page.click('[data-testid=open-dispute]')
  await page.selectOption('#dt', 'overtime')
  await page.fill('#dr', 'بقي العامل ساعة إضافية لم تُحتسب في الطلب')
  await page.click('dialog button:has-text("تأكيد")')
  await page.waitForURL(/\/disputes\/[0-9A-Z]{26}$/)
  await page.fill('#rb', 'نرفق صورة جدول الحضور لاحقاً')
  await page.click('button:has-text("إرسال")')
  await page.waitForSelector('.rg-timeline >> text=نرفق صورة جدول الحضور لاحقاً')
  await snap('dispute-ar')
  await page.click('a:has-text("النزاعات")')
  await page.waitForSelector('td >> text=وقت إضافي')

  await page.click('a:has-text("الدورات والتدريب")')
  await page.click('[data-testid=new-course]')
  await page.fill('#ct', 'معايير ترتيب رفوف الشركة')
  await page.fill('#lt0', 'ترتيب الواجهة')
  await page.fill('#lb0', 'ضع المنتجات الأحدث في الخلف (FIFO) وابدأ بالواجهة.')
  await page.fill('#qp0', 'أين توضع المنتجات الأحدث؟')
  await page.fill('[placeholder="خيار 1"]', 'في الخلف')
  await page.fill('[placeholder="خيار 2"]', 'في الأمام')
  await page.click('[data-testid=save-course]')
  await page.waitForURL(/\/courses\/[0-9A-Z]{26}$/)
  await page.click('[data-testid=publish-course]')
  await page.waitForSelector('.rg-chip >> text=منشورة')

  await page.click('a:has-text("برنامج الإحالة")')
  const code = (await page.textContent('[data-testid=ref-code]'))?.trim() ?? ''
  if (!/^[A-Z0-9]{8}$/.test(code)) throw new Error('referral code ' + code)

  await page.goto(workUrl)
  await page.click('a:has-text("جواز العامل")')
  await page.waitForSelector('h1:has-text("حيدر")')
  await page.waitForSelector('text=مهام مكتملة')
  await snap('passport-ar')
  await page.click('a:has-text("نظرة عامة")')
  await page.click('[data-testid=passport-visibility]')
  await page.waitForFunction(() => document.querySelector('[data-testid=passport-visibility]')?.checked === true)
})
await step('switch to English → LTR', async () => {
  await page.click('button:has-text("English")')
  if (await page.getAttribute('html', 'dir') !== 'ltr') throw new Error('not ltr')
  await page.waitForSelector('text=Retail network')
  await page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/business-retail-en.png`, fullPage: true })
  await page.click('button:has-text("العربية")')
  await page.click('a:has-text("نظرة عامة")')
  await page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/business-overview-ar.png`, fullPage: true })
})
console.log('console errors:', errors.filter((e) => !e.includes('422') && !e.includes('Failed to load resource')))
await browser.close()
