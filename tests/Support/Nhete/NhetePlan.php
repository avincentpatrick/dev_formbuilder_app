<?php

declare(strict_types=1);

namespace Tests\Support\Nhete;

use App\Support\Forms\Glossary;
use JsonException;
use RuntimeException;

/**
 * The NHETE pre-work module (`M237`, `nhete-stress-test`) expanded into the one ordered plan every route builds from:
 * the builder's own HTTP routes, the XLSForm workbooks, the template and the browser walk.
 *
 * The fixture is `tests/fixtures/nhete/nhete-shape.json`, a SAME-SHAPE copy (`D221`): every screen, question, choice,
 * condition, count and text length of the review copy, with its wording replaced by placeholder letters. The review
 * copy's own words are never committed.
 *
 * ── WHAT "TODAY'S LAYOUT" MEANS ──────────────────────────────────────────────────────────────────────────────
 * The module asks for things the builder cannot draw yet, so the plan writes each as the nearest thing it CAN, and tags
 * the element with the workaround it stands in for (`workaround`), so a report can count them:
 *   - an agreement grid with a per-row comment → one choice question + one conditional comment per row (`per-row-grid`);
 *   - an indicator table row → a note (the row's details) + up to four dropdowns + a comment (`indicator-block`);
 *   - a parts table → a block of questions per part, shown by conditions (`parts-block`);
 *   - a tile → a level-2 heading + a paragraph (`tile`);
 *   - a glossary word in a grid row's wording → the bare word (`glossary-in-label`): a question's label can hold no
 *     button, so the form's Glossary button covers it (M245, the user's choice);
 *   - a glossary word marked in a form other than its term — a plural, a short form — → the bare word
 *     (`glossary-shown-form`): a mark names its term by its own text until `[[shown|term]]` exists;
 *   - a word cap → a whole-answer pattern rule (`word-pattern`); "up to N" and "only answer" → expression rules;
 *   - a changing placeholder → a hidden calculation piped into the placeholder (`piped-placeholder`);
 *   - a note whose text pipes an answer → a label-only note, because note content blocks are not piped (`piped-note`).
 *
 * ── THE TABLE LAYOUT (M246, `grid-question-table`) ──────────────────────────────────────────────────────────────
 * `new NhetePlan(layout: NhetePlan::TABLE)` draws what M246 lets a grid hold, as the module draws it:
 *   - each agreement grid → one Grid: a choice column and a long-text column needed only on "Agree with changes" or
 *     "Disagree", each row's text its details (`grid_table`);
 *   - each domain's indicator table → one Grid: a row per indicator, its content the row's details, its cut-off
 *     "Not needed" in the six rows that have none, its comment required when `${.cut}`, `${.worry}` or `${.keep}` asks
 *     (`ind_table`);
 *   - each kept indicator's parts → one Grid of its own, shown when that indicator's `keep` cell is yes or close, its
 *     coverage columns shown for the region the office named (`parts_table`, `D230` answer 2).
 * What a grid cannot hold yet is still counted: a column's help text (`grid-column-hint`), a long-text column's word
 * cap (`grid-column-word-cap`) and the per-row placeholder (`piped-placeholder`).
 * BLOCKS stays the default — the layout the XLSForm workbooks, the seeder, the browser walk and the copy equivalence
 * test read, so each of them is byte for byte what it was.
 */
final class NhetePlan
{
    public const FIXTURE = 'tests/fixtures/nhete/nhete-shape.json';

    /** Today's layout before M246: every table a block of questions. */
    public const BLOCKS = 'blocks';

    /** M246: every table a Grid. */
    public const TABLE = 'table';

    public const FOUR_REGIONS = ['ncr', 'mimaropa', 'car', 'barmm'];

    public const SMALL_AREAS = ['household', 'purok', 'barangay', 'city'];

    public const WORD_CAP = 1500;

    /** M249 (`D233`): the lists whose choices read "Short. Longer explanation…" and so carry a short closed label. */
    public const SHORT_LABEL_LISTS = ['use'];

    /** @var array<string, mixed> */
    private array $fixture;

    /** @var array<string, int> how many elements stand in for each workaround */
    private array $workarounds = [];

    /** @var array<string, true>|null the glossary's matching keys, built once from {@see Glossary()} */
    private ?array $glossaryKeys = null;

    /** @param  array<string, mixed>|null  $fixture  the decoded fixture; null reads {@see self::FIXTURE} */
    public function __construct(?array $fixture = null, public readonly string $layout = self::BLOCKS)
    {
        $this->fixture = $fixture ?? self::read(base_path(self::FIXTURE));
    }

    /** M246: the key of a domain's indicator Grid in the table layout. */
    public static function indicatorGrid(string $domain): string
    {
        return "mx_{$domain}_table";
    }

    /** @return array<string, mixed> */
    public static function read(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException("NHETE fixture not readable: {$path}");
        }

        try {
            $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("NHETE fixture is not JSON: {$e->getMessage()}", 0, $e);
        }

