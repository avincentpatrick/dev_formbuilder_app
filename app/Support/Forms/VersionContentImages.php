<?php

declare(strict_types=1);

namespace App\Support\Forms;

use App\Enums\AttachmentKind;
use App\Models\Attachment;
use App\Models\FormVersion;
use Illuminate\Support\Str;

/**
 * The note images a published form version shows, for a client of the signed-in API (M297, `R-0924ab3b`).
 *
 * An image counts when a note in the version's frozen snapshot holds an image block naming it — at the top level of
 * its content or (M245) inside a details block — and the attachment is still the form's own `form_content_image`,
 * not deleted, past its virus check. The sync manifest lists exactly these as `media_refs`, and
 * `FormVersionContentImageController` serves exactly these, so the list never names an address that refuses.
 *
 * ⚠️ The guest route keeps its own SQL test (`GuestContentImageController::SHOWN_BY_VERSION`). The two read one
 * rule; this one walks the snapshot in PHP because the manifest needs every (note, image) pair, not one yes or no.
 */
final class VersionContentImages
{
    /**
     * Each note's images, in the snapshot's field order: one entry per note and image, however often the note
     * repeats the image.
     *
     * @return list<array{field_key: string, attachment: Attachment}>
     */
    public static function servable(FormVersion $version): array
    {
        $pairs = self::shownBy($version);
        if ($pairs === []) {
            return [];
        }

        $attachments = Attachment::query()
            ->whereIn('id', array_values(array_unique(array_column($pairs, 'attachment_id'))))
            ->where('kind', AttachmentKind::FormContentImage)
            ->where('attachable_type', 'form')
            ->where('attachable_id', $version->form_id)
            ->get()
            ->filter(static fn (Attachment $a): bool => $a->virus_scan_status->servable())
            ->keyBy(static fn (Attachment $a): string => strtolower((string) $a->id));

        $refs = [];
        foreach ($pairs as $pair) {
            $attachment = $attachments->get($pair['attachment_id']);
            if ($attachment instanceof Attachment) {
                $refs[] = ['field_key' => $pair['field_key'], 'attachment' => $attachment];
            }
        }

        return $refs;
    }

    /** The one image `$id` names, when the version shows it and it may be served; null otherwise. */
    public static function find(FormVersion $version, string $id): ?Attachment
    {
        if (! Str::isUuid($id)) {
            return null;
        }

        foreach (self::servable($version) as $ref) {
            if (strtolower((string) $ref['attachment']->id) === strtolower($id)) {
                return $ref['attachment'];
            }
        }

        return null;
    }

    /**
     * Every (note, image id) the snapshot names, lowercased and uuid-shaped, each pair once.
     *
     * @return list<array{field_key: string, attachment_id: string}>
     */
    private static function shownBy(FormVersion $version): array
    {
        // Read untyped, as `FormVersion::schemaWithoutListOptions()` does: a draft's snapshot is not written yet, and the route
        // can be asked for a draft's image.
        $snapshot = $version->getAttribute('schema_snapshot');
        $fields = is_array($snapshot) ? ($snapshot['fields'] ?? null) : null;
        if (! is_array($fields)) {
            return [];
        }

        $pairs = [];
        foreach ($fields as $field) {
            if (! is_array($field) || ($field['field_type'] ?? null) !== 'note' || ! is_string($field['key'] ?? null)) {
                continue;
            }
            $content = $field['config']['content'] ?? null;
            if (! is_array($content)) {
                continue;
            }
            foreach (self::imageIdsIn($content) as $id) {
                $pair = ['field_key' => $field['key'], 'attachment_id' => $id];
                if (! in_array($pair, $pairs, true)) {
                    $pairs[] = $pair;
                }
            }
        }

        return $pairs;
    }

    /**
     * @param  array<mixed>  $blocks
     * @return list<string>
     */
    private static function imageIdsIn(array $blocks, bool $nested = false): array
    {
        $ids = [];
        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }
            $type = $block['type'] ?? null;
            $id = $block['attachment_id'] ?? null;
            if ($type === 'image' && is_string($id) && Str::isUuid($id)) {
                $ids[] = strtolower($id);
            }
            // A details block holds blocks of its own, one level down (M245) — and only one.
            if ($type === 'details' && ! $nested && is_array($block['blocks'] ?? null)) {
                array_push($ids, ...self::imageIdsIn($block['blocks'], true));
            }
        }

        return $ids;
    }
}
