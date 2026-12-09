<?php

declare(strict_types=1);

namespace App\Tests\Integration\Controller\Career;

use App\Controller\Career\CompanyProfileController;
use App\Entity\Application\Enums\RevisionStatus;
use App\Entity\Career\CompanyRevision;
use App\Entity\User\CompanyUser;
use App\Repository\User\CompanyUserRepository;
use App\Tests\Integration\DatabaseTestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

use function imagecolorallocate;
use function imagecreatetruecolor;
use function imagefilledrectangle;
use function imagejpeg;
use function json_decode;
use function strval;
use function sys_get_temp_dir;
use function tempnam;

use const JSON_THROW_ON_ERROR;

final class CompanyProfileControllerTest extends DatabaseTestCase
{
    public function testTheProfilePageShowsWhatVisitorsSee(): void
    {
        $companyUser = $this->signIn();

        $response = $this->controller()->view($companyUser);

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );
        self::assertStringContainsString(
            'Building the backbone of tomorrow',
            (string) $response->getContent(),
        );
    }

    public function testProposingChangesStartsADraftAuthoredByTheRepresentative(): void
    {
        $companyUser = $this->signIn();
        $company = $companyUser->company;
        $live = $company->getLiveRevision();

        $this->controller()->revise($companyUser);

        $draft = $company->getCurrentRevision();
        self::assertInstanceOf(
            CompanyRevision::class,
            $draft,
        );
        self::assertSame(
            RevisionStatus::Draft,
            $draft->getStatus(),
        );
        self::assertSame(
            $companyUser,
            $draft->getAuthorCompanyUser(),
        );
        // What visitors see does not change until the committee agrees.
        self::assertSame(
            $live,
            $company->getLiveRevision(),
        );
    }

    public function testEditingIsRefusedWhileTheProfileIsWithTheCommittee(): void
    {
        $companyUser = $this->signIn();
        $session = $this->pushRequestWithSession();

        $current = $companyUser->company->getCurrentRevision();
        self::assertInstanceOf(
            CompanyRevision::class,
            $current,
        );
        $current->setStatus(RevisionStatus::Submitted);
        $this->entityManager->flush();

        $response = $this->controller()->edit(
            new Request(),
            $companyUser,
        );

        self::assertInstanceOf(
            RedirectResponse::class,
            $response,
        );
        self::assertNotEmpty($session->getFlashBag()->peek('warning'));
    }

    /**
     * A company can only ever act on its own profile, because the company is read from the signed-in representative
     * rather than out of the URL.
     */
    public function testARepresentativeActsOnItsOwnCompanyOnly(): void
    {
        $nexunt = $this->signIn('recruitment@nexunt.example.com');
        $orbit = $this->representative('recruitment@orbit-analytics.example.com');

        $before = $orbit->company->getCurrentRevision();

        $this->controller()->revise($nexunt);

        self::assertSame(
            RevisionStatus::Draft,
            $nexunt->company->getCurrentRevision()?->getStatus(),
        );
        self::assertSame(
            $before,
            $orbit->company->getCurrentRevision(),
        );
    }

    public function testTheStatusPageShowsWhatChangedAndWhatCanBeDone(): void
    {
        $companyUser = $this->signIn();
        $this->controller()->revise($companyUser);

        $response = $this->controller()->status($companyUser);

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );
        $content = (string) $response->getContent();
        // The company is shown the same sections its reviewer is. Its contact details and its logo used to be diffed
        // on the committee's screen only, so a company could not see what it had proposed for them.
        self::assertStringContainsString(
            'Contact details',
            $content,
        );
        self::assertStringContainsString(
            'Logo',
            $content,
        );
        // A draft is the company's to submit, so the workflow offers exactly that.
        self::assertStringContainsString(
            'submit',
            $content,
        );
    }

    public function testARepresentativeUploadsAnImageUnderTheirOwnCompany(): void
    {
        $companyUser = $this->signIn();

        $url = $this->uploadUrl(
            $this->uploadRequest(),
            $companyUser,
        );

        self::assertStringStartsWith(
            '/img/w1280/career/' . $companyUser->company->id . '/content/',
            $url,
        );
    }

    /**
     * The company is the signed-in representative's own, so a parameter naming another company cannot move the file
     * there: the endpoint never reads it.
     */
    public function testAParameterCannotPointTheUploadAtAnotherCompany(): void
    {
        $companyUser = $this->signIn();
        $other = $this->representative('recruitment@orbit-analytics.example.com')->company;

        $url = $this->uploadUrl(
            $this->uploadRequest(
                [
                    'owner' => strval($other->id),
                    'flow' => 'a1b2c3d4e5f60718',
                ],
            ),
            $companyUser,
        );

        self::assertStringStartsWith(
            '/img/w1280/career/' . $companyUser->company->id . '/content/',
            $url,
            'The upload is filed under the signed-in representative\'s company, whatever the request says.',
        );
    }

    private function signIn(string $email = 'recruitment@nexunt.example.com'): CompanyUser
    {
        $companyUser = $this->representative($email);

        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $companyUser,
            'company',
            ['ROLE_COMPANY_USER'],
        ));
        $this->pushRequestWithSession();

        return $companyUser;
    }

    private function representative(string $email): CompanyUser
    {
        $companyUser = self::getContainer()->get(CompanyUserRepository::class)->loadUserByIdentifier($email);
        self::assertInstanceOf(
            CompanyUser::class,
            $companyUser,
        );

        return $companyUser;
    }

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

    private function controller(): CompanyProfileController
    {
        return self::getContainer()->get(CompanyProfileController::class);
    }

    private function uploadUrl(
        Request $request,
        CompanyUser $companyUser,
    ): string {
        $response = $this->controller()->uploadContentImage(
            $request,
            $companyUser,
        );

        self::assertSame(
            Response::HTTP_OK,
            $response->getStatusCode(),
        );

        $body = json_decode(
            strval($response->getContent()),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );

        return strval($body['url']);
    }

    /**
     * @param array<string, string> $says
     */
    private function uploadRequest(array $says = []): Request
    {
        $request = new Request(
            request: ['_csrf_token' => 'csrf-token'] + $says,
            files: ['image' => $this->image()],
            server: ['HTTP_SEC_FETCH_SITE' => 'same-origin'],
        );
        $request->setMethod(Request::METHOD_POST);

        return $request;
    }

    private function image(): UploadedFile
    {
        $path = tempnam(
            sys_get_temp_dir(),
            'gewisweb-career-image',
        );
        self::assertIsString($path);

        $image = imagecreatetruecolor(
            64,
            64,
        );
        self::assertNotFalse($image);
        $colour = imagecolorallocate(
            $image,
            0x30,
            0x60,
            0x90,
        );
        self::assertNotFalse($colour);
        imagefilledrectangle(
            $image,
            0,
            0,
            64,
            64,
            $colour,
        );
        imagejpeg(
            $image,
            $path,
        );

        return new UploadedFile(
            $path,
            'description.jpg',
            'image/jpeg',
            null,
            true,
        );
    }
}
