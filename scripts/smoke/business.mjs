import { chromium } from 'playwright'
import { readFileSync } from 'node:fs'
import { execFileSync } from 'node:child_process'
const log = new URL('../../backend/storage/logs/laravel.log', import.meta.url).pathname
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
const B = 'http://localhost:5173'
const tinker = (code) => execFileSync('php', [new URL('../../backend/artisan', import.meta.url).pathname, 'tinker', '--execute', code], { encoding: 'utf8' })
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
const API = 'http://localhost:8000/api/v1'
const call = async (method, path, body, headers = {}) => {
  const isForm = body instanceof FormData
  const r = await fetch(API + path, { method, headers: { Accept: 'application/json', ...(isForm ? {} : { 'Content-Type': 'application/json' }), ...headers }, body: isForm ? body : body ? JSON.stringify(body) : undefined })
  const data = r.status === 204 ? null : await r.json()
  if (r.status >= 400) throw new Error(`${method} ${path} → ${r.status} ${JSON.stringify(data)}`)
  return data
}
let workerAuth = {}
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
