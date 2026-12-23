<?php

declare(strict_types=1);

use App\Models\FormSectionRevision;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\BuilderPresenter;
use App\Services\Forms\FormBuilderService;
use App\Services\Forms\FormService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Ramsey\Uuid\Uuid;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| M281 (`R-ed3b1699`) — `form_section_revisions` at the DB level: a workspace's history, append-only
|--------------------------------------------------------------------------
| As `form_field_revisions` (M188): strict tenant isolation, and the `audits` shape (`append_only`) — SELECT and INSERT
| policies only, so FORCE RLS leaves an UPDATE or a DELETE nothing to touch. Every query drops the ORM's tenant scope, so
| the question goes to POSTGRES.
*/

beforeEach(fn () => TenantContext::flush());

/** A workspace with one section whose title was changed once; returns [tenant, revision id]. */
function sectionRevisionRlsWorkspace(string $slug): array
{
    $tenant = Tenant::create(['name' => 'RLS '.$slug, 'slug' => $slug, 'default_locale' => 'en']);
    $user = User::factory()->create();
    enterTenant($tenant->id, $user->id);
    $form = app(FormService::class)->create($tenant, $user, 'Survey')->refresh();
    $section = app(FormBuilderService::class)->addSection($form)->refresh();
    $row = app(BuilderPresenter::class)->section($section);
    app(FormBuilderService::class)->updateSection($form->refresh(), $section, [...$row, 'label' => 'Household'], $row['version'], $user);

    return [$tenant, (string) FormSectionRevision::query()->withoutGlobalScopes()->value('id')];
}

it('shows a workspace its own section history only', function (): void {
    [$acme, $acmeRevision] = sectionRevisionRlsWorkspace('srev-acme');
    [$globex] = sectionRevisionRlsWorkspace('srev-globex');

    enterTenant($acme->id);
    expect(DB::table('form_section_revisions')->pluck('id')->all())->toBe([$acmeRevision]);

    enterTenant($globex->id);
    expect(DB::table('form_section_revisions')->where('id', $acmeRevision)->count())->toBe(0);
});

it('lets no one rewrite or remove a section history, its own workspace included', function (): void {
    [$acme, $revision] = sectionRevisionRlsWorkspace('srev-acme');
    enterTenant($acme->id);

    $updated = DB::table('form_section_revisions')->where('id', $revision)->update(['section_key' => 'tampered']);
    $deleted = DB::table('form_section_revisions')->where('id', $revision)->delete();

    expect($updated)->toBe(0)
        ->and($deleted)->toBe(0)
        ->and(DB::table('form_section_revisions')->where('id', $revision)->value('section_key'))->not->toBe('tampered');
});

it('refuses a section revision written into another workspace', function (): void {
    [$acme] = sectionRevisionRlsWorkspace('srev-acme');
    [$globex] = sectionRevisionRlsWorkspace('srev-globex');
    enterTenant($acme->id);

    $row = (array) DB::table('form_section_revisions')->first();
    $row['id'] = (string) Uuid::uuid7();
    $row['tenant_id'] = $globex->id;

    expect(fn () => DB::table('form_section_revisions')->insert($row))->toThrow(QueryException::class);
});
