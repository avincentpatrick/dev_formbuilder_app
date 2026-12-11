<?php

declare(strict_types=1);

use App\Models\FormField;
use App\Models\FormFieldValidation;
use App\Models\FormSection;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\FormService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M276 (`R-9511b200`, `R-4b2ff279`) — the builder's save token is a revision the database moves on every content write.
|--------------------------------------------------------------------------
| It was `updated_at` at second precision, which a rules-only save did not move at all, so an older save of a question —
| the one a page sends as it goes, still in flight when the next page saves — could land after a newer one and put the
| older content back with "All changes saved" on the screen. Each case freezes the clock: under the old token every
| save in it carries one token, which is exactly the same-second case a person met.
*/

beforeEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $this->freezeTime();

    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme', 'default_locale' => 'en']);
    $this->tenant->domains()->create(['domain' => 'acme']);
    $this->admin = User::factory()->create();
    enterTenant($this->tenant->id, $this->admin->id);
    makeActiveMember($this->admin, 'admin');
    $this->form = app(FormService::class)->create($this->tenant, $this->admin, 'Household Survey');
    $this->base = "http://acme.meridian.test/forms/{$this->form->id}";
    test()->withHeaders(builderHeaders($this->form));
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

/** The whole question, as the builder sends it on every save. */
function revisionFieldBody(array $overrides = []): array
{
    return ['key' => 'household_size', 'label' => 'Household size', 'is_required' => 'optional', 'config' => [], 'validations' => [], ...$overrides];
}

/** A minimum of 0 — "No negative numbers", the rule the refresh spec adds first. */
function revisionNoNegatives(): array
{
    return ['rule_type' => 'min_value', 'operator' => null, 'rule_value' => '0', 'expression' => null, 'error_message' => null, 'related_field_key' => null];
}

it('moves the token on a save that changes only the rules, so an older save of the question is refused', function (): void {
    $added = $this->actingAs($this->admin)->postJson("{$this->base}/fields", ['field_type' => 'integer'])->assertOk();
    $id = $added->json('id');
    $labelled = $this->actingAs($this->admin)
        ->patchJson("{$this->base}/fields/{$id}", revisionFieldBody(['version' => $added->json('version')]))
        ->assertOk();

    $ruled = $this->actingAs($this->admin)
        ->patchJson("{$this->base}/fields/{$id}", revisionFieldBody(['validations' => [revisionNoNegatives()], 'version' => $labelled->json('version')]))
        ->assertOk();
    expect($ruled->json('version'))->not->toBe($labelled->json('version'));

    // The save from before the rule, landing after it: it must not take the rule away.
    $this->actingAs($this->admin)
        ->patchJson("{$this->base}/fields/{$id}", revisionFieldBody(['version' => $labelled->json('version')]))
        ->assertStatus(409)
        ->assertJsonPath('current.version', $ruled->json('version'));

    enterTenant($this->tenant->id, $this->admin->id);
    expect(FormFieldValidation::query()->where('form_field_id', $id)->count())->toBe(1);
});

it('refuses an older save of a question that lands in the same second as a newer one', function (): void {
    $added = $this->actingAs($this->admin)->postJson("{$this->base}/fields", ['field_type' => 'integer'])->assertOk();
    $id = $added->json('id');

    $this->actingAs($this->admin)
        ->patchJson("{$this->base}/fields/{$id}", revisionFieldBody(['label' => 'Newer', 'version' => $added->json('version')]))
        ->assertOk();
    $this->actingAs($this->admin)
        ->patchJson("{$this->base}/fields/{$id}", revisionFieldBody(['label' => 'Older', 'version' => $added->json('version')]))
        ->assertStatus(409)
        ->assertJsonPath('current.label', 'Newer');

    enterTenant($this->tenant->id, $this->admin->id);
    expect(FormField::query()->whereKey($id)->value('label'))->toBe('Newer');
});

it('refuses an older save of a section that lands in the same second as a newer one', function (): void {
    $added = $this->actingAs($this->admin)->postJson("{$this->base}/sections")->assertOk();
    $id = $added->json('id');

    $newer = $this->actingAs($this->admin)
        ->patchJson("{$this->base}/sections/{$id}", ['key' => 'household', 'label' => 'Newer', 'version' => $added->json('version')])
        ->assertOk();
    expect($newer->json('version'))->not->toBe($added->json('version'));
    $this->actingAs($this->admin)
        ->patchJson("{$this->base}/sections/{$id}", ['key' => 'household', 'label' => 'Older', 'version' => $added->json('version')])
        ->assertStatus(409);

    enterTenant($this->tenant->id, $this->admin->id);
    expect(FormSection::query()->whereKey($id)->value('label'))->toBe('Newer');
});

