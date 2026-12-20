<?php

declare(strict_types=1);

namespace App\Services\Xlsform;

use App\Enums\FieldType;
use App\Services\Xlsform\Dto\TypeMapping;
use App\Support\Forms\AnswerLimits;

/**
 * The single source of truth for the FieldType ⇄ XLSForm `survey.type` mapping (Increment G7 /
 * docs/xlsform-interop-spec.md §3). Forward ({@see toXlsform}) drives export; reverse ({@see toFieldType})
 * drives import (Increment G7b). Kept deliberately free of any snapshot/DB knowledge so both the exporter
 * and the importer's pure parser can depend on it.
 *
 * The three multi-row lossy types — `matrix`, `likert_matrix`, `page_break` — get a base mapping here for
 * completeness, but their actual export expansion (one question per cell / per row / a group boundary) is
 * the exporter's job; the map only records that they are `exportOnly` and their round-trip `marker`.
 */
final class XlsformTypeMap
{
    /** Breadcrumbs written to the ignored `#meridian` survey column for own-export round-trip recovery. */
    public const MARKER_DURATION = 'meridian:duration';

    public const MARKER_LIKERT_MATRIX = 'meridian:likert_matrix';

    public const MARKER_MATRIX = 'meridian:matrix';

    public const MARKER_PAGE_BREAK = 'meridian:page_break';

    public const MARKER_HIDDEN = 'meridian:hidden';

    public const MARKER_EMAIL = 'meridian:email';

    public const MARKER_URL = 'meridian:url';

    public const MARKER_PHONE = 'meridian:phone';

    public const MARKER_CASCADING = 'meridian:cascading';

    /**
     * FieldType → the XLSForm representation (§3). Exhaustive `match` so every one of the 31 cases is
     * guaranteed a forward mapping (a new FieldType without an entry is a compile-visible omission).
     */
    public function toXlsform(FieldType $type): TypeMapping
    {
        return match ($type) {
            // Text
            FieldType::ShortText => new TypeMapping('text'),
            FieldType::LongText => new TypeMapping('text', appearance: 'multiline'),
            FieldType::Email => new TypeMapping('text', marker: self::MARKER_EMAIL),
            FieldType::Phone => new TypeMapping('text', appearance: 'numbers', marker: self::MARKER_PHONE),
            FieldType::Url => new TypeMapping('text', marker: self::MARKER_URL),

            // Numeric
            FieldType::Integer => new TypeMapping('integer'),
            FieldType::Decimal => new TypeMapping('decimal'),
            FieldType::Calculated => new TypeMapping('calculate'),

            // Date/Time
            FieldType::Date => new TypeMapping('date'),
            FieldType::Time => new TypeMapping('time'),
            FieldType::Datetime => new TypeMapping('dateTime'),
            FieldType::Duration => new TypeMapping('decimal', marker: self::MARKER_DURATION, exportOnly: true),

            // Choice
            FieldType::SingleSelect => new TypeMapping('select_one'),
            FieldType::MultiSelect => new TypeMapping('select_multiple'),
            FieldType::Dropdown => new TypeMapping('select_one', appearance: 'minimal'),
            FieldType::YesNo => new TypeMapping('select_one'),
            FieldType::CascadingSelect => new TypeMapping('select_one'),

            // Likert
            FieldType::LikertScale => new TypeMapping('select_one'),
            FieldType::LikertMatrix => new TypeMapping('select_one', marker: self::MARKER_LIKERT_MATRIX, exportOnly: true),

            // Geographic
            FieldType::Geopoint => new TypeMapping('geopoint'),
            FieldType::Geotrace => new TypeMapping('geotrace'),
            FieldType::Geoshape => new TypeMapping('geoshape'),

            // Media
            FieldType::FileUpload => new TypeMapping('file'),
            FieldType::ImageCapture => new TypeMapping('image'),
            FieldType::AudioCapture => new TypeMapping('audio'),
            FieldType::VideoCapture => new TypeMapping('video'),
            FieldType::Signature => new TypeMapping('image', appearance: 'signature'),

            // Structural
            FieldType::Note => new TypeMapping('note'),
            FieldType::PageBreak => new TypeMapping('note', marker: self::MARKER_PAGE_BREAK, exportOnly: true),
            FieldType::Hidden => new TypeMapping('text', appearance: 'hidden', marker: self::MARKER_HIDDEN),
            FieldType::Matrix => new TypeMapping('select_one', marker: self::MARKER_MATRIX, exportOnly: true),
        };
    }

