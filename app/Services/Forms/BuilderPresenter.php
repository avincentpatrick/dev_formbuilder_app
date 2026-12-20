<?php

declare(strict_types=1);

namespace App\Services\Forms;

use App\Enums\ComparisonOperator;
use App\Enums\FieldAppearance;
use App\Enums\FieldType;
use App\Enums\IndexedDataType;
use App\Enums\OperandKind;
use App\Enums\PipingEligibility;
use App\Enums\RequiredMode;
use App\Enums\ValidationRuleType;
use App\Enums\ValueShape;
use App\Models\FieldLibrary;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormFieldValidation;
use App\Models\FormSection;
use App\Models\FormVersion;
use App\Models\User;
use App\Support\Forms\OtherSpecify;
use DateTimeZone;
use Illuminate\Support\Collection;

/**
 * Read model for the interactive builder (Increment D4a). Hydrates the form's current draft version into
 * the flat, id-stable shape the Vue builder edits — plus the palette catalog (all 31 field types grouped
 * by category, from the {@see FieldType} enum, the single source) and the enum option lists the config
 * panels bind to. `version` on each row is the optimistic-concurrency token ({@see FormBuilderService::rowVersion}).
 */
final class BuilderPresenter
{
    /**
     * The share block moved to {@see FormSharePresenter} in J2b, unchanged, because the form hub needs the
     * same payload and two encodings of "what is this form's public link" is J1e's audit-export defect over
     * again. `BuilderRoutesTest` and `ShareModal.test.ts` pass unedited, which is the proof it moved nothing.
     */
    public function __construct(
        private readonly FormSharePresenter $share,
        private readonly FormSettingsPresenter $settings,
        private readonly LinkedChoiceService $linkedChoices,
        private readonly PsgcLists $psgc,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Form $form, ?User $viewer = null): array
    {
        $draft = $form->draft_version_id !== null
            ? FormVersion::query()->whereKey($form->draft_version_id)->first()
            : null;

        $sections = $draft
            ? $draft->sections()->orderBy('sequence')->get()->map(fn (FormSection $s) => $this->section($s))->all()
            : [];

        $validationsByField = $draft
            ? $draft->validations()->orderBy('sequence')->get()->groupBy('form_field_id')
            : collect();
        $fieldKeyById = $draft ? $draft->fields()->pluck('key', 'id') : collect();

        $fields = $draft
            ? $draft->fields()->orderBy('sequence')->get()
                ->map(fn (FormField $f) => $this->field($f, $validationsByField->get($f->id), $fieldKeyById))
                ->all()
            : [];

        // M130 — the viewer, for the destination picker's list of forms they may open (FormSettingsPresenter).
        $settings = $this->settings->form($form, $viewer);

        return [
            // `id` and `status` are the builder's own. Every other key belongs to a settings section and comes
            // from {@see FormSettingsPresenter}, which the form hub's Settings tab reads too (M129, `D63`), in
            // the order these keys always had.
            'form' => [
                'id' => $form->id,
                'title' => $settings['title'],
                'description' => $settings['description'],
                'status' => $form->status->value,
                ...array_diff_key($settings, ['title' => true, 'description' => true]),
            ],
            'share' => $this->share->present($form),
            'draft' => $draft ? [
                'id' => $draft->id,
                'version_number' => $draft->version_number,
            ] : null,
            'sections' => $sections,
            'fields' => $fields,
            'palette' => $this->palette(),
            'enums' => $this->enums(),
            'library' => $this->libraryList(),
            // The canonical IANA identifier list for the Schedule modal's timezone <select> (Increment H12b).
            // Sourced server-side so every option is guaranteed to pass UpdateFormScheduleRequest's
            // Rule::in(DateTimeZone::listIdentifiers()) — a client-built list could drift and 422.
            'timezones' => DateTimeZone::listIdentifiers(),
            // M129 — the Scanning section's facts, or null where this workspace cannot scan (the PATCH route's
            // gates). An OPTIONAL prop on the client, so a builder fixture without it still type-checks.
            'ocr_scanning' => $this->settings->ocrScanning($form),
            // M132 (`R-bf49e4c1`) — the Files section's list: the draft's reference files. Optional on the client too.
            'reference_files' => $this->settings->referenceFiles($form),
            // M132 (`R-b7bc5149`) — the Automations section, as this viewer may see it.
            'automations' => $this->settings->automations($form, $viewer),
            // M133 (`R-5da4a30f`) — the Data sharing section, or null for a viewer who cannot read the responses (`D87`).
            'data_sharing' => $this->settings->dataSharing($form, $viewer),
            // M133 (`R-5da4a30f`) — the forms a choice question may take its choices from, each with the questions it
            // shares, as this author may read them. Optional on the client: a fixture without it offers none.
            'linkable_sources' => $this->linkedChoices->linkableSources($form, $viewer),
            // M186 (`R-70c7673a`) — the built-in Philippine places this server holds (the quarter, each level's count), or
            // null before a deploy has copied them in. Optional on the client: without it the Levels tab offers no preset.
            'psgc' => $this->psgc->summary(),
            // M245 (`R-d0bbb7bb`) — the draft's glossary, so the preview opens a marked word's meaning and the Content tab
            // names a word no term matches. Optional on the client: a fixture without it has no glossary.
            'glossary' => $form->draft_version_id === null ? [] : FormGlossaryService::snapshotOf($form->draft_version_id),
        ];
    }

