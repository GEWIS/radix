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

    public function sudoConfirmRoute(): string
    {
        return 'user_sudo_confirm';
    }

    /**
     * Where a user who cannot sign in requests a password reset.
     */
    public function forgotPasswordRoute(): string
    {
        return 'user_forgot_password';
    }

    /**
     * Where a user reviews their own sessions and security settings.
     */
    public function securityIndexRoute(): string
    {
        return 'user_security_index';
    }

    /**
     * The route a subscribe cookie is fetched from, served inside the firewall's own pattern so the cookie is issued
     * to the account the visitor is signed in as.
     */
    public function realtimeGrantRoute(): string
    {
        return 'app_realtime_grant';
    }

    /**
     * The multi-factor enrolment route.
     */
    public function mfaEnableRoute(): string
    {
        return 'user_mfa_enable';
    }

    /**
     * Marks a browser as one this firewall's account has signed in from before.
     */
    public function deviceCookieName(): string
    {
        return 'GWS_USER_DEVICE';
    }
}
