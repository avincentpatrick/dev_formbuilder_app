<?php

declare(strict_types=1);

namespace Tests\Support\Nhete;

use RuntimeException;

/**
 * The NHETE plan written as an XLSForm workbook (`M237`), in one of two dialects:
 *
 *   KOBO      what a Kobo or ODK author writes for this module: notes in markdown (headings, bold, links, bullets) in
 *             one cell however long, a `media::image` for each diagram, `count-selected()` for "up to two", `regex()`
 *             for a word cap, a `required` FORMULA for "required when", and the placeholder as a hint. Since M244 the
 *             import takes every one of these (the diagrams with a warning each).
 *   MERIDIAN  the same module in what this product's importer is documented to take (`docs/xlsform-interop-spec.md`):
 *             plain-text notes split under the 500-character label column, the word caps, "up to two" and the only
 *             answer as `#meridian` tokens (M243), and (since M244) "required when" as the same `required` formula,
 *             which the import now reads.
 *
 * Both come from the one {@see NhetePlan}, so a difference between their outcomes is the importer's, never the data's.
 */
final class NheteWorkbook
{
    public const KOBO = 'kobo';

    public const MERIDIAN = 'meridian';

    public const LABEL_MAX = 500;

    private const SURVEY_HEADERS = ['type', 'name', 'label', 'hint', 'required', 'relevant', 'constraint', 'constraint_message', 'calculation', 'appearance', 'media::image'];

    /** @var list<array<string, scalar|null>> */
    private array $choices = [];

    /** @var array<string, string> option-set signature → list name, so identical lists are written once */
    private array $lists = [];

    public function __construct(private readonly NhetePlan $plan, private readonly string $dialect) {}

    /**
     * @param  list<array<string, mixed>>|null  $sections  a subset of the plan's sections; null writes them all
     * @return array<string, array{headers: list<string>, rows: list<array<string, scalar|null>>}>
     */
    public function sheets(?array $sections = null): array
    {
        $this->choices = [];
        $this->lists = [];
        $survey = [];
        // M249 (`progress-chapters`, `D233`): each stop is an outer group around its screens — the way ODK and Kobo name a
        // run of pages, which the import folds into a chapter. Both dialects nest groups this way.
        $chapter = null;
        foreach ($sections ?? $this->plan->sections() as $section) {
            if (isset($section['chapter'])) {
                if ($chapter !== null) {
                    $survey[] = ['type' => 'end group', 'name' => $chapter];
                }
                $chapter = 'ch_'.$section['key'];
                $survey[] = ['type' => 'begin group', 'name' => $chapter, 'label' => $section['chapter']];
            }
            $survey[] = ['type' => 'begin group', 'name' => $section['key'], 'label' => $section['label'], 'relevant' => $section['relevant'], 'appearance' => 'field-list'];
            foreach ($section['elements'] as $e) {
                array_push($survey, ...$this->rows($e));
            }
            $survey[] = ['type' => 'end group', 'name' => $section['key']];
        }
        if ($chapter !== null) {
            $survey[] = ['type' => 'end group', 'name' => $chapter];
        }
        // M249 (`dropdown-placeholder`): a choice's short label is our own column, so only our own dialect writes it.
        $shortLabels = $this->dialect === self::MERIDIAN && array_filter($this->choices, static fn (array $c): bool => isset($c['short_label'])) !== [];

        return [
            'survey' => ['headers' => [...self::SURVEY_HEADERS, ...($this->dialect === self::MERIDIAN ? ['#meridian'] : [])], 'rows' => $survey],
            'choices' => ['headers' => ['list_name', 'name', 'label', ...($shortLabels ? ['short_label'] : []), ...($this->dialect === self::MERIDIAN ? ['#meridian'] : [])], 'rows' => $this->choices],
            'settings' => ['headers' => ['form_title', 'form_id', 'default_language'], 'rows' => [['form_title' => $this->plan->title(), 'form_id' => 'nhete', 'default_language' => 'English']]],
        ];
    }

    /**
     * @param  array<string, mixed>  $e
     * @return list<array<string, scalar|null>>
     */
    private function rows(array $e): array
    {
        return match ($e['type']) {
            'note' => $this->noteRows($e),
            'calculated' => [['type' => 'calculate', 'name' => $e['key'], 'label' => $e['label'], 'calculation' => $e['formula']]],
            default => [$this->questionRow($e)],
        };
    }

