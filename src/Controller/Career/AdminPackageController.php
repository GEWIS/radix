<?php

declare(strict_types=1);

namespace App\Controller\Career;

use App\Attribute\User\Replayable;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Career\Company;
use App\Entity\Career\CompanyBannerPackage;
use App\Entity\Career\CompanyPackage;
use App\Entity\Career\Enums\CompanyAuditVerbs;
use App\Entity\Career\Enums\CompanyPackageTypes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Form\Career\BannerImageType;
use App\Form\Career\CompanyPackageType;
use App\Repository\Career\CompanyPackageRepository;
use App\Service\Career\CareerOverviewCountsProvider;
use App\Service\Career\CompanyBannerService;
use App\Service\Career\CompanyPackageService;
use DateInterval;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\ExpressionLanguage\Expression;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use function usort;

/**
 * What companies have bought: an overview of what is about to run out or start, the packages of one company, and the
 * banner of a package, both the one on the site and the one waiting to be approved or rejected.
 */
#[IsGranted(
    attribute: UserRoles::CompanyAdmin->value,
    message: 'You are not allowed to administer companies.',
)]
#[Route(
    path: '/admin/career/packages',
    name: 'admin/career/packages/',
)]
class AdminPackageController extends AbstractController
{
    /**
     * How far ahead the overview looks for packages about to run out or start. Two months is roughly the notice the
     * committee needs to get a renewal signed before anything disappears.
     */
    private const string HORIZON = 'P60D';

