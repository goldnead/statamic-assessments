<?php

namespace Goldnead\Assessments\Http\Controllers\Cp;

use Goldnead\Assessments\AssessmentsManager;
use Goldnead\Assessments\Models\Assessment;
use Goldnead\Assessments\Models\Invitation;
use Goldnead\Assessments\Support\Setup;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Statamic\CP\Column;

/**
 * The links of one assessment: who was asked about what, and a form that makes
 * a link for a group.
 */
class InvitationController extends Controller
{
    public function __construct(protected AssessmentsManager $assessments) {}

    public function index(Request $request, int $assessment)
    {
        $this->authorizeOrFail($request, 'view assessment responses');

        if ($setup = Setup::guard(__('assessments::messages.nav'), 'assessments', 'assessment_invitations', 'assessment_responses')) {
            return $setup;
        }

        $record = Assessment::query()->find($assessment);
        abort_if($record === null, 404);

        // Whoever opens a personal link answers as that person. Reading the
        // answers is no reason to hold it.
        $canEdit = $this->userCan($request, 'edit assessments');

        $rows = $record->invitations()
            ->withCount('responses')
            ->orderByDesc('id')
            ->limit(500)
            ->get()
            ->map(fn (Invitation $invitation) => [
                'id' => $invitation->id,
                'label' => $invitation->label ?? $invitation->name ?? $invitation->email,
                'email' => $invitation->email,
                'url' => $canEdit || ! $invitation->isPersonal() ? $invitation->setRelation('assessment', $record)->url() : null,
                'delete_url' => $canEdit && $invitation->isPersonal() ? cp_route('assessments.invitations.destroy', $invitation->id) : null,
                'responses' => $invitation->responses_count,
                'created_at' => $invitation->created_at?->toIso8601String(),
                'date' => $invitation->created_at?->isoFormat('L'),
            ])
            ->values()
            ->all();

        return Inertia::render('assessments::Assessments/Invitations', [
            'assessment' => [
                'title' => $record->title,
                'published' => $record->published,
                'url' => route('assessments.show', $record->handle),
            ],
            'invitations' => $rows,
            'columns' => [
                Column::make('label')->label(__('assessments::messages.column_for')),
                Column::make('url')->label(__('assessments::messages.column_link')),
                Column::make('responses')->label(__('assessments::messages.column_responses'))->numeric(true),
                Column::make('date')->label(__('assessments::messages.column_date')),
            ],
            'storeUrl' => cp_route('assessments.invitations.store', $record->id),
            'indexUrl' => cp_route('assessments.index'),
            'canEdit' => $canEdit,
        ]);
    }

    public function store(Request $request, int $assessment)
    {
        $this->authorizeOrFail($request, 'edit assessments');

        $record = Assessment::query()->find($assessment);
        abort_if($record === null, 404);

        $data = $request->validate(['label' => ['required', 'string', 'max:150']], [], [
            'label' => __('assessments::messages.column_for'),
        ]);

        $label = trim($data['label']);

        $this->assessments->invite($record, 'label:'.mb_strtolower($label), label: $label);

        return back()->with('success', __('assessments::messages.link_created'));
    }

    /** Erase one person's request. A link for a group names nobody and stays. */
    public function destroy(Request $request, int $invitation)
    {
        $this->authorizeOrFail($request, 'edit assessments');

        $record = Invitation::query()->find($invitation);
        abort_unless($record !== null && $record->isPersonal(), 404);

        $record->erase();

        return back()->with('success', __('assessments::messages.erased'));
    }
}
