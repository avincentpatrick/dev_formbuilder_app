<?php

declare(strict_types=1);

namespace App\Services\Forms;

use App\Enums\FieldType;
use App\Enums\PrefillSource;
use App\Enums\RequiredMode;
use App\Enums\ValueShape;
use App\Exceptions\Forms\PublishValidationException;
use App\Models\FormField;
use App\Models\FormFieldValidation;
use App\Models\FormVersion;
use App\Models\FormVersionGlossaryEntry;
use App\Rules\ContentBlocks;
use App\Services\Validation\SemanticValidator;
use App\Support\Forms\Glossary;
use App\Support\Forms\GridRules;
use App\Support\Forms\MatrixColumns;
use Illuminate\Support\Collection;

/**
 * The pre-publish structural gate (form-versioning-schema-migration.md §4). A draft that fails any check
 * is not publishable; the SPECIFIC violation is thrown (naming the field) so the builder can point at it,
 * rather than a generic failure. The `expression XOR rule_type` rule is omitted here because it is a hard
 * DB CHECK (a violating row cannot exist).
 */
final class StructuralValidationGate
{
    /**
     * Refuse the publish if the draft has any structural violation, reporting ALL of them.
     *
     * ⛔ IT COLLECTS SINCE M112, AND THE AUTHOR-FACING REASON IS THE WHOLE POINT. This method used to
     * throw inside its own loop, so a draft with four broken fields told the author about one of them
     * per publish attempt — four round trips to learn four facts the server already knew on the first.
     */
    public function assertPublishable(FormVersion $version): void
    {
        $violations = $this->collect($version);

        if ($violations !== []) {
            throw PublishValidationException::several($violations);
        }
    }

