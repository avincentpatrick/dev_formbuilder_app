<?php

declare(strict_types=1);

namespace App\Enums;

use App\Rules\PickableFieldType;

/**
 * The 31-value field-type catalog across 8 categories (data-dictionary FieldType catalog, carried
 * forward from legacy's 8-category `input_types` lookup, expressed as code with no lookup table).
 * Backs `form_fields.field_type` and `field_library.field_type`.
 *
 * `matrix` is a generic grid whose columns each take a type and choices of their own (`MatrixColumns`) and is
 * deliberately distinct from `likert_matrix` (a score-only Likert grid). Advanced types (geo*, *_capture, signature,
 * cascading_select, *matrix) carry the builder's "Adv" badge: each has its own settings tab, more technical than most.
 */
enum FieldType: string
{
    // Text
    case ShortText = 'short_text';
    case LongText = 'long_text';
    case Email = 'email';
    case Phone = 'phone';
    case Url = 'url';

    // Numeric
    case Integer = 'integer';
    case Decimal = 'decimal';
    case Calculated = 'calculated';

    // Date/Time
    case Date = 'date';
    case Time = 'time';
    case Datetime = 'datetime';
    case Duration = 'duration';

    // Choice
    case SingleSelect = 'single_select';
    case MultiSelect = 'multi_select';
    case Dropdown = 'dropdown';
    case YesNo = 'yes_no';
    case CascadingSelect = 'cascading_select';

    // Likert
    case LikertScale = 'likert_scale';
    case LikertMatrix = 'likert_matrix';

    // Geographic
    case Geopoint = 'geopoint';
    case Geotrace = 'geotrace';
    case Geoshape = 'geoshape';

    // Media
    case FileUpload = 'file_upload';
    case ImageCapture = 'image_capture';
    case AudioCapture = 'audio_capture';
    case VideoCapture = 'video_capture';
    case Signature = 'signature';

    // Structural
    case Note = 'note';
    case PageBreak = 'page_break';
    case Hidden = 'hidden';
    case Matrix = 'matrix';

    /** The category this field type belongs to (drives the builder palette grouping). */
    public function category(): FieldCategory
    {
        return match ($this) {
            self::ShortText, self::LongText, self::Email, self::Phone, self::Url => FieldCategory::Text,
            self::Integer, self::Decimal, self::Calculated => FieldCategory::Numeric,
            self::Date, self::Time, self::Datetime, self::Duration => FieldCategory::DateTime,
            self::SingleSelect, self::MultiSelect, self::Dropdown, self::YesNo, self::CascadingSelect => FieldCategory::Choice,
            self::LikertScale, self::LikertMatrix => FieldCategory::Likert,
            self::Geopoint, self::Geotrace, self::Geoshape => FieldCategory::Geographic,
            self::FileUpload, self::ImageCapture, self::AudioCapture, self::VideoCapture, self::Signature => FieldCategory::Media,
            self::Note, self::PageBreak, self::Hidden, self::Matrix => FieldCategory::Structural,
        };
    }

    /** Human label for the builder palette / config panel (single source for the frontend catalog). */
    public function label(): string
    {
        return match ($this) {
            self::ShortText => 'Short text',
            self::LongText => 'Long text',
            self::Email => 'Email',
            self::Phone => 'Phone',
            self::Url => 'URL',
            self::Integer => 'Whole number',
            self::Decimal => 'Decimal number',
            self::Calculated => 'Calculated',
            self::Date => 'Date',
            self::Time => 'Time',
            self::Datetime => 'Date & time',
            self::Duration => 'Duration',
            self::SingleSelect => 'Single choice',
            self::MultiSelect => 'Multiple choice',
            self::Dropdown => 'Dropdown',
            self::YesNo => 'Yes / No',
            self::CascadingSelect => 'Cascading select',
            self::LikertScale => 'Likert scale',
            self::LikertMatrix => 'Likert matrix',
            self::Geopoint => 'GPS point',
            self::Geotrace => 'GPS line',
            self::Geoshape => 'GPS area',
            self::FileUpload => 'File upload',
            self::ImageCapture => 'Photo',
            self::AudioCapture => 'Audio',
            self::VideoCapture => 'Video',
            self::Signature => 'Signature',
            self::Note => 'Note / label',
            self::PageBreak => 'Page break',
            self::Hidden => 'Hidden field',
            self::Matrix => 'Matrix (grid)',
        };
    }

