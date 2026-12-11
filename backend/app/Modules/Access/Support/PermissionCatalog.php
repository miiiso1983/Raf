<?php

namespace App\Modules\Access\Support;

/**
 * Permission catalog and system role templates — code form of docs/PERMISSIONS_MATRIX.md (§2, §3).
 * Scope (organization/branch/region/campaign) is carried by each grant, not by the role.
 * Roles: OW owner, AD admin, OM operations mgr, RM regional mgr, SV supervisor, MM marketing mgr,
 *        QC quality controller, AC accountant, SM store manager, VW viewer.
 */
final class PermissionCatalog
{
    public const ORG_ROLES = [
        'OW' => ['company_owner', 'مالك الشركة', 'Company Owner'],
        'AD' => ['company_admin', 'مدير النظام', 'Company Admin'],
        'OM' => ['operations_manager', 'مدير العمليات', 'Operations Manager'],
        'RM' => ['regional_manager', 'المدير الإقليمي', 'Regional Manager'],
        'SV' => ['supervisor', 'مشرف', 'Supervisor'],
        'MM' => ['marketing_manager', 'مدير التسويق', 'Marketing Manager'],
        'QC' => ['quality_controller', 'مراقب الجودة', 'Quality Controller'],
        'AC' => ['accountant', 'محاسب', 'Accountant'],
        'SM' => ['store_manager', 'مدير الفرع', 'Store Manager'],
        'VW' => ['viewer', 'مشاهد', 'Viewer'],
    ];

    /** permission => [module, sensitive, roles] */
    public const ORG_PERMISSIONS = [
        'org.profile.update' => ['tenancy', true, 'OW AD'],
        'org.ownership.transfer' => ['tenancy', true, 'OW'],
        'org.billing_info.update' => ['tenancy', true, 'OW AD AC'],
        'org.verification.submit' => ['tenancy', true, 'OW AD'],
        'branches.view' => ['tenancy', false, 'OW AD OM RM SV MM QC AC SM VW'],
        'branches.manage' => ['tenancy', false, 'OW AD OM RM'],
        'members.view' => ['tenancy', false, 'OW AD OM RM'],
        'members.invite' => ['tenancy', true, 'OW AD'],
        'roles.assign' => ['access', true, 'OW AD'],
        'roles.customize' => ['access', true, 'OW AD'],
        'tasks.view' => ['tasks', false, 'OW AD OM RM SV MM QC AC SM VW'],
        'tasks.create_draft' => ['tasks', false, 'OW AD OM RM SV MM SM'],
        'tasks.publish' => ['tasks', true, 'OW AD OM RM SM'],
        'tasks.cancel' => ['tasks', true, 'OW AD OM RM SM'],
        'tasks.import_excel' => ['tasks', false, 'OW AD OM RM MM'],
        'applications.select' => ['booking', false, 'OW AD OM RM SV SM'],
        'favorites.manage' => ['booking', false, 'OW AD OM RM SV SM'],
        'attendance.site_approve' => ['fieldops', true, 'OW AD OM RM SV SM'],
        'attendance.exception_approve' => ['fieldops', true, 'OW AD OM RM SV SM'],
        'work.review' => ['review', true, 'OW AD OM RM SV QC SM'],
        'extensions.approve' => ['review', true, 'OW AD OM RM SV SM'],
        'receivables.view' => ['finance', false, 'OW AD OM RM AC SM VW'],
        'payments.record' => ['finance', true, 'OW AD AC'],
        'invoices.view' => ['finance', false, 'OW AD AC'],
        'campaigns.manage' => ['campaigns', false, 'OW AD OM RM MM'],
        'budgets.manage' => ['budgets', true, 'OW AD AC'],
        'budgets.view' => ['budgets', false, 'OW AD OM RM MM AC VW'],
        'approvals.configure' => ['approvals', true, 'OW AD'],
        'catalog.manage' => ['catalog', false, 'OW AD OM MM'],
        'forms.manage' => ['forms', false, 'OW AD OM MM QC'],
        'retail.contribute' => ['retail', false, 'OW AD OM RM SV MM SM'],
        'reports.view' => ['reports', false, 'OW AD OM RM SV MM QC AC SM VW'],
        'reports.export' => ['reports', true, 'OW AD OM RM MM QC AC'],
        'ratings.submit' => ['ratings', false, 'OW AD OM RM SV QC SM'],
        'disputes.manage' => ['disputes', false, 'OW AD OM RM SV QC AC SM'],
        'messages.task' => ['messaging', false, 'OW AD OM RM SV MM QC SM'],
        'training.manage' => ['academy', false, 'OW AD OM MM QC'],
        'worker.contact.view' => ['booking', true, 'OW AD OM RM SV SM'],
        'audit.org.view' => ['audit', false, 'OW AD'],
    ];

