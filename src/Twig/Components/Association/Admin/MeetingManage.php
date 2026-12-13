<?php

declare(strict_types=1);

namespace App\Twig\Components\Association\Admin;

use App\Attribute\Application\WritesOnRender;
use App\Entity\Association\Enums\MeetingDocumentTag;
use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingActivityLog;
use App\Entity\Association\MeetingDocument;
use App\Entity\Association\MeetingPoint;
use App\Entity\Association\MeetingReferenceSelection;
use App\Entity\Association\ReferenceDocument;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Exception\Association\DocumentTagConflict;
use App\Exception\Association\DocumentTagsLocked;
use App\Exception\Register\AnnulmentNotPossible;
use App\Exception\Register\CounterpartNotPossible;
use App\Exception\Register\DecisionNamesDeletedMember;
use App\Exception\Register\DecisionStillReferenced;
use App\Repository\Association\MeetingActivityLogRepository;
use App\Repository\Association\MeetingDocumentRepository;
use App\Repository\Association\MeetingPointRepository;
use App\Repository\Association\MeetingRepository;
use App\Repository\Association\ReferenceDocumentRepository;
use App\Service\Association\MeetingDocumentService;
use App\Service\Association\MeetingLocalDetailsService;
use App\Service\Association\MeetingMinutesService;
use App\Service\Association\MeetingQueryService;
use App\Service\Association\ReferenceDocumentService;
use App\Service\Association\VersionLabelSuggester;
use App\Service\Register\Meeting as RegisterMeetingService;
use App\Twig\Components\Application\RequiresBoardWithSudoTrait;
use App\ViewModel\Association\MeetingReadiness;
use App\ViewModel\Association\MeetingView;
use App\ViewModel\Register\MeetingView as RegisterMeetingView;
use DateTimeImmutable;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Contracts\Translation\TranslatorInterface;
use Symfony\UX\LiveComponent\Attribute\AsLiveComponent;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;
use Symfony\UX\LiveComponent\Attribute\PreReRender;
use Symfony\UX\LiveComponent\DefaultActionTrait;
use Symfony\UX\TwigComponent\Attribute\PostMount;

use function array_map;
use function array_values;
use function assert;
use function strval;
use function trim;

/**
 * The management page of one meeting: inline-editable agenda points with their documents, and the minutes. Edits
 * persist as they are made (blur/change), so there is no page-level form; uploads go through the XHR endpoints of
 * {@see \App\Controller\Association\AdminMeetingController}, which trigger a re-render of this component on success.
 *
 * Like the sign-up overview this component writes to the database, so access is re-asserted on every action: a live
 * request is independent of the gated page that embedded the component.
 *
 * A board member keeps a meeting: its agenda, the documents filed under it, the reference selection, the time and
 * place, and the minutes. What was decided in it belongs to the register instead, so the actions that write to the
 * register require the register administrator on top of that, and the decisions tab offers a board member nothing
 * but the list.
 */
#[WritesOnRender]
#[AsLiveComponent(
    name: 'Association:Admin:MeetingManage',
    template: 'components/Association/Admin/MeetingManage.html.twig',
)]
#[IsGranted(UserRoles::Board->value)]
final class MeetingManage
{
    use DefaultActionTrait;
    use RequiresBoardWithSudoTrait;

    #[LiveProp]
    public MeetingTypes $type;

    #[LiveProp]
    public int $number;

    /**
     * The earlier meeting whose documents the add-from-earlier panel lists; null means the immediately previous
     * meeting.
     */
    #[LiveProp]
    public ?int $earlierMeetingNumber = null;

    /** @var list<Meeting>|null */
    private ?array $earlierMeetings = null;

    /**
     * Pending inline edits of agenda points, keyed by point id: `{number?: string, title?: string}`. Applied and
     * cleared by {@see syncEdits()} on the next request.
     *
     * @var array<int|string, array<string, string>>
     */
    #[LiveProp(writable: true)]
    public array $pointEdits = [];

    /**
     * Pending inline document edits, keyed by document id: `{name?: string, discussionClosesAt?: string}`.
     *
     * @var array<int|string, array<string, string>>
     */
    #[LiveProp(writable: true)]
    public array $documentEdits = [];

    /**
     * Pending version pins of reference selections, keyed by library document id.
     *
     * @var array<int|string, string>
     */
    #[LiveProp(writable: true)]
    public array $pins = [];