    /**
     * Every structural violation in the draft, in the order the gate meets them.
     *
     * ⚠️ WHY THE CHECKS ARE CAPTURED RATHER THAN REWRITTEN TO RETURN. The non-throwing twin that
     * {@see TemplateValidationGate::confirmationMessageViolations()} offers is the shape to copy when a
     * gate is written from scratch. Here there were twenty-five throw sites across eight helpers, each
     * with its own early-return ordering, pinned by roughly twenty-seven message assertions across six
     * test files — so rewriting every one of them to return would have been a far larger diff against a
     * far better-pinned surface, in the same increment that changes which types are checked at all.
     * {@see capture()} keeps each helper's semantics EXACTLY, including first-wins *within* one option
     * list, while accumulating *across* fields and concerns. That is the granularity the row asked for:
     * one violation per field per concern.
     *
     * ⚠️ AND IT COLLECTS WITHIN THIS GATE ONLY. {@see PublishService} calls three
     * gates in sequence, so a draft with both a structural and an expression violation still reports
     * only the structural set. Widening that is filed as its own row rather than smuggled in here,
     * because the expression gate runs over a draft this one has already accepted.
     *
     * @return list<PublishValidationException>
     */
    public function collect(FormVersion $version): array
    {
        // M241 (`publish-gate-field-order`): questions and rules are read in the form's order, as the builder
        // reads them, so a refusal lists its problems in that order. An unordered read returns rows in storage
        // order, which an UPDATE can change; that made NoteContentShapeTest's order assertion fail on some runs
        // and not others. A rule follows its question's position, then its own [sequence, id] (PHP's sort is
        // stable). Sections are only looked up, never iterated for a refusal, so their order changes nothing.
        $fields = $version->fields()->orderBy('sequence')->orderBy('id')->get();
        $sections = $version->sections()->get();
        // M245 (`R-d0bbb7bb`): the version's glossary, by key, read once for every note's marked words. A plain read.
        $glossaryKeys = array_flip(FormVersionGlossaryEntry::query()->where('form_version_id', $version->id)->pluck('term_key')->all());
        $sectionIds = $sections->pluck('id')->flip();
        $repeatableSectionIds = $sections->where('is_repeatable', true)->pluck('id')->flip();
        $fieldPosition = $fields->pluck('id')->flip();
        $validations = $version->validations()->orderBy('sequence')->orderBy('id')->get()
            ->sortBy(static fn (FormFieldValidation $v): int => (int) $fieldPosition->get($v->form_field_id, PHP_INT_MAX))
            ->values();

        $fieldIds = $fields->pluck('id')->flip();
        $fieldKeyById = $fields->pluck('key', 'id');
        $fieldTypeById = $fields->pluck('field_type', 'id');

        // Increment H7 — which fields own at least one validation row, so the hidden-field check below is a
        // set lookup rather than a per-field query.
        $fieldIdsWithValidations = $validations->pluck('form_field_id')->flip();

        // Increment M116 — which fields own a rule that can actually MAKE them required. Deliberately a
        // narrower set than the one above: `requiredState()` reads only the `required_*` family, so a field
        // whose sole rule is a `skip_if` is still a field nothing can ever require. The predicate is
        // `ValidationRuleType::governsRequiredness()` so this and the builder's reveal answer to one source.
        $fieldIdsWithRequiredRule = $validations
            ->filter(static fn (FormFieldValidation $v): bool => $v->rule_type?->governsRequiredness() === true)
            ->pluck('form_field_id')
            ->flip();

        /** @var list<PublishValidationException> $violations */
        $violations = [];

        foreach ($fields as $field) {
            // Every field's section, when set, belongs to the same version.
            if ($field->form_section_id !== null && ! $sectionIds->has($field->form_section_id)) {
                $violations[] = PublishValidationException::sectionBelongsToForeignVersion($field->key);
            }
            // Every queryable field declares an indexed data type (the projection job needs it).
            if ($field->is_queryable && $field->indexed_data_type === null) {
                $violations[] = PublishValidationException::queryableFieldMissingType($field->key);
            }

            // Increment M116 — requiredness that can never be satisfied, in two shapes. Both are refused for
            // the reason `assertHiddenFieldAnswerable()` below is: the alternative is silence, and publish is
            // the last moment the author can still act.
            //
            // (B) Conditional with nothing to condition on. `requiredState()` honours `Conditional` only
            // through a `required_*` unit and with none the field falls out as OPTIONAL with no warning — so
            // the builder's Conditional setting was a control that did nothing. ⚠️ There is no symmetric
            // arm for `Optional` carrying a `required_if`: that direction works today and is legitimate,
            // because `requiredState()` special-cases only `Required` and treats the other two identically.
            if ($field->is_required === RequiredMode::Conditional && ! $fieldIdsWithRequiredRule->has($field->id)) {
                $violations[] = PublishValidationException::conditionalRequirednessHasNoRule($field->key);
            }

            // (C) A display-only field demanding an answer it cannot take. ⛔ MEASURED, NOT REASONED: a
            // `note` marked `Required` publishes today and then refuses every submission with
            // `field_required` on a field that renders no input at all — an error no respondent and no keyer
            // can ever clear. `SemanticValidator::collectFieldErrors()` early-returns for calculated,
            // hidden, grid, geo and media fields and for this shape it does not, so the answer is
            // permanently absent and the required branch fires on the spot.
            //
            // ⛔ DISPATCHED ON THE SHAPE RATHER THAN ON A TYPE LIST, per the option-list arm's reasoning
            // below: `NoAnswer` is the property that makes the demand impossible, and a type list would
            // need editing every time a display-only type is added.
            if ($field->is_required !== RequiredMode::Optional && ValueShape::for($field->field_type) === ValueShape::NoAnswer) {
                $violations[] = PublishValidationException::displayOnlyFieldRequired($field->key, $field->is_required->value);
            }
            // Increment G4a, widened in M112: EVERY type that carries an author-defined option list must be
            // publishably answerable, not only `likert_scale`.
            //
            // ⛔ THE OLD ARM WAS `=== FieldType::LikertScale`, AND THAT ASYMMETRY *WAS* THE REPORTED BUG.
            // `single_select`, `multi_select` and `dropdown` published with zero options and rendered an
            // empty control to respondents, while `cascading_select` and the two grids refused — which is
            // exactly the "some input types are not working" partition the row was filed from. Neither half
            // was a defect in any field type; the gate simply never covered three of them.
            //
            // ⛔ AND IT DISPATCHES ON `ValueShape`, NOT ON `FieldType::hasOptions()`, DELIBERATELY.
            // `docs/piping-output-encoding-design.md:63` forbids composing a gate from the default-armed
            // `FieldType` predicates — `hasOptions()` is named there explicitly — because a thirty-second
            // field type is absorbed into the `default` arm in silence. The membership is identical (a test
            // asserts that type by type); the totality is what is new.
            if (ValueShape::for($field->field_type)->carriesOptionList()) {
                $violations[] = $this->capture(fn () => $this->assertChoiceOptionsResolve($field));
            }
            if ($field->field_type === FieldType::CascadingSelect) {
                $violations[] = $this->capture(fn () => $this->assertCascadingResolves($field));
            }
            // Increment G4b: composite grid config must resolve, and a grid may not sit in a repeatable
            // section (its object value is never routed through the composite pass inside a repeat instance).
            if ($field->field_type === FieldType::Matrix || $field->field_type === FieldType::LikertMatrix) {
                if ($field->form_section_id !== null && $repeatableSectionIds->has($field->form_section_id)) {
                    $violations[] = PublishValidationException::compositeInRepeatableSection($field->key);
                }
                $violations[] = $this->capture(fn () => $this->assertMatrixConfigResolves($field, $glossaryKeys));
            }
            // Increment G5b1: geo carries no config to validate, but its geometry projection is one row per
            // field per submission (top-level only), so a geo field may not sit in a repeatable section
            // (relaxing this later — projecting per-instance geo — is non-breaking).
            if ($field->field_type->isGeo()) {
                if ($field->form_section_id !== null && $repeatableSectionIds->has($field->form_section_id)) {
                    $violations[] = PublishValidationException::geoInRepeatableSection($field->key);
                }
            }
            // Increment G6: media config is wholly optional (so there is no required-config gate), but its
            // attachment ownership + attachment_refs are per-submission (top-level), so a media field may not
            // sit in a repeatable section (relaxing this later — instance-addressed media — is non-breaking);
            // and any configured count bounds must be coherent (min ≤ max).
            if ($field->field_type->isMedia()) {
                if ($field->form_section_id !== null && $repeatableSectionIds->has($field->form_section_id)) {
                    $violations[] = PublishValidationException::mediaInRepeatableSection($field->key);
                }
                $violations[] = $this->capture(fn () => $this->assertMediaConfigResolves($field));
            }
            // M243 (`R-1da063f4`): answer limits no answer could meet, read through `FormField::answerLimits()` (the engines'
            // whole-number rule) with no new import — an ADR cites this file's lines, and a `use` line would move them.
            if ($field->field_type->takesWordLimits() || $field->field_type->takesChoiceLimits()) {
                $violations[] = $this->capture(fn () => $this->assertAnswerLimitsResolve($field));
            }
            // Increment H7: a hidden field is the one type the respondent can neither see nor repair, so it
            // must be incapable of producing an error; and neither prefill source can address one instance
            // of a repeat, so it may not sit in a repeatable section.
            if ($field->field_type === FieldType::Hidden) {
                if ($field->form_section_id !== null && $repeatableSectionIds->has($field->form_section_id)) {
                    $violations[] = PublishValidationException::hiddenInRepeatableSection($field->key);
                }
                $violations[] = $this->capture(fn () => $this->assertHiddenFieldAnswerable($field, $fieldIdsWithValidations));
                $violations[] = $this->capture(fn () => $this->assertPrefillConfigResolves($field));
            }
            // Increment M125: a note's content blocks, STRICTLY — the save accepted a blank heading mid-edit, and a
            // respondent must never be shown one. A note with no `content` is today's one-line note and passes.
            if ($field->field_type === FieldType::Note) {
                $violations[] = $this->capture(fn () => $this->assertNoteContentResolves($field, (string) $version->form_id, $glossaryKeys));
            }
        }

        // M133 (`R-5da4a30f`): choice questions that take their choices from another form. Resolved from the container
        // rather than injected, because this gate is built with `new` across the suite and a constructor argument
        // would break every one of those.
        array_push($violations, ...app(LinkedChoiceGate::class)->collect($version, $fields));

        // Every validation's owning + comparison field belongs to the same version.
        foreach ($validations as $validation) {
            $ownerKey = $fieldKeyById->get($validation->form_field_id, '(unknown)');

            if (! $fieldIds->has($validation->form_field_id)) {
                $violations[] = PublishValidationException::validationReferencesForeignVersion($ownerKey);

                continue; // the second check below would report the same row twice
            }
            if ($validation->related_form_field_id !== null && ! $fieldIds->has($validation->related_form_field_id)) {
                $violations[] = PublishValidationException::validationReferencesForeignVersion($ownerKey);
            }

            // Increment M113: the rule must be one the owning field's VALUE SHAPE can actually satisfy.
            //
            // ⛔ THIS IS NOT A TIDINESS CHECK — THE EXCLUDED RULES FAIL *CLOSED*.
            // `min_value` on a date, or `greater_than_field` between two dates, does not merely fail to
            // constrain: `Coercion::NUMERIC_RE` does not match `2026-01-15`, `StructuredRuleEvaluator`'s
            // `MinValue` arm is `isEmpty($answer) || (isNumericLike($answer) && …)`, and
            // `ExpressionEvaluator`'s ordered comparison returns `false` on a NaN operand — so EVERY
            // non-empty answer is rejected and the field is unanswerable with no way for the respondent to
            // discover why. Both engines agree (`coercion.ts`, `evaluator.ts`), so this is a correctness
            // defect rather than a parity one, and refusing at publish is where the author can still act.
            //
            // ⚠️ `min_value` WITH A DATE-SHAPED THRESHOLD WAS ALREADY REFUSED by `ExpressionValidationGate`'s
            // `non_numeric_threshold` arm. What had no check ANYWHERE is `greater_than_field`, which takes no
            // `rule_value` at all — so `end_date > start_date` published clean and refused every submission.
            //
            // ⛔ AND THIS IS `ValueShape::allows()`'s FIRST PRODUCTION CALLER. `M112` shipped the table with
            // no consumer on either side, so until here nothing in the system acted on it.
            // ⛔ `rule_type` IS NULL ON EVERY EXPRESSION ROW, AND SKIPPING THOSE IS NOT DEFENSIVE CODING.
            // `form_field_validations` carries a DB CHECK enforcing `expression` XOR `rule_type`
            // (`..._create_form_field_validations`), so a raw-expression rule legitimately has no rule
            // type at all. Passing that null to `allows()` raised a TypeError that escaped this gate as a
            // fault rather than a refusal — measured, by reddening `ExpressionValidationGateTest`'s
            // unparseable-expression case. An expression row's applicability is the EXPRESSION gate's
            // question, not this one's.
            $ownerType = $fieldTypeById->get($validation->form_field_id);
            if ($validation->rule_type !== null && $ownerType !== null && ! ValueShape::for($ownerType)->allows($validation->rule_type)) {
                $violations[] = PublishValidationException::ruleNotAllowedForShape(
                    $ownerKey,
                    $validation->rule_type->value,
                    ValueShape::for($ownerType)->value,
                );
            }

            // Increment M116: a rule that is INCOMPLETE rather than inapplicable. The shape arm above asks
            // whether this rule suits this field; these two ask whether the rule can be evaluated at all.
            //
            // ⛔ IT PUBLISHED CLEAN AND THEN THREW ON EVERY SUBMISSION, and nothing at any of the three
            // doors refused it. The save door validates each column as plain `nullable` with no cross-field
            // rule — deliberately, because the builder PATCHes a half-built row on a 600ms debounce and a
            // required rule there would 422 an author mid-edit. `:156` above checks a related field belongs
            // to this version only when it is NON-NULL, so a missing one was never the subject of any check.
            // And nothing catches at the far end: `StructuredRuleEvaluator::conditionHolds()` has no
            // try/catch, `SemanticValidator` contains none at all, and the throw leaves the submission
            // pipeline for `bootstrap/app.php`'s renderable, which answers a generic failure.
            //
            // ⛔ TOGETHER THESE TWO COVER EVERY THROW CONDITION OF THE CONDITIONAL LOWERING, which is the
            // claim that makes them a gate rather than two spot checks: `relatedKeyOrThrow()` throws on a
            // null related id (here) or one absent from the key map (the `:156` arm), and
            // `conditionForOperator()`'s default arm throws on a null operator (here). Measured against
            // `StructuredRuleLowering::lowerCondition()`, not inferred from the column list.
            //
            // ⛔ TWO INDEPENDENT `if`s, NEVER ONE — the single combined condition is the plausible wrong fix
            // and it lets a `required_with` naming no question through, because that kind's operator MAY be
            // absent while its related field may not. Each arm therefore has its own test and its own
            // mutation with a disjoint kill set.
            $rule = $validation->rule_type;

            if ($rule !== null) {
                // All six kinds where a second question is named. `relatedKeyOrThrow()` runs FIRST in
                // `lowerCondition()`, before any dispatch on the rule type, so this is not the conditional
                // four — `greater_than_field` and `less_than_field` throw by the same line.
                if ($rule->takesRelatedField() && $validation->related_form_field_id === null) {
                    $violations[] = PublishValidationException::ruleMissingRelatedField($ownerKey, $rule->value);
                }
                // ⚠️ `required_with` / `skip_with` ARE EXEMPT AND MUST STAY PUBLISHABLE: a null operator
                // there lowers to `isNotNull(related)` — "when that question is answered at all" — which is
                // a legitimate condition rather than an omission. `operatorMayBeEmpty()` is the predicate
                // that says so; a literal list of the two throwing rule names would be a second source.
                if ($rule->takesOperator() && ! $rule->operatorMayBeEmpty() && $validation->operator === null) {
                    $violations[] = PublishValidationException::ruleMissingOperator($ownerKey, $rule->value);
                }

                // Increment M123 (`R-2c172882`): the comparison must be one the RELATED question's answer can
                // support. The arms above ask whether the rule suits its owner and whether it can run at all; this
                // asks whether it can mean anything. Against the wrong kind of answer the condition is CONSTANT —
                // an ordering on a choice or a note never holds, "is answered" on a note never holds — and neither
                // engine says so. `relatedComparison()` follows the lowering (a null `_with` operator is `IsNull`'s
                // comparison; the field comparisons order with `Gt`/`Lt`), so this asks the same predicate the
                // conversion census warns with.
                //
                // ⚠️ ONLY ONCE THE OWNER CHECK PASSED, so one broken row is never reported twice, and only when the
                // compared question resolves in this version — the foreign-version arm owns the rest.
                $compared = $rule->relatedComparison($validation->operator);
                $relatedType = $validation->related_form_field_id !== null
                    ? $fieldTypeById->get($validation->related_form_field_id)
                    : null;

                if ($compared !== null && $relatedType !== null && $ownerType !== null
                    && ValueShape::for($ownerType)->allows($rule)
                    && ! ValueShape::for($relatedType)->allowsOperator($compared)) {
                    $relatedKey = (string) $fieldKeyById->get($validation->related_form_field_id, '(unknown)');
                    $violations[] = $rule->takesOperator()
                        ? PublishValidationException::ruleOperatorNotAllowedForRelatedShape(
                            $ownerKey,
                            $rule->value,
                            $relatedKey,
                            $relatedType->label(),
                            $validation->operator?->label() ?? 'is answered',
                        )
                        : PublishValidationException::ruleRelatedFieldNotOrderable($ownerKey, $rule->value, $relatedKey, $relatedType->label());
                }
            }
        }

        // M131 (`R-799d60f5`): a rule GROUP whose later member says nothing about how it joins. Both engines fold
        // a group left to right by each later member's own `logic_operator`, and THROW `malformed_logic_group` on
        // a missing one — on every submission, with nothing at publish to say so. The builder now authors groups,
        // so the refusal lands here. Grouped per field, per family (both engines split a group by family first:
        // required, skip, constraint) and per group, in [sequence, id] order; the first member's operator is
        // never read, so only a LATER member is held to it. One refusal per group.
        $groups = [];

        foreach ($validations as $validation) {
            if ($validation->logic_group === null) {
                continue;
            }

            $family = match (true) {
                $validation->rule_type?->governsRequiredness() === true => 'required',
                $validation->rule_type?->governsRelevance() === true => 'skip',
                default => 'constraint',
            };
            $groups[$validation->form_field_id.'|'.$family.'|'.$validation->logic_group][] = $validation;
        }

        foreach ($groups as $members) {
            usort($members, static fn ($a, $b): int => [$a->sequence, $a->id] <=> [$b->sequence, $b->id]);

            foreach (array_slice($members, 1) as $member) {
                if ($member->logic_operator === null) {
                    $violations[] = PublishValidationException::logicGroupMissingOperator(
                        (string) $fieldKeyById->get($member->form_field_id, '(unknown)'),
                    );

                    break;
                }
            }
        }

        return array_values(array_filter($violations));
    }

