<?php

namespace App\Modules\Verification\Http\Controllers;

use App\Modules\Audit\Services\AuditLogger;
use App\Modules\Verification\Models\VerificationCase;
use App\Modules\Verification\Services\VerificationEmail;
use App\Modules\Verification\Services\VerificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * ADR-066: the signed link in the verification e-mail. GET only shows the request (mail scanners open links),
 * the approval itself is a POST from that page, carrying the same signature.
 */
class EmailApprovalController
{
    public function show(Request $request, string $case, VerificationEmail $mail): Response
    {
        $c = VerificationCase::where('ulid', $case)->where('subject_type', 'organization')->firstOrFail();
        $rows = collect($mail->details($c))->map(fn ($v, $k) => '<tr><td>'.e($k).'</td><td><b>'.e($v).'</b></td></tr>')->implode('');
        $body = '<h1>طلب توثيق شركة</h1><table>'.$rows.'</table>';
        if (in_array($c->status, ['verification_pending', 'under_review'], true)) {
            $body .= '<form method="post" action="'.e($request->fullUrl()).'"><button type="submit">الموافقة وتوثيق الشركة</button></form>'
                .'<p class="muted">للرفض أو طلب معلومات إضافية استخدم لوحة الإدارة.</p>';
        } else {
            $body .= '<p class="done">'.e($this->statusText($c->status)).'</p>';
        }

        return $this->page($body);
    }

    public function approve(Request $request, string $case, VerificationEmail $mail, VerificationService $service, AuditLogger $audit): Response
    {
        $c = VerificationCase::where('ulid', $case)->where('subject_type', 'organization')->firstOrFail();
        if (! in_array($c->status, ['verification_pending', 'under_review'], true)) {
            return $this->page('<p class="done">'.e($this->statusText($c->status)).'</p>');
        }
        $officer = $mail->approver($c);
        if (! $officer) {
            return $this->page('<p class="err">لا يوجد حساب إدارة يملك صلاحية التوثيق. وثّق الشركة من لوحة الإدارة.</p>', 409);
        }
        $service->decide($c, $officer, 'verified', null, 'approved from the verification e-mail');
        $audit->record('verification.approved_by_email', $c, null, ['decision' => 'verified'], ['ip' => $request->ip()], $officer->id);

        return $this->page('<p class="done">تم توثيق الشركة بنجاح. وصل إشعار للشركة في التطبيق.</p>');
    }

    private function statusText(string $status): string
    {
        return match ($status) {
            'verified' => 'هذا الطلب تمت الموافقة عليه مسبقاً.',
            'rejected' => 'هذا الطلب مرفوض مسبقاً.',
            'info_requested' => 'طُلبت معلومات إضافية لهذا الطلب.',
            default => 'لا يمكن الموافقة على هذا الطلب الآن.',
        };
    }

    private function page(string $body, int $status = 200): Response
    {
        $html = '<!doctype html><html lang="ar" dir="rtl"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex">'
            .'<title>RafGo</title><style>body{font-family:Tahoma,Arial,sans-serif;max-width:560px;margin:24px auto;padding:0 16px;color:#0B2545}'
            .'table{border-collapse:collapse;width:100%;background:#f7f9fb}td{padding:8px 10px;border-bottom:1px solid #e4e8ee}'
            .'button{margin-top:20px;width:100%;padding:14px;border:0;border-radius:10px;background:#00BFB3;color:#0B2545;font-size:17px;font-weight:bold}'
            .'.muted{color:#777;font-size:13px}.done{color:#0a7a3e;font-weight:bold}.err{color:#b3261e;font-weight:bold}</style></head><body>'.$body.'</body></html>';

        return response($html, $status, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store', 'X-Frame-Options' => 'DENY']);
    }
}