    /**
     * Pending time and place edits: `{startTime?: string, location?: string}`.
     *
     * @var array<string, string>
     */
    #[LiveProp(writable: true)]
    public array $details = [];

    // Transient, rendered once in this component's own markup.
    public ?string $feedback = null;
    public ?string $savedAt = null;

    private ?MeetingView $view = null;

    public function __construct(
        private readonly Security $security,
        private readonly TranslatorInterface $translator,
        private readonly RegisterMeetingService $registerMeetingService,
        private readonly MeetingQueryService $meetingQueryService,
        private readonly MeetingRepository $meetingRepository,
        private readonly MeetingPointRepository $meetingPointRepository,
        private readonly MeetingDocumentRepository $meetingDocumentRepository,
        private readonly MeetingActivityLogRepository $meetingActivityLogRepository,
        private readonly RequestStack $requestStack,
        private readonly MeetingDocumentService $meetingDocumentService,
        private readonly MeetingMinutesService $meetingMinutesService,
        private readonly ReferenceDocumentRepository $referenceDocumentRepository,
        private readonly ReferenceDocumentService $referenceDocumentService,
        private readonly MeetingLocalDetailsService $meetingLocalDetailsService,
        private readonly VersionLabelSuggester $versionLabelSuggester,
    ) {
    }

    /**
     * Every library document with this meeting's selection of it (or null when not selected), for the reference tab.
     *
     * @return list<array{document: ReferenceDocument, selection: ?MeetingReferenceSelection}>
     */
    public function getReferenceOptions(): array
    {
        $selectionsByDocumentId = [];
        foreach ($this->getView()->references as $selection) {
            $selectionsByDocumentId[(int) $selection->referenceDocument->id] = $selection;
        }

        $options = [];
        foreach ($this->referenceDocumentRepository->findAllWithUsageCounts() as [$document]) {
            $options[] = [
                'document' => $document,
                'selection' => $selectionsByDocumentId[(int) $document->id] ?? null,
            ];
        }

        return $options;
    }

    /**
     * The register's side of this meeting, for the decisions tab: what was decided, in the language being read, and the
     * numbers a new decision would get, which the projection does not contain. Null when the register has no record of
     * the meeting, in which case there is nothing to record a decision against either.
     */
    public function getRegisterView(): ?RegisterMeetingView
    {
        $this->assertAccess();

        return $this->registerMeetingService->getMeetingView(
            $this->type,
            $this->number,
        );
    }

    public function getView(): MeetingView
    {
        $this->assertAccess();

        if (null !== $this->view) {
            return $this->view;
        }

        $view = $this->meetingQueryService->getMeetingView(
            $this->type,
            $this->number,
            true,
        );

        if (null === $view) {
            throw new NotFoundHttpException('Meeting not found.');
        }

        $this->view = $view;

        return $view;
    }

    /**
     * The props are dehydrated before the template renders, so filling these arrays during the render leaves them
     * empty for the client. This covers the first render of the page; {@see syncEdits()} covers every render after
     * it.
     */
    #[PostMount]
    public function seedInitialEdits(): void
    {
        $requested = $this->requestStack->getCurrentRequest()?->query->getInt('fromMeeting');
        if (
            null === $this->earlierMeetingNumber
            && null !== $requested
            && $requested > 0
        ) {
            $this->earlierMeetingNumber = $requested;
        }

        $this->seedEdits($this->getView());
    }

    /**
     * Fill the pending-edit arrays with what is on screen.
     *
     * The inline inputs bind to a path inside one of them, `pointEdits.<id>.title` and the like, and a model path
     * is only valid to the client if every level of it already exists among the component's props. Left empty, as
     * they are before anything has been edited and again after {@see syncEdits()} clears them, the first change in
     * any of those inputs fails with "Invalid model name".
     *
     * Only missing keys are filled, never existing ones: on a re-render the arrays come back with what the
     * reader typed, and seeding over that would undo it. {@see syncEdits()} compares against what is stored before
     * writing anything, so seeding the current values does not turn into a write of every row.
     */
    private function seedEdits(MeetingView $view): void
    {
        foreach ($view->points as $pointView) {
            $id = (string) $pointView->point->id;
            $this->pointEdits[$id]['number'] ??= $pointView->point->number;
            $this->pointEdits[$id]['title'] ??= $pointView->point->title;

            foreach ($pointView->documents as $document) {
                $this->seedDocumentEdit($document);
            }
        }

        foreach ($view->meetingLevelDocuments as $document) {
            $this->seedDocumentEdit($document);
        }

        foreach ($view->references as $selection) {
            $version = $selection->pinnedVersion;

            if (null === $version) {
                continue;
            }

            $this->pins[(string) $selection->referenceDocument->id] ??= (string) $version->id;
        }

        $this->details['startTime'] ??= $view->localDetails?->startTime?->format('H:i') ?? '';
        $this->details['location'] ??= $view->localDetails->location ?? '';
    }

