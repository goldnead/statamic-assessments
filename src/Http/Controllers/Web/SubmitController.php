<?php

namespace Goldnead\Assessments\Http\Controllers\Web;

use Goldnead\Assessments\AssessmentsManager;
use Goldnead\Assessments\Models\Assessment;
use Goldnead\Assessments\Models\Invitation;
use Goldnead\Assessments\Models\Question;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The form endpoint. Opened by strangers, so it validates against the
 * questions as they are now and says as little as possible.
 *
 * Nothing the client sends becomes an identifier: the result token is minted
 * on the server, and the same address may answer as often as it likes — every
 * answer is its own response and its own event. Only a personal invitation is
 * answered once; see {@see AssessmentsManager::submit()}.
 */
class SubmitController
{
    public function __construct(protected AssessmentsManager $assessments) {}

    public function __invoke(Request $request, string $handle)
    {
        $assessment = $this->assessments->find($handle);

        abort_unless($assessment !== null && $assessment->published, 404);

        // A filled honeypot gets a believable answer and nothing else.
        if ($request->filled('website')) {
            return redirect()->to(route('assessments.show', $assessment->handle));
        }

        $invitation = null;

        if ($request->filled('invitation')) {
            $invitation = $this->assessments->invitation($assessment, (string) $request->string('invitation'));
            abort_if($invitation === null, 404);
        }

        // A browser counts a line break as one character and sends two.
        if (is_array($answers = $request->input('answers'))) {
            $request->merge(['answers' => array_map(fn ($answer) => is_string($answer) ? str_replace("\r\n", "\n", $answer) : $answer, $answers)]);
        }

        $data = $request->validate($this->rules($assessment, $request, $invitation), [], $this->attributes($assessment));

        $response = $this->assessments->submit(
            $assessment,
            $data['email'] ?? null,
            $data['name'] ?? null,
            $data['answers'] ?? [],
            $request->boolean('quote'),
            $invitation,
        );

        $level = $response->level();

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'data' => [
                    'score' => $response->score,
                    'result_key' => $response->result_key,
                    'result_label' => $level['label'] ?? null,
                    'result_url' => route('assessments.result', [$assessment->handle, $response->visit_token]),
                    'redirect' => $level['redirect'] ?? null,
                ],
            ]);
        }

        if (! empty($level['redirect'])) {
            return redirect()->away($level['redirect']);
        }

        return redirect()->to(route('assessments.result', [$assessment->handle, $response->visit_token]));
    }

    /**
     * One rule set per question, from the question itself. Every question with
     * points is required: a skipped one would silently count as zero and the
     * level would say something the visitor did not answer for.
     *
     * @return array<string, mixed>
     */
    protected function rules(Assessment $assessment, Request $request, ?Invitation $invitation): array
    {
        // A quote is signed with a first name, so the permission needs one.
        $quoting = $request->boolean('quote') && $assessment->quoteText() !== null;

        $rules = [
            // `strict` rejects what a mail server would; the pattern insists
            // on a dot in the domain, which RFC-valid `name@localhost` lacks
            // and no address that can receive a result ever has.
            'email' => [$assessment->emailRequired() ? 'required' : 'nullable', 'email:rfc,strict', 'regex:/^[^@\s]+@[^@\s]+\.[^@\s]+$/', 'max:191'],
            'name' => [$quoting || $assessment->nameMode() === 'required' ? 'required' : 'nullable', 'string', 'max:191'],
            'answers' => ['required', 'array'],
        ];

        // A personal invitation knows the address; the form does not ask.
        if ($invitation?->isPersonal()) {
            unset($rules['email']);
        }

        foreach ($assessment->questions as $question) {
            $key = 'answers.'.$question->id;
            $last = max(0, count($question->optionList()) - 1);

            match ($question->type) {
                Question::TYPE_SINGLE => $rules[$key] = ['required', 'integer', 'between:0,'.$last],
                Question::TYPE_MULTI => [
                    $rules[$key] = ['required', 'array', 'min:1'],
                    $rules[$key.'.*'] = ['integer', 'between:0,'.$last, 'distinct'],
                ],
                Question::TYPE_SCALE => $rules[$key] = ['required', 'integer', 'between:'.(int) $question->min.','.(int) $question->max],
                Question::TYPE_TEXT => $rules[$key] = [$question->mayBeEmpty() ? 'nullable' : 'required', 'string', 'max:'.Question::TEXT_MAX],
                default => null,
            };
        }

        return $rules;
    }

    /**
     * So a validation message names the question, not `answers.14`.
     *
     * @return array<string, string>
     */
    protected function attributes(Assessment $assessment): array
    {
        $attributes = [
            'email' => __('assessments::messages.field_email'),
            'name' => __('assessments::messages.'.($assessment->isSurvey() ? 'field_first_name' : 'field_name')),
        ];

        foreach ($assessment->questions as $question) {
            // In quotation marks: a question ends in a question mark, and a
            // message is a sentence around it.
            $name = __('assessments::messages.question_quoted', ['question' => Str::limit($question->text, 60)]);
            $attributes['answers.'.$question->id] = $name;
            $attributes['answers.'.$question->id.'.*'] = $name;
        }

        return $attributes;
    }
}