    /**
     * Run one check, returning its refusal instead of letting it propagate.
     *
     * ⚠️ `null` MEANS THE CHECK PASSED, and {@see collect()} filters those out at the end rather than
     * branching here — so a helper that grows a second throw site needs no change at the call site.
     * Only {@see PublishValidationException} is caught: anything else is a fault in the gate itself and
     * must still reach the caller, because a gate that swallows its own bugs reports `passed` while blind.
     *
     * @param  callable(): void  $check
     */
    private function capture(callable $check): ?PublishValidationException
    {
        try {
            $check();
        } catch (PublishValidationException $violation) {
            return $violation;
        }

        return null;
    }

    /**
     * A `hidden` field (Increment H7) must not be able to generate a respondent-facing error.
     *
     * Nobody can see, focus, or answer a hidden field, so a `required`/`conditional` mark or a validation
     * rule on one produces a submit that fails forever with no repair available — and in the SPA, an
     * error-summary entry pointing at a row that does not render. The runtime already declines to evaluate
     * these ({@see SemanticValidator::collectFieldErrors()} and its TS twin), so
     * shipping such a form would not break anything; it would silently do nothing, which is worse for the
     * author. Refusing it at publish is how they find out.
     *
     * An author who needs a guaranteed value uses a `fixed` prefill source, which is always present because
     * the server writes it.
     *
     * @param  Collection<string, int>  $fieldIdsWithValidations
     */
    private function assertHiddenFieldAnswerable(FormField $field, Collection $fieldIdsWithValidations): void
    {
        if ($field->is_required !== RequiredMode::Optional) {
            throw PublishValidationException::hiddenFieldNotAnswerable($field->key, 'hidden_field_required');
        }
        if ($fieldIdsWithValidations->has($field->id)) {
            throw PublishValidationException::hiddenFieldNotAnswerable($field->key, 'hidden_field_has_validations');
        }
    }

