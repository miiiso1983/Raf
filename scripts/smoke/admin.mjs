import { chromium } from 'playwright'
import { readFileSync } from 'node:fs'
import { execSync } from 'node:child_process'
import { createHmac } from 'node:crypto'
const log = new URL('../../backend/storage/logs/laravel.log', import.meta.url).pathname
const otp = (phone) => [...readFileSync(log, 'utf8').matchAll(new RegExp(`\\[DEV OTP\\] \\${phone} → (\\d{6})`, 'g'))].at(-1)[1]
function totp(secret) {
  const A = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567'; let bits = ''
  for (const c of secret.replace(/=+$/, '')) bits += A.indexOf(c).toString(2).padStart(5, '0')
  const key = Buffer.from(bits.match(/.{8}/g).map((b) => parseInt(b, 2)))
  const buf = Buffer.alloc(8); buf.writeBigUInt64BE(BigInt(Math.floor(Date.now() / 30000)))
  const h = createHmac('sha1', key).update(buf).digest(); const o = h[19] & 15
  return String((h.readUInt32BE(o) & 0x7fffffff) % 1e6).padStart(6, '0')
}
const browser = await chromium.launch({ executablePath: process.env.CHROME_PATH })
const page = await browser.newPage()
const errors = []
page.on('pageerror', (e) => errors.push(e.message))
page.on('dialog', (d) => d.accept(d.type() === 'prompt' ? 'نفس المتجر بعد التحقق الميداني' : undefined))
const step = async (name, fn) => { await fn(); console.log('✓', name) }
const A = 'http://localhost:5174'
const login = async () => {
  await page.goto(A + '/login')
  await page.fill('#rg-phone', '07705556666'); await page.click('text=أرسل الرمز')
  await page.waitForSelector('#rg-code'); await page.fill('#rg-code', otp('+9647705556666')); await page.click('text=تحقق وادخل')
}
await step('non-staff is refused', async () => { await login(); await page.waitForSelector('text=هذا الحساب ليس من فريق رف غو') })
execSync('php artisan rafgo:staff:grant 07705556666 super_admin', { cwd: new URL('../../backend', import.meta.url).pathname })
await page.waitForTimeout(61000) // OTP resend cooldown
await step('staff: MFA setup then verify', async () => {
  await login()
  await page.waitForSelector('#mfa-c')
  const secret = (await page.textContent('p[dir=ltr].rg-card')).trim()
  await page.fill('#mfa-c', totp(secret)); await page.click('button:has-text("تأكيد")')
  await page.waitForSelector('#mfa-v')
  await new Promise((r) => setTimeout(r, 31000)) // next TOTP window: a code cannot be replayed
  await page.fill('#mfa-v', totp(secret)); await page.click('button:has-text("تحقق وادخل")')
  await page.waitForURL(A + '/verification')
})
await step('verification queue → case → verify', async () => {
  await page.waitForSelector('td:has-text("شركة")')
  await page.click('text=طلب التوثيق ←')
  await page.waitForSelector('text=BGD-123456')
  await page.click('form button:has-text("تأكيد")')
  await page.waitForSelector('text=سُجّل القرار')
  await page.waitForSelector('.rg-toolbar .rg-chip:has-text("موثّق")')
})
await step('retail review: merge duplicate and verify', async () => {
  await page.click('a:has-text("مراجعة نقاط البيع")')
  await page.waitForSelector('tbody tr')
  await page.locator('button:has-text("دمج في")').first().click()
  await page.waitForFunction(() => document.querySelectorAll('tbody tr').length === 1)
  await page.click('button:has-text("اعتماد")')
  await page.waitForSelector('text=لا توجد بيانات بعد.')
})
await step('settings: edit with reason', async () => {
  await page.click('a:has-text("الإعدادات")')
  await page.fill('input[aria-label="بحث"]', 'geofence')
  await page.locator('tr:has-text("attendance.geofence_radius_m") button').click()
  await page.fill('#sv', '25'); await page.fill('#sr', 'تجربة ميدانية في الكرادة')
  await page.click('dialog button:has-text("حفظ")')
  await page.waitForSelector('text=حُفظ الإعداد')
})
await step('finance: separate ledgers, billing run, commission rule needs a second approver, credit limits', async () => {
  await page.click('a:has-text("المالية")')
  await page.waitForSelector('[data-testid="wages"] >> text=أجور العمال (خارج المنصة)')
  await page.waitForSelector('[data-testid="revenue"] >> text=إيراد رف غو (العمولة)')
  await page.click('button:has-text("إصدار الفواتير")')
  await page.waitForSelector('text=/صدرت \\d+ فاتورة/')
  await page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/admin-finance-ar.png`, fullPage: true })
  await page.click('a:has-text("قواعد العمولة")')
  await page.fill('#rname', 'خصم تجريبي')
  await page.selectOption('#rtype', 'promotional')
  await page.fill('#rrate', '12')
  await page.click('button:has-text("حفظ كمسودة")')
  await page.waitForSelector('text=أُنشئت القاعدة كمسودة')
  await page.waitForSelector('tr:has-text("خصم تجريبي") >> text=بانتظار موافقة موظف آخر')
  await page.click('a:has-text("حدود الائتمان")')
  await page.waitForSelector('text=عند التجاوز')
  await page.click('a:has-text("النزاعات والمتأخرات")')
  await page.waitForSelector('text=نزاعات الدفع')
})
await step('platform reports: KPIs by company from real data', async () => {
  await page.click('a:has-text("التقارير والمؤشرات")')
  await page.waitForSelector('[data-testid=kpi-active_companies]')
  const companies = await page.textContent('[data-testid=kpi-active_companies]')
  if (!(Number(companies) >= 1)) throw new Error('active_companies ' + companies)
  await page.waitForSelector('text=التفصيل حسب الشركة')
  await page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/admin-reports-ar.png`, fullPage: true })
})
await step('audit log lists the change', async () => {
  await page.click('a:has-text("سجل التدقيق")')
  await page.waitForSelector('td:has-text("settings.")')
  await page.screenshot({ path: `${process.env.SMOKE_OUT ?? '/tmp'}/admin-audit-ar.png`, fullPage: true })
})
console.log('page errors:', errors)
await browser.close()
