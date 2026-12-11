<?php

namespace App\Modules\Finance\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Finance\Services\Billing;
use App\Modules\Finance\Support\FinancePresenter;
use App\Modules\Shared\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Printable documents behind short-lived signed links (REQ-BIL-004): the invoice as an A4 HTML page in Arabic (RTL)
 * or English that the browser saves as PDF, and the customer statement as a CSV that Excel opens with Arabic intact.
 */
class FinanceDocumentController extends Controller
{
    public function invoice(Request $request, string $invoice, FinancePresenter $presenter): Response
    {
        $lang = $request->query('lang') === 'en' ? 'en' : 'ar';
        app()->setLocale($lang);
        $row = DB::table('invoices')->where('ulid', $invoice)->first();
        abort_if(! $row, 404);
        $inv = $presenter->invoice($row, true);
        $t = self::LABELS[$lang];
        $n = fn (int $v) => number_format($v);
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $issuer = $inv['issuer'] ?? [];
        $issuerName = is_array($issuer['name'] ?? null) ? ($issuer['name'][$lang] ?? '') : ($issuer['name'] ?? 'RafGo');
        $lines = '';
        foreach ($inv['lines'] as $i => $l) {
            $d = $l['description'];
            $desc = $e($d['title'] ?? '').($d['kind'] === 'overtime' ? ' — '.$t['overtime'] : '').(! empty($d['prior_period']) ? ' ('.$t['prior'].' '.$e($d['prior_period']).')' : '');
            $rate = $d['rate_pct'] !== null ? rtrim(rtrim((string) $d['rate_pct'], '0'), '.').'%' : '—';
            $lines .= '<tr><td>'.($i + 1).'</td><td>'.$desc.'</td><td class="n">'.$n((int) $d['base_iqd']).'</td><td class="n">'.$rate.'</td><td class="n">'.$n($l['amount_iqd']).'</td></tr>';
        }
        $credits = '';
        foreach ($inv['credit_notes'] as $c) {
            $credits .= '<tr><td colspan="4">'.$t['credit_note'].' '.$e($c['number']).' — '.$e($c['reason']).'</td><td class="n">-'.$n($c['amount_iqd']).'</td></tr>';
        }
        $dir = $lang === 'ar' ? 'rtl' : 'ltr';
        $html = <<<HTML
<!doctype html><html lang="{$lang}" dir="{$dir}"><head><meta charset="utf-8"><title>{$e($inv['number'])}</title>
<style>
@page{size:A4;margin:16mm}body{font-family:"Noto Sans Arabic","Segoe UI",Tahoma,sans-serif;color:#0B1F3A;font-size:12px;margin:0}
header{display:flex;justify-content:space-between;align-items:flex-start;border-bottom:3px solid #00C2B8;padding-bottom:10px;margin-bottom:14px}
h1{font-size:20px;margin:0 0 4px}table{width:100%;border-collapse:collapse;margin-top:10px}th,td{padding:6px 8px;border-bottom:1px solid #DDE3EA;text-align:start}
th{background:#F3F6F9}.n{text-align:end;font-variant-numeric:tabular-nums;white-space:nowrap}.tot td{font-weight:700}.muted{color:#5B6B7F}
.note{margin-top:16px;padding:8px;background:#F3F6F9;border-radius:6px}.print{margin:12px 0}@media print{.print{display:none}}
</style></head><body>
<button class="print" onclick="window.print()">{$t['print']}</button>
<header><div><h1>{$t['title']}</h1><div>{$e($inv['number'])}</div><div class="muted">{$t['period']}: {$e($inv['period'])}</div></div>
<div><strong>{$e($issuerName)}</strong><div class="muted">{$e($issuer['registration'] ?? '')}</div><div class="muted">{$e($issuer['address'] ?? '')}</div></div></header>
<div><strong>{$t['to']}:</strong> {$e($inv['organization']['legal_name'])}</div>
<div class="muted">{$t['issued']}: {$e($inv['issue_date'])} · {$t['due']}: {$e($inv['due_date'])}</div>
<table><thead><tr><th>#</th><th>{$t['desc']}</th><th class="n">{$t['base']}</th><th class="n">{$t['rate']}</th><th class="n">{$t['amount']}</th></tr></thead>
<tbody>{$lines}</tbody><tfoot>
<tr class="tot"><td colspan="4">{$t['subtotal']}</td><td class="n">{$n($inv['subtotal_iqd'])}</td></tr>
<tr><td colspan="4">{$t['tax']}</td><td class="n">{$n($inv['tax_iqd'])}</td></tr>
<tr class="tot"><td colspan="4">{$t['total']}</td><td class="n">{$n($inv['total_iqd'])} {$t['iqd']}</td></tr>{$credits}
<tr><td colspan="4">{$t['paid']}</td><td class="n">{$n($inv['paid_iqd'])}</td></tr>
<tr class="tot"><td colspan="4">{$t['open']}</td><td class="n">{$n($inv['open_iqd'])} {$t['iqd']}</td></tr></tfoot></table>
<p class="note">{$t['note']}</p>
</body></html>
HTML;

        return response($html, 200, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex']);
    }

    public function statementCsv(Request $request, string $organization, Billing $billing): StreamedResponse
    {
        $org = DB::table('organizations')->where('ulid', $organization)->first();
        abort_if(! $org, 404);
        $s = $billing->statement($org->id, (string) $request->query('from'), (string) $request->query('to'));

        return response()->streamDownload(function () use ($s, $org) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");   // BOM so Excel reads UTF-8 Arabic
            Csv::row($out, ['organization', $org->legal_name]);
            Csv::row($out, ['from', $s['from'], 'to', $s['to']]);
            Csv::row($out, ['date', 'type', 'number', 'amount_iqd', 'balance_iqd']);
            Csv::row($out, [$s['from'], 'opening_balance', '', '', $s['opening_balance_iqd']]);
            foreach ($s['entries'] as $e) {
                Csv::row($out, [$e['date'], $e['type'], $e['number'], $e['amount_iqd'], $e['balance_iqd']]);
            }
            Csv::row($out, [$s['to'], 'closing_balance', '', '', $s['closing_balance_iqd']]);
            fclose($out);
        }, 'statement-'.$s['from'].'-'.$s['to'].'.csv', ['Content-Type' => 'text/csv; charset=utf-8', 'Cache-Control' => 'private, no-store']);
    }

    private const LABELS = [
        'ar' => ['title' => 'فاتورة عمولة', 'period' => 'الفترة', 'to' => 'إلى', 'issued' => 'تاريخ الإصدار', 'due' => 'تاريخ الاستحقاق', 'desc' => 'الوصف',
            'base' => 'أجر المهمة', 'rate' => 'النسبة', 'amount' => 'العمولة', 'subtotal' => 'المجموع', 'tax' => 'الضريبة', 'total' => 'الإجمالي',
            'paid' => 'المدفوع', 'open' => 'المتبقي', 'iqd' => 'د.ع', 'credit_note' => 'إشعار دائن', 'overtime' => 'وقت إضافي', 'prior' => 'من فترة',
            'print' => 'طباعة / حفظ PDF', 'note' => 'هذه فاتورة عمولة منصة رف غو فقط. أجور العمال تُدفع مباشرة بين الطرفين ولا تمر عبر رف غو.'],
        'en' => ['title' => 'Commission invoice', 'period' => 'Period', 'to' => 'Bill to', 'issued' => 'Issued', 'due' => 'Due', 'desc' => 'Description',
            'base' => 'Task pay', 'rate' => 'Rate', 'amount' => 'Commission', 'subtotal' => 'Subtotal', 'tax' => 'Tax', 'total' => 'Total',
            'paid' => 'Paid', 'open' => 'Balance due', 'iqd' => 'IQD', 'credit_note' => 'Credit note', 'overtime' => 'overtime', 'prior' => 'from',
            'print' => 'Print / save as PDF', 'note' => 'This invoice covers RafGo platform commission only. Worker pay is settled directly between the parties and never passes through RafGo.'],
    ];
}
