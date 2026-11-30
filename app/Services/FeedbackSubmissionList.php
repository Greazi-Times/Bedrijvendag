<?php

namespace App\Services;

use App\Models\FeedbackResponse;
use App\Models\FormVersion;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * One scope (editions + audience) of anonymous submissions, shared by the list table and the previous/next navigation
 * of the detail page so both always agree on which submissions exist and which filters apply.
 */
class FeedbackSubmissionList
{
    /** @var list<string>|null keys of free-text questions in any form version of this scope */
    private ?array $textKeys = null;

    /** @param  list<int>  $eventIds */
    public function __construct(private array $eventIds, private string $audience) {}

    /** Newest first. The answered count is computed in SQL so no answers have to be loaded for it. */
    public function query(): Builder
    {
        return FeedbackResponse::query()->whereHas('survey', fn ($q) => $q->whereIn('event_id', $this->eventIds)->where('audience', $this->audience))
            ->addSelect('feedback_responses.*')
            ->selectSub(DB::table('feedback_answers')->selectRaw('COUNT(DISTINCT question_key)')->whereColumn('feedback_response_id', 'feedback_responses.id'), 'answered_count');
    }

    /** Free text of a written answer, or the reference number. Redacted answers have no text left to find. */
    public function search(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        // Plain sub-select (no model scope): the reference number, or any written answer containing the term.
        return $term === '' ? $query : $query->whereIn('feedback_responses.id', fn ($s) => $s->from('feedback_responses')->select('feedback_responses.id')
            ->where('feedback_responses.id', ltrim($term, '#'))
            ->orWhereExists(fn ($e) => $this->textAnswers($e)->where('value_text', 'like', '%'.addcslashes($term, '%_\\').'%')));
    }

    public function between(Builder $query, ?string $from, ?string $until): Builder
    {
        return $query->when($from, fn ($q) => $q->whereDate('submitted_on', '>=', $from))->when($until, fn ($q) => $q->whereDate('submitted_on', '<=', $until));
    }

    /** true: only submissions with a written answer, false: only those without, null: all. */
    public function withComments(Builder $query, ?bool $has): Builder
    {
        $exists = fn ($e) => $this->textAnswers($e)->whereNotNull('value_text');

        return match ($has) {
            null => $query,
            true => $query->whereExists($exists),
            false => $query->whereNotExists($exists),
        };
    }

    /** @param  array{search?: ?string, from?: ?string, until?: ?string, comments?: ?string}  $filters */
    public function filtered(array $filters): Builder
    {
        $comments = $filters['comments'] ?? null;

        return $this->withComments($this->between($this->search($this->query(), $filters['search'] ?? null), $filters['from'] ?? null, $filters['until'] ?? null), $comments === null || $comments === '' ? null : (bool) $comments);
    }

    /** @return array{previous: ?int, next: ?int} previous = the newer submission, next = the older one, as in the list. */
    public function neighbours(FeedbackResponse $response, array $filters): array
    {
        $ids = fn () => $this->filtered($filters)->reorder()->toBase();

        return [
            'previous' => $ids()->where('feedback_responses.id', '>', $response->id)->orderBy('feedback_responses.id')->value('feedback_responses.id'),
            'next' => $ids()->where('feedback_responses.id', '<', $response->id)->orderByDesc('feedback_responses.id')->value('feedback_responses.id'),
        ];
    }

    private function textAnswers($subquery)
    {
        return $subquery->from('feedback_answers')->select(DB::raw(1))->whereColumn('feedback_response_id', 'feedback_responses.id')->whereIn('question_key', $this->textKeys());
    }

    /** @return list<string> */
    private function textKeys(): array
    {
        return $this->textKeys ??= FormVersion::query()
            ->whereIn('id', FeedbackResponse::query()->whereHas('survey', fn ($q) => $q->whereIn('event_id', $this->eventIds)->where('audience', $this->audience))->select('form_version_id'))
            ->get()->flatMap(fn (FormVersion $v) => collect($v->schema['sections'] ?? [])->flatMap(fn ($s) => $s['fields'] ?? []))
            ->whereIn('type', ['text', 'textarea'])->pluck('key')->unique()->values()->all();
    }
}