    /**
     * A `hidden` field sourced from the link (Increment H7) must declare a usable query-parameter name.
     *
     * The name is what an author puts in a shared URL, so it is constrained to the characters that survive
     * one without encoding, and length-capped so it cannot become a payload in its own right. A blank/absent
     * name is legal and falls back to the field's own key ({@see PrefillSource::urlParam()}) — the author
     * already opted in via `prefill_source`, so the fallback widens nothing.
     */
    private function assertPrefillConfigResolves(FormField $field): void
    {
        if (PrefillSource::for($field->field_type, $field->config) !== PrefillSource::Url) {
            return;
        }

        $declared = data_get($field->config, 'url_param');
        if ($declared === null || $declared === '') {
            return; // falls back to the field key
        }

        if (! is_string($declared) || preg_match('/^[A-Za-z_][A-Za-z0-9_-]{0,63}$/', $declared) !== 1) {
            throw PublishValidationException::prefillConfigInvalid($field->key, 'prefill_param_invalid');
        }
    }

    /**
     * A `likert_scale` (Increment G4a) must offer at least one option and no duplicate option values, or it
     * is unanswerable / ambiguous at submit time (and Stage-3 membership would silently accept nothing).
     */
    private function assertChoiceOptionsResolve(FormField $field): void
    {
        // M133 (`R-5da4a30f`): a question that takes its choices from another form has none typed here, by design —
        // its link is {@see LinkedChoiceGate}'s to judge, and typed choices beside it are refused there. M184: nor does one
        // bound to a list file whose choices are not written yet — publish writes them before this gate, and says why not.
        if (! ChoiceSource::of($field->config)->isTyped() && data_get($field->config, 'options', []) === []) {
            return;
        }

        $values = [];
        foreach ((array) data_get($field->config, 'options', []) as $option) {
            if (! is_array($option) || ! array_key_exists('value', $option) || $option['value'] === null || $option['value'] === '') {
                throw PublishValidationException::choiceOptionsInvalid($field->key, 'an option is missing its value');
            }
            $values[] = (string) $option['value'];
        }

        if ($values === []) {
            throw PublishValidationException::choiceOptionsInvalid($field->key, 'no options defined');
        }
        if (count($values) !== count(array_unique($values))) {
            throw PublishValidationException::choiceOptionsInvalid($field->key, 'duplicate option values');
        }
    }

