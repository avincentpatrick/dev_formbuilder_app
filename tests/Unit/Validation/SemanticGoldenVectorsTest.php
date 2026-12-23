<?php

declare(strict_types=1);

use App\Enums\ComparisonOperator;
use App\Enums\FieldType;
use App\Enums\LogicOperator;
use App\Enums\RequiredMode;
use App\Enums\ValidationRuleType;
use App\Services\Expressions\ExpressionEvaluator;
use App\Services\Validation\SemanticError;
use App\Services\Validation\SemanticInput;
use Illuminate\Support\Collection;

/*
|--------------------------------------------------------------------------
| F3 golden semantic-validation runner (the validation drift contract, Risk R3).
|--------------------------------------------------------------------------
| Pure Pest Unit (no DB, no container). Iterates the language-neutral fixtures under
| tests/golden/validation/*.json — a schema fragment + answers → the expected relevance mask, errors,
| effective answers, and computed values. These are the SAME files the Phase-1 TypeScript engine will run,
| so relevance / required / skip / constraint drift between the two engines is a CI failure. Ids are set
| equal to keys, so field references resolve through an identity id→key map.
*/

function semanticGoldenDir(): string
{
    return dirname(__DIR__, 2).'/golden/validation';
}

/**
 * @param  array<string, mixed>  $schema
 * @param  array<string, mixed>  $answers
 */
