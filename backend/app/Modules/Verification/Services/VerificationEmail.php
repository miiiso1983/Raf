<?php

namespace App\Modules\Verification\Services;

use App\Models\User;
use App\Modules\Access\Services\Authorizer;
use App\Modules\Tenancy\Models\Organization;
use App\Modules\Verification\Models\VerificationCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;

/**
 * ADR-066: every company verification request is mailed to the RafGo inbox with all its details and a
 * signed, expiring link to a page where it can be approved in one tap. A mail failure never blocks the request.
 */
class VerificationEmail
{
    public function __construct(private Authorizer $authz) {}

    public function approveUrl(VerificationCase $case): string
    {
        return URL::temporarySignedRoute('verification.email', now()->addHours(config('rafgo.verification_link_hours')), ['case' => $case->ulid]);
    }

    /** @return array<string, string> label => value, Arabic labels */
    public function details(VerificationCase $case): array
    {
        /** @var Organization $o */
        $o = $case->subjectModel();
        $by = User::find($case->submitted_by);
        $types = ['fmcg_company' => 'شركة منتجات', 'retailer' => 'متجر', 'retail_chain' => 'سلسلة متاجر'];
        $gov = $o->governorate_id ? json_decode((string) DB::table('governorates')->where('id', $o->governorate_id)->value('name'), true) : null;

        return array_filter([
            'الاسم التجاري' => $o->trade_name['ar'] ?? $o->trade_name['en'] ?? null,
            'الاسم القانوني' => $o->legal_name,
            'نوع الجهة' => $types[$o->type] ?? $o->type,
            'رقم التسجيل التجاري' => $o->registration_number,
            'العنوان' => $o->address,
            'المحافظة' => $gov['ar'] ?? null,
            'بريد الفوترة' => $o->billing_email,
            'مقدّم الطلب' => $by ? trim(($by->full_name_ar ?? $by->full_name_en ?? '').' '.$by->phone_e164) : null,
            'بريد مقدّم الطلب' => $by?->email,
            'تاريخ الطلب' => $case->submitted_at?->timezone(config('rafgo.timezone'))->format('Y-m-d H:i'),
            'رقم الطلب' => $case->ulid,
        ], fn ($v) => $v !== null && $v !== '');
    }

    public function send(VerificationCase $case): void
    {
        $inbox = (string) config('rafgo.verification_inbox');
        if ($case->subject_type !== 'organization' || $inbox === '') {
            return;
        }
        $details = $this->details($case);
        $rows = collect($details)->map(fn ($v, $k) => '<tr><td style="padding:6px 10px;color:#555">'.e($k).'</td><td style="padding:6px 10px"><b>'.e($v).'</b></td></tr>')->implode('');
        $url = $this->approveUrl($case);
        $hours = (int) config('rafgo.verification_link_hours');
        $html = '<div dir="rtl" style="font-family:Tahoma,Arial,sans-serif;font-size:15px">'
            .'<h2 style="color:#0B2545">طلب توثيق شركة جديد</h2>'
            .'<table style="border-collapse:collapse;background:#f7f9fb">'.$rows.'</table>'
            .'<p style="margin:22px 0"><a href="'.e($url).'" style="background:#00BFB3;color:#0B2545;padding:12px 22px;border-radius:8px;text-decoration:none;font-weight:bold">مراجعة الطلب والموافقة</a></p>'
            .'<p style="color:#777;font-size:13px">الرابط صالح لمدة '.$hours.' ساعة ولمرة واحدة. للرفض أو طلب معلومات إضافية استخدم لوحة الإدارة.</p></div>';
        $subject = 'طلب توثيق: '.($details['الاسم التجاري'] ?? $details['الاسم القانوني'] ?? $case->ulid);
        try {
            Mail::html($html, fn ($m) => $m->to($inbox)->subject($subject));
        } catch (\Throwable $e) {
            Log::warning('verification email failed', ['case' => $case->ulid, 'error' => $e->getMessage()]);
        }
    }

    /** The staff member recorded as deciding through the e-mail link: the inbox owner if staff, else the first staff member allowed to decide. */
    public function approver(VerificationCase $case): ?User
    {
        $staff = User::whereIn('id', DB::table('platform_staff_roles')->whereNull('revoked_at')->pluck('user_id'))
            ->where('id', '!=', $case->submitted_by)
            ->orderByRaw('CASE WHEN email = ? THEN 0 ELSE 1 END', [mb_strtolower((string) config('rafgo.verification_inbox'))])
            ->orderBy('id')->get();

        return $staff->first(fn (User $u) => $this->authz->platformCan($u, 'admin.verification.decide'));
    }
}
