<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `form_sections.lineage_id` — one section's identity across its versions and its renames (M281, `R-ed3b1699`;
 * data-dictionary §4). `000147` did the same for questions.
 *
 * A section's history (`form_section_revisions`, `000157`) cannot be keyed by the section key, which the builder renames,
 * nor by the id: publish clones every section into the next draft with the same key and a NEW id (`SchemaTreeCloner`).
 * This column is what the clone carries — `replicate()` copies it — so a section keeps its history through every publish
 * and through a restore of a version cut after this. A copied section is a new section and gets a new one
 * (`DraftCopier::copySection()` leaves it behind).
 *
 * A DATABASE-SIDE `gen_random_uuid()`, as `form_fields.lineage_id`: Postgres evaluates a volatile default once per row
 * when the column is added, so every existing row gets its own, and every path that inserts a section gets one with no
 * write through the draft guard.
 *
 * ⛔ ADDITIVE ONLY (`D137`): a new column; no row is updated, nothing is dropped.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_sections', function (Blueprint $table): void {
            $table->uuid('lineage_id')->default(DB::raw('gen_random_uuid()'));
        });
    }

    public function down(): void
    {
        Schema::table('form_sections', function (Blueprint $table): void {
            $table->dropColumn('lineage_id');
        });
    }
};
