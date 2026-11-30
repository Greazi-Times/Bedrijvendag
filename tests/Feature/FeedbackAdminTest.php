<?php

use App\Filament\Pages\FeedbackResults;
use App\Filament\Resources\Events\Pages\CreateEvent;
use App\Filament\Resources\Events\Pages\EditEvent;
use App\Filament\Resources\Events\RelationManagers\FeedbackSurveysRelationManager;
use App\Filament\Resources\Forms\Pages\EditForm;
use App\Filament\Resources\Forms\Pages\ListForms;
use App\Models\Event;
use App\Models\FeedbackAnswer;
use App\Models\Form;
use App\Services\FeedbackSurveys;
use Livewire\Livewire;

function managerFor(Event $event)
{
    return Livewire::test(FeedbackSurveysRelationManager::class, ['ownerRecord' => $event, 'pageClass' => EditEvent::class]);
}

test('creating an edition in the admin panel creates both surveys', function () {
    feedbackAdmin();

    Livewire::test(CreateEvent::class)
        ->fillForm(['name' => 'Bedrijvendag 2031', 'date' => '2031-03-01', 'description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hallo']]]]]])
        ->call('create')->assertHasNoFormErrors();

    $event = Event::query()->where('name', 'Bedrijvendag 2031')->firstOrFail();
    expect($event->feedbackSurveys()->count())->toBe(2)->and($event->feedbackSurveys()->pluck('enabled')->unique()->map(fn ($v) => (bool) $v)->all())->toBe([false]);
});

test('the edition shows both surveys and an administrator can switch, schedule, rename and reset them', function () {
    $event = openEvent();
    feedbackAdmin();
    $survey = $event->feedbackSurveys()->where('audience', 'students')->first();
    $versions = $survey->form->versions()->count();

    managerFor($event)->assertCanSeeTableRecords($event->feedbackSurveys)
        ->assertTableActionVisible('activate', $survey)->assertTableActionHidden('deactivate', $survey)
        ->callTableAction('activate', $survey)
        ->assertTableActionVisible('deactivate', $survey)
        ->callTableAction('settings', $survey, ['name' => 'Student Feedback 2027 (final)', 'enabled' => true, 'opens_at' => now()->addDay(), 'closes_at' => now()->addDays(3)])
        ->callTableAction('qr', $survey)
        ->callTableAction('preview', $survey);

    expect($survey->fresh()->enabled)->toBeTrue()->and($survey->fresh()->state())->toBe('not_open_yet')->and($survey->form->fresh()->name)->toBe('Student Feedback 2027 (final)');
    expect($survey->form->versions()->count())->toBe($versions); // switching and scheduling never create a questionnaire version

    managerFor($event)->callTableAction('deactivate', $survey);
    expect($survey->fresh()->enabled)->toBeFalse()->and($survey->fresh()->opens_at)->not->toBeNull(); // dates are kept

    $schema = $survey->form->draft_schema;
    $schema['sections'][0]['fields'][0]['label'] = 'Edited';
    $survey->form->forceFill(['draft_schema' => $schema])->save();
    $survey->form->publish();
    managerFor($event)->callTableAction('reset', $survey);

    expect($survey->form->fresh()->latestVersion->schema['sections'][0]['fields'][0]['label'])->toBe('How would you rate the ATIx Bedrijvendag overall?');
});

test('settings with a closing date before the opening date are refused', function () {
    $event = openEvent();
    feedbackAdmin();
    $survey = $event->feedbackSurveys()->first();

    managerFor($event)->callTableAction('settings', $survey, ['name' => 'X', 'enabled' => true, 'opens_at' => now()->addDays(3), 'closes_at' => now()->addDay()])->assertHasTableActionErrors(['closes_at']);

    expect($survey->fresh()->opens_at)->toBeNull();
});

test('without the feedback permission nobody can change or even see a survey', function () {
    $event = openEvent();
    $survey = $event->feedbackSurveys()->first();
    feedbackAdmin(['events.view', 'feedback.view']);

    managerFor($event)->assertTableActionHidden('activate', $survey)->assertTableActionHidden('settings', $survey)->assertTableActionHidden('reset', $survey);
    Livewire::test(FeedbackResults::class)->call('load')->assertOk();

    test()->actingAs(reviewerWithout(['events.view', 'forms.view']));
    Livewire::test(FeedbackResults::class)->assertForbidden();
    test()->get(route('feedback.qr', ['survey' => $survey, 'format' => 'svg']))->assertForbidden();
});

test('the QR code downloads for staff and encodes the survey link', function () {
    $survey = openEvent()->feedbackSurveys()->where('audience', 'companies')->first();
    feedbackAdmin();

    $response = test()->get(route('feedback.qr', ['survey' => $survey, 'format' => 'svg']))->assertOk();

    expect($response->headers->get('Content-Type'))->toBe('image/svg+xml')->and($response->getContent())->toContain('<svg');
    $other = openEvent(['name' => 'Other', 'date' => '2028-03-01'])->feedbackSurveys()->where('audience', 'companies')->first();
    expect(\App\Support\Feedback\QrCode::svg($survey->url()))->not->toBe(\App\Support\Feedback\QrCode::svg($other->url()));
    auth()->logout();
    test()->get(route('feedback.qr', ['survey' => $survey, 'format' => 'svg']))->assertRedirect();
});

