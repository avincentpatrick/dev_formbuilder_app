<?php

declare(strict_types=1);

namespace App\Models;

use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidv7;
use App\Models\Concerns\TenantScoped;
use App\Support\Migrations\BuilderRevisionTriggers;
use Database\Factories\FormSectionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Groups fields within one form_version, optionally a repeat group (data-dictionary §4). Content child
 * of form_versions (draft_child RLS shape). `key` is stable across versions, unique per version.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $form_version_id
 * @property string $lineage_id the section's identity across versions and renames (M281, `R-ed3b1699`): the database's
 *                              `gen_random_uuid()` on insert, carried by `replicate()`, never mass-assigned
 * @property string $key
 * @property string $label
 * @property ?array<string, string> $label_translations
 * @property ?string $description
 * @property ?array<string, string> $description_translations
 * @property int $sequence
 * @property bool $is_repeatable
 * @property int|null $min_instances
 * @property int|null $max_instances
 * @property string|null $relevant_expression
 * @property string|null $chapter
 * @property ?array<string, string> $chapter_translations
 * @property string|null $progress_label
 * @property int $revision the builder's save token (M276, `R-9511b200`): moved by database triggers on every content
 *                         write, never mass-assigned ({@see BuilderRevisionTriggers})
 */
class FormSection extends Model implements TenantScoped
{
    use BelongsToTenant;

    /** @use HasFactory<FormSectionFactory> */
    use HasFactory;

    use HasUuidv7;

    protected $fillable = [
        'tenant_id',
        'form_version_id',
        'key',
        'label',
        'label_translations',
        'description',
        'description_translations',
        'sequence',
        'icon',
        'color',
        'is_repeatable',
        'min_instances',
        'max_instances',
        // M185 (`R-0a7275ce`): `table` draws a repeatable section as a table; null is the cards.
        'repeat_layout',
        // M247 (`D231`): `wide` widens the respondent's page while this section is on screen; null is the reading width.
        'page_width',
        // M249 (`progress-chapters`, `D233`): the name of the chapter this section STARTS (null starts none), its names per
        // language (XLSForm import only), and a short name for its page on the progress bar in place of its title.
        'chapter',
        'chapter_translations',
        'progress_label',
        'relevant_expression',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'label_translations' => 'array',
            'description_translations' => 'array',
            'chapter_translations' => 'array',
            'sequence' => 'integer',
            'revision' => 'integer',
            'is_repeatable' => 'boolean',
            'min_instances' => 'integer',
            'max_instances' => 'integer',
        ];
    }

    /** @return BelongsTo<FormVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(FormVersion::class, 'form_version_id');
    }

    /** @return HasMany<FormField, $this> */
    public function fields(): HasMany
    {
        return $this->hasMany(FormField::class, 'form_section_id');
    }
}
