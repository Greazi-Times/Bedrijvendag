<?php

use App\Filament\Pages\FeedbackResults;
use App\Filament\Pages\FeedbackSubmission;
use App\Filament\Pages\FeedbackSubmissions;
use App\Models\FeedbackResponse;
use App\Services\FeedbackSubmissions as Submitter;
use Livewire\Livewire;

function respond(\App\Models\FeedbackSurvey $survey, array $answers): FeedbackResponse
{
    $survey->forceFill(['enabled' => true, 'opens_at' => null, 'closes_at' => null])->save();
    $version = $survey->form->latestVersion;

    return app(Submitter::class)->submit($survey->fresh(), ['form_version_id' => $version->id, 'answers' => $answers]);
}

/** A schema with a rating and one comment so tests do not depend on the default questionnaire. */
function commentSchema(string $title = 'Basics'): array
{
    return ['sections' => [
        ['key' => 'basics', 'title' => $title, 'fields' => [
            ['key' => 'overall', 'type' => 'rating', 'label' => 'Overall?', 'max' => 5, 'required' => true],
            ['key' => 'comment', 'type' => 'textarea', 'label' => 'Anything else?'],
        ]],
        ['key' => 'extra', 'title' => 'Extra', 'fields' => [['key' => 'again', 'type' => 'radio', 'label' => 'Again?', 'options' => [['value' => 'yes', 'label' => 'Yes please']]]]],
    ]];
}

function customSurvey(?array $schema = null, string $audience = 'students', $event = null)
{
    $survey = survey($event ?? openEvent(), $audience);
    $survey->form->forceFill(['draft_schema' => $schema ?? commentSchema()])->save();
    $survey->form->publish();

    return $survey->fresh();
}

test('the list shows one row per submission with rating, count and no personal data', function () {
    $survey = customSurvey();
    $a = respond($survey, ['overall' => 4, 'comment' => 'Great day']);
    $b = respond($survey, ['overall' => 2]);
    feedbackAdmin();

    Livewire::test(FeedbackSubmissions::class, ['event' => $survey->event_id])->call('load')
        ->assertCanSeeTableRecords([$a, $b])->assertTableColumnStateSet('rating', '4 / 5', $a)->assertTableColumnStateSet('answered_count', 1, $b)
        ->assertTableColumnStateSet('answered_count', 2, $a);
});

test('written feedback can be searched and filtered', function () {
    $survey = customSurvey();
    $harsh = respond($survey, ['overall' => 1, 'comment' => 'Terrible lunch']);
    $nice = respond($survey, ['overall' => 5, 'comment' => 'Lovely']);
    $silent = respond($survey, ['overall' => 3, 'again' => 'yes']);
    feedbackAdmin();
    $page = fn () => Livewire::test(FeedbackSubmissions::class, ['event' => $survey->event_id])->call('load');

    $page()->searchTable('lunch')->assertCanSeeTableRecords([$harsh])->assertCanNotSeeTableRecords([$nice, $silent]);
    $page()->searchTable('yes')->assertCanNotSeeTableRecords([$silent]); // only written answers are searched, not option values
    $page()->searchTable('#'.$silent->id)->assertCanSeeTableRecords([$silent])->assertCanNotSeeTableRecords([$harsh]);
    $page()->filterTable('comments', false)->assertCanSeeTableRecords([$silent])->assertCanNotSeeTableRecords([$harsh, $nice]);
    $page()->filterTable('submitted', ['from' => now()->addDay()->toDateString()])->assertCanNotSeeTableRecords([$harsh, $nice, $silent]);
    $page()->filterTable('submitted', ['until' => now()->addDay()->toDateString()])->assertCanSeeTableRecords([$harsh, $nice, $silent]);
    $page()->filterTable('comments', true)->assertCanSeeTableRecords([$harsh, $nice])->assertCanNotSeeTableRecords([$silent]);
});

test('a submission shows every question in form order and section, unanswered ones marked', function () {
    $survey = customSurvey();
    $r = respond($survey, ['overall' => 4, 'comment' => 'Hello there']);
    feedbackAdmin();

    Livewire::test(FeedbackSubmission::class, ['response' => $r->id, 'event' => $survey->event_id])->call('load')
        ->assertSeeInOrder(['Basics', 'Overall?', 'Anything else?', 'Hello there', 'Extra', 'Again?', 'Not answered']);
});

