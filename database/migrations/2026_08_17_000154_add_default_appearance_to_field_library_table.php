<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A library question's appearance — M262 (`R-f8893952`): a question saved to the library with a layout ("Side by side",
 * "In columns") came back one per line, because `field_library` had nowhere to keep it. Sized and typed like
 * `form_fields.appearance` (`varchar(60)`, nullable, no CHECK): that column holds ODK appearances an XLSForm import kept
 * verbatim as well as the layouts the builder offers (`FieldAppearance`), and a library copy keeps whichever it was given.
 *
 * A column rather than a key inside `default_config`: the materializer copies `default_config` into the new field's
 * `config` verbatim, so a key there would land in the question's config. No new policy: `field_library`'s widened
 * nullable-global policies cover a new column. Exported in a tenant extract like the other `default_*` columns.
 *
 * ⛔ ADDITIVE ONLY (`D137`): a nullable column with no default, nothing rewritten, no row touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_library', function (Blueprint $table): void {
            $table->string('default_appearance', 60)->nullable()->after('default_validations');
        });
    }

    public function down(): void
    {
        Schema::table('field_library', function (Blueprint $table): void {
            $table->dropColumn('default_appearance');
        });
    }
};
