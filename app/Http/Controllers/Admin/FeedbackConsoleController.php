<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Enums\FeedbackSource;
use App\Enums\FeedbackStatus;
use App\Enums\FeedbackType;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Admin\SuperAdminService;
use App\Services\Feedback\FeedbackConsolePresenter;
use App\Services\Feedback\FeedbackLifecycle;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The platform support console for in-app feedback (Increment I7a) — PRD Feature #11's "dedicated internal
 * view … with a simple status lifecycle (New → Reviewed → Resolved)" — as built New · Ongoing · Resolved · Declined (M175),
 * with a tester's Confirmed and a thread since M179 — and RBAC §9's `feedback_reports` review queue. Central host only, behind `superadmin` + `superadmin.mfa`.
 *
 * ⚠️ **THE ROUTE PARAMETER IS A RAW UUID, NOT A BOUND MODEL, AND THAT IS LOAD-BEARING.** Route-model
 * binding would resolve `FeedbackReport` on the app connection, which on the central host carries NO
 * tenant context — so the strict RLS policy matches nothing and EVERY id 404s, including valid ones. The
 * lookup has to go through {@see SuperAdminService::findFeedback()}'s elevated read. Any future console
 * route over an RLS-protected table inherits this constraint; the `tenants` routes get away with binding
 * only because that table is central and RLS-exempt.
 */
final class FeedbackConsoleController extends Controller
{
    public function __construct(
        private readonly FeedbackConsolePresenter $presenter,
        private readonly SuperAdminService $superAdmin,
    ) {}

    public function index(Request $request): Response
    {
        $status = $request->query('status');
        $tenantId = $request->query('tenant_id');
        $type = $request->query('type');
        $source = $request->query('source');
        $page = (int) $request->query('page', '1');

        return Inertia::render('admin/Feedback', $this->presenter->index([
            'status' => is_string($status) && $status !== '' ? $status : null,
            'tenant_id' => is_string($tenantId) && $tenantId !== '' ? $tenantId : null,
            // Only a kind the enum knows — anything else reads as no filter rather than as an empty queue.
            'type' => is_string($type) ? FeedbackType::tryFrom($type)?->value : null,
            // M265 (`R-08513868`): where a report came from — the Feedback button or a relayed comment — read like the kind.
            'source' => is_string($source) ? FeedbackSource::tryFrom($source)?->value : null,
        ], max(1, $page)));
    }

    /** Move one report through the lifecycle. The legality of the verb is the service's guard, not this one's. */
    public function update(Request $request, string $feedback): RedirectResponse
    {
        $validated = $request->validate([
            'status' => ['required', Rule::enum(FeedbackStatus::class)],
            // M175 (`R-9bfd832e`): the reply to the reporter, sent with a Resolved or Declined status.
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $report = $this->superAdmin->findFeedback($feedback);
        abort_if($report === null, 404);

        /** @var User $actor */
        $actor = $request->user();

        $note = $validated['note'] ?? null;

        $this->superAdmin->transitionFeedback(
            $report,
            FeedbackStatus::from((string) $validated['status']),
            $actor,
            is_string($note) ? $note : null,
        );

        return back()->with('toast', ['type' => 'success', 'message' => 'Feedback updated']);
    }

    /**
     * Reply in a report's thread, as the support team (M179, `R-129c44c3`, `D151`) — moves nothing; tells the
     * reporter and everyone who wrote in the thread. See {@see SuperAdminService::replyToFeedback()}.
     */
    public function reply(Request $request, string $feedback): RedirectResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:'.FeedbackLifecycle::BODY_MAX],
        ]);

        $report = $this->superAdmin->findFeedback($feedback);
        abort_if($report === null, 404);

        /** @var User $actor */
        $actor = $request->user();

        $this->superAdmin->replyToFeedback($report, $actor, (string) $validated['body']);

        return back()->with('toast', ['type' => 'success', 'message' => 'Reply sent']);
    }

    /** Stream a report's screenshot — see {@see SuperAdminService::feedbackScreenshot()} for why no bypass. */
    public function screenshot(string $feedback): StreamedResponse
    {
        $report = $this->superAdmin->findFeedback($feedback);
        abort_if($report === null, 404);

        $attachment = $this->superAdmin->feedbackScreenshot($report);

        abort_if($attachment === null, 404);
        abort_unless($attachment->virus_scan_status->servable(), 409, 'This file is not yet available.');

        return Storage::disk($attachment->disk)->response(
            $attachment->path,
            $attachment->original_filename,
            ['Content-Type' => $attachment->mime_type ?? 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff'],
            'inline',
        );
    }
}