test('an older submission keeps the questions of the form version it was filled in with', function () {
    $survey = customSurvey();
    $old = respond($survey, ['overall' => 3, 'comment' => 'Old comment']);
    $survey = customSurvey(['sections' => [['key' => 'new', 'title' => 'Brand new', 'fields' => [['key' => 'overall', 'type' => 'rating', 'label' => 'Reworded overall', 'max' => 10]]]]], event: $survey->event);
    $new = respond($survey, ['overall' => 9]);
    feedbackAdmin();

    Livewire::test(FeedbackSubmission::class, ['response' => $old->id, 'event' => $survey->event_id])->call('load')->assertSee(['Overall?', 'Old comment', '3 / 5'])->assertDontSee('Brand new');
    Livewire::test(FeedbackSubmission::class, ['response' => $new->id, 'event' => $survey->event_id])->call('load')->assertSee(['Brand new', 'Reworded overall', '9 / 10'])->assertDontSee('Old comment');
    Livewire::test(FeedbackSubmissions::class, ['event' => $survey->event_id])->call('load')->assertTableColumnStateSet('rating', '3 / 5', $old)->assertTableColumnStateSet('rating', '9 / 10', $new);
});

test('previous and next follow the list and keep the filters', function () {
    $survey = customSurvey();
    [$a, $b, $c] = [respond($survey, ['overall' => 1, 'comment' => 'x one']), respond($survey, ['overall' => 2]), respond($survey, ['overall' => 3, 'comment' => 'x two'])];
    feedbackAdmin();
    $show = fn (FeedbackResponse $r, array $extra = []) => Livewire::test(FeedbackSubmission::class, ['response' => $r->id, 'event' => $survey->event_id] + $extra)->call('load');

    $show($b)->assertSeeHtml('feedback-submission/'.$a->id)->assertSeeHtml('feedback-submission/'.$c->id);
    $show($c, ['search' => 'x'])->assertSeeHtml('feedback-submission/'.$a->id.'?')->assertDontSeeHtml('feedback-submission/'.$b->id);
});

test('a written answer in the overview opens its submission with the question highlighted', function () {
    $survey = customSurvey();
    $r = respond($survey, ['overall' => 1, 'comment' => 'Awful']);
    feedbackAdmin(['dashboard.view', 'feedback.view']);
    $url = FeedbackSubmission::getUrl(['response' => $r->id, 'highlight' => 'comment', 'event' => $survey->event_id]);

    Livewire::test(FeedbackResults::class, ['event' => $survey->event_id])->call('load')->assertSeeHtml($url === '' ? '' : e('feedback-submission/'.$r->id));
    test()->get($url)->assertOk(); // opens at once with placeholders
    Livewire::test(FeedbackSubmission::class, ['response' => $r->id, 'highlight' => 'comment', 'event' => $survey->event_id])->call('load')->assertSeeHtml('ring-warning-500')->assertSee('Awful');
});

test('submissions of another edition are not reachable and the permission is required', function () {
    $survey = customSurvey();
    $r = respond($survey, ['overall' => 1]);
    $other = customSurvey(event: openEvent(['name' => 'Other', 'date' => '2028-03-01']));
    feedbackAdmin(['dashboard.view', 'feedback.view']);

    test()->get(FeedbackSubmission::getUrl(['response' => $r->id, 'event' => $other->event_id]))->assertNotFound();
    Livewire::test(FeedbackSubmissions::class, ['event' => $other->event_id])->call('load')->assertCanNotSeeTableRecords([$r])->call('load');

    test()->actingAs(reviewerWithout(['dashboard.view', 'events.view']));
    test()->get(FeedbackSubmission::getUrl(['response' => $r->id, 'event' => $survey->event_id]))->assertNotFound(); // the panel conceals what the user may not see
    Livewire::test(FeedbackSubmissions::class)->assertForbidden();
});

test('anonymous submissions expose only the day, never a time or any identifier', function () {
    $survey = customSurvey();
    $r = respond($survey, ['overall' => 2]);
    feedbackAdmin();

    expect(array_keys($r->fresh()->getAttributes()))->toEqualCanonicalizing(['id', 'feedback_survey_id', 'form_version_id', 'submitted_on']);
    Livewire::test(FeedbackSubmission::class, ['response' => $r->id, 'event' => $survey->event_id])->call('load')->assertSee('#'.$r->id)->assertDontSee(now()->format('H:i'));
});

