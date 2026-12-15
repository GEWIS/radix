<?php

declare(strict_types=1);

namespace App\Service\Application;

/**
 * Removes the realtime (Mercure) grants of the browser making the current request.
 *
 * Session teardown needs to drop these grants, but not the rest of the realtime authorisation, so it depends on
 * this interface rather than on the whole {@see RealtimeAuthorization}.
 */
interface RealtimeRevoker
{
    public function revoke(): void;
}
