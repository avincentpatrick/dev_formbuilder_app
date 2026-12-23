<?php

declare(strict_types=1);

namespace App\Http\Resources\Api\V1;

use App\Models\FormVersion;
use App\Support\Forms\VersionContentImages;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

/**
 * The offline sync manifest for a pinned form version (Increment G8b, docs/offline-first-sync-design.md §2):
 * the renderable, id-free schema snapshot + its checksum, which a device caches before collecting offline.
 * `choice_lists` is emitted empty so the contract shape is stable: choice lists are inline in each field's `config`
 * (the snapshot carries them). `media_refs` lists the note images the version shows (M297, `R-0924ab3b`), each with
 * the signed-in address the same token reads it from.
 *
 * @mixin FormVersion
 */
final class SyncManifestResource extends ApiResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'form_version_id' => $this->id,
            'checksum' => $this->checksum,
            'schema_snapshot' => $this->jsonObject($this->schema_snapshot),
            'choice_lists' => $this->jsonObject([]),
            'media_refs' => $this->mediaRefs(),
            'manifest_generated_at' => $this->iso(Carbon::now()),
        ];
    }

    /**
     * Static, form-level media: each note image the version shows, once per note, with the note's key, the
     * signed-in address of the image, and its sha256 (null when none was recorded at upload).
     *
     * @return list<array{field_key: string, url: string, checksum: string|null}>
     */
    private function mediaRefs(): array
    {
        return array_map(fn (array $ref): array => [
            'field_key' => $ref['field_key'],
            'url' => route('api.v1.forms.versions.content-images.show', [
                'form' => $this->form_id,
                'version' => $this->id,
                'image' => $ref['attachment']->id,
            ]),
            'checksum' => $ref['attachment']->checksum_sha256,
        ], VersionContentImages::servable($this->resource));
    }
}