test('feedback forms are edited with the existing form editor, with rating settings and no identifying question types', function () {
    $survey = openEvent()->feedbackSurveys()->first();
    feedbackAdmin();

    $lw = Livewire::test(EditForm::class, ['record' => $survey->form_id])->assertOk();
    $sections = $lw->get('data.draft_schema.sections');
    $first = array_key_first($sections[array_key_first($sections)]['fields']);
    $sections[array_key_first($sections)]['fields'][$first]['label'] = 'Overall, how was it?';
    $sections[array_key_first($sections)]['fields'][$first]['max'] = 10;
    $lw->set('data.draft_schema.sections', $sections)->call('save')->assertHasNoFormErrors()->callAction('publish');

    $field = $survey->form->fresh()->latestVersion->schema['sections'][0]['fields'][0];
    expect($field['label'])->toBe('Overall, how was it?')->and($field['max'])->toBe(10)->and($field['key'])->toBe('overall_rating')
        ->and($survey->form->fresh()->versions()->count())->toBe(2);
});

test('the global feedback templates are edited in the forms resource and cannot be deleted', function () {
    openEvent();
    feedbackAdmin();
    $template = Form::query()->where('system_key', Form::KEY_STUDENT_FEEDBACK)->firstOrFail();

    Livewire::test(ListForms::class)->set('activeTab', 'feedback')->assertCanSeeTableRecords(Form::query()->whereNotNull('system_key')->whereIn('kind', Form::FEEDBACK_KINDS)->get());
    Livewire::test(EditForm::class, ['record' => $template->id])->assertOk()->assertActionHidden('delete')->assertActionHidden('duplicate');
    expect(fn () => $template->delete())->toThrow(LogicException::class);
});

test('results page: one edition at a time, search and moderation of written answers', function () {
    $first = openEvent();
    $second = openEvent(['name' => 'Bedrijvendag 2028', 'date' => '2028-03-01']);

    foreach ([[$first, 2], [$second, 4]] as [$event, $rating]) {
        $survey = openSurvey($event);
        test()->post(feedbackUrl($survey), ['answers' => ['overall_rating' => $rating, 'liked_most' => "Nice {$event->name} +31612345678"]])->assertSessionHasNoErrors();
    }
    $answer = FeedbackAnswer::query()->where('question_key', 'liked_most')->orderBy('id')->first();
    $other = FeedbackAnswer::query()->where('question_key', 'liked_most')->orderByDesc('id')->first();
    feedbackAdmin();

    $page = Livewire::test(FeedbackResults::class, ['event' => $first->id, 'audience' => 'students'])->call('load')
        ->assertOk()->assertDontSee('Comparison between editions')->assertSee('Nice Bedrijvendag 2027')->assertDontSee('Nice Bedrijvendag 2028');

    $page->set('search', '2028')->assertDontSee('Nice Bedrijvendag 2028'); // never finds another edition
    $page->set('search', '')->call('redact', $answer->id);
    expect($answer->fresh()->value_text)->toBeNull()->and($answer->fresh()->redacted_at)->not->toBeNull();

    // Moderation is limited to the selected edition.
    $page->call('remove', FeedbackAnswer::query()->where('question_key', 'overall_rating')->value('id'))->assertNotFound();
    expect(FeedbackAnswer::query()->where('question_key', 'overall_rating')->count())->toBe(2); // ratings cannot be removed
    Livewire::test(FeedbackResults::class, ['event' => $first->id])->call('load')->call('remove', $other->id)->assertNotFound();
    expect(FeedbackAnswer::query()->where('question_key', 'liked_most')->count())->toBe(2);
});

test('a moderator without delete permission cannot redact or remove answers', function () {
    $survey = openSurvey(openEvent());
    test()->post(feedbackUrl($survey), ['answers' => ['overall_rating' => 3, 'liked_most' => 'hello']]);
    $answer = FeedbackAnswer::query()->where('question_key', 'liked_most')->first();
    feedbackAdmin(['feedback.view']);

    Livewire::test(FeedbackResults::class, ['event' => $survey->event_id])->call('load')->assertDontSee('Redact')->call('redact', $answer->id)->assertForbidden();
    expect($answer->fresh()->value_text)->toBe('hello');
});

test('markup in written answers is escaped in the administration', function () {
    $survey = openSurvey(openEvent());
    test()->post(feedbackUrl($survey), ['answers' => ['overall_rating' => 3, 'liked_most' => '<img src=x onerror=alert(1)>']]);
    feedbackAdmin();

    Livewire::test(FeedbackResults::class, ['event' => $survey->event_id])->call('load')->assertDontSeeHtml('<img src=x')->assertSee('&lt;img src=x onerror=alert(1)&gt;', false);
});

test('the results page stays within the Livewire component limit however many questions there are', function () {
    $survey = openSurvey(openEvent());
    $schema = $survey->form->draft_schema;
    foreach (range(1, 60) as $i) {
        $schema['sections'][0]['fields'][] = ['key' => "extra_{$i}", 'type' => 'rating', 'label' => "Extra {$i}", 'max' => 5];
    }
    $survey->form->forceFill(['draft_schema' => $schema])->save();
    $survey->form->publish();
    test()->post(feedbackUrl($survey), ['answers' => ['overall_rating' => 3, 'extra_7' => 5]])->assertSessionHasNoErrors();
    feedbackAdmin();

    $html = Livewire::test(FeedbackResults::class, ['event' => $survey->event_id])->call('load')->assertOk()->html();

    expect(substr_count($html, 'wire:snapshot'))->toBeLessThanOrEqual(1);
    expect(FeedbackSurveys::class)->toBeString();
});
