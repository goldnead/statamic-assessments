<?php

namespace Goldnead\Assessments\Integrations;

use Goldnead\Assessments\AssessmentsManager;
use Goldnead\Assessments\Models\Assessment;
use Goldnead\Assessments\Models\Response;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The optional path from a completed assessment to a contact.
 *
 * Off unless the sibling is installed and the site left the switch on. The
 * address becomes a contact **without consent**: answering a questionnaire is
 * not agreeing to mail, and the result is written as a timeline event the
 * site can act on with a tag, a sequence or an automation.
 *
 * Two rules this family learned the hard way: `class_exists` on the facade
 * actually called, and never `method_exists()` on a facade class — it
 * declares none of what it forwards, so the probe is always false. The object
 * behind it is asked instead.
 */
class LeadHubBridge
{
    protected const FACADE = '\Goldnead\Leadhub\Facades\LeadHub';

    public const EVENT_TYPE = 'assessment.completed';

    /** Set once the switch is on but the sibling is missing; logged once per process. */
    protected bool $unavailableLogged = false;

    public function __construct(protected AssessmentsManager $assessments) {}

    public function available(): bool
    {
        if (! config('assessments.integrations.leadhub', true)) {
            return false;
        }

        $facade = self::FACADE;

        if (! class_exists($facade)) {
            return $this->unavailable('the goldnead/statamic-leadhub package is not installed');
        }

        try {
            $root = $facade::getFacadeRoot();
        } catch (Throwable) {
            return $this->unavailable('the LeadHub facade does not resolve');
        }

        if (is_object($root) && method_exists($root, 'ingest')) {
            return true;
        }

        return $this->unavailable('the LeadHub facade has no ingest() method');
    }

    /**
     * The switch is on, so the site expects the handover, and it cannot happen.
     * Logged once, not per call: `available()` runs on every submit.
     */
    protected function unavailable(string $reason): bool
    {
        if (! $this->unavailableLogged) {
            $this->unavailableLogged = true;

            Log::info('statamic-assessments: LeadHub handover is switched on but unavailable; responses are stored without a contact. '.$reason.'.');
        }

        return false;
    }

    /**
     * The answers to surveys on LeadHub's contact screen, read from here each
     * time. The timeline only notes that somebody answered: a copy of the
     * words there would outlive the answer that was deleted here.
     *
     * Asks the facade root itself instead of {@see available()}, which would
     * log a missing sibling on every request.
     */
    public function registerPanel(): void
    {
        $facade = self::FACADE;

        if (! class_exists($facade)) {
            return;
        }

        $root = rescue(fn () => $facade::getFacadeRoot(), null, false);

        if (is_object($root) && method_exists($root, 'registerContactPanel')) {
            $root->registerContactPanel('assessments.surveys', fn (mixed $contact): ?array => $this->panel($contact));
        }
    }

    /** @return array{heading: string, rows: list<array<string, mixed>>}|null */
    protected function panel(mixed $contact): ?array
    {
        $email = mb_strtolower(trim((string) data_get($contact, 'email')));

        if ($email === ''
            || ! config('assessments.integrations.leadhub', true)
            || ! auth()->user()?->can('view assessment responses')) {
            return null;
        }

        $rows = [];

        $responses = Response::query()
            ->with('assessment')
            ->where('email', $email)
            ->whereHas('assessment', fn ($query) => $query->where('kind', Assessment::KIND_SURVEY))
            ->latest('id')
            ->limit(5)
            ->get();

        foreach ($responses as $response) {
            $rows[] = [
                'label' => $response->assessment->title,
                'url' => cp_route('assessments.responses.index', $response->assessment_id),
                'meta' => $response->created_at?->isoFormat('L'),
            ];

            foreach ($this->assessments->readableAnswers($response) as $row) {
                if ($row['answer'] !== '') {
                    $rows[] = ['label' => $row['question'], 'meta' => $row['answer']];
                }
            }
        }

        return $rows === [] ? null : ['heading' => __('assessments::messages.surveys'), 'rows' => $rows];
    }

    /**
     * A failure here never fails the submit. The visitor is looking at their
     * result; the response is already stored either way.
     */
    public function record(Response $response): void
    {
        // A survey may be answered without an address. Then there is no contact.
        if ($response->email === null || ! $this->available()) {
            return;
        }

        $assessment = $response->assessment;
        $level = $response->level();
        $survey = $assessment->isSurvey();

        try {
            $facade = self::FACADE;

            $event = $facade::ingest([
                'email' => $response->email,
                'type' => self::EVENT_TYPE,
                'summary' => $survey ? __('assessments::messages.leadhub_summary_survey', ['title' => $assessment->title]) : __('assessments::messages.leadhub_summary', [
                    'title' => $assessment->title,
                    'level' => $level['label'] ?? '–',
                    'score' => $response->score,
                ]),
                'source' => 'assessment:'.$assessment->handle,
                'source_type' => 'assessment_response',
                'source_id' => $response->getKey(),
                'dedupe_key' => 'assessment:response:'.$response->getKey(),
                'occurred_at' => $response->created_at,
                'payload' => [
                    'assessment' => $assessment->handle,
                    'assessment_title' => $assessment->title,
                ] + ($survey ? [] : [
                    'score' => $response->score,
                    'result_key' => $response->result_key,
                    'result_label' => $level['label'] ?? null,
                    'answers' => $this->assessments->readableAnswers($response),
                ]),
                // A survey asks for a first name, for the quote. It must not
                // replace the full name the contact already has.
                'contact' => $survey ? [] : array_filter(['full_name' => $response->name]),
            ]);

            // The contact the event landed on, if the sibling says. Read
            // loosely: an older release may return nothing or something else.
            $contactId = is_object($event) ? ($event->contact_id ?? null) : null;

            if (is_numeric($contactId)) {
                $response->forceFill(['contact_id' => (int) $contactId])->saveQuietly();
            }
        } catch (Throwable $e) {
            // Logged with the response id only (no address), and reported so
            // the error tracker sees it. No retry: a second ingest could
            // duplicate the event on the sibling's side.
            Log::warning('statamic-assessments: handing the response to LeadHub failed; the response is stored.', [
                'response' => $response->getKey(),
                'exception' => $e::class,
            ]);

            // Not the exception itself: a query error carries address and answers.
            report(new RuntimeException('Handing response '.$response->getKey().' to LeadHub failed: '.$e::class.' ('.$e->getCode().')'));
        }
    }
}
