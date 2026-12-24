<?php

namespace Goldnead\Assessments\Events;

use Goldnead\Assessments\Models\Invitation;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Somebody is to be asked. Fired once per personal invitation, never for a
 * shared link. This addon sends nothing itself: whether a message goes out is
 * up to whoever listens.
 */
class AssessmentInvited
{
    use Dispatchable;

    public function __construct(public Invitation $invitation) {}
}
