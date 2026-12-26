<?php

namespace Goldnead\Assessments\Listeners;

use Goldnead\Assessments\Events\AssessmentInvited;
use Goldnead\Assessments\Integrations\Automations\AutomationsBridge;

/** Autoloaded by core off the first parameter type below. */
class StartInvitationAutomations
{
    public function __construct(protected AutomationsBridge $bridge) {}

    public function handle(AssessmentInvited $event): void
    {
        $this->bridge->dispatch($event);
    }
}
