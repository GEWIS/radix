<?php

declare(strict_types=1);

namespace App\Controller\Association;

use App\Entity\Association\MeetingDocumentVersion;
use App\Entity\Association\MeetingMinutesVersion;
use App\Entity\Association\ReferenceDocumentVersion;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\User\Enums\UserRoles;
use App\Repository\Association\MeetingRepository;
use App\Service\Application\FileDownloadHelper;
use App\Service\Association\MeetingDocumentZipBuilder;
use App\Service\Association\MeetingQueryService;
use NumberFormatter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

use function sprintf;
use function strtoupper;

#[IsGranted(
    attribute: UserRoles::User->value,
    message: 'You are not allowed to view meetings.',
)]
#[Route(
    path: '/meetings',
    name: 'meetings/',
)]
class MeetingController extends AbstractController
{
    public function __construct(
        private readonly MeetingQueryService $meetingQueryService,
        private readonly MeetingRepository $meetingRepository,
        private readonly MeetingDocumentZipBuilder $zipBuilder,
        private readonly FileDownloadHelper $fileDownloadHelper,
    ) {
    }

    #[Route(
        path: '',
        name: 'index',
    )]
    public function index(): Response
    {
        return $this->render('association/meetings/index.html.twig');
    }

    #[Route(
        path: '/search',
        name: 'search',
    )]
    public function search(): Response
    {
        return $this->render('association/meetings/search.html.twig');
    }

    #[Route(
        path: '/{type}/{number}',
        name: 'view',
        requirements: [
            'type' => 'gmm|bm|cm|virt',
            'number' => '\d+',
        ],
    )]
    public function view(
        Request $request,
        string $type,
        int $number,
    ): Response {
        $view = $this->meetingQueryService->getMeetingView(
            MeetingTypes::tryFromSearch(strtoupper($type)),
            $number,
        );

        if (null === $view) {
            throw $this->createNotFoundException();
        }

        $formatter = new NumberFormatter(
            $request->getLocale(),
            NumberFormatter::ORDINAL,
        );

        return $this->render(
            'association/meetings/view.html.twig',
            [
                'view' => $view,
                'ordinalNumber' => $formatter->format($number),
                'nearby' => $this->meetingQueryService->getNearbyMeetings($view->meeting),
            ],
        );
    }

    #[Route(
        path: '/{type}/{number}/documents.zip',
        name: 'documents_zip',
        requirements: [
            'type' => 'gmm|bm|cm|virt',
            'number' => '\d+',
        ],
        methods: ['GET'],
    )]
    public function downloadAllDocuments(
        string $type,
        int $number,
    ): Response {
        $meeting = $this->meetingRepository->find([
            'type' => MeetingTypes::tryFromSearch(strtoupper($type)),
            'number' => $number,
        ]);
        if (null === $meeting) {
            throw $this->createNotFoundException();
        }

        $zipPath = $this->zipBuilder->build($meeting);
        if (null === $zipPath) {
            throw $this->createNotFoundException();
        }

        $response = new BinaryFileResponse($zipPath);
        $response->deleteFileAfterSend();
        $response->headers->set(
            'Content-Type',
            'application/zip',
        );
        $response->headers->set(
            'Content-Disposition',
            HeaderUtils::makeDisposition(
                HeaderUtils::DISPOSITION_ATTACHMENT,
                sprintf(
                    '%s %d documents.zip',
                    strtoupper($type),
                    $number,
                ),
            ),
        );

        return $response;
    }

    #[Route(
        path: '/documents/{version}/download',
        name: 'document_download',
        requirements: ['version' => '\d+'],
        methods: ['GET'],
    )]
    public function downloadDocument(MeetingDocumentVersion $version): Response
    {
        return $this->fileDownloadHelper->download(
            $version->path,
            sprintf(
                '%s (%s).pdf',
                $version->document->name,
                $version->versionLabel,
            ),
            'application/pdf',
            false,
        );
    }

    #[Route(
        path: '/minutes/{version}/download',
        name: 'minutes_download',
        requirements: ['version' => '\d+'],
        methods: ['GET'],
    )]
    public function downloadMinutes(MeetingMinutesVersion $version): Response
    {
        $meeting = $version->minutes->meeting;

        return $this->fileDownloadHelper->download(
            $version->path,
            sprintf(
                '%s %d minutes (%s).pdf',
                $meeting->type->value,
                $meeting->number,
                $version->versionLabel,
            ),
            'application/pdf',
        );
    }

    #[Route(
        path: '/reference/{version}/download',
        name: 'reference_download',
        requirements: ['version' => '\d+'],
        methods: ['GET'],
    )]
    public function downloadReference(ReferenceDocumentVersion $version): Response
    {
        return $this->fileDownloadHelper->download(
            $version->path,
            sprintf(
                '%s (%s).pdf',
                $version->referenceDocument->name,
                $version->versionLabel,
            ),
            'application/pdf',
        );
    }
}