    private function seedDocumentEdit(MeetingDocument $document): void
    {
        $id = (string) $document->id;
        $this->documentEdits[$id]['name'] ??= $document->name;
        $this->documentEdits[$id]['discussionClosesAt'] ??= $document->discussionClosesAt?->format('Y-m-d\TH:i') ?? '';
    }

    /**
     * The earlier meetings of this type a document can be added from, newest first.
     *
     * @return list<Meeting>
     */
    public function getEarlierMeetings(): array
    {
        return $this->earlierMeetings ??= $this->meetingRepository->findPrevious(
            $this->meeting(),
            50,
        );
    }

    /**
     * The earlier meeting selected with `?fromMeeting=`; the immediately previous meeting by default.
     */
    public function getEarlierMeeting(): ?Meeting
    {
        $previous = $this->getEarlierMeetings();

        if (null !== $this->earlierMeetingNumber) {
            foreach ($previous as $meeting) {
                if ($meeting->number === $this->earlierMeetingNumber) {
                    return $meeting;
                }
            }
        }

        return $previous[0] ?? null;
    }

    /**
     * @return list<MeetingDocument>
     */
    public function getEarlierMeetingDocuments(): array
    {
        $source = $this->getEarlierMeeting();

        return null === $source
            ? []
            : $this->meetingDocumentRepository->findForMeeting($source);
    }

    public function getReadiness(): MeetingReadiness
    {
        return $this->meetingQueryService->getReadiness($this->getView());
    }

    /**
     * @return list<MeetingActivityLog>
     */
    public function getActivity(): array
    {
        return $this->meetingActivityLogRepository->findRecentForMeeting($this->getView()->meeting);
    }

    public function suggestLabel(?string $previousLabel): string
    {
        return $this->versionLabelSuggester->suggest($previousLabel);
    }

    /**
     * Applies the pending inline edits delivered with this request, before rendering.
     */
    #[PreReRender]
    public function syncEdits(): void
    {
        $this->assertAccess();

        $applied = false;

        foreach ($this->pointEdits as $id => $fields) {
            $point = $this->point((int) $id);

            if (null === $point) {
                continue;
            }

            $number = trim(strval($fields['number'] ?? $point->number));
            $title = trim(strval($fields['title'] ?? $point->title));

            // These arrays are seeded with what is on screen so the inputs have a model path to bind to, so most of
            // what is in them on any given save is not an edit at all.
            if (
                $number === $point->number
                && $title === $point->title
            ) {
                continue;
            }

            $this->meetingDocumentService->updatePoint(
                $point,
                $number,
                $title,
                $this->actor(),
            );
            $applied = true;
        }

        foreach ($this->documentEdits as $id => $fields) {
            $document = $this->document((int) $id);

            if (null === $document) {
                continue;
            }

            $name = trim(strval($fields['name'] ?? ''));
            if (
                '' !== $name
                && $name !== $document->name
            ) {
                $this->meetingDocumentService->renameDocument(
                    $document,
                    $name,
                    $this->actor(),
                );
                $applied = true;
            }

            $deadlineValue = trim(strval($fields['discussionClosesAt'] ?? ''));
            $currentDeadline = $document->discussionClosesAt?->format('Y-m-d\TH:i') ?? '';
            if ($deadlineValue === $currentDeadline) {
                continue;
            }

            $deadline = '' === $deadlineValue
                ? null
                : DateTimeImmutable::createFromFormat(
                    'Y-m-d\TH:i',
                    $deadlineValue,
                );
            $parseErrors = '' === $deadlineValue
                ? false
                : DateTimeImmutable::getLastErrors();

            if (
                false === $deadline
                || (
                    false !== $parseErrors
                    && (
                        0 < $parseErrors['warning_count']
                        || 0 < $parseErrors['error_count']
                    )
                )
            ) {
                $this->feedback = new TranslatableMessage('Enter a valid discussion deadline.')
                    ->trans($this->translator);

                continue;
            }

            $this->meetingDocumentService->setDiscussionClosesAt(
                $document,
                $deadline,
                $this->actor(),
            );
            $applied = true;
        }

        foreach ($this->pins as $id => $versionId) {
            $document = $this->referenceDocumentRepository->find((int) $id);

            if (null === $document) {
                continue;
            }

            $version = null;
            foreach ($document->getVersions() as $candidate) {
                if ($candidate->id === (int) $versionId) {
                    $version = $candidate;
                    break;
                }
            }

            if (
                null === $version
                || $version === $this->selectionFor($document)?->pinnedVersion
            ) {
                continue;
            }

            $this->referenceDocumentService->pinVersion(
                $this->meeting(),
                $document,
                $version,
                $this->actor(),
            );
            $applied = true;
        }

        if ([] !== $this->details) {
            $existing = $this->meeting()->localDetails;
            $startTime = strval($this->details['startTime'] ?? $existing?->startTime?->format('H:i') ?? '');
            $location = strval($this->details['location'] ?? $existing->location ?? '');

            if (
                $startTime !== ($existing?->startTime?->format('H:i') ?? '')
                || $location !== ($existing->location ?? '')
            ) {
                $this->meetingLocalDetailsService->updateDetails(
                    $this->meeting(),
                    $startTime,
                    $location,
                    $this->actor(),
                );
                $applied = true;
            }
        }

        $this->pointEdits = [];
        $this->documentEdits = [];
        $this->pins = [];
        $this->details = [];

        if ($applied) {
            $this->markSaved();
        }

        // Seeded again with the current values, because the render that follows is what the client binds its
        // inputs to, and an action may have added or deleted a point.
        $this->seedEdits($this->getView());
    }

