<?php

declare(strict_types=1);

use App\Services\Xlsform\CascadeResolver;
use App\Services\Xlsform\Dto\FieldSpec;
use App\Services\Xlsform\Dto\ImportPlan;
use App\Services\Xlsform\Dto\RawWorkbook;
use App\Services\Xlsform\GeoWireConverter;
use App\Services\Xlsform\XlsformImportParser;
use App\Services\Xlsform\XlsformTypeMap;

/*
|--------------------------------------------------------------------------
| M282 (`R-c260bb0b`) — a name the import renames is renamed everywhere the form names it.
|--------------------------------------------------------------------------
| `sanitizeKeys()` turns an ODK name that is not a valid key into one (`Age` → `age`, `q1-a` → `q1_a`). Before
| M282 every `${Age}` stayed as it was, so the form would not publish until each was fixed by hand. A file of its
| own because held pull requests edit `XlsformImportParserTest.php`; helpers are prefixed `renameImport*` because
| Pest loads every test file into one process.
*/

function renameImportParse(array $survey, array $choices = []): ImportPlan
{
    $parser = new XlsformImportParser(new XlsformTypeMap, new GeoWireConverter, new CascadeResolver);

    return $parser->parse(new RawWorkbook([
        'survey' => ['headers' => [], 'rows' => $survey],
        'choices' => ['headers' => [], 'rows' => $choices],
        'settings' => ['headers' => [], 'rows' => []],
    ]));
}

function renameImportField(ImportPlan $plan, string $key): FieldSpec
{
    foreach ($plan->fields as $field) {
        if ($field->key === $key) {
            return $field;
        }
    }

    throw new RuntimeException("No field {$key}");
}

it('carries a renamed question into every condition, formula, constraint, label and hint that names it', function (): void {
    $plan = renameImportParse([
        ['type' => 'integer', 'name' => 'Age', 'label' => 'Age'],
        [
            'type' => 'text', 'name' => 'greet',
            'label' => 'You are ${Age}', 'label::Filipino (fil)' => 'Ikaw ay ${Age}',
            'hint' => 'Check ${Age}', 'hint::Filipino (fil)' => 'Tingnan ${Age}',
            'relevant' => '${Age} >= 18', 'constraint' => '. != ${Age}',
        ],
        ['type' => 'calculate', 'name' => 'months', 'calculation' => '${Age} * 12'],
        ['type' => 'text', 'name' => 'echo', 'label' => 'Echo', 'calculation' => '${Age}'],
    ]);

    expect(renameImportField($plan, 'age')->label)->toBe('Age');

    // The translations' text, not their keys: a held change (#580) keys a language by its code (`fil`).
    $greet = renameImportField($plan, 'greet');
    expect($greet->label)->toBe('You are ${age}')
        ->and(array_values($greet->labelTranslations ?? []))->toBe(['Ikaw ay ${age}'])
        ->and($greet->hint)->toBe('Check ${age}')
        ->and(array_values($greet->hintTranslations ?? []))->toBe(['Tingnan ${age}'])
        ->and($greet->relevantExpression)->toBe('${age} >= 18')
        ->and($greet->validations[0]->expression)->toBe('. != ${age}');

    expect(renameImportField($plan, 'months')->config['calculated_formula'])->toBe('${age} * 12');

    $echo = renameImportField($plan, 'echo');
    expect($echo->defaultValueIsExpression)->toBeTrue()
        ->and($echo->defaultValue)->toBe('${age}');
});

it('carries a renamed group into the conditions that name it, and a renamed question into the group', function (): void {
    $plan = renameImportParse([
        ['type' => 'integer', 'name' => 'Age', 'label' => 'Age'],
        ['type' => 'begin repeat', 'name' => 'Members', 'label' => 'People aged ${Age}', 'relevant' => '${Age} > 0'],
        ['type' => 'text', 'name' => 'who', 'label' => 'Who'],
        ['type' => 'end repeat', 'name' => 'Members'],
        ['type' => 'integer', 'name' => 'total', 'label' => 'Total', 'relevant' => 'count(${Members}) > 0'],
    ]);

    $section = $plan->sections[0];
    expect($section->key)->toBe('members')
        ->and($section->label)->toBe('People aged ${age}')
        ->and($section->relevantExpression)->toBe('${age} > 0')
        ->and(renameImportField($plan, 'total')->relevantExpression)->toBe('count(${members}) > 0');
});

