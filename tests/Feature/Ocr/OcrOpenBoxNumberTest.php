<?php

declare(strict_types=1);

use App\Enums\FieldType;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\BlankFormPrintPresenter;
use App\Services\Forms\FormService;
use App\Services\Forms\PublishService;
use App\Services\Ocr\PrintedFormMatcher;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Ocr\Support\PrintedPageTypesetter;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M286 — a number written in an open box, read the way it was written.
|--------------------------------------------------------------------------
| Since layout 3 (`D98`) a whole number and a decimal are written in one open box, where a comb never left room for a
| comma. `R-0e83f0e3`: `1,234` was read as 1 — `D117`'s fallback (M167) took the first number it found, `1,234`, read its
| comma as a decimal point and kept the whole part. A comma that groups thousands is now dropped instead, as the
| Philippines writes numbers; a decimal written `1,234` alone may have meant 1.234, so it goes to a reviewer.
|
| `R-db5a14dd`, by `D243` A (the user, 2026-12-16): the box's left wall read as the letter `I` or `l` is a `1` in front of
| the number, and the scan cannot tell it from a real one. The value stays as read, and the answer is marked so the
| review note quotes what the scan saw ("I34"), as it does for every letter read as a digit.
|
| A form of its own, so these cases sit clear of `PrintedFormMatcherTest`'s fixture. Helpers are prefixed `ocrNumber*`:
| Pest loads every test file into one process.
*/

beforeEach(function (): void {
    TenantContext::flush();
    $this->tenant = Tenant::create(['name' => 'Alpha', 'slug' => 'alpha', 'default_locale' => 'en']);
    $this->user = User::factory()->create();
    enterTenant($this->tenant->id, $this->user->id);

    $form = app(FormService::class)->create($this->tenant, $this->user, 'Household Survey');
    $draft = $form->draftVersion;
    addFormField($draft, $this->user, 'members', FieldType::Integer, 1, ['label' => 'Household members']);
    addFormField($draft, $this->user, 'income', FieldType::Decimal, 2, ['label' => 'Monthly income']);

    $this->version = app(PublishService::class)->publish($form->refresh(), $this->user);
    $this->form = $form->refresh();
    $this->model = app(BlankFormPrintPresenter::class)->present($this->form, $this->version);
});

/** @return array<string, array<string, mixed>> */
function ocrNumberFields(object $test, string $members, string $income): array
{
    $page = PrintedPageTypesetter::fromModel($test->model, ['members' => $members, 'income' => $income])->page();

    return app(PrintedFormMatcher::class)->match($test->form, $test->version, [$page])['fields'];
}

it('reads a whole number written with thousands commas as the number written, at its own confidence (R-0e83f0e3)', function (): void {
    $thousands = ocrNumberFields($this, '1,234', '1,234.5');
    $millions = ocrNumberFields($this, '12,345,678', '12,345,678.25');

    expect($thousands['members'])->toMatchArray(['state' => 'read', 'value' => '1234', 'text' => '1,234', 'confidence' => 98, 'tier' => 'auto'])
        ->and(array_key_exists('repaired', $thousands['members']))->toBeFalse()
        ->and($thousands['income'])->toMatchArray(['state' => 'read', 'value' => '1234.5', 'confidence' => 98, 'tier' => 'auto'])
        ->and($millions['members'])->toMatchArray(['state' => 'read', 'value' => '12345678', 'confidence' => 98])
        ->and($millions['income'])->toMatchArray(['state' => 'read', 'value' => '12345678.25', 'confidence' => 98]);
});

it('reads a decimal written "1,234" as 1234 for a reviewer to check, and a comma before fewer digits as a decimal point, as before (R-0e83f0e3)', function (): void {
    // A comma before exactly three digits groups thousands in the Philippines, but in a decimal it could be a decimal mark.
    $grouped = ocrNumberFields($this, '34', '1,234');
    $comma = ocrNumberFields($this, '34', '36,5');

    expect($grouped['income'])->toMatchArray(['state' => 'read', 'value' => '1234', 'text' => '1,234', 'confidence' => 89, 'tier' => 'review'])
        ->and(array_key_exists('repaired', $grouped['income']))->toBeFalse()
        ->and($comma['income'])->toMatchArray(['state' => 'read', 'value' => '36.5', 'confidence' => 89, 'tier' => 'review'])
        ->and($grouped['members'])->toMatchArray(['state' => 'read', 'value' => '34', 'confidence' => 98, 'tier' => 'auto']);
});

it('fills a number written with a word beside it from its thousands groups, marked (R-0e83f0e3, D117)', function (): void {
    // The whole grouped number, its decimal part included — not its first group alone (15,000) and not 15.
    $worded = ocrNumberFields($this, '1,234 PERSONS', '15,000.50 PESOS');
    // Not thousands groups: a comma before two digits keeps D117's reading, the whole part of 1.23, marked as before.
    $short = ocrNumberFields($this, '1,23', '34');

    expect($worded['members'])->toMatchArray(['state' => 'read', 'value' => '1234', 'text' => '1,234 PERSONS', 'repaired' => true, 'tier' => 'review'])
        ->and($worded['income'])->toMatchArray(['state' => 'read', 'value' => '15000.50', 'text' => '15,000.50 PESOS', 'repaired' => true])
        ->and($short['members'])->toMatchArray(['state' => 'read', 'value' => '1', 'repaired' => true]);
});

it('fills in a number in which a letter was read as a digit, and marks it so the note quotes what the scan saw (R-db5a14dd, D243 A)', function (): void {
    // The box's left wall read as `I`: the scan cannot tell it from a written 1, so 134 is kept and the reviewer is shown "I34".
    $wall = ocrNumberFields($this, 'I34', '3O.5');
    $plain = ocrNumberFields($this, '34', '30.5');

    expect($wall['members'])->toMatchArray(['state' => 'read', 'value' => '134', 'text' => 'I34', 'repaired' => true, 'confidence' => 89, 'tier' => 'review'])
        ->and($wall['income'])->toMatchArray(['state' => 'read', 'value' => '30.5', 'text' => '3O.5', 'repaired' => true])
        ->and(array_key_exists('repaired', $plain['members']))->toBeFalse()
        ->and(array_key_exists('repaired', $plain['income']))->toBeFalse()
        ->and($plain['members'])->toMatchArray(['value' => '34', 'confidence' => 98, 'tier' => 'auto']);
});