    /**
     * XLSForm `survey.type` token (+ appearance + our marker) → FieldType, or null when the token has no
     * mapping (the parser turns the first null into `xlsform_unsupported_field_type`). `cascading_select`
     * is NOT resolved here — a `select_one` with a non-empty `choice_filter` is upgraded to cascading by the
     * parser (Increment G7b), which owns the choices/choice_filter context this map deliberately does not.
     *
     * Conservative, per §3: `select_one` is never auto-inferred as `yes_no`; `text` never re-infers
     * `email`/`url` (unless our own export marker says so); `duration`/`matrix`/`likert_matrix` are never
     * reconstructed even from their own marker (only `page_break` is).
     */
    public function toFieldType(string $type, ?string $appearance = null, ?string $marker = null): ?FieldType
    {
        $marker = $marker !== null ? trim($marker) : null;

        // Own-export markers we honour on import. page_break is restored (§3); duration/matrix/likert_matrix
        // are intentionally NOT (they downgrade to their flattened base representation).
        $fromMarker = match ($marker) {
            self::MARKER_PAGE_BREAK => FieldType::PageBreak,
            self::MARKER_EMAIL => FieldType::Email,
            self::MARKER_URL => FieldType::Url,
            self::MARKER_PHONE => FieldType::Phone,
            self::MARKER_HIDDEN => FieldType::Hidden,
            default => null,
        };
        if ($fromMarker !== null) {
            return $fromMarker;
        }

        // M296 (`R-2133ab3c`): an ODK appearance is space-separated TOKENS (`minimal autocomplete`), so each
        // type is picked by a token the cell holds, never by the whole cell. Matching the whole cell made a
        // `minimal autocomplete` dropdown a Single choice. The text arm's order is the precedence.
        $tokens = self::appearanceTokens($appearance);
        // XLSForm select types carry the list_name inline ("select_one yn"); keep only the leading token.
        $token = strtolower(trim(explode(' ', trim($type))[0]));

        return match ($token) {
            'text' => match (true) {
                in_array('multiline', $tokens, true) => FieldType::LongText,
                in_array('numbers', $tokens, true) => FieldType::Phone,
                in_array('hidden', $tokens, true) => FieldType::Hidden,
                default => FieldType::ShortText,
            },
            'integer' => FieldType::Integer,
            'decimal' => FieldType::Decimal,
            'calculate' => FieldType::Calculated,
            'date' => FieldType::Date,
            'time' => FieldType::Time,
            'datetime' => FieldType::Datetime,
            'select_one', 'select one' => in_array('minimal', $tokens, true) ? FieldType::Dropdown : FieldType::SingleSelect,
            'select_multiple', 'select multiple' => FieldType::MultiSelect,
            'geopoint' => FieldType::Geopoint,
            'geotrace' => FieldType::Geotrace,
            'geoshape' => FieldType::Geoshape,
            'file' => FieldType::FileUpload,
            'image' => in_array('signature', $tokens, true) ? FieldType::Signature : FieldType::ImageCapture,
            'audio' => FieldType::AudioCapture,
            'video' => FieldType::VideoCapture,
            'note' => FieldType::Note,
            default => null,
        };
    }

    /**
     * An appearance cell's tokens, lower-cased: ODK separates appearances with whitespace (M296, `R-2133ab3c`).
     * A token is a whole run of non-space characters, so `minimalist` is not `minimal` and neither is the
     * `'minimal')` inside a `search(...)` call.
     *
     * @return list<string>
     */
    public static function appearanceTokens(?string $appearance): array
    {
        if ($appearance === null) {
            return [];
        }

        $parts = preg_split('/\s+/u', mb_strtolower(trim($appearance)), -1, PREG_SPLIT_NO_EMPTY);

        return is_array($parts) ? array_values($parts) : [];
    }

    /**
     * The author's appearance less every token of the one the type mapping forced, or null when nothing is left
     * (M296, `R-2133ab3c`): a `minimal autocomplete` Dropdown keeps `autocomplete`, and its export puts
     * `minimal` back in front. What is left is kept as written, its own spacing included, because the rest of a
     * cell can be an ODK `search(...)` call whose arguments are the author's.
     */
    public static function appearanceWithout(string $appearance, ?string $forced): ?string
    {
        $kept = $appearance;

        foreach (self::appearanceTokens($forced) as $token) {
            $kept = (string) preg_replace('/(?:^|\s+)'.preg_quote($token, '/').'(?=\s|$)/iu', '', $kept);
        }

        $kept = trim($kept);

        return $kept === '' ? null : $kept;
    }

