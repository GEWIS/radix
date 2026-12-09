<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\Career;

use App\Entity\Career\Company;
use App\Entity\User\CompanyUser;
use App\Entity\User\User;
use App\Repository\Career\CompanyRepository;
use App\Repository\User\CompanyUserRepository;
use App\Service\Application\FileStorage;
use App\Service\Career\CompanyContentImageStore;
use App\Tests\Integration\DatabaseTestCase;
use App\Twig\Components\Career\ContentImages;
use Override;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

use function imagecolorallocate;
use function imagecreatetruecolor;
use function imagefilledrectangle;
use function imagejpeg;
use function random_int;
use function strval;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * The image browser of the career description editors. The committee reaches every company; a representative only
 * their own, and nobody reaches a company that does not exist yet. The scope settles on mount and is checksummed
 * from there, so what it refuses on mount is what every later request runs against.
 */
final class ContentImagesTest extends DatabaseTestCase
{
    /** @var list<string> */
    private array $files = [];

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        $this->files = [];

        parent::tearDown();
    }

    public function testTheCommitteeBrowsesAnyCompany(): void
    {
        $this->signInAsCommittee();
        $company = $this->company('nexunt');

        $component = $this->component($company->id);

        self::assertSame(
            strval($company->id),
            $component->scope,
        );
    }

    public function testARepresentativeBrowsesTheirOwnCompany(): void
    {
        $companyUser = $this->signInAsRepresentative();

        $component = $this->component($companyUser->company->id);

        self::assertSame(
            strval($companyUser->company->id),
            $component->scope,
        );
    }

    public function testARepresentativeIsRefusedAnotherCompany(): void
    {
        $this->signInAsRepresentative();

        $this->expectException(AccessDeniedException::class);

        $this->component($this->company('orbit-analytics')->id);
    }

    public function testARepresentativeIsRefusedACompanyThatDoesNotExistYet(): void
    {
        $this->signInAsRepresentative();

        $this->expectException(AccessDeniedException::class);

        $this->component(null);
    }

    public function testAMemberWithoutTheCommitteeRoleIsRefused(): void
    {
        $user = $this->entityManager->getRepository(User::class)->find(8001);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $user,
            'main',
            ['ROLE_MEMBER'],
        ));

        $this->expectException(AccessDeniedException::class);

        $this->component($this->company('nexunt')->id);
    }

    public function testItListsAndRemovesTheCompanyImages(): void
    {
        $this->signInAsCommittee();
        $company = $this->company('nexunt');
        $path = $this->uploadFor($company);

        $component = $this->component($company->id);

        $images = $component->getImages();
        self::assertCount(
            1,
            $images,
        );
        self::assertSame(
            $path,
            $images[0]->path,
        );
        self::assertFalse(
            $images[0]->ready,
            'The sizes are not rendered yet in a test, so the image is not placeable yet.',
        );

        $component->remove($path);

        self::assertNull($component->feedback);
        self::assertFalse(
            self::getContainer()->get(FileStorage::class)->exists($path),
        );
    }

    public function testAnImageOfAnotherCompanyIsLeftAlone(): void
    {
        $this->signInAsCommittee();

        $path = $this->uploadFor($this->company('orbit-analytics'));
        $component = $this->component($this->company('nexunt')->id);

        $component->remove($path);

        self::assertNotNull($component->feedback);
        self::assertTrue(
            self::getContainer()->get(FileStorage::class)->exists($path),
        );
    }

    public function testWithoutACompanyOrARunThereIsNothingToBrowse(): void
    {
        $this->signInAsCommittee();

        $component = self::getContainer()->get(ContentImages::class);
        $component->mount();

        self::assertNull($component->scope);
        self::assertNull($component->getTopic());
        self::assertSame(
            [],
            $component->getImages(),
        );

        $component->remove('career/5/content/whatever.jpg');

        self::assertNull(
            $component->feedback,
            'There is nothing to refuse either: no scope means nothing was looked at.',
        );
    }

    private function component(
        ?int $owner,
    ): ContentImages {
        $component = self::getContainer()->get(ContentImages::class);
        $component->mount($owner);

        return $component;
    }

    private function signInAsCommittee(): void
    {
        $user = $this->entityManager->getRepository(User::class)->find(8025);
        self::assertInstanceOf(
            User::class,
            $user,
        );

        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $user,
            'main',
            ['ROLE_COMPANY_ADMIN'],
        ));
    }

    private function signInAsRepresentative(): CompanyUser
    {
        $companyUser = self::getContainer()->get(CompanyUserRepository::class)
            ->loadUserByIdentifier('recruitment@nexunt.example.com');
        self::assertInstanceOf(
            CompanyUser::class,
            $companyUser,
        );

        self::getContainer()->get('security.token_storage')->setToken(new UsernamePasswordToken(
            $companyUser,
            'company',
            ['ROLE_COMPANY_USER'],
        ));

        return $companyUser;
    }

    private function company(
        string $slug,
    ): Company {
        $company = self::getContainer()->get(CompanyRepository::class)->findOneBy(['slugName' => $slug]);
        self::assertInstanceOf(
            Company::class,
            $company,
        );

        return $company;
    }

    private function uploadFor(
        Company $company,
    ): string {
        $store = self::getContainer()->get(CompanyContentImageStore::class);

        return $store->store(
            $this->image(),
            strval($store->scope(
                $company->id,
                null,
            )),
        )->path;
    }

    private function image(): string
    {
        $path = tempnam(
            sys_get_temp_dir(),
            'radix-career-content-image',
        );
        self::assertIsString($path);

        $image = imagecreatetruecolor(
            64,
            64,
        );
        self::assertNotFalse($image);
        $colour = imagecolorallocate(
            $image,
            random_int(
                0,
                255,
            ),
            random_int(
                0,
                255,
            ),
            random_int(
                0,
                255,
            ),
        );
        self::assertNotFalse($colour);
        imagefilledrectangle(
            $image,
            0,
            0,
            63,
            63,
            $colour,
        );
        imagejpeg(
            $image,
            $path,
        );

        $this->files[] = $path;

        return $path;
    }
}
