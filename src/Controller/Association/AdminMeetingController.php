<?php

declare(strict_types=1);

namespace App\Controller\Association;

use App\Attribute\User\Replayable;
use App\Entity\Application\Enums\AlertTypes;
use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingDocument;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Repository\Association\AuthorizationRepository;
use App\Repository\Association\MeetingDocumentRepository;
use App\Repository\Association\MeetingPointRepository;
use App\Repository\Association\MeetingRepository;
use App\Service\Application\FileStorageException;
use App\Service\Association\MeetingDocumentService;
use App\Service\Association\MeetingMinutesService;
use App\Service\Association\VersionLabelSuggester;
use App\ViewModel\Association\MeetingOverviewRow;
use App\ViewModel\Association\MeetingStatus;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsCsrfTokenValid;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_keys;
use function array_map;
use function array_values;
use function assert;
use function ceil;
use function in_array;
use function max;
use function mb_strlen;
use function trim;

/**
 * Board management of meetings: the manageable-meetings index, the per-meeting management page, and the XHR upload
 * endpoints its dropzones post to. Everything else on the management page goes through the
 * {@see \App\Twig\Components\Association\Admin\MeetingManage} live component.
 *
 * The upload endpoints deliberately have no CSRF token: they are not form submits but XHR calls, and access is guarded
 * by the board requirement each of them declares (the photo upload endpoint set this precedent).
 *
 * Keeping a meeting is the board's job: its agenda, the documents filed under it and its minutes. What was decided in
 * it is the register's record instead, so the decisions available in the management component are the register
 * administrator's alone.
 */
#[Route(
    path: '/admin/meetings',
    name: 'admin/meetings/',
)]
class AdminMeetingController extends AbstractController
{
    /**
     * The kinds of meeting the register minutes, named the way a decision names them.
     *
     * Virtual meetings are among them: the register minutes those too, and this is the only overview of them there
     * is now.
     */
    private const array MANAGEABLE_TYPES = [
        MeetingTypes::ALV,
        MeetingTypes::BV,
        MeetingTypes::VV,
        MeetingTypes::VIRT,
    ];

    public function __construct(
        private readonly MeetingRepository $meetingRepository,
        private readonly AuthorizationRepository $authorizationRepository,
        private readonly MeetingDocumentRepository $meetingDocumentRepository,
        private readonly MeetingPointRepository $meetingPointRepository,
        private readonly MeetingDocumentService $meetingDocumentService,
        private readonly MeetingMinutesService $meetingMinutesService,
        private readonly VersionLabelSuggester $versionLabelSuggester,
        private readonly TranslatorInterface $translator,
    ) {
    }

