<?php

namespace Goldnead\Assessments;

use Goldnead\Assessments\Events\AssessmentCompleted;
use Goldnead\Assessments\Events\AssessmentInvited;
use Goldnead\Assessments\Models\Assessment;
use Goldnead\Assessments\Models\Invitation;
use Goldnead\Assessments\Models\Question;
use Goldnead\Assessments\Models\Response;
use Goldnead\Assessments\Scoring\Levels;
use Goldnead\Assessments\Scoring\Scorer;
use Goldnead\Assessments\Support\OptOut;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * The facade root. Everything the Control Panel, the public routes and a
 * site's own code do with an assessment goes through here, so the scoring
 * and the level rules have exactly one reading.
 */
class AssessmentsManager
{
    public function __construct(protected Scorer $scorer) {}

    public function find(string $handle): ?Assessment
    {
        return Assessment::query()->with('questions')->where('handle', $handle)->first();
    }

    /**
     * Create an assessment with its questions in one go.
     *
     * `questions` is a list of arrays with `text`, `type` and, per type,
     * `options` (`[{label, points}]`) or `min`/`max`/`points_per_step`.
     * `scoring` is the list of levels. The levels are checked for overlap and
     * gaps; a caller that wants a draft with half-built levels leaves
     * `published` off and gets the same check only when it publishes.
     *
     * @param  array<string, mixed>  $attributes
     */
    public function create(array $attributes): Assessment
    {
        $questions = $attributes['questions'] ?? [];
        unset($attributes['questions']);

        $attributes['handle'] = $attributes['handle'] ?? Str::slug((string) ($attributes['title'] ?? ''), '_');

        return DB::transaction(function () use ($attributes, $questions) {
            $assessment = Assessment::query()->create($attributes);

            $this->replaceQuestions($assessment, $questions);
            $this->guardLevels($assessment);

            return $assessment;
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function update(Assessment $assessment, array $attributes): Assessment
    {
        $questions = $attributes['questions'] ?? null;
        unset($attributes['questions'], $attributes['handle']);

        return DB::transaction(function () use ($assessment, $attributes, $questions) {
            $assessment->fill($attributes)->save();

            if ($questions !== null) {
                $this->replaceQuestions($assessment, $questions);
            }

            $this->guardLevels($assessment);

            return $assessment;
        });
    }

    /**
     * What is wrong with the levels of an assessment, as message keys.
     *
     * The achievable range is enforced only for a published assessment. A
     * survey has no levels, so there is nothing to check.
     *
     * @return list<string>
     */
    public function levelProblems(Assessment $assessment): array
    {
        $assessment->loadMissing('questions');

        return $assessment->levels()->problems($assessment->published ? $assessment->scoreRange() : null);
    }

    /**
     * @param  array<int|string, mixed>  $answers
     * @return array{score: int, breakdown: array<int, int>}
     */
    public function score(Assessment $assessment, array $answers): array
    {
        $assessment->loadMissing('questions');

        return $this->scorer->score($assessment, $answers);
    }

    /**
     * Store a completed questionnaire and say so.
     *
     * The answers are expected validated — the controller does that against
     * the questions — and are stored twice: as given, keyed by question id,
     * and as the visitor read them (`answers_readable`), so a question edited
     * or replaced later does not blank an older result.
     *
     * The token is minted here and nowhere else. A client-supplied token would
     * let a second submit collide with the first, and the URL it ends up in
     * is the one thing about a response that has to be unguessable.
     *
     * `$quote` is the ticked permission. It counts only when the assessment
     * asks for one, and the wording is stored with it.
     *
     * A personal invitation is answered once: a second submit gets the first
     * answer back and fires nothing. Its address wins over the one handed in.
     *
     * @param  array<int|string, mixed>  $answers
     */
    public function submit(Assessment $assessment, ?string $email, ?string $name, array $answers, bool $quote = false, ?Invitation $invitation = null): Response
    {
        $assessment->loadMissing('questions');

        $answers = $this->normalizeAnswers($assessment, $answers);
        $result = $this->scorer->score($assessment, $answers);
        $level = $assessment->levels()->forScore($result['score']);
        $quoteText = $quote ? $assessment->quoteText() : null;
        $email = $invitation->email ?? $email;

        $response = DB::transaction(function () use ($assessment, $email, $name, $answers, $result, $level, $quoteText, $invitation) {
            // Claimed in one statement, so two submits at once cannot both win.
            if ($invitation?->isPersonal() && $invitation->newQuery()->whereKey($invitation->getKey())->whereNull('answered_at')->update(['answered_at' => now()]) === 0) {
                return null;
            }

            return $assessment->responses()->create([
                'brand_id' => $assessment->brand_id,
                'invitation_id' => $invitation?->getKey(),
                'email' => $this->filled($email) ? mb_strtolower(trim((string) $email)) : null,
                'name' => $this->filled($name) ? trim((string) $name) : null,
                'answers' => $answers,
                'answers_readable' => $this->readable($assessment, $answers),
                'score' => $result['score'],
                'result_key' => $level['key'] ?? null,
                'visit_token' => Str::random(40),
                'quote_text' => $quoteText,
                'quote_consent_at' => $quoteText !== null ? now() : null,
                'created_at' => now(),
            ]);
        });

        if ($response === null) {
            return $invitation->responses()->with('assessment')->oldest('id')->firstOrFail();
        }

        $response->setRelation('assessment', $assessment);

        AssessmentCompleted::dispatch($response);

        return $response;
    }

    protected function filled(?string $value): bool
    {
        return $value !== null && trim($value) !== '';
    }

    /**
     * Ask somebody, once per `$reference` (one package, one workshop).
     *
     * With an address the link is personal and `AssessmentInvited` fires; that
     * is all, this addon sends nothing. Without one it is a link for a group.
     * Asking twice returns the first invitation and fires nothing.
     *
     * Null when the address opted out, or when that could not be checked.
     */
    public function invite(Assessment $assessment, string $reference, ?string $email = null, ?string $name = null, ?string $label = null): ?Invitation
    {
        $email = $this->filled($email) ? mb_strtolower(trim((string) $email)) : null;

        if ($email !== null && OptOut::applies($email, (int) $assessment->brand_id)) {
            return null;
        }

        // The unique index on (assessment, reference) settles a race.
        $invitation = $assessment->invitations()->firstOrCreate(['reference' => $reference], [
            'brand_id' => $assessment->brand_id,
            'email' => $email,
            'name' => $name,
            'label' => $label,
            'token' => Str::random(40),
        ]);

        $invitation->setRelation('assessment', $assessment);

        if ($invitation->wasRecentlyCreated && $invitation->isPersonal()) {
            AssessmentInvited::dispatch($invitation);
        }

        return $invitation;
    }

    /** The invitation behind a link, if it belongs to this assessment. */
    public function invitation(Assessment $assessment, string $token): ?Invitation
    {
        return $assessment->invitations()->where('token', $token)->first()?->setRelation('assessment', $assessment);
    }

    /**
     * Everything somebody allowed to be quoted, newest first.
     *
     * @return Collection<int, Response>
     */
    public function quotes(): Collection
    {
        return Response::query()
            ->quotable()
            ->with('assessment')
            ->latest('id')
            ->get()
            ->filter(fn (Response $response) => $response->quotes() !== [])
            ->values();
    }

    /** Idempotent: the first moment stays. */
    public function revokeQuote(Response $response): void
    {
        if ($response->mayBeQuoted()) {
            $response->forceFill(['quote_revoked_at' => now()])->save();
        }
    }

    /**
     * The answers of a response, readable: the question, the chosen labels,
     * the points. For the result page, the CSV and the contact timeline.
     *
     * From the snapshot taken at submit time when there is one; computed
     * against the current questions only for rows written before the
     * snapshot existed.
     *
     * @return list<array{question: string, type: string, answer: string, points: int, quotable?: bool}>
     */
    public function readableAnswers(Response $response): array
    {
        if (is_array($response->answers_readable) && $response->answers_readable !== []) {
            return $response->answers_readable;
        }

        return $this->readable($response->assessment, $response->answers ?? []);
    }

    /**
     * @param  array<int|string, mixed>  $answers
     * @return list<array{question: string, type: string, answer: string, points: int, quotable?: bool}>
     */
    protected function readable(Assessment $assessment, array $answers): array
    {
        $assessment->loadMissing('questions');

        $rows = [];

        // PHP normalises numeric string keys to integers, so one lookup by
        // the string form finds the key however it was stored.
        foreach ($assessment->questions as $question) {
            $answer = $answers[(string) $question->id] ?? null;
            $options = $question->optionList();

            $label = match ($question->type) {
                Question::TYPE_SINGLE => is_numeric($answer) ? ($options[(int) $answer]['label'] ?? '') : '',
                Question::TYPE_MULTI => implode(', ', array_map(
                    fn ($index) => is_numeric($index) ? ($options[(int) $index]['label'] ?? '') : '',
                    is_array($answer) ? $answer : []
                )),
                default => $answer === null ? '' : (string) $answer,
            };

            $rows[] = [
                'question' => $question->text,
                'type' => $question->type,
                'answer' => $label,
                'points' => $this->scorer->pointsFor($question, $answer),
            ] + ($question->type === Question::TYPE_TEXT && $question->quotable ? ['quotable' => true] : []);
        }

        return $rows;
    }

    /**
     * Write the questions of an assessment from a list.
     *
     * An entry carrying the `id` of one of the assessment's questions updates
     * that row, so its id — the key every stored response uses — survives
     * the save. Entries without an id are created; questions the list no
     * longer names are deleted. Positions follow list order.
     *
     * @param  iterable<mixed>  $questions
     */
    protected function replaceQuestions(Assessment $assessment, iterable $questions): void
    {
        $existing = $assessment->questions()->get()->keyBy('id');
        $kept = [];
        $position = 0;

        foreach ($questions as $question) {
            if (! is_array($question)) {
                continue;
            }

            $type = (string) ($question['type'] ?? Question::TYPE_SINGLE);

            if (! in_array($type, Question::TYPES, true)) {
                throw new InvalidArgumentException("Unknown question type [{$type}].");
            }

            $min = (int) ($question['min'] ?? 0);
            $max = (int) ($question['max'] ?? 10);

            if ($type === Question::TYPE_SCALE && $min >= $max) {
                throw new InvalidArgumentException("A scale has to end above where it starts ({$min}–{$max}).");
            }

            $attributes = [
                'position' => $position++,
                'text' => (string) ($question['text'] ?? ''),
                'help' => isset($question['help']) && $question['help'] !== '' ? (string) $question['help'] : null,
                'type' => $type,
                'required' => $type !== Question::TYPE_TEXT || (bool) ($question['required'] ?? true),
                'quotable' => $type === Question::TYPE_TEXT && (bool) ($question['quotable'] ?? false),
                'options' => in_array($type, [Question::TYPE_SCALE, Question::TYPE_TEXT], true) ? null : array_values(array_map(
                    fn ($option) => [
                        'label' => (string) (is_array($option) ? ($option['label'] ?? '') : $option),
                        'points' => (int) (is_array($option) ? ($option['points'] ?? 0) : 0),
                    ],
                    (array) ($question['options'] ?? [])
                )),
                'min' => $type === Question::TYPE_SCALE ? $min : null,
                'max' => $type === Question::TYPE_SCALE ? $max : null,
                'points_per_step' => $type === Question::TYPE_SCALE ? (int) ($question['points_per_step'] ?? 1) : null,
            ];

            $id = isset($question['id']) && is_numeric($question['id']) ? (int) $question['id'] : null;

            if ($id !== null && $existing->has($id)) {
                $existing[$id]->fill($attributes)->save();
                $kept[] = $id;

                continue;
            }

            $kept[] = $assessment->questions()->create($attributes)->id;
        }

        $assessment->questions()->whereNotIn('id', $kept)->delete();

        $assessment->unsetRelation('questions');
    }

    protected function guardLevels(Assessment $assessment): void
    {
        $problems = $this->levelProblems($assessment);

        if ($problems !== []) {
            throw new InvalidArgumentException('The result levels are not valid: '.implode(', ', $problems));
        }
    }

    /**
     * Keep only answers to questions that exist, in the shape the type wants.
     *
     * @param  array<int|string, mixed>  $answers
     * @return array<int|string, mixed>
     */
    protected function normalizeAnswers(Assessment $assessment, array $answers): array
    {
        $clean = [];

        foreach ($assessment->questions as $question) {
            $answer = $answers[(string) $question->id] ?? null;

            $clean[(string) $question->id] = match ($question->type) {
                Question::TYPE_MULTI => array_values(array_map('intval', array_filter(
                    is_array($answer) ? $answer : [],
                    fn ($v) => is_numeric($v)
                ))),
                Question::TYPE_TEXT => is_string($answer) && trim($answer) !== '' ? trim($answer) : null,
                default => is_numeric($answer) ? (int) $answer : null,
            };
        }

        return $clean;
    }

    public function levelsOf(Assessment $assessment): Levels
    {
        return $assessment->levels();
    }
}
