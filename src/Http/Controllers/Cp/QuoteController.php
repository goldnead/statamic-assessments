<?php

namespace Goldnead\Assessments\Http\Controllers\Cp;

use Goldnead\Assessments\AssessmentsManager;
use Goldnead\Assessments\Models\Response;
use Goldnead\Assessments\Support\Setup;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Statamic\CP\Column;

/**
 * The quotes somebody allowed, and nothing else. A list to pick from: nothing
 * on it is published by this addon, and there is no tag that would.
 */
class QuoteController extends Controller
{
    public function __construct(protected AssessmentsManager $assessments) {}

    public function index(Request $request)
    {
        $this->authorizeOrFail($request, 'view assessment responses');

        $title = __('assessments::messages.quotes');

        if ($setup = Setup::guard($title, 'assessments', 'assessment_questions', 'assessment_responses')) {
            return $setup;
        }

        return Inertia::render('assessments::Assessments/Quotes', [
            'title' => $title,
            'quotes' => $this->assessments->quotes()->map(fn (Response $response) => [
                'id' => $response->id,
                'text' => implode("\n\n", $response->quotes()),
                'name' => $response->name,
                'assessment' => $response->assessment?->title,
                'permission' => $response->quote_text,
                'created_at' => $response->quote_consent_at?->toIso8601String(),
                'date' => $response->quote_consent_at?->isoFormat('L'),
                'revoke_url' => cp_route('assessments.quotes.revoke', $response->id),
            ])->values()->all(),
            'columns' => [
                Column::make('text')->label(__('assessments::messages.column_quote')),
                Column::make('name')->label(__('assessments::messages.column_first_name')),
                Column::make('assessment')->label(__('assessments::messages.column_title')),
                Column::make('date')->label(__('assessments::messages.column_permission_since')),
            ],
            'indexUrl' => cp_route('assessments.index'),
        ]);
    }

    /** For a permission taken back by mail or in person. */
    public function revoke(Request $request, int $response)
    {
        $this->authorizeOrFail($request, 'view assessment responses');

        $record = Response::query()->find($response);
        abort_if($record === null, 404);

        $this->assessments->revokeQuote($record);

        return back()->with('success', __('assessments::messages.quote_revoked'));
    }
}
