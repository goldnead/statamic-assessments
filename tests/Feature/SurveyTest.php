<?php

namespace Goldnead\Assessments\Tests\Feature;

use Goldnead\Assessments\Facades\Assessments;
use Goldnead\Assessments\Models\Response;
use Goldnead\Assessments\Tests\TestCase;
use Goldnead\Leadhub\Facades\LeadHub;
use PHPUnit\Framework\Attributes\Test;

/**
 * A survey: open questions, no result level, and a permission to quote that
 * counts only when it was given and only until it is taken back.
 */
class SurveyTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__.'/../Fakes/leadhub-facade.php';

        LeadHub::$ingested = [];
        LeadHub::$fails = null;
        LeadHub::$withoutIngest = false;

        parent::setUp();
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @param  array<string, mixed>  $survey
     */
    protected function answer(array $overrides = [], array $survey = []): Response
    {
        $survey = $this->makeSurvey($survey);

        $this->post(route('assessments.submit', 'feedback'), $this->surveyInput($survey, $overrides))
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        return Response::query()->latest('id')->firstOrFail();
    }

    #[Test]
    public function a_survey_is_published_without_result_levels(): void
    {
        $survey = $this->makeSurvey();

        $this->assertTrue($survey->isSurvey());
        $this->assertSame([], $survey->levels()->all());
    }

    #[Test]
    public function the_form_says_what_is_missing_and_shows_no_error_box_before(): void
    {
        $survey = $this->makeSurvey();
        $form = route('assessments.show', 'feedback');

        $this->get($form)->assertOk()->assertDontSee('role="alert"', false);

        $this->followingRedirects()->from($form)
            ->post(route('assessments.submit', 'feedback'), ['email' => 'not-an-address', 'answers' => []])
            ->assertOk()
            ->assertSee('role="alert"', false)
            ->assertSee('<li>The “Would you recommend it?” field is required.</li>', false);
    }

    #[Test]
    public function the_form_shows_the_open_questions_and_never_ticks_the_permission(): void
    {
        $survey = $this->makeSurvey();
        $questions = $survey->questions()->get();

        $html = $this->get(route('assessments.show', 'feedback'))->assertOk()->getContent();

        $this->assertStringContainsString('<textarea name="answers['.$questions[1]->id.']"', $html);
        $this->assertStringContainsString('You may quote my first answer with my first name.', $html);
        $this->assertSame(1, preg_match('/<input type="checkbox" name="quote"[^>]*>/', $html, $box));
        $this->assertStringNotContainsString('checked', $box[0]);
    }

    #[Test]
    public function open_answers_are_stored_here_and_the_contact_only_notes_that_there_is_one(): void
    {
        $response = $this->answer();

        $rows = Assessments::readableAnswers($response);

        $this->assertSame('The first answer.', $rows[1]['answer']);
        $this->assertSame(9, $response->score);
        $this->assertNull($response->result_key);

        $event = LeadHub::$ingested[0];
        $this->assertSame('sing@example.com', $event['email']);
        // No second copy that would outlive the deleted answer.
        $this->assertSame(['assessment' => 'feedback', 'assessment_title' => 'Feedback'], $event['payload']);
        // A first name typed for a quote must not overwrite the full name on file.
        $this->assertSame([], $event['contact']);
        $this->assertStringNotContainsString('–', $event['summary']);
    }

    #[Test]
    public function the_contact_screen_shows_the_answers_as_long_as_they_exist(): void
    {
        $response = $this->answer();
        $contact = (object) ['id' => 4711, 'email' => 'Sing@Example.com '];
        $panel = LeadHub::$panels['assessments.surveys'];

        $this->actingAsCpUser('viewer@example.com', ['view assessment responses']);

        $rows = $panel($contact)['rows'];
        $this->assertSame('Feedback', $rows[0]['label']);
        $this->assertStringContainsString('/responses', $rows[0]['url']);
        $this->assertSame(['label' => 'What changed?', 'meta' => 'The first answer.'], $rows[2]);
        $this->assertNull($panel((object) ['id' => 1, 'email' => 'else@example.com']));

        $response->delete();
        $this->assertNull($panel($contact));
    }

    #[Test]
    public function the_contact_screen_shows_no_answers_without_the_permission_or_with_the_bridge_off(): void
    {
        $this->answer();
        $contact = (object) ['id' => 4711, 'email' => 'sing@example.com'];
        $panel = LeadHub::$panels['assessments.surveys'];

        $this->actingAsCpUser('contacts@example.com', ['view assessments']);
        $this->assertNull($panel($contact));

        $this->actingAsCpUser('viewer@example.com', ['view assessment responses']);
        config()->set('assessments.integrations.leadhub', false);
        $this->assertNull($panel($contact));
    }

    #[Test]
    public function an_open_question_may_be_left_empty_unless_it_is_required(): void
    {
        $survey = $this->makeSurvey(['questions' => [
            ['text' => 'Free', 'type' => 'text', 'required' => false],
            ['text' => 'Must', 'type' => 'text', 'required' => true],
        ]]);
        $questions = $survey->questions()->get();

        $this->post(route('assessments.submit', 'feedback'), ['answers' => [(string) $questions[0]->id => '']])
            ->assertSessionHasErrors('answers.'.$questions[1]->id)
            ->assertSessionDoesntHaveErrors('answers.'.$questions[0]->id);

        $this->post(route('assessments.submit', 'feedback'), ['answers' => [(string) $questions[1]->id => str_repeat('x', 5001)]])
            ->assertSessionHasErrors('answers.'.$questions[1]->id);

        $this->assertSame(0, Response::query()->count());
    }

    #[Test]
    public function without_an_address_the_answer_is_stored_and_no_contact_is_made(): void
    {
        $response = $this->answer(['email' => '', 'name' => '']);

        $this->assertNull($response->email);
        $this->assertSame([], LeadHub::$ingested);
    }

    #[Test]
    public function an_assessment_still_requires_the_address(): void
    {
        $assessment = $this->makeAssessment();

        $this->post(route('assessments.submit', 'stimm_check'), ['answers' => $this->validAnswers($assessment)])
            ->assertSessionHasErrors('email');
    }

    #[Test]
    public function a_quote_appears_only_with_the_permission(): void
    {
        $without = $this->answer();

        $this->assertNull($without->quote_consent_at);
        $this->assertCount(0, Assessments::quotes());

        $this->post(route('assessments.submit', 'feedback'), $this->surveyInput($without->assessment, ['quote' => '1']));

        $quotes = Assessments::quotes();

        $this->assertCount(1, $quotes);
        $this->assertSame(['The first answer.'], $quotes->first()->quotes());
        // What was agreed to, as it read at the time.
        $this->assertSame('You may quote my first answer with my first name.', $quotes->first()->quote_text);
    }

    #[Test]
    public function the_permission_needs_a_first_name(): void
    {
        $survey = $this->makeSurvey();

        $this->post(route('assessments.submit', 'feedback'), $this->surveyInput($survey, ['quote' => '1', 'name' => '']))
            ->assertSessionHasErrors('name');
    }

    #[Test]
    public function a_survey_that_asks_for_no_name_still_offers_the_field_with_the_permission(): void
    {
        $this->makeSurvey(['collect' => ['name' => 'off', 'email' => 'optional', 'quote' => 'You may quote me.']]);
        $this->get(route('assessments.show', 'feedback'))->assertOk()->assertSee('name="name"', false);

        $this->makeSurvey(['handle' => 'silent', 'collect' => ['name' => 'off', 'email' => 'optional']]);
        $this->get(route('assessments.show', 'silent'))->assertOk()->assertDontSee('name="name"', false);
    }

    #[Test]
    public function a_line_break_counts_as_one_character_like_in_the_browser(): void
    {
        $survey = $this->makeSurvey();
        $input = $this->surveyInput($survey);
        $input['answers'][(string) $survey->questions[1]->id] = str_repeat('x', 2499)."\r\n".str_repeat('y', 2500);

        $this->post(route('assessments.submit', 'feedback'), $input)->assertSessionHasNoErrors();

        $this->assertStringNotContainsString("\r", Response::query()->sole()->answers[(string) $survey->questions[1]->id]);
    }

    #[Test]
    public function rolling_back_takes_surveys_offline_instead_of_showing_them_as_assessments(): void
    {
        $survey = $this->makeSurvey();
        $assessment = $this->makeAssessment();
        $migration = require __DIR__.'/../../database/migrations/2026_12_24_000001_add_surveys_to_assessments.php';

        $migration->down();
        $migration->up();

        $this->assertFalse($survey->fresh()->published);
        $this->assertTrue($assessment->fresh()->published);
    }

    #[Test]
    public function nobody_can_agree_to_a_permission_that_was_never_asked_for(): void
    {
        $response = $this->answer(['quote' => '1'], ['collect' => ['name' => 'optional', 'email' => 'optional']]);

        $this->assertNull($response->quote_consent_at);
        $this->assertCount(0, Assessments::quotes());
    }

    #[Test]
    public function taking_the_permission_back_removes_the_quote_and_stays(): void
    {
        $response = $this->answer(['quote' => '1']);
        $url = route('assessments.quote.revoke', ['feedback', $response->visit_token]);
        $page = route('assessments.result', ['feedback', $response->visit_token]);

        $this->get($page)->assertOk()->assertSee($url, false);
        $this->post($url)->assertRedirect($page);

        $revokedAt = $response->fresh()->quote_revoked_at;

        $this->assertNotNull($revokedAt);
        $this->assertCount(0, Assessments::quotes());

        // A second click changes nothing, and the button is gone.
        $this->travel(1)->hours();
        $this->post($url)->assertRedirect();
        $this->assertEquals($revokedAt, $response->fresh()->quote_revoked_at);
        $this->get($page)->assertOk()->assertDontSee($url, false);
    }

    #[Test]
    public function a_wrong_token_takes_nothing_back(): void
    {
        $this->answer(['quote' => '1']);

        $this->post(route('assessments.quote.revoke', ['feedback', str_repeat('a', 40)]))->assertNotFound();
        $this->assertCount(1, Assessments::quotes());
    }

    #[Test]
    public function the_thank_you_page_shows_no_points(): void
    {
        $response = $this->answer();

        $this->get(route('assessments.result', ['feedback', $response->visit_token]))
            ->assertOk()
            ->assertSee('The first answer.')
            ->assertDontSee('class="assessment__score"', false);
    }

    #[Test]
    public function what_a_visitor_typed_is_never_markup(): void
    {
        $survey = $this->makeSurvey();
        $question = $survey->questions()->get()[1];
        $input = $this->surveyInput($survey, ['name' => '"><script>alert(1)</script>', 'quote' => '1']);
        $input['answers'][(string) $question->id] = '</textarea><script>alert(2)</script>{{ config:app:key }}';

        // Sent back by a validation error, into the fields.
        $this->from(route('assessments.show', 'feedback'))
            ->post(route('assessments.submit', 'feedback'), ['email' => 'broken'] + $input)
            ->assertRedirect(route('assessments.show', 'feedback'));
        $this->get(route('assessments.show', 'feedback'))
            ->assertDontSee('<script>alert', false)
            ->assertSee('&lt;script&gt;alert(2)', false)
            ->assertDontSee((string) config('app.key'));

        // And read back on the thank-you page.
        $this->post(route('assessments.submit', 'feedback'), $input)->assertSessionHasNoErrors();
        $response = Response::query()->sole();
        $this->get(route('assessments.result', ['feedback', $response->visit_token]))
            ->assertDontSee('<script>alert', false)
            ->assertSee('&lt;script&gt;alert(2)', false)
            ->assertDontSee((string) config('app.key'));
    }

    #[Test]
    public function the_control_panel_lists_the_quotes_and_can_take_one_back(): void
    {
        $response = $this->answer(['quote' => '1']);

        $this->actingAsCpUser('reader@example.com', ['view assessments', 'view assessment responses']);

        $this->get(cp_route('assessments.quotes.index'))->assertOk()->assertInertia(fn ($page) => $page
            ->component('assessments::Assessments/Quotes', false)
            ->has('quotes', 1)
            ->where('quotes.0.name', 'Sina')
            ->where('quotes.0.text', 'The first answer.'));

        $this->post(cp_route('assessments.quotes.revoke', $response->id))->assertRedirect();

        $this->assertCount(0, Assessments::quotes());
    }

    #[Test]
    public function an_editor_saves_a_survey_without_levels(): void
    {
        $this->actingAsCpUser('editor@example.com', ['view assessments', 'edit assessments']);

        $this->post(cp_route('assessments.store'), [
            'title' => 'Workshop',
            'handle' => 'workshop',
            'kind' => 'survey',
            'published' => true,
            'collect' => ['name' => 'optional', 'email' => 'optional', 'quote' => 'You may quote me.'],
            'questions' => [
                ['text' => 'What changed?', 'type' => 'text', 'required' => false, 'quotable' => true, 'options' => []],
            ],
            'scoring' => [],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $survey = Assessments::find('workshop');

        $this->assertTrue($survey->isSurvey());
        $this->assertSame('You may quote me.', $survey->quoteText());
        $this->assertFalse($survey->questions[0]->required);
        $this->assertTrue($survey->questions[0]->quotable);
    }

    #[Test]
    public function the_export_says_which_answers_may_be_quoted(): void
    {
        $response = $this->answer(['quote' => '1']);
        $this->actingAsCpUser('reader@example.com', ['view assessments', 'view assessment responses']);

        $lastCell = function () use ($response): string {
            $csv = $this->get(cp_route('assessments.responses.export', $response->assessment_id))->streamedContent();
            $lines = explode("\n", trim($csv));
            $cells = str_getcsv($lines[1], ';', '"', '\\');

            return (string) end($cells);
        };

        $this->assertSame(__('assessments::messages.yes'), $lastCell());

        Assessments::revokeQuote($response);

        $this->assertSame(__('assessments::messages.no'), $lastCell());
    }
}
