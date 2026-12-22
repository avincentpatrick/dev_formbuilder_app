<?php

declare(strict_types=1);

use App\Enums\SectionRevisionKind;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * `form_section_revisions` — a section's history: who changed which setting, when, from what to what (M281, `R-ed3b1699`;
 * data-dictionary §45). The section sibling of `form_field_revisions` (`000148`).
 *
 * One row per save that changed something, never edited: append-only RLS (SELECT + INSERT), no `updated_at`, and
 * `created_at` set by Eloquent. Keyed by `lineage_id` (`000156`) within `form_id`, so the history survives publish and
 * renames; `section_key` records what the section was called at the time.
 *
 * ⛔ NO FOREIGN KEY TO `forms` OR `form_versions`, DELIBERATELY, for `000148`'s reason. The builder writes a revision
 * inside `updateSection()`, after the section row's lock and without the `forms` lock (§3.4); a foreign key would take
 * FOR KEY SHARE on the parent there, while publish holds `forms` FOR UPDATE and then locks every section — the opposite
 * order (the M91/M92 deadlock class `BuilderLockOrderTest` pins). Both columns are plain references; a revision outlives
 * an archived draft, which is what a history is for.
 *
 * Not the audit ledger (`docs/audit-compliance-logging-spec.md`: draft edits are not audited; the publish is).
 *
 * ⛔ ADDITIVE (`D137`): a new table; nothing existing is touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('form_section_revisions', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('tenant_id')->constrained('tenants')->cascadeOnDelete();
            $table->uuid('form_id');              // deliberately no FK — see above
            $table->uuid('form_version_id');      // the draft it was made in; deliberately no FK
            $table->uuid('lineage_id');           // form_sections.lineage_id
            $table->string('section_key');        // the key at the time
            $table->string('kind', 20);           // SectionRevisionKind
            $table->jsonb('changes');             // [{setting, before, after}], in the builder's shape
            $table->uuid('put_back_of')->nullable();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestampTz('created_at');    // set by Eloquent

            // tenant_id leads (ADR-0002 §D1); a history is always read for one section, newest first.
            $table->index(['tenant_id', 'form_id', 'lineage_id', 'created_at']);
        });

        $quoted = implode(', ', array_map(static fn (string $value): string => "'".$value."'", SectionRevisionKind::values()));

        DB::statement(
            'ALTER TABLE form_section_revisions ADD CONSTRAINT form_section_revisions_kind_check '
            .'CHECK (kind IN ('.$quoted.'))'
        );

        withTenantIsolation('form_section_revisions', 'append_only');
    }

    public function down(): void
    {
        Schema::dropIfExists('form_section_revisions');
    }
};
