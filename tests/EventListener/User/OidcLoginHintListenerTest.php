<?php

declare(strict_types=1);

namespace App\Tests\EventListener\User;

use App\Entity\User\User;
use App\EventListener\User\OidcLoginHintListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\OidcAuthorizationRequestEvent;

final class OidcLoginHintListenerTest extends TestCase
{
    public function testAddsTheSignedInMemberAsLoginHint(): void
    {
        $user = new User();
        $user->lidnr = 8000;
        $storage = new TokenStorage();
        $storage->setToken(new PostAuthenticationToken(
            $user,
            'main',
            [],
        ));
        $event = new OidcAuthorizationRequestEvent(
            new Request(),
            'main',
            ['ui_locales' => 'nl'],
        );

        new OidcLoginHintListener($storage)($event);

        self::assertSame(
            [
                'ui_locales' => 'nl',
                'login_hint' => 'm8000',
            ],
            $event->getParams(),
        );
    }

    public function testLeavesTheParametersAloneWithoutASignedInMember(): void
    {
        $event = new OidcAuthorizationRequestEvent(
            new Request(),
            'main',
            [],
        );

        new OidcLoginHintListener(new TokenStorage())($event);

        self::assertSame(
            [],
            $event->getParams(),
        );
    }

    public function testLeavesOtherFirewallsAlone(): void
    {
        $user = new User();
        $user->lidnr = 8000;
        $storage = new TokenStorage();
        $storage->setToken(new PostAuthenticationToken(
            $user,
            'main',
            [],
        ));
        $event = new OidcAuthorizationRequestEvent(
            new Request(),
            'api',
            [],
        );

        new OidcLoginHintListener($storage)($event);

        self::assertSame(
            [],
            $event->getParams(),
        );
    }
}
