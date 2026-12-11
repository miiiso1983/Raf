<!DOCTYPE html>
<html lang="ar" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>حذف الحساب · RafGo Delete Account</title>
<style>
  body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; background: #F5F7FA; color: #0B1726; line-height: 1.75; }
  header { background: #0B1726; color: #fff; padding: 28px 20px; text-align: center; }
  header h1 { margin: 0; font-size: 1.6rem; } header h1 span { color: #00D9CC; }
  main { max-width: 760px; margin: 0 auto; padding: 24px 20px 48px; }
  section { background: #fff; border: 1px solid #E2E8F0; border-radius: 12px; padding: 8px 24px 20px; margin-bottom: 24px; }
  h2 { font-size: 1.25rem; border-bottom: 2px solid #00D9CC; padding-bottom: 6px; }
  .en { direction: ltr; text-align: left; }
  a { color: #00796B; }
</style>
</head>
<body>
<header><h1>Raf<span>Go</span> · رف كو</h1></header>
<main>
<section>
<h2>حذف حسابك في رف كو</h2>
<ol>
  <li>أرسل بريداً إلى <a href="mailto:{{ $email }}?subject=Delete%20my%20RafGo%20account">{{ $email }}</a> بعنوان «حذف حسابي».</li>
  <li>اكتب رقم الهاتف المسجّل في الحساب.</li>
  <li>سنتحقق من ملكيتك للرقم برمز تحقق، ونؤكد لك استلام الطلب.</li>
</ol>
<p><strong>ما يُحذف:</strong> الاسم، وتاريخ الميلاد، والصور، وصورة الهوية، والرسائل، والأجهزة، ورموز الدخول. يُنفّذ الحذف بعد مهلة ٣٠ يوماً يمكنك خلالها التراجع.</p>
<p><strong>ما يُحتفظ به:</strong> السجلات المالية وسجلات التدقيق لمدة ٧ سنوات وفق المتطلبات القانونية، مرتبطة بمعرّف مجهول لا يدل عليك.</p>
<p><a href="{{ url('/privacy') }}">سياسة الخصوصية</a></p>
</section>
<section class="en" dir="ltr">
<h2>Delete your RafGo account</h2>
<ol>
  <li>Email <a href="mailto:{{ $email }}?subject=Delete%20my%20RafGo%20account">{{ $email }}</a> with the subject "Delete my account".</li>
  <li>Include the phone number registered on the account.</li>
  <li>We confirm you own the number with a one-time code and acknowledge your request.</li>
</ol>
<p><strong>Deleted:</strong> name, birth date, photos, ID image, messages, devices and sign-in tokens. Deletion runs after a 30-day grace period, during which you can cancel.</p>
<p><strong>Kept:</strong> financial and audit records for 7 years as required by law, linked to a pseudonymous id that does not identify you.</p>
<p><a href="{{ url('/privacy') }}">Privacy Policy</a></p>
</section>
</main>
</body>
</html>
