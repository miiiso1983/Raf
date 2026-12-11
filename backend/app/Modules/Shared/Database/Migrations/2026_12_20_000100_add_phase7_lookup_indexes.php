<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 7 performance audit: reference columns that are filtered or joined on but had no index. */
return new class extends Migration
{
    private const INDEXES = [
        'approval_decisions' => ['membership_id'],
        'campaigns' => ['brand_id'],
        'membership_roles' => ['scope_type', 'scope_id'],
        'ratings' => ['hidden_by_dispute_id'],
        'reliability_exclusions' => ['dispute_id'],
        'risk_signals' => ['risk_case_id'],
        'task_slots' => ['current_assignment_id'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $cols) {
            Schema::table($table, fn (Blueprint $t) => $t->index($cols, $table.'_'.implode('_', $cols).'_p7'));
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $cols) {
            Schema::table($table, fn (Blueprint $t) => $t->dropIndex($table.'_'.implode('_', $cols).'_p7'));
        }
    }
};