    /**
     * A `cascading_select` (Increment G4a) hierarchy must resolve: at least one level and one option, every
     * option pinned to a declared level, every declared level populated, and every non-root option's
     * `parent` pointing at a value that exists at the immediately-shallower level (no dangling parent).
     *
     * M186 (`R-bbf03029`): and two shapes no respondent can be offered — a first-level option that names a parent (the
     * runtime shows the first level's choices only where the parent is empty, so it is never shown), and a value twice
     * at one level (both engines key a level's choices by value, so the later parent silently wins). Left open by M141
     * because tightening would refuse a live form's republish; counted on the testing server first — no form, in any
     * version, carries either. A value at TWO levels stays legal: the Philippine places' city under no province is one.
     */
    private function assertCascadingResolves(FormField $field): void
    {
        $levels = [];
        foreach ((array) data_get($field->config, 'levels', []) as $level) {
            $key = is_array($level) ? (string) ($level['key'] ?? '') : (string) $level;
            if ($key === '') {
                throw PublishValidationException::cascadingConfigInvalid($field->key, 'a level is missing its key');
            }
            $levels[] = $key;
        }
        if ($levels === []) {
            throw PublishValidationException::cascadingConfigInvalid($field->key, 'no levels defined');
        }

        $levelIndex = array_flip($levels);
        /** @var array<int, array<string, true>> $valuesByLevelIndex */
        $valuesByLevelIndex = [];
        /** @var list<array{level: int, value: string, parent: ?string}> $options */
        $options = [];

        foreach ((array) data_get($field->config, 'options', []) as $option) {
            if (! is_array($option)) {
                continue;
            }
            $levelKey = (string) ($option['level'] ?? '');
            $value = (string) ($option['value'] ?? '');
            if ($value === '') {
                throw PublishValidationException::cascadingConfigInvalid($field->key, 'an option is missing its value');
            }
            if (! array_key_exists($levelKey, $levelIndex)) {
                throw PublishValidationException::cascadingConfigInvalid($field->key, "option “{$value}” references an unknown level");
            }
            $index = $levelIndex[$levelKey];
            $parent = array_key_exists('parent', $option) && $option['parent'] !== null ? (string) $option['parent'] : null;
            if (isset($valuesByLevelIndex[$index][$value])) {
                throw PublishValidationException::cascadingConfigInvalid($field->key, "option “{$value}” appears twice at level “{$levelKey}”");
            }
            $valuesByLevelIndex[$index][$value] = true;
            $options[] = ['level' => $index, 'value' => $value, 'parent' => $parent];
        }

        if ($options === []) {
            throw PublishValidationException::cascadingConfigInvalid($field->key, 'no options defined');
        }

        foreach (array_keys($levels) as $index) {
            if (! isset($valuesByLevelIndex[$index])) {
                throw PublishValidationException::cascadingConfigInvalid($field->key, "level “{$levels[$index]}” has no options");
            }
        }

        foreach ($options as $option) {
            if ($option['level'] === 0) {
                // Root options take no parent; one that names one is never shown to anybody.
                if ($option['parent'] !== null && $option['parent'] !== '') {
                    throw PublishValidationException::cascadingConfigInvalid($field->key, "option “{$option['value']}” is at the first level, so it takes no parent — no respondent would ever be shown it");
                }

                continue;
            }
            $parent = $option['parent'];
            if ($parent === null || ! isset($valuesByLevelIndex[$option['level'] - 1][$parent])) {
                throw PublishValidationException::cascadingConfigInvalid($field->key, "option “{$option['value']}” has no valid parent");
            }
        }
    }