it('reads an ODK name with a hyphen or a dot, which the expression grammar cannot', function (): void {
    $plan = renameImportParse(
        [
            ['type' => 'select_one yn', 'name' => 'q1-a', 'label' => 'Q1'],
            ['type' => 'text', 'name' => 'q1.b', 'label' => 'Q1b'],
            ['type' => 'text', 'name' => 'why', 'label' => 'Why ${q1.b}?', 'relevant' => "\${q1-a} = 'yes' and \${q1.b} != ''"],
        ],
        [
            ['list_name' => 'yn', 'name' => 'yes', 'label' => 'Yes'],
            ['list_name' => 'yn', 'name' => 'no', 'label' => 'No'],
        ],
    );

    $why = renameImportField($plan, 'why');
    expect($why->relevantExpression)->toBe("\${q1_a} = 'yes' and \${q1_b} != ''")
        ->and($why->label)->toBe('Why ${q1_b}?');
});

it('leaves a quoted ${…} in a formula and a $${ escape in a label as text, as the app reads them', function (): void {
    $plan = renameImportParse([
        ['type' => 'integer', 'name' => 'Age', 'label' => 'Age'],
        [
            'type' => 'text', 'name' => 'quoted',
            'label' => 'Cost $${Age} for ${Age}',
            'relevant' => "\${Age} > 1 and 'x\${Age}' != concat(\"\${Age}\", \${Age})",
        ],
    ]);

    $quoted = renameImportField($plan, 'quoted');
    expect($quoted->relevantExpression)->toBe("\${age} > 1 and 'x\${Age}' != concat(\"\${Age}\", \${age})")
        ->and($quoted->label)->toBe('Cost $${Age} for ${age}');
});

it('renames in one pass, so Age and age beside each other do not chain', function (): void {
    $plan = renameImportParse([
        ['type' => 'integer', 'name' => 'Age', 'label' => 'A'],
        ['type' => 'integer', 'name' => 'age', 'label' => 'B'],
        ['type' => 'text', 'name' => 'both', 'label' => 'Both', 'relevant' => '${Age} > ${age}'],
    ]);

    expect(renameImportField($plan, 'age')->label)->toBe('A')
        ->and(renameImportField($plan, 'age_2')->label)->toBe('B')
        ->and(renameImportField($plan, 'both')->relevantExpression)->toBe('${age} > ${age_2}');
});

it('leaves a name that occurs twice alone, because a reference to it cannot say which one it means', function (): void {
    $plan = renameImportParse([
        ['type' => 'begin group', 'name' => 'g1', 'label' => 'One'],
        ['type' => 'text', 'name' => 'name', 'label' => 'First'],
        ['type' => 'end group', 'name' => 'g1'],
        ['type' => 'begin group', 'name' => 'g2', 'label' => 'Two'],
        ['type' => 'text', 'name' => 'name', 'label' => 'Second'],
        ['type' => 'end group', 'name' => 'g2'],
        ['type' => 'text', 'name' => 'check', 'label' => 'Check', 'relevant' => "\${name} != ''"],
    ]);

    expect(renameImportField($plan, 'name_2')->label)->toBe('Second')
        ->and(renameImportField($plan, 'check')->relevantExpression)->toBe("\${name} != ''")
        ->and($plan->warnings)->toContain('The field name “name” is not a valid key; imported as “name_2”.');
});

it('warns once per renamed key, saying how many references were changed', function (): void {
    $plan = renameImportParse([
        ['type' => 'integer', 'name' => 'Age', 'label' => 'Age'],
        ['type' => 'text', 'name' => 'greet', 'label' => 'You are ${Age}', 'relevant' => '${Age} >= 18', 'constraint' => '. != ${Age}'],
        ['type' => 'begin group', 'name' => 'Home', 'label' => 'Home'],
        ['type' => 'text', 'name' => 'Spare', 'label' => 'Spare'],
        ['type' => 'end group', 'name' => 'Home'],
        ['type' => 'text', 'name' => 'where', 'label' => 'Where', 'relevant' => 'count(${Home}) > 0'],
    ]);

    expect($plan->warnings)
        ->toContain('The field name “Age” is not a valid key; imported as “age”, and its 3 references were changed to match.')
        ->toContain('The section name “Home” is not a valid key; imported as “home”, and its one reference was changed to match.')
        ->toContain('The field name “Spare” is not a valid key; imported as “spare”.');

    $ageWarnings = array_filter($plan->warnings, static fn (string $w): bool => str_contains($w, '“Age”'));
    expect($ageWarnings)->toHaveCount(1);
});
