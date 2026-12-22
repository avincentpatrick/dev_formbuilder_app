<?php

declare(strict_types=1);

namespace App\Services\Forms;

use App\Enums\FieldType;
use App\Exceptions\Forms\PublishValidationException;
use App\Models\Form;
use App\Models\FormField;
use App\Models\FormVersion;
use Illuminate\Support\Collection;

/**
 * The publish gate for a choice question that takes its choices from another form (M133, `R-5da4a30f` — Connect
 * project v1). Called from {@see StructuralValidationGate::collect()}, whose refusals it joins, so an author sees
 * every broken link beside every other structural fault in one publish attempt.
 *
 * ⚠️ IT IS ITS OWN CLASS, IN THE GATE'S OWN NAMESPACE, FOR A REASON OUTSIDE IT: `StructuralValidationGate.php` is
 * cited by line from the ledger, and a dependency there would cost a `use` line above every cited line. A class in
 * the same namespace needs none.
 *
 * What it refuses, each with its own code:
 *   - a link on a question that is not a single choice, multiple choice (M184) or dropdown (`linked_choices_wrong_type`);
 *   - a link naming no form or no question (`linked_choices_incomplete`);
 *   - typed choices beside a link (`linked_choices_with_typed_options`) — both engines check an answer against the
 *     snapshot's typed list whenever it is non-empty, so a mix would refuse every linked answer;
 *   - and whatever {@see LinkedChoiceService::refusal()} finds: the form itself, a missing source, a question the
 *     source does not share, or an owner who cannot read the source's responses.
 *
 * M184 (`R-596d6afd`): a Short text whose SUGGESTIONS come from another form passes the same two keys, refused as
 * `suggestions_invalid` in words about suggestions — the answer is free text either way, but a list that cannot serve
 * should be said at publish, not found empty by a respondent.
 *
 * M185 (`R-bb79aec0`, `D161`): a grid's rows, cells or a column's choices from another form pass the same two keys,
 * refused as `grid_source_invalid`, naming the part.
 *
 * M186 (`R-ed7f3127`): a filter — a cascade level's, or a list-fed choice question's — passes the same two keys for a
 * filter's purpose (a cascade the source chose to share counts), and its values must be comparable with the choices it
 * narrows ({@see LinkedChoiceService::filterProblem()}); refused as `choice_filter_invalid`, naming the level.
 *
 * M265 (`R-809a5a95`): a filter may name this same form — "only the barangays this form has no report for yet". Its
 * question is read from the version being published, built once per gate run, since a first publish has no published
 * version; one that may not narrow is refused in {@see SELF_NOT_ELIGIBLE_WORDS}, never sent to Data sharing.
 */
final class LinkedChoiceGate
{
    /**
     * M265: why this form's own question cannot narrow its choices. The exception words only the codes it knows and
     * prints any other reason as given, so the sentence lives here.
     */
    public const SELF_NOT_ELIGIBLE_WORDS = 'this form’s own question cannot narrow them — it is marked personal or sensitive, sits in a repeatable section, is not a cascading question, or is no longer on the form';

    public function __construct(private readonly LinkedChoiceService $links) {}