it('leaves the token alone on a move, so the next ordinary save is not refused (M176)', function (): void {
    $section = $this->actingAs($this->admin)->postJson("{$this->base}/sections")->assertOk();
    $first = $this->actingAs($this->admin)->postJson("{$this->base}/fields", ['field_type' => 'integer'])->assertOk();
    $second = $this->actingAs($this->admin)->postJson("{$this->base}/fields", ['field_type' => 'integer'])->assertOk();

    enterTenant($this->tenant->id, $this->admin->id);
    $before = FormField::query()->whereIn('id', [$first->json('id'), $second->json('id')])->pluck('sequence', 'id')->all();

    // The builder sends every section and question on each move: new sequence, new section, new place in it. The two
    // swap places, so EVERY position column of each moves — the case proves nothing about one that stays put.
    $this->actingAs($this->admin)
        ->postJson("{$this->base}/reorder", [
            'sections' => [['id' => $section->json('id'), 'sequence' => 0]],
            'fields' => [
                ['id' => $second->json('id'), 'form_section_id' => $section->json('id'), 'sequence' => $before[$first->json('id')], 'section_sequence' => 0],
                ['id' => $first->json('id'), 'form_section_id' => $section->json('id'), 'sequence' => $before[$second->json('id')], 'section_sequence' => 1],
            ],
        ])
        ->assertOk();

    enterTenant($this->tenant->id, $this->admin->id);
    $after = FormField::query()->whereIn('id', [$first->json('id'), $second->json('id')])->get()->keyBy('id');
    foreach ([$first, $second] as $moved) { // premise: the move changed sequence, section and place in it
        expect($after[$moved->json('id')]->sequence)->not->toBe($before[$moved->json('id')])
            ->and($after[$moved->json('id')]->form_section_id)->toBe($section->json('id'))
            ->and($after[$moved->json('id')]->section_sequence)->not->toBeNull();
    }

    foreach ([$first, $second] as $index => $moved) {
        $this->actingAs($this->admin)
            ->patchJson("{$this->base}/fields/{$moved->json('id')}", revisionFieldBody(['key' => "moved_{$index}", 'version' => $moved->json('version')]))
            ->assertOk();
    }
    $this->actingAs($this->admin)
        ->patchJson("{$this->base}/sections/{$section->json('id')}", ['key' => 'household', 'label' => 'Household', 'version' => $section->json('version')])
        ->assertOk();
});

it('accepts a token from before the deploy only while it still equals the row, and answers with a revision', function (): void {
    $added = $this->actingAs($this->admin)->postJson("{$this->base}/fields", ['field_type' => 'integer'])->assertOk();
    $id = $added->json('id');
    expect(ctype_digit((string) $added->json('version')))->toBeTrue();

    enterTenant($this->tenant->id, $this->admin->id);
    $legacy = FormField::query()->whereKey($id)->firstOrFail()->updated_at?->format('Y-m-d\TH:i:s.uP');

    // A page loaded before the deploy holds an `updated_at` that no longer matches: still a conflict, as before.
    $this->actingAs($this->admin)
        ->patchJson("{$this->base}/fields/{$id}", revisionFieldBody(['version' => '2000-01-01T00:00:00.000000+00:00']))
        ->assertStatus(409);

    // One that matches saves, and the page holds a revision from then on.
    $saved = $this->actingAs($this->admin)
        ->patchJson("{$this->base}/fields/{$id}", revisionFieldBody(['version' => $legacy]))
        ->assertOk();
    expect(ctype_digit((string) $saved->json('version')))->toBeTrue();
});

it('lets a question holding rules, and one another question compares with, be deleted', function (): void {
    // The rules trigger skips the foreign-key cascade (BuilderRevisionTriggers' note on lock order): a delete that takes
    // another question's rule with it must still succeed, and take every rule it owns.
    $compared = $this->actingAs($this->admin)->postJson("{$this->base}/fields", ['field_type' => 'integer'])->assertOk();
    $this->actingAs($this->admin)
        ->patchJson("{$this->base}/fields/{$compared->json('id')}", revisionFieldBody(['key' => 'adults', 'label' => 'Adults', 'validations' => [revisionNoNegatives()], 'version' => $compared->json('version')]))
        ->assertOk();
    $comparing = $this->actingAs($this->admin)->postJson("{$this->base}/fields", ['field_type' => 'integer'])->assertOk();
    $this->actingAs($this->admin)
        ->patchJson("{$this->base}/fields/{$comparing->json('id')}", revisionFieldBody([
            'validations' => [['rule_type' => 'at_least_field', 'operator' => null, 'rule_value' => null, 'expression' => null, 'error_message' => null, 'related_field_key' => 'adults']],
            'version' => $comparing->json('version'),
        ]))
        ->assertOk();

    enterTenant($this->tenant->id, $this->admin->id);
    expect(FormFieldValidation::query()->where('related_form_field_id', $compared->json('id'))->count())->toBe(1); // premise

    $this->actingAs($this->admin)->deleteJson("{$this->base}/fields/{$compared->json('id')}")->assertOk();

    enterTenant($this->tenant->id, $this->admin->id);
    expect(FormFieldValidation::query()->where('form_field_id', $compared->json('id'))->count())->toBe(0)
        ->and(FormFieldValidation::query()->where('related_form_field_id', $compared->json('id'))->count())->toBe(0);
});