        return is_array($data) ? $data : throw new RuntimeException('NHETE fixture is not an object');
    }

    /** @return array<string, mixed> */
    public function fixture(): array
    {
        return $this->fixture;
    }

    public function title(): string
    {
        return (string) $this->fixture['title'];
    }

    public function confirmation(): string
    {
        return (string) $this->fixture['confirmation'];
    }

    /** @return array<string, int> */
    public function workarounds(): array
    {
        return $this->workarounds;
    }

    /** @return list<array<string, mixed>> the 35 indicators, in module order */
    public function indicators(): array
    {
        return array_values($this->fixture['indicators']);
    }

    /**
     * The form's glossary (M245, `R-d0bbb7bb`): the fixture's 27 terms, then each of the 35 indicator codes defined by its
     * name and definition — the module marks every code as a glossary word. Placeholder wording only (`D221`).
     *
     * @return list<array{term: string, definition: string}>
     */
    public function glossary(): array
    {
        $entries = [];
        foreach ($this->fixture['glossary'] as [$term, $definition]) {
            $entries[] = ['term' => self::plain((string) $term), 'definition' => self::plain((string) $definition)];
        }
        foreach ($this->fixture['indicators'] as $ind) {
            $entries[] = ['term' => (string) $ind['code'], 'definition' => self::plain((string) $ind['name']).'. '.self::plain((string) $ind['definition'])];
        }

        return $entries;
    }

    /**
     * The form as today's builder can hold it: one section per screen, each with its ordered elements.
     *
     * @return list<array{key: string, label: string, stop: string, relevant: ?string, elements: list<array<string, mixed>>, page_width?: string, chapter?: string, progress_label?: string}>
     */
    public function sections(): array
    {
        $this->workarounds = [];
        $sections = [];
        foreach ($this->fixture['screens'] as $screen) {
            if (isset($screen['parts'])) {
                $sections[] = $this->layout === self::TABLE
                    ? $this->partsTableSection($screen, (string) $screen['parts'])
                    : $this->partsSection($screen, (string) $screen['parts'], count($sections));

                continue;
            }

            $elements = [];
            foreach ($screen['items'] as $item) {
                array_push($elements, ...$this->expand($item));
            }
            // M246 at its merge after M242 (`R-ade0b598`): a question and a section of one version no longer share a key
            // — a key that changes is free only when no section holds it, so the builder would save the table layout's
            // `tor` grid as `tor_2` beside its `tor` screen. Such a screen is keyed `{key}_page`; nothing names a section.
            $key = (string) $screen['key'];
            if (in_array($key, array_column($elements, 'key'), true)) {
                $key .= '_page';
            }
            $sections[] = [
                'key' => $key,
                'label' => (string) $screen['label'],
                'stop' => (string) $screen['stop'],
                'relevant' => $screen['show_if'] ?? null,
                'elements' => $elements,
            ];
        }

        // M247 (`grid-wide-sticky-explorer`, `D231`): in the table layout a screen holding an indicator or parts table is
        // drawn on a wide page, so its five columns are a table rather than squeezed.
        if ($this->layout === self::TABLE) {
            foreach ($sections as $i => $section) {
                $tables = array_filter($section['elements'], static fn (array $e): bool => in_array($e['role'], ['ind_table', 'parts_table'], true));
                if ($tables !== []) {
                    $sections[$i]['page_width'] = 'wide';
                }
            }
        }

        return $this->chaptered($sections);
    }

    /**
     * M249 (`progress-chapters`, `D233`): the module's own way of finding your way, in every layout.
     *
     *  - Each STOP is a chapter, started by its first screen (`chapter`).
     *  - A screen whose page opens with a heading — 44 of 49 — has that heading as its title, and its short screen name
     *    as its PROGRESS LABEL, as the module draws them. The heading leaves the note (the page would otherwise say it
     *    twice), and a note left with nothing in it leaves the screen.
     *
     * @param  list<array<string, mixed>>  $sections
     * @return list<array<string, mixed>>
     */
    private function chaptered(array $sections): array
    {
        $previousStop = null;
        foreach ($sections as $i => $section) {
            if ($section['stop'] !== $previousStop) {
                $sections[$i]['chapter'] = $section['stop'];
            }
            $previousStop = $section['stop'];

            $first = $section['elements'][0] ?? null;
            $heading = $first !== null && $first['type'] === 'note' && is_array($first['content']) ? ($first['content'][0] ?? null) : null;
            if (! is_array($heading) || ($heading['type'] ?? null) !== 'heading' || ($heading['level'] ?? null) !== 1) {
                continue;
            }

            $sections[$i]['progress_label'] = $section['label'];
            $sections[$i]['label'] = (string) $heading['text'];
            $rest = array_slice($first['content'], 1);
            if ($rest === []) {
                array_shift($sections[$i]['elements']);
            } else {
                $sections[$i]['elements'][0]['content'] = $rest;
            }
        }

        return $sections;
    }

    /** @return list<array<string, mixed>> every element of every section, in order */
    public function elements(): array
    {
        return array_merge(...array_map(static fn (array $s): array => $s['elements'], $this->sections()));
    }

    /** @return list<array<string, mixed>> */
    private function expand(array $item): array
    {
        if (isset($item['note'])) {
            return [$this->note((string) $item['note'], $item['blocks'], $item['show_if'] ?? null)];
        }
        if (isset($item['q'])) {
            return $this->question($item);
        }
        if (isset($item['grid'])) {
            return $this->layout === self::TABLE ? [$this->agreementGrid($item)] : $this->perRowGrid($item);
        }
        if (isset($item['table'])) {
            return $this->layout === self::TABLE ? [$this->indicatorGridElement((string) $item['table'])] : $this->indicatorTable((string) $item['table']);
        }

        throw new RuntimeException('Unknown NHETE item: '.json_encode($item));
    }

    // ── Notes ──────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  list<array<int, mixed>>  $blocks
     * @return array<string, mixed>
     */
    private function note(string $key, array $blocks, ?string $relevant, string $role = 'note'): array
    {
        $flat = implode(' ', array_map(static fn (array $b): string => is_string($b[1] ?? null) ? $b[1] : '', $blocks));
        if (str_contains($flat, '${')) {
            // Note content blocks are never piped (NoteContent.vue); only a content-less note's label is.
            $this->count('piped-note');

            return $this->element($key, 'note', self::plain($flat), [
                'relevant' => $relevant, 'role' => $role, 'content' => null,
            ]);
        }

        $content = [];
        foreach ($blocks as $block) {
            array_push($content, ...$this->contentFor($block));
        }
        $heading = null;
        foreach ($blocks as $block) {
            if (in_array($block[0], ['h', 'h2'], true)) {
                $heading = self::plain((string) $block[1]);
                break;
            }
        }

        return $this->element($key, 'note', mb_substr($heading ?? $key, 0, 500), [
            'relevant' => $relevant, 'role' => $role, 'content' => $content,
        ]);
    }

    /**
     * @param  array<int, mixed>  $block
     * @return list<array<string, mixed>>
     */
    private function contentFor(array $block): array
    {
        return match ($block[0]) {
            'h' => [['type' => 'heading', 'level' => 1, 'text' => self::plain((string) $block[1])]],
            'h2' => [['type' => 'heading', 'level' => 2, 'text' => self::plain((string) $block[1])]],
            'p' => [['type' => 'paragraph', 'spans' => $this->spans((string) $block[1])]],
            'callout' => [['type' => 'callout', 'tone' => 'info', 'spans' => $this->spans((string) $block[1])]],
            'tile' => $this->tile((string) $block[1], (string) $block[2]),
            'bullets' => $this->bullets($block[1]),
            'image' => [['type' => 'image', 'attachment_id' => null, 'alt' => mb_substr(self::plain((string) $block[1]), 0, 300)]],
            'research' => $this->research($block[1], (string) $this->fixture['texts']['label_research']),
            default => throw new RuntimeException('Unknown NHETE block: '.$block[0]),
        };
    }

    /** @return list<array<string, mixed>> */
    private function tile(string $big, string $caption): array
    {
        $this->count('tile');

        return [
            ['type' => 'heading', 'level' => 2, 'text' => self::plain($big)],
            ['type' => 'paragraph', 'spans' => $this->spans($caption)],
        ];
    }

    /**
     * M245: a real list block, where the module draws a bulleted list.
     *
     * @param  list<string>  $items
     * @return list<array<string, mixed>>
     */
    private function bullets(array $items): array
    {
        return [['type' => 'list', 'style' => 'bulleted', 'items' => array_map(fn (string $item): array => ['spans' => $this->spans($item)], $items)]];
    }

    /**
     * @param  list<array{0: string, 1: string, 2: string, 3: ?string}>  $entries
     * @return list<array<string, mixed>>
     */
    private function research(array $entries, string $title, bool $collapsed = true): array
    {
        if ($entries === []) {
            return [];
        }
        // M245: on a screen, "Research behind this" is a details block, collapsed as the module draws it. Inside an
        // indicator it is already inside "More about this indicator", and a details block cannot hold another, so there
        // it stays a heading over its paragraphs.
        $blocks = $collapsed ? [] : [['type' => 'heading', 'level' => 2, 'text' => $title]];
        foreach ($entries as [$stance, $kind, $summary, $doi]) {
            $spans = [['text' => "{$stance} · {$kind}. ", 'bold' => true], ...$this->spans($summary)];
            if ($doi !== null) {
                $spans[] = ['text' => ' '];
                $spans[] = ['text' => 'Read the paper', 'link' => $doi];
            }
            $blocks[] = ['type' => 'paragraph', 'spans' => $spans];
        }

        return $collapsed ? [['type' => 'details', 'summary' => $title, 'blocks' => $blocks]] : $blocks;
    }

    /**
     * `**bold**` becomes a bold span; `[[term]]` becomes a glossary word (M245) when the glossary has that term, and the
     * bare word otherwise (`glossary-shown-form`), counted, never lost.
     *
     * @return list<array<string, mixed>>
     */
    private function spans(string $text): array
    {
        $spans = [];
        foreach (preg_split('/(\*\*[^*]+\*\*)/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            $bold = str_starts_with($piece, '**') && str_ends_with($piece, '**') && mb_strlen($piece) > 4;
            array_push($spans, ...$this->termSpans($bold ? mb_substr($piece, 2, -2) : $piece, $bold));
        }

        return $spans === [] ? [['text' => '']] : $spans;
    }

    /**
     * One run of text split at its `[[term]]` marks.
     *
     * @return list<array<string, mixed>>
     */
    private function termSpans(string $text, bool $bold): array
    {
        $spans = [];
        foreach (preg_split('/(\[\[[^\]]+\]\])/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [] as $piece) {
            $span = ['text' => $piece];
            if (preg_match('/^\[\[([^\]]+)\]\]$/u', $piece, $match) === 1) {
                $span = ['text' => $match[1]];
                if (isset($this->glossaryKeys()[Glossary::key($match[1])])) {
                    $span['term'] = $match[1];
                } else {
                    $this->count('glossary-shown-form');
                }
            }
            if ($bold) {
                $span['bold'] = true;
            }
            $spans[] = $span;
        }

        return $spans;
    }

    /** @return array<string, true> */
    private function glossaryKeys(): array
    {
        return $this->glossaryKeys ??= array_fill_keys(array_map(static fn (array $e): string => Glossary::key($e['term']), $this->glossary()), true);
    }

    // ── Questions ──────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $item
     * @return list<array<string, mixed>>
     */
    private function question(array $item): array
    {
        $key = (string) $item['q'];
        $field = $this->element($key, (string) $item['type'], self::plain((string) $item['label']), [
            'hint' => isset($item['hint']) ? self::plain((string) $item['hint']) : null,
            'required' => ($item['required'] ?? false) ? 'required' : 'optional',
            'relevant' => $item['show_if'] ?? null,
            'options' => isset($item['choices']) ? $this->options($item['choices']) : [],
            'other' => isset($item['other']) ? self::plain((string) $item['other']) : null,
            'other_words' => $item['other_words'] ?? null,
            'max_words' => $item['max_words'] ?? null,
            'max_choices' => $item['max_choices'] ?? null,
            'exclusive' => $item['exclusive'] ?? null,
            'role' => 'question',
        ]);
        $out = [$field];

        if (isset($item['box'])) {
            $on = array_map('strval', $item['box']['on']);
            $out[] = $this->element($key.'_text', 'long_text', self::plain((string) $item['box']['label']), [
                'required' => 'required',
                'relevant' => self::anyOf($key, $on),
                'max_words' => $item['box']['words'] ?? self::WORD_CAP,
                'role' => 'box',
            ]);
        }

        return $out;
    }

    /**
     * An agreement grid with a comment per row that opens on two of its columns. A grid's answers cannot drive a
     * condition (`ExpressionValidationGate`), so each row becomes its own choice question with its own comment.
     *
     * @param  array<string, mixed>  $item
     * @return list<array<string, mixed>>
     */
    private function perRowGrid(array $item): array
    {
        $grid = (string) $item['grid'];
        $options = $this->options($item['list']);
        $out = [];
        foreach ($item['rows'] as [$row, $rowLabel, $rowText]) {
            $this->count('per-row-grid');
            $this->countLabelGlossary("{$rowLabel} {$rowText}");
            $key = "{$grid}_{$row}";
            $out[] = $this->element($key, 'single_select', self::plain("{$rowLabel} — {$item['question']}"), [
                'hint' => self::plain((string) $rowText),
                'required' => ($item['required'] ?? true) ? 'required' : 'optional',
                'options' => $options,
                'role' => 'grid_row',
                'grid' => $grid,
                'row_label' => self::plain((string) $rowLabel),
                'row_text' => self::plain((string) $rowText),
            ]);
            $out[] = $this->element("{$key}_why", 'long_text', self::plain((string) $item['comment']), [
                'required' => 'optional',
                'relevant' => self::anyOf($key, ['agree_changes', 'disagree']),
                'max_words' => self::WORD_CAP,
                'role' => 'grid_comment',
            ]);
        }

        return $out;
    }

    // ── Stop 8: the indicator tables and their parts tables ───────────────────────────────────────────────────

    /** @return list<array<string, mixed>> */
    private function indicatorTable(string $domain): array
    {
        $texts = $this->fixture['texts'];
        $out = [];
        foreach ($this->indicatorsIn($domain) as $ind) {
            $this->count('indicator-block');
            $p = strtolower((string) $ind['code']);
            $out[] = $this->element("{$p}_info", 'note', mb_substr("{$ind['code']} · ".self::plain((string) $ind['name']), 0, 500), [
                'content' => $this->indicatorContent($ind),
                'role' => 'ind_info',
                'indicator' => $ind['code'],
            ]);
            $out[] = $this->element("{$p}_use", 'dropdown', self::plain((string) $texts['table_use']), [
                'required' => 'required', 'options' => $this->options('use'), 'role' => 'ind_use', 'indicator' => $ind['code'],
            ]);
            if ($ind['cutoff_cell']) {
                $out[] = $this->element("{$p}_cut", 'dropdown', self::plain((string) $texts['table_cutoff']), [
                    'hint' => self::plain((string) $texts['table_cutoff_help']),
                    'required' => 'required', 'options' => $this->options('cutoff'), 'role' => 'ind_cut', 'indicator' => $ind['code'],
                ]);
            }
            $out[] = $this->element("{$p}_worry", 'dropdown', self::plain((string) $texts['table_worry']), [
                'required' => 'optional', 'options' => $this->options('worry'), 'role' => 'ind_worry', 'indicator' => $ind['code'],
            ]);
            $out[] = $this->element("{$p}_keep", 'dropdown', self::plain((string) $texts['table_keep']), [
                'required' => 'required', 'options' => $this->options('keep'), 'role' => 'ind_keep', 'indicator' => $ind['code'],
            ]);

            // The comment's placeholder names why it became required: a hidden calculation, piped into it.
            $this->count('piped-placeholder');
            $reasons = [];
            $when = [];
            if ($ind['cutoff_cell']) {
                $reasons[] = "if(\${{$p}_cut} = 'change', '".self::quote((string) $texts['ph_change'])." ', '')";
                $when[] = ["{$p}_cut", 'change'];
            }
            $reasons[] = "if(\${{$p}_worry} = 'other', '".self::quote((string) $texts['ph_other'])." ', '')";
            $when[] = ["{$p}_worry", 'other'];
            $reasons[] = "if(\${{$p}_keep} = 'close', '".self::quote((string) $texts['ph_close'])."', '')";
            $when[] = ["{$p}_keep", 'close'];
            $joined = 'concat('.implode(', ', $reasons).')';
            $out[] = $this->element("{$p}_ph", 'calculated', "{$ind['code']} comment placeholder", [
                'formula' => "if({$joined} = '', '".self::quote((string) $texts['ph_optional'])."', {$joined})",
                'calculated_type' => 'text',
                'role' => 'ind_ph',
                'indicator' => $ind['code'],
            ]);
            $out[] = $this->element("{$p}_comment", 'long_text', self::plain((string) $texts['table_comment']), [
                'placeholder' => "\${{$p}_ph}",
                'required' => 'conditional',
                'required_when' => $when,
                'max_words' => self::WORD_CAP,
                'role' => 'ind_comment',
                'indicator' => $ind['code'],
            ]);
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $ind
     * @return list<array<string, mixed>>
     */
    private function indicatorContent(array $ind): array
    {
        $t = $this->fixture['texts'];
        $labelled = fn (string $label, string $text): array => [
            'type' => 'paragraph',
            'spans' => [['text' => self::plain($label).' ', 'bold' => true], ...$this->spans($text)],
        ];
        $blocks = [
            ['type' => 'paragraph', 'spans' => $this->spans((string) $ind['definition'])],
            $labelled((string) $t['label_cutoff'], (string) $ind['cutoff']),
        ];
        if (! $ind['cutoff_cell']) {
            $blocks[] = ['type' => 'paragraph', 'spans' => [['text' => self::plain((string) $t['no_cutoff']), 'italic' => true]]];
        }
        if ($ind['strength'] !== null) {
            $blocks[] = $labelled((string) $t['label_strength'], (string) $ind['strength']);
        }
        // M245: "More about this indicator" is a details block, collapsed as the module draws it, holding everything after it.
        $more = [$labelled((string) $t['label_technical'], (string) $ind['technical'])];
        foreach (['formula', 'used', 'made_of'] as $k) {
            if ($ind[$k] !== null) {
                $more[] = ['type' => 'paragraph', 'spans' => $this->spans((string) $ind[$k])];
            }
        }
        if ($ind['plain'] !== null) {
            $more[] = $labelled((string) $t['label_plain'], (string) $ind['plain']);
        }
        $more[] = $labelled((string) $t['label_source'], (string) $ind['source']);
        $more[] = ['type' => 'callout', 'tone' => 'warning', 'spans' => $this->spans((string) $ind['watch'])];
        array_push($more, ...$this->research($ind['research'], (string) $t['label_research'], false));
        $blocks[] = ['type' => 'details', 'summary' => self::plain((string) $t['label_more']), 'blocks' => $more];

        return $blocks;
    }

    /** @return array{key: string, label: string, stop: string, relevant: string, elements: list<array<string, mixed>>} */
    private function partsSection(array $screen, string $domain, int $position): array
    {
        $t = $this->fixture['texts'];
        $indicators = $this->indicatorsIn($domain);
        $kept = fn (array $ind): string => self::anyOf(strtolower((string) $ind['code']).'_keep', ['yes', 'close']);
        $sectionShown = implode(' or ', array_map(static fn (array $ind): string => '('.$kept($ind).')', $indicators));

        // "Shown only on the first parts table the person sees": no earlier domain had a kept indicator.
        $earlier = array_filter(['a', 'b', 'c', 'd'], static fn (string $d): bool => $d < $domain);
        $earlierKept = [];
        foreach ($earlier as $d) {
            foreach ($this->indicatorsIn($d) as $ind) {
                $earlierKept[] = '('.$kept($ind).')';
            }
        }

        $key = (string) $screen['key'];
        $elements = [
            $this->note("{$key}_intro", [['h', (string) $t['parts_heading']], ['p', (string) $t['parts_intro']], ['p', (string) $t['parts_promise']]], null),
            $this->note("{$key}_region", [['p', (string) $t['parts_region']]], self::anyOf('q0_4', self::FOUR_REGIONS)),
            $this->note("{$key}_national", [['p', (string) $t['parts_national']]], "\${q0_4} = 'whole'"),
            $this->note("{$key}_request", [['callout', (string) $t['parts_request']]], $earlierKept === [] ? null : 'not('.implode(' or ', $earlierKept).')'),
        ];

        foreach ($indicators as $ind) {
            $this->count('parts-block');
            $p = strtolower((string) $ind['code']);
            $indShown = $kept($ind);
            $elements[] = $this->note("{$p}_parts_head", [['h2', "{$ind['code']} · {$ind['name']}"]], $indShown, 'parts_head');
            foreach ($ind['parts'] as $n => $partText) {
                $q = "{$p}_p".($n + 1);
                $partKept = self::anyOf("{$q}_keep", ['yes', 'close']);
                $small = self::anyOf("{$q}_area", self::SMALL_AREAS);
                $elements[] = $this->element("{$q}_keep", 'dropdown', self::plain("{$partText}: {$t['parts_keep']}"), [
                    'required' => 'required', 'relevant' => $indShown, 'options' => $this->options('keep'),
                    'role' => 'part_keep', 'indicator' => $ind['code'],
                ]);
                $elements[] = $this->element("{$q}_close", 'long_text', self::plain((string) $t['parts_close_ph']), [
                    'required' => 'required', 'relevant' => "({$indShown}) and \${{$q}_keep} = 'close'",
                    'max_words' => self::WORD_CAP, 'role' => 'part_close', 'indicator' => $ind['code'],
                ]);
                $elements[] = $this->element("{$q}_area", 'dropdown', self::plain((string) $t['parts_area']), [
                    'required' => 'required', 'relevant' => "({$indShown}) and ({$partKept})", 'options' => $this->options('area'),
                    'role' => 'part_area', 'indicator' => $ind['code'],
                ]);
                $elements[] = $this->element("{$q}_cov_r", 'dropdown', self::plain((string) $t['parts_cov_region']), [
                    'hint' => self::plain((string) $t['parts_cov_region_help']),
                    'required' => 'required',
                    'relevant' => "({$indShown}) and ({$partKept}) and ({$small}) and (".self::anyOf('q0_4', self::FOUR_REGIONS).')',
                    'options' => $this->options('coverage'), 'role' => 'part_cov_r', 'indicator' => $ind['code'],
                ]);
                $elements[] = $this->element("{$q}_cov_n", 'dropdown', self::plain((string) $t['parts_cov_national']), [
                    'hint' => self::plain((string) $t['parts_cov_national_help']),
                    'required' => 'required',
                    'relevant' => "({$indShown}) and ({$partKept}) and ({$small}) and \${q0_4} = 'whole'",
                    'options' => $this->options('coverage'), 'role' => 'part_cov_n', 'indicator' => $ind['code'],
                ]);
            }
        }

        return ['key' => $key, 'label' => (string) $screen['label'], 'stop' => (string) $screen['stop'], 'relevant' => $sectionShown, 'elements' => $elements];
    }

    // ── M246: the table layout ──────────────────────────────────────────────────────────────────────────────

    /**
     * An agreement grid as one Grid: the module's choice per row, and its comment needed only when the row is agreed
     * with changes or disagreed with.
     *
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function agreementGrid(array $item): array
    {
        $this->count('grid-column-word-cap');
        $rows = [];
        foreach ($item['rows'] as [$row, $rowLabel, $rowText]) {
            $rows[] = [
                'value' => (string) $row,
                'label' => self::plain((string) $rowLabel),
                'details' => [['type' => 'paragraph', 'spans' => $this->spans((string) $rowText)]],
            ];
        }

        return $this->element((string) $item['grid'], 'matrix', mb_substr(self::plain((string) $item['question']), 0, 500), [
            'role' => 'grid_table',
            'grid' => (string) $item['grid'],
            'config' => [
                'rows' => $rows,
                'columns' => [
                    [
                        'value' => 'agree', 'label' => 'Your view', 'type' => 'single_select',
                        'options' => self::optionObjects($this->options($item['list'])),
                        ...(($item['required'] ?? true) ? ['required' => true] : []),
                    ],
                    [
                        'value' => 'why', 'label' => mb_substr(self::plain((string) $item['comment']), 0, 500), 'type' => 'long_text',
                        'needed_when' => self::anyOf('.agree', ['agree_changes', 'disagree']),
                    ],
                ],
                'cells' => [],
            ],
        ]);
    }

    /**
     * A domain's indicator table as one Grid: a row per indicator with its content as the row's details.
     *
     * @return array<string, mixed>
     */
    private function indicatorGridElement(string $domain): array
    {
        $t = $this->fixture['texts'];
        $rows = [];
        foreach ($this->indicatorsIn($domain) as $ind) {
            // The comment's placeholder cannot say why it became required, row by row.
            $this->count('piped-placeholder');
            $rows[] = [
                'value' => strtolower((string) $ind['code']),
                'label' => mb_substr("{$ind['code']} · ".self::plain((string) $ind['name']), 0, 500),
                'details' => $this->indicatorContent($ind),
                ...($ind['cutoff_cell'] ? [] : ['not_needed' => ['cut']]),
            ];
        }
        $this->count('grid-column-hint');
        $this->count('grid-column-word-cap');

        return $this->element(self::indicatorGrid($domain), 'matrix', mb_substr(self::plain((string) $t['table_use']), 0, 500), [
            'role' => 'ind_table',
            'grid' => $domain,
            'config' => [
                'rows' => $rows,
                'columns' => [
                    ['value' => 'use', 'label' => self::plain((string) $t['table_use']), 'type' => 'single_select', 'options' => self::optionObjects($this->options('use')), 'required' => true],
                    ['value' => 'cut', 'label' => self::plain((string) $t['table_cutoff']), 'type' => 'single_select', 'options' => self::optionObjects($this->options('cutoff')), 'required' => true],
                    ['value' => 'worry', 'label' => self::plain((string) $t['table_worry']), 'type' => 'single_select', 'options' => self::optionObjects($this->options('worry'))],
                    ['value' => 'keep', 'label' => self::plain((string) $t['table_keep']), 'type' => 'single_select', 'options' => self::optionObjects($this->options('keep')), 'required' => true],
                    [
                        'value' => 'comment', 'label' => self::plain((string) $t['table_comment']), 'type' => 'long_text',
                        'required_when' => "\${.cut} = 'change' or \${.worry} = 'other' or \${.keep} = 'close'",
                    ],
                ],
                'cells' => [],
            ],
        ]);
    }

    /**
     * A domain's parts screen in the table layout: its four notes, then one Grid per indicator (`D230` answer 2), shown
     * when that indicator's `keep` cell is yes or close.
     *
     * @return array{key: string, label: string, stop: string, relevant: string, elements: list<array<string, mixed>>}
     */
    private function partsTableSection(array $screen, string $domain): array
    {
        $t = $this->fixture['texts'];
        $kept = static fn (array $ind): string => self::anyOf(
            self::indicatorGrid((string) $ind['domain']).'.'.strtolower((string) $ind['code']).'.keep',
            ['yes', 'close'],
        );
        $indicators = $this->indicatorsIn($domain);
        $sectionShown = implode(' or ', array_map(static fn (array $ind): string => '('.$kept($ind).')', $indicators));
        $earlierKept = [];
        foreach (array_filter(['a', 'b', 'c', 'd'], static fn (string $d): bool => $d < $domain) as $d) {
            foreach ($this->indicatorsIn($d) as $ind) {
                $earlierKept[] = '('.$kept($ind).')';
            }
        }

        $key = (string) $screen['key'];
        $elements = [
            $this->note("{$key}_intro", [['h', (string) $t['parts_heading']], ['p', (string) $t['parts_intro']], ['p', (string) $t['parts_promise']]], null),
            $this->note("{$key}_region", [['p', (string) $t['parts_region']]], self::anyOf('q0_4', self::FOUR_REGIONS)),
            $this->note("{$key}_national", [['p', (string) $t['parts_national']]], "\${q0_4} = 'whole'"),
            $this->note("{$key}_request", [['callout', (string) $t['parts_request']]], $earlierKept === [] ? null : 'not('.implode(' or ', $earlierKept).')'),
        ];

        $partKept = self::anyOf('.keep', ['yes', 'close']);
        $small = self::anyOf('.area', self::SMALL_AREAS);
        foreach ($indicators as $ind) {
            $this->count('grid-column-hint');
            $this->count('grid-column-word-cap');
            $p = strtolower((string) $ind['code']);
            $rows = [];
            foreach ($ind['parts'] as $n => $partText) {
                $rows[] = ['value' => 'p'.($n + 1), 'label' => mb_substr(self::plain((string) $partText), 0, 500)];
            }
            $elements[] = $this->element("{$p}_parts", 'matrix', mb_substr("{$ind['code']} · ".self::plain((string) $ind['name']), 0, 500), [
                'relevant' => $kept($ind),
                'role' => 'parts_table',
                'indicator' => $ind['code'],
                'config' => [
                    'rows' => $rows,
                    'columns' => [
                        ['value' => 'keep', 'label' => self::plain((string) $t['parts_keep']), 'type' => 'single_select', 'options' => self::optionObjects($this->options('keep')), 'required' => true],
                        ['value' => 'close', 'label' => self::plain((string) $t['parts_close_ph']), 'type' => 'long_text', 'required' => true, 'needed_when' => "\${.keep} = 'close'"],
                        ['value' => 'area', 'label' => self::plain((string) $t['parts_area']), 'type' => 'single_select', 'options' => self::optionObjects($this->options('area')), 'required' => true, 'needed_when' => $partKept],
                        [
                            'value' => 'cov_r', 'label' => self::plain((string) $t['parts_cov_region']), 'type' => 'single_select',
                            'options' => self::optionObjects($this->options('coverage')), 'required' => true,
                            'relevant' => self::anyOf('q0_4', self::FOUR_REGIONS), 'needed_when' => "({$partKept}) and ({$small})",
                        ],
                        [
                            'value' => 'cov_n', 'label' => self::plain((string) $t['parts_cov_national']), 'type' => 'single_select',
                            'options' => self::optionObjects($this->options('coverage')), 'required' => true,
                            'relevant' => "\${q0_4} = 'whole'", 'needed_when' => "({$partKept}) and ({$small})",
                        ],
                    ],
                    'cells' => [],
                ],
            ]);
        }

        return ['key' => $key, 'label' => (string) $screen['label'], 'stop' => (string) $screen['stop'], 'relevant' => $sectionShown, 'elements' => $elements];
    }

    /**
     * @param  list<array{0: string, 1: string}>  $options
     * @return list<array{value: string, label: string}>
     */
    private static function optionObjects(array $options): array
    {
        return array_map(static fn (array $o): array => ['value' => $o[0], 'label' => $o[1], ...(isset($o[2]) ? ['short_label' => $o[2]] : [])], $options);
    }

    /** @return list<array<string, mixed>> */
    private function indicatorsIn(string $domain): array
    {
        return array_values(array_filter($this->indicators(), static fn (array $i): bool => $i['domain'] === $domain));
    }

    // ── Helpers ────────────────────────────────────────────────────────────────────────────────────────────────

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function element(string $key, string $type, string $label, array $extra = []): array
    {
        return [
            'key' => $key,
            'type' => $type,
            'label' => $label,
            'hint' => null,
            // M249 (`dropdown-placeholder`, `D233`): every dropdown says what to do in its empty box, as the module does.
            'placeholder' => $type === 'dropdown' ? (string) $this->fixture['texts']['ph_dropdown'] : null,
            'required' => 'optional',
            'required_when' => [],
            'relevant' => null,
            'options' => [],
            'other' => null,
            'other_words' => null,
            'max_words' => null,
            'max_choices' => null,
            'exclusive' => null,
            'content' => null,
            'formula' => null,
            'calculated_type' => null,
            'role' => 'question',
            'indicator' => null,
            'config' => null,
            ...$extra,
        ];
    }

    /**
     * A choice list as `[value, label]` pairs — and, for the lists whose choices are "Short. Longer explanation…"
     * (M249, `D233`), a third entry: the short label a closed dropdown shows, the words before the first full stop.
     *
     * @return list<array{0: string, 1: string, 2?: string}>
     */
    private function options(mixed $choices): array
    {
        $list = is_string($choices) ? $this->fixture['lists'][$choices] : $choices;
        $short = is_string($choices) && in_array($choices, self::SHORT_LABEL_LISTS, true);

        return array_map(static function (array $c) use ($short): array {
            $label = self::plain((string) $c[1]);
            $stop = mb_strpos($label, '.');

            return $short && $stop !== false && $stop > 0 ? [(string) $c[0], $label, mb_substr($label, 0, $stop)] : [(string) $c[0], $label];
        }, $list);
    }

    /** @param  list<string>  $values */
    public static function anyOf(string $key, array $values): string
    {
        return implode(' or ', array_map(static fn (string $v): string => "\${{$key}} = '{$v}'", $values));
    }

    /** Text as a plain label: `**` dropped, `[[term]]` → term. */
    public static function plain(string $text): string
    {
        return str_replace('**', '', self::unwrapGlossary($text));
    }

    private static function unwrapGlossary(string $text): string
    {
        return (string) preg_replace('/\[\[([^\]]+)\]\]/u', '$1', $text);
    }

    private static function quote(string $text): string
    {
        return str_replace("'", "\\'", self::plain($text));
    }

    /** A glossary word in a question's wording stays the bare word: a label can hold no button (M245). */
    private function countLabelGlossary(string $text): void
    {
        $n = preg_match_all('/\[\[[^\]]+\]\]/u', $text);
        if ($n > 0) {
            $this->workarounds['glossary-in-label'] = ($this->workarounds['glossary-in-label'] ?? 0) + $n;
        }
    }

    private function count(string $workaround): void
    {
        $this->workarounds[$workaround] = ($this->workarounds[$workaround] ?? 0) + 1;
    }
}
