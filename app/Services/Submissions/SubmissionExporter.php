<?php

declare(strict_types=1);

namespace App\Services\Submissions;

use App\Enums\FieldType;
use App\Enums\UsageMetric;
use App\Models\Form;
use App\Models\FormVersion;
use App\Models\Submission;
use App\Services\Entitlements\UsageMeter;
use App\Services\Forms\RetiredFieldKeys;
use App\Support\Export\SpreadsheetCell;
use App\Support\Search\SearchTerms;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\CSV\Writer as CsvWriter;
use OpenSpout\Writer\WriterInterface;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streamed CSV/XLSX export of a form's submissions (Increment F7), keyed on the stable `form_fields.key`.
 *
 * Column resolution is **union-by-key across every version present** in the filtered set: submissions FK to
 * the immutable `form_version_id` they were collected against, so a republished form can have differing field
 * sets. We walk each present version's `form_versions.schema_snapshot` (newest version first) and union the
 * data-field keys — a stable key defines one column no matter which versions carry it, and no version's data
 * is dropped. Each submission's cells are then resolved through {@see SchemaValueFormatter} using that
 * submission's OWN version definition (so choice values map to the labels that version defined).
 *
 * The output is streamed row-by-row through openspout with a `->lazy()` chunked, eager-loaded query so memory
 * stays flat regardless of volume (the async/chunked export JOB for very large datasets is Phase 2). The row
 * reads run inside a transaction that re-asserts tenant context ({@see TenantContext::applyLocal()}) so RLS
 * scoping is deterministic even though the stream closure fires during `Response::send()`. Rows come in the order they
 * were sent, drafts last, and that transaction is one snapshot, because the paging would otherwise repeat or skip a row
 * that moves while the export runs (M262, {@see useSnapshotIsolation()}).
 *
 * H16a MOVED THE COLUMN RESOLUTION AND CELL FORMATTING OUT to {@see SubmissionRowProjector}, unchanged, so the
 * Google Sheets connector writes the same values this file downloads. What stays here is everything that is
 * genuinely about *this* channel: metering, the streamed openspout writer, the RLS-re-asserting transaction,
 * and the fixed metadata column block. Nothing about which columns exist or how a cell renders lives here any
 * more — that was the whole point of the extraction, and duplicating it back would recreate the divergence.
 */
final class SubmissionExporter
{
    public function __construct(
        private readonly UsageMeter $meter,
        private readonly SubmissionRowProjector $projector,
        private readonly RetiredFieldKeys $retiredKeys,
    ) {}

    /**
     * @param  array{status?: ?string, source?: ?string, q?: ?SearchTerms}  $filters
     * @param  'csv'|'xlsx'  $format
     */
    public function stream(Form $form, array $filters, string $format): StreamedResponse
    {
        // Meter exports_count (H5b) once per export request, before the stream — a streamed response can't
        // reliably increment on completion. Metered for reporting only; exports are not in the hard-block set.
        $this->meter->increment(UsageMetric::ExportsCount);

        $locale = $form->default_locale ?? 'en';

        // Resolve columns + per-version field maps up front (request scope, tenant context still set).
        $versions = FormVersion::query()
            ->whereIn('id', $this->baseQuery($form, $filters)->distinct()->pluck('form_version_id'))
            ->get()
            ->sortByDesc('version_number');

        [$columns, $fieldMeta] = $this->projector->resolveColumns($versions, $locale);

        // M172 (`R-a44638b6`, `D133`): a question the current version no longer asks keeps its column and its answers,
        // headed with the version that removed it. Here and not in resolveColumns(): the connectors' column catalog reads
        // that too, and a mapped column must not change its name.
        // M183 (`R-51e044a6`): a retired grid's cell columns (`<key>.<row>[.<column>]`) say so too; a key never holds a point.
        foreach ($this->retiredKeys->for($form) as $key => $removedIn) {
            foreach (array_keys($columns) as $column) {
                if ($column === $key || str_starts_with((string) $column, $key.'.')) {
                    $columns[$column] .= " (removed from the form in version {$removedIn})";
                }
            }
        }
        $headerRow = array_merge(array_values(SubmissionRowProjector::metaLabels()), array_values($columns));
        $keys = array_keys($columns);

        $tenantId = TenantContext::currentTenantId();
        $userId = TenantContext::currentUserId();
        $filename = Str::slug($form->title ?: 'form').'-submissions-'.now()->format('Ymd-His').'.'.$format;

        return response()->streamDownload(function () use ($form, $filters, $format, $headerRow, $keys, $fieldMeta, $tenantId, $userId, $locale): void {
            $writer = $this->writer($format);
            $writer->openToFile('php://output');
            $writer->addRow(Row::fromValues(SpreadsheetCell::row($headerRow)));

            DB::transaction(function () use ($form, $filters, $keys, $fieldMeta, $writer, $tenantId, $userId, $locale): void {
                $this->useSnapshotIsolation(); // first: PostgreSQL refuses it once any statement has run
                TenantContext::applyLocal($tenantId, $userId);

                // M262 (`R-565abf19`): in the order responses were SENT, as the inbox lists them (M146), drafts last.
                $this->baseQuery($form, $filters)
                    ->with(['answers', 'respondent:id,name'])
                    ->orderBySubmitted('asc')
                    ->lazy()
                    ->each(function (Submission $submission) use ($keys, $fieldMeta, $writer, $locale): void {
                        $writer->addRow(Row::fromValues(SpreadsheetCell::row($this->row($submission, $keys, $fieldMeta, $locale))));
                    });
            });

            $writer->close();
        }, $filename, ['Content-Type' => $this->contentType($format)]);
    }

