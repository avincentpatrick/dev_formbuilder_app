<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FieldType;
use App\Enums\IndexedDataType;
use App\Enums\RequiredMode;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidv7;
use App\Models\Concerns\TenantScoped;
use App\Support\Forms\AnswerLimits;
use App\Support\Forms\GridRules;
use App\Support\Migrations\BuilderRevisionTriggers;
use Database\Factories\FormFieldFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The center of the schema (data-dictionary §5). Content child of form_versions (draft_child RLS
 * shape). `key` is unique per version; `form_section_id` NULL = ungrouped top-level field.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $form_version_id
 * @property ?string $form_section_id
 * @property string $key
 * @property FieldType $field_type
 * @property array<string, mixed> $config
 * @property string $label
 * @property ?array<string, string> $label_translations
 * @property ?string $hint
 * @property ?array<string, string> $hint_translations
 * @property ?string $placeholder
 * @property ?string $relevant_expression
 * @property int $sequence
 * @property ?int $section_sequence
 * @property RequiredMode $is_required
 * @property ?IndexedDataType $indexed_data_type
 * @property bool $is_queryable
 * @property bool $is_pii
 * @property bool $is_sensitive
 * @property string $lineage_id the question's identity across versions and renames (M188, `R-3894369d`): the database's
 *                              `gen_random_uuid()` on insert, carried by `replicate()`, never mass-assigned
 * @property int $revision the builder's save token (M276, `R-9511b200`): moved by database triggers on every content
 *                         write, never mass-assigned ({@see BuilderRevisionTriggers})
 */
class FormField extends Model implements TenantScoped
{
    use BelongsToTenant;

    /** @use HasFactory<FormFieldFactory> */
    use HasFactory;

    use HasUuidv7;

    protected $fillable = [
        'tenant_id',
        'form_version_id',
        'form_section_id',
        'key',
        'field_type',
        'config',
        'label',
        'label_translations',
        'hint',
        'hint_translations',
        'placeholder',
        'default_value',
        'default_value_is_expression',
        'is_required',
        'relevant_expression',
        'appearance',
        'sequence',
        'section_sequence',
        'is_pii',
        'is_sensitive',
        'is_queryable',
        'indexed_data_type',
        'created_by',
        'updated_by',
    ];

    /**
     * The three flags' defaults — the columns' own (`false`, `2026_07_06_000205_create_form_fields_table.php`).
     *
     * ⛔ INCREMENT M125, FOUND THROUGH THE REAL SERVER: without them a field fresh from `create()` carries NULL in memory,
     * because Eloquent never reads back a database default. The builder's create response therefore handed the client
     * `null` for all three; the client sends a row back as it was given, and `UpdateFieldRequest` refuses null as not
     * boolean — so the first edit of EVERY newly added question failed 422 until a reload. `FieldCreateRoundTripTest`
     * saves a create response straight back, which is the only shape of test that can see it.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'is_pii' => false,
        'is_sensitive' => false,
        'is_queryable' => false,
        // M134 (`R-6d7b9ff7`) — the builder now sends this key back on every save, so a fresh row must hold it too.
        'default_value_is_expression' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'field_type' => FieldType::class,
            'is_required' => RequiredMode::class,
            'indexed_data_type' => IndexedDataType::class,
            'config' => 'array',
            'label_translations' => 'array',
            'hint_translations' => 'array',
            'default_value_is_expression' => 'boolean',
            'sequence' => 'integer',
            'section_sequence' => 'integer',
            'revision' => 'integer',
            'is_pii' => 'boolean',
            'is_sensitive' => 'boolean',
            'is_queryable' => 'boolean',
        ];
    }

    /** @return BelongsTo<FormVersion, $this> */
    public function version(): BelongsTo
    {
        return $this->belongsTo(FormVersion::class, 'form_version_id');
    }

    /** @return BelongsTo<FormSection, $this> */
    public function section(): BelongsTo
    {
        return $this->belongsTo(FormSection::class, 'form_section_id');
    }

    /** @return HasMany<FormFieldValidation, $this> */
    public function validations(): HasMany
    {
        return $this->hasMany(FormFieldValidation::class, 'form_field_id');
    }

    /**
     * M246: a grid's own rules — its rows' and columns' conditions ({@see GridRules::sites()}); [] for any other type.
     *
     * @return list<array{expression: string, rule: 'row'|'column'|'needed'|'required', row: ?string, column: ?string, row_scope: bool}>
     */
    public function gridRuleSites(): array
    {
        return GridRules::sites($this->field_type, $this->config);
    }

    /**
     * M243 (`R-1da063f4`): this question's answer limits, as the respondent's screen and the publish gate read them — the
     * word limits on a type that takes them, the choice limits and "only answer" values on one that takes those — or null
     * when it has none. Each limit is read by {@see AnswerLimits::bound()}, the engines' own rule.
     *
     * @return array{words: array{min: ?int, max: ?int}|null, choices: array{min: ?int, max: ?int}|null, exclusive: list<string>}|null
     */
    public function answerLimits(): ?array
    {
        $config = $this->config;
        $type = $this->field_type;

        $words = $type->takesWordLimits() ? AnswerLimits::pair($config, AnswerLimits::MIN_WORDS, AnswerLimits::MAX_WORDS) : null;
        $choices = $type->takesChoiceLimits() ? AnswerLimits::pair($config, AnswerLimits::MIN_CHOICES, AnswerLimits::MAX_CHOICES) : null;
        $exclusive = $type->takesChoiceLimits() ? array_map(strval(...), array_keys(AnswerLimits::exclusiveOptions($config))) : [];

        return $words === null && $choices === null && $exclusive === []
            ? null
            : ['words' => $words, 'choices' => $choices, 'exclusive' => $exclusive];
    }
}
