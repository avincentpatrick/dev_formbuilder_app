<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Services\Xlsform\XlsformTypeMap;

/*
|--------------------------------------------------------------------------
| Increment G7a — the FieldType ⇄ XLSForm type map (xlsform-interop-spec §3). Forward drives export, reverse
| drives import; the conservative import rules (§3) are pinned here.
|--------------------------------------------------------------------------
*/

function typeMap(): XlsformTypeMap
{
    return new XlsformTypeMap;
}

it('maps every FieldType forward', function (): void {
    foreach (FieldType::cases() as $type) {
        expect(typeMap()->toXlsform($type)->type)->not->toBe('');
    }
});

it('flags exactly the documented lossy types as export-only', function (): void {
    $exportOnly = array_filter(
        FieldType::cases(),
        fn (FieldType $t): bool => typeMap()->toXlsform($t)->exportOnly,
    );

    expect(array_map(fn (FieldType $t): string => $t->value, array_values($exportOnly)))
        ->toEqualCanonicalizing(['duration', 'likert_matrix', 'matrix', 'page_break']);
});

it('maps the representative forward tokens + appearances', function (): void {
    $map = typeMap();

    expect($map->toXlsform(FieldType::ShortText)->type)->toBe('text')
        ->and($map->toXlsform(FieldType::LongText)->appearance)->toBe('multiline')
        ->and($map->toXlsform(FieldType::Dropdown)->appearance)->toBe('minimal')
        ->and($map->toXlsform(FieldType::Signature))->toMatchObject(['type' => 'image', 'appearance' => 'signature'])
        ->and($map->toXlsform(FieldType::Datetime)->type)->toBe('dateTime')
        ->and($map->toXlsform(FieldType::Duration)->type)->toBe('decimal')
        ->and($map->toXlsform(FieldType::Geoshape)->type)->toBe('geoshape');
});

it('resolves reverse tokens with appearance disambiguation', function (): void {
    $map = typeMap();

    expect($map->toFieldType('text'))->toBe(FieldType::ShortText)
        ->and($map->toFieldType('text', 'multiline'))->toBe(FieldType::LongText)
        ->and($map->toFieldType('integer'))->toBe(FieldType::Integer)
        ->and($map->toFieldType('select_multiple things'))->toBe(FieldType::MultiSelect)
        ->and($map->toFieldType('select_one', 'minimal'))->toBe(FieldType::Dropdown)
        ->and($map->toFieldType('image', 'signature'))->toBe(FieldType::Signature)
        ->and($map->toFieldType('geopoint'))->toBe(FieldType::Geopoint);
});

/*
 * M296 (`R-2133ab3c`) — an ODK appearance is a list of space-separated tokens, so the type map reads tokens.
 * It used to compare the whole cell, and `minimal autocomplete` — a dropdown in every ODK client — came in
 * as a Single choice; so did `multiline thousands-sep` as a Short text and `signature new-front` as a photo.
 */
it('reads an appearance as space-separated tokens, as ODK does (M296)', function (): void {
    $map = typeMap();

    expect($map->toFieldType('select_one yn', 'minimal autocomplete'))->toBe(FieldType::Dropdown)
        ->and($map->toFieldType('select_one yn', "autocomplete\tMINIMAL"))->toBe(FieldType::Dropdown)
        ->and($map->toFieldType('select_one yn', "minimal search('cities')"))->toBe(FieldType::Dropdown)
        ->and($map->toFieldType('text', 'multiline thousands-sep'))->toBe(FieldType::LongText)
        ->and($map->toFieldType('text', 'numbers thousands-sep'))->toBe(FieldType::Phone)
        ->and($map->toFieldType('image', 'signature new-front'))->toBe(FieldType::Signature);
});

