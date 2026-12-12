<?php

declare(strict_types=1);

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;

/**
 * M276 (`R-9511b200`, `R-4b2ff279`) — the builder's save token is a REVISION that moves on every content write, kept by
 * the database so no write path can forget it.
 *
 * ── WHY A COUNTER, AND WHY THE TOKEN NEEDS AN ORDER ─────────────────────────────────────────────────
 * The token was `updated_at`, at second precision (`timestampsTz()` is `timestamp(0)`), and a save that changed only a
 * question's rules issued no UPDATE on `form_fields`, so it did not move at all. Two saves inside one second, or a
 * rules-only save, could be overwritten by a save holding the token from before them (`R-4b2ff279`). And measured under
 * a server that answers requests side by side, as the testing box's Apache does across two `php-cgi` processes: a
 * reload's GET can read a question BEFORE the save the old page sent as it went has committed. The new page then holds
 * a row older than a token this tab has already seen confirmed, and with an unordered token it cannot tell that stale
 * read from somebody else's write (`R-9511b200`). A counter is ordered, so the builder can.
 *
 * ── WHY TRIGGERS, WHEN THIS SCHEMA PREFERS RLS ──────────────────────────────────────────────────────
 * ADR-0013 draws the boundary: row-scoped invariants stay RLS, OLD-vs-NEW rules get a trigger. "NEW.revision is
 * OLD.revision + 1 whenever content changed" is an OLD-vs-NEW rule, and only the database sees every write: the
 * builder's own saves, the mass `toBase()` updates, the rule rows a save replaces, and writers not yet merged.
 *
 * ── WHAT COUNTS AS CONTENT: DENY BY DEFAULT ─────────────────────────────────────────────────────────
 * Every column moves the revision but the ones named in {@see self::FIELD_EXEMPT} / {@see self::SECTION_EXEMPT}: the
 * row's identity, its POSITION and its bookkeeping. Position is exempt on purpose: M176 (`R-c4802b60`) keeps a move
 * from re-stamping the token, because the builder sends every section and question on each move and a re-stamp made
 * the author's next ordinary edit answer "This item changed elsewhere". A column a later migration adds is content
 * without anyone remembering, as in {@see PublishedVersionGuard}.
 *
 * ── A QUESTION'S RULES ARE ITS CONTENT ──────────────────────────────────────────────────────────────
 * Any INSERT, UPDATE or DELETE on `form_field_validations` moves its question's revision — except one fired from
 * inside another trigger (`pg_trigger_depth() > 1`), which is a foreign-key cascade: a question deleted takes its own
 * rules and every rule of another question that compared with it. Moving that other question there would take a row
 * lock no builder path takes today, after the deleted row's, and could meet an edit of it holding the opposite order
 * (40P01, the M91/M92 deadlock class). That question's next save names a question that no longer exists, which the
 * save already refuses (`relatedFieldRemovedDuringEdit`), so nothing is lost by leaving its token alone.
 *
 * No comment in a function body below holds an apostrophe, and every single quote there opens or closes a string
 * literal: PDO scans a statement for placeholders while tracking single quotes and does not understand dollar-quoting,
 * so a lone one would desynchronise it (the same note as {@see PublishedVersionGuard}).
 * `CREATE OR REPLACE` because `migrate:fresh` drops tables and keeps functions.
 */
final class BuilderRevisionTriggers
{
    public const ROW_FUNCTION = 'builder_row_revision_fn';

    public const RULES_FUNCTION = 'builder_field_rules_revision_fn';

    public const FIELD_TRIGGER = 'form_fields_revision_trg';

    public const SECTION_TRIGGER = 'form_sections_revision_trg';

    public const RULES_TRIGGER = 'form_field_validations_revision_trg';

    /** Identity, position and bookkeeping: everything else on a question is content. */
    public const FIELD_EXEMPT = [
        'id', 'tenant_id', 'form_version_id', 'form_section_id', 'sequence', 'section_sequence', 'lineage_id',
        'created_by', 'updated_by', 'created_at', 'updated_at', 'revision',
    ];

    /** Identity, position and bookkeeping: everything else on a section is content. */
    public const SECTION_EXEMPT = ['id', 'tenant_id', 'form_version_id', 'sequence', 'created_at', 'updated_at', 'revision'];

    // ── Pure SQL generators (no database access) ─────────────────────────────────────────────────────