    #[LiveAction]
    public function toggleReference(#[LiveArg]
    int $id,): void
    {
        $this->assertAccess();

        $document = $this->referenceDocumentRepository->find($id);
        if (null === $document) {
            return;
        }

        $this->referenceDocumentService->toggleSelection(
            $this->meeting(),
            $document,
            $this->actor(),
        );
        $this->markSaved();
    }

    #[LiveAction]
    public function carryOver(): void
    {
        $this->assertAccess();

        $this->referenceDocumentService->carryOverSelection(
            $this->meeting(),
            $this->actor(),
        );
        $this->markSaved();
    }

    #[LiveAction]
    public function addPoint(): void
    {
        $this->assertAccess();

        $this->meetingDocumentService->createPoint(
            $this->getView()->meeting,
            '',
            '',
            $this->actor(),
        );
        $this->markSaved();
    }

    #[LiveAction]
    public function deletePoint(#[LiveArg]
    int $id,): void
    {
        $this->assertAccess();

        $point = $this->point($id);
        if (null === $point) {
            return;
        }

        $this->meetingDocumentService->deletePoint(
            $point,
            $this->actor(),
        );
        $this->markSaved();
    }

    #[LiveAction]
    public function deleteDocument(#[LiveArg]
    int $id,): void
    {
        $this->assertAccess();

        $document = $this->document($id);
        if (null === $document) {
            return;
        }

        $this->meetingDocumentService->deleteDocument(
            $document,
            $this->actor(),
        );
        $this->markSaved();
    }

    #[LiveAction]
    public function toggleDocumentTag(
        #[LiveArg]
        int $id,
        #[LiveArg]
        string $tag,
    ): void {
        $this->assertAccess();

        $document = $this->document($id);
        $value = MeetingDocumentTag::tryFrom($tag);

        if (
            null === $document
            || null === $value
        ) {
            return;
        }

        try {
            $this->meetingDocumentService->toggleTag(
                $document,
                $value,
                $this->actor(),
            );
            if (
                MeetingDocumentTag::Discussion === $value
                && !$document->hasTag(MeetingDocumentTag::Discussion)
            ) {
                // toggleTag() clears the deadline when the Discussion tag is removed. syncEdits() runs after this
                // action and would write the deadline back: the edit cache still contains the old one.
                $this->documentEdits[(string) $id]['discussionClosesAt'] = '';
            }

            $this->markSaved();
        } catch (DocumentTagsLocked) {
            $this->feedback = new TranslatableMessage(
                'Tags can no longer be changed once the meeting has taken place.',
            )->trans($this->translator);
        } catch (DocumentTagConflict) {
            $this->feedback = new TranslatableMessage(
                'A document cannot be open for discussion and marked for decision at the same time.',
            )->trans($this->translator);
        }
    }

