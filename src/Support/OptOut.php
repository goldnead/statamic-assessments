<?php

namespace Goldnead\Assessments\Support;

use RuntimeException;
use Throwable;

/**
 * Has this address said no?
 *
 * Asked of the siblings that know: the suppression list and the contact's own
 * `do_not_contact`. A check that fails counts as a no. "The query failed" and
 * "nobody objected" are different statements.
 */
final class OptOut
{
    private const GATE = '\Goldnead\Suppression\Contracts\Gate';

    private const CONTACT = '\Goldnead\Leadhub\Models\Contact';

    /** @param  string  $email  already trimmed and lowercased */
    public static function applies(string $email, int $brandId): bool
    {
        try {
            $gate = ltrim(self::GATE, '\\');

            if (interface_exists($gate) && app()->bound($gate) && app($gate)->isSuppressed($email, $brandId)) {
                return true;
            }

            $contact = self::CONTACT;

            return class_exists($contact) && $contact::query()
                ->withoutGlobalScopes()
                ->where('brand_id', $brandId)
                ->where('email_normalized', $email)
                ->where('do_not_contact', true)
                ->exists();
        } catch (Throwable $e) {
            // Not the exception itself: a query error carries the address.
            report(new RuntimeException('The opt-out check failed, nobody was asked: '.$e::class.' ('.$e->getCode().')'));

            return true;
        }
    }
}