    /**
     * A media field's (Increment G6) count bounds, when both are set, must satisfy `min_count ≤ max_count`
     * (otherwise no submission could ever satisfy the field). Every media config value is optional, so an
     * unset bound is never a publish error.
     */
    private function assertMediaConfigResolves(FormField $field): void
    {
        $min = data_get($field->config, 'min_count');
        $max = data_get($field->config, 'max_count');

        if (is_numeric($min) && is_numeric($max) && (int) $min > (int) $max) {
            throw PublishValidationException::mediaConfigInvalid($field->key, 'the minimum count exceeds the maximum count');
        }
    }

    /**
     * A composite grid (Increment G4b) must be publishably answerable: `rows` + `columns` non-empty with
     * distinct, present values. (`likert_matrix` reuses `columns` as the score scale and has no `cells`.)
     *
     * M183 (`R-5033e87e`, `D129`): a `matrix` column may carry its own type and choices ({@see MatrixColumns}). Every
     * column's type must be one a grid holds; a choice column's own choices, when it has any, resolve like `cells`;
     * and the shared `cells` are required only while some choice column draws from them — so a grid of numbers, dates
     * and choice columns with lists of their own publishes with none. `FieldTypeConversion::incomplete()` asks the
     * same question through the same helper.
     *
     * @param  array<string, int>  $glossaryKeys  the version's glossary keys, as array keys (for row details)
     */
    private function assertMatrixConfigResolves(FormField $field, array $glossaryKeys): void
    {
        // M185 (`D161`): rows or cells from a list or a form were copied in before this gate runs; still empty, the link is
        // unfinished or refused, which `LinkedChoiceGate` names — so "no rows" is not said beside it.
        if (! self::sourcedAndEmpty((array) $field->config, 'rows')) {
            $this->assertOptionListResolves($field, 'rows', 'rows');
        }
        $this->assertOptionListResolves($field, 'columns', 'columns');
        $this->assertGridRowSettingsResolve($field, $glossaryKeys);

        if ($field->field_type !== FieldType::Matrix) {
            return;
        }

        /** @var array<string, mixed> $config */
        $config = (array) $field->config;
        foreach (MatrixColumns::columns($config) as $index => $column) {
            $label = 'column '.($index + 1);
            if (($unknown = MatrixColumns::unknownType($column)) !== null) {
                throw PublishValidationException::matrixConfigInvalid($field->key, "{$label} has a type a grid cannot hold ({$unknown})");
            }
            if (MatrixColumns::isChoice(MatrixColumns::type($column)) && (array) ($column['options'] ?? []) !== []) {
                $this->assertOptionListResolves($field, "columns.{$index}.options", "{$label} choices");
            }
        }

        if (MatrixColumns::needsSharedCells($config) && ! self::sourcedAndEmpty($config, 'cells')) {
            $this->assertOptionListResolves($field, 'cells', 'cells');
        }
    }

