<?php

declare(strict_types=1);

use App\Support\Migrations\BuilderRevisionTriggers;

/*
|--------------------------------------------------------------------------
| The builder's revision token — SQL text pinning (M276, `R-9511b200`, `R-4b2ff279`; ADR-0013's second member).
|--------------------------------------------------------------------------
| The behaviour is proven in tests/Feature/Forms/BuilderRevisionTokenTest.php. This file holds what a behavioural test
| cannot see, as tests/Unit/PublishedVersionGuardTest.php does for the first trigger:
|   - the exempt lists ARE the policy (every other column is content), so widening one surfaces here as a reviewed diff;
|   - both sides of the row diff must be present — a one-sided to_jsonb() moves nothing and every save still passes;
|   - no bare `<>`, which compares NULL with a value, yields NULL, and leaves the token where it was;
|   - a rule written by a foreign-key cascade must not move its question, or a delete takes a second row lock in an
|     order no builder path takes (the M91/M92 deadlock class).
| Runs with no database (the generators are pure).
*/

it('exempts only identity, position and bookkeeping on a question', function (): void {
    expect(BuilderRevisionTriggers::FIELD_EXEMPT)->toBe([
        'id', 'tenant_id', 'form_version_id', 'form_section_id', 'sequence', 'section_sequence', 'lineage_id',
        'created_by', 'updated_by', 'created_at', 'updated_at', 'revision',
    ]);
});

it('exempts only identity, position and bookkeeping on a section', function (): void {
    expect(BuilderRevisionTriggers::SECTION_EXEMPT)->toBe(['id', 'tenant_id', 'form_version_id', 'sequence', 'created_at', 'updated_at', 'revision']);
});

it('diffs the whole row on both sides, so a column a later migration adds is content already', function (): void {
    $sql = BuilderRevisionTriggers::rowFunctionSql();

    expect($sql)->toContain('jsonb_each(to_jsonb(OLD))')
        ->and($sql)->toContain('jsonb_each(to_jsonb(NEW))')
        ->and($sql)->toContain('NOT (o.key = ANY (TG_ARGV))')
        ->and($sql)->toContain('IS DISTINCT FROM')
        ->and($sql)->not->toContain('<>')
        ->and($sql)->not->toContain('label');
});

it('moves the revision by one and never backwards', function (): void {
    $sql = BuilderRevisionTriggers::rowFunctionSql();

    expect($sql)->toContain('NEW.revision := OLD.revision + 1;')
        ->and($sql)->toContain('ELSIF NEW.revision < OLD.revision THEN')
        ->and($sql)->toContain('RETURN NEW;');
});

it('passes each table its own exempt list as the trigger arguments, BEFORE UPDATE, per row', function (): void {
    $create = implode("\n", BuilderRevisionTriggers::createSql());
    $quoted = static fn (array $columns): string => implode(', ', array_map(static fn (string $column): string => "'{$column}'", $columns));

    expect($create)->toContain('CREATE TRIGGER form_fields_revision_trg BEFORE UPDATE ON public.form_fields FOR EACH ROW EXECUTE FUNCTION builder_row_revision_fn('.$quoted(BuilderRevisionTriggers::FIELD_EXEMPT).')')
        ->and($create)->toContain('CREATE TRIGGER form_sections_revision_trg BEFORE UPDATE ON public.form_sections FOR EACH ROW EXECUTE FUNCTION builder_row_revision_fn('.$quoted(BuilderRevisionTriggers::SECTION_EXEMPT).')');
});

it('moves a question on every rule written, unless a cascade wrote it', function (): void {
    $sql = BuilderRevisionTriggers::rulesFunctionSql();

    expect($sql)->toContain("IF pg_trigger_depth() > 1 THEN\n        RETURN NULL;")
        ->and($sql)->toContain('UPDATE public.form_fields SET revision = revision + 1 WHERE id = OLD.form_field_id;')
        ->and($sql)->toContain('UPDATE public.form_fields SET revision = revision + 1 WHERE id = NEW.form_field_id;')
        ->and(implode("\n", BuilderRevisionTriggers::createSql()))
        ->toContain('CREATE TRIGGER form_field_validations_revision_trg AFTER INSERT OR UPDATE OR DELETE ON public.form_field_validations FOR EACH ROW');
});

it('replaces its functions, quotes their bodies with a tag found nowhere inside, and holds no lone apostrophe', function (): void {
    foreach ([BuilderRevisionTriggers::rowFunctionSql(), BuilderRevisionTriggers::rulesFunctionSql()] as $sql) {
        expect($sql)->toStartWith('CREATE OR REPLACE FUNCTION')
            ->and(substr_count($sql, '$fn$'))->toBe(2)
            ->and(substr_count($sql, "'") % 2)->toBe(0);
    }
});

it('drops every trigger before the function it calls, and never cascades', function (): void {
    $drop = BuilderRevisionTriggers::dropSql();

    expect($drop)->toHaveCount(5)
        ->and($drop[3])->toStartWith('DROP FUNCTION IF EXISTS builder_field_rules_revision_fn')
        ->and($drop[4])->toStartWith('DROP FUNCTION IF EXISTS builder_row_revision_fn')
        ->and(implode(' ', $drop))->not->toContain('CASCADE');

    foreach (array_slice($drop, 0, 3) as $statement) {
        expect($statement)->toStartWith('DROP TRIGGER IF EXISTS');
    }
});

it('keeps every identifier inside PostgreSQL 63-byte NAMEDATALEN', function (): void {
    foreach ([
        BuilderRevisionTriggers::ROW_FUNCTION, BuilderRevisionTriggers::RULES_FUNCTION, BuilderRevisionTriggers::FIELD_TRIGGER,
        BuilderRevisionTriggers::SECTION_TRIGGER, BuilderRevisionTriggers::RULES_TRIGGER,
    ] as $identifier) {
        expect(strlen($identifier))->toBeLessThanOrEqual(63);
    }
});
