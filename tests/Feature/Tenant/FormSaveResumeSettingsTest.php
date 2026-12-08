<?php

declare(strict_types=1);

use App\Enums\PlanTier;
use App\Models\Form;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\BuilderPresenter;
use App\Services\Forms\FormService;
use App\Support\Tenancy\TenantContext;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M266 / `R-b510ae07` — the save-and-resume write surface (PATCH /forms/{form}/save-resume), through its route.
|--------------------------------------------------------------------------
| The one per-form setting `M120` left without an HTTP test, and the one whose route stacks a PLAN gate on the
| editing gate: `can:update,form`, then `feature:save_and_resume`. Before this file only `AuditCoverageTest`
| touched the writer, by calling `FormService::setSaveAndResume()` directly, so neither gate was asserted.
|
| ⚠️ A PLAN REFUSAL IS NOT A 403. The row expected one. `RequireFeature` throws `FeatureGateException`, which the
| web arm in `bootstrap/app.php` renders as a redirect back with an error toast (a 402 only for a JSON or API
| request). So the plan case asserts the redirect, the toast's exact sentence and the column left alone — and
| `assertRedirect()` alone would pass an unrefused write too, which is why the column is read after it.
|
| ⚠️ Helpers are prefixed `saveResume*`: Pest loads every test file into one process.
*/

beforeEach(function (): void {
    TenantContext::flush();
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
    (new RolePermissionSeeder)->run();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $this->tenant = Tenant::create(['name' => 'Acme', 'slug' => 'acme']);
    $this->tenant->domains()->create(['domain' => 'acme']);

    $this->admin = User::factory()->create();
    enterTenant($this->tenant->id, $this->admin->id);
    makeActiveMember($this->admin, 'admin');
});

afterEach(function (): void {
    app(PermissionRegistrar::class)->setPermissionsTeamId(null);
});

function saveResumeUrl(Form $form): string
{
    return "http://acme.meridian.test/forms/{$form->id}/save-resume";
}

function saveResumeStored(Tenant $tenant, User $user, Form $form): bool
{
    enterTenant($tenant->id, $user->id);

    return (bool) Form::findOrFail($form->id)->save_and_resume;
}

it('starts every new form with save and finish later off, in the model AND in the row', function (): void {
    // Through `FormService::create()`, the one real creation path — `makeForm()` is a bare `Form::create()`
    // and would test the migration's default rather than what a new form actually gets.
    $form = app(FormService::class)->create($this->tenant, $this->admin, 'Survey');

    expect($form->save_and_resume)->toBeFalse()
        ->and(saveResumeStored($this->tenant, $this->admin, $form))->toBeFalse();
});

it('lets an editor turn save and finish later on', function (): void {
    $form = makeForm($this->admin, 'Survey');

    $this->actingAs($this->admin)->withoutVite()
        ->patch(saveResumeUrl($form), ['save_and_resume' => true])
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'success');

    expect(saveResumeStored($this->tenant, $this->admin, $form))->toBeTrue();
});

it('turns it back off, so the submitted value is READ rather than assumed', function (): void {
    // ⛔ NOT A MIRROR OF THE CASE ABOVE: a controller that hard-codes `true` passes that one and fails this one.
    $form = makeForm($this->admin, 'Survey');
    $form->forceFill(['save_and_resume' => true])->save();

    $this->actingAs($this->admin)->withoutVite()
        ->patch(saveResumeUrl($form), ['save_and_resume' => false])
        ->assertRedirect();

    expect(saveResumeStored($this->tenant, $this->admin, $form))->toBeFalse();
});

it('refuses a member without can:update,form (403)', function (): void {
    $form = makeForm($this->admin, 'Survey');

    $viewer = User::factory()->create();
    makeActiveMember($viewer, 'viewer');

    $this->actingAs($viewer)->withoutVite()
        ->patch(saveResumeUrl($form), ['save_and_resume' => true])
        ->assertForbidden();

    expect(saveResumeStored($this->tenant, $this->admin, $form))->toBeFalse();
});

it('requires the flag and refuses anything that is not a boolean', function (): void {
    $form = makeForm($this->admin, 'Survey');

    $this->actingAs($this->admin)->withoutVite()
        ->patch(saveResumeUrl($form), [])
        ->assertSessionHasErrors('save_and_resume');

    $this->actingAs($this->admin)->withoutVite()
        ->patch(saveResumeUrl($form), ['save_and_resume' => 'maybe'])
        ->assertSessionHasErrors('save_and_resume');

    expect(saveResumeStored($this->tenant, $this->admin, $form))->toBeFalse();
});

it('refuses a workspace whose plan does not include it, in words, and admits one whose plan does', function (): void {
    // The case only this route can have. Free carries `gamification` alone; Starter adds save_and_resume.
    $form = makeForm($this->admin, 'Survey');

    assignPlanTier(PlanTier::Free);
    $this->actingAs($this->admin)->withoutVite()
        ->patch(saveResumeUrl($form), ['save_and_resume' => true])
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'error')
        ->assertSessionHas('toast.message', "Your plan doesn't include save and finish later. Upgrade your plan to use it.");

    expect(saveResumeStored($this->tenant, $this->admin, $form))->toBeFalse();

    assignPlanTier(PlanTier::Starter);
    $this->actingAs($this->admin)->withoutVite()
        ->patch(saveResumeUrl($form), ['save_and_resume' => true])
        ->assertRedirect()
        ->assertSessionHas('toast.type', 'success');

    expect(saveResumeStored($this->tenant, $this->admin, $form))->toBeTrue();
});

it('decides the editing gate before the plan gate, so a viewer on a plan without it is told 403, not to upgrade', function (): void {
    // The order of the route's middleware is the contract: an upgrade prompt shown to someone who could not
    // change the setting on ANY plan would send them to buy something that does not help.
    $form = makeForm($this->admin, 'Survey');
    assignPlanTier(PlanTier::Free);

    $viewer = User::factory()->create();
    makeActiveMember($viewer, 'viewer');

    $this->actingAs($viewer)->withoutVite()
        ->patch(saveResumeUrl($form), ['save_and_resume' => true])
        ->assertForbidden();

    expect(saveResumeStored($this->tenant, $this->admin, $form))->toBeFalse();
});

it('surfaces the setting to the builder, which seeds the settings section from it', function (): void {
    $form = makeForm($this->admin, 'Survey');
    $form->forceFill(['save_and_resume' => true])->save();

    $props = app(BuilderPresenter::class)->present($form->refresh());

    expect($props['form']['save_and_resume'])->toBeTrue();
});
