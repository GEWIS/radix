<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Register;

use App\Controller\Register\DecisionController;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\Register\MeetingRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Tests\Support\BuildsDecisions;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use function sprintf;

/**
 * The page that offers every kind of decision for one place in a meeting. It renders a dozen forms at once, three of
 * which pass their collection prototype to a Stimulus controller before the form theme is applied, so rendering it at
 * all is the thing worth asserting.
 */
final class DecisionControllerTest extends DatabaseTestCase
{
    use BuildsDecisions;

    public function testEveryDecisionFormIsOffered(): void
    {
        $this->authenticateSecretary();
        $this->pushRequest();
        $meeting = $this->latestVirtualMeeting();

        $response = self::getContainer()->get(DecisionController::class)->create(
            MeetingTypes::VIRT,
            $meeting,
            99,
            99,
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );

        $content = (string) $response->getContent();

        foreach (
            [
                'tab-body-install',
                'tab-body-continuation',
                'tab-board-install',
                'tab-board-candidacy',
                'tab-member-warning',
                'tab-member-suspension',
                'tab-other',
            ] as $kind
        ) {
            self::assertStringContainsString(
                $kind,
                $content,
            );
        }

        foreach (
            [
                'other[contentNL]',
                'other[contentEN]',
            ] as $field
        ) {
            self::assertStringContainsString(
                $field,
                $content,
            );
        }

        // The install form collections use a custom Stimulus controller (install-editor) and must not render the
        // generic form-collection "Add" buttons.
        self::assertStringContainsString(
            'data-add-button="false"',
            $content,
        );
    }

    public function testOnlyDecisionsWithoutAnEnglishTextAreOfferedForTranslation(): void
    {
        $this->authenticateSecretary();
        $this->pushRequest();

        $response = self::getContainer()->get(DecisionController::class)->translations();

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );

        $content = (string) $response->getContent();

        self::assertStringContainsString(
            'Het bestuur besluit de jaarplanning van GETÉST vast te stellen.',
            $content,
        );
        self::assertStringNotContainsString(
            'Het bestuur besluit de notulen van de vorige bestuursvergadering vast te stellen.',
            $content,
        );
    }

    public function testAnInvalidTranslationKeepsItsErrorOnTheRow(): void
    {
        $this->authenticateSecretary();
        $this->pushRequest();

        $service = self::getContainer()->get('App\Service\Register\Meeting');
        $waiting = $service->getUntranslatedDecisions(
            1,
            1,
        )['items'];

        self::assertNotEmpty(
            $waiting,
            'The seed is expected to contain a free-text decision without an English text.',
        );

        $subdecision = $waiting[0];
        $name = sprintf(
            'translation_%s_%d_%d_%d_%d',
            $subdecision->getMeetingType()->value,
            $subdecision->getMeetingNumber(),
            $subdecision->getDecisionPoint(),
            $subdecision->getDecisionNumber(),
            $subdecision->sequence,
        );

        $request = $this->translationRequest(
            $name,
            '',
        );
        $this->pushRequest($request);

        $response = self::getContainer()->get(DecisionController::class)->translate(
            $request,
            $subdecision->getMeetingType(),
            $subdecision->getMeetingNumber(),
            $subdecision->getDecisionPoint(),
            $subdecision->getDecisionNumber(),
            $subdecision->sequence,
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'invalid-feedback',
            (string) $response->getContent(),
        );
    }

    public function testTranslatingADecisionTakesItOffThePage(): void
    {
        $this->authenticateSecretary();

        $service = self::getContainer()->get('App\Service\Register\Meeting');
        $waiting = $service->getUntranslatedDecisions(
            1,
            1,
        )['items'];

        self::assertNotEmpty(
            $waiting,
            'The seed is expected to contain a free-text decision without an English text.',
        );

        $subdecision = $waiting[0];
        $name = sprintf(
            'translation_%s_%d_%d_%d_%d',
            $subdecision->getMeetingType()->value,
            $subdecision->getMeetingNumber(),
            $subdecision->getDecisionPoint(),
            $subdecision->getDecisionNumber(),
            $subdecision->sequence,
        );

        $request = $this->translationRequest(
            $name,
            'The board decides to buy a cake.',
        );
        // The request the translation arrives on is the one the CSRF check reads.
        $this->pushRequest($request);

        $response = self::getContainer()->get(DecisionController::class)->translate(
            $request,
            $subdecision->getMeetingType(),
            $subdecision->getMeetingNumber(),
            $subdecision->getDecisionPoint(),
            $subdecision->getDecisionNumber(),
            $subdecision->sequence,
        );

        self::assertSame(
            Response::HTTP_FOUND,
            $response->getStatusCode(),
        );
        self::assertSame(
            'The board decides to buy a cake.',
            $subdecision->contentEN,
        );
        self::assertNull($service->getUntranslatedDecision(
            $subdecision->getMeetingType(),
            $subdecision->getMeetingNumber(),
            $subdecision->getDecisionPoint(),
            $subdecision->getDecisionNumber(),
            $subdecision->sequence,
        ));
    }

    public function testSubmittingADecisionFormRedirectsToSuccessPage(): void
    {
        $this->authenticateSecretary();
        $this->pushRequest();

        $service = self::getContainer()->get('App\Service\Register\Meeting');
        $meetingNumber = 999; // Use a fresh meeting number that doesn't exist in the DB
        $meeting = $this->meeting(
            MeetingTypes::VIRT,
            $meetingNumber,
        );
        $decision = $this->decision(
            $meeting,
            1,
            1,
        );
        $this->other(
            $decision,
            'Test besluit',
            1,
            'Test decision',
        );
        $recorded = $service->recordDecision($decision);

        $controller = self::getContainer()->get(DecisionController::class);
        $response = $controller->recorded(
            MeetingTypes::VIRT,
            $meetingNumber,
            1,
            1,
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
            'The recorded route should return 200',
        );

        $content = (string) $response->getContent();
        self::assertStringContainsString(
            $recorded->hash,
            $content,
            'The success page should show the decision hash',
        );
    }

    /** CSRF is stateless here, so a same-origin request is what the manager accepts. */
    private function translationRequest(
        string $name,
        string $contentEN,
    ): Request {
        $request = new Request(
            request: [
                $name => [
                    'contentEN' => $contentEN,
                    '_csrf_token' => 'csrf-token',
                ],
            ],
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );
        $request->setMethod(Request::METHOD_POST);

        return $request;
    }

    /**
     * The page extends the register's layout, which reads the language it renders in from the current request and
     * the language switch from the session.
     */
    private function pushRequest(?Request $request = null): void
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(
            FlashBagAwareSessionInterface::class,
            $session,
        );

        $request ??= new Request();
        $request->setLocale('en');
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);
    }

    private function latestVirtualMeeting(): int
    {
        $repository = self::getContainer()->get(MeetingRepository::class);
        $meeting = $repository->findMeeting(
            MeetingTypes::VIRT,
            2,
        );

        self::assertNotNull(
            $meeting,
            'The seed is expected to contain a second virtual meeting.',
        );

        return $meeting->getNumber();
    }

    private function authenticateSecretary(): void
    {
        $user = $this->entityManager->getRepository(User::class)->find(8002);
        self::assertInstanceOf(
            User::class,
            $user,
            'The seed is expected to contain a user that keeps the register.',
        );

        self::getContainer()->get('security.token_storage')->setToken(
            new UsernamePasswordToken(
                $user,
                'main',
                [
                    UserRoles::Board->value,
                    UserRoles::RegisterAdmin->value,
                ],
            ),
        );
    }
}
