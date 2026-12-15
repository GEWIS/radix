<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingPoint;
use App\Entity\Register\Enums\MeetingTypes;
use App\Repository\Association\MeetingDocumentCommentRepository;
use App\Repository\Association\MeetingDocumentRepository;
use App\Repository\Association\MeetingReferenceSelectionRepository;
use App\Repository\Association\MeetingRepository;
use App\ViewModel\Association\DecisionListEntry;
use App\ViewModel\Association\MeetingPointView;
use App\ViewModel\Association\MeetingReadiness;
use App\ViewModel\Association\MeetingStatus;
use App\ViewModel\Association\MeetingView;
use App\ViewModel\Association\NearbyMeeting;
use DateTimeImmutable;

use function array_count_values;
use function array_filter;
use function array_keys;
use function array_map;
use function array_unique;
use function array_values;
use function count;
use function spl_object_id;
use function trim;
use function usort;

/**
 * Assembles the read side of the meeting pages: the member view, the management readiness checklist, and the derived
 * meeting status.
 */
final readonly class MeetingQueryService
{
    public function __construct(
        private MeetingRepository $meetingRepository,
        private MeetingDocumentRepository $meetingDocumentRepository,
        private MeetingDocumentCommentRepository $meetingDocumentCommentRepository,
        private MeetingReferenceSelectionRepository $meetingReferenceSelectionRepository,
        private MeetingPointDecisionMatcher $matcher,
    ) {
    }

    public function getMeetingView(
        MeetingTypes $type,
        int $number,
        bool $includeRemoved = false,
    ): ?MeetingView {
        $meeting = $this->meetingRepository->findMeeting(
            $type,
            $number,
        );

        if (null === $meeting) {
            return null;
        }

        // Sort in PHP rather than trusting the collection's load-time order: a live action can have changed positions
        // in the same request, and the already-initialised collection would still be in its old order.
        $points = array_values($meeting->getPoints()->toArray());
        usort(
            $points,
            static fn (MeetingPoint $a, MeetingPoint $b): int => [
                $a->displayPosition,
                $a->id,
            ]
                <=> [
                    $b->displayPosition,
                    $b->id,
                ],
        );

        $decisions = array_values($meeting->getDecisions()->toArray());
        $references = $this->meetingReferenceSelectionRepository->findForMeeting($meeting);

        $documentsByPointId = [];
        $meetingLevelDocuments = [];
        $documentCount = count($references);
        $documentIds = [];
        $seriesIds = [];
        $discussionOpen = [];
        $now = new DateTimeImmutable();
        $documents = $this->meetingDocumentRepository->findForMeeting(
            $meeting,
            $includeRemoved,
        );
        foreach ($documents as $document) {
            if (!$document->isRemoved()) {
                $documentCount++;
            }

            $documentIds[] = (int) $document->id;
            $seriesIds[] = (int) $document->series->id;
            $discussionOpen[(int) $document->id] = $document->isDiscussionOpen($now);
            $point = $document->point;

            if (null === $point) {
                $meetingLevelDocuments[] = $document;
                continue;
            }

            $documentsByPointId[(int) $point->id][] = $document;
        }

        $commentCountsByDocument = $this->meetingDocumentCommentRepository->countForDocumentIds($documentIds);
        $commentCountsBySeries = $this->meetingDocumentCommentRepository->countForSeriesIds(
            array_values(array_unique($seriesIds)),
        );
        $commentCounts = [];
        $seriesCommentCounts = [];
        foreach ($documents as $document) {
            $id = (int) $document->id;
            $commentCounts[$id] = $commentCountsByDocument[$id] ?? 0;
            $seriesCommentCounts[$id] = $commentCountsBySeries[(int) $document->series->id] ?? 0;
        }

        $match = $this->matcher->match(
            $points,
            $decisions,
        );

        $pointViews = [];
        $pointByDecisionHash = [];
        foreach ($points as $point) {
            $matchedDecisions = $match->decisionsForPoint($point);
            $pointViews[] = new MeetingPointView(
                $point,
                $documentsByPointId[(int) $point->id] ?? [],
                $matchedDecisions,
            );

            foreach ($matchedDecisions as $decision) {
                $pointByDecisionHash[spl_object_id($decision)] = $point;
            }
        }

        $decisionEntries = [];
        foreach ($decisions as $decision) {
            $point = $pointByDecisionHash[spl_object_id($decision)] ?? null;
            $decisionEntries[] = new DecisionListEntry(
                $decision,
                $point,
                null === $point ? 0 : count($documentsByPointId[(int) $point->id] ?? []),
            );
        }

        return new MeetingView(
            $meeting,
            $this->getStatus($meeting),
            $pointViews,
            $meetingLevelDocuments,
            $decisionEntries,
            $match->unmatched,
            $references,
            $meeting->getMinutes(),
            $meeting->localDetails,
            $documentCount,
            $commentCounts,
            $seriesCommentCounts,
            $discussionOpen,
        );
    }

    /**
     * A meeting is complete once decisions have been recorded or minutes have been uploaded; between the meeting date
     * and that moment it is shown as "being processed".
     */
    public function getStatus(Meeting $meeting): MeetingStatus
    {
        return MeetingStatus::derive(
            $meeting->date,
            !$meeting->getDecisions()->isEmpty(),
            null !== $meeting->getMinutes()?->getLatestVersion(),
        );
    }

    public function getReadiness(MeetingView $view): MeetingReadiness
    {
        $numbers = array_map(
            static fn (MeetingPointView $pointView): string => trim($pointView->point->number),
            $view->points,
        );
        $duplicates = array_keys(array_filter(
            array_count_values($numbers),
            static fn (int $occurrences): bool => $occurrences > 1,
        ));

        $details = $view->localDetails;

        return new MeetingReadiness(
            count($view->points),
            $view->documentCount - count($view->references),
            count($view->references),
            null !== $view->minutes?->getLatestVersion(),
            null !== $details && (null !== $details->startTime || null !== $details->location),
            $duplicates,
            count($view->unmatchedDecisions),
        );
    }

    /**
     * @return list<NearbyMeeting>
     */
    public function getNearbyMeetings(Meeting $meeting): array
    {
        return array_map(
            static fn (array $row): NearbyMeeting => new NearbyMeeting(
                $row['type'],
                $row['number'],
                $row['date'],
            ),
            $this->meetingRepository->findNearby($meeting),
        );
    }
}