    /** Platform roles (PERMISSIONS_MATRIX §3). Codes: SA super admin, PO ops, VO verification, CS support,
     *  DO disputes, FM finance, SL sales, QM quality, MK marketing, RG regional, AU auditor. */
    public const PLATFORM_ROLES = [
        'SA' => ['super_admin', 'مدير المنصة', 'Super Admin'],
        'PO' => ['platform_operations_manager', 'مدير العمليات', 'Operations Manager'],
        'VO' => ['verification_officer', 'موظف التوثيق', 'Verification Officer'],
        'CS' => ['customer_support', 'دعم العملاء', 'Customer Support'],
        'DO' => ['dispute_officer', 'موظف النزاعات', 'Dispute Officer'],
        'FM' => ['finance_manager', 'المدير المالي', 'Finance Manager'],
        'SL' => ['sales_manager', 'مدير المبيعات', 'Sales Manager'],
        'QM' => ['quality_manager', 'مدير الجودة', 'Quality Manager'],
        'MK' => ['platform_marketing_manager', 'مدير التسويق', 'Marketing Manager'],
        'RG' => ['platform_regional_manager', 'المدير الإقليمي', 'Regional Manager'],
        'AU' => ['auditor', 'مدقق', 'Auditor'],
    ];

    public const PLATFORM_PERMISSIONS = [
        'admin.dashboard.view' => ['admin', false, 'SA PO VO CS DO FM SL QM MK RG AU'],
        'admin.users.view' => ['admin', false, 'SA PO VO CS DO FM SL QM RG AU'],
        'admin.users.suspend' => ['admin', true, 'SA PO VO RG'],
        'admin.organizations.view' => ['admin', false, 'SA PO VO CS DO FM SL QM RG AU'],
        'admin.verification.documents.view' => ['verification', true, 'SA VO'],
        'admin.verification.decide' => ['verification', true, 'SA VO'],
        'admin.verification.view' => ['verification', false, 'SA PO VO AU'],
        'admin.retail.review' => ['retail', true, 'SA PO VO QM RG'],
        'admin.tasks.view' => ['tasks', false, 'SA PO CS DO FM QM RG AU'],
        'admin.tasks.intervene' => ['tasks', true, 'SA PO RG'],
        'admin.live_ops.view' => ['ops', false, 'SA PO CS QM RG AU'],
        'admin.disputes.manage' => ['disputes', true, 'SA DO'],
        'admin.finance.invoices' => ['finance', true, 'SA FM'],
        'admin.finance.collections' => ['finance', true, 'SA FM'],
        'admin.finance.credit_limits' => ['finance', true, 'SA FM'],
        'admin.commission.rules' => ['finance', true, 'SA FM'],
        'admin.receivables.write_off' => ['finance', true, 'SA FM'],
        'admin.finance.view' => ['finance', false, 'SA FM AU'],
        'admin.risk.manage' => ['risk', true, 'SA PO DO QM'],
        'admin.quality.review' => ['quality', false, 'SA PO QM RG'],
        'admin.academy.manage' => ['academy', false, 'SA QM MK'],
        'admin.sop_templates.manage' => ['forms', false, 'SA PO QM'],
        'admin.support.manage' => ['support', false, 'SA PO CS'],
        'admin.notifications.broadcast' => ['notifications', true, 'SA PO MK'],
        'admin.referrals.manage' => ['growth', false, 'SA SL MK'],
        'admin.crm.manage' => ['growth', false, 'SA SL MK RG'],
        'admin.reports.view' => ['reports', false, 'SA PO FM SL QM MK RG AU'],
        'admin.settings.view' => ['settings', false, 'SA FM AU'],
        'admin.settings.manage' => ['settings', true, 'SA'],
        'admin.settings.manage_financial' => ['settings', true, 'SA FM'],
        'admin.roles.manage' => ['access', true, 'SA'],
        'admin.audit.view' => ['audit', false, 'SA AU'],
        'admin.system.health' => ['system', true, 'SA'],
    ];

    /** @return array<string, list<string>> role key => permission keys */
    public static function orgRolePermissions(): array
    {
        return self::expand(self::ORG_ROLES, self::ORG_PERMISSIONS);
    }

    public static function platformRolePermissions(): array
    {
        return self::expand(self::PLATFORM_ROLES, self::PLATFORM_PERMISSIONS);
    }

    private static function expand(array $roles, array $perms): array
    {
        $out = [];
        foreach ($roles as $code => [$key]) {
            $out[$key] = [];
        }
        foreach ($perms as $perm => [, , $codes]) {
            foreach (explode(' ', $codes) as $code) {
                $out[$roles[$code][0]][] = $perm;
            }
        }

        return $out;
    }
}
