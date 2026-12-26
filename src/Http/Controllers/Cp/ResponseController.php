<?php

namespace Goldnead\Assessments\Http\Controllers\Cp;

use Goldnead\Assessments\AssessmentsManager;
use Goldnead\Assessments\Models\Assessment;
use Goldnead\Assessments\Models\Response;
use Goldnead\Assessments\Support\Setup;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Statamic\CP\Column;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ResponseController extends Controller
{
    public function __construct(protected AssessmentsManager $assessments) {}

    public function index(Request $request, int $assessment)
    {
        $this->authorizeOrFail($request, 'view assessment responses');

        if ($setup = Setup::guard(__('assessments::messages.nav'), 'assessments', 'assessment_questions', 'assessment_responses')) {
            return $setup;
        }

        $record = Assessment::query()->with('questions')->find($assessment);
        abort_if($record === null, 404);

        $levels = $record->levels();
        $canEdit = $this->userCan($request, 'edit assessments');

        $rows = Response::query()
            ->with('invitation')
            ->where('assessment_id', $record->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->map(fn (Response $response) => [
                'id' => $response->id,
                'email' => $response->email,
                'name' => $response->name,
                'created_at' => $response->created_at?->toIso8601String(),
                'date' => $response->created_at?->isoFormat('L LT'),
                'score' => $response->score,
                'link' => $response->invitation?->label,
                'quote' => __('assessments::messages.'.($response->mayBeQuoted() ? 'yes' : 'no')),
                'result_key' => $response->result_key,
                'result_label' => $response->result_key ? ($levels->byKey($response->result_key)['label'] ?? $response->result_key) : null,
                'result_url' => route('assessments.result', [$record->handle, $response->visit_token]),
                'delete_url' => $canEdit ? cp_route('assessments.responses.destroy', $response->id) : null,
            ])
            ->values()
            ->all();

        return Inertia::render('assessments::Assessments/Responses', [
            'assessment' => [
                'id' => $record->id,
                'title' => $record->title,
                'handle' => $record->handle,
                'total' => Response::query()->where('assessment_id', $record->id)->count(),
            ],
            'responses' => $rows,
            'columns' => [
                Column::make('email')->label(__('assessments::messages.column_email')),
                Column::make('name')->label(__('assessments::messages.column_name')),
                Column::make('date')->label(__('assessments::messages.column_date')),
                Column::make('score')->label(__('assessments::messages.column_score'))->numeric(true),
                ...($record->isSurvey() ? [
                    Column::make('link')->label(__('assessments::messages.column_for')),
                    Column::make('quote')->label(__('assessments::messages.column_may_quote')),
                ] : [
                    Column::make('result_label')->label(__('assessments::messages.column_level')),
                ]),
            ],
            'exportUrl' => cp_route('assessments.responses.export', $record->id),
            'editUrl' => cp_route('assessments.edit', $record->id),
            'indexUrl' => cp_route('assessments.index'),
            'canEdit' => $canEdit,
        ]);
    }

    /** Erase one answer, and the personal request it came from. */
    public function destroy(Request $request, int $response)
    {
        $this->authorizeOrFail($request, 'edit assessments');

        $record = Response::query()->with('invitation')->find($response);
        abort_if($record === null, 404);

        $record->invitation?->isPersonal() ? $record->invitation->erase() : $record->delete();

        return back()->with('success', __('assessments::messages.erased'));
    }

    /**
     * Every response as CSV, one column per question, answers as their labels.
     *
     * Streamed, so a long-running assessment does not build a string of
     * every row before the first byte goes out. A UTF-8 byte-order mark up
     * front, because the file is opened in Excel more often than anywhere
     * else and Excel guesses the encoding wrong without it.
     */
    public function export(Request $request, int $assessment): StreamedResponse
    {
        $this->authorizeOrFail($request, 'view assessment responses');

        $record = Assessment::query()->with('questions')->find($assessment);
        abort_if($record === null, 404);

        $filename = Str::slug($record->handle).'-'.now()->format('Y-m-d').'.csv';

        return response()->streamDownload(function () use ($record) {
            $out = fopen('php://output', 'w');

            if ($out === false) {
                return;
            }

            fwrite($out, "\xEF\xBB\xBF");

            $levels = $record->levels();

            // One column per question, found by its text and not by its
            // position: a response keeps the snapshot of the questions as the
            // visitor saw them, and the editor may have moved, replaced or
            // deleted questions since. Questions that no longer exist get a
            // column of their own at the end rather than shifting answers
            // under the wrong heading.
            $columns = $this->columnKeys($record->questions->pluck('text')->all());

            $responses = fn () => Response::query()
                ->with('invitation')
                ->where('assessment_id', $record->id)
                ->orderBy('created_at')
                ->orderBy('id');

            $responses()->chunk(200, function ($chunk) use ($record, &$columns) {
                foreach ($chunk as $response) {
                    $response->setRelation('assessment', $record);

                    foreach (array_keys($this->answersByColumn($response)) as $key) {
                        if (! in_array($key, $columns, true)) {
                            $columns[] = $key;
                        }
                    }
                }
            });

            // The heading row is a row too: a question text starting with `=`
            // is a formula in a spreadsheet just like a name is.
            fputcsv($out, array_map([self::class, 'cell'], array_merge([
                __('assessments::messages.column_email'),
                __('assessments::messages.column_name'),
                __('assessments::messages.column_date'),
                __('assessments::messages.column_score'),
                __('assessments::messages.column_level_key'),
                __('assessments::messages.column_level'),
            ], $columns, $record->isSurvey() ? [
                __('assessments::messages.column_for'),
                __('assessments::messages.column_may_quote'),
            ] : [])), ';', '"', '\\');

            $responses()->chunk(200, function ($chunk) use ($out, $record, $levels, $columns) {
                foreach ($chunk as $response) {
                    $response->setRelation('assessment', $record);

                    $answers = $this->answersByColumn($response);

                    fputcsv($out, array_map([self::class, 'cell'], array_merge([
                        $response->email,
                        $response->name,
                        $response->created_at?->toDateTimeString(),
                        $response->score,
                        $response->result_key,
                        $response->result_key ? ($levels->byKey($response->result_key)['label'] ?? '') : '',
                    ], array_map(fn ($key) => $answers[$key] ?? '', $columns), $record->isSurvey() ? [
                        $response->invitation?->label,
                        __('assessments::messages.'.($response->mayBeQuoted() ? 'yes' : 'no')),
                    ] : [])), ';', '"', '\\');
                }
            });

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * The answers of one response keyed by their question text; a text that
     * occurs twice gets " (2)", " (3)" and so on, in order. Limit: the snapshot
     * carries no question id, so two questions with the same text that were
     * swapped later cannot be told apart.
     *
     * @return array<string, string>
     */
    protected function answersByColumn(Response $response): array
    {
        $readable = $this->assessments->readableAnswers($response);
        $keys = $this->columnKeys(array_map(fn ($row) => (string) ($row['question'] ?? ''), array_values($readable)));

        $answers = [];

        foreach (array_values($readable) as $index => $row) {
            $answers[$keys[$index]] = (string) ($row['answer'] ?? '');
        }

        return $answers;
    }

    /**
     * @param  list<string>  $texts
     * @return list<string>
     */
    protected function columnKeys(array $texts): array
    {
        $seen = [];
        $keys = [];

        foreach ($texts as $text) {
            $seen[$text] = ($seen[$text] ?? 0) + 1;
            $keys[] = $seen[$text] > 1 ? $text.' ('.$seen[$text].')' : $text;
        }

        return $keys;
    }

    /**
     * A cell a spreadsheet will not execute.
     *
     * Every value here was typed by a stranger — a name, an option label —
     * and the file is opened in Excel. A cell beginning with `=`, `+`, `-`
     * or `@` is a formula there, and `=HYPERLINK(...)` in a name is a phishing
     * link in the editor's spreadsheet. A leading apostrophe makes it text;
     * a tab or carriage return up front is the same trick in another coat.
     */
    public static function cell(mixed $value): string
    {
        $value = (string) $value;

        if ($value !== '' && str_contains("=+-@\t\r", $value[0])) {
            return "'".$value;
        }

        return $value;
    }
}
