<?php

namespace Goldnead\Assessments\Tests\Feature;

use Goldnead\Assessments\Events\AssessmentInvited;
use Goldnead\Assessments\Facades\Assessments;
use Goldnead\Assessments\Integrations\Automations\Triggers\AssessmentCompletedTrigger;
use Goldnead\Assessments\Integrations\Automations\Triggers\AssessmentInvitedTrigger;
use Goldnead\Assessments\Models\Invitation;
use Goldnead\Assessments\Models\Response;
use Goldnead\Assessments\Tests\TestCase;
use Goldnead\Coaching\Events\SessionCompleted;
use Goldnead\Coaching\Models\CoachingPackagePurchase;
use Goldnead\Coaching\Models\CoachingSession;
use Goldnead\Coaching\Models\CoachingStudent;
use Goldnead\Leadhub\Models\Contact;
use Goldnead\StatamicAutomations\Engine\TriggerDispatcher;
use Goldnead\StatamicAutomations\Facades\Automations;
use Goldnead\Suppression\Contracts\Gate;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * Who is asked, and how often: once per package or workshop, never somebody
 * who opted out.
 */
class InvitationTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__.'/../Fakes/leadhub-contact.php';
        require_once __DIR__.'/../Fakes/suppression-gate.php';
        require_once __DIR__.'/../Fakes/automations-contracts.php';
        require_once __DIR__.'/../Fakes/coaching.php';

        Automations::$registered = [];
        TriggerDispatcher::$dispatched = [];

        parent::setUp();

        Schema::create('leadhub_contacts', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('brand_id');
            $table->string('email_normalized');
            $table->boolean('do_not_contact')->default(false);
        });
        Schema::create('coaching_students', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->nullable();
            $table->string('user_email')->nullable();
        });
        Schema::create('coaching_package_purchases', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('brand_id');
            $table->unsignedBigInteger('student_id');
            $table->string('status');
        });
    }

    protected function gate(bool|RuntimeException $answer): void
    {
        $this->app->instance(Gate::class, new class($answer) implements Gate
        {
            public function __construct(protected bool|RuntimeException $answer) {}

            public function isSuppressed(string $email, ?int $brandId = null): bool
            {
                return $this->answer instanceof RuntimeException ? throw $this->answer : $this->answer;
            }
        });
    }

    protected function finishSession(string $status = 'completed', ?string $email = 'anna@example.com', ?CoachingPackagePurchase $purchase = null): CoachingPackagePurchase
    {
        $purchase ??= CoachingPackagePurchase::query()->create([
            'brand_id' => app('brand-context')->currentId(),
            'student_id' => CoachingStudent::query()->create(['name' => 'Anna Beispiel', 'email' => $email])->id,
            'status' => $status,
        ]);

        event(new SessionCompleted(new CoachingSession(['package_purchase_id' => $purchase->id])));

        return $purchase;
    }

    #[Test]
    public function the_same_package_is_asked_exactly_once(): void
    {
        Event::fake([AssessmentInvited::class]);
        $survey = $this->makeSurvey();

        $first = Assessments::invite($survey, 'package:1', 'anna@example.com', 'Anna');
        $second = Assessments::invite($survey, 'package:1', 'anna@example.com', 'Anna');

        $this->assertTrue($first->is($second));
        $this->assertSame(1, Invitation::query()->count());
        Event::assertDispatchedTimes(AssessmentInvited::class, 1);

        $this->assertNotNull(Assessments::invite($survey, 'package:2', 'anna@example.com', 'Anna'));
        $this->assertSame(2, Invitation::query()->count());
    }

    #[Test]
    public function nobody_on_the_suppression_list_is_asked(): void
    {
        Event::fake([AssessmentInvited::class]);
        $this->gate(true);

        $this->assertNull(Assessments::invite($this->makeSurvey(), 'package:1', 'anna@example.com'));
        $this->assertSame(0, Invitation::query()->count());
        Event::assertNotDispatched(AssessmentInvited::class);
    }

    #[Test]
    public function a_check_that_fails_counts_as_opted_out(): void
    {
        $this->gate(new RuntimeException('down'));

        $this->assertNull(Assessments::invite($this->makeSurvey(), 'package:1', 'anna@example.com'));
        $this->assertSame(0, Invitation::query()->count());
    }

    #[Test]
    public function a_contact_that_unsubscribed_is_not_asked(): void
    {
        $this->gate(false);
        $survey = $this->makeSurvey();
        Contact::query()->create(['brand_id' => $survey->brand_id, 'email_normalized' => 'anna@example.com', 'do_not_contact' => true]);

        $this->assertNull(Assessments::invite($survey, 'package:1', ' Anna@Example.com '));
        $this->assertNotNull(Assessments::invite($survey, 'package:2', 'bea@example.com'));
    }

    #[Test]
    public function the_last_session_of_a_package_asks_and_an_earlier_one_does_not(): void
    {
        config()->set('assessments.invitations.coaching_package', 'feedback');
        $this->makeSurvey();

        $this->finishSession('active');
        $this->assertSame(0, Invitation::query()->count());

        $purchase = $this->finishSession('completed');
        // Reopened and closed again: the same package.
        $this->finishSession(purchase: $purchase);

        $invitation = Invitation::query()->sole();
        $this->assertSame('anna@example.com', $invitation->email);
        $this->assertSame('Anna', $invitation->name);
        $this->assertSame('coaching_package:'.$purchase->id, $invitation->reference);
    }

    #[Test]
    public function nothing_happens_while_the_switch_is_off_or_the_survey_is_a_draft(): void
    {
        $survey = $this->makeSurvey();

        // Off is what a fresh install has.
        $this->finishSession();
        $this->assertSame(0, Invitation::query()->count());

        config()->set('assessments.invitations.coaching_package', 'feedback');
        $this->finishSession(email: null);
        $this->assertSame(0, Invitation::query()->count());

        $survey->update(['published' => false]);
        $this->finishSession();
        $this->assertSame(0, Invitation::query()->count());
    }

    #[Test]
    public function an_invitation_starts_an_automation_and_a_shared_link_does_not(): void
    {
        $survey = $this->makeSurvey();

        $invitation = Assessments::invite($survey, 'package:1', 'anna@example.com', 'Anna');
        Assessments::invite($survey, 'workshop:1', label: 'Workshop in May');

        $this->assertContains(AssessmentInvitedTrigger::class, Automations::$registered);
        $this->assertCount(1, TriggerDispatcher::$dispatched);
        $this->assertSame('assessments.invited', TriggerDispatcher::$dispatched[0]['handle']);

        $trigger = new AssessmentInvitedTrigger;
        $event = TriggerDispatcher::$dispatched[0]['event'];

        $this->assertTrue($trigger->matches($event, ['assessment' => 'feedback']));
        $this->assertFalse($trigger->matches($event, ['assessment' => 'other']));
        $this->assertSame($invitation->url(), $trigger->buildContext($event, [])->get('invitation.url'));
    }

    #[Test]
    public function a_survey_starts_only_the_automations_that_name_it(): void
    {
        $event = ['response' => Assessments::submit($this->makeSurvey(), 'anna@example.com', 'Anna', [])];
        $trigger = new AssessmentCompletedTrigger;

        // "Any assessment" was set up for results with points and levels.
        $this->assertFalse($trigger->matches($event, []));
        $this->assertTrue($trigger->matches($event, ['assessment' => 'feedback']));
    }

    #[Test]
    public function a_personal_link_is_answered_once(): void
    {
        $survey = $this->makeSurvey();
        $invitation = Assessments::invite($survey, 'package:1', 'anna@example.com', 'Anna');

        $this->get($invitation->url())->assertOk()->assertSee('value="Anna"', false)->assertDontSee('name="email"', false);

        // The address comes from the invitation, whatever the form says.
        $input = $this->surveyInput($survey, ['email' => 'other@example.com', 'invitation' => $invitation->token]);
        $this->post(route('assessments.submit', 'feedback'), $input)->assertRedirect();
        $this->post(route('assessments.submit', 'feedback'), $input)->assertRedirect();

        $response = Response::query()->sole();
        $this->assertSame('anna@example.com', $response->email);
        $this->assertNotNull($invitation->fresh()->answered_at);

        // Opened again, the link leads to the answer, where the permission can be taken back.
        $this->get($invitation->url())->assertRedirect(route('assessments.result', ['feedback', $response->visit_token]));
    }

    #[Test]
    public function a_shared_link_takes_many_answers_and_keeps_the_workshops_apart(): void
    {
        $survey = $this->makeSurvey();
        $may = Assessments::invite($survey, 'workshop:1', label: 'Workshop in May');

        foreach (['a@example.com', 'b@example.com'] as $email) {
            $this->post(route('assessments.submit', 'feedback'), $this->surveyInput($survey, ['email' => $email, 'invitation' => $may->token]))->assertRedirect();
        }

        $this->post(route('assessments.submit', 'feedback'), $this->surveyInput($survey, ['email' => 'c@example.com']))->assertRedirect();

        $this->assertSame(2, Response::query()->where('invitation_id', $may->id)->count());
        $this->assertSame(3, Response::query()->count());
    }

    #[Test]
    public function a_link_of_another_survey_or_an_unknown_one_is_refused(): void
    {
        $survey = $this->makeSurvey();
        $other = Assessments::invite($this->makeSurvey(['handle' => 'other']), 'package:1', 'anna@example.com');

        foreach ([$other->token, str_repeat('x', 40)] as $token) {
            $this->get(route('assessments.show', ['feedback', 'i' => $token]))->assertNotFound();
            $this->post(route('assessments.submit', 'feedback'), $this->surveyInput($survey, ['invitation' => $token]))->assertNotFound();
        }

        $this->assertSame(0, Response::query()->count());
    }

    #[Test]
    public function the_control_panel_makes_a_link_for_a_workshop_and_lists_it(): void
    {
        $survey = $this->makeSurvey();
        $this->actingAsCpUser('editor@example.com', ['view assessments', 'edit assessments', 'view assessment responses']);

        $this->post(cp_route('assessments.invitations.store', $survey->id), ['label' => ''])->assertSessionHasErrors('label');
        $this->post(cp_route('assessments.invitations.store', $survey->id), ['label' => 'Workshop in May'])->assertRedirect();
        // The same workshop typed twice stays one link.
        $this->post(cp_route('assessments.invitations.store', $survey->id), ['label' => 'Workshop in May'])->assertRedirect();

        $invitation = Invitation::query()->sole();
        $this->assertNull($invitation->email);

        $this->get(cp_route('assessments.invitations.index', $survey->id))->assertOk()->assertInertia(fn ($page) => $page
            ->component('assessments::Assessments/Invitations', false)
            ->where('invitations.0.label', 'Workshop in May')
            ->where('invitations.0.url', $invitation->url()));
    }

    #[Test]
    public function a_student_with_a_login_is_asked_at_the_address_of_the_login(): void
    {
        config()->set('assessments.invitations.coaching_package', 'feedback');
        $this->makeSurvey();
        $student = CoachingStudent::query()->create(['name' => 'Anna Beispiel', 'email' => null, 'user_email' => 'login@example.com']);

        $this->finishSession(purchase: CoachingPackagePurchase::query()->create([
            'brand_id' => app('brand-context')->currentId(), 'student_id' => $student->id, 'status' => 'completed',
        ]));

        $this->assertSame('login@example.com', Invitation::query()->sole()->email);
    }

    #[Test]
    public function a_failed_check_is_reported_without_the_address(): void
    {
        Exceptions::fake();
        $this->gate(new RuntimeException('select * from list where email = anna@example.com'));

        Assessments::invite($this->makeSurvey(), 'package:1', 'anna@example.com');

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn (RuntimeException $e) => ! str_contains((string) $e, 'anna@') && str_contains($e->getMessage(), 'RuntimeException'));
    }

    #[Test]
    public function an_answered_link_still_leads_to_the_answer_once_the_survey_is_offline(): void
    {
        $survey = $this->makeSurvey();
        $answered = Assessments::invite($survey, 'package:1', 'anna@example.com');
        $open = Assessments::invite($survey, 'package:2', 'bea@example.com');
        $response = Assessments::submit($survey, null, 'Anna', [], true, $answered);

        $survey->update(['published' => false]);

        $this->get($answered->url())->assertRedirect(route('assessments.result', ['feedback', $response->visit_token]));
        $this->get($open->url())->assertNotFound();
    }

    #[Test]
    public function a_reader_does_not_see_the_links_that_answer_for_somebody(): void
    {
        $survey = $this->makeSurvey();
        Assessments::invite($survey, 'workshop:1', label: 'Workshop in May');
        Assessments::invite($survey, 'package:1', 'anna@example.com', 'Anna');

        $this->actingAsCpUser('reader@example.com', ['view assessments', 'view assessment responses']);

        $this->get(cp_route('assessments.invitations.index', $survey->id))->assertOk()->assertInertia(fn ($page) => $page
            ->where('invitations.0.email', 'anna@example.com')
            ->where('invitations.0.url', null)
            ->whereNot('invitations.1.url', null));
    }

    #[Test]
    public function an_editor_erases_what_is_stored_about_one_person(): void
    {
        $survey = $this->makeSurvey();
        $answered = Assessments::invite($survey, 'package:1', 'anna@example.com', 'Anna');
        $open = Assessments::invite($survey, 'package:2', 'bea@example.com', 'Bea');
        $group = Assessments::invite($survey, 'workshop:1', label: 'Workshop in May');
        $personal = Assessments::submit($survey, null, 'Anna', [], false, $answered);
        $shared = Assessments::submit($survey, 'cleo@example.com', 'Cleo', [], false, $group);

        $this->actingAsCpUser('editor@example.com', ['view assessments', 'edit assessments', 'view assessment responses']);

        // An answer takes the personal request it came from with it, a shared link stays.
        $this->delete(cp_route('assessments.responses.destroy', $personal->id))->assertRedirect();
        $this->delete(cp_route('assessments.responses.destroy', $shared->id))->assertRedirect();
        $this->assertSame(0, Response::query()->count());
        $this->assertSame([$open->id, $group->id], Invitation::query()->orderBy('id')->pluck('id')->all());

        $this->delete(cp_route('assessments.invitations.destroy', $open->id))->assertRedirect();
        // Answers may hang on a shared link; it names nobody.
        $this->delete(cp_route('assessments.invitations.destroy', $group->id))->assertNotFound();
        $this->assertSame([$group->id], Invitation::query()->pluck('id')->all());
    }

    #[Test]
    public function a_reader_erases_nothing(): void
    {
        $survey = $this->makeSurvey();
        $invitation = Assessments::invite($survey, 'package:1', 'anna@example.com');
        $response = Assessments::submit($survey, null, 'Anna', [], false, $invitation);

        $this->actingAsCpUser('reader@example.com', ['view assessments', 'view assessment responses']);

        $this->deleteJson(cp_route('assessments.responses.destroy', $response->id))->assertForbidden();
        $this->deleteJson(cp_route('assessments.invitations.destroy', $invitation->id))->assertForbidden();
        $this->assertSame(1, Response::query()->count());
        $this->assertSame(1, Invitation::query()->count());
    }

    #[Test]
    public function deleting_the_survey_takes_its_links_with_it(): void
    {
        $survey = $this->makeSurvey();
        Assessments::invite($survey, 'package:1', 'anna@example.com');

        $survey->delete();

        $this->assertSame(0, Invitation::query()->count());
    }
}
