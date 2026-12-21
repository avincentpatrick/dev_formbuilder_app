<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AfterSubmit;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormSection;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Forms\FormService;
use App\Services\Forms\PublishService;
use App\Services\Xlsform\XlsformImporter;
use App\Services\Xlsform\XlsformWorkbookWriter;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\Nhete\NhetePlan;
use Tests\Support\Nhete\NheteWorkbook;

/**
 * M239 (`nhete-browser-walk`) — the NHETE pre-work module, published as a stepped guest form at `/f/nhete`, for
 * `tests/e2e/nhete-walk.spec.ts`.
 *
 * ⛔ ITS OWN SEEDER, NEVER A BLOCK INSIDE {@see E2eSeeder}. That seeder runs ten times in every Pest suite
 * (`AuthScanFixturesTest` five, `E2eSeederIdempotencyTest` five), and the second pins the number of published forms; an
 * 808-question import would slow every one of those runs and move that count. CI's E2E job runs this straight after it,
 * in the same step, and nothing else does.
 *
 * Built by the importer from the Meridian-dialect workbook (`NheteWorkbook`), the route `M237` measured publishing.
 * One section per screen, stepped (`single_page_mode` off), so the guest app shows one screen per page, as the module
 * was designed; save-and-resume on, so the walk can leave and come back.
 *
 * Needs `E2eSeeder`'s tenant and owner, and refuses rather than inventing them. Skips when a form already holds the
 * slug, so a re-seed is a no-op. Not by title, as that seeder's blocks are: the import renames the form to the
 * workbook's `form_title`.
 */
final class NheteE2eSeeder extends Seeder
{
    public const SLUG = 'nhete';

    private const OWNER_EMAIL = 'demo@meridian.test';

    public function run(): void
    {
        if (app()->environment('production')) {
            return;
        }

        $tenant = Tenant::query()->where('slug', 'acme')->first()
            ?? throw new RuntimeException('NheteE2eSeeder needs the acme tenant: run E2eSeeder first.');
        $owner = $this->owner();

        $plan = new NhetePlan;
        $sheets = (new NheteWorkbook($plan, NheteWorkbook::MERIDIAN))->sheets();
        $stub = tempnam(sys_get_temp_dir(), 'nhete-seed');
        if ($stub === false) {
            throw new RuntimeException('NheteE2eSeeder could not create a temporary file.');
        }
        $path = $stub.'.xlsx';
        rename($stub, $path);

        try {
            file_put_contents($path, app(XlsformWorkbookWriter::class)->writeToString($sheets));
            $workbook = new UploadedFile($path, 'nhete.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', null, true);

            DB::transaction(function () use ($tenant, $owner, $workbook, $plan): void {
                TenantContext::applyLocal((string) $tenant->id, $owner->id);
                app(PermissionRegistrar::class)->setPermissionsTeamId((string) $tenant->id);

                $existing = Form::withTrashed()->where('public_slug', self::SLUG)->first();
                if ($existing !== null) {
                    // M248 — a database seeded before "After submitting" existed converges on it, so a local walk on a
                    // long-lived dev database measures what CI's fresh one does. Nothing else of the form is touched.
                    if (! $existing->trashed() && $existing->after_submit !== AfterSubmit::Amend) {
                        $this->offerChangeUntilClose($existing, $owner);
                    }

                    return;
                }

                $form = app(FormService::class)->create($tenant, $owner, $plan->title());
                app(XlsformImporter::class)->import($form, $workbook, $owner);
                self::carryWhatXlsformCannot($form->refresh(), $plan);
                app(PublishService::class)->publish($form->refresh(), $owner);

                // The workbook says `default_language: English`; since M244 the import stores it as `en`
                // (`R-49262cca`), so the walk's axe scans read the locale the import set, not one set here.
                $form->update([
                    'public_slug' => self::SLUG,
                    'allow_guest_submissions' => true,
                    'save_and_resume' => true,
                    'single_page_mode' => false,
                ]);

                // M248 (`D232`, NHETE recommendation 6a): "Until the closing date, a person can come back on the same
                // device and change answers." So the form lets respondents change their answers, and it closes — a
                // month from the seed, through the real writers, so the walk measures what an author would set.
                $this->offerChangeUntilClose($form->refresh(), $owner);
            });
        } finally {
            @unlink($path);
        }
    }

    /**
     * M249 (`D233`): what the workbook cannot carry, set on the draft before it is published — each screen's progress
     * label (`xlsform-progress-label`) and each dropdown's placeholder (`xlsform-placeholder`). The chapters and the
     * short labels arrive through the import itself.
     */
    private static function carryWhatXlsformCannot(Form $form, NhetePlan $plan): void
    {
        $draft = (string) $form->draft_version_id;
        foreach ($plan->sections() as $section) {
            if (isset($section['progress_label'])) {
                FormSection::query()->where('form_version_id', $draft)->where('key', $section['key'])->update(['progress_label' => $section['progress_label']]);
            }
        }

        $byPlaceholder = [];
        foreach ($plan->elements() as $element) {
            if ($element['type'] === 'dropdown' && is_string($element['placeholder'])) {
                $byPlaceholder[$element['placeholder']][] = $element['key'];
            }
        }
        foreach ($byPlaceholder as $placeholder => $keys) {
            FormField::query()->where('form_version_id', $draft)->whereIn('key', $keys)->update(['placeholder' => $placeholder]);
        }
    }

    /**
     * M248 (`D232`): respondents may change their answers until the form closes, and it closes a month out — through the
     * real writers, as an author would set it.
     */
    private function offerChangeUntilClose(Form $form, User $owner): void
    {
        app(FormService::class)->setAfterSubmit($form, AfterSubmit::Amend, $owner);
        app(FormService::class)->setSchedule($form->refresh(), null, CarbonImmutable::now()->addMonth(), 'Asia/Manila', null, $owner);
    }

    /**
     * E2eSeeder's owner. The auth connection sees every user, which is how that seeder resolves them; the default
     * connection sees only what RLS lets the current context see, which is how a Pest case that has entered the
     * tenant as the owner hands it over (its user sits in an uncommitted transaction the auth connection cannot see).
     */
    private function owner(): User
    {
        $owner = User::on('pgsql_auth')->where('email', self::OWNER_EMAIL)->first();
        if ($owner !== null) {
            $owner->setConnection((string) config('database.default'));

            return $owner;
        }

        return User::query()->where('email', self::OWNER_EMAIL)->first()
            ?? throw new RuntimeException('NheteE2eSeeder needs '.self::OWNER_EMAIL.': run E2eSeeder first.');
    }
}