function buildSemanticInput(array $schema, array $answers, string $locale, ?string $now = null): SemanticInput
{
    $sections = [];
    foreach (($schema['sections'] ?? []) as $index => $section) {
        $attributes = ['id' => $section['key'], 'key' => $section['key'], 'sequence' => $index];
        if (isset($section['relevant'])) {
            $attributes['relevant_expression'] = $section['relevant'];
        }
        if (isset($section['repeatable'])) {
            $attributes['is_repeatable'] = $section['repeatable'];
        }
        if (isset($section['min'])) {
            $attributes['min_instances'] = $section['min'];
        }
        if (isset($section['max'])) {
            $attributes['max_instances'] = $section['max'];
        }
        $sections[] = makeSchemaSection($attributes);
    }

    $fields = [];
    $validations = [];
    foreach ($schema['fields'] as $index => $field) {
        $attributes = ['id' => $field['key'], 'key' => $field['key'], 'sequence' => $index];
        if (isset($field['field_type'])) {
            $attributes['field_type'] = FieldType::from($field['field_type']);
        }
        if (isset($field['is_required'])) {
            $attributes['is_required'] = RequiredMode::from($field['is_required']);
        }
        if (isset($field['section'])) {
            $attributes['form_section_id'] = $field['section'];
        }
        if (isset($field['relevant'])) {
            $attributes['relevant_expression'] = $field['relevant'];
        }
        if (isset($field['calculate'])) {
            $attributes['config'] = ['calculated_formula' => $field['calculate']];
        }
        // Choice-membership options (G4a): a vector's `options` list of value strings → config.options
        // objects, exactly the shape the real FormField.config carries.
        if (isset($field['options'])) {
            $attributes['config'] = ['options' => array_map(static fn (string $v): array => ['value' => $v], $field['options'])];
        }
        // Cascading hierarchy (G4a): `cascade.levels` (keys) + `cascade.options` (value/level/parent).
        if (isset($field['cascade'])) {
            $attributes['config'] = [
                'levels' => array_map(static fn (string $key): array => ['key' => $key], $field['cascade']['levels']),
                'options' => $field['cascade']['options'],
            ];
        }
        // Composite grid config (G4b): a vector's `grid.rows`/`columns`/`cells` value lists → config option
        // objects (`{value}`), the shape the real FormField.config carries + the PHP engine reads. The TS
        // mirror consumes the same `grid` fragment directly (its SchemaField.grid is the value lists).
        // M183 (`R-5033e87e`): a vector's `grid.column_specs` (keyed by column value) → that column object's own
        // `type`, `options` (as `{value}` objects) and `required`, the shape the builder saves.
        if (isset($field['grid'])) {
            $specs = $field['grid']['column_specs'] ?? [];
            // M246: a vector's `grid.row_rules` (keyed by row value) → that row object's `relevant` and `not_needed`,
            // and a column spec's `relevant`, `needed_when` and `required_when` → that column object's own keys.
            $rowRules = $field['grid']['row_rules'] ?? [];
            $gridConfig = [
                'rows' => array_map(static fn (string $v): array => [
                    'value' => $v,
                    ...array_filter([
                        'relevant' => $rowRules[$v]['relevant'] ?? null,
                        'not_needed' => $rowRules[$v]['not_needed'] ?? null,
                    ], static fn (mixed $x): bool => $x !== null),
                ], $field['grid']['rows'] ?? []),
                'columns' => array_map(static fn (string $v): array => [
                    'value' => $v,
                    ...array_filter([
                        'type' => $specs[$v]['type'] ?? null,
                        'options' => isset($specs[$v]['options'])
                            ? array_map(static fn (string $o): array => ['value' => $o], $specs[$v]['options'])
                            : null,
                        'required' => $specs[$v]['required'] ?? null,
                        'relevant' => $specs[$v]['relevant'] ?? null,
                        'needed_when' => $specs[$v]['needed_when'] ?? null,
                        'required_when' => $specs[$v]['required_when'] ?? null,
                    ], static fn (mixed $x): bool => $x !== null),
                ], $field['grid']['columns'] ?? []),
            ];
            if (isset($field['grid']['cells'])) {
                $gridConfig['cells'] = array_map(static fn (string $v): array => ['value' => $v], $field['grid']['cells']);
            }
            $attributes['config'] = $gridConfig;
        }
        // Media count bounds (G6): a vector's `media.min`/`media.max` → config.min_count/max_count, the shape
        // the real FormField.config carries + the PHP engine's mediaCountBounds reads. The TS mirror maps the
        // same fragment to SchemaField.media.
        if (isset($field['media'])) {
            $attributes['config'] = [
                'min_count' => $field['media']['min'] ?? null,
                'max_count' => $field['media']['max'] ?? null,
            ];
        }
        // M177 (`R-f44e9d00`): Show to respondents — MERGED into whatever config the branches above assigned, never
        // assigned over it, so a vector may pair a visibility with a formula, options or a grid.
        if (isset($field['visibility'])) {
            $attributes['config'] = [...($attributes['config'] ?? []), 'visibility' => $field['visibility']];
        }
        // M243 (`R-1da063f4`): answer limits — `words`/`choices` {min, max} → config.min_words/max_words and
        // min_choices/max_choices, and `exclusive` (a list of option values) → `exclusive: true` on those options. MERGED,
        // like visibility, so a vector pairs them with `options`. The TS mirror maps the same fragments to SchemaField.
        if (isset($field['words'])) {
            $attributes['config'] = [...($attributes['config'] ?? []), 'min_words' => $field['words']['min'] ?? null, 'max_words' => $field['words']['max'] ?? null];
        }
        if (isset($field['choices'])) {
            $attributes['config'] = [...($attributes['config'] ?? []), 'min_choices' => $field['choices']['min'] ?? null, 'max_choices' => $field['choices']['max'] ?? null];
        }
        if (isset($field['exclusive'])) {
            $attributes['config']['options'] = array_map(
                static fn (array $option): array => in_array($option['value'], $field['exclusive'], true) ? [...$option, 'exclusive' => true] : $option,
                $attributes['config']['options'] ?? [],
            );
        }
        $fields[] = makeSchemaField($attributes);

        foreach (($field['rules'] ?? []) as $ruleIndex => $rule) {
            $validations[] = makeValidationRow(buildRuleAttributes($rule, $field['key'], $ruleIndex));
        }
    }

    return new SemanticInput(new Collection($fields), new Collection($sections), new Collection($validations), $answers, $locale, $now);
}

/**
 * @param  array<string, mixed>  $rule
 * @return array<string, mixed>
 */