    /**
     * M185: a grid's rows or cells that are empty AND come from a list or a form — `<items>_list` or `<items>_source` present
     * and not null, as `ChoiceSource` reads a choice question's.
     *
     * @param  array<string, mixed>  $config
     */
    private static function sourcedAndEmpty(array $config, string $items): bool
    {
        return (array) ($config[$items] ?? []) === []
            && (($config["{$items}_list"] ?? null) !== null || ($config["{$items}_source"] ?? null) !== null);
    }

    /**
     * Assert a `config.<key>` option list ({value,label}[]) is non-empty, every option carries a non-empty
     * `value`, and the values are distinct — the shared shape check behind the grid rows/columns/cells.
     */
    private function assertOptionListResolves(FormField $field, string $configKey, string $label): void
    {
        $values = [];
        foreach ((array) data_get($field->config, $configKey, []) as $option) {
            if (! is_array($option) || ! array_key_exists('value', $option) || $option['value'] === null || $option['value'] === '') {
                throw PublishValidationException::matrixConfigInvalid($field->key, "a {$label} entry is missing its value");
            }
            $values[] = (string) $option['value'];
        }

        if ($values === []) {
            throw PublishValidationException::matrixConfigInvalid($field->key, "no {$label} defined");
        }
        if (count($values) !== count(array_unique($values))) {
            throw PublishValidationException::matrixConfigInvalid($field->key, "duplicate {$label} values");
        }
    }

    /**
     * A note's `config.content`, when present, must be a block list a respondent can be shown ({@see ContentBlocks}) —
     * and since M129 each image in it must be this form's own ({@see ContentImageOwnership}). The shape is asked first,
     * so the ownership query only ever sees well-formed uuids. Since M245 every marked word must name a term in this
     * version's glossary.
     *
     * @param  array<string, int>  $glossaryKeys  the version's glossary keys, as array keys
     */
    private function assertNoteContentResolves(FormField $field, string $formId, array $glossaryKeys): void
    {
        $content = data_get($field->config, 'content');
        if ($content === null) {
            return;
        }

        $problem = ContentBlocks::problem($content, strict: true);
        if ($problem !== null) {
            throw PublishValidationException::noteContentInvalid($field->key, $problem);
        }

        // M245: nested images too, each named by its dotted path ("3.2" inside a details block).
        $images = ContentBlocks::imageIds($content);
        $foreign = ContentImageOwnership::foreign($formId, array_column($images, 'id'));
        foreach ($images as ['block' => $block, 'id' => $id]) {
            if (in_array($id, $foreign, true)) {
                throw PublishValidationException::noteContentInvalid(
                    $field->key,
                    'block '.$block.'’s image is missing, belongs to another form, or failed its virus check — upload it again',
                );
            }
        }

        // M245 (`R-d0bbb7bb`): every marked word must find its term in this version's glossary. Refused here, never at
        // save, so an author may mark a word before defining it; a renamed or removed term is named, never re-pointed.
        foreach (ContentBlocks::termMarks($content) as ['block' => $block, 'term' => $term]) {
            if (! isset($glossaryKeys[Glossary::key($term)])) {
                throw PublishValidationException::noteContentInvalid(
                    $field->key,
                    'block '.$block.'’s glossary word “'.$term.'” is not in this form’s glossary — add it under Form settings → Glossary, or remove its [[ ]]',
                );
            }
        }
    }