    /**
     * The appearance an export writes (M296, `R-2133ab3c`): the one the type mapping forces, then the stored one
     * less any token already written. A forced appearance used to replace the stored value outright, so a
     * Dropdown's `autocomplete` was lost; a Dropdown imported before M296 stored its whole cell, `minimal`
     * included, so the forced token is never written twice. With nothing forced, the stored value goes out as is.
     */
    public static function appearanceWith(?string $forced, ?string $stored): string
    {
        $stored = $stored !== null && trim($stored) !== '' ? $stored : null;

        if ($forced === null) {
            return $stored ?? '';
        }

        $rest = $stored !== null ? self::appearanceWithout($stored, $forced) : null;

        return $rest === null ? $forced : $forced.' '.$rest;
    }

    /**
     * Whether a FieldType can be produced by import. The two object-valued grids have no reliable native
     * XLSForm equivalent, so they are export-only (§3) — a `#meridian` marker claiming one is downgraded to
     * its flattened `select_one` children plus a warning by the parser.
     */
    public function isImportable(FieldType $type): bool
    {
        return $type !== FieldType::Matrix && $type !== FieldType::LikertMatrix;
    }

    /**
     * M243 (`R-1da063f4`): a choice that must stand alone, written to the `#meridian` column of the choices sheet.
     */
    public const MARKER_EXCLUSIVE = 'meridian:exclusive';

    /**
     * M243 (`R-1da063f4`): a question's answer limits as `#meridian` tokens, `meridian:max_words=1500` and the like,
     * written after the row's type marker, space-separated, only for a type that takes them. XLSForm has no column for a
     * word or choice limit, and an ODK `constraint` would not round-trip: this product's own import refuses `regex` and
     * `count-selected` at publish (`xlsform-import-odk-functions`). Read back by {@see answerLimitsFrom()}.
     *
     * @param  array<string, mixed>  $config
     * @return list<string>
     */
    public function answerLimitTokens(FieldType $type, array $config): array
    {
        $tokens = [];
        foreach (self::limitKeys($type) as $key) {
            $value = AnswerLimits::bound($config, $key);
            if ($value !== null) {
                $tokens[] = "meridian:{$key}={$value}";
            }
        }

        return $tokens;
    }

    /**
     * A `#meridian` cell split into its type marker (the one token with no `=`, as every marker before M243 was the
     * whole cell) and the answer limits it carries for `$type`. A limit that is not a whole number of at least 1, or one
     * the type does not take, is left out and named in `$warnings`. With no type yet (`null`) only the marker is read.
     *
     * @param  list<string>  $warnings
     * @return array{0: ?string, 1: array<string, int>}
     */
    public function answerLimitsFrom(?string $cell, ?FieldType $type, int $rowNumber, array &$warnings): array
    {
        $marker = null;
        $limits = [];
        foreach (preg_split('/[ ]+/', trim((string) $cell)) ?: [] as $token) {
            if ($token === '') {
                continue;
            }
            if (! str_contains($token, '=')) {
                $marker ??= $token;

                continue;
            }
            if ($type === null) {
                continue;
            }
            [$name, $value] = explode('=', (string) preg_replace('/^meridian:/', '', $token), 2);
            $whole = AnswerLimits::bound([$name => $value], $name);
            if (! str_starts_with($token, 'meridian:') || ! in_array($name, self::limitKeys($type), true) || $whole === null) {
                $warnings[] = "Row {$rowNumber}: the setting “{$token}” was left out. It is not a limit this question takes, or not a whole number.";

                continue;
            }
            $limits[$name] = $whole;
        }

        return [$marker, $limits];
    }

    /** @return list<string> the answer-limit keys a type takes */
    private static function limitKeys(FieldType $type): array
    {
        return match (true) {
            $type->takesWordLimits() => [AnswerLimits::MIN_WORDS, AnswerLimits::MAX_WORDS],
            $type->takesChoiceLimits() => [AnswerLimits::MIN_CHOICES, AnswerLimits::MAX_CHOICES],
            default => [],
        };
    }
}
