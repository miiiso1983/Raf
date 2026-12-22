<?php

namespace App\Modules\Settings\Database\Seeders;

use App\Modules\Settings\Services\Settings;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Initial platform settings from docs/BUSINESS_RULES.md and MDP §44.
 * status = approved (decided in MDP) | proposed (suggested default, owner may change; OD-25).
 * Inserts missing keys only — never overwrites values changed in Admin.
 */
class SettingsSeeder extends Seeder
{
    /** key => [value, type, status, category, allowsOrgOverride, isFinancial] */
    public const CATALOG = [
        // Accounts
        'billing.registration_fee_iqd' => [0, 'int', 'approved', 'accounts', false, true],
        'workers.min_age' => [18, 'int', 'approved', 'accounts', false, false],
        'academy.orientation_required' => [true, 'bool', 'proposed', 'accounts', false, false],
        'privacy.deletion_grace_days' => [30, 'int', 'proposed', 'privacy', false, false],
        // OTP / auth (technical-business)
        'auth.otp_ttl_seconds' => [300, 'int', 'proposed', 'auth', false, false],
        'auth.otp_max_attempts' => [5, 'int', 'proposed', 'auth', false, false],
        'auth.otp_resend_cooldown_seconds' => [60, 'int', 'proposed', 'auth', false, false],
        'auth.otp_max_per_phone_per_hour' => [5, 'int', 'proposed', 'auth', false, false],
        // Tasks & booking
        'tasks.min_pay_per_hour_iqd' => [0, 'int', 'proposed', 'tasks', false, true],
        'tasks.recurring_horizon_days' => [14, 'int', 'proposed', 'tasks', true, false],
        'booking.min_travel_buffer_min' => [30, 'int', 'proposed', 'booking', false, false],
        'booking.offer_expiry_min' => [120, 'int', 'proposed', 'booking', true, false],
        'booking.selection_hold_min' => [60, 'int', 'proposed', 'booking', true, false],
        'booking.waitlist_hold_min' => [10, 'int', 'proposed', 'booking', false, false],
        'booking.cutoff_before_start_min' => [30, 'int', 'proposed', 'booking', true, false],
        // BUSINESS_RULES §6 (OD-16). Hours before start → effect; compensation is a % of the slot pay, recorded as a receivable line in Phase 4.
        'cancellation.policy' => [[
            'worker' => [['min_notice_h' => 24, 'reliability' => 'none'], ['min_notice_h' => 2, 'reliability' => 'minor'], ['min_notice_h' => 0, 'reliability' => 'major']],
            'requester' => [['min_notice_h' => 24, 'compensation_pct' => 0], ['min_notice_h' => 2, 'compensation_pct' => 25], ['min_notice_h' => 0, 'compensation_pct' => 50]],
        ], 'json', 'proposed', 'booking', false, true],
        // Matching
        'matching.waves' => [[[0, 1000], [5, 3000], [10, 5000], [20, 10000], [30, null]], 'json', 'proposed', 'matching', false, false],
        'matching.new_worker_prior' => ['4.0', 'decimal', 'proposed', 'matching', false, false],
        'matching.exploration_share' => ['0.20', 'decimal', 'proposed', 'matching', false, false],
        'matching.urgent_wave_factor' => ['0.50', 'decimal', 'proposed', 'matching', false, false],
        'matching.feed_radius_m' => [15000, 'int', 'proposed', 'matching', false, false],
        'matching.weights' => [['distance' => 0.30, 'skills' => 0.20, 'availability' => 0.15, 'rating' => 0.10, 'reliability' => 0.15, 'experience' => 0.05, 'training' => 0.05], 'json', 'proposed', 'matching', false, false],
        // Attendance
        'attendance.geofence_radius_m' => [20, 'int', 'approved', 'attendance', false, false],
        'attendance.early_checkin_min' => [15, 'int', 'proposed', 'attendance', false, false],
        'attendance.max_accuracy_m' => [50, 'int', 'proposed', 'attendance', false, false],
        'attendance.no_show_grace_min' => [30, 'int', 'proposed', 'attendance', false, false],
        'attendance.reminder_first_min' => [1440, 'int', 'proposed', 'attendance', false, false],   // 0 switches a reminder off
        'attendance.reminder_second_min' => [120, 'int', 'proposed', 'attendance', false, false],
        'attendance.on_the_way_window_min' => [180, 'int', 'proposed', 'attendance', false, false],
        'attendance.qr_ttl_sec' => [30, 'int', 'proposed', 'attendance', false, false],
        'evidence.allow_gallery' => [false, 'bool', 'proposed', 'evidence', false, false],
        // Review
        'review.auto_approve_hours' => [24, 'int', 'approved', 'review', false, false],
        'review.max_correction_rounds' => [2, 'int', 'proposed', 'review', false, false],
        'review.resubmission_window_hours' => [12, 'int', 'proposed', 'review', false, false],
        // Finance
        'finance.weekly_due_weekday' => [4, 'int', 'proposed', 'finance', true, true],
        'commission.payer_model' => ['requester', 'string', 'approved', 'commission', false, true],
        'commission.default_rate_pct' => ['15.0000', 'decimal', 'proposed', 'commission', false, true],
        'commission.rounding' => ['half_up_1', 'string', 'proposed', 'commission', false, true],
        'billing.cycle' => ['monthly', 'string', 'approved', 'billing', false, true],
        'billing.invoice_due_days' => [15, 'int', 'proposed', 'billing', false, true],
        'billing.over_limit_policy' => ['block_publish_and_confirm', 'string', 'approved', 'billing', false, true],
        'billing.default_credit_limit_iqd' => [2000000, 'int', 'proposed', 'billing', false, true],
        'finance.direct_payment_tracking' => [true, 'bool', 'approved', 'finance', false, true],
        'finance.immediate_due_hours' => [2, 'int', 'proposed', 'finance', false, true],
        'billing.tax_enabled' => [false, 'bool', 'proposed', 'billing', false, true],      // OD-09: off until counsel advises
        'billing.tax_rate_pct' => ['0.0000', 'decimal', 'proposed', 'billing', false, true],
        // OD-19: legal entity printed on invoices; placeholder until the owner provides the registered details.
        'billing.legal_entity' => [['name' => ['ar' => 'رف كو', 'en' => 'RafGo'], 'registration' => 'pending (OD-19)', 'tax_id' => null, 'address' => 'Baghdad, Iraq'], 'json', 'proposed', 'billing', false, true],
        // Ratings / platform
        'ratings.window_days' => [7, 'int', 'proposed', 'ratings', false, false],
        // Phase 6 — trust & engagement (BUSINESS_RULES §8–10)
        'reliability.prior' => ['0.85', 'decimal', 'proposed', 'ratings', false, false],
        'reliability.prior_n' => [5, 'int', 'proposed', 'ratings', false, false],
        'reliability.window_days' => [90, 'int', 'proposed', 'ratings', false, false],
        'reliability.late_grace_min' => [10, 'int', 'proposed', 'ratings', false, false],
        'trust.payment_window_days' => [180, 'int', 'proposed', 'ratings', false, false],
        'trust.payment_min_sample' => [3, 'int', 'proposed', 'ratings', false, false],
        'academy.levels' => [[
            'bronze' => ['tasks' => 5, 'orientation' => true],
            'silver' => ['tasks' => 25, 'reliability' => 85],
            'gold' => ['tasks' => 75, 'reliability' => 90, 'pro_courses' => 1],
            'platinum' => ['tasks' => 200, 'reliability' => 95, 'pro_courses' => 3],
        ], 'json', 'proposed', 'academy', false, false],
        'academy.quiz_attempts_per_day' => [3, 'int', 'proposed', 'academy', false, false],
        'disputes.appeal_days' => [7, 'int', 'proposed', 'disputes', false, false],
        'risk.max_restriction_days' => [30, 'int', 'proposed', 'risk', false, false],
        'referrals.apply_within_days' => [7, 'int', 'proposed', 'growth', false, false],
        'referrals.monthly_cap' => [10, 'int', 'proposed', 'growth', false, false],
        'messages.attachment_max_kb' => [10240, 'int', 'proposed', 'messaging', false, false],
        'platform.default_currency' => ['IQD', 'string', 'approved', 'platform', false, true],
        'platform.timezone' => ['Asia/Baghdad', 'string', 'approved', 'platform', false, false],
        // Shelf condition report: how far a shelf price may be from the product's reference price and still count as compliant
        'reports.price_tolerance_pct' => [0, 'int', 'proposed', 'reports', true, false],
        // Retail network
        'retail.duplicate_radius_m' => [75, 'int', 'proposed', 'retail', false, false],
        'retail.duplicate_block_radius_m' => [25, 'int', 'proposed', 'retail', false, false],
        'retail.name_similarity_threshold' => ['0.80', 'decimal', 'proposed', 'retail', false, false],
        // Feature flags (MDP §44) — wallet & transfers are locked off in release 1
        'features.wallet' => [false, 'bool', 'approved', 'features', false, true],
        'features.money_transfer' => [false, 'bool', 'approved', 'features', false, true],
        'features.ai_pricing' => [false, 'bool', 'approved', 'features', false, false],
        'features.outsourcing' => [false, 'bool', 'approved', 'features', false, false],
    ];

    public function run(): void
    {
        $now = now();
        foreach (self::CATALOG as $key => [$value, $type, $status, $category, $override, $financial]) {
            DB::table('settings')->insertOrIgnore([
                'key' => $key,
                'value' => json_encode($value),
                'value_type' => $type,
                'status' => $status,
                'category' => $category,
                'allows_org_override' => $override,
                'is_financial' => $financial,
                'version' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        app(Settings::class)->flush();
    }
}
