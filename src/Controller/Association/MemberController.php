<?php

declare(strict_types=1);

namespace App\Controller\Association;

use App\Entity\Association\Member;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\Association\MeetingRepository;
use App\Repository\Association\MemberRepository;
use App\Repository\Frontpage\NewsItemRepository;
use App\Repository\Photo\ProfilePhotoRepository;
use App\Service\Application\FileDownloadHelper;
use App\Service\Association\MemberInfoService;
use App\Service\Association\PublicArchiveBrowser;
use App\Service\User\PrivacyService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function array_map;
use function assert;
use function basename;
use function explode;
use function mb_strlen;
use function trim;

#[IsGranted(
    attribute: UserRoles::User->value,
    message: 'You are not allowed to view members.',
)]
#[Route(
    path: '/members',
    name: 'members/',
)]
class MemberController extends AbstractController
{
    /**
     * @param array<string, string> $membersAreaLinks
     */
    public function __construct(
        private readonly MemberRepository $memberRepository,
        private readonly MeetingRepository $meetingRepository,
        private readonly NewsItemRepository $newsItemRepository,
        private readonly MemberInfoService $memberInfoService,
        private readonly ProfilePhotoRepository $profilePhotoRepository,
        private readonly FileDownloadHelper $fileDownloadHelper,
        private readonly PublicArchiveBrowser $publicArchiveBrowser,
        private readonly PrivacyService $privacyService,
        #[Autowire('%app.members_area_links%')]
        private readonly array $membersAreaLinks,
    ) {
    }

    #[Route(
        path: '',
        name: 'index',
    )]
    public function index(): Response
    {
        $user = $this->getUser();
        assert($user instanceof User);
        $member = $user->member;

        $recentMeetings = [];
        foreach (
            [
                MeetingTypes::ALV,
                MeetingTypes::BV,
                MeetingTypes::VV,
            ] as $type
        ) {
            $recentMeetings[$type->value] = $this->meetingRepository->findPast(
                3,
                $type,
            );
        }

        return $this->render(
            'association/index.html.twig',
            [
                'member' => $member,
                'recentMeetings' => $recentMeetings,
                'upcomingMeetings' => $this->meetingRepository->findUpcomingAnnouncedMeetings(),
                'latestNews' => $this->newsItemRepository->findFeed(limit: 4),
                'links' => $this->membersAreaLinks,
            ],
        );
    }

    /**
     * The member directory. Graduates keep access to the meeting pages but not to the member register, mirroring the
     * old access rules.
     */
    #[IsGranted(
        attribute: UserRoles::Member->value,
        message: 'You are not allowed to search for members.',
    )]
    #[Route(
        path: '/find',
        name: 'find',
        methods: ['GET'],
    )]
    public function find(): Response
    {
        return $this->render('association/members/find.html.twig');
    }

    /**
     * Name autocomplete for the member directory; separate from the photo-tag endpoint, which excludes members who
     * opted out of tagging.
     */
    #[IsGranted(
        attribute: UserRoles::Member->value,
        message: 'You are not allowed to search for members.',
    )]
    #[Route(
        path: '/find/results',
        name: 'find/results',
        methods: ['GET'],
    )]
    public function findResults(#[MapQueryParameter]
    string $q = '',): JsonResponse
    {
        $query = trim($q);
        if (mb_strlen($query) < 2) {
            return new JsonResponse([]);
        }

        return new JsonResponse(array_map(
            fn (array $row): array => $row + [
                'url' => $this->generateUrl(
                    'members/view',
                    ['member' => $row['lidnr']],
                ),
            ],
            $this->memberRepository->searchDirectory($query),
        ));
    }

    /**
     * Browses the mirrored public archive: a directory path renders its listing, a file path downloads the file.
     */
    #[Route(
        path: '/archive/{path}',
        name: 'archive',
        requirements: ['path' => '.*'],
        defaults: ['path' => ''],
        methods: ['GET'],
    )]
    public function archive(string $path): Response
    {
        if ($this->publicArchiveBrowser->isFile($path)) {
            return $this->fileDownloadHelper->download(
                'public-archive/' . $path,
                basename($path),
            );
        }

        $listing = $this->publicArchiveBrowser->listDirectory($path);
        if (null === $listing) {
            throw $this->createNotFoundException();
        }

        $segments = [];
        $partial = '';
        foreach (
            '' === $path ? [] : explode(
                '/',
                $path,
            ) as $segment
        ) {
            $partial = '' === $partial
                ? $segment
                : $partial . '/' . $segment;
            $segments[] = [
                'name' => $segment,
                'path' => $partial,
            ];
        }

        return $this->render(
            'association/archive/browse.html.twig',
            [
                'path' => $path,
                'segments' => $segments,
                'entries' => $listing,
            ],
        );
    }

    /**
     * Name autocomplete for the photo tag UI: matches current members by name and returns their lidnr and full name.
     */
    #[Route(
        path: '/search',
        name: 'search',
        methods: ['GET'],
    )]
    public function search(#[MapQueryParameter]
    string $q = '',): JsonResponse
    {
        $query = trim($q);
        if (mb_strlen($query) < 2) {
            return new JsonResponse([]);
        }

        return new JsonResponse(array_map(
            static fn (array $row): array => [
                'lidnr' => $row['lidnr'],
                'fullName' => $row['fullName'],
            ],
            $this->memberRepository->searchByName($query),
        ));
    }

    #[Route(
        path: '/me',
        name: 'me',
    )]
    #[Route(
        path: '/{member}',
        name: 'view',
        requirements: ['member' => '[1-9][0-9]{0,4}'],
        defaults: ['member' => null],
    )]
    public function member(
        Request $request,
        ?Member $member = null,
    ): Response {
        if (
            null !== $request->attributes->get('member')
            && (
                null === $member
                || true === $member->deleted
            )
        ) {
            throw $this->createNotFoundException();
        }

        if (null === $member) {
            $user = $this->getUser();
            assert($user instanceof User);

            $member = $user->member;
        } else {
            if (
                $member->isExpired()
                && $this->isGranted(UserRoles::Admin->value)
            ) {
                throw $this->createNotFoundException();
            }
        }

        $profilePhoto = $this->profilePhotoRepository->getProfilePhotoByLidnr($member->lidnr);

        return $this->render(
            'association/member.html.twig',
            [
                'member' => $member,
                'committees' => $this->memberInfoService->getOrganMemberships($member),
                'board' => $this->memberInfoService->getBoardMemberships($member),
                'profilePhoto' => $profilePhoto?->photo,
                'canSeeYearOfBirth' => $this->privacyService->canSeeYearOfBirth($member),
            ],
        );
    }
}
