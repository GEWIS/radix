<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Association\Body;
use App\Entity\Association\BodyMember;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\User\Group;
use App\Entity\User\User;
use App\Repository\Association\BodyMemberRepository;
use App\Security\User\SudoMode;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\Security\Core\Authentication\AuthenticationMethod;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

use function array_values;
use function sprintf;
use function time;

/**
 * The fixtures the SCIM administration tests share: the sign-in and sudo grant every guarded write
 * needs, the session and request scaffolding the directly-invoked controllers read from, the flash
 * reader, and the custom group row built the way the administration builds it. The actions are
 * invoked directly with the current user set on the token storage; the HTTP boundary itself is left
 * to the browser-level suite.
 */
trait BuildsScimAdministration
{
    /**
     * The seeded account 8000 has ROLE_ADMIN; every other account has its own roles.
     */
    private function authenticate(
        int $lidnr = 8000,
        bool $mfa = true,
    ): void {
        $account = $this->entityManager->getRepository(User::class)->find($lidnr);
        self::assertInstanceOf(
            User::class,
            $account,
        );

        $token = new UsernamePasswordToken(
            $account,
            'main',
            8000 === $lidnr ? ['ROLE_ADMIN'] : $account->getRoles(),
        );
        if ($mfa) {
            $token->setAuthenticationProofs([
                AuthenticationMethod::MULTIPLE_FACTORS => time(),
            ]);
        }

        self::getContainer()->get('security.token_storage')->setToken($token);
    }

    /**
     * The sudo grant every guarded write requires: confirmed once per session, on the confirmation page.
     */
    private function grantSudo(): void
    {
        self::getContainer()->get(SudoMode::class)->grant();
    }

    /**
     * A fresh session on a request pushed on the request stack, for the actions that read the request
     * stack or set a flash.
     */
    private function pushRequestWithSession(): FlashBagAwareSessionInterface
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(
            FlashBagAwareSessionInterface::class,
            $session,
        );

        $request = new Request();
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);

        return $session;
    }

    /**
     * @return list<string>
     */
    private function flash(
        SessionInterface $session,
        string $type,
    ): array {
        return array_values(
            self::flashBag($session)->get($type),
        );
    }

    /**
     * A current body installation whose member is the body's chair, who manages the body's custom
     * groups.
     */
    private function aBodyChair(): BodyMember
    {
        return $this->aCurrentInstallation(InstallationFunctions::Chair);
    }

    private function aCurrentInstallation(
        InstallationFunctions $function,
    ): BodyMember {
        foreach (self::getContainer()->get(BodyMemberRepository::class)->findAll() as $installation) {
            if (
                $function === $installation->function
                && $installation->isCurrent()
            ) {
                return $installation;
            }
        }

        self::fail(sprintf(
            'The seed must have a current %s.',
            $function->name,
        ));
    }

    /**
     * A custom group row, built the way the administration builds it: persisted, and given the sync's
     * own key scheme once the row has an id. The membership is the caller's to add.
     */
    private function aCustomGroup(
        ?Body $body = null,
        string $displayName = 'Study group',
    ): Group {
        $group = new Group(
            displayName: $displayName,
            derived: false,
            body: $body,
        );
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $group->sourceKey = 'GROUP:' . $group->id;
        $this->entityManager->flush();

        return $group;
    }

    /**
     * A POST carrying a submitted form: the form's name is its type's block prefix, the CSRF field is
     * `_csrf_token` and its value is the stateless token the forms of this app carry. The request is
     * pushed on the request stack with its session: the CSRF manager validates against the request on
     * the stack, and a same-origin browser sends the fetch metadata with the submission.
     *
     * @param array<string, string> $fields
     */
    private function postFormRequest(
        string $uri,
        string $formName,
        array $fields,
    ): Request {
        $csrf = self::getContainer()->get('security.csrf.token_manager');
        self::assertInstanceOf(
            CsrfTokenManagerInterface::class,
            $csrf,
        );

        $session = self::getContainer()->get('session.factory')->createSession();
        $request = Request::create(
            $uri,
            'POST',
            [
                $formName => [
                    ...$fields,
                    '_csrf_token' => $csrf->getToken('submit')->getValue(),
                ],
            ],
        );
        $request->setSession($session);
        $request->headers->set(
            'Sec-Fetch-Site',
            'same-origin',
        );
        self::getContainer()->get('request_stack')->push($request);

        return $request;
    }

    /**
     * A POST carrying plain fields: the actions that take an id rather than a form read the request
     * bag directly.
     *
     * @param array<string, array<string, string>|string> $fields
     */
    private function postFieldsRequest(
        string $uri,
        array $fields,
    ): Request {
        $session = self::getContainer()->get('session.factory')->createSession();
        $request = Request::create(
            $uri,
            'POST',
            $fields,
        );
        $request->setSession($session);
        $request->headers->set(
            'Sec-Fetch-Site',
            'same-origin',
        );
        self::getContainer()->get('request_stack')->push($request);

        return $request;
    }
}