    /**
     * M246 (`grid-question-table`) — a grid row's own settings at publish: its details are note content with no picture,
     * strictly as a note's are, within the row-details bounds ({@see GridRules::detailsProblem()}); and on a Grid, every
     * "Not needed" cell names one of the grid's columns. What a row's or column's condition may name is the expression
     * gate's. Since M245 (at this branch's merge after it) a glossary word in a row's details must find its term in the
     * version's glossary, as a note's must.
     *
     * @param  array<string, int>  $glossaryKeys  the version's glossary keys, as array keys
     */
    private function assertGridRowSettingsResolve(FormField $field, array $glossaryKeys): void
    {
        $config = (array) $field->config;
        $columns = array_flip(array_map(
            static fn (array $column): string => (string) ($column['value'] ?? ''),
            MatrixColumns::columns($config),
        ));

        foreach (array_values((array) ($config['rows'] ?? [])) as $index => $row) {
            if (! is_array($row)) {
                continue;
            }
            $label = 'row '.($index + 1);

            if (($row[GridRules::DETAILS] ?? null) !== null) {
                $problem = GridRules::detailsProblem($row[GridRules::DETAILS], strict: true);
                if ($problem !== null) {
                    throw PublishValidationException::matrixConfigInvalid($field->key, "{$label}'s details: {$problem}");
                }

                foreach (ContentBlocks::termMarks($row[GridRules::DETAILS]) as ['block' => $block, 'term' => $term]) {
                    if (! isset($glossaryKeys[Glossary::key($term)])) {
                        throw PublishValidationException::matrixConfigInvalid(
                            $field->key,
                            "{$label}'s details: block {$block}’s glossary word “{$term}” is not in this form’s glossary — add it under Form settings → Glossary, or remove its [[ ]]",
                        );
                    }
                }
            }

            $notNeeded = $row[GridRules::NOT_NEEDED] ?? [];
            if ($notNeeded === []) {
                continue;
            }
            if ($field->field_type !== FieldType::Matrix || ! is_array($notNeeded)) {
                throw PublishValidationException::matrixConfigInvalid($field->key, "{$label} marks cells “Not needed”, which only a Grid’s columns can be");
            }
            foreach ($notNeeded as $column) {
                if (! is_string($column) || ! isset($columns[$column])) {
                    throw PublishValidationException::matrixConfigInvalid($field->key, "{$label} marks a column “Not needed” that the grid does not have (".(is_string($column) ? $column : '?').')');
                }
            }
        }
    }

    /**
     * M243 (`R-1da063f4`): a question's answer limits must be meetable. A minimum above its maximum, for words or for
     * choices, refuses every answer; and a multi-select cannot ask for more choices than it has choices that can be
     * chosen together (its "only answer" choices stand alone, and a single one always meets the minimum). Choices that
     * come from another form or a list file are counted only when the respondent sees them, so they are not judged here.
     */
    private function assertAnswerLimitsResolve(FormField $field): void
    {
        $limits = $field->answerLimits();
        if ($limits === null) {
            return;
        }

        foreach (['words' => $limits['words'], 'choices' => $limits['choices']] as $noun => $pair) {
            if ($pair !== null && $pair['min'] !== null && $pair['max'] !== null && $pair['min'] > $pair['max']) {
                throw PublishValidationException::answerLimitsInvalid($field->key, "at least {$pair['min']} {$noun} is more than at most {$pair['max']}");
            }
        }

        $min = $limits['choices']['min'] ?? null;
        $config = $field->config;
        $typed = ($config['options_source'] ?? null) === null && ($config['options_list'] ?? null) === null;
        if ($min === null || ! $typed || ! is_array($config['options'] ?? null)) {
            return;
        }

        $together = count(array_filter($config['options'], static fn (mixed $option): bool => is_array($option) && ($option['exclusive'] ?? null) !== true));
        if ($min > max(1, $together)) {
            throw PublishValidationException::answerLimitsInvalid($field->key, "it asks for at least {$min} choices and has {$together} that can be chosen together");
        }
    }
}
