<?php

declare(strict_types=1);

namespace App\Services\Validation;

/**
 * The reusable Stage-3 result (technical-architecture.md §4.1) — the whole output of semantic validation,
 * consumed by the Submission Pipeline (F4): `!passed()` maps to `422` + the errors; on success the
 * `effectiveAnswers` (relevance-pruned) are what Stage 4 persists, and `computed` carries each relevant
 * calculated field's formula result (grammar v2.0 / Increment G3) — the pipeline merges these into the
 * persisted answer document + the typed index. Immutable.
 *
 * Repeat groups (Increment G1): `effectiveAnswers` may now hold a repeatable section's pruned instances as
 * a native list under the section key (`section => [instanceMap, …]`); `repeatFieldRelevance` exposes the
 * per-instance relevance masks (`section => [mask, …]`, index-aligned with the stored instances) for the
 * G2 runtime. `fieldRelevance`/`sectionRelevance` stay flat (top-level fields + every section).
 *
 * M293 (`R-1c31e7cf`): `repeatComputed` carries each repeatable section's calculations, one map per entry,
 * index-aligned with the instances in `effectiveAnswers`. They stay OUT of `effectiveAnswers`, as the top-level
 * `computed` does, so the pipeline's "a calculation never collides with an answer" holds at both scopes;
 * {@see storedAnswers()} is the one place the two are put together for the stored document.
 */
final readonly class SemanticResult
{
    /**
     * @param  array<string, bool>  $fieldRelevance  top-level field key → visible/relevant
     * @param  array<string, bool>  $sectionRelevance  section key → visible/relevant
     * @param  list<SemanticError>  $errors
     * @param  array<string, mixed>  $effectiveAnswers  relevant answers only (nested per-instance for repeats); what Stage 4 persists
     * @param  array<string, mixed>  $computed  calculated field key => computed value (grammar v2.0)
     * @param  array<string, list<array<string, bool>>>  $repeatFieldRelevance  section key → per-instance field-relevance masks
     * @param  array<string, array{rows: array<string, bool>, columns: array<string, bool>, cells: array<string, array<string, bool>>}>  $gridRelevance  M246: each relevant grid's asked rows, columns and (a Grid's) cells
     * @param  array<string, list<array<string, mixed>>>  $repeatComputed  M293: section key → each entry's calculation key → value
     */
    public function __construct(
        public array $fieldRelevance,
        public array $sectionRelevance,
        public array $errors,
        public array $effectiveAnswers,
        public array $computed = [],
        public array $repeatFieldRelevance = [],
        public array $gridRelevance = [],
        public array $repeatComputed = [],
    ) {}

    /**
     * The answer document Stage 4 stores: the relevance-pruned answers with every calculation's value written in —
     * a top-level calculation beside the answers (Increment G3), and since M293 (`R-1c31e7cf`) a repeatable
     * section's in each entry beside that entry's answers. The pipeline, a draft's promotion and an answer edit all
     * store this, so a value worked out for an entry reaches the inbox, the export and the PDF the way a top-level
     * one does.
     *
     * @return array<string, mixed>
     */
    public function storedAnswers(): array
    {
        $answers = array_merge($this->effectiveAnswers, $this->computed);

        foreach ($this->repeatComputed as $sectionKey => $entries) {
            $instances = $answers[$sectionKey] ?? null;
            if (! is_array($instances)) {
                continue;
            }

            foreach ($entries as $index => $values) {
                if ($values !== [] && isset($instances[$index]) && is_array($instances[$index])) {
                    $instances[$index] = array_merge($instances[$index], $values);
                }
            }
            $answers[$sectionKey] = $instances;
        }

        return $answers;
    }

    public function passed(): bool
    {
        return $this->errors === [];
    }

    /** @return list<SemanticError> */
    public function errorsFor(string $fieldKey): array
    {
        return array_values(array_filter(
            $this->errors,
            static fn (SemanticError $error): bool => $error->fieldKey === $fieldKey,
        ));
    }
}
