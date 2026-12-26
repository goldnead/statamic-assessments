<?php

namespace Goldnead\Assessments\Integrations;

use Goldnead\Assessments\AssessmentsManager;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * The optional path from the last session of a coaching package to a request.
 *
 * Off unless the site names an assessment in
 * `assessments.invitations.coaching_package`. The coaching addon marks a
 * purchase `completed` when its last unit is spent, inside the same command
 * that completes the session, so the state is there when this event arrives.
 * A missed last session (no-show) also spends the unit, but fires another
 * event: nobody is asked about an hour they were not at.
 */
class CoachingBridge
{
    public const EVENT = 'Goldnead\Coaching\Events\SessionCompleted';

    public function __construct(protected AssessmentsManager $assessments) {}

    /** A failure here never fails the session command it listens to. */
    public function handle(object $event): void
    {
        $handle = (string) config('assessments.invitations.coaching_package', '');

        if ($handle === '') {
            return;
        }

        try {
            $purchase = $event->session->packagePurchase()->withoutGlobalScopes()->first();

            if ($purchase === null || $purchase->status !== 'completed') {
                return;
            }

            $student = $purchase->student()->withoutGlobalScopes()->first();
            // The address the coaching addon itself writes to: the login's first.
            $email = trim((string) $student?->recipientEmail());

            if ($email === '') {
                return;
            }

            // A webhook or a queue has no current brand, and the scope would
            // hide the assessment. The purchase says whose it is.
            app('brand-context')->runFor((int) $purchase->brand_id, function () use ($handle, $purchase, $student, $email): void {
                $assessment = $this->assessments->find($handle);

                if ($assessment === null || ! $assessment->published) {
                    return;
                }

                $this->assessments->invite(
                    $assessment,
                    'coaching_package:'.$purchase->getKey(),
                    $email,
                    Str::before(trim((string) $student->name), ' ') ?: null,
                );
            });
        } catch (Throwable $e) {
            // Not the exception itself: a query error carries address and token.
            report(new RuntimeException('The request after a coaching package failed: '.$e::class.' ('.$e->getCode().')'));
        }
    }
}