    /**
     * The types the palette badges "Adv": each works like any other, and its own settings tab ({@see self::configEditor()})
     * is more technical than most. Until M187 (`R-96127b20`) this said they had only a baseline editor pending the form
     * engine — true in Phase 1, false since every one of them gained its editor.
     */
    public function isAdvanced(): bool
    {
        return match ($this) {
            self::Geopoint, self::Geotrace, self::Geoshape,
            self::FileUpload, self::ImageCapture, self::AudioCapture, self::VideoCapture, self::Signature,
            self::CascadingSelect, self::Matrix, self::LikertMatrix => true,
            default => false,
        };
    }

    /** Whether this type offers an author-defined option list (drives the Choices config editor). */
    public function hasOptions(): bool
    {
        return match ($this) {
            self::SingleSelect, self::MultiSelect, self::Dropdown, self::LikertScale => true,
            default => false,
        };
    }

    /**
     * M249 (`dropdown-placeholder`, `D233`): whether this type's choices may carry a short label — what its CLOSED box
     * shows while a choice is chosen. Only a dropdown has a closed box; a grid's single-choice column is one too, and the
     * grid's own editor offers it there.
     */
    public function takesShortLabels(): bool
    {
        return $this === self::Dropdown;
    }

    /**
     * The builder config editor this type needs beyond the shared Basics/Validation/Advanced tabs, or null
     * for none. `'choices'` is the plain option-list editor (all {@see hasOptions()} types); the others are
     * dedicated per-type editors. Single source the builder palette ships to the client so the config panel
     * never re-lists which type wires which editor. `matrix`/`likert_matrix` (Increment G4b) are the
     * object-valued grids and use their own row/column/cell editors; `geo` (Increment G5b2b) is the map
     * config editor (capture/accuracy + default centre/zoom) shared by all three geospatial types;
     * `media` (Increment G6) is the capture config editor (accepted types + size/count caps + capture
     * source) shared by all five media types; `prefill` (Increment H7) is where a `hidden` field's value
     * comes from, which is the only thing there is to configure about a field nobody fills in; `content`
     * (M129, `R-6dedc3a9`) is a note's headings, paragraphs, callouts, dividers and images.
     */
    public function configEditor(): ?string
    {
        return match ($this) {
            self::SingleSelect, self::MultiSelect, self::Dropdown, self::LikertScale => 'choices',
            self::CascadingSelect => 'cascading',
            self::Matrix => 'matrix',
            self::LikertMatrix => 'likert_matrix',
            self::Geopoint, self::Geotrace, self::Geoshape => 'geo',
            self::FileUpload, self::ImageCapture, self::AudioCapture, self::VideoCapture, self::Signature => 'media',
            self::Hidden => 'prefill',
            self::Note => 'content',
            default => null,
        };
    }

    /**
     * The two object-valued grid types (Increment G4b): `matrix` persists `{row:{col:cell}}` and
     * `likert_matrix` persists `{row:score}`. They are handled by the dedicated `processComposites` pass
     * (never routed through scalar coercion) and may not be referenced in expressions or nested in a
     * repeatable section (enforced at publish).
     */
    public function isComposite(): bool
    {
        return $this === self::Matrix || $this === self::LikertMatrix;
    }

    /**
     * The three geospatial types (Increment G5b1 / ADR-0006): `geopoint` → GeoJSON `Point`, `geotrace` →
     * `LineString`, `geoshape` → closed `Polygon`. Their answer is an object-valued GeoJSON envelope
     * (`{type, coordinates, accuracy?}`), so — like composites — they are handled by the dedicated
     * `processGeo` pass (never routed through scalar coercion, where PHP `isEmpty([])` diverges from TS
     * `isEmpty({})`) and may not be referenced in expressions or nested in a repeatable section.
     */
    public function isGeo(): bool
    {
        return $this === self::Geopoint || $this === self::Geotrace || $this === self::Geoshape;
    }

    /**
     * The five media-capture types (Increment G6): `file_upload` / `image_capture` / `audio_capture` /
     * `video_capture` / `signature`. Their answer is an object-valued list of attachment-reference
     * envelopes (`[{id, mime?, size?, …}]`), so — like composites and geo — they are handled by the
     * dedicated `coerceMedia`/`processMedia` passes (never routed through scalar coercion), the referenced
     * files live in the shared polymorphic `attachments` table, and they may not be nested in a
     * repeatable section (enforced at publish).
     */
    public function isMedia(): bool
    {
        return match ($this) {
            self::FileUpload, self::ImageCapture, self::AudioCapture, self::VideoCapture, self::Signature => true,
            default => false,
        };
    }