    /**
     * The question-library picker data (Increment G9b): the tenant's own + all platform items, active only,
     * "popular" first. RLS returns own + platform from a plain `query()`; delivered as an Inertia prop
     * (the builder's fetch sidecar has no GET) alongside `palette`/`enums`, refetchable via `forms.library-items`.
     *
     * @return list<array<string, mixed>>
     */
    public function libraryList(): array
    {
        return array_values(
            FieldLibrary::query()
                ->where('is_active', true)
                ->orderByDesc('usage_count')
                ->orderByDesc('id')
                ->get()
                ->map(fn (FieldLibrary $item): array => $this->libraryItem($item))
                ->all()
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function libraryItem(FieldLibrary $item): array
    {
        return [
            'id' => $item->id,
            'name' => $item->name,
            'description' => $item->description,
            'category' => $item->category,
            'field_type' => $item->field_type,
            'usage_count' => $item->usage_count,
            'is_platform' => $item->tenant_id === null,
        ];
    }

    /**
     * @param  Collection<int, FormFieldValidation>|null  $validations
     * @param  Collection<int|string, string>  $fieldKeyById
     * @return array<string, mixed>
     */
    public function field(FormField $field, $validations = null, $fieldKeyById = null): array
    {
        $validations ??= $field->validations()->orderBy('sequence')->get();
        $fieldKeyById ??= FormField::query()->where('form_version_id', $field->form_version_id)->pluck('key', 'id');

        return [
            'id' => $field->id,
            'form_section_id' => $field->form_section_id,
            'key' => $field->key,
            'field_type' => $field->field_type->value,
            'label' => $field->label,
            'hint' => $field->hint,
            'placeholder' => $field->placeholder,
            'is_required' => $field->is_required->value,
            'relevant_expression' => $field->relevant_expression,
            'appearance' => $field->appearance,
            'config' => (object) ($field->config ?? []),
            'default_value' => $field->default_value,
            // M134 (`R-6d7b9ff7`) — so the builder's undo can PATCH a formula default back AS a formula.
            'default_value_is_expression' => $field->default_value_is_expression,
            'is_pii' => $field->is_pii,
            'is_sensitive' => $field->is_sensitive,
            'is_queryable' => $field->is_queryable,
            'indexed_data_type' => $field->indexed_data_type?->value,
            'sequence' => $field->sequence,
            'section_sequence' => $field->section_sequence,
            'version' => FormBuilderService::rowVersion($field),
            'validations' => $validations->map(fn (FormFieldValidation $v) => [
                'rule_type' => $v->rule_type?->value,
                'operator' => $v->operator?->value,
                'rule_value' => $v->rule_value,
                'expression' => $v->expression,
                'error_message' => $v->error_message,
                'related_field_key' => $v->related_form_field_id !== null
                    ? $fieldKeyById->get($v->related_form_field_id)
                    : null,
                // M131 (`R-799d60f5`) — a rule's group and its connective, so the editor can SHOW a grouping
                // (the all/any switch, or a notice for one it cannot express) and send it back untouched.
                'logic_group' => $v->logic_group,
                'logic_operator' => $v->logic_operator?->value,
                'sequence' => $v->sequence,
            ])->values()->all(),
        ];
    }

    /**
     * M240 — what a copy made, for the builder to adopt without asking again: the new section (or null), each copy
     * beside the id of the question it was copied from, and the draft's whole order after the copies were placed. The
     * builder applies that order as it stands; saving it back would log a "Moved" entry for questions nobody moved.
     *
     * The id ⇒ key lookup is read AFTER the inserts, so a copied rule comparing with a copied sibling comes back naming
     * the sibling's copy; read before, it would come back null, and the next save of that copy would drop the rule.
     *
     * @return array{section: ?array<string, mixed>, copies: list<array{source_id: string, field: array<string, mixed>}>, order: array{sections: list<array{id: string, sequence: int}>, fields: list<array{id: string, form_section_id: ?string, sequence: int, section_sequence: ?int}>}}
     */
    public function copies(DraftCopy $made): array
    {
        $draftId = $made->draft->id;
        $keyById = FormField::query()->where('form_version_id', $draftId)->pluck('key', 'id');
        $copyIds = array_map(static fn (array $pair): string => $pair['copy']->id, $made->copies);
        /** @var Collection<string, Collection<int, FormFieldValidation>> $rules */
        $rules = FormFieldValidation::query()->whereIn('form_field_id', $copyIds)->orderBy('sequence')->get()->groupBy('form_field_id');

        return [
            'section' => $made->section !== null ? $this->section($made->section) : null,
            'copies' => array_map(fn (array $pair): array => [
                'source_id' => $pair['source_id'],
                'field' => $this->field($pair['copy'], $rules->get($pair['copy']->id) ?? new Collection, $keyById),
            ], $made->copies),
            'order' => [
                'sections' => array_values(FormSection::query()->where('form_version_id', $draftId)->orderBy('sequence')->get(['id', 'sequence'])
                    ->map(static fn (FormSection $s): array => ['id' => $s->id, 'sequence' => $s->sequence])->all()),
                'fields' => array_values(FormField::query()->where('form_version_id', $draftId)->orderBy('sequence')
                    ->get(['id', 'form_section_id', 'sequence', 'section_sequence'])
                    ->map(static fn (FormField $f): array => [
                        'id' => $f->id,
                        'form_section_id' => $f->form_section_id,
                        'sequence' => $f->sequence,
                        'section_sequence' => $f->section_sequence,
                    ])->all()),
            ],
        ];
    }

    /**
     * M242 (`R-ade0b598`) — what a rename carried, for the builder to adopt without asking again: every rewritten question
     * and section as the builder holds a row (each with its new token, so the author's next save of it is not refused as
     * a conflict), the texts that named the old key but could not be read, and the thank-you message's outcome (`D227`).
     * The id ⇒ key lookup is read after the rename, so a rule comparing with the renamed question names its new key.
     *
     * @return array{from: string, to: string, fields: list<array<string, mixed>>, sections: list<array<string, mixed>>, unread: list<array{kind: 'field'|'section', id: string, label: string, column: string}>, confirmation: ?string}
     */
    public function carried(CarriedReferences $carried): array
    {
        $fieldIds = array_map(static fn (FormField $field): string => $field->id, $carried->fields);
        $keyById = $carried->fields === [] ? new Collection : FormField::query()->where('form_version_id', $carried->fields[0]->form_version_id)->pluck('key', 'id');
        /** @var Collection<string, Collection<int, FormFieldValidation>> $rules */
        $rules = FormFieldValidation::query()->whereIn('form_field_id', $fieldIds)->orderBy('sequence')->get()->groupBy('form_field_id');

        return [
            'from' => $carried->from,
            'to' => $carried->to,
            'fields' => array_map(fn (FormField $field): array => $this->field($field, $rules->get($field->id) ?? new Collection, $keyById), $carried->fields),
            'sections' => array_map(fn (FormSection $section): array => $this->section($section), $carried->sections),
            'unread' => $carried->unread,
            'confirmation' => $carried->confirmation,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function section(FormSection $section): array
    {
        return [
            'id' => $section->id,
            'key' => $section->key,
            'label' => $section->label,
            'description' => $section->description,
            'is_repeatable' => $section->is_repeatable,
            'min_instances' => $section->min_instances,
            'max_instances' => $section->max_instances,
            // M185 (`R-0a7275ce`): `table` or null (cards).
            'repeat_layout' => $section->repeat_layout,
            // M247 (`D231`): `wide` or null (the reading width).
            'page_width' => $section->page_width,
            // M249 (`D233`): the chapter this section starts, and its page's short name on the progress bar — each null when unset.
            'chapter' => $section->chapter,
            'progress_label' => $section->progress_label,
            'relevant_expression' => $section->relevant_expression,
            'sequence' => $section->sequence,
            'version' => FormBuilderService::rowVersion($section),
        ];
    }

    /**
     * The palette: every FieldType grouped by category, with labels/icons, the advanced flag and the variant
     * group (M125). Built from the enum so the frontend never re-lists the 31 types — or which are variants.
     *
     * @return list<array<string, mixed>>
     */
    private function palette(): array
    {
        $groups = [];

        foreach (FieldType::cases() as $type) {
            $category = $type->category();
            $groups[$category->value]['category'] = $category->value;
            $groups[$category->value]['label'] = $category->label();
            $groups[$category->value]['icon'] = $category->icon();
            $groups[$category->value]['types'][] = [
                'value' => $type->value,
                'label' => $type->label(),
                'advanced' => $type->isAdvanced(),
                'has_options' => $type->hasOptions(),
                'config_editor' => $type->configEditor(),
                // Increment M115 — what may be ASSERTED about this type's value. It rides here rather than
                // in `enums()` because the panel already builds its per-type maps from this list, and
                // because a per-type key in `enums()` would be a thirty-one-entry copy of a thirteen-row table.
                'value_shape' => ValueShape::for($type)->value,
                // Increment M134 (`R-910d2286`) — what an EXPRESSION may compare this type's answer with, the kind the
                // publish gate judges it by; the condition editor reads its capabilities from `enums()['operand_kinds']`.
                'operand_kind' => OperandKind::for($type)->value,
                // M178 (`R-75719ac4`) — whether a label, help text or message may show this type's answer (`PipingEligibility`),
                // so the "Insert a question" picker offers in a text spot exactly what the publish gate accepts there.
                'pipeable' => PipingEligibility::for($type) === PipingEligibility::Pipeable,
                // Increment M125 — additive: the palette shows ONE entry per group, and all 31 entries stay.
                'variant' => $type->variantGroup()?->paletteVariant($type),
                // M177 (`R-0b7db001`, `R-22011569`, `D140`) — additive too: a retired type is left out of what an author
                // picks from (the palette, "Add a question here", Change type), and stays here for every label and lookup.
                'retired' => $type->isRetired(),
                // Increment M130 — the layouts an author may choose for this type (`FieldAppearance::for()`),
                // transmitted rather than listed in the client; empty for every type with no layout setting.
                'appearances' => array_map(
                    static fn (FieldAppearance $appearance): array => ['value' => $appearance->value, 'label' => $appearance->label()],
                    FieldAppearance::for($type),
                ),
            ];
        }

        return array_values($groups);
    }

    /**
     * The option lists the config panels bind to.
     *
     * ⛔ THE APPLICABILITY LISTS ARE TRANSMITTED DATA, NOT A CLIENT MIRROR, AND THE DISTINCTION IS THE
     * WHOLE DESIGN (Increment M115). `shapes` is regenerated from {@see ValueShape} on every page load,
     * so it cannot drift from the enum the way a hand-written client set does — this repository has
     * measured ten of those. The client filters with it; it never re-states it. What would have been a
     * mirror is `ValidationEditor.vue` deciding for itself which rules suit which field, which is
     * exactly the defect `R-e878d49a` filed.
     *
     * ⚠️ KEYED ON A SHAPE RATHER THAN ON A FIELD TYPE, for the reason {@see ValueShape}'s docblock
     * gives: thirteen shapes by eleven rule types is a table a person can read, and thirty-one by eleven
     * is not. The field's own shape rides on the palette entry ({@see palette()}), which is where the
     * panel already derives its per-type facts.
     *
     * M189: public, because the Compare page ({@see VersionComparePresenter}) words a setting with the builder's own
     * `settingWords()`, which reads these lists — a second copy of them for one page would be the drift this method ends.
     *
     * @return array<string, list<array<string, mixed>>|list<string>>
     */
    public function enums(): array
    {
        return [
            'required_modes' => [
                ['value' => RequiredMode::Optional->value, 'label' => 'Optional'],
                ['value' => RequiredMode::Required->value, 'label' => 'Required'],
                ['value' => RequiredMode::Conditional->value, 'label' => 'Conditional'],
            ],
            'indexed_data_types' => array_map(
                fn (IndexedDataType $t) => ['value' => $t->value, 'label' => ucfirst($t->value)],
                IndexedDataType::cases(),
            ),
            'validation_rule_types' => array_map(
                fn (ValidationRuleType $t) => [
                    'value' => $t->value,
                    'label' => $t->label(),
                    // Which value shapes may carry this rule at all — `ValueShape::allows()`, the same
                    // table the publish gate refuses on. The editor and the gate now answer to one source.
                    'shapes' => $this->shapesAllowing(fn (ValueShape $s) => $s->allows($t)),
                    'takes_operator' => $t->takesOperator(),
                    'takes_related_field' => $t->takesRelatedField(),
                    'operator_may_be_empty' => $t->operatorMayBeEmpty(),
                    // Increment M116 — whether this rule is what makes `Conditional` requiredness mean
                    // something, so the Basics tab's "Required when…" reveal can show exactly the rows the
                    // requiredness setting reads. Transmitted rather than mirrored for the same reason
                    // `shapes` is: a client-side list of two rule names is a second source that drifts.
                    'governs_requiredness' => $t->governsRequiredness(),
                    // M131 (`R-57711a3a`) — the operator a compared question is judged by when the row stores none:
                    // `gt`/`lt` for the two field comparisons, `is_null` for an empty `_with`, null otherwise. The
                    // editor filters the compared-question list by it, and publish refuses by the same method.
                    'related_comparison' => $t->relatedComparison(null)?->value,
                    // M131 (`R-799d60f5`) — the skip pair, so the all/any switch can tell the three families a
                    // group is folded within apart without a client list of rule names.
                    'governs_relevance' => $t->governsRelevance(),
                    // M178 (`R-917496f9`) — the rule that states the same limit against another question's answer
                    // (min_value ↔ at_least_field, max_value ↔ at_most_field), so the Minimum row's "A number · Another
                    // question's answer" choice switches to it without a client list of rule names.
                    'bound_counterpart' => $t->boundCounterpart()?->value,
                ],
                ValidationRuleType::cases(),
            ),
            'comparison_operators' => array_map(
                fn (ComparisonOperator $t) => [
                    'value' => $t->value,
                    // The ROW rendering — `at most (≤)` — because this list feeds a rule row's control and
                    // the report that filed the row asked for "the text plus the symbol".
                    //
                    // ⛔ `sentenceLabel()` IS DELIBERATELY NOT SHIPPED HERE. Its consumers are the two
                    // client copies in `ConditionRow.vue` and `condition-describer.ts`, which compose a
                    // sentence and keep their own maps for a vocabulary wider than this enum; what holds
                    // them to PHP is `ConditionLabelMirrorDriftTest`, not this payload. Transmitting a
                    // second label nothing reads would be exactly the decorative surface `M43` measured.
                    'label' => $t->label(),
                    // `D214` (`M226`): the label where the COMPARED question's shape reads it more narrowly, keyed by
                    // shape. Today only `contains` on a single choice, which is a text match ("contains the text").
                    'shape_labels' => $t->shapeLabels(),
                    // ⚠️ These shapes belong to the RELATED field, never the rule's owner: an operator in a
                    // conditional rule compares the value of the field the rule NAMES. See
                    // ValidationRuleType::takesOperator() for where that was measured.
                    'shapes' => $this->shapesAllowing(fn (ValueShape $s) => $s->allowsOperator($t)),
                ],
                ComparisonOperator::cases(),
            ),
            // M133 (`R-5da4a30f`) — the types a link to another form's answers may feed, transmitted so the Options
            // tab never keeps its own list.
            'linked_choice_types' => array_map(static fn (FieldType $type): string => $type->value, LinkedChoiceService::LINKABLE_TYPES),
            // M177 (`R-71509975`): the types whose Options tab offers "Other, please specify" — transmitted, never listed in the client.
            'other_specify_types' => array_map(static fn (FieldType $type): string => $type->value, OtherSpecify::types()),
            // M249 (`D233`): the types whose Options tab offers a short label per choice (`FieldType::takesShortLabels()`).
            'short_label_types' => array_values(array_map(
                static fn (FieldType $type): string => $type->value,
                array_filter(FieldType::cases(), static fn (FieldType $type): bool => $type->takesShortLabels()),
            )),
            // M134 (`R-910d2286`) — what a condition may compare a question of each kind with, from `OperandKind`'s own
            // methods: the condition editor offers a subset of what the publish gate accepts, and never restates it.
            'operand_kinds' => array_map(static fn (OperandKind $kind): array => [
                'value' => $kind->value,
                'offered' => $kind->offered(),
                'orders' => $kind->orders(),
                'equals' => $kind->equals(),
                'includes' => $kind->includes(),
                'orders_with' => array_map(static fn (OperandKind $other): string => $other->value, $kind->ordersWith()),
                'literal_input' => $kind->literalInput(),
            ], OperandKind::cases()),
            // M243 (`R-1da063f4`): the types whose Validation tab offers a word limit, and a choice limit with "only answer"
            // choices on the Options tab — from `FieldType`'s own questions, never listed in the client.
            'word_limit_types' => array_values(array_map(static fn (FieldType $type): string => $type->value, array_filter(FieldType::cases(), static fn (FieldType $type): bool => $type->takesWordLimits()))),
            'choice_limit_types' => array_values(array_map(static fn (FieldType $type): string => $type->value, array_filter(FieldType::cases(), static fn (FieldType $type): bool => $type->takesChoiceLimits()))),
            // M292 (`R-bca8925f`): the types whose Basics tab offers a Placeholder, the ones whose control shows one.
            'placeholder_types' => array_values(array_map(static fn (FieldType $type): string => $type->value, array_filter(FieldType::cases(), static fn (FieldType $type): bool => $type->takesPlaceholder()))),
        ];
    }

    /**
     * @param  callable(ValueShape): bool  $predicate
     * @return list<string>
     */
    private function shapesAllowing(callable $predicate): array
    {
        return array_values(array_map(
            fn (ValueShape $s): string => $s->value,
            array_filter(ValueShape::cases(), $predicate),
        ));
    }
}
