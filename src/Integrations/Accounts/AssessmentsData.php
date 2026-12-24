<?php

namespace Goldnead\Assessments\Integrations\Accounts;

use Goldnead\Accounts\Contracts\ContributesPersonalData;
use Goldnead\Accounts\Contracts\ErasesPersonalData;
use Goldnead\Accounts\PersonalData\ErasureResult;
use Goldnead\Assessments\Facades\Assessments;
use Goldnead\Assessments\Models\Invitation;
use Goldnead\Assessments\Models\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Statamic\Auth\User;

/**
 * What this addon holds about a person, for the data export and the account
 * deletion of `goldnead/statamic-accounts`.
 *
 * Tagged in the service provider and loaded only when that addon asks. Found
 * by address, across every brand. An answer given without one belongs to
 * nobody and is not found.
 */
class AssessmentsData implements ContributesPersonalData, ErasesPersonalData
{
    public function key(): string
    {
        return 'assessments';
    }

    public function label(): string
    {
        return __('assessments::messages.nav');
    }

    public function available(): bool
    {
        return Schema::hasTable('assessment_invitations');
    }

    public function blockers(User $user, string $audience = 'customer'): array
    {
        return [];
    }

    /** Without the tokens: whoever holds the file could answer or revoke with them. */
    public function collect(User $user): array
    {
        return [
            'answers' => $this->of(Response::query(), $user)->with(['assessment' => fn ($query) => $query->withoutGlobalScopes()])->get()
                ->map(fn (Response $response) => [
                    'assessment' => $response->assessment?->title,
                    ...$response->only(['email', 'name', 'score', 'result_key', 'quote_text']),
                    'answers' => Assessments::readableAnswers($response),
                    'quote_consent_at' => $response->quote_consent_at?->toIso8601String(),
                    'quote_revoked_at' => $response->quote_revoked_at?->toIso8601String(),
                    'created_at' => $response->created_at?->toIso8601String(),
                ])->all(),
            'requests' => $this->of(Invitation::query(), $user)->with(['assessment' => fn ($query) => $query->withoutGlobalScopes()])->get()
                ->map(fn (Invitation $invitation) => [
                    'assessment' => $invitation->assessment?->title,
                    ...$invitation->only(['email', 'name', 'reference']),
                    'answered_at' => $invitation->answered_at?->toIso8601String(),
                    'created_at' => $invitation->created_at?->toIso8601String(),
                ])->all(),
        ];
    }

    public function erase(User $user): ErasureResult
    {
        return new ErasureResult($this->key(), deleted: array_filter([
            'answers' => $this->of(Response::query(), $user)->delete(),
            'requests' => $this->of(Invitation::query(), $user)->delete(),
        ]));
    }

    /**
     * Both tables store the address lowercased.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return Builder<T>
     */
    protected function of(Builder $query, User $user): Builder
    {
        return $query->withoutGlobalScopes()->where('email', mb_strtolower(trim((string) $user->email())));
    }
}
