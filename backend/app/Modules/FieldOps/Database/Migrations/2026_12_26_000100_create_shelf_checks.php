<?php

use App\Modules\FieldOps\Database\Seeders\SopTemplateSeeder;
use App\Modules\FieldOps\Services\ShelfChecks;
use App\Modules\Marketplace\Models\Assignment;
use App\Modules\Settings\Services\Settings;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Shelf condition report (ADR-073): per-product checks taken from submitted forms, and the product list frozen on a booking. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('assignments', fn (Blueprint $t) => $t->json('form_products')->nullable()->after('sop_version_id'));

        Schema::create('shelf_checks', function (Blueprint $t) {
            $t->id();
            $t->foreignId('form_response_id')->constrained()->restrictOnDelete();
            $t->foreignId('assignment_id')->constrained()->restrictOnDelete();
            $t->foreignId('task_id')->constrained()->restrictOnDelete();
            $t->foreignId('organization_id')->constrained()->restrictOnDelete();
            $t->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();   // NULL = the shelf as a whole
            $t->boolean('on_shelf')->nullable();
            $t->string('stock_level', 10)->nullable();   // full, partial, empty
            $t->unsignedBigInteger('price_iqd')->nullable();
            $t->unsignedBigInteger('reference_price_iqd')->nullable();   // the product's reference price when the work was submitted
            $t->boolean('planogram_match')->nullable();
            $t->timestamp('checked_at')->nullable();
            $t->unique(['form_response_id', 'product_id']);
            $t->index(['organization_id', 'checked_at']);
        });

        // Servers are seeded once, so ones already running get the new template and setting here. Fresh ones get them from the seeders.
        if (DB::table('sop_templates')->whereNull('organization_id')->where('key', 'merchandising')->exists()) {
            (new SopTemplateSeeder)->run();
        }
        if (DB::table('settings')->exists()) {
            DB::table('settings')->insertOrIgnore(['key' => 'reports.price_tolerance_pct', 'value' => '0', 'value_type' => 'int', 'status' => 'proposed', 'category' => 'reports',
                'allows_org_override' => true, 'is_financial' => false, 'version' => 1, 'created_at' => now(), 'updated_at' => now()]);
            app(Settings::class)->flush();
        }

        // Work already submitted with the older templates. Its reference price is today's: the one of that day was not kept.
        $checks = app(ShelfChecks::class);
        DB::table('form_responses')->where('status', 'submitted')->orderBy('id')->each(function ($r) use ($checks) {
            $a = Assignment::findOrFail($r->assignment_id);
            $a->form_products = ShelfChecks::snapshot((int) $a->task_id);   // in memory only
            $checks->record((int) $r->id, $a, (int) DB::table('tasks')->where('id', $a->task_id)->value('organization_id'), json_decode($r->answers, true) ?? []);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shelf_checks');
        Schema::table('assignments', fn (Blueprint $t) => $t->dropColumn('form_products'));
    }
};
