<?php

namespace Goldnead\Assessments\Http\Controllers\Web;

use Goldnead\Assessments\AssessmentsManager;
use Goldnead\Assessments\Models\Response;

/**
 * Takes the permission to quote back, by the person who gave it.
 *
 * The result token is the key, the same one that opens the page the button is
 * on. Idempotent: the first moment stays.
 */
class QuoteController
{
    public function __construct(protected AssessmentsManager $assessments) {}

    public function __invoke(string $handle, string $token)
    {
        $response = Response::query()->with('assessment')->where('visit_token', $token)->first();

        abort_unless($response !== null && $response->assessment?->handle === $handle, 404);

        $this->assessments->revokeQuote($response);

        return redirect()->to(route('assessments.result', [$handle, $token]));
    }
}
