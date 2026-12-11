<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 4 — financial operations (FINANCIAL_RULES.md, DATABASE_ERD §9–10).
 * Two separate ledgers: worker receivables (money moves directly between the parties, RafGo only records it)
 * and platform revenue (commission → invoices → collections). Money is whole IQD in BIGINT; rates are DECIMAL(9,4).
 */
return new class extends Migration
{
    public function up(): void
    {
        // ---- Worker side (recorded only) ----
        Schema::create('worker_receivables', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('task_slot_id')->constrained();
            $t->foreignId('assignment_id')->unique()->constrained();   // one per booking: approved work, or a cancelled booking's compensation
            $t->foreignId('organization_id')->constrained();
            $t->foreignId('worker_profile_id')->constrained();
            $t->char('currency', 3)->default('IQD');
            $t->bigInteger('total_iqd')->default(0);
            $t->bigInteger('recorded_paid_iqd')->default(0);
            $t->bigInteger('confirmed_paid_iqd')->default(0);
            $t->string('status', 30)->default('payment_pending');   // payment_pending, partially_paid, receipt_confirmation_pending, paid, written_off
            $t->string('payment_term', 20);
            $t->timestamp('due_at')->nullable();
            $t->boolean('overdue')->default(false);
            $t->boolean('dispute_open')->default(false);
            $t->timestamp('closed_at')->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['organization_id', 'status', 'due_at']);
            $t->index(['worker_profile_id', 'status']);
        });

        Schema::create('receivable_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('receivable_id')->constrained('worker_receivables');
            $t->string('kind', 30);              // agreed, overtime, cancellation_compensation, adjustment, write_off
            $t->bigInteger('amount_iqd');        // signed for adjustments
            $t->string('source_type', 30);
            $t->unsignedBigInteger('source_id');
            $t->string('note', 500)->nullable();
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['receivable_id', 'kind', 'source_type', 'source_id'], 'receivable_line_once');
        });

        Schema::create('direct_payment_records', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('receivable_id')->constrained('worker_receivables');
            $t->foreignId('recorded_by_user_id')->constrained('users');
            $t->bigInteger('amount_iqd');        // a void is a new row with the negative amount
            $t->string('method', 20);            // cash, bank_transfer, zaincash, qi_card, other
            $t->date('paid_on');
            $t->string('reference', 120)->nullable();
            $t->string('note', 500)->nullable();
            $t->foreignId('voids_record_id')->nullable()->unique()->constrained('direct_payment_records');
            $t->string('idempotency_key', 64);
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['receivable_id', 'idempotency_key']);
        });

        Schema::create('payment_confirmations', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('receivable_id')->constrained('worker_receivables');
            $t->foreignId('direct_payment_record_id')->nullable()->unique()->constrained();
            $t->foreignId('worker_user_id')->constrained('users');
            $t->bigInteger('confirmed_amount_iqd');
            $t->string('outcome', 20);           // confirmed_full, confirmed_partial, not_received
            $t->string('note', 500)->nullable();
            $t->string('idempotency_key', 64);
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['receivable_id', 'idempotency_key']);
        });

        // Generic dispute table (Dispute Center arrives in Phase 6); Phase 4 uses type = payment.
        Schema::create('disputes', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('type', 20);
            $t->foreignId('task_slot_id')->nullable()->constrained();
            $t->foreignId('receivable_id')->nullable()->constrained('worker_receivables');
            $t->foreignId('opened_by_user_id')->constrained('users');
            $t->string('against_party_type', 20);
            $t->bigInteger('claim_amount_iqd')->nullable();
            $t->string('reason', 1000);
            $t->string('status', 20)->default('open');   // open, resolved
            $t->json('decision')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
            $t->index(['type', 'status']);
        });
        DB::statement("ALTER TABLE disputes ADD COLUMN open_key BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status = 'open', receivable_id, NULL)) STORED, ADD UNIQUE KEY dispute_one_open_per_receivable (open_key)");

        Schema::create('receivable_write_offs', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('receivable_id')->constrained('worker_receivables');
            $t->bigInteger('amount_iqd');
            $t->string('reason', 1000);
            $t->foreignId('requested_by')->constrained('users');
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->string('status', 20)->default('pending');   // pending, approved, declined
            $t->timestamp('decided_at')->nullable();
            $t->timestamps();
        });
        DB::statement("ALTER TABLE receivable_write_offs ADD COLUMN pending_key BIGINT UNSIGNED GENERATED ALWAYS AS (IF(status = 'pending', receivable_id, NULL)) STORED, ADD UNIQUE KEY write_off_one_pending (pending_key)");

        // ---- Platform revenue ----
        Schema::create('commission_rules', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('name', 120);
            $t->string('rule_type', 20);          // exemption, promotional, organization, retailer, service, volume_tier
            $t->string('calc', 12);               // percentage, fixed, tiers, zero
            $t->decimal('rate_pct', 9, 4)->nullable();
            $t->bigInteger('fixed_iqd')->nullable();
            $t->json('tiers')->nullable();        // [{min_slots, rate_pct}]
            $t->foreignId('organization_id')->nullable()->constrained();
            $t->foreignId('retail_location_id')->nullable()->constrained();
            $t->foreignId('service_type_id')->nullable()->constrained();
            $t->timestamp('valid_from');
            $t->timestamp('valid_to')->nullable();
            $t->string('status', 12)->default('draft');   // draft, active, retired
            $t->foreignId('created_by')->constrained('users');
            $t->foreignId('approved_by')->nullable()->constrained('users');
            $t->timestamp('approved_at')->nullable();
            $t->string('notes', 500)->nullable();
            $t->timestamps();
            $t->index(['status', 'rule_type', 'valid_from']);
        });

        Schema::create('commission_snapshots', function (Blueprint $t) {
            $t->id();
            $t->foreignId('assignment_id')->unique()->constrained();
            $t->foreignId('organization_id')->constrained();
            $t->string('rule_ulid', 26)->nullable();
            $t->string('rule_type', 20);          // default or the rule type that won
            $t->string('payer_model', 12);
            $t->bigInteger('base_iqd');
            $t->decimal('rate_pct', 9, 4)->nullable();
            $t->bigInteger('fixed_iqd')->nullable();
            $t->bigInteger('computed_iqd');
            $t->bigInteger('requester_share_iqd');
            $t->bigInteger('worker_share_iqd');
            $t->string('rounding', 20);
            $t->timestamp('computed_at');
        });

        Schema::create('commission_records', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('task_slot_id')->constrained();
            $t->foreignId('assignment_id')->constrained();
            $t->foreignId('organization_id')->constrained();
            $t->string('kind', 12);               // task, overtime, adjustment
            $t->string('source_key', 40);
            $t->bigInteger('base_iqd');
            $t->decimal('rate_pct', 9, 4)->nullable();
            $t->bigInteger('amount_iqd');
            $t->string('payer_model', 12);
            $t->timestamp('earned_at');
            $t->char('period', 7);
            $t->unsignedBigInteger('invoice_line_id')->nullable();
            $t->foreignId('reverses_id')->nullable()->constrained('commission_records');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['task_slot_id', 'kind', 'source_key'], 'commission_once');
            $t->index(['organization_id', 'period', 'invoice_line_id']);
        });

        Schema::create('document_sequences', function (Blueprint $t) {
            $t->string('name', 20)->primary();     // INV-202612, CN-202612
            $t->unsignedInteger('last_value')->default(0);
        });

        Schema::create('invoices', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('number', 30)->unique();
            $t->foreignId('organization_id')->constrained();
            $t->string('kind', 15)->default('regular');   // regular, supplementary
            $t->char('period', 7);
            $t->unsignedSmallInteger('sequence_in_period')->default(1);
            $t->date('issue_date');
            $t->date('due_date');
            $t->bigInteger('subtotal_iqd');
            $t->bigInteger('discount_iqd')->default(0);
            $t->decimal('tax_rate_pct', 9, 4)->nullable();
            $t->bigInteger('tax_iqd')->default(0);
            $t->bigInteger('total_iqd');
            $t->bigInteger('credited_iqd')->default(0);
            $t->bigInteger('paid_iqd')->default(0);
            $t->string('status', 20)->default('issued');   // issued, partially_paid, paid, void
            $t->json('issuer');                   // legal entity details at issue time (OD-19)
            $t->timestamp('issued_at');
            $t->timestamps();
            $t->unique(['organization_id', 'period', 'kind', 'sequence_in_period'], 'invoice_once_per_period');
            $t->index(['organization_id', 'status', 'due_date']);
        });

        Schema::create('invoice_lines', function (Blueprint $t) {
            $t->id();
            $t->foreignId('invoice_id')->constrained();
            $t->foreignId('commission_record_id')->nullable()->unique()->constrained();
            $t->json('description');
            $t->unsignedInteger('quantity')->default(1);
            $t->bigInteger('unit_iqd');
            $t->bigInteger('amount_iqd');
            $t->string('task_ulid', 26)->nullable();
            $t->char('earned_period', 7)->nullable();
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('credit_notes', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('number', 30)->unique();
            $t->foreignId('invoice_id')->constrained();
            $t->foreignId('organization_id')->constrained();
            $t->bigInteger('amount_iqd');
            $t->string('reason', 1000);
            $t->foreignId('issued_by')->constrained('users');
            $t->timestamp('issued_at');
        });

        Schema::create('platform_collections', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('organization_id')->constrained();
            $t->bigInteger('amount_iqd');
            $t->string('method', 20);             // cash, bank_transfer, cheque, zaincash, qi_card
            $t->date('received_on');
            $t->string('reference', 120)->nullable();
            $t->foreignId('recorded_by')->constrained('users');
            $t->string('idempotency_key', 64)->unique();
            $t->timestamp('created_at')->useCurrent();
            $t->index(['organization_id', 'received_on']);
        });

        Schema::create('collection_allocations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('collection_id')->constrained('platform_collections');
            $t->foreignId('invoice_id')->constrained();
            $t->bigInteger('amount_iqd');
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['collection_id', 'invoice_id']);
        });

        Schema::create('credit_limits', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->unique()->constrained();
            $t->bigInteger('limit_iqd');
            $t->string('policy', 30);             // block_publish_and_confirm, block_confirm, warn_only
            $t->foreignId('set_by')->nullable()->constrained('users');
            $t->timestamp('set_at')->nullable();
            $t->string('notes', 500)->nullable();
            $t->timestamps();
        });

        Schema::create('credit_limit_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->bigInteger('limit_iqd');
            $t->string('policy', 30);
            $t->foreignId('set_by')->constrained('users');
            $t->string('reason', 500);
            $t->timestamp('created_at')->useCurrent();
        });

        Schema::create('credit_reservations', function (Blueprint $t) {
            $t->id();
            $t->foreignId('organization_id')->constrained();
            $t->foreignId('assignment_id')->unique()->constrained();
            $t->bigInteger('amount_iqd');
            $t->string('status', 12)->default('reserved');   // reserved, converted, released
            $t->string('released_reason', 40)->nullable();
            $t->timestamps();
            $t->index(['organization_id', 'status']);
        });

        Schema::create('billing_runs', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->char('period', 7);
            $t->foreignId('started_by')->nullable()->constrained('users');
            $t->unsignedInteger('invoices_created')->default(0);
            $t->unsignedInteger('lines_created')->default(0);
            $t->timestamp('created_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['billing_runs', 'credit_reservations', 'credit_limit_history', 'credit_limits', 'collection_allocations', 'platform_collections',
            'credit_notes', 'invoice_lines', 'invoices', 'document_sequences', 'commission_records', 'commission_snapshots', 'commission_rules',
            'receivable_write_offs', 'disputes', 'payment_confirmations', 'direct_payment_records', 'receivable_lines', 'worker_receivables'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