test('the tab links to the submissions list and keeps the selection', function () {
    $survey = customSurvey();
    feedbackAdmin(['dashboard.view', 'feedback.view']);

    test()->get('/dashboard/feedback-results?event='.$survey->event_id)->assertSee('<a', false)->assertSeeHtml('href="'.FeedbackSubmissions::getUrl(['event' => $survey->event_id, 'audience' => 'students']).'"');
});

test('editions are never combined and switching the edition updates every view', function () {
    $one = customSurvey(event: openEvent(['name' => 'Edition One', 'date' => '2027-03-01']));
    $two = customSurvey(event: openEvent(['name' => 'Edition Two', 'date' => '2028-03-01']));
    $a = respond($one, ['overall' => 1, 'comment' => 'Only in one']);
    $b = respond($two, ['overall' => 5, 'comment' => 'Only in two']);
    feedbackAdmin();

    $results = Livewire::test(FeedbackResults::class, ['event' => $one->event_id])->call('load')->assertSee('Only in one')->assertDontSee('Only in two');
    $results->set('event', $two->event_id)->assertSee('Only in two')->assertDontSee('Only in one');

    $list = Livewire::test(FeedbackSubmissions::class, ['event' => $one->event_id])->call('load')->assertCanSeeTableRecords([$a])->assertCanNotSeeTableRecords([$b])->call('load');
    $list->set('event', $two->event_id)->assertCanSeeTableRecords([$b])->assertCanNotSeeTableRecords([$a]);
    $list->searchTable('Only in one')->assertCanNotSeeTableRecords([$a, $b]);

    // Previous/next never cross into another edition, and a submission of another edition is not reachable.
    Livewire::test(FeedbackSubmission::class, ['response' => $a->id, 'event' => $one->event_id])->call('load')->assertDontSeeHtml('feedback-submission/'.$b->id);
    test()->get(FeedbackSubmission::getUrl(['response' => $b->id, 'event' => $one->event_id]))->assertNotFound();
});

test('the edition defaults to the next upcoming one, else the latest past one, and is never empty or invalid', function () {
    $past = openEvent(['name' => 'Past', 'date' => now()->subYear()->toDateString()]);
    $older = openEvent(['name' => 'Older', 'date' => now()->subYears(2)->toDateString()]);
    feedbackAdmin();

    Livewire::test(FeedbackResults::class)->call('load')->assertSet('event', $past->id);
    Livewire::test(FeedbackResults::class, ['event' => 999999])->call('load')->assertSet('event', $past->id);

    $future = openEvent(['name' => 'Future', 'date' => now()->addMonths(3)->toDateString()]);
    Livewire::test(FeedbackSubmissions::class)->call('load')->assertSet('event', $future->id)->set('event', null)->assertSet('event', $future->id);
});

test('an edition without submissions shows an empty state, not another edition', function () {
    $full = customSurvey(event: openEvent(['name' => 'Full', 'date' => '2027-03-01']));
    $empty = openEvent(['name' => 'Empty', 'date' => '2028-03-01']);
    respond($full, ['overall' => 3, 'comment' => 'Should not show']);
    feedbackAdmin();

    Livewire::test(FeedbackResults::class, ['event' => $empty->id])->call('load')->assertSee('No feedback has been submitted for this edition yet.')->assertDontSee('Should not show');
    Livewire::test(FeedbackSubmissions::class, ['event' => $empty->id])->call('load')->assertSee('No feedback submissions for this edition');
});

test('switching between students and companies shows the matching submissions', function () {
    $event = openEvent();
    $students = customSurvey(event: $event);
    $companies = customSurvey(audience: 'companies', event: $event);
    $s = respond($students, ['overall' => 3]);
    $c = respond($companies, ['overall' => 4]);
    feedbackAdmin();

    $page = Livewire::test(FeedbackSubmissions::class, ['event' => $event->id])->call('load')->assertCanSeeTableRecords([$s])->assertCanNotSeeTableRecords([$c]);
    $page->set('audience', 'companies')->assertCanSeeTableRecords([$c])->assertCanNotSeeTableRecords([$s]);
    $page->set('audience', 'students')->assertCanSeeTableRecords([$s])->assertCanNotSeeTableRecords([$c]);
});
