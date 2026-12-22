<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| The next number is past every held increment, ADR and migration (M283, `R-75b15e4a`).
|--------------------------------------------------------------------------
| `scripts/state.php` took the next increment from the `## RELEASED` headings alone, so while increments
| waited for a merge point the hand-off named a number a held pull request already carried (`next=M281`
| with `M281` and `M282` held). The held branches had also taken migrations `2026_08_17_000150` to
| `000157` and ADR `0026` while the hand-off named those free.
|
| ⚠️ THE WIRING ARM READS SOURCE, AND THAT IS ITS LIMIT. `state.php` runs top to bottom and shells `git`
| and `gh`, so no test here can run it (`R-eecdb678`). The parser is called for real; that `state.php`
| uses it is read out of its source, and what it printed was read by eye on the host, as the claim says.
*/

require_once __DIR__.'/../../../scripts/held-claims.php';

it('takes the next increment past a held heading above the released maximum', function (): void {
    $live = implode("\n", [
        '# Lane A — active claim',
        '',
        '## HELD — `M282`, `R-c260bb0b`: an import carries renames (m282-xlsform-import-carries-renames) — BUILT AND HELD: PR #682',
        '',
        '## HELD — `M281`, `R-ed3b1699`: a section keeps a history (m281-section-history) — BUILT AND HELD: PR #681',
        '',
        '## RELEASED — `M280`, an advisory (m280-html5-advisory) (merged as PR #680, `b37df618`)',
    ]);

    $claims = held_claims($live);

    expect(array_column($claims, 'n'))->toBe([282, 281]);
    expect(array_column($claims, 'kind'))->toBe(['held', 'held']);

    $next = next_increment(280, $claims);

    expect($next['next_free'])->toBe(283, 'a held M282 above a released M280 must make the next M283, not M281');
    expect($next['highest_held'])->toBe(282);
    expect($next['highest_active'])->toBeNull();
});

it('takes the next increment past the active claim', function (): void {
    $live = implode("\n", [
        '## Status: ACTIVE CLAIM — `M283`, `R-75b15e4a`: the next number past held work (m283-held-numbers-three-hosts)',
        '',
        'Taken 2026-12-15.',
        '',
        '## HELD — `M282`, `R-c260bb0b`: an import (m282-xlsform-import-carries-renames) — BUILT AND HELD',
    ]);

    $next = next_increment(280, held_claims($live));

    expect($next['next_free'])->toBe(284);
    expect($next['highest_active'])->toBe(283);
    expect($next['highest_held'])->toBe(282);
});

it('still takes the released maximum when nothing is held', function (): void {
    expect(next_increment(280, [])['next_free'])->toBe(281);
});

it('reads the branch a heading names, past an earlier bracket', function (): void {
    $claims = held_claims(
        '## HELD — `M277`, `R-57dc6d64`: a log-out page, which Analytics links to (`D242` A) (m277-logout-page) — BUILT AND HELD: PR #676'
    );

    expect($claims)->toBe([['n' => 277, 'kind' => 'held', 'branch' => 'm277-logout-page']]);
});

it('reads a heading only at the start of a line, never a mention of one', function (): void {
    $live = implode("\n", [
        'A sentence quoting `## HELD — `M300`` is not a heading.',
        '  ## HELD — `M301`, indented, is a quotation.',
        '> ## Status: ACTIVE CLAIM — `M302`, quoted.',
        '## RELEASED — `M299`, a release is not a hold (m299-x) (merged as PR #1)',
    ]);

    expect(held_claims($live))->toBe([]);
});

it('reads a claim file written with Windows line endings', function (): void {
    $claims = held_claims("## HELD — `M282`, a row (m282-a-branch) — BUILT AND HELD\r\n\r\nbody\r\n");

    expect($claims)->toBe([['n' => 282, 'kind' => 'held', 'branch' => 'm282-a-branch']]);
});

it('names a branch for every held heading in the real claim file, and the branch carries the same number', function (): void {
    $body = (string) file_get_contents(base_path('docs/claims/lane-a.md'));
    $live = explode("\n## Template\n", $body, 2)[0];

    foreach (held_claims($live) as $claim) {
        if ($claim['kind'] !== 'held') {
            continue;
        }

        // ⛔ `state.php` reads a held branch's migrations and ADRs through this name. A held heading without one
        //    is a branch whose namespace spends nothing can see, which is the defect this file exists to end.
        expect($claim['branch'])->not->toBeNull("the HELD heading of M{$claim['n']} names no (m<n>-…) branch");
        expect($claim['branch'])->toStartWith('m'.$claim['n'].'-');
    }
});

it('reads ADR numbers and migration prefixes as the directory scans do', function (): void {
    expect(adr_numbers(['0025-x.md', '0026-respondent-changes-own-response.md', 'README.md', '026-short.md']))->toBe([25, 26]);

    expect(migration_prefixes([
        '2026_08_17_000149_a.php',
        '2026_08_17_000157_create_form_section_revisions_table.php',
        'not-a-migration.php',
    ]))->toBe(['2026_08_17_000149', '2026_08_17_000157']);
});

it('compares migration prefixes as whole strings, so a later date wins over a larger counter', function (): void {
    expect(highest_migration_prefix(['2026_08_17_000157', '2026_08_16_000900', '2026_08_17_000150']))->toBe('2026_08_17_000157');
    expect(highest_migration_prefix(['2026_08_16_000900', '2026_08_18_000001']))->toBe('2026_08_18_000001');
    expect(highest_migration_prefix([]))->toBeNull();
    expect(next_migration_prefix('2026_08_17_000157'))->toBe('2026_08_17_000158');
});

it('is what state.php uses for the increment, the ADR and the migration namespaces', function (): void {
    $source = (string) file_get_contents(base_path('scripts/state.php'));

    expect($source)->toContain("require_once __DIR__.'/held-claims.php';");

    $function = static function (string $name) use ($source): string {
        $start = strpos($source, "function {$name}(");

        expect($start)->not->toBeFalse("scripts/state.php no longer defines {$name}()");

        $end = strpos($source, "\nfunction ", (int) $start + 1);

        return substr($source, (int) $start, $end === false ? null : $end - (int) $start);
    };

    expect($function('derive_increment'))->toContain('held_claims($live)')->toContain('next_increment($highest, $held)')
        ->toContain("'next_free' => \$next['next_free']");
    expect($function('derive_adr'))->toContain('adr_numbers(')->toContain("foreach (\$held['adr'] as \$file)")
        ->toContain('pad4(max($highest, $heldHighest ?? 0) + 1)');
    expect($function('derive_migration'))->toContain('migration_prefixes(')->toContain("foreach (\$held['migration'] as \$file)")
        ->toContain('next_migration_prefix($heldHighest ?? $highest)');
});
