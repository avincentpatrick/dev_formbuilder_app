<?php

declare(strict_types=1);

namespace App\Services\Forms;

use App\Enums\FieldType;
use App\Exceptions\Forms\FormException;
use App\Rules\ContentBlocks;
use App\Services\Xlsform\XlsformImportParser;
use App\Support\Forms\Glossary;
use App\Support\Forms\GridRules;

/**
 * Fail-closed structural validation of a schema blueprint BEFORE any row is written (Increment G9a) — the
 * same "parse/validate fully upfront" discipline {@see XlsformImportParser} applies to
 * an uploaded workbook. A blueprint reaches the materializer from a stored `form_templates.schema_blueprint`
 * (which the seed-drift test also runs through here), so this guards both platform content correctness and
 * instantiate-time defense against a corrupt/hand-edited blueprint. Throws {@see FormException::invalidBlueprint}.
 *
 * The rules mirror the invariants {@see SchemaSnapshotSerializer} guarantees on the way out: `sections`/`fields`
 * are lists, section and field `key`s are unique, every `section_key`/`related_field_key` resolves, every
 * `field_type` is a real member of the current catalog (the catalog-drift guard, onboarding-content-plan §4),
 * and every validation sets exactly one of `rule_type` / `expression` (the DB `rule_xor_chk` CHECK — enforced
 * here so a hand-authored / seeded blueprint fails as a clean FormException rather than a raw 23514 in the
 * materializer, which is what makes it reachable once G9b's library items carry validations).
 */
final class BlueprintValidator
{
    /**
     * @param  array<string, mixed>  $blueprint
     */
    public function validate(array $blueprint): void
    {
        $sections = $blueprint['sections'] ?? [];
        $fields = $blueprint['fields'] ?? [];

        if (! is_array($sections) || ! array_is_list($sections)) {
            throw FormException::invalidBlueprint('The blueprint "sections" must be a list.');
        }
        if (! is_array($fields) || ! array_is_list($fields)) {
            throw FormException::invalidBlueprint('The blueprint "fields" must be a list.');
        }

        $sectionKeys = [];
        foreach ($sections as $section) {
            $key = is_array($section) ? ($section['key'] ?? null) : null;
            if (! is_string($key) || $key === '') {
                throw FormException::invalidBlueprint('Every blueprint section needs a non-empty "key".');
            }
            if (isset($sectionKeys[$key])) {
                throw FormException::invalidBlueprint("Duplicate section key in blueprint: {$key}.");
            }
            $sectionKeys[$key] = true;
        }

        $fieldKeys = [];
        foreach ($fields as $field) {
            if (! is_array($field)) {
                throw FormException::invalidBlueprint('Every blueprint field must be an object.');
            }

            $key = $field['key'] ?? null;
            if (! is_string($key) || $key === '') {
                throw FormException::invalidBlueprint('Every blueprint field needs a non-empty "key".');
            }
            if (isset($fieldKeys[$key])) {
                throw FormException::invalidBlueprint("Duplicate field key in blueprint: {$key}.");
            }
            $fieldKeys[$key] = true;

            $type = $field['field_type'] ?? null;
            if (! is_string($type) || FieldType::tryFrom($type) === null) {
                throw FormException::invalidBlueprint("Unknown field_type in blueprint field \"{$key}\": ".var_export($type, true).'.');
            }

            $sectionKey = $field['section_key'] ?? null;
            if ($sectionKey !== null && ! isset($sectionKeys[$sectionKey])) {
                throw FormException::invalidBlueprint("Field \"{$key}\" references an unknown section_key: {$sectionKey}.");
            }

            $this->assertNoteContent($field, "Field \"{$key}\"");
        }

        // Second pass: each validation is well-formed (rule_xor_chk) and its cross-field reference resolves
        // now that every field key is known.
        foreach ($fields as $field) {
            foreach (($field['validations'] ?? []) as $validation) {
                if (! is_array($validation)) {
                    continue;
                }
                $this->assertValidationXor($validation);
                $relatedKey = $validation['related_field_key'] ?? null;
                if ($relatedKey !== null && ! isset($fieldKeys[$relatedKey])) {
                    throw FormException::invalidBlueprint("A validation references an unknown related_field_key: {$relatedKey}.");
                }
            }
        }

        // M245 (`R-d0bbb7bb`): the glossary a snapshot carries, when it carries one — an older template has no key.
        if (array_key_exists('glossary', $blueprint)) {
            $problem = Glossary::problem($blueprint['glossary']);
            if ($problem !== null) {
                throw FormException::invalidBlueprint("The blueprint's glossary is invalid: {$problem}.");
            }
        }
    }