    /**
     * Read the whole stream from one snapshot — M262 (`R-565abf19`).
     *
     * ⛔ THE SENT-TIME ORDER IS NOT SAFE WITHOUT IT. `lazy()` pages by `LIMIT … OFFSET …`, and under READ COMMITTED
     * (no `pgsql` connection in `config/database.php` pins a level) every page takes its own snapshot. That was safe
     * while the order was `id`, which never moves; `submitted_at` does. A response sent, or a draft finished, while
     * the export runs lands before the drafts already passed, so the next page repeats one row and never reaches
     * another. Measured with two connections in `M262`'s claim: `d3` twice and the new response never, under read
     * committed; nothing repeated or lost under repeatable read.
     *
     * The precedent and its guard are `TemplateService`'s `useSnapshotIsolation()` (named as text: a docblock FQCN
     * is hoisted into a real import by Pint). The transaction writes nothing, so it cannot raise a serialization
     * failure. ⚠️ SKIPPED WHEN NESTED: PostgreSQL refuses the statement once any statement has run, so under
     * RefreshDatabase it declines and the suite cannot observe the level — stated, as `TemplateSnapshotIsolationTest`
     * states it.
     */
    private function useSnapshotIsolation(): void
    {
        if (DB::transactionLevel() === 1) {
            DB::statement('set transaction isolation level repeatable read');
        }
    }

    /**
     * The RLS-scoped, filtered submission query for this form. Rebuilt (not cloned) each call so the
     * count/version-pluck pass and the streaming pass are independent statements.
     *
     * @param  array{status?: ?string, source?: ?string, q?: ?SearchTerms}  $filters
     * @return Builder<Submission>
     */
    private function baseQuery(Form $form, array $filters): Builder
    {
        return Submission::query()
            ->where('form_id', $form->id)
            // The inbox's own predicate (J1e), so a keyword-filtered view and its Export button agree.
            // `matchingKeyword` is a no-op on empty terms, so an export launched from anywhere else is
            // byte-identical to before.
            ->matchingKeyword($filters['q'] ?? SearchTerms::parse(null))
            ->when($filters['status'] ?? null, fn (Builder $q, string $v): Builder => $q->where('status', $v))
            ->when($filters['source'] ?? null, fn (Builder $q, string $v): Builder => $q->where('source', $v));
    }

    /**
     * One submission's cells: the fixed metadata block, then one cell per resolved column.
     *
     * The `?? ''` fallback is not decoration — it is the case where a column exists because ANOTHER version in
     * the filtered set defines that key and this submission's version does not, which is precisely what
     * union-by-key across versions creates. {@see SubmissionRowProjector::answerValues()} omits such a key
     * rather than guessing at a value for a field this submission never had.
     *
     * @param  list<string>  $keys
     * @param  array<string, array<string, array{type: FieldType, config: array<string, mixed>, repeat: string|null, cell?: array{field: string, row: string, column: string|null}}>>  $fieldMeta
     * @return list<string>
     */
    private function row(Submission $submission, array $keys, array $fieldMeta, string $locale): array
    {
        $values = $this->projector->answerValues($submission, $fieldMeta, $locale);
        $row = array_values($this->projector->metaValues($submission));

        foreach ($keys as $key) {
            $row[] = $values[$key] ?? '';
        }

        return $row;
    }

    private function writer(string $format): WriterInterface
    {
        return $format === 'xlsx' ? new XlsxWriter : new CsvWriter;
    }

    private function contentType(string $format): string
    {
        return $format === 'xlsx'
            ? 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
            : 'text/csv';
    }
}
