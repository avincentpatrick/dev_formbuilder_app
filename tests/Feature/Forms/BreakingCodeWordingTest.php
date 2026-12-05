<?php

declare(strict_types=1);

use App\Services\Forms\SchemaChangeClassifier;
use App\Services\Forms\VersionComparison;

/*
|--------------------------------------------------------------------------
| M264 (`R-f789ed9c`) — every breaking code has both of its wordings.
|--------------------------------------------------------------------------
| `SchemaChangeClassifier::breakingCodeOf()` answers with a code, and two places word it: the classifier's own
| `breakingChange()` for the publish summary, and `version-compare.ts`'s `BREAKING_WORDS` for the Compare page. A code
| either lacks fails silently — `breakingChange()`'s `default => null` drops the change from the summary, and the page
| reads "Answers may not compare across these versions: ." Adding the NARROWED code is what made the pairing worth a
| gate: three files must move together, and nothing tied them.
|
| Read from the source rather than called: `breakingChange()` takes two live questions, and the page's words are
| TypeScript. A file that cannot be read fails the gate rather than passing it empty.
*/

/** The classifier's public string constants — its codes. */
function classifierBreakingCodes(): array
{
    $codes = [];
    foreach ((new ReflectionClass(SchemaChangeClassifier::class))->getReflectionConstants() as $constant) {
        if ($constant->isPublic() && is_string($constant->getValue())) {
            $codes[$constant->getName()] = $constant->getValue();
        }
    }

    return $codes;
}

/** The constant names `breakingChange()`'s match words, read from its own body. */
function wordedInSummary(): array
{
    $method = new ReflectionMethod(SchemaChangeClassifier::class, 'breakingChange');
    $lines = file((string) $method->getFileName());
    expect($lines)->not->toBeFalse();
    $body = implode('', array_slice($lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1));

    preg_match_all('/self::([A-Z_]+)\s*=>/', $body, $arms);

    return $arms[1];
}

/** `BREAKING_WORDS`' keys, read from the page's module. */
function wordedOnComparePage(): array
{
    $source = file_get_contents(base_path('resources/js/Pages/forms/version-compare.ts'));
    expect($source)->toBeString();
    expect(preg_match('/const BREAKING_WORDS[^{]*\{(.*?)\n\};/s', (string) $source, $block))->toBe(1);
    preg_match_all('/^\s*([a-z_]+)\s*:/m', $block[1], $keys);

    return $keys[1];
}

it('finds the codes it checks', function (): void {
    // A floor, so a renamed method or a moved object literal cannot turn the two checks below into empty passes.
    expect(classifierBreakingCodes())->toHaveKeys(['TYPE', 'REQUIRED', 'INDEXING', 'NARROWED'])
        ->and(wordedInSummary())->not->toBeEmpty()
        ->and(wordedOnComparePage())->not->toBeEmpty();
});

it('words every classifier code in the publish summary', function (): void {
    expect(array_diff(array_keys(classifierBreakingCodes()), wordedInSummary()))->toBe([]);
});

it('words every code the Compare page can show, and no code that does not exist', function (): void {
    $codes = [...array_values(classifierBreakingCodes()), VersionComparison::REMOVED];
    $words = wordedOnComparePage();

    expect(array_values(array_diff($codes, $words)))->toBe([])
        ->and(array_values(array_diff($words, $codes)))->toBe([]);
});