    /**
     * @param  Collection<int, FormField>  $fields
     * @return list<PublishValidationException>
     */
    public function collect(FormVersion $version, Collection $fields): array
    {
        $destination = null;
        $own = null;
        $violations = [];

        foreach ($fields as $field) {
            $config = $field->config;
            // M186 (`R-ed7f3127`): a filter that narrows a cascade level, or a list-fed choice question's choices.
            foreach (LinkedChoiceService::declaredFilters($field->field_type, $config) as $declared) {
                $destination ??= Form::query()->whereKey($version->form_id)->first();
                $problem = $this->filterProblem($field, (array) $config, $declared, $destination, $version, $own);
                if ($problem !== null) {
                    $violations[] = PublishValidationException::choiceFilterInvalid($field->key, $problem[0], $problem[1]);
                }
            }
            // M185 (`R-bb79aec0`, `D161`): a grid's rows, cells or a column's choices from another form. The materializer has
            // already copied a servable list in, so only completeness and consent are judged here — never "typed choices beside
            // a link" ({@see codeFor()}): the copy is exactly what sits beside it.
            if ($field->field_type === FieldType::Matrix || $field->field_type === FieldType::LikertMatrix) {
                $grid = (array) $config;
                foreach (GridSources::slots($field->field_type, $grid) as $slot) {
                    $view = GridSources::view($grid, $slot);
                    if (! LinkedChoiceService::declaresLink($view)) {
                        continue;
                    }
                    $link = LinkedChoiceService::linkOf($view);
                    $destination ??= Form::query()->whereKey($version->form_id)->first();
                    $code = match (true) {
                        $link === null => 'linked_choices_incomplete',
                        $destination === null => 'linked_choices_source_missing',
                        default => $this->links->refusal($destination, $link),
                    };
                    if ($code !== null) {
                        $violations[] = PublishValidationException::gridSourceInvalid($field->key, GridSources::name($grid, $slot), $code);
                    }
                }

                continue;
            }
            if (LinkedChoiceService::declaresSuggestionLink($config)) {
                $link = LinkedChoiceService::suggestionLinkOf($config);
                $destination ??= Form::query()->whereKey($version->form_id)->first();
                $code = match (true) {
                    $link === null => 'linked_choices_incomplete',
                    $destination === null => 'linked_choices_source_missing',
                    default => $this->links->refusal($destination, $link),
                };
                if ($code !== null) {
                    $violations[] = PublishValidationException::suggestionsInvalid($field->key, $code);
                }

                continue;
            }
            if (! LinkedChoiceService::declaresLink($config)) {
                continue;
            }

            $code = $this->codeFor($field, $config, $destination ??= Form::query()->whereKey($version->form_id)->first());
            if ($code !== null) {
                $violations[] = PublishValidationException::linkedChoicesInvalid($field->key, $code);
            }
        }

        return $violations;
    }

    /**
     * What is wrong with one declared filter — `[what it narrows, why]` — or null.
     *
     * @param  array<string, mixed>  $config
     * @param  array{level: int|null, filter: mixed}  $declared
     * @param  array<string, mixed>|null  $own  the version's own snapshot, built the first time a filter names this form
     * @return array{0: string, 1: string}|null
     */
    private function filterProblem(FormField $field, array $config, array $declared, ?Form $destination, FormVersion $version, ?array &$own): ?array
    {
        $level = $declared['level'] === null ? null : (array_values((array) ($config['levels'] ?? []))[$declared['level']] ?? null);
        $level = is_array($level) ? $level : null;
        $what = $level === null ? 'choices' : 'level “'.((string) ($level['label'] ?? '') !== '' ? $level['label'] : ($level['key'] ?? '')).'”';

        // A choice question narrows a list that comes from elsewhere — a list file or another form — never typed choices.
        if ($level === null && (! in_array($field->field_type, LinkedChoiceService::LINKABLE_TYPES, true) || ChoiceSource::of($config)->isTyped())) {
            return [$what, 'choice_filter_needs_a_source'];
        }

        $filter = LinkedChoiceService::filterOf($declared['filter']);
        if ($filter === null) {
            return [$what, 'linked_choices_incomplete'];
        }

        if ($destination === null) {
            return [$what, 'linked_choices_source_missing'];
        }

        if ($filter['form_id'] === (string) $destination->id) {
            $own ??= $this->links->ownSnapshot($version);
        }

        $code = $this->links->filterProblem($destination, $filter, $level, $own);

        return match ($code) {
            null => null,
            LinkedChoiceService::SELF_NOT_ELIGIBLE => [$what, self::SELF_NOT_ELIGIBLE_WORDS],
            default => [$what, $code],
        };
    }

    /** @param array<string, mixed>|null $config */
    private function codeFor(FormField $field, ?array $config, ?Form $destination): ?string
    {
        if (! in_array($field->field_type, LinkedChoiceService::LINKABLE_TYPES, true)) {
            return 'linked_choices_wrong_type';
        }

        $link = LinkedChoiceService::linkOf($config);
        if ($link === null) {
            return 'linked_choices_incomplete';
        }

        $typed = $config['options'] ?? [];
        if (is_array($typed) && $typed !== []) {
            return 'linked_choices_with_typed_options';
        }

        return $destination === null ? 'linked_choices_source_missing' : $this->links->refusal($destination, $link);
    }
}
