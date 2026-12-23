<?php

declare(strict_types=1);

namespace App\Tests\EventListener\User;

use App\Entity\User\Enums\SecurityEventType;
use App\Entity\User\User;
use App\EventListener\User\SessionLifetimeListener;
use App\Monolog\Processor\RequestIdProcessor;
use App\Repository\User\SecurityLogRepository;
use App\Security\User\UserAgentParser;
use App\Service\User\SecurityEventLogger;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authenticator\AuthenticatorInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\Authenticator\Token\PostAuthenticationToken;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;
use Symfony\Contracts\Translation\TranslatorInterface;

final class SessionLifetimeListenerTest extends TestCase
{
    private const int NOW = 1_798_030_000;
    private const int LIFETIME = 2_592_000;

    public function testAnInitialLoginRecordsItsTime(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        $user = $this->user(8000);

        $this->listener(new TokenStorage())->onLoginSuccess($this->loginEvent(
            $request,
            $user,
        ));

        self::assertSame(
            self::NOW,
            $session->get(SessionLifetimeListener::SESSION_KEY),
        );
    }

    public function testSudoReauthenticationKeepsTheRecordedTime(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(
            SessionLifetimeListener::SESSION_KEY,
            self::NOW - 1000,
        );
        $request = new Request();
        $request->setSession($session);
        $user = $this->user(8000);

        $this->listener(new TokenStorage())->onLoginSuccess($this->loginEvent(
            $request,
            $user,
            $this->token($user),
        ));

        self::assertSame(
            self::NOW - 1000,
            $session->get(SessionLifetimeListener::SESSION_KEY),
        );
    }

    public function testAnotherMemberStartsANewSessionLifetime(): void
    {
        $session = new Session(new MockArraySessionStorage());
        $session->set(
            SessionLifetimeListener::SESSION_KEY,
            self::NOW - 1000,
        );
        $request = new Request();
        $request->setSession($session);

        $this->listener(new TokenStorage())->onLoginSuccess($this->loginEvent(
            $request,
            $this->user(8000),
            $this->token($this->user(8001)),
        ));

        self::assertSame(
            self::NOW,
            $session->get(SessionLifetimeListener::SESSION_KEY),
        );
    }

    public function testAnActiveSessionPassesUnchanged(): void
    {
        $user = $this->user(8000);
        $session = new Session(new MockArraySessionStorage());
        $session->set(
            SessionLifetimeListener::SESSION_KEY,
            self::NOW - self::LIFETIME + 1,
        );
        $request = new Request();
        $request->setSession($session);
        $storage = new TokenStorage();
        $storage->setToken($this->token($user));
        $event = new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener($storage)->onRequest($event);

        self::assertNull($event->getResponse());
        self::assertNotNull($storage->getToken());
    }

    public function testAnExpiredSessionIsClearedAndRedirectedToTheLoginPage(): void
    {
        $user = $this->user(8000);
        $session = new Session(new MockArraySessionStorage());
        $session->set(
            SessionLifetimeListener::SESSION_KEY,
            self::NOW - self::LIFETIME,
        );
        $request = new Request();
        $request->setSession($session);
        $storage = new TokenStorage();
        $storage->setToken($this->token($user));
        $event = new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('log')
            ->with(
                self::anything(),
                SecurityEventType::ReloginForced->value,
                self::callback(static fn (array $context): bool => 'session_lifetime' === $context['detail']['reason']),
            );

        $this->listener(
            $storage,
            $logger,
        )->onRequest($event);

        self::assertNull($storage->getToken());
        $response = $event->getResponse();
        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertSame(
            '/en/user/login',
            $response->getTargetUrl(),
        );
        self::assertSame(
            [
                'warning' => ['Your session has expired. Please sign in again.'],
            ],
            $session->getFlashBag()->peekAll(),
        );
        self::assertTrue($event->isPropagationStopped());
    }

    public function testAMissingTimestampIsStampedOnTheFirstRequest(): void
    {
        $user = $this->user(8000);
        $session = new Session(new MockArraySessionStorage());
        $request = new Request();
        $request->setSession($session);
        $storage = new TokenStorage();
        $storage->setToken($this->token($user));
        $event = new RequestEvent(
            self::createStub(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
        );

        $this->listener($storage)->onRequest($event);

        self::assertSame(
            self::NOW,
            $session->get(SessionLifetimeListener::SESSION_KEY),
        );
        self::assertNotNull($storage->getToken());
    }

    private function listener(
        TokenStorageInterface $tokenStorage,
        ?LoggerInterface $logger = null,
    ): SessionLifetimeListener {
        $clock = self::createStub(ClockInterface::class);
        $clock->method('now')->willReturn(
            new DateTimeImmutable()->setTimestamp(self::NOW),
        );
        $urlGenerator = self::createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/en/user/login');
        $translator = self::createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return new SessionLifetimeListener(
            $tokenStorage,
            new SecurityEventLogger(
                self::createStub(SecurityLogRepository::class),
                new RequestStack(),
                new UserAgentParser(),
                $tokenStorage,
                new RequestIdProcessor(),
                $clock,
                $logger ?? self::createStub(LoggerInterface::class),
            ),
            $urlGenerator,
            $translator,
            $clock,
            self::LIFETIME,
        );
    }

    private function user(int $lidnr): User
    {
        $user = new User();
        $user->lidnr = $lidnr;

        return $user;
    }

    private function token(User $user): TokenInterface
    {
        return new PostAuthenticationToken(
            $user,
            'main',
            [],
        );
    }

    private function loginEvent(
        Request $request,
        User $user,
        ?TokenInterface $previousToken = null,
    ): LoginSuccessEvent {
        return new LoginSuccessEvent(
            self::createStub(AuthenticatorInterface::class),
            $this->passport($user),
            $this->token($user),
            $request,
            null,
            'main',
            $previousToken,
        );
    }

    private function passport(User $user): Passport
    {
        return new SelfValidatingPassport(new UserBadge(
            (string) $user->lidnr,
            static fn (): User => $user,
        ));
    }
}