    #[LiveAction]
    public function restoreDocument(#[LiveArg]
    int $id,): void
    {
        $this->assertAccess();

        $document = $this->document($id);
        if (null === $document) {
            return;
        }

        $this->meetingDocumentService->restoreDocument(
            $document,
            $this->actor(),
        );
        $this->markSaved();
    }

    #[LiveAction]
    public function closeDiscussion(#[LiveArg]
    int $id,): void
    {
        $this->assertAccess();

        $document = $this->document($id);
        if (null === $document) {
            return;
        }

        $now = new DateTimeImmutable();
        $this->meetingDocumentService->setDiscussionClosesAt(
            $document,
            $now,
            $this->actor(),
        );
        $this->documentEdits[(string) $id]['discussionClosesAt'] = $now->format('Y-m-d\TH:i');
        $this->markSaved();
    }

    #[LiveAction]
    public function clearDiscussionDeadline(#[LiveArg]
    int $id,): void
    {
        $this->assertAccess();

        $document = $this->document($id);
        if (null === $document) {
            return;
        }

        $this->meetingDocumentService->setDiscussionClosesAt(
            $document,
            null,
            $this->actor(),
        );
        $this->documentEdits[(string) $id]['discussionClosesAt'] = '';
        $this->markSaved();
    }

    /**
     * Remove one decision of this meeting from the register, along with everything it recorded.
     *
     * The register rejects a decision that a later one builds on, which is the reason this reports feedback rather
     * than redirecting: the reader stays on the meeting and is shown why nothing was removed.
     */
    #[LiveAction]
    public function deleteDecision(
        #[LiveArg]
        int $point,
        #[LiveArg]
        int $number,
    ): void {
        $this->assertRegisterAccess();

        try {
            $deleted = $this->registerMeetingService->deleteDecision(
                $this->type,
                $this->number,
                $point,
                $number,
            );
        } catch (DecisionStillReferenced) {
            $this->feedback = new TranslatableMessage('Other decisions still refer to this one.')
                ->trans($this->translator);

            return;
        } catch (DecisionNamesDeletedMember) {
            $this->feedback = new TranslatableMessage(
                'This decision names a member who has been deleted, and is what their record is kept for.',
            )->trans($this->translator);

            return;
        } catch (AnnulmentNotPossible) {
            $this->feedback = new TranslatableMessage(
                'Removing this annulment would restore a decision that later decisions have since overtaken.',
            )->trans($this->translator);

            return;
        }

        // Two secretaries can have this page open at once, and the second one to act on it deletes nothing. Reporting
        // success either way would have them believe they removed something they did not.
        if (!$deleted) {
            $this->feedback = new TranslatableMessage('This decision no longer exists.')->trans($this->translator);

            return;
        }

        $this->markSaved();
    }

    /**
     * Record that a virtual decision is the counterpart of one of this meeting's decisions.
     *
     * The virtual decision is named by its four coordinates rather than looked up here, because that is what the
     * search it is picked from returns.
     */
    #[LiveAction]
    public function linkVirtualCounterpart(
        #[LiveArg]
        int $point,
        #[LiveArg]
        int $number,
        #[LiveArg]
        string $virtualType,
        #[LiveArg]
        int $virtualMeeting,
        #[LiveArg]
        int $virtualPoint,
        #[LiveArg]
        int $virtualDecision,
    ): void {
        $this->assertRegisterAccess();

        $type = MeetingTypes::tryFrom($virtualType);

        if (null === $type) {
            $this->feedback = $this->cannotBeCounterparts();

            return;
        }

        try {
            $linked = $this->registerMeetingService->linkVirtualCounterpart(
                $this->type,
                $this->number,
                $point,
                $number,
                $type,
                $virtualMeeting,
                $virtualPoint,
                $virtualDecision,
            );
        } catch (CounterpartNotPossible) {
            // The button is only offered on a meeting that is not virtual and the lookup returns virtual
            // decisions only, so the one way to arrive here is a decision removed between picking it and confirming.
            $this->feedback = $this->cannotBeCounterparts();

            return;
        }

        $this->reportWritten($linked);
    }

