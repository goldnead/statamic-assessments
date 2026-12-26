<?php

namespace Goldnead\Assessments\Support;

use Goldnead\Assessments\Models\Assessment;
use Goldnead\Assessments\Models\Invitation;
use Goldnead\Assessments\Models\Question;
use Goldnead\Assessments\Models\Response;
use Illuminate\Contracts\View\View as ViewContract;
use Statamic\View\View;

/**
 * The public pages: what a template gets, and how it is wrapped.
 *
 * Templates are Antlers and rendered through Statamic's own `View`, so the
 * cascade (`site`, `csrf_field`, the globals) is there and the site's layout
 * wraps the page. When the site has no layout of that name the addon's own
 * plain shell is used — a fresh install sees a working page before anybody
 * has written one.
 */
class Page
{
    /**
     * Everything the form template needs, under one key and flat.
     *
     * @return array<string, mixed>
     */
    public static function formContext(Assessment $assessment, bool $preview = false, ?Invitation $invitation = null): array
    {
        // What the visitor had chosen when a validation error sent them back,
        // resolved here so the template compares nothing itself: Antlers'
        // loose `==` would read a missing answer as option 0 and pre-tick it.
        $old = (array) old('answers', []);

        $chosen = function (Question $question, int|string $value) use ($old): bool {
            $answer = $old[(string) $question->id] ?? null;

            if (is_array($answer)) {
                return in_array((string) $value, array_map('strval', $answer), true);
            }

            return $answer !== null && (string) $answer === (string) $value;
        };

        return [
            'handle' => $assessment->handle,
            'title' => $assessment->title,
            'intro' => $assessment->intro,
            'outro' => $assessment->outro,
            'name_mode' => $assessment->nameMode(),
            // The permission to quote needs a first name, so the field is there.
            'ask_name' => $assessment->nameMode() !== 'off' || $assessment->quoteText() !== null,
            'name_required' => $assessment->nameMode() === 'required',
            'name' => self::typed(old('name', $invitation?->name)),
            'ask_email' => ! $invitation?->isPersonal(),
            'email_required' => $assessment->emailRequired(),
            'email' => self::typed(old('email')),
            'is_survey' => $assessment->isSurvey(),
            'invitation' => $invitation?->token,
            // Ticked only by the visitor's own click, sent back by an error.
            'quote_text' => $assessment->quoteText(),
            'quote_checked' => (bool) old('quote'),
            'questions' => $assessment->questions->map(fn (Question $question) => [
                'id' => $question->id,
                'field' => 'answers['.$question->id.']',
                'text' => $question->text,
                'help' => $question->help,
                'type' => $question->type,
                'is_single' => $question->type === 'single',
                'is_multi' => $question->type === 'multi',
                'is_scale' => $question->type === 'scale',
                'is_text' => $question->type === 'text',
                'may_be_empty' => $question->mayBeEmpty(),
                'max_length' => Question::TEXT_MAX,
                'value' => $question->type === 'text' ? self::typed($old[(string) $question->id] ?? null) : '',
                'options' => collect($question->optionList())->map(fn ($option, $index) => [
                    'index' => $index,
                    'label' => $option['label'],
                    'checked' => $chosen($question, $index),
                ])->values()->all(),
                'min' => $question->min,
                'max' => $question->max,
                'steps' => $question->type === 'scale' && $question->max >= $question->min
                    ? collect(range((int) $question->min, (int) $question->max))->map(fn ($value) => [
                        'value' => $value,
                        'checked' => $chosen($question, $value),
                    ])->all()
                    : [],
            ])->values()->all(),
            'action' => route('assessments.submit', $assessment->handle),
            'url' => route('assessments.show', $assessment->handle),
            'preview' => $preview,
            // As strings: Antlers cannot loop over Laravel's own error bag.
            'errors' => array_map(e(...), session('errors')?->all() ?? []),
            'styles' => config('assessments.styles', true),
        ];
    }

    /**
     * What a visitor typed, as text and never as markup.
     *
     * Escaped here and not in the template: Antlers prints a variable as it
     * is, and a site's own copy of the template must not have to know that.
     */
    protected static function typed(mixed $value): string
    {
        return is_scalar($value) ? e((string) $value) : '';
    }

    /**
     * @param  list<array{question: string, type: string, answer: string, points: int, quotable?: bool}>  $answers
     * @return array<string, mixed>
     */
    public static function resultContext(Response $response, array $answers): array
    {
        $assessment = $response->assessment;
        $level = $response->level();

        return [
            'handle' => $assessment->handle,
            'title' => $assessment->title,
            'outro' => $assessment->outro,
            // Not the address. The result URL is permanent and gets passed
            // around; whoever opens it should see a result, not whose it is.
            'name' => self::typed($response->name),
            'is_survey' => $assessment->isSurvey(),
            'quote_allowed' => $response->mayBeQuoted(),
            'quote_revoked' => $response->quote_revoked_at !== null,
            'quote_text' => self::typed($response->quote_text),
            'quote_revoke_url' => route('assessments.quote.revoke', [$assessment->handle, $response->visit_token]),
            'score' => $response->score,
            'result_key' => $level['key'] ?? null,
            'result_label' => $level['label'] ?? null,
            'result_text' => $level['text'] ?? null,
            'answers' => array_map(fn (array $row) => ['answer' => self::typed($row['answer'])] + $row, $answers),
            // So a published copy of the result template can send the visitor
            // on to a page of the site's own with `?r={{ token }}`, where
            // `{{ assessments:result }}` shows the same result.
            'token' => $response->visit_token,
            'url' => route('assessments.show', $assessment->handle),
            'styles' => config('assessments.styles', true),
        ];
    }

    /**
     * The whole context under one key, plus `title` for the layout's `<title>`.
     *
     * Nothing else goes into the cascade flat. `View::gatherData()` merges
     * the data handed here *over* the cascade, so a flat `url` or `name`
     * would silently overwrite the site's own variables of that name inside
     * the layout — the funnels addon shipped exactly that bug once.
     *
     * @param  array<string, mixed>  $context
     */
    public static function render(string $template, array $context): ViewContract|View
    {
        $layout = (string) config('assessments.layout', 'layout');

        return View::make($template, [
            'title' => $context['title'] ?? null,
            'assessment' => $context,
        ])->layout(view()->exists($layout) ? $layout : 'assessments::layout');
    }
}
