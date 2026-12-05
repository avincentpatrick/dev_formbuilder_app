<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use Tests\Feature\Tenancy\NonTenantTableExemptionTest;

/**
 * Every table that carries no `tenant_id` and is not isolated per person, each with the reason it needs none
 * (M264, `R-cfd7be6b`; ADR-0002 §D1's exemption list).
 *
 * ── WHY THIS EXISTS ────────────────────────────────────────────────────────────────────────────────────
 * ADR-0002 §D1 says *"Every table not on this exemption list is assumed tenant-scoped by default, and CI
 * enforces that assumption."* Until this list, CI did not: {@see TenantScopedTables} and its drift test, and
 * `scripts/migration-lint.php`, all start from the tables that CARRY `tenant_id`. A table created without the
 * column — `releases` (M181), `psgc_places` (M186), `platform_api_tokens` (M175), `skeleton_probes` (the
 * walking skeleton) — passed every gate without being named anywhere but its own migration, and a new one
 * would have too. {@see NonTenantTableExemptionTest} now refuses any public table that carries no `tenant_id`
 * and is on neither this list nor {@see TenantScopedTables::NON_TENANT_RLS}.
 *
 * ── WHY IT IS NOT `migration-lint.php`'s `EXEMPT_TABLES` ───────────────────────────────────────────────
 * That list is for tables that DO carry a tenant identifier but take no RLS (ADR-0002 §D2), and `plans`'
 * migration says so in as many words: adding a table with no tenant column to it "would be actively
 * misleading". So the two lists answer different questions and stay apart.
 *
 * ── WHAT IS NOT ON IT, AND WHY ─────────────────────────────────────────────────────────────────────────
 * - `users` and `user_ui_preferences`: isolated per person by RLS, so they live in
 *   {@see TenantScopedTables::NON_TENANT_RLS}.
 * - A table an extension owns (PostGIS's `spatial_ref_sys`): it is the extension's, not a migration's, and the
 *   gate leaves out anything `pg_depend` records as extension-owned.
 *
 * ⛔ Adding a name here is a claim that the table holds nothing that belongs to one workspace. Write the reason
 * as if the next reader is deciding whether that is still true.
 */
final class NonTenantTables
{
    /** @var array<string, string> table name => why it carries no `tenant_id` */
    public const array TABLES = [
        // ── The framework's own plumbing (ADR-0002 §D1: "sessions, password_reset_tokens, and equivalent
        //    tables the framework manages directly", and "queue job records"). ──────────────────────────────
        'migrations' => 'Laravel\'s migrator records which migrations have run; it is the schema\'s, not a workspace\'s.',
        'password_reset_tokens' => 'Keyed by email for a person who is not yet signed in, so no workspace is known when it is read.',
        'sessions' => 'A session exists before sign-in and outlives a workspace switch; it is read before any tenant context exists.',
        'cache' => 'The database cache store: entries are keyed by name only, and the store has no workspace column to scope by.',
        'cache_locks' => 'The database cache store\'s locks, keyed by name like `cache`.',
        'jobs' => 'Queue records; a tenant-aware job carries its workspace in the payload and re-enters it (TenantAwareJob).',
        'job_batches' => 'Queue batch records, the same as `jobs`.',
        'failed_jobs' => 'Queue failure records, the same as `jobs`; read only by the operator.',

        // ── The platform's own rows, the same for every workspace (ADR-0002 §D1: "genuinely global
        //    reference/lookup data" and "platform-operational tables"). ─────────────────────────────────────
        'tenants' => 'The workspaces themselves; resolved before any tenant context exists (ADR-0002 §D1 names it).',
        'role_has_permissions' => 'Which permission each role grants; the roles are workspace-scoped, the grant pivot is not (ADR-0002 §D1 names it).',
        'plans' => 'The platform\'s pricing catalog: read by every workspace, written only by the operator (ADR-0008).',
        'platform_api_tokens' => 'The platform support API\'s tokens (M175): the platform\'s credential, used with no workspace context.',
        'releases' => 'The release notes What\'s new reads (M181): one history for the whole platform, copied by every deploy.',
        'psgc_places' => 'The Philippine Standard Geographic Code (M186): the country\'s places, the same lookup for every workspace.',

        // ── Left over, and kept because migrations are additive only (D137). ──────────────────────────────
        'skeleton_probes' => 'The walking skeleton\'s throwaway probe table (2026-07-04). No product code reads or writes it; '
            .'two tests use it as a scratch table (PostgresHarnessTest, DeployCensusCommandTest). It stays because a '
            .'migration may not drop a table.',
    ];

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::TABLES);
    }
}
