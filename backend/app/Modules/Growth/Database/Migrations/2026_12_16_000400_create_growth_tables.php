<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Phase 6 — Referrals (REQ-REF-001, no wallet, rewards only after qualification) and a simple CRM (REQ-CRM-001). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('referral_programs', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->json('name');
            $t->string('audience', 12);                 // worker (a worker invites workers), organization (anyone invites a company)
            $t->json('qualification');                  // {type: approved_tasks, count} | {type: first_invoice_paid}
            $t->json('reward');                         // {type: commission_discount, pct, months} | {type: non_cash, description}
            $t->string('status', 12)->default('active');   // active, paused, ended
            $t->date('starts_on');
            $t->date('ends_on')->nullable();
            $t->foreignId('created_by_user_id')->constrained('users');
            $t->timestamps();
        });
        Schema::create('referral_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 16)->unique();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('organization_id')->nullable()->constrained();   // a company's own code (invites other companies)
            $t->timestamp('created_at')->useCurrent();
            $t->unique(['user_id', 'organization_id']);
        });
        Schema::create('referrals', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('referral_program_id')->constrained();
            $t->foreignId('referral_code_id')->constrained();
            $t->foreignId('referrer_user_id')->constrained('users');
            $t->foreignId('referrer_organization_id')->nullable()->constrained('organizations');
            $t->foreignId('referee_user_id')->nullable()->unique()->constrained('users');
            $t->foreignId('referee_organization_id')->nullable()->unique()->constrained('organizations');
            $t->string('status', 14)->default('pending');   // pending, qualified, rewarded, review, rejected
            $t->json('flags')->nullable();                  // fraud checks that sent it to review
            $t->timestamp('qualified_at')->nullable();
            $t->foreignId('decided_by')->nullable()->constrained('users');
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });
        Schema::create('referral_rewards', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('referral_id')->unique()->constrained();
            $t->foreignId('beneficiary_user_id')->nullable()->constrained('users');
            $t->foreignId('beneficiary_organization_id')->nullable()->constrained('organizations');
            $t->string('kind', 24);                    // commission_discount, non_cash
            $t->json('details');
            $t->foreignId('commission_rule_id')->nullable()->constrained();   // draft rule a second finance user activates
            $t->string('status', 14)->default('pending');   // pending, fulfilled, cancelled
            $t->timestamp('fulfilled_at')->nullable();
            $t->timestamps();
        });

        Schema::create('crm_leads', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->string('company_name', 200);
            $t->string('sector', 40)->nullable();
            $t->foreignId('governorate_id')->nullable()->constrained();
            $t->string('source', 30)->nullable();        // referral, event, inbound, outbound, other
            $t->string('stage', 14)->default('new');      // new, contacted, qualified, proposal, negotiation, won, lost
            $t->foreignId('owner_user_id')->nullable()->constrained('users');
            $t->unsignedInteger('expected_monthly_tasks')->nullable();
            $t->date('next_follow_up_on')->nullable();
            $t->foreignId('converted_organization_id')->nullable()->constrained('organizations');
            $t->timestamp('won_at')->nullable();
            $t->string('lost_reason', 500)->nullable();
            $t->unsignedInteger('lock_version')->default(0);
            $t->timestamps();
            $t->index(['stage', 'next_follow_up_on']);
        });
        Schema::create('crm_contacts', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('crm_lead_id')->constrained()->cascadeOnDelete();
            $t->string('name', 120);
            $t->string('role', 80)->nullable();
            $t->text('phone_enc')->nullable();           // personal data, encrypted at rest
            $t->text('email_enc')->nullable();
            $t->timestamps();
        });
        Schema::create('crm_activities', function (Blueprint $t) {
            $t->id();
            $t->foreignId('crm_lead_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 14);                       // note, call, meeting, email, stage, offer
            $t->text('body')->nullable();
            $t->json('data')->nullable();
            $t->foreignId('actor_user_id')->constrained('users');
            $t->timestamp('created_at')->useCurrent();
        });
        Schema::create('crm_offers', function (Blueprint $t) {
            $t->id();
            $t->ulid('ulid')->unique();
            $t->foreignId('crm_lead_id')->constrained()->cascadeOnDelete();
            $t->string('title', 200);
            $t->decimal('commission_pct', 6, 2)->nullable();
            $t->unsignedInteger('free_tasks')->nullable();
            $t->text('terms')->nullable();
            $t->date('valid_until')->nullable();
            $t->string('status', 12)->default('draft');   // draft, sent, accepted, rejected, expired
            $t->foreignId('created_by_user_id')->constrained('users');
            $t->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['crm_offers', 'crm_activities', 'crm_contacts', 'crm_leads', 'referral_rewards', 'referrals', 'referral_codes', 'referral_programs'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