    public function __construct(
        private readonly CompanyPackageRepository $packageRepository,
        private readonly CareerOverviewCountsProvider $overviewCounts,
        private readonly CompanyBannerService $bannerService,
        private readonly CompanyPackageService $packageService,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '',
        name: 'index',
    )]
    public function index(): Response
    {
        $horizon = new DateTimeImmutable()->add(new DateInterval(self::HORIZON));

        $expiring = [];
        $starting = [];
        foreach (CompanyPackageTypes::cases() as $type) {
            foreach (
                $this->packageRepository->findFuturePackageExpirationsBeforeDate(
                    $type,
                    $horizon,
                ) as $package
            ) {
                $expiring[] = $package;
            }

            foreach (
                $this->packageRepository->findFuturePackageStartsBeforeDate(
                    $type,
                    $horizon,
                ) as $package
            ) {
                $starting[] = $package;
            }
        }

        // Each kind of package is queried separately, so the lists are grouped by kind rather than by date, while the
        // overview is about what happens next.
        usort(
            $expiring,
            static function (
                CompanyPackage $a,
                CompanyPackage $b,
            ): int {
                return $a->getExpirationDate() <=> $b->getExpirationDate();
            },
        );
        usort(
            $starting,
            static function (
                CompanyPackage $a,
                CompanyPackage $b,
            ): int {
                return $a->getStartingDate() <=> $b->getStartingDate();
            },
        );

        return $this->render(
            'career/admin/packages/index.html.twig',
            [
                'expiring' => $expiring,
                'starting' => $starting,
                'horizon' => $horizon,
                'counts' => $this->overviewCounts->counts(),
            ],
        );
    }

    #[Route(
        path: '/company/{company}',
        name: 'company',
        requirements: ['company' => '\d+'],
        methods: ['GET'],
    )]
    public function forCompany(Company $company): Response
    {
        return $this->render(
            'career/admin/packages/company.html.twig',
            ['company' => $company],
        );
    }

    #[Replayable]
    #[Route(
        path: '/company/{company}/create/{type}',
        name: 'create',
        requirements: [
            'company' => '\d+',
            'type' => 'banner|featured|highlight|job',
        ],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function create(
        Request $request,
        Company $company,
        string $type,
        #[CurrentUser]
        User $user,
    ): Response {
        $packageType = CompanyPackageTypes::from($type);
        $class = CompanyPackageTypes::entityClass($packageType);

        $package = new $class();
        $package->company = $company;
        $package->setStartingDate(new DateTimeImmutable('today'));
        $package->setExpirationDate(new DateTimeImmutable('today +1 year'));
        $package->published = true;

        $form = $this->createForm(
            CompanyPackageType::class,
            $package,
            ['package_type' => $packageType],
        )->handleRequest($request);

        if (
            !$form->isSubmitted()
            || !$form->isValid()
        ) {
            return $this->render(
                'career/admin/packages/create.html.twig',
                [
                    'form' => $form,
                    'company' => $company,
                    'packageType' => $packageType,
                ],
            );
        }

        $this->packageService->create(
            $package,
            $user,
        );

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The package was added.'),
        );

        return $this->backToCompany($company);
    }

    #[Replayable]
    #[Route(
        path: '/{package}/edit',
        name: 'edit',
        requirements: ['package' => '\d+'],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function edit(
        Request $request,
        CompanyPackage $package,
        #[CurrentUser]
        User $user,
    ): Response {
        $form = $this->createForm(
            CompanyPackageType::class,
            $package,
            ['package_type' => $package->getType()],
        )->handleRequest($request);

        if (
            !$form->isSubmitted()
            || !$form->isValid()
        ) {
            return $this->render(
                'career/admin/packages/edit.html.twig',
                [
                    'form' => $form,
                    'package' => $package,
                ],
            );
        }

        $this->packageService->save(
            $package,
            $user,
        );

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The package was saved.'),
        );

        return $this->backToCompany($package->company);
    }

    #[Route(
        path: '/{package}/delete',
        name: 'delete',
        requirements: ['package' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"company_package_delete-" ~ args["package"].id'),
        tokenKey: '_csrf_token',
    )]
    public function delete(
        CompanyPackage $package,
        #[CurrentUser]
        User $user,
    ): Response {
        $company = $package->company;

        $this->packageService->delete(
            $package,
            $user,
        );

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The package was removed.'),
        );

        return $this->backToCompany($company);
    }

    /**
     * The banner of one package: what is on the site, what the company has proposed, and the form that uploads a new
     * image. It is the same surface the company gets in its own portal, so C4 is never stuck waiting for a
     * representative to upload something on its behalf; the only difference is that what C4 uploads is already
     * decided on and goes live straight away.
     */
    #[Replayable]
    #[Route(
        path: '/{package}/banner',
        name: 'banner',
        requirements: ['package' => '\d+'],
        methods: [
            'GET',
            'POST',
        ],
    )]
    public function banner(
        Request $request,
        CompanyPackage $package,
        #[CurrentUser]
        User $user,
    ): Response {
        if (!$package instanceof CompanyBannerPackage) {
            throw new NotFoundHttpException();
        }

        $form = $this->createForm(
            BannerImageType::class,
            options: ['format' => $package->format],
        )->handleRequest($request);

        $file = $form->get('image')->getData();
        if (
            $form->isSubmitted()
            && $form->isValid()
            && $file instanceof UploadedFile
        ) {
            if (
                $this->bannerService->publish(
                    $package,
                    $file,
                    $user,
                )
            ) {
                $this->addFlash(
                    AlertTypes::Success->value,
                    $this->translator->trans('The banner is now on the website.'),
                );

                return $this->redirectToRoute(
                    'admin/career/packages/banner',
                    ['package' => $package->id],
                );
            }

            $this->addFlash(
                AlertTypes::Danger->value,
                $this->translator->trans('That file could not be stored. Try a JPEG, PNG or WebP image.'),
            );
        }

        return $this->render(
            'career/admin/packages/banner.html.twig',
            [
                'package' => $package,
                'form' => $form,
            ],
        );
    }

    /**
     * A banner shows across the whole site, so approving one is a reviewer action, the same as every decision on a
     * revision is.
     */
    #[Route(
        path: '/{package}/banner/approve',
        name: 'banner/approve',
        requirements: ['package' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"company_banner_decide-" ~ args["package"].id'),
        tokenKey: '_csrf_token',
    )]
    public function approveBanner(
        CompanyPackage $package,
        #[CurrentUser]
        User $user,
    ): Response {
        $banner = $this->requirePendingBanner($package);

        // The banner it replaced is no longer referenced by anything, so the file can be deleted.
        $this->packageService->settleBanner(
            $banner,
            $user,
            CompanyAuditVerbs::BannerApproved,
            $banner->acceptPendingImage(),
        );

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The banner is now live.'),
        );

        return $this->backToApprovals();
    }

    #[Route(
        path: '/{package}/banner/reject',
        name: 'banner/reject',
        requirements: ['package' => '\d+'],
        methods: ['POST'],
    )]
    #[IsCsrfTokenValid(
        id: new Expression('"company_banner_decide-" ~ args["package"].id'),
        tokenKey: '_csrf_token',
    )]
    public function rejectBanner(
        CompanyPackage $package,
        #[CurrentUser]
        User $user,
    ): Response {
        $banner = $this->requirePendingBanner($package);

        // Nothing points at the rejected proposal any more, so the file is deleted rather than kept.
        $this->packageService->settleBanner(
            $banner,
            $user,
            CompanyAuditVerbs::BannerRejected,
            $banner->rejectPendingImage(),
        );

        $this->addFlash(
            AlertTypes::Success->value,
            $this->translator->trans('The proposed banner was rejected.'),
        );

        return $this->backToApprovals();
    }

    private function backToApprovals(): Response
    {
        return $this->redirectToRoute('admin/career/approvals/index');
    }

    private function requirePendingBanner(CompanyPackage $package): CompanyBannerPackage
    {
        if (
            !$package instanceof CompanyBannerPackage
            || !$package->hasPendingImage()
        ) {
            throw new NotFoundHttpException();
        }

        return $package;
    }

    private function backToCompany(Company $company): Response
    {
        return $this->redirectToRoute(
            'admin/career/packages/company',
            ['company' => $company->id],
        );
    }
}
