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
