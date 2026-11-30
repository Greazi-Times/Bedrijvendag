<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ScopesFeedback;
use App\Models\FeedbackResponse;
use App\Services\FeedbackSubmissionList;
use Filament\Pages\Page;
use Filament\Panel;
use Livewire\Attributes\Url;

/** One complete submission: every question of the form version it was filled in with, next to its answer. */
class FeedbackSubmission extends Page
{
    use ScopesFeedback;

    protected string $view = 'filament.pages.feedback-submission';

    protected static ?string $slug = 'feedback-submission';

    protected static ?string $title = 'Feedback submission';

    public FeedbackResponse $submission;

    /** Question key to highlight, set when arriving from a written answer in the overview. */
    #[Url]
    public ?string $highlight = null;

    // The list filters, only used to find the previous and next submission.
    #[Url]
    public string $search = '';

    #[Url]
    public ?string $from = null;

    #[Url]
    public ?string $until = null;

    #[Url]
    public ?string $comments = null;

    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    public static function getRoutePath(Panel $panel): string
    {
        return '/'.static::getSlug($panel).'/{response}';
    }

    public function mount(int $response): void
    {
        $this->submission = FeedbackResponse::query()->with(['survey.event', 'formVersion', 'answers'])->findOrFail($response);

        $this->event ??= $this->submission->survey->event_id;

        // Edition isolation: a submission outside the selected editions is not reachable through this selection.
        abort_unless(in_array($this->submission->survey->event_id, $this->eventIds(), true), 404);
        $this->audience = $this->submission->survey->audience;
    }

    public function getTitle(): string
    {
        return 'Submission #'.$this->submission->id;
    }

    /** @return array<string, mixed> */
    public function filterParams(): array
    {
        return array_filter(['search' => trim($this->search), 'from' => $this->from, 'until' => $this->until, 'comments' => $this->comments], fn ($v) => $v !== null && $v !== '');
    }

    public function urlFor(?int $id): ?string
    {
        return $id ? static::getUrl(['response' => $id] + $this->scopeParams() + $this->filterParams()) : null;
    }

    /** @return array<string, mixed> */
    public function getData(): array
    {
        $list = new FeedbackSubmissionList($this->eventIds(), $this->audience);
        $neighbours = $list->neighbours($this->submission, $this->filterParams());
        $answers = $this->submission->answers->groupBy('question_key');

        $sections = collect($this->submission->formVersion->schema['sections'] ?? [])->map(fn (array $section) => [
            'title' => $section['title'] ?? null,
            'fields' => collect($section['fields'] ?? [])->reject(fn ($f) => $f['type'] === 'info')->map(fn (array $f) => [
                'field' => $f,
                'answers' => $answers->get($f['key'], collect()),
            ])->values(),
        ]);

        return [
            'sections' => $sections,
            'answered' => $answers->count(),
            'previous' => $this->urlFor($neighbours['previous']),
            'next' => $this->urlFor($neighbours['next']),
            'backUrl' => FeedbackSubmissions::getUrl($this->scopeParams()),
        ];
    }
}