    /**
     * BEFORE UPDATE, per row: the revision moves by one when any column outside the trigger's arguments changed, and it
     * never moves backwards — the rules trigger's own `revision = revision + 1` changes no content and is kept.
     */
    public static function rowFunctionSql(): string
    {
        return <<<'SQL'
            CREATE OR REPLACE FUNCTION builder_row_revision_fn()
            RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $fn$
            BEGIN
                -- The exempt column names arrive as the trigger arguments. Every other key of the row is content.
                IF EXISTS (
                    SELECT 1
                      FROM jsonb_each(to_jsonb(OLD)) AS o
                      JOIN jsonb_each(to_jsonb(NEW)) AS n ON n.key = o.key
                     WHERE NOT (o.key = ANY (TG_ARGV))
                       AND n.value IS DISTINCT FROM o.value
                ) THEN
                    NEW.revision := OLD.revision + 1;
                ELSIF NEW.revision < OLD.revision THEN
                    NEW.revision := OLD.revision;
                END IF;
                RETURN NEW;
            END;
            $fn$
            SQL;
    }

    /** AFTER INSERT, UPDATE or DELETE on a rule, per row: its question's revision moves, unless a cascade fired it. */
    public static function rulesFunctionSql(): string
    {
        return <<<'SQL'
            CREATE OR REPLACE FUNCTION builder_field_rules_revision_fn()
            RETURNS trigger
            LANGUAGE plpgsql
            SET search_path = pg_catalog, pg_temp
            AS $fn$
            BEGIN
                -- Fired from inside another trigger means a foreign-key cascade. See the class note for why it is skipped.
                IF pg_trigger_depth() > 1 THEN
                    RETURN NULL;
                END IF;
                IF TG_OP IN ('UPDATE', 'DELETE') THEN
                    UPDATE public.form_fields SET revision = revision + 1 WHERE id = OLD.form_field_id;
                END IF;
                IF TG_OP = 'INSERT' OR (TG_OP = 'UPDATE' AND NEW.form_field_id IS DISTINCT FROM OLD.form_field_id) THEN
                    UPDATE public.form_fields SET revision = revision + 1 WHERE id = NEW.form_field_id;
                END IF;
                RETURN NULL;
            END;
            $fn$
            SQL;
    }

    /**
     * @param  list<string>  $exempt
     */
    private static function rowTriggerSql(string $trigger, string $table, array $exempt): string
    {
        $arguments = implode(', ', array_map(static fn (string $column): string => "'{$column}'", $exempt));

        return "CREATE TRIGGER {$trigger} BEFORE UPDATE ON public.{$table} FOR EACH ROW EXECUTE FUNCTION "
            .self::ROW_FUNCTION."({$arguments})";
    }

    /**
     * @return list<string>
     */
    public static function createSql(): array
    {
        return [
            self::rowFunctionSql(),
            self::rulesFunctionSql(),
            'DROP TRIGGER IF EXISTS '.self::FIELD_TRIGGER.' ON public.form_fields',
            self::rowTriggerSql(self::FIELD_TRIGGER, 'form_fields', self::FIELD_EXEMPT),
            'DROP TRIGGER IF EXISTS '.self::SECTION_TRIGGER.' ON public.form_sections',
            self::rowTriggerSql(self::SECTION_TRIGGER, 'form_sections', self::SECTION_EXEMPT),
            'DROP TRIGGER IF EXISTS '.self::RULES_TRIGGER.' ON public.form_field_validations',
            'CREATE TRIGGER '.self::RULES_TRIGGER.' AFTER INSERT OR UPDATE OR DELETE ON public.form_field_validations '
                .'FOR EACH ROW EXECUTE FUNCTION '.self::RULES_FUNCTION.'()',
        ];
    }

    /**
     * Teardown in dependency order: each trigger before the function it calls.
     *
     * @return list<string>
     */
    public static function dropSql(): array
    {
        return [
            'DROP TRIGGER IF EXISTS '.self::RULES_TRIGGER.' ON public.form_field_validations',
            'DROP TRIGGER IF EXISTS '.self::SECTION_TRIGGER.' ON public.form_sections',
            'DROP TRIGGER IF EXISTS '.self::FIELD_TRIGGER.' ON public.form_fields',
            'DROP FUNCTION IF EXISTS '.self::RULES_FUNCTION.'()',
            'DROP FUNCTION IF EXISTS '.self::ROW_FUNCTION.'()',
        ];
    }

    // ── Execution ────────────────────────────────────────────────────────────────────────────────────

    public static function apply(): void
    {
        self::execute(self::createSql());
    }

    public static function drop(): void
    {
        self::execute(self::dropSql());
    }

    /**
     * @param  list<string>  $statements
     */
    private static function execute(array $statements): void
    {
        foreach ($statements as $statement) {
            // One statement per call: DB::statement() prepares a single statement.
            DB::statement($statement);
        }
    }
}
