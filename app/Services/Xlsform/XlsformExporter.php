<?php

declare(strict_types=1);

namespace App\Services\Xlsform;

use App\Enums\FieldType;
use App\Enums\ValidationRuleType;
use App\Exceptions\Forms\FormException;
use App\Models\Form;
use App\Models\FormVersion;
use App\Services\Forms\SchemaSnapshotSerializer;
use App\Services\Submissions\SubmissionExporter;
use App\Support\Forms\MatrixColumns;
use Illuminate\Support\Str;
use OpenSpout\Writer\XLSX\Writer as XlsxWriter;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Writes a form version out as an XLSForm `.xlsx` workbook (Increment G7a / docs/xlsform-interop-spec.md).
 * The single read source is {@see SchemaSnapshotSerializer::snapshot()} — the id-free, FK-by-key canonical
 * `{sections, fields}` shape — resolved entirely in request scope, so the streaming closure only walks an
 * in-memory array (no DB during `Response::send()`, unlike {@see SubmissionExporter}).
 *
 * Field-type mapping is the {@see XlsformTypeMap}; the geo lat/lon flip is confined to {@see GeoWireConverter}.
 * The four documented lossy types (§3) are expanded here: `page_break` → a zero-width group boundary,
 * `likert_matrix` → one `select_one` per row, `matrix` → one `select_one` per cell, `duration` → `decimal`.
 * A `#meridian` column carries round-trip breadcrumbs XLSForm cannot natively express.
 *
 * M244 writes what the import now reads back: "Required when…" as a `required` formula with its `required_message`
 * ({@see XlsformRequiredFormula}, `R-0ceefbb4`), a note's content as markdown in its label ({@see XlsformMarkdown},
 * `R-7e134c37`), and a Pattern or length rule as `regex()` / `string-length()` (`D228`).
 */
final class XlsformExporter
{
    /** @var array<string, FieldType> every question's type by key, for the `required` formula's checks */
    private array $typesByKey = [];

    public function __construct(
        private readonly SchemaSnapshotSerializer $serializer,
        private readonly XlsformTypeMap $types,
        private readonly GeoWireConverter $geo,
        private readonly XlsformWorkbookWriter $writer,
        private readonly XlsformRequiredFormula $requiredFormula = new XlsformRequiredFormula,
        private readonly XlsformMarkdown $markdown = new XlsformMarkdown,
    ) {}

