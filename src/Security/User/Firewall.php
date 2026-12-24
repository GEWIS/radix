<?php

declare(strict_types=1);

namespace App\Security\User;

/**
 * The application's security firewalls, and the routes each one sends a user to. Symfony's FirewallMap exposes no
 * per-firewall route metadata, so the mapping is defined here and is shared by the guards, listeners and handlers
 * that need it, keyed off the firewall name they already have.
 */
enum Firewall: string
{
    case Main = 'main';

    public function loginRoute(): string
    {
        return 'user_login';
    }

    /**
     * The route a subscribe cookie is fetched from, served inside the firewall's own pattern so the cookie is issued
     * to the account the visitor is signed in as.
     */
    public function realtimeGrantRoute(): string
    {
        return 'app_realtime_grant';
    }
}
