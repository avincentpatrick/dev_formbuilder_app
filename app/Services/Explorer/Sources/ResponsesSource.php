<?php

declare(strict_types=1);

namespace App\Services\Explorer\Sources;

use App\Enums\SubmissionSource;
use App\Enums\SubmissionStatus;
use App\Models\Form;
use App\Models\Submission;
use App\Models\User;
use App\Services\Authorization\ResourceGrantResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Every response across the forms a reader can reach (ADR-0025 §D5).
 *
 * The explorer's widest source and the one `/analytics` already reads, so it keeps that page's two rules:
 * ADR-0011 §D2's countable predicate — not a draft, not deleted — through the same model scope, and the
 * same form reach. What it adds is that any of its fields can be a group-by, a second group-by or a filter.
 *
 * Two of its fields belong to the response's FORM — its area and its folder (`M301`) — and reach it through one
 * derived table, `response_form`, left-joined on the form id: one row per form, so a response is never counted
 * twice. The area is `/analytics`' scope-node axis with that axis's rule (ADR-0011 §D6): a node that is
 * inactive, or under an inactive branch, does not match, so its forms' responses group with the unassigned
 * ones rather than under a node nobody can open. The rule is {@see ResourceGrantResolver::reachableNodeIdsQuery()},
 * called, not copied.
 */
final class ResponsesSource extends AbstractExplorerSource
{
    public function __construct(
        private readonly ExplorerFormReach $reach,
        private readonly ResourceGrantResolver $grants,
    ) {}

    public function key(): string
    {
        return 'responses';
    }

    public function label(): string
    {
        return 'Responses';
    }

    public function description(): string
    {
        return 'Every response to every form you can open: which form, how it arrived, where it is in review.';
    }

    public function rowNoun(): string
    {
        return 'responses';
    }

    public function allows(User $user): bool
    {
        return true;
    }

    public function rangeField(): string
    {
        return 'submitted_at';
    }

    public function fields(User $user, ?Form $form): array
    {
        return [
            $this->category('form', 'Form', 'submissions.form_id', 'Response', lookup: 'forms'),
            $this->category('area', 'Area', 'response_form.scope_node_id', 'Response', lookup: 'scope_nodes'),
            $this->category('folder', 'Folder', 'response_form.folder_id', 'Response', lookup: 'folders'),
            // A draft is not a response yet: the countable predicate below never returns one.
            $this->enumField('status', 'Status', 'submissions.status', SubmissionStatus::class, 'Response', [SubmissionStatus::Draft]),
            $this->enumField('source', 'Channel', 'submissions.source', SubmissionSource::class, 'Response'),
            $this->category('locale', 'Language', 'submissions.locale', 'Response'),
            $this->category('reviewed_by', 'Reviewed by', 'submissions.validated_by', 'Response', lookup: 'users'),
            $this->time('submitted_at', 'Submitted', 'submissions.submitted_at', 'Dates'),
            $this->time('reviewed_at', 'Reviewed', 'submissions.validated_at', 'Dates'),
            $this->number('completeness', 'Completeness (%)', 'submissions.completeness_percent', 'Numbers'),
        ];
    }

    public function query(User $user, ?Form $form): Builder
    {
        // `DB::table`, not the model: a deleted form's responses are still counted (the Form field names it),
        // so its area and folder must still be read. Row-level security keeps the table to this tenant.
        $forms = DB::table('forms')
            ->select('forms.id', 'forms.folder_id')
            ->selectSub(
                DB::table('scope_nodes')->select('scope_nodes.id')
                    ->whereColumn('scope_nodes.id', 'forms.scope_node_id')
                    ->whereIn('scope_nodes.id', $this->grants->reachableNodeIdsQuery()),
                'scope_node_id',
            );

        $query = Submission::query()->countable()
            ->leftJoinSub($forms, 'response_form', 'response_form.id', '=', 'submissions.form_id');

        if (! $this->reach->orgWide($user)) {
            $query->whereIn('submissions.form_id', $this->reach->formIds($user));
        }

        return $query->toBase();
    }
}
