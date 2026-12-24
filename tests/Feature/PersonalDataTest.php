<?php

namespace Goldnead\Assessments\Tests\Feature;

use Goldnead\Assessments\Facades\Assessments;
use Goldnead\Assessments\Integrations\Accounts\AssessmentsData;
use Goldnead\Assessments\Models\Assessment;
use Goldnead\Assessments\Models\Invitation;
use Goldnead\Assessments\Models\Response;
use Goldnead\Assessments\Tests\TestCase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Statamic\Facades\User;

/**
 * What the accounts addon asks this one: what is stored about a person, and
 * to delete it with the account.
 */
class PersonalDataTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__.'/../Fakes/accounts.php';

        parent::setUp();
    }

    /** Written directly: who may be asked is the subject of InvitationTest. */
    protected function request(Assessment $survey, string $reference, string $email): Invitation
    {
        return $survey->invitations()->create([
            'brand_id' => $survey->brand_id, 'reference' => $reference, 'email' => $email, 'token' => Str::random(40),
        ]);
    }

    #[Test]
    public function the_accounts_addon_finds_it_under_both_tags(): void
    {
        foreach (['accounts.personal-data', 'accounts.personal-data-erasers'] as $tag) {
            $this->assertInstanceOf(AssessmentsData::class, iterator_to_array($this->app->tagged($tag), false)[0]);
        }
    }

    #[Test]
    public function the_export_holds_the_answers_and_requests_of_that_person_without_a_token(): void
    {
        $survey = $this->makeSurvey();
        $invitation = $this->request($survey, 'package:1', 'anna@example.com');
        $this->post(route('assessments.submit', 'feedback'), $this->surveyInput($survey, ['invitation' => $invitation->token, 'name' => 'Anna', 'quote' => '1']));
        $this->post(route('assessments.submit', 'feedback'), $this->surveyInput($survey, ['email' => 'bea@example.com']));

        $data = (new AssessmentsData)->collect(User::make()->email('Anna@Example.com'));

        $this->assertCount(1, $data['answers']);
        $this->assertCount(1, $data['requests']);
        $this->assertSame('Feedback', $data['answers'][0]['assessment']);
        $this->assertSame('The first answer.', $data['answers'][0]['answers'][1]['answer']);
        $this->assertNotNull($data['answers'][0]['quote_consent_at']);
        $this->assertStringNotContainsString($invitation->token, (string) json_encode($data));
        $this->assertStringNotContainsString(Response::query()->oldest('id')->value('visit_token'), (string) json_encode($data));
    }

    #[Test]
    public function the_export_reads_rows_written_before_the_snapshot_existed(): void
    {
        $survey = $this->makeSurvey();
        $this->post(route('assessments.submit', 'feedback'), $this->surveyInput($survey, ['email' => 'anna@example.com']));
        Response::query()->toBase()->update(['answers_readable' => null]);

        $data = (new AssessmentsData)->collect(User::make()->email('anna@example.com'));

        $this->assertSame('The first answer.', $data['answers'][0]['answers'][1]['answer']);
    }

    #[Test]
    public function deleting_the_account_deletes_answers_and_requests_of_that_person_only(): void
    {
        $survey = $this->makeSurvey();
        Assessments::submit($survey, null, 'Anna', [], true, $this->request($survey, 'package:1', 'anna@example.com'));
        $this->request($survey, 'package:2', 'anna@example.com');
        $bea = Assessments::submit($survey, null, 'Bea', [], true, $this->request($survey, 'package:3', 'bea@example.com'));

        $result = (new AssessmentsData)->erase(User::make()->email('Anna@Example.com'));

        $this->assertSame(['answers' => 1, 'requests' => 2], $result->deleted);
        $this->assertTrue(Response::query()->sole()->is($bea));
        $this->assertSame('bea@example.com', Invitation::query()->sole()->email);
    }
}