it('matches a whole token and never part of one, and `minimal` only on select_one (M296)', function (): void {
    $map = typeMap();

    expect($map->toFieldType('select_one yn', 'minimalist'))->toBe(FieldType::SingleSelect)
        ->and($map->toFieldType('select_one yn', "search('minimal')"))->toBe(FieldType::SingleSelect)
        ->and($map->toFieldType('text', 'no-multiline'))->toBe(FieldType::ShortText)
        ->and($map->toFieldType('select_multiple yn', 'minimal autocomplete'))->toBe(FieldType::MultiSelect);
});

it('takes the tokens a type consumed out of the appearance it keeps, and nothing else (M296)', function (): void {
    expect(XlsformTypeMap::appearanceWithout('minimal autocomplete', 'minimal'))->toBe('autocomplete')
        ->and(XlsformTypeMap::appearanceWithout('Autocomplete MINIMAL', 'minimal'))->toBe('Autocomplete')
        ->and(XlsformTypeMap::appearanceWithout('minimal', 'minimal'))->toBeNull()
        ->and(XlsformTypeMap::appearanceWithout('MINIMAL', 'minimal'))->toBeNull()
        // The rest is kept as written: a `search(...)` call's own spacing is the author's, not ours to tidy.
        ->and(XlsformTypeMap::appearanceWithout("minimal search('a',  'b')", 'minimal'))->toBe("search('a',  'b')")
        ->and(XlsformTypeMap::appearanceWithout('minimalist', 'minimal'))->toBe('minimalist')
        ->and(XlsformTypeMap::appearanceWithout('minimal autocomplete', null))->toBe('minimal autocomplete');
});

it('writes the forced appearance first and then the stored tokens it does not already hold (M296)', function (): void {
    expect(XlsformTypeMap::appearanceWith('minimal', 'autocomplete'))->toBe('minimal autocomplete')
        // A Dropdown imported before M296 stored its whole cell; the forced token is not written twice.
        ->and(XlsformTypeMap::appearanceWith('minimal', 'minimal autocomplete'))->toBe('minimal autocomplete')
        ->and(XlsformTypeMap::appearanceWith('minimal', 'MINIMAL'))->toBe('minimal')
        ->and(XlsformTypeMap::appearanceWith('minimal', "search('a',  'b')"))->toBe("minimal search('a',  'b')")
        ->and(XlsformTypeMap::appearanceWith('minimal', null))->toBe('minimal')
        ->and(XlsformTypeMap::appearanceWith('minimal', ''))->toBe('minimal')
        ->and(XlsformTypeMap::appearanceWith(null, 'columns'))->toBe('columns')
        ->and(XlsformTypeMap::appearanceWith(null, null))->toBe('');
});

it('never auto-infers yes_no from a two-option select_one (§3)', function (): void {
    // A select_one is always SingleSelect on import — a two-option list is not assumed to be yes/no.
    expect(typeMap()->toFieldType('select_one yn'))->toBe(FieldType::SingleSelect);
});

it('returns null for an unmapped type token', function (): void {
    expect(typeMap()->toFieldType('rank'))->toBeNull()
        ->and(typeMap()->toFieldType('barcode'))->toBeNull();
});

it('restores page_break from its own-export marker but not the composites', function (): void {
    $map = typeMap();

    expect($map->toFieldType('note', null, XlsformTypeMap::MARKER_PAGE_BREAK))->toBe(FieldType::PageBreak)
        // matrix/likert_matrix markers are NOT reconstructed — they resolve by their base token instead.
        ->and($map->toFieldType('select_one x', null, XlsformTypeMap::MARKER_MATRIX))->toBe(FieldType::SingleSelect);
});

it('reports the two grids as not importable', function (): void {
    $map = typeMap();

    expect($map->isImportable(FieldType::Matrix))->toBeFalse()
        ->and($map->isImportable(FieldType::LikertMatrix))->toBeFalse()
        ->and($map->isImportable(FieldType::SingleSelect))->toBeTrue()
        ->and($map->isImportable(FieldType::Geopoint))->toBeTrue();
});