function buildRuleAttributes(array $rule, string $fieldKey, int $index): array
{
    $attributes = [
        'id' => $rule['id'] ?? "{$fieldKey}-{$index}",
        'form_field_id' => $fieldKey,
        'sequence' => $rule['sequence'] ?? $index,
    ];
    if (isset($rule['rule_type'])) {
        $attributes['rule_type'] = ValidationRuleType::from($rule['rule_type']);
    }
    if (isset($rule['operator'])) {
        $attributes['operator'] = ComparisonOperator::from($rule['operator']);
    }
    if (isset($rule['related'])) {
        $attributes['related_form_field_id'] = $rule['related'];
    }
    if (isset($rule['rule_value'])) {
        $attributes['rule_value'] = $rule['rule_value'];
    }
    if (isset($rule['expression'])) {
        $attributes['expression'] = $rule['expression'];
    }
    if (isset($rule['logic_group'])) {
        $attributes['logic_group'] = $rule['logic_group'];
    }
    if (isset($rule['logic_operator'])) {
        $attributes['logic_operator'] = LogicOperator::from($rule['logic_operator']);
    }
    if (isset($rule['error_message'])) {
        $attributes['error_message'] = $rule['error_message'];
    }
    if (isset($rule['error_message_translations'])) {
        $attributes['error_message_translations'] = $rule['error_message_translations'];
    }

    return $attributes;
}

/**
 * @param  list<array{field: string, rule: string}>  $errors
 * @return list<array{field: string, rule: string}>
 */
function sortSemanticErrors(array $errors): array
{
    usort($errors, static fn (array $a, array $b): int => [$a['field'], $a['rule']] <=> [$b['field'], $b['rule']]);

    return $errors;
}

/**
 * @return list<array<string, mixed>>
 */
function loadSemanticVectorFiles(): array
{
    $out = [];

    foreach (glob(semanticGoldenDir().'/*.json') ?: [] as $file) {
        if (basename($file) === 'manifest.json') {
            continue;
        }

        /** @var list<array<string, mixed>> $cases */
        $cases = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        foreach ($cases as $case) {
            $out[] = $case;
        }
    }

    return $out;
}

dataset('semantic vectors', function (): iterable {
    foreach (loadSemanticVectorFiles() as $case) {
        /** @var string $name */
        $name = $case['name'];
        yield $name => [$case];
    }
});

it('matches the golden semantic vector', function (array $case): void {
    expect($case['grammar_version'])->toBe(ExpressionEvaluator::GRAMMAR_VERSION);

    $input = buildSemanticInput($case['schema'], $case['answers'] ?? [], $case['locale'] ?? 'en', $case['now'] ?? null);
    $result = makeSemanticValidator()->evaluate($input);

    /** @var array<string, mixed> $expected */
    $expected = $case['expected'];

    expect($result->fieldRelevance)->toEqual($expected['relevance']['fields'] ?? []);
    expect($result->sectionRelevance)->toEqual($expected['relevance']['sections'] ?? []);
    expect($result->effectiveAnswers)->toEqual($expected['effective_answers'] ?? []);
    expect($result->computed)->toEqual($expected['computed'] ?? []);
    expect($result->repeatFieldRelevance)->toEqual($expected['repeat_relevance'] ?? []);
    // M293 (`R-1c31e7cf`): each repeatable section's calculations, one map per entry — checked in every vector, so a
    // vector without the key proves no section computed anything.
    expect($result->repeatComputed)->toEqual($expected['repeat_computed'] ?? []);
    // M246: which of each grid's rows, columns and cells are asked — checked wherever a vector states it.
    if (array_key_exists('grid_relevance', $expected)) {
        expect($result->gridRelevance)->toEqual($expected['grid_relevance']);
    }

    $actual = array_map(
        static fn (SemanticError $error): array => ['field' => $error->path(), 'rule' => $error->rule],
        $result->errors,
    );
    expect(sortSemanticErrors($actual))->toEqual(sortSemanticErrors($expected['errors'] ?? []));
})->with('semantic vectors');

it('enforces the semantic manifest count-parity, per-file, and name-uniqueness guards', function (): void {
    /** @var array{total: int, files: array<string, int>} $manifest */
    $manifest = json_decode((string) file_get_contents(semanticGoldenDir().'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);

    $perFile = [];
    $names = [];
    $loaded = 0;

    foreach (glob(semanticGoldenDir().'/*.json') ?: [] as $file) {
        if (basename($file) === 'manifest.json') {
            continue;
        }

        /** @var list<array<string, mixed>> $cases */
        $cases = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
        $perFile[basename($file, '.json')] = count($cases);
        $loaded += count($cases);

        foreach ($cases as $case) {
            $names[] = (string) $case['name'];
        }
    }

    expect($loaded)->toBe($manifest['total']);
    expect($perFile)->toEqual($manifest['files']);
    expect(count(array_unique($names)))->toBe($manifest['total']);
});