    /**
     * @param  array<string, mixed>  $e
     * @return array<string, scalar|null>
     */
    private function questionRow(array $e): array
    {
        $type = match ($e['type']) {
            'single_select', 'dropdown' => 'select_one '.$this->listFor($e),
            'multi_select' => 'select_multiple '.$this->listFor($e),
            'long_text' => 'text',
            default => throw new RuntimeException("no XLSForm type for {$e['type']}"),
        };
        if ($e['other'] !== null) {
            $type .= ' or_other';
        }

        [$constraint, $message] = $this->constraint($e);
        $row = [
            'type' => $type,
            'name' => $e['key'],
            'label' => $e['label'],
            'hint' => $e['hint'],
            'required' => $e['required'] === 'required' ? 'yes' : null,
            'relevant' => $e['relevant'],
            'constraint' => $constraint,
            'constraint_message' => $message,
            'appearance' => match ($e['type']) {
                'dropdown' => 'minimal',
                'long_text' => 'multiline',
                default => null,
            },
        ];

        if ($this->dialect === self::MERIDIAN) {
            // M243: the answer limits as this product's own export writes them.
            $tokens = array_filter([
                $e['max_words'] !== null ? "meridian:max_words={$e['max_words']}" : null,
                $e['max_choices'] !== null ? "meridian:max_choices={$e['max_choices']}" : null,
            ]);
            $row['#meridian'] = $tokens === [] ? null : implode(' ', $tokens);
        }
        if ($e['required'] === 'conditional') {
            // Kobo authors write "required when" as a formula in the required column, and since M244 this product's
            // import reads it as "Required when…" (`R-ea0cc482`), so both dialects write it.
            $row['required'] = implode(' or ', array_map(static fn (array $w): string => "\${{$w[0]}} = '{$w[1]}'", $e['required_when']));
        }
        if ($e['placeholder'] !== null && $e['type'] !== 'dropdown' && $this->dialect === self::KOBO) {
            // XLSForm has no placeholder column; Kobo authors use the hint. A dropdown's "Choose…" (M249) they leave to
            // Kobo's own empty box.
            $row['hint'] = trim(($row['hint'] ?? '').' '.$e['placeholder']);
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $e
     * @return array{0: ?string, 1: ?string}
     */
    private function constraint(array $e): array
    {
        $parts = [];
        $messages = [];
        $kobo = $this->dialect === self::KOBO;
        if ($e['max_words'] !== null && $kobo) {
            $parts[] = "regex(., '^".NheteBuilderDriver::wordCapPattern((int) $e['max_words'])."$')";
            $messages[] = 'Please keep this to '.number_format((int) $e['max_words']).' words or fewer.';
        }
        if ($e['max_choices'] !== null && $kobo) {
            $parts[] = "count-selected(.) <= {$e['max_choices']}";
            $messages[] = "You can choose up to {$e['max_choices']}.";
        }
        if ($e['exclusive'] !== null && $kobo) {
            $parts[] = "not(selected(., '{$e['exclusive']}') and count-selected(.) > 1)";
            $messages[] = 'No view or opinion cannot be combined with another answer.';
        }

        return $parts === [] ? [null, null] : ['('.implode(') and (', $parts).')', implode(' ', $messages)];
    }

    /**
     * @param  array<string, mixed>  $e
     * @return list<array<string, scalar|null>>
     */
    private function noteRows(array $e): array
    {
        $kobo = $this->dialect === self::KOBO;
        $text = $e['content'] === null ? (string) $e['label'] : $this->noteText($e['content'], $kobo);
        $image = null;
        foreach ($e['content'] ?? [] as $block) {
            if ($block['type'] === 'image') {
                $image = 'nhete-diagram.png';
            }
        }

        $base = ['type' => 'note', 'relevant' => $e['relevant']];
        if ($kobo) {
            return [[...$base, 'name' => $e['key'], 'label' => $text, 'media::image' => $image]];
        }

        $rows = [];
        foreach (self::chunks($text, self::LABEL_MAX) as $n => $chunk) {
            $rows[] = [...$base, 'name' => $n === 0 ? $e['key'] : "{$e['key']}_{$n}", 'label' => $chunk];
        }

        return $rows;
    }

    /** @param  list<array<string, mixed>>  $content */
    private function noteText(array $content, bool $markdown): string
    {
        $out = [];
        foreach ($content as $block) {
            array_push($out, ...$this->blockTexts($block, $markdown));
        }

        return implode($markdown ? "\n\n" : "\n", array_filter($out, static fn (string $s): bool => $s !== ''));
    }

    /**
     * One block's pieces of note text. M245: a list is one piece per item, each starting "• ", and a details block is
     * its summary as a level-2 heading over its own blocks — exactly the pieces the plan wrote before lists and details
     * existed, so neither workbook's bytes move for them.
     *
     * @param  array<string, mixed>  $block
     * @return list<string>
     */
    private function blockTexts(array $block, bool $markdown): array
    {
        return match ($block['type']) {
            'heading' => [$markdown ? str_repeat('#', (int) $block['level']).' '.$block['text'] : (string) $block['text']],
            'paragraph', 'callout' => [$this->spanText($block['spans'] ?? [], $markdown)],
            'image' => [(string) $block['alt']],
            'list' => array_map(fn (array $item): string => $this->spanText([['text' => '• '], ...$item['spans']], $markdown), $block['items']),
            'details' => [
                ...$this->blockTexts(['type' => 'heading', 'level' => 2, 'text' => $block['summary']], $markdown),
                ...array_merge(...array_map(fn (array $inner): array => $this->blockTexts($inner, $markdown), $block['blocks'] ?: [[]])),
            ],
            default => [],
        };
    }

    /**
     * A run of spans as text, or as markdown. A glossary word is its text, and spans with the same bold and link merge
     * around a glossary word first, so a bold phrase holding one is written `**…**` once, as it was before words were marked.
     *
     * @param  list<array<string, mixed>>  $spans
     */
    private function spanText(array $spans, bool $markdown): string
    {
        $runs = [];
        $afterTerm = false;
        foreach ($spans as $s) {
            $bold = (bool) ($s['bold'] ?? false);
            $link = $s['link'] ?? null;
            $term = isset($s['term']);
            $last = array_key_last($runs);
            // Only around a glossary word: two bold spans the plan always wrote apart stay apart.
            if ($last !== null && ($term || $afterTerm) && $runs[$last]['bold'] === $bold && $runs[$last]['link'] === $link) {
                $runs[$last]['text'] .= (string) $s['text'];
                $afterTerm = $term;

                continue;
            }
            $runs[] = ['text' => (string) $s['text'], 'bold' => $bold, 'link' => $link];
            $afterTerm = $term;
        }

        return implode('', array_map(static function (array $r) use ($markdown): string {
            if (! $markdown) {
                return $r['text'];
            }
            if ($r['link'] !== null) {
                return "[{$r['text']}]({$r['link']})";
            }

            return $r['bold'] ? "**{$r['text']}**" : $r['text'];
        }, $runs));
    }

    /** @return list<string> pieces of at most `$max` characters, broken at a sentence or a space */
    public static function chunks(string $text, int $max): array
    {
        $pieces = [];
        while (mb_strlen($text) > $max) {
            $cut = mb_strrpos(mb_substr($text, 0, $max), '. ');
            $cut = $cut === false || $cut < $max / 3 ? mb_strrpos(mb_substr($text, 0, $max), ' ') : $cut + 1;
            $cut = $cut === false ? $max : $cut;
            $pieces[] = trim(mb_substr($text, 0, $cut));
            $text = ltrim(mb_substr($text, $cut));
        }
        $pieces[] = $text;

        return array_values(array_filter($pieces, static fn (string $p): bool => $p !== ''));
    }

    /** @param  array<string, mixed>  $e */
    private function listFor(array $e): string
    {
        // M243: a list is shared only by questions that agree on which choice stands alone, since the marker is on the row.
        $signature = json_encode([$e['options'], $this->dialect === self::MERIDIAN ? $e['exclusive'] : null]);
        if (! isset($this->lists[$signature])) {
            $name = 'l_'.$e['key'];
            $this->lists[$signature] = $name;
            foreach ($e['options'] as $option) {
                [$value, $label] = $option;
                $this->choices[] = ['list_name' => $name, 'name' => $value, 'label' => $label, ...(isset($option[2]) && $this->dialect === self::MERIDIAN ? ['short_label' => $option[2]] : [])]
                    + ($this->dialect === self::MERIDIAN && $value === $e['exclusive'] ? ['#meridian' => 'meridian:exclusive'] : []);
            }
        }

        return $this->lists[$signature];
    }
}
