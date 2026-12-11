<?php

declare(strict_types=1);

use App\Support\Migrations\BuilderRevisionTriggers;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * M276 (`R-9511b200`, `R-4b2ff279`) — a question's and a section's REVISION, the builder's save token from now on.
 *
 * Additive: one integer column on each table, `0` on every existing row, and the triggers that move it
 * ({@see BuilderRevisionTriggers}, where the reasons are). `updated_at` stays what it was; the builder still accepts a
 * page's old timestamp token while it matches, so a page open across the deploy keeps saving.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('form_fields', function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(0);
        });

        Schema::table('form_sections', function (Blueprint $table): void {
            $table->unsignedInteger('revision')->default(0);
        });

        BuilderRevisionTriggers::apply();
    }

    public function down(): void
    {
        BuilderRevisionTriggers::drop();

        Schema::table('form_sections', function (Blueprint $table): void {
            $table->dropColumn('revision');
        });

        Schema::table('form_fields', function (Blueprint $table): void {
            $table->dropColumn('revision');
        });
    }
};