    /**
     * Validate a SINGLE field blueprint before {@see SchemaBlueprintMaterializer::materializeField} (Increment
     * G9b — a field-library item). A standalone question carries no sibling fields, so `related_field_key`
     * references are NOT resolved here (materializeField nulls unresolved refs by design). Enforces the
     * field_type catalog-drift guard and the `rule_xor_chk` invariant that materializeField itself does not
     * check (only `validate()` runs inside `materializeInto`).
     *
     * @param  array<string, mixed>  $fieldBlueprint
     */
    public function validateField(array $fieldBlueprint): void
    {
        $type = $fieldBlueprint['field_type'] ?? null;
        if (! is_string($type) || FieldType::tryFrom($type) === null) {
            throw FormException::invalidBlueprint('Unknown field_type in library item: '.var_export($type, true).'.');
        }

        foreach (($fieldBlueprint['validations'] ?? []) as $validation) {
            if (is_array($validation)) {
                $this->assertValidationXor($validation);
            }
        }

        $this->assertNoteContent($fieldBlueprint, 'The library item');
    }

    /**
     * A note's content blocks (Increment M125, `R-6dedc3a9`), checked as leniently as the builder's own save does — the
     * template materializer and the question library write `config` verbatim, so this is the one door they share. The
     * strict check, which refuses a blank heading, is publish's ({@see StructuralValidationGate}).
     *
     * @param  array<string, mixed>  $field
     */
    private function assertNoteContent(array $field, string $subject): void
    {
        $this->assertGridRowDetails($field, $subject);

        $content = is_array($field['config'] ?? null) ? ($field['config']['content'] ?? null) : null;
        if (($field['field_type'] ?? null) !== FieldType::Note->value || $content === null) {
            return;
        }

        $problem = ContentBlocks::problem($content, strict: false);
        if ($problem !== null) {
            throw FormException::invalidBlueprint("{$subject} is a note whose content is invalid: {$problem}.");
        }
    }

    /**
     * M246 (`grid-question-table`): a grid row's details are note content too, written verbatim by the same two doors, so
     * they are checked here as leniently as the builder's save checks them ({@see GridRules::detailsProblem()}).
     *
     * @param  array<string, mixed>  $field
     */
    private function assertGridRowDetails(array $field, string $subject): void
    {
        $type = FieldType::tryFrom((string) ($field['field_type'] ?? ''));
        $rows = is_array($field['config'] ?? null) ? ($field['config']['rows'] ?? null) : null;
        if ($type === null || ! $type->isComposite() || ! is_array($rows)) {
            return;
        }

        foreach (array_values($rows) as $index => $row) {
            $details = is_array($row) ? ($row[GridRules::DETAILS] ?? null) : null;
            if ($details === null) {
                continue;
            }
            $problem = GridRules::detailsProblem($details, strict: false);
            if ($problem !== null) {
                throw FormException::invalidBlueprint("{$subject} is a grid whose row ".($index + 1)."'s details are invalid: {$problem}.");
            }
        }
    }

    /**
     * The `rule_xor_chk` invariant: a validation is EITHER a structured rule (`rule_type` set) OR a raw
     * `expression` — exactly one, never both, never neither.
     *
     * @param  array<string, mixed>  $validation
     */
    private function assertValidationXor(array $validation): void
    {
        $hasRuleType = ($validation['rule_type'] ?? null) !== null;
        $hasExpression = ($validation['expression'] ?? null) !== null;

        if ($hasRuleType === $hasExpression) {
            throw FormException::invalidBlueprint('Every validation must set exactly one of "rule_type" or "expression".');
        }
    }
}
