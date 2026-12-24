<?php

/*
 * Stands in for `goldnead/statamic-accounts`, which this addon does not
 * require: the two contracts an addon implements to take part in a person's
 * data export and in the deletion of an account, and the result it hands back.
 */

namespace Goldnead\Accounts\Contracts {
    use Goldnead\Accounts\PersonalData\ErasureResult;
    use Statamic\Auth\User;

    if (! interface_exists(ContributesPersonalData::class)) {
        interface ContributesPersonalData
        {
            public function key(): string;

            public function label(): string;

            public function available(): bool;

            /** @return array<string, mixed> */
            public function collect(User $user): array;
        }

        interface ErasesPersonalData
        {
            public function key(): string;

            public function label(): string;

            public function available(): bool;

            /** @return list<string> */
            public function blockers(User $user, string $audience = 'customer'): array;

            public function erase(User $user): ErasureResult;
        }
    }
}

namespace Goldnead\Accounts\PersonalData {
    if (! class_exists(ErasureResult::class)) {
        final class ErasureResult
        {
            /** @param  array<string, int>  $deleted */
            public function __construct(public readonly string $key, public readonly array $deleted = []) {}
        }
    }
}
