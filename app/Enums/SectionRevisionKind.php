<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What one entry in a section's history records (M281, `R-ed3b1699`; data-dictionary §45).
 *
 * - `edited` — settings saved through the builder's ordinary save; each changed setting with its value before and after.
 * - `put_back` — the same, saved by **Put back** (`D167`), naming the entry it put back.
 *
 * Both can be put back. A section has no type to change, and its moves are not recorded.
 *
 * `form_section_revisions_kind_check` is generated from {@see self::values()}.
 */
enum SectionRevisionKind: string
{
    case Edited = 'edited';
    case PutBack = 'put_back';

    /**
     * Every stored value, in declaration order — the source of `form_section_revisions_kind_check`.
     *
     * @return list<string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
