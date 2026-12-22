<?php

declare(strict_types=1);

use App\Services\Xlsform\XlsformDynamicDefault;

/*
|--------------------------------------------------------------------------
| M273 (`R-ddbf337d`) — whether ODK reads an XLSForm `default` cell as a formula, worked out once when the form
| opens, or as a literal. The dataset is pyxform's own output (`tests/fixtures/pyxform-dynamic-default.json`): its
| token stream for each cell and the `type` cells for which its `default_is_dynamic()` is true. The port must agree
| with both, so a cell this app writes means the same thing in ODK Collect and Kobo as it does here.
|--------------------------------------------------------------------------
*/

/** @return array{pyxform: string, types: list<string>, cases: list<array{cell: string, tokens: list<array{0: string, 1: string}>, dynamic_for: list<string>}>} */
function pyxformDynamicDefaultFixture(): array
{
    /** @var array{pyxform: string, types: list<string>, cases: list<array{cell: string, tokens: list<array{0: string, 1: string}>, dynamic_for: list<string>}>} $fixture */
    $fixture = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/fixtures/pyxform-dynamic-default.json'), true, flags: JSON_THROW_ON_ERROR);

    return $fixture;
}

it('lexes every cell exactly as pyxform does', function (): void {
    $fixture = pyxformDynamicDefaultFixture();
    expect($fixture['cases'])->not->toBeEmpty();

    foreach ($fixture['cases'] as $case) {
        expect(XlsformDynamicDefault::tokens($case['cell']))->toBe($case['tokens'], 'cell: '.json_encode($case['cell']));
    }
});

it('reads a default as a formula for exactly the type cells pyxform does', function (): void {
    $fixture = pyxformDynamicDefaultFixture();

    foreach ($fixture['cases'] as $case) {
        foreach ($fixture['types'] as $type) {
            expect(XlsformDynamicDefault::isDynamic($case['cell'], $type))
                ->toBe(in_array($type, $case['dynamic_for'], true), 'cell: '.json_encode($case['cell']).', type: '.$type);
        }
    }
});

it('writes a formula default so that ODK works it out once, whatever its shape', function (string $formula, string $type, string $written): void {
    $cell = XlsformDynamicDefault::forExport($formula, true, $type);

    expect($cell)->toBe($written)
        ->and(XlsformDynamicDefault::isDynamic($cell, $type) || is_numeric($cell))->toBeTrue();
})->with([
    'a reference sum stays as written' => ['${age} + 1', 'integer', '${age} + 1'],
    'a function call stays as written' => ['today()', 'date', 'today()'],
    'a number is the same value as a literal' => ['5', 'integer', '5'],
    'a quoted string is worked out, not filled in with its quotes' => ["'abc'", 'text', "concat('abc')"],
    'a comparison of constants is worked out' => ['5 > 3', 'text', 'concat(5 > 3)'],
    'a bracketed constant is worked out' => ['(5)', 'integer', 'concat((5))'],
    'a dash a date question reads as a literal is worked out' => ['1 - ${x}', 'date', 'concat(1 - ${x})'],
]);

it('writes a literal default as it is unless ODK would read it as a formula', function (string $literal, string $type, string $written): void {
    $cell = XlsformDynamicDefault::forExport($literal, false, $type);

    expect($cell)->toBe($written)
        ->and(XlsformDynamicDefault::fromImport($cell, $type))->toBe([$literal, false]);
})->with([
    'a word' => ['hello', 'text', 'hello'],
    'a hyphenated range ODK reads as two numbers' => ['1-2 years', 'text', '1-2 years'],
    'a date' => ['2020-01-01', 'date', '2020-01-01'],
    'a choice' => ['yes', 'select_one yes_no', 'yes'],
    'text with a spaced dash' => ['Mon - Fri', 'text', "concat('Mon - Fri')"],
    'text with a plus' => ['a + b', 'text', "concat('a + b')"],
    'text with an apostrophe and a dash' => ["it's 8 - 5", 'text', "concat('it', \"'\", 's 8 - 5')"],
    'text that looks like a reference' => ['${name}', 'text', "concat('\${name}')"],
    'a dash on a date question is a literal there' => ['Mon - Fri', 'date', 'Mon - Fri'],
]);

it('reads a default back as a formula only where ODK would', function (string $cell, string $type, array $read): void {
    expect(XlsformDynamicDefault::fromImport($cell, $type))->toBe($read);
})->with([
    "Kobo's today() on a date question" => ['today()', 'date', ['today()', true]],
    'a reference sum' => ['${a} + 1', 'integer', ['${a} + 1', true]],
    'a literal date' => ['2020-01-01', 'date', ['2020-01-01', false]],
    'a word' => ['hello', 'text', ['hello', false]],
    'brackets alone are a literal to ODK' => ['(none)', 'text', ['(none)', false]],
    'a concat of a word ODK would not misread stays a formula' => ["concat('abc')", 'text', ["concat('abc')", true]],
    'a concat with a reference stays a formula' => ["concat('a', \${b})", 'text', ["concat('a', \${b})", true]],
    'the export spelling of a literal comes back as the literal' => ["concat('Mon - Fri')", 'text', ['Mon - Fri', false]],
    'double-quoted pieces too' => ['concat("a + b")', 'text', ['a + b', false]],
]);
