<?php

namespace App\Filament\Pages\Concerns;

use App\Models\Event;
use App\Models\FeedbackSurvey;
use Livewire\Attributes\Url;

/** The edition(s) and audience selected on the feedback pages; kept in the URL so they survive switching views. */
trait ScopesFeedback
{
    /** Always exactly one edition: feedback of different editions is never combined. */
    #[Url]
    public ?int $event = null;

    #[Url]
    public string $audience = FeedbackSurvey::STUDENTS;

    /** False on the first render so the page can open with placeholders; wire:init flips it. */
    public bool $ready = false;

    public function load(): void
    {
        $this->ready = true;
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can('feedback.view') ?? false;
    }

    /** Keeps a valid edition selected: the requested one, else the current or next upcoming one, else the latest past one. */
    protected function selectEdition(): void
    {
        $this->event = ($this->event && Event::query()->whereHas('feedbackSurveys')->whereKey($this->event)->exists())
            ? $this->event
            : Event::query()->whereHas('feedbackSurveys')->nextOrLatest()->value('id');
    }

    public function updatedEvent(): void
    {
        $this->selectEdition();
        method_exists($this, 'resetTable') && $this->resetTable();
    }

    /** @return list<int> the single selected edition; every feedback query is scoped with this. */
    protected function eventIds(): array
    {
        return $this->event ? [$this->event] : [];
    }

    /** @return array<string, mixed> query parameters that carry the selection to another feedback page */
    public function scopeParams(): array
    {
        return ['event' => $this->event, 'audience' => $this->audience];
    }
}
