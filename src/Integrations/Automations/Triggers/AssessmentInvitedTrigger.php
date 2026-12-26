<?php

namespace Goldnead\Assessments\Integrations\Automations\Triggers;

use Goldnead\Assessments\Integrations\Automations\AutomationsBridge;
use Goldnead\Assessments\Models\Invitation;
use Goldnead\StatamicAutomations\Context\AutomationContext;
use Goldnead\StatamicAutomations\Contracts\AutomationTrigger;

/**
 * Somebody is to be asked to answer an assessment, once per package.
 *
 * The automation behind it decides whether a message goes out at all. A mail
 * that asks for feedback counts as advertising in Germany (BGH VI ZR 225/17),
 * so it belongs into a node that checks consent, not into a plain mail node.
 *
 * Only loaded when the automations addon is installed, see
 * {@see AutomationsBridge}.
 */
class AssessmentInvitedTrigger implements AutomationTrigger
{
    public static function handle(): string
    {
        return 'assessments.invited';
    }

    public static function label(): string
    {
        return __('assessments::messages.trigger_invited_label');
    }

    public static function description(): ?string
    {
        return __('assessments::messages.trigger_invited_description');
    }

    public static function group(): string
    {
        return 'Assessments';
    }

    public static function supportsTestMode(): bool
    {
        return true;
    }

    public static function schema(): array
    {
        return [
            [
                'handle' => 'assessment',
                'label' => __('assessments::messages.trigger_field_assessment'),
                'type' => 'text',
                'required' => false,
                'help' => __('assessments::messages.trigger_field_assessment_help'),
            ],
        ];
    }

    public static function outputSchema(): array
    {
        return [
            'invitation' => [
                'id' => 'integer',
                'email' => 'string',
                'name' => 'string',
                'url' => 'string',
                'reference' => 'string',
                'assessment' => 'string',
                'assessment_title' => 'string',
            ],
        ];
    }

    public function matches(object|array $event, array $config): bool
    {
        $invitation = $this->invitationOf($event);
        $assessment = trim((string) ($config['assessment'] ?? ''));

        return $invitation !== null
            && ($assessment === '' || $invitation->assessment?->handle === $assessment);
    }

    public function buildContext(object|array $event, array $config): AutomationContext
    {
        $invitation = $this->invitationOf($event);

        if ($invitation === null) {
            return AutomationContext::make(['invitation' => []]);
        }

        return AutomationContext::make([
            'invitation' => [
                'id' => $invitation->getKey(),
                'email' => $invitation->email,
                'name' => $invitation->name,
                'url' => $invitation->url(),
                'reference' => $invitation->reference,
                'assessment' => $invitation->assessment?->handle,
                'assessment_title' => $invitation->assessment?->title,
            ],
        ]);
    }

    protected function invitationOf(object|array $event): ?Invitation
    {
        $invitation = is_array($event) ? ($event['invitation'] ?? null) : ($event->invitation ?? null);

        return $invitation instanceof Invitation ? $invitation : null;
    }
}
