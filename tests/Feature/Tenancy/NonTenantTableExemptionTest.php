<?php

declare(strict_types=1);

use App\Support\Tenancy\NonTenantTables;
use App\Support\Tenancy\TenantScopedTables;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

/*
|--------------------------------------------------------------------------
| Every table without `tenant_id` is named, with a reason (M264, `R-cfd7be6b`).
|--------------------------------------------------------------------------
| ADR-0002 §D1: "Every table not on this exemption list is assumed tenant-scoped by default, and CI enforces
| that assumption." TenantTableClassificationDriftTest enforces it for tables that CARRY `tenant_id`; this file
| enforces it for the rest, which until now passed every gate without being named anywhere but their own
| migration (`releases`, `psgc_places`, `platform_api_tokens`, `skeleton_probes`).
|
| Raw catalog reads, never `information_schema`: that view shows only objects the current role holds some
| privilege on, and this suite runs as the non-superuser app role. `pg_class` shows every table.
|
| ⚠️ A PARTITION IS LEFT OUT. It carries its parent's columns, and the parent is what is classified.
*/

/**
 * Public base tables (and partitioned parents) that carry no `tenant_id`, leaving out any table an extension
 * owns (PostGIS's `spatial_ref_sys`).
 *
 * @return list<string>
 */
function tablesWithoutTenantId(): array
{
    /** @var list<object{relname: string}> $rows */
    $rows = DB::select(
        "select c.relname
         from pg_class c
         join pg_namespace n on n.oid = c.relnamespace
         where n.nspname = 'public'
           and c.relkind in ('r', 'p')
           and not c.relispartition
           and not exists (
               select 1 from pg_attribute a
               where a.attrelid = c.oid and a.attname = 'tenant_id' and not a.attisdropped
           )
           and not exists (
               select 1 from pg_depend d
               where d.classid = 'pg_class'::regclass and d.objid = c.oid and d.deptype = 'e'
           )
         order by c.relname"
    );

    return array_map(static fn (object $r): string => (string) $r->relname, $rows);
}

it('names every table that carries no tenant_id, so a new one cannot ship unnoticed', function (): void {
    $unnamed = array_values(array_diff(
        tablesWithoutTenantId(),
        NonTenantTables::names(),
        TenantScopedTables::NON_TENANT_RLS,
    ));

    expect($unnamed)->toBe([], sprintf(
        'These tables carry no `tenant_id` and appear on no list: %s. If a table holds nothing that belongs to '
        .'one workspace, add it to NonTenantTables::TABLES with the reason; otherwise it needs `tenant_id` '
        .'and isolation (ADR-0002 §D1).',
        implode(', ', $unnamed),
    ));
});

it('lists no table that is gone or has gained tenant_id', function (): void {
    // The other direction: a name left behind would assert a property the schema no longer has.
    $stale = array_values(array_diff(NonTenantTables::names(), tablesWithoutTenantId()));

    expect($stale)->toBe([], 'Listed in NonTenantTables but missing, or now carrying `tenant_id`: '.implode(', ', $stale));
});

it('keeps the two lists apart', function (): void {
    // A table isolated per person is not "nothing to isolate"; one name on both lists would blur that.
    expect(array_values(array_intersect(NonTenantTables::names(), TenantScopedTables::NON_TENANT_RLS)))->toBe([]);
});

it('gives every table a reason', function (): void {
    foreach (NonTenantTables::TABLES as $table => $reason) {
        expect(trim($reason))->not->toBe('', "`{$table}` is listed with no reason.");
    }
});