    /**
     * Whether an author may no longer PICK this type — from the palette, the "Add a question here" list, or as a
     * conversion target (M177, `R-0b7db001`, `R-22011569`, `D140`). Yes/No is a Single choice with the choices Yes and
     * No; a Duration has no control anyone can answer, and a duration is worked out by a calculation. Every existing
     * question of a retired type keeps working everywhere — no data is touched — and the builder's undo may still put
     * one back ({@see PickableFieldType}).
     *
     * ⛔ TOTAL, WITH NO `default` ARM, for the {@see self::variantGroup()} reason: retiring a type is a decision
     * (`D140`), so a thirty-second type must be placed here on purpose.
     */
    public function isRetired(): bool
    {
        return match ($this) {
            self::YesNo, self::Duration => true,
            self::ShortText, self::LongText, self::Email, self::Phone, self::Url,
            self::Integer, self::Decimal, self::Calculated,
            self::Date, self::Time, self::Datetime,
            self::SingleSelect, self::MultiSelect, self::Dropdown, self::CascadingSelect,
            self::LikertScale, self::LikertMatrix,
            self::Geopoint, self::Geotrace, self::Geoshape,
            self::FileUpload, self::ImageCapture, self::AudioCapture, self::VideoCapture, self::Signature,
            self::Note, self::PageBreak, self::Hidden, self::Matrix => false,
        };
    }

    /**
     * The palette group this type is one variant of, or null when the type is its own palette entry
     * (Increment M125, `R-a367bf9e`). Short and long text are one "Text"; whole and decimal numbers are one
     * "Number"; the Basics tab switches between them through the conversion routes.
     *
     * ⛔ TOTAL, WITH NO `default` ARM, deliberately: a thirty-second type must be placed here on purpose.
     * Grouping a type is a promise that it converts losslessly to and from its siblings, which
     * `FieldVariantGroupTest` checks for every member.
     */
    public function variantGroup(): ?FieldVariantGroup
    {
        return match ($this) {
            self::ShortText, self::LongText => FieldVariantGroup::Text,
            self::Integer, self::Decimal => FieldVariantGroup::Number,
            self::Email, self::Phone, self::Url, self::Calculated,
            self::Date, self::Time, self::Datetime, self::Duration,
            self::SingleSelect, self::MultiSelect, self::Dropdown, self::YesNo, self::CascadingSelect,
            self::LikertScale, self::LikertMatrix,
            self::Geopoint, self::Geotrace, self::Geoshape,
            self::FileUpload, self::ImageCapture, self::AudioCapture, self::VideoCapture, self::Signature,
            self::Note, self::PageBreak, self::Hidden, self::Matrix => null,
        };
    }

    /**
     * M243 (`R-1da063f4`): the largest word or choice limit an author may set. The save door holds it; a larger stored
     * value is still read as written. It sits here, beside the two questions below, so the save request reads it with no
     * new import (a `use` line would move every line the backlog cites in that file).
     */
    public const ANSWER_LIMIT_CEILING = 100000;

    /**
     * Whether a question of this type takes a word limit, `config.min_words`/`max_words` (M243, `R-1da063f4`). The one
     * list: both engines check only these types, the publish gate refuses the keys elsewhere, a type conversion drops
     * them, and the builder is sent the list (`word_limit_types`) rather than keeping a copy.
     */
    public function takesWordLimits(): bool
    {
        return $this === self::ShortText || $this === self::LongText;
    }

    /**
     * Whether a question of this type takes a choice limit, `config.min_choices`/`max_choices`, and "only answer"
     * choices, `config.options[].exclusive` (M243, `R-1da063f4`). Only a multi-select holds more than one choice. Sent to
     * the builder as `choice_limit_types`.
     */
    public function takesChoiceLimits(): bool
    {
        return $this === self::MultiSelect;
    }

    /**
     * Whether a question of this type shows a placeholder (M292, `R-bca8925f`): its control has an empty box to show it
     * in. `FieldInput` draws one only in its text, long-text, number and dropdown controls. A date, time or date-time is a
     * text control drawn as the browser's own date and time box, which shows no placeholder (measured in Chromium 149:
     * `:placeholder-shown` false), and a hidden field's box is a keyer's. Sent to the builder as `placeholder_types`;
     * the XLSForm export writes a placeholder only for these types, and the import drops one on any other.
     */
    public function takesPlaceholder(): bool
    {
        return match ($this) {
            self::ShortText, self::LongText, self::Email, self::Phone, self::Url,
            self::Integer, self::Decimal, self::Dropdown => true,
            default => false,
        };
    }
}
