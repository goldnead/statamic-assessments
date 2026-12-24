<?php

/*
 * Stands in for `goldnead/statamic-suppression`: the contract under its real
 * name. A test binds its own implementation.
 */

namespace Goldnead\Suppression\Contracts;

if (! interface_exists(Gate::class)) {
    interface Gate
    {
        public function isSuppressed(string $email, ?int $brandId = null): bool;
    }
}