    #[LiveAction]
    public function unlinkVirtualCounterpart(
        #[LiveArg]
        string $virtualType,
        #[LiveArg]
        int $virtualMeeting,
        #[LiveArg]
        int $virtualPoint,
        #[LiveArg]
        int $virtualDecision,
    ): void {
        $this->assertRegisterAccess();

        $type = MeetingTypes::tryFrom($virtualType);

        if (null === $type) {
            $this->feedback = $this->cannotBeCounterparts();

            return;
        }

        $this->reportWritten($this->registerMeetingService->unlinkVirtualCounterpart(
            $type,
            $virtualMeeting,
            $virtualPoint,
            $virtualDecision,
        ));
    }

    #[LiveAction]
    public function deleteMinutes(): void
    {
        $this->assertAccess();

        $this->meetingMinutesService->deleteMinutes(
            $this->getView()->meeting,
            $this->actor(),
        );
        $this->markSaved();
    }

    /**
     * @param array<array-key, int|string> $orderedIds
     */
    #[LiveAction]
    public function reorderPoints(#[LiveArg]
    array $orderedIds,): void
    {
        $this->assertAccess();

        $this->meetingDocumentService->reorderPoints(
            $this->getView()->meeting,
            $this->normaliseIds($orderedIds),
            $this->actor(),
        );
        $this->markSaved();
    }

    /**
     * @param array<array-key, int|string> $orderedIds
     */
    #[LiveAction]
    public function reorderDocuments(
        #[LiveArg]
        array $orderedIds,
        #[LiveArg]
        ?int $pointId = null,
    ): void {
        $this->assertAccess();

        $point = null;
        if (null !== $pointId) {
            $point = $this->point($pointId);

            if (null === $point) {
                return;
            }
        }

        $this->meetingDocumentService->reorderDocuments(
            $this->getView()->meeting,
            $point,
            $this->normaliseIds($orderedIds),
            $this->actor(),
        );
        $this->markSaved();
    }

    /**
     * This meeting's selection of a library document, if it has one.
     */
    private function selectionFor(ReferenceDocument $document): ?MeetingReferenceSelection
    {
        foreach ($this->getView()->references as $selection) {
            if ($selection->referenceDocument->id === $document->id) {
                return $selection;
            }
        }

        return null;
    }

    private function point(int $id): ?MeetingPoint
    {
        $point = $this->meetingPointRepository->find($id);

        if ($point?->meeting !== $this->meeting()) {
            return null;
        }

        return $point;
    }

    private function document(int $id): ?MeetingDocument
    {
        $document = $this->meetingDocumentRepository->find($id);

        if ($document?->meeting !== $this->meeting()) {
            return null;
        }

        return $document;
    }

    private function meeting(): Meeting
    {
        return $this->getView()->meeting;
    }

    private function cannotBeCounterparts(): string
    {
        return new TranslatableMessage('These two decisions cannot be one another\'s counterpart.')
            ->trans($this->translator);
    }

    /**
     * What a write to the register's side of this meeting reports.
     *
     * Two secretaries can have this page open at once, and the second one to act on a decision the first has removed
     * changes nothing. Reporting success either way would have them believe otherwise.
     */
    private function reportWritten(bool $written): void
    {
        if (!$written) {
            $this->feedback = new TranslatableMessage('This decision no longer exists.')->trans($this->translator);

            return;
        }

        $this->markSaved();
    }

    private function markSaved(): void
    {
        $this->view = null;
        $this->savedAt = new DateTimeImmutable()->format('H:i');
    }

    private function actor(): User
    {
        $user = $this->security->getUser();
        assert($user instanceof User);

        return $user;
    }

    /**
     * What is decided in a meeting is the register's record rather than the board's, so writing to it requires the
     * register administrator where the rest of this component requires a board seat.
     */
    private function assertRegisterAccess(): void
    {
        $this->assertAccess();

        if ($this->security->isGranted(UserRoles::RegisterAdmin->value)) {
            return;
        }

        throw new AccessDeniedException();
    }

    /**
     * @param array<array-key, int|string> $ids
     *
     * @return list<int>
     */
    private function normaliseIds(array $ids): array
    {
        return array_values(array_map(
            static fn (int|string $id): int => (int) $id,
            $ids,
        ));
    }
}