    #[Route(
        path: '',
        name: 'index',
    )]
    #[IsGranted(UserRoles::Board->value)]
    public function index(
        #[MapQueryParameter]
        ?string $type = null,
        #[MapQueryParameter]
        int $page = 1,
        #[MapQueryParameter]
        int $pageSize = 10,
    ): Response {
        if (
            !in_array(
                $pageSize,
                [
                    10,
                    25,
                    50,
                    100,
                ],
                true,
            )
        ) {
            $pageSize = 10;
        }

        $typeFilter = null === $type
            ? null
            : MeetingTypes::tryFrom($type);

        if (
            null !== $typeFilter
            && !in_array(
                $typeFilter,
                self::MANAGEABLE_TYPES,
                true,
            )
        ) {
            $typeFilter = null;
        }

        $page = max(
            1,
            $page,
        );
        $result = $this->meetingRepository->paginateForOverview(
            $typeFilter,
            null,
            $page,
            $pageSize,
            excludeVirtual: true,
        );

        $rows = array_map(
            static fn (array $item): MeetingOverviewRow => new MeetingOverviewRow(
                $item[0],
                $item[1],
                $item[2] > 0,
                MeetingStatus::derive(
                    $item[0]->date,
                    $item[1] > 0,
                    $item[2] > 0,
                ),
            ),
            $result['items'],
        );

        return $this->render(
            'association/admin/meetings/index.html.twig',
            [
                'rows' => $rows,
                'type' => $typeFilter?->value,
                'currentPage' => $page,
                'pageSize' => $pageSize,
                'totalPages' => max(
                    1,
                    (int) ceil($result['total'] / $pageSize),
                ),
                'totalCount' => $result['total'],
                'types' => self::MANAGEABLE_TYPES,
            ],
        );
    }

    /**
     * The valid and revoked GMM authorizations, defaulting to the newest GMM.
     */
    #[Route(
        path: '/authorizations/{number}',
        name: 'authorizations',
        requirements: ['number' => '\d+'],
        defaults: ['number' => null],
    )]
    #[IsGranted(UserRoles::Board->value)]
    public function authorizations(?int $number = null): Response
    {
        $meetings = $this->meetingRepository->findByType(MeetingTypes::ALV);

        if ([] === $meetings) {
            throw $this->createNotFoundException();
        }

        $number ??= $meetings[0]->number;

        return $this->render(
            'association/admin/meetings/authorizations.html.twig',
            [
                'meetings' => $meetings,
                'number' => $number,
                'valid' => $this->authorizationRepository->findAllByType(
                    $number,
                    false,
                ),
                'revoked' => $this->authorizationRepository->findAllByType(
                    $number,
                    true,
                ),
            ],
        );
    }

    #[Route(
        path: '/{type}/{number}',
        name: 'view',
        requirements: [
            'type' => 'ALV|BV|VV|Virt',
            'number' => '\d+',
        ],
    )]
    #[IsGranted(UserRoles::Board->value)]
    public function view(
        MeetingTypes $type,
        int $number,
    ): Response {
        $meeting = $this->resolveMeeting(
            $type,
            $number,
        );

        return $this->render(
            'association/admin/meetings/view.html.twig',
            [
                'meeting' => $meeting,
                'type' => $type,
                'number' => $number,
            ],
        );
    }

    #[Replayable]
    #[Route(
        path: '/{type}/{number}/documents/upload',
        name: 'document_upload',
        requirements: [
            'type' => 'ALV|BV|VV|Virt',
            'number' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[IsGranted(UserRoles::Board->value)]
    public function uploadDocument(
        Request $request,
        MeetingTypes $type,
        int $number,
    ): JsonResponse {
        $meeting = $this->resolveMeeting(
            $type,
            $number,
        );

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            return $this->uploadError($this->translator->trans('No file was uploaded.'));
        }

        $name = trim($request->request->getString('name'));
        if (
            mb_strlen($name) < 2
            || mb_strlen($name) > 128
        ) {
            return $this->uploadError(
                $this->translator->trans('The document name must be between 2 and 128 characters long.'),
            );
        }

        $point = null;
        $pointId = $request->request->getInt('point');
        if ($pointId > 0) {
            $point = $this->meetingPointRepository->find($pointId);

            if ($point?->meeting !== $meeting) {
                return $this->uploadError(
                    $this->translator->trans('The agenda point does not belong to this meeting.'),
                );
            }
        }

        try {
            $this->meetingDocumentService->uploadDocument(
                $meeting,
                $point,
                $name,
                $file,
                $this->versionLabel($request),
                $this->actor(),
            );
        } catch (FileStorageException $exception) {
            return $this->uploadError($exception->getMessage());
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Replayable]
    #[Route(
        path: '/documents/{document}/versions',
        name: 'document_version_upload',
        requirements: ['document' => '\d+'],
        methods: ['POST'],
    )]
    #[IsGranted(UserRoles::Board->value)]
    public function uploadDocumentVersion(
        Request $request,
        MeetingDocument $document,
    ): JsonResponse {
        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            return $this->uploadError($this->translator->trans('No file was uploaded.'));
        }

        try {
            $this->meetingDocumentService->uploadVersion(
                $document,
                $file,
                $this->versionLabel($request),
                $this->actor(),
            );
        } catch (FileStorageException $exception) {
            return $this->uploadError($exception->getMessage());
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Replayable]
    #[Route(
        path: '/{type}/{number}/minutes',
        name: 'minutes_upload',
        requirements: [
            'type' => 'ALV|BV|VV|Virt',
            'number' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[IsGranted(UserRoles::Board->value)]
    public function uploadMinutes(
        Request $request,
        MeetingTypes $type,
        int $number,
    ): JsonResponse {
        $meeting = $this->resolveMeeting(
            $type,
            $number,
        );

        $file = $request->files->get('file');
        if (!$file instanceof UploadedFile) {
            return $this->uploadError($this->translator->trans('No file was uploaded.'));
        }

        try {
            $this->meetingMinutesService->uploadMinutes(
                $meeting,
                $file,
                $this->versionLabel($request),
                $this->actor(),
            );
        } catch (FileStorageException $exception) {
            return $this->uploadError($exception->getMessage());
        }

        return new JsonResponse(['ok' => true]);
    }

    #[Route(
        path: '/{type}/{number}/documents/add-from-earlier',
        name: 'documents_add_from_earlier',
        requirements: [
            'type' => 'ALV|BV|VV|Virt',
            'number' => '\d+',
        ],
        methods: ['POST'],
    )]
    #[IsGranted(UserRoles::Board->value)]
    #[IsCsrfTokenValid(
        id: 'admin_meeting_add_documents',
        tokenKey: '_csrf_token',
    )]
    public function addDocumentsFromEarlierMeeting(
        Request $request,
        MeetingTypes $type,
        int $number,
    ): Response {
        $meeting = $this->resolveMeeting(
            $type,
            $number,
        );

        $documents = $request->request->all('documents');
        $points = $request->request->all('points');

        $wantedIds = [];
        foreach ($documents as $id) {
            $wantedIds[] = (int) $id;
        }

        $eligible = [];
        if ([] !== $wantedIds) {
            foreach ($this->meetingDocumentRepository->findBy(['id' => $wantedIds]) as $source) {
                if (
                    $source->meeting->type !== $type
                    || $source->meeting->number >= $number
                    || $source->isRemoved()
                ) {
                    continue;
                }

                $eligible[(int) $source->id] = $source;
            }
        }

        $existingBySeries = $this->meetingDocumentRepository->findForMeetingAndSeriesIds(
            $meeting,
            array_values(
                array_map(
                    static fn (MeetingDocument $source): int => (int) $source->series->id,
                    $eligible,
                ),
            ),
        );

        $pointIds = [];
        foreach ($eligible as $id => $source) {
            $pointId = (int) ($points[(string) $id] ?? 0);
            if ($pointId <= 0) {
                continue;
            }

            $pointIds[] = $pointId;
        }

        $pointsById = [];
        if ([] !== $pointIds) {
            foreach ($this->meetingPointRepository->findBy(['id' => $pointIds]) as $point) {
                if ($point->meeting !== $meeting) {
                    continue;
                }

                $pointsById[(int) $point->id] = $point;
            }
        }

        $latestVersions = $this->meetingDocumentRepository->findLatestVersionsForDocuments(
            array_keys($eligible),
        );

        $added = 0;
        foreach ($documents as $id) {
            $source = $eligible[(int) $id] ?? null;

            if (
                null === $source
                || isset($existingBySeries[(int) $source->series->id])
            ) {
                continue;
            }

            try {
                $this->meetingDocumentService->addFromEarlierMeeting(
                    $source,
                    $meeting,
                    $pointsById[(int) ($points[(string) $id] ?? 0)] ?? null,
                    $this->actor(),
                    $latestVersions[(int) $source->id] ?? null,
                );
                $added++;
            } catch (UniqueConstraintViolationException) {
                // Another request added this series between the check above and the insert. The failed insert
                // stays in the unit of work, so later flushes would fail on it too: stop and keep what was added.
                break;
            }
        }

        if (0 === $added) {
            $this->addFlash(
                AlertTypes::Warning->value,
                $this->translator->trans('No documents were added.'),
            );
        } else {
            $this->addFlash(
                AlertTypes::Success->value,
                $this->translator->trans('The selected documents were added.'),
            );
        }

        return $this->redirectToRoute(
            'admin/meetings/view',
            [
                'type' => $type->value,
                'number' => $number,
                '_fragment' => 'manage-agenda-pane',
            ],
            Response::HTTP_SEE_OTHER,
        );
    }

    private function resolveMeeting(
        MeetingTypes $type,
        int $number,
    ): Meeting {
        $meeting = $this->meetingRepository->findMeeting(
            $type,
            $number,
        );

        if (null === $meeting) {
            throw $this->createNotFoundException();
        }

        return $meeting;
    }

    private function versionLabel(Request $request): string
    {
        $label = trim($request->request->getString('versionLabel'));

        return '' === $label
            ? $this->versionLabelSuggester->suggest(null)
            : $label;
    }

    private function actor(): User
    {
        $user = $this->getUser();
        assert($user instanceof User);

        return $user;
    }

    private function uploadError(string $message): JsonResponse
    {
        return new JsonResponse(
            ['error' => $message],
            Response::HTTP_UNPROCESSABLE_ENTITY,
        );
    }
}
