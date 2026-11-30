<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Concerns\ScopesFeedback;
use App\Models\FeedbackResponse;
use App\Models\FeedbackSurvey;
use App\Services\FeedbackSubmissionList;
use App\Support\Forms\FieldType;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Pages\Page;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** One row per completed (anonymous) feedback form, of the editions and audience selected on the results page. */
class FeedbackSubmissions extends Page implements HasTable
{
    use InteractsWithTable;
    use ScopesFeedback;

    protected string $view = 'filament.pages.feedback-submissions';

    protected static ?string $slug = 'feedback-submissions';

    protected static ?string $title = 'Feedback submissions';

    public static function shouldRegisterNavigation(): bool
    {
        return false; // reached through the tabs on the feedback results page
    }

    public function mount(): void
    {
        $this->selectEdition();
    }

    public function updatedAudience(): void
    {
        $this->resetPage();
    }

    public function list(): FeedbackSubmissionList
    {
        return new FeedbackSubmissionList($this->eventIds(), $this->audience);
    }

    /** What the detail page needs to keep the same filters while paging through submissions. */
    private function filterParams(): array
    {
        return array_filter([
            'search' => trim((string) $this->tableSearch),
            'from' => $this->tableFilters['submitted']['from'] ?? null,
            'until' => $this->tableFilters['submitted']['until'] ?? null,
            'comments' => $this->tableFilters['comments']['value'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
    }

    public function table(Table $table): Table
    {
        $url = fn (FeedbackResponse $r): string => FeedbackSubmission::getUrl(['response' => $r->id] + $this->scopeParams() + $this->filterParams());

        return $table
            ->query(fn (): Builder => $this->list()->query()->with(['survey.event', 'formVersion', 'answers' => fn ($q) => $q->whereNotNull('value_number')]))
            ->defaultSort('id', 'desc')
            ->recordUrl($url)
            ->searchable()
            ->emptyStateHeading('No feedback submissions for this edition')
            ->searchUsing(fn (Builder $query, string $search) => $this->list()->search($query, $search))
            ->searchPlaceholder('Search written answers or #reference')
            ->columns([
                TextColumn::make('id')->label('Reference')->formatStateUsing(fn ($state) => '#'.$state)->sortable(),
                TextColumn::make('submitted_on')->label('Submitted')->date()->sortable(),
                TextColumn::make('survey.audience')->label('Form')->badge()->formatStateUsing(fn ($state) => $state === FeedbackSurvey::STUDENTS ? 'Student' : 'Company'),
                TextColumn::make('survey.event.name')->label('Edition')->toggleable(),
                TextColumn::make('rating')->label('Overall rating')->state(fn (FeedbackResponse $r) => $this->overall($r)),
                TextColumn::make('answered_count')->label('Answered')->sortable(),
            ])
            ->filters([
                Filter::make('submitted')->label('Submitted')->schema([DatePicker::make('from'), DatePicker::make('until')])
                    ->query(fn (Builder $query, array $data) => $this->list()->between($query, $data['from'] ?? null, $data['until'] ?? null)),
                TernaryFilter::make('comments')->label('Written feedback')->placeholder('All')->trueLabel('With written feedback')->falseLabel('Without written feedback')
                    ->queries(true: fn (Builder $query) => $this->list()->withComments($query, true), false: fn (Builder $query) => $this->list()->withComments($query, false), blank: fn (Builder $query) => $query),
            ])
            ->recordActions([Action::make('view')->label('View')->icon('heroicon-m-eye')->url($url)])
            ->paginated([10, 25, 50]);
    }

    /** The first rating question of the form version the respondent saw, as "4 / 5" (loaded answers are numeric only). */
    private function overall(FeedbackResponse $response): ?string
    {
        foreach ($response->formVersion->schema['sections'] ?? [] as $section) {
            foreach ($section['fields'] ?? [] as $field) {
                if (($field['type'] ?? null) === FieldType::Rating->value) {
                    $answer = $response->answers->firstWhere('question_key', $field['key']);

                    return $answer ? $answer->value_number.' / '.(int) ($field['max'] ?? 5) : null;
                }
            }
        }

        return null;
    }
}
