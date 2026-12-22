<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\SectionRevisionKind;
use App\Models\Concerns\BelongsToTenant;
use App\Models\Concerns\HasUuidv7;
use App\Models\Concerns\TenantScoped;
use App\Services\Forms\SectionRevisionRecorder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One entry in a section's history (M281, `R-ed3b1699`; data-dictionary §45). Strictly tenant-scoped and append-only:
 * written by {@see SectionRevisionRecorder} inside the builder's own transaction, never edited.
 *
 * @property string $id
 * @property string $tenant_id
 * @property string $form_id
 * @property string $form_version_id the draft it was made in
 * @property string $lineage_id the section's identity across versions and renames (`form_sections.lineage_id`)
 * @property string $section_key the key at the time
 * @property SectionRevisionKind $kind
 * @property list<array{setting: string, before: mixed, after: mixed}> $changes
 * @property string|null $put_back_of the entry a Put back put back
 * @property string|null $user_id NULL once the member's account is gone
 * @property Carbon $created_at
 */
class FormSectionRevision extends Model implements TenantScoped
{
    use BelongsToTenant;
    use HasUuidv7;

    public const UPDATED_AT = null;

    /**
     * Nothing is mass-assignable: every row is written by the recorder with `forceFill()`, from the database's own before
     * and after — never from a request payload.
     *
     * @var list<string>
     */
    protected $fillable = [];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => SectionRevisionKind::class,
            'changes' => 'array',
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