    /** Stream the workbook as a download. The workbook is fully built up front (no DB in the closure). */
    public function stream(Form $form, FormVersion $version): StreamedResponse
    {
        $sheets = $this->build($form, $version);
        $filename = Str::slug($form->title ?: 'form').'-v'.$version->version_number.'.xlsx';

        return response()->streamDownload(function () use ($sheets): void {
            $writer = new XlsxWriter;
            $writer->openToFile('php://output');
            $this->writer->write($writer, $sheets);
            $writer->close();
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet']);
    }

    /**
     * Build the three-sheet workbook structure (pure — the round-trip test asserts on this directly).
     *
     * @return array<string, array{headers: list<string>, rows: list<array<string, scalar|null>>}>
     */
    public function build(Form $form, FormVersion $version): array
    {
        $snapshot = $this->serializer->snapshot($version);
        /** @var list<array<string, mixed>> $sections */
        $sections = is_array($snapshot['sections'] ?? null) ? $snapshot['sections'] : [];
        /** @var list<array<string, mixed>> $fields */
        $fields = is_array($snapshot['fields'] ?? null) ? $snapshot['fields'] : [];

        $locale = $form->default_locale ?: 'en';
        $langs = $this->extraLanguages($sections, $fields, $locale);

        $this->typesByKey = [];
        foreach ($fields as $field) {
            $type = FieldType::tryFrom((string) ($field['field_type'] ?? ''));
            if ($type !== null) {
                $this->typesByKey[(string) $field['key']] = $type;
            }
        }
        $hasCascade = $this->anyOfType($fields, FieldType::CascadingSelect);

        // Partition fields: top-level (no section) render first, then each section as a group/repeat.
        $topLevel = [];
        $bySection = [];
        foreach ($fields as $field) {
            $sectionKey = $field['section_key'] ?? null;
            if ($sectionKey === null) {
                $topLevel[] = $field;
            } else {
                $bySection[(string) $sectionKey][] = $field;
            }
        }
        usort($topLevel, $this->bySequence(...));
        usort($sections, $this->bySequence(...));

        $survey = [];
        $choices = [];
        $listsSeen = [];

        foreach ($topLevel as $field) {
            $this->emitField($field, $locale, $langs, $survey, $choices, $listsSeen);
        }

        // M249 (`progress-chapters`, `D233`): a chapter is an outer group around the sections it holds — the way ODK and Kobo
        // name a run of pages — which the import folds back into a chapter. Pages before the first chapter stay flat.
        $chapterNames = self::chapterGroupNames($sections, $fields);
        $openChapter = null;
        foreach ($sections as $section) {
            if (is_string($section['chapter'] ?? null) && $section['chapter'] !== '') {
                if ($openChapter !== null) {
                    $survey[] = ['type' => 'end group', 'name' => $openChapter];
                }
                $openChapter = $chapterNames[(string) $section['key']];
                $row = ['type' => 'begin group', 'name' => $openChapter];
                $this->fillText($row, 'label', $section['chapter'], $section['chapter_translations'] ?? null, $langs);
                $row['relevant'] = '';
                $survey[] = $row;
            }
            $survey[] = $this->sectionRow($section, $locale, $langs, true);
            $sectionFields = $bySection[(string) $section['key']] ?? [];
            usort($sectionFields, $this->bySectionSequence(...));
            foreach ($sectionFields as $field) {
                $this->emitField($field, $locale, $langs, $survey, $choices, $listsSeen);
            }
            $survey[] = $this->sectionRow($section, $locale, $langs, false);
        }
        if ($openChapter !== null) {
            $survey[] = ['type' => 'end group', 'name' => $openChapter];
        }

        // M246 (`R-ffd10da2`): a grid's cells are questions of their own here, so every `${grid.row.col}` — in a condition,
        // a formula, a rule or a label — names the cell's question, and no two questions may share a name.
        $survey = self::flattenCellReferences($survey);
        self::assertNamesDistinct($survey);

        return [
            'survey' => ['headers' => $this->surveyHeaders($langs, self::anyPlaceholder($survey)), 'rows' => $survey],
            'choices' => ['headers' => [...$this->choicesHeaders($langs, $hasCascade, self::anyShortLabel($choices)), ...(self::anyExclusive($choices) ? ['#meridian'] : [])], 'rows' => $choices],
            'settings' => $this->settingsSheet($form, $version, $locale),
        ];
    }

    /**
     * M246: `${grid.row.col}` → `${grid_row_col}` and `${grid.row}` → `${grid_row}`, the names {@see emitMatrix()} and
     * {@see emitLikertMatrix()} give a grid's cells, in every text a survey row carries. The type, the name, the
     * appearance and the `#meridian` marker hold no reference and are left alone.
     *
     * @param  list<array<string, scalar|null>>  $survey
     * @return list<array<string, scalar|null>>
     */
    private static function flattenCellReferences(array $survey): array
    {
        $segment = '[A-Za-z0-9_][A-Za-z0-9_-]*';
        $pattern = '/\$\{([A-Za-z_][A-Za-z0-9_]*)\.('.$segment.')(?:\.('.$segment.'))?\}/';

        foreach ($survey as $index => $row) {
            foreach ($row as $column => $value) {
                if (in_array($column, ['type', 'name', 'appearance', '#meridian'], true) || ! is_string($value) || ! str_contains($value, '${')) {
                    continue;
                }
                $row[$column] = (string) preg_replace_callback(
                    $pattern,
                    static fn (array $m): string => '${'.$m[1].'_'.$m[2].(($m[3] ?? '') !== '' ? '_'.$m[3] : '').'}',
                    $value,
                );
            }
            $survey[$index] = $row;
        }

        return $survey;
    }

    /**
     * M246: no two survey rows may share a name — a grid cell's joined name can meet another question's, and a reference
     * to one would read the other. Group ends repeat their group's name and are not counted.
     *
     * @param  list<array<string, scalar|null>>  $survey
     */
    private static function assertNamesDistinct(array $survey): void
    {
        $seen = [];
        foreach ($survey as $row) {
            if (str_starts_with((string) ($row['type'] ?? ''), 'end ')) {
                continue;
            }
            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            if (isset($seen[$name])) {
                throw FormException::xlsformNameClash($name);
            }
            $seen[$name] = true;
        }
    }

    /**
     * Emit one field's survey row(s) (+ any choices) into the accumulators. Dispatches the lossy expansions.
     *
     * @param  array<string, mixed>  $field
     * @param  list<string>  $langs
     * @param  list<array<string, scalar|null>>  $survey
     * @param  list<array<string, scalar|null>>  $choices
     * @param  array<string, true>  $listsSeen
     */
    private function emitField(array $field, string $locale, array $langs, array &$survey, array &$choices, array &$listsSeen): void
    {
        $type = FieldType::tryFrom((string) ($field['field_type'] ?? ''));
        if ($type === null) {
            return;
        }

        match (true) {
            $type === FieldType::PageBreak => $this->emitPageBreak($field, $survey),
            $type === FieldType::Matrix => $this->emitMatrix($field, $locale, $langs, $survey, $choices, $listsSeen),
            $type === FieldType::LikertMatrix => $this->emitLikertMatrix($field, $locale, $langs, $survey, $choices, $listsSeen),
            default => $this->emitScalar($type, $field, $locale, $langs, $survey, $choices, $listsSeen),
        };
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  list<string>  $langs
     * @param  list<array<string, scalar|null>>  $survey
     * @param  list<array<string, scalar|null>>  $choices
     * @param  array<string, true>  $listsSeen
     */
    private function emitScalar(FieldType $type, array $field, string $locale, array $langs, array &$survey, array &$choices, array &$listsSeen): void
    {
        $mapping = $this->types->toXlsform($type);
        $key = (string) $field['key'];
        $config = is_array($field['config'] ?? null) ? $field['config'] : [];

        $row = $this->commonColumns($field, $locale, $langs);
        $row['appearance'] = $this->appearance($field, $mapping->appearance);
        $row['#meridian'] = implode(' ', [...($mapping->marker !== null ? [$mapping->marker] : []), ...$this->types->answerLimitTokens($type, $config)]);

        $typeToken = $mapping->type;

        if ($type === FieldType::YesNo) {
            $typeToken = 'select_one yes_no';
            $this->pushYesNoList($choices, $langs, $listsSeen);
        } elseif ($type === FieldType::CascadingSelect) {
            $typeToken = 'select_one '.$key;
            $row['#meridian'] = XlsformTypeMap::MARKER_CASCADING;
            $this->pushCascadeList($key, $config, $locale, $langs, $choices, $listsSeen);
        } elseif ($type->hasOptions()) {
            // single_select / multi_select / dropdown / likert_scale
            $typeToken = $mapping->type.' '.$key;
            $this->pushOptionList($key, $type->takesChoiceLimits() ? $config : self::withoutExclusive($config), $locale, $langs, $choices, $listsSeen);
        }

        $row['type'] = $typeToken;

        // A default, or a calculate's formula (§2), after the type cell, which decides how ODK reads a default.
        $this->applyDefault($type, $field, $config, $row);

        $survey[] = $row;
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  list<array<string, scalar|null>>  $survey
     */
    private function emitPageBreak(array $field, array &$survey): void
    {
        $key = (string) $field['key'];
        $survey[] = ['type' => 'begin group', 'name' => $key, 'label' => '', 'appearance' => 'field-list', '#meridian' => XlsformTypeMap::MARKER_PAGE_BREAK];
        $survey[] = ['type' => 'end group', 'name' => $key];
    }

    /**
     * matrix → one question per (row × column) cell, named `{key}_{row}_{col}` (§3). The grid is not natively
     * importable; the `#meridian` marker documents its origin.
     *
     * M183 (`R-51e044a6`, `D129`): each cell is a question of its column's type ({@see MatrixColumns}) — `integer`,
     * `decimal`, `date`, `text`, or a `select_one`/`select_multiple` over the column's own list (`{key}_{col}_choices`)
     * or, for a choice column with none, the synthesized shared `{key}_cells` list — and a required column's cells, or
     * every cell of a required grid, are required.
     *
     * @param  array<string, mixed>  $field
     * @param  list<string>  $langs
     * @param  list<array<string, scalar|null>>  $survey
     * @param  list<array<string, scalar|null>>  $choices
     * @param  array<string, true>  $listsSeen
     */
    private function emitMatrix(array $field, string $locale, array $langs, array &$survey, array &$choices, array &$listsSeen): void
    {
        $key = (string) $field['key'];
        $config = is_array($field['config'] ?? null) ? $field['config'] : [];
        $sharedList = $key.'_cells';
        if (MatrixColumns::needsSharedCells($config)) {
            $this->pushPairList($sharedList, $this->pairs($config, 'cells'), $locale, $langs, $choices, $listsSeen);
        }
        $gridRequired = in_array($field['is_required'] ?? 'optional', ['required', 'conditional'], true);
        // M246 (`grid-question-table`): what decides each cell — the grid's own show-when, its row's, its column's and its
        // column's needed-when — joined into the cell's `relevant`; a column's required-when becomes the cell's `required`
        // formula. `${.col}` reads this row's cell, so it names that cell's question. A cell its row marks "Not needed" is
        // never asked, so it is not written at all.
        $gridRelevant = trim((string) ($field['relevant_expression'] ?? ''));
        $rowRules = [];
        foreach ((array) ($config['rows'] ?? []) as $rowConfig) {
            if (is_array($rowConfig) && (string) ($rowConfig['value'] ?? '') !== '') {
                $rowRules[(string) $rowConfig['value']] = $rowConfig;
            }
        }
        $columnRules = [];
        foreach (MatrixColumns::columns($config) as $columnConfig) {
            $columnRules[(string) ($columnConfig['value'] ?? '')] ??= $columnConfig;
        }

        /** @var array<string, array{type: string, required: bool}> $cellTypes keyed by column value */
        $cellTypes = [];
        foreach (MatrixColumns::columns($config) as $column) {
            $value = (string) ($column['value'] ?? '');
            if ($value === '' || isset($cellTypes[$value])) {
                continue;
            }
            $type = MatrixColumns::type($column);
            $token = $this->types->toXlsform($type)->type;
            if (MatrixColumns::isChoice($type)) {
                $own = $this->pairs($column, 'options');
                $list = $own !== [] ? $key.'_'.$value.'_choices' : $sharedList;
                if ($own !== []) {
                    $this->pushPairList($list, $own, $locale, $langs, $choices, $listsSeen);
                }
                $token .= ' '.$list;
            }
            $cellTypes[$value] = ['type' => $token, 'required' => $gridRequired || ($column['required'] ?? false) === true];
        }

        foreach ($this->pairs($config, 'rows') as $rowOpt) {
            $rowRule = $rowRules[$rowOpt['value']] ?? [];
            $notNeeded = is_array($rowRule['not_needed'] ?? null) ? $rowRule['not_needed'] : [];
            $thisRow = static fn (string $expression): string => (string) preg_replace(
                '/\$\{\.([A-Za-z0-9_][A-Za-z0-9_-]*)\}/',
                '${'.$key.'_'.$rowOpt['value'].'_$1}',
                $expression,
            );
            foreach ($this->pairs($config, 'columns') as $colOpt) {
                if (in_array($colOpt['value'], $notNeeded, true)) {
                    continue;
                }
                $columnRule = $columnRules[$colOpt['value']] ?? [];
                $cell = $cellTypes[$colOpt['value']] ?? ['type' => 'select_one '.$sharedList, 'required' => $gridRequired];
                $requiredWhen = trim((string) ($columnRule['required_when'] ?? ''));
                $row = [
                    'type' => $cell['type'],
                    'name' => $key.'_'.$rowOpt['value'].'_'.$colOpt['value'],
                    'required' => $cell['required'] ? 'yes' : ($requiredWhen !== '' ? $thisRow($requiredWhen) : ''),
                    'relevant' => self::allOf([
                        $gridRelevant,
                        trim((string) ($rowRule['relevant'] ?? '')),
                        trim((string) ($columnRule['relevant'] ?? '')),
                        $thisRow(trim((string) ($columnRule['needed_when'] ?? ''))),
                    ]),
                    '#meridian' => XlsformTypeMap::MARKER_MATRIX.':'.$key,
                ];
                $this->fillText($row, 'label', trim($rowOpt['label'].' — '.$colOpt['label']), $this->cellTranslations($rowOpt, $colOpt, $langs), $langs);
                $survey[] = $row;
            }
        }
    }

    /**
     * M246: the conditions a cell is asked under, each in brackets and joined with `and`; '' when there is none.
     *
     * @param  list<string>  $conditions
     */
    private static function allOf(array $conditions): string
    {
        $present = array_values(array_filter($conditions, static fn (string $c): bool => $c !== ''));

        return count($present) <= 1 ? ($present[0] ?? '') : implode(' and ', array_map(static fn (string $c): string => '('.$c.')', $present));
    }

    /**
     * A matrix cell's label in each language, built as its base label is: the row, then the column. A language only one
     * of them has borrows the other's default-language text, because half a label is still the question. A language
     * neither has stays out, so its cell is blank rather than reading as a translation somebody wrote (M217, `R-df883cbf`).
     *
     * @param  array{value: string, label: string, translations: mixed}  $row
     * @param  array{value: string, label: string, translations: mixed}  $column
     * @param  list<string>  $langs
     * @return array<string, string>
     */
    private function cellTranslations(array $row, array $column, array $langs): array
    {
        $in = static fn (mixed $map, string $lang): string => is_array($map) && is_scalar($map[$lang] ?? null) ? trim((string) $map[$lang]) : '';

        $labels = [];
        foreach ($langs as $lang) {
            $rowText = $in($row['translations'], $lang);
            $columnText = $in($column['translations'], $lang);
            if ($rowText !== '' || $columnText !== '') {
                $labels[$lang] = trim(($rowText !== '' ? $rowText : $row['label']).' — '.($columnText !== '' ? $columnText : $column['label']));
            }
        }

        return $labels;
    }

    /**
     * likert_matrix → one `select_one` per row, all sharing the synthesized score-scale list (§3).
     *
     * @param  array<string, mixed>  $field
     * @param  list<string>  $langs
     * @param  list<array<string, scalar|null>>  $survey
     * @param  list<array<string, scalar|null>>  $choices
     * @param  array<string, true>  $listsSeen
     */
    private function emitLikertMatrix(array $field, string $locale, array $langs, array &$survey, array &$choices, array &$listsSeen): void
    {
        $key = (string) $field['key'];
        $config = is_array($field['config'] ?? null) ? $field['config'] : [];
        $listName = $key.'_scale';
        $this->pushPairList($listName, $this->pairs($config, 'columns'), $locale, $langs, $choices, $listsSeen);

        // M246: each statement carries the grid's required flag and show-when, and its own row's show-when.
        $gridRequired = in_array($field['is_required'] ?? 'optional', ['required', 'conditional'], true);
        $gridRelevant = trim((string) ($field['relevant_expression'] ?? ''));
        $rowRelevant = [];
        foreach ((array) ($config['rows'] ?? []) as $rowConfig) {
            if (is_array($rowConfig) && (string) ($rowConfig['value'] ?? '') !== '') {
                $rowRelevant[(string) $rowConfig['value']] ??= trim((string) ($rowConfig['relevant'] ?? ''));
            }
        }

        foreach ($this->pairs($config, 'rows') as $rowOpt) {
            $row = [
                'type' => 'select_one '.$listName,
                'name' => $key.'_'.$rowOpt['value'],
                'required' => $gridRequired ? 'yes' : '',
                'relevant' => self::allOf([$gridRelevant, $rowRelevant[$rowOpt['value']] ?? '']),
                '#meridian' => XlsformTypeMap::MARKER_LIKERT_MATRIX.':'.$key,
            ];
            $this->fillText($row, 'label', $rowOpt['label'] !== '' ? $rowOpt['label'] : $rowOpt['value'], $rowOpt['translations'], $langs);
            $survey[] = $row;
        }
    }

    /**
     * The shared survey columns every scalar field carries (name, label/hint + translations, required,
     * relevant, constraint + message + translations).
     *
     * @param  array<string, mixed>  $field
     * @param  list<string>  $langs
     * @return array<string, scalar|null>
     */
    private function commonColumns(array $field, string $locale, array $langs): array
    {
        $row = ['name' => (string) $field['key']];

        $this->fillText($row, 'label', $this->labelFor($field), $field['label_translations'] ?? null, $langs);
        $this->fillText($row, 'hint', $field['hint'] ?? null, $field['hint_translations'] ?? null, $langs);
        // M292 (`R-af7bd1e0`): a placeholder, only on a type whose control shows one (`FieldType::takesPlaceholder()`).
        if (is_string($field['placeholder'] ?? null) && trim($field['placeholder']) !== '' && FieldType::tryFrom((string) ($field['field_type'] ?? ''))?->takesPlaceholder() === true) {
            $row['placeholder'] = $field['placeholder'];
        }

        [$required, $requiredMessage, $requiredMessageTranslations] = $this->required($field);
        $row['required'] = $required;
        $this->fillText($row, 'required_message', $requiredMessage, $requiredMessageTranslations, $langs);
        $row['relevant'] = (string) ($field['relevant_expression'] ?? '');

        [$constraint, $message, $messageTranslations] = $this->constraint($field);
        $row['constraint'] = $constraint;
        $this->fillText($row, 'constraint_message', $message, $messageTranslations, $langs);

        return $row;
    }

    /**
     * A note with content (M244, `R-7e134c37`) exports its content as markdown, which ODK renders and the import reads
     * back into blocks; any other field its label. A picture block is left out, since the workbook carries no file.
     *
     * @param  array<string, mixed>  $field
     */
    private function labelFor(array $field): mixed
    {
        $config = is_array($field['config'] ?? null) ? $field['config'] : [];
        $content = $config['content'] ?? null;
        if (($field['field_type'] ?? null) === FieldType::Note->value && is_array($content) && $content !== []) {
            $markdown = $this->markdown->toMarkdown(array_values(array_filter($content, 'is_array')));
            if ($markdown !== '') {
                return $markdown;
            }
        }

        return $field['label'] ?? null;
    }

    /**
     * The `required` cell and its message (M244, `R-0ceefbb4`): `yes` for a question always required; for one required
     * when, the formula its rules stand for, with the first rule's message — falling back to `yes` only when a rule
     * cannot be written as a check the import reads back.
     *
     * @param  array<string, mixed>  $field
     * @return array{0: string, 1: ?string, 2: mixed}
     */
    private function required(array $field): array
    {
        $mode = $field['is_required'] ?? 'optional';
        if ($mode === 'required') {
            return ['yes', null, null];
        }
        if ($mode !== 'conditional') {
            return ['', null, null];
        }

        $validations = is_array($field['validations'] ?? null) ? array_values(array_filter($field['validations'], 'is_array')) : [];
        $formula = $this->requiredFormula->render($validations, $this->typesByKey);
        if ($formula === null) {
            return ['yes', null, null];
        }

        foreach ($validations as $validation) {
            $type = ValidationRuleType::tryFrom((string) ($validation['rule_type'] ?? ''));
            if ($type !== null && $type->governsRequiredness() && ! empty($validation['error_message'])) {
                return [$formula, (string) $validation['error_message'], $validation['error_message_translations'] ?? null];
            }
        }

        return [$formula, null, null];
    }

    /**
     * Resolve `default` vs `calculation` (§2): a `calculated` field's formula, or any field's
     * default, goes to its own column: the formula to `calculation`, a default of either kind (M273) to `default`,
     * shaped by {@see XlsformDynamicDefault} so ODK reads it as this product does (geo: the wire converter).
     *
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $config
     * @param  array<string, scalar|null>  $row
     */
    private function applyDefault(FieldType $type, array $field, array $config, array &$row): void
    {
        if ($type === FieldType::Calculated) {
            $row['calculation'] = (string) ($config['calculated_formula'] ?? '');

            return;
        }

        $default = $field['default_value'] ?? null;
        if ($default === null || $default === '') {
            return;
        }

        if (($field['default_value_is_expression'] ?? false) === true) {
            $row['default'] = XlsformDynamicDefault::forExport((string) $default, true, (string) ($row['type'] ?? ''));

            return;
        }

        if ($type->isGeo()) {
            $decoded = json_decode((string) $default, true);
            $row['default'] = is_array($decoded) ? $this->geo->geoJsonToWire($type, $decoded) : (string) $default;

            return;
        }

        $row['default'] = XlsformDynamicDefault::forExport((string) $default, false, (string) ($row['type'] ?? ''));
    }

    /**
     * A field's XLSForm `constraint` expression, message, and message translations. Expression-based
     * validation rows pass through verbatim; the numeric/field-comparison structured rules our frozen
     * grammar can express are rendered; all rendered pieces are ANDed. M244 (`D228`): a Pattern or length rule is
     * written as ODK's `regex()` / `string-length()`, which the import reads back into the same rule. "Required
     * when…" goes to the `required` column instead ({@see self::required()}).
     *
     * @param  array<string, mixed>  $field
     * @return array{0: string, 1: ?string, 2: mixed}
     */
    private function constraint(array $field): array
    {
        $validations = is_array($field['validations'] ?? null) ? $field['validations'] : [];
        $parts = [];
        $message = null;
        $messageTranslations = null;

        foreach ($validations as $validation) {
            $expression = $validation['expression'] ?? null;
            $rendered = is_string($expression) && $expression !== ''
                ? $expression
                : $this->blankGuarded($validation, $this->renderStructured($validation));

            if ($rendered !== null && $rendered !== '') {
                $parts[] = $rendered;
                if ($message === null && ! empty($validation['error_message'])) {
                    $message = (string) $validation['error_message'];
                    $messageTranslations = $validation['error_message_translations'] ?? null;
                }
            }
        }

        return [implode(' and ', $parts), $message, $messageTranslations];
    }

    /**
     * A comparison with another question lets the answer through here while that question is blank
     * (`StructuredRuleEvaluator::passesFieldComparison()`). ODK reads a blank as '' and an ordered comparison
     * with it as false, so `. > ${k}` alone refuses every answer there until `k` is answered (M270, `R-95dffd45`). Written `(${k} = '' or . > ${k})`: bracketed, because {@see self::constraint()}
     * joins a question's rules with `and`, which binds tighter than `or`. Every other rendering passes unchanged.
     *
     * @param  array<string, mixed>  $validation
     */
    private function blankGuarded(array $validation, ?string $rendered): ?string
    {
        $relatedKey = $validation['related_field_key'] ?? null;

        return match ($validation['rule_type'] ?? null) {
            'greater_than_field', 'less_than_field', 'at_least_field', 'at_most_field' => $rendered !== null && is_string($relatedKey)
                ? '(${'.$relatedKey.'} = \'\' or '.$rendered.')'
                : $rendered,
            default => $rendered,
        };
    }

    /**
     * @param  array<string, mixed>  $validation
     */
    private function renderStructured(array $validation): ?string
    {
        $value = $validation['rule_value'] ?? null;
        $relatedKey = $validation['related_field_key'] ?? null;

        return match ($validation['rule_type'] ?? null) {
            'min_value' => is_numeric($value) ? '. >= '.$value : null,
            'max_value' => is_numeric($value) ? '. <= '.$value : null,
            'greater_than_field', 'less_than_field' => $relatedKey !== null ? '. '.($validation['rule_type'] === 'greater_than_field' ? '>' : '<').' ${'.$relatedKey.'}' : null,
            'at_least_field', 'at_most_field' => $relatedKey !== null ? '. '.($validation['rule_type'] === 'at_least_field' ? '>=' : '<=').' ${'.$relatedKey.'}' : null,
            'min_length' => is_numeric($value) ? 'string-length(.) >= '.(int) $value : null,
            'max_length' => is_numeric($value) ? 'string-length(.) <= '.(int) $value : null,
            'pattern' => is_string($value) && $value !== '' ? $this->regexCall($value) : null,
            default => null, // required_if / required_with go to `required`; the skip rules have no XLSForm column
        };
    }

    /**
     * M249: the name of each chapter's outer group, keyed by the section that starts it — `ch_<section key>`, counted up
     * past any section or question already holding that name, so the sheet's names stay distinct.
     *
     * @param  list<array<string, mixed>>  $sections
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, string>
     */
    private static function chapterGroupNames(array $sections, array $fields): array
    {
        $used = [];
        foreach ([...$sections, ...$fields] as $entry) {
            $used[(string) ($entry['key'] ?? '')] = true;
        }
        $names = [];
        foreach ($sections as $section) {
            if (! is_string($section['chapter'] ?? null) || $section['chapter'] === '') {
                continue;
            }
            $base = 'ch_'.$section['key'];
            $name = $base;
            for ($n = 2; isset($used[$name]); $n++) {
                $name = $base.'_'.$n;
            }
            $used[$name] = true;
            $names[(string) $section['key']] = $name;
        }

        return $names;
    }

    /**
     * A Pattern as ODK's `regex()`: the rule matches the whole answer, so it is anchored. The formula grammar has no
     * escapes in a string, so a pattern holding both quote marks cannot be written and is left out.
     */
    private function regexCall(string $pattern): ?string
    {
        $regex = '^(?:'.$pattern.')$';
        if (! str_contains($regex, "'")) {
            return "regex(., '".$regex."')";
        }

        return str_contains($regex, '"') ? null : 'regex(., "'.$regex.'")';
    }

    /**
     * A group/repeat boundary row for a section. `$open` chooses begin/end; a repeat carries its
     * relevant + a static `repeat_count`.
     *
     * @param  array<string, mixed>  $section
     * @param  list<string>  $langs
     * @return array<string, scalar|null>
     */
    private function sectionRow(array $section, string $locale, array $langs, bool $open): array
    {
        $repeatable = ($section['is_repeatable'] ?? false) === true;
        $verb = $open ? 'begin' : 'end';
        $noun = $repeatable ? 'repeat' : 'group';

        $row = ['type' => $verb.' '.$noun, 'name' => (string) $section['key']];
        if (! $open) {
            return $row;
        }

        $this->fillText($row, 'label', $section['label'] ?? null, $section['label_translations'] ?? null, $langs);
        $row['relevant'] = (string) ($section['relevant_expression'] ?? '');
        if ($repeatable && ($section['max_instances'] ?? null) !== null) {
            $row['repeat_count'] = (int) $section['max_instances'];
        }

        return $row;
    }

    // ── Choices sheet builders ───────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $config
     * @param  list<string>  $langs
     * @param  list<array<string, scalar|null>>  $choices
     * @param  array<string, true>  $listsSeen
     */
    private function pushOptionList(string $listName, array $config, string $locale, array $langs, array &$choices, array &$listsSeen): void
    {
        $this->pushPairList($listName, $this->pairs($config, 'options'), $locale, $langs, $choices, $listsSeen);
    }

    /**
     * @param  list<array{value: string, label: string, translations?: mixed, short?: ?string, exclusive?: bool}>  $pairs
     * @param  list<string>  $langs
     * @param  list<array<string, scalar|null>>  $choices
     * @param  array<string, true>  $listsSeen
     */
    private function pushPairList(string $listName, array $pairs, string $locale, array $langs, array &$choices, array &$listsSeen): void
    {
        if (isset($listsSeen[$listName])) {
            return;
        }
        $listsSeen[$listName] = true;

        foreach ($pairs as $pair) {
            $row = ['list_name' => $listName, 'name' => $pair['value']] + (($pair['exclusive'] ?? false) === true ? ['#meridian' => XlsformTypeMap::MARKER_EXCLUSIVE] : []);
            $this->fillText($row, 'label', $pair['label'], $pair['translations'] ?? null, $langs);
            // M249 (`D233`): a choice's short label, in the form's own language — a column ODK and Kobo pass over.
            if (($pair['short'] ?? null) !== null) {
                $row['short_label'] = $pair['short'];
            }
            $choices[] = $row;
        }
    }

    /**
     * M249: whether any choice row carries a short label, which earns the sheet its `short_label` column.
     *
     * @param  list<array<string, scalar|null>>  $choices
     */
    private static function anyShortLabel(array $choices): bool
    {
        foreach ($choices as $row) {
            if (array_key_exists('short_label', $row)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The cascading hierarchy, folded into the choices sheet with `level`/`parent` columns our own import
     * reconstructs into `config.levels`/`config.options` (§2/§4).
     *
     * @param  array<string, mixed>  $config
     * @param  list<string>  $langs
     * @param  list<array<string, scalar|null>>  $choices
     * @param  array<string, true>  $listsSeen
     */
    private function pushCascadeList(string $listName, array $config, string $locale, array $langs, array &$choices, array &$listsSeen): void
    {
        if (isset($listsSeen[$listName])) {
            return;
        }
        $listsSeen[$listName] = true;

        $options = is_array($config['options'] ?? null) ? $config['options'] : [];
        foreach ($options as $option) {
            if (! is_array($option)) {
                continue;
            }
            $row = ['list_name' => $listName, 'name' => (string) ($option['value'] ?? '')];
            $this->fillText($row, 'label', $option['label'] ?? null, $option['label_translations'] ?? null, $langs);
            $row['level'] = (string) ($option['level'] ?? '');
            $row['parent'] = (string) ($option['parent'] ?? '');
            $choices[] = $row;
        }
    }

    /**
     * @param  list<array<string, scalar|null>>  $choices
     * @param  list<string>  $langs
     * @param  array<string, true>  $listsSeen
     */
    private function pushYesNoList(array &$choices, array $langs, array &$listsSeen): void
    {
        $this->pushPairList('yes_no', [
            ['value' => 'yes', 'label' => 'Yes'],
            ['value' => 'no', 'label' => 'No'],
        ], 'en', $langs, $choices, $listsSeen);
    }

    // ── Settings sheet + headers ─────────────────────────────────────────────────────────────────

    /**
     * @return array{headers: list<string>, rows: list<array<string, scalar|null>>}
     */
    private function settingsSheet(Form $form, FormVersion $version, string $locale): array
    {
        return [
            'headers' => ['form_title', 'form_id', 'version', 'default_language'],
            'rows' => [[
                'form_title' => $form->title,
                'form_id' => $form->public_slug ?: Str::slug($form->title ?: 'form'),
                'version' => (string) $version->version_number,
                'default_language' => $locale,
            ]],
        ];
    }

    /**
     * @param  list<string>  $langs
     * @return list<string>
     */
    private function surveyHeaders(array $langs, bool $hasPlaceholder = false): array
    {
        $headers = ['type', 'name', 'label'];
        foreach ($langs as $lang) {
            $headers[] = 'label::'.$lang;
        }
        $headers[] = 'hint';
        foreach ($langs as $lang) {
            $headers[] = 'hint::'.$lang;
        }
        // M292: after the hints, only when some question has a placeholder; ODK and Kobo pass the column over (pyxform 5.0.0).
        if ($hasPlaceholder) {
            $headers[] = 'placeholder';
        }
        $headers[] = 'required';
        $headers[] = 'required_message';
        foreach ($langs as $lang) {
            $headers[] = 'required_message::'.$lang;
        }
        $headers = array_merge($headers, ['relevant', 'constraint', 'constraint_message']);
        foreach ($langs as $lang) {
            $headers[] = 'constraint_message::'.$lang;
        }

        return array_merge($headers, ['calculation', 'default', 'appearance', 'choice_filter', 'repeat_count', '#meridian']);
    }

    /**
     * @param  list<string>  $langs
     * @return list<string>
     */
    private function choicesHeaders(array $langs, bool $hasCascade, bool $hasShortLabel = false): array
    {
        $headers = ['list_name', 'name', 'label'];
        foreach ($langs as $lang) {
            $headers[] = 'label::'.$lang;
        }
        // M249: after the labels, before the cascade's columns.
        if ($hasShortLabel) {
            $headers[] = 'short_label';
        }
        if ($hasCascade) {
            $headers[] = 'level';
            $headers[] = 'parent';
        }

        return $headers;
    }

    // ── Small helpers ────────────────────────────────────────────────────────────────────────────

    /**
     * Set the base (default-locale) text column + one `{prefix}::{lang}` column per extra language.
     *
     * @param  array<string, scalar|null>  $row
     * @param  list<string>  $langs
     */
    private function fillText(array &$row, string $prefix, mixed $base, mixed $translations, array $langs): void
    {
        $row[$prefix] = $base !== null ? (string) $base : '';
        $map = is_array($translations) ? $translations : [];
        foreach ($langs as $lang) {
            $row[$prefix.'::'.$lang] = isset($map[$lang]) ? (string) $map[$lang] : '';
        }
    }

    /**
     * M296 (`R-2133ab3c`): a forced appearance goes first and the stored tokens follow it, so a Dropdown that
     * keeps `autocomplete` writes `minimal autocomplete` ({@see XlsformTypeMap::appearanceWith()}). It used to
     * replace the stored value outright.
     */
    private function appearance(mixed $field, ?string $forced): string
    {
        $stored = is_array($field) && is_string($field['appearance'] ?? null) ? $field['appearance'] : null;

        return XlsformTypeMap::appearanceWith($forced, $stored);
    }

    /**
     * A `{value,label,translations}` list from a config option-array key (`options`/`rows`/`columns`/`cells`).
     *
     * @param  array<string, mixed>  $config
     * @return list<array{value: string, label: string, translations: mixed, short: ?string, exclusive: bool}>
     */
    private function pairs(array $config, string $key): array
    {
        $raw = is_array($config[$key] ?? null) ? $config[$key] : [];
        $pairs = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $value = (string) ($entry['value'] ?? '');
            $short = is_string($entry['short_label'] ?? null) ? trim($entry['short_label']) : '';
            $pairs[] = [
                'value' => $value,
                'label' => (string) ($entry['label'] ?? $value),
                'translations' => $entry['label_translations'] ?? null,
                // M249 (`D233`): a dropdown choice's short label; null when it has none.
                'short' => $short === '' ? null : $short,
                'exclusive' => ($entry['exclusive'] ?? null) === true,
            ];
        }

        return $pairs;
    }

    /**
     * The union of extra (non-default) languages across every translatable column, sorted for determinism.
     *
     * @param  list<array<string, mixed>>  $sections
     * @param  list<array<string, mixed>>  $fields
     * @return list<string>
     */
    private function extraLanguages(array $sections, array $fields, string $locale): array
    {
        $langs = [];
        $collect = function (mixed $translations) use (&$langs): void {
            if (is_array($translations)) {
                foreach (array_keys($translations) as $lang) {
                    $langs[(string) $lang] = true;
                }
            }
        };

        foreach ($sections as $section) {
            $collect($section['label_translations'] ?? null);
            $collect($section['chapter_translations'] ?? null);
        }
        foreach ($fields as $field) {
            $collect($field['label_translations'] ?? null);
            $collect($field['hint_translations'] ?? null);
            foreach (is_array($field['validations'] ?? null) ? $field['validations'] : [] as $validation) {
                $collect($validation['error_message_translations'] ?? null);
            }

            // Every list inside the config that this exporter writes a translation from (M217, `R-df883cbf`). Not
            // `levels`: a cascade level has no row in the workbook, so its languages would only add an empty column.
            $config = is_array($field['config'] ?? null) ? $field['config'] : [];
            foreach (['options', 'rows', 'columns', 'cells'] as $list) {
                foreach (is_array($config[$list] ?? null) ? $config[$list] : [] as $entry) {
                    if (! is_array($entry)) {
                        continue;
                    }
                    $collect($entry['label_translations'] ?? null);

                    // A grid column's own choices, since M183.
                    foreach (is_array($entry['options'] ?? null) ? $entry['options'] : [] as $choice) {
                        if (is_array($choice)) {
                            $collect($choice['label_translations'] ?? null);
                        }
                    }
                }
            }
        }

        unset($langs[$locale]);
        $result = array_keys($langs);
        sort($result);

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     */
    private function anyOfType(array $fields, FieldType $type): bool
    {
        foreach ($fields as $field) {
            if (($field['field_type'] ?? null) === $type->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function bySequence(array $a, array $b): int
    {
        return ((int) ($a['sequence'] ?? 0)) <=> ((int) ($b['sequence'] ?? 0));
    }

    /**
     * @param  array<string, mixed>  $a
     * @param  array<string, mixed>  $b
     */
    private function bySectionSequence(array $a, array $b): int
    {
        return ((int) ($a['section_sequence'] ?? $a['sequence'] ?? 0)) <=> ((int) ($b['section_sequence'] ?? $b['sequence'] ?? 0));
    }

    /**
     * M243 (`R-1da063f4`): an "only answer" flag is a multi-select's alone. A choice list of any other type is exported
     * without it, so a flag a type conversion left behind (`FieldTypeConversion::answerLimitsFor()`) never travels.
     *
     * @param  array<string, mixed>  $config
     * @return array<string, mixed>
     */
    private static function withoutExclusive(array $config): array
    {
        if (is_array($config['options'] ?? null)) {
            $config['options'] = array_map(static fn (mixed $option): mixed => is_array($option) ? array_diff_key($option, ['exclusive' => true]) : $option, $config['options']);
        }

        return $config;
    }

    /**
     * M243: whether any choice row carries an "only answer" marker. The choices sheet gets its `#meridian` column only then.
     *
     * @param  list<array<string, scalar|null>>  $choices
     */
    private static function anyExclusive(array $choices): bool
    {
        foreach ($choices as $row) {
            if (($row['#meridian'] ?? null) === XlsformTypeMap::MARKER_EXCLUSIVE) {
                return true;
            }
        }

        return false;
    }

    /**
     * M292 (`R-af7bd1e0`): whether any survey row carries a placeholder, which earns the sheet its `placeholder` column.
     *
     * @param  list<array<string, scalar|null>>  $survey
     */
    private static function anyPlaceholder(array $survey): bool
    {
        foreach ($survey as $row) {
            if (array_key_exists('placeholder', $row)) {
                return true;
            }
        }

        return false;
    }
}
