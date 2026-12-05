<?php

declare(strict_types=1);

namespace App\DataFixtures\Decision;

use App\DataFixtures\User\UserFixture;
use App\Entity\Application\Enums\StorageNamespace;
use App\Entity\Decision\Enums\MeetingDocumentCommentReactionType;
use App\Entity\Decision\Enums\MeetingDocumentCommentRemovalReason;
use App\Entity\Decision\Enums\MeetingDocumentTag;
use App\Entity\Decision\Meeting;
use App\Entity\Decision\MeetingDocument;
use App\Entity\Decision\MeetingDocumentComment;
use App\Entity\Decision\MeetingDocumentCommentReaction;
use App\Entity\Decision\MeetingDocumentSeries;
use App\Entity\Decision\MeetingDocumentVersion;
use App\Entity\Decision\MeetingPoint;
use App\Entity\User\User;
use App\Service\Application\FileStorage;
use DateTimeImmutable;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Common\DataFixtures\DependentFixtureInterface;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ObjectManager;
use Override;
use RuntimeException;

use function file_put_contents;
use function sprintf;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

/**
 * Documents on the complete GMM and the upcoming one, with the discussion each carries.
 *
 * Between them the threads cover every state a comment can be in: a closed and an open discussion, replies several
 * levels deep, agree and disagree reactions from several members, a comment withdrawn by its author, comments removed
 * by the board with several reasons (including "other", which carries an explanation), a locked thread, and a comment
 * written about a version the document has since outgrown. The budget is on both meetings, so its thread shows the
 * single series behind two appearances: the comments posted under the complete GMM are the upcoming meeting's
 * previous discussion.
 *
 * Also: one document that migrated from the legacy flat model (no agenda point, no uploader, unknown upload date) and
 * version history on the agenda.
 */
class MeetingDocumentFixture extends Fixture implements DependentFixtureInterface, FixtureGroupInterface
{
    /**
     * The comments written here, with the moment they are meant to have been written.
     *
     * The timestampable trait sets `createdAt` on persist, so the ordering of a thread is only deterministic once the
     * moments are written back after the flush; they are also what makes the seed read as a discussion that happened.
     *
     * @var list<array{0: MeetingDocumentComment, 1: DateTimeImmutable}>
     */
    private array $backdated = [];

    public function __construct(private readonly FileStorage $fileStorage)
    {
    }

    #[Override]
    public function load(ObjectManager $manager): void
    {
        $this->backdated = [];

        $complete = $this->getReference(
            'meeting-gmm-complete',
            Meeting::class,
        );
        $upcoming = $this->getReference(
            'meeting-gmm-upcoming',
            Meeting::class,
        );

        $uploader = $this->user('user-8000');
        $chair = $this->user('user-8025');
        $secretary = $this->user('user-8026');
        $treasurer = $this->user('user-8027');

        // The agenda of the complete GMM was revised once; the thread there refers to v1.0 where it matters.
        $agenda = $this->createDocument(
            $manager,
            $complete,
            'meeting-gmm-complete-point-2',
            'Agenda',
            0,
        );
        $this->createVersion(
            $manager,
            $agenda,
            'v1.0',
            $uploader,
            $complete->date->modify('-3 weeks'),
        );
        $this->createVersion(
            $manager,
            $agenda,
            'v1.1',
            $uploader,
            $complete->date->modify('-2 weeks'),
        );

        $decisionList = $this->createDocument(
            $manager,
            $complete,
            'meeting-gmm-complete-point-3',
            'Decision list',
            0,
        );
        $this->createVersion(
            $manager,
            $decisionList,
            'v1.0',
            $uploader,
            $complete->date->modify('-2 weeks'),
        );

        // Migrated from the legacy flat model: no agenda point, no uploader, unknown upload date.
        $legacyDocument = $this->createDocument(
            $manager,
            $complete,
            null,
            'Letter to the GMM',
            0,
        );
        $this->createVersion(
            $manager,
            $legacyDocument,
            'v1',
            null,
            null,
        );

        $budget = $this->createDocument(
            $manager,
            $complete,
            'meeting-gmm-complete-point-7a',
            'Budget',
            0,
        );
        $budget->addTag(MeetingDocumentTag::Information);
        $budget->addTag(MeetingDocumentTag::Discussion);
        $this->createVersion(
            $manager,
            $budget,
            'v2.1',
            $uploader,
            $complete->date->modify('-1 week'),
        );

        $financialReport = $this->createDocument(
            $manager,
            $complete,
            'meeting-gmm-complete-point-2',
            'Financial report',
            0,
        );
        $this->createVersion(
            $manager,
            $financialReport,
            'v1.0',
            $uploader,
            $complete->date->modify('-2 weeks'),
        );

        $activityReport = $this->createDocument(
            $manager,
            $complete,
            'meeting-gmm-complete-point-2',
            'Activity report',
            0,
        );
        $this->createVersion(
            $manager,
            $activityReport,
            'v1.0',
            $uploader,
            $complete->date->modify('-2 weeks'),
        );

        $electionResults = $this->createDocument(
            $manager,
            $complete,
            'meeting-gmm-complete-point-2',
            'Election results',
            0,
        );
        $this->createVersion(
            $manager,
            $electionResults,
            'v1.0',
            $uploader,
            $complete->date->modify('-1 week'),
        );

        $upcomingAgenda = $this->createDocument(
            $manager,
            $upcoming,
            'meeting-gmm-upcoming-point-2',
            'Agenda',
            0,
        );
        $upcomingAgenda->addTag(MeetingDocumentTag::Information);
        $upcomingAgenda->addTag(MeetingDocumentTag::Discussion);
        // A post-meeting feedback window rather than the default deadline at the start of the meeting day.
        $upcomingAgenda->discussionClosesAt = $upcoming->date->modify('+2 weeks')->setTime(
            23,
            59,
            59,
        );
        $this->createVersion(
            $manager,
            $upcomingAgenda,
            'v1.0',
            $uploader,
            $upcoming->date->modify('-2 days'),
        );

        // The budget is added to the upcoming GMM for decision, with the same thread and the same file.
        $upcomingBudget = $this->createDocument(
            $manager,
            $upcoming,
            'meeting-gmm-upcoming-point-3',
            'Budget',
            0,
            $budget->series,
        );
        $upcomingBudget->addTag(MeetingDocumentTag::Decision);
        $upcomingBudget->setSourceDocument($budget);
        $this->createVersion(
            $manager,
            $upcomingBudget,
            'v2.1',
            $uploader,
            $upcoming->date->modify('-1 week'),
        );

        $committeeBudgets = $this->createDocument(
            $manager,
            $upcoming,
            'meeting-gmm-upcoming-point-3',
            'Committee budgets',
            0,
        );
        $committeeBudgets->addTag(MeetingDocumentTag::Discussion);
        $this->createVersion(
            $manager,
            $committeeBudgets,
            'v1.0',
            $uploader,
            $upcoming->date->modify('-6 days'),
        );

        $this->seedAgendaDiscussion(
            $manager,
            $agenda,
            $complete,
            $chair,
            $secretary,
        );
        $this->seedBudgetDiscussion(
            $manager,
            $budget,
            $upcomingBudget,
            $complete,
            $chair,
            $treasurer,
        );
        $this->seedFinancialReportDiscussion(
            $manager,
            $financialReport,
            $complete,
            $treasurer,
        );
        $this->seedUpcomingAgendaDiscussion(
            $manager,
            $upcomingAgenda,
            $chair,
            $secretary,
        );
        $this->seedCommitteeBudgetsDiscussion(
            $manager,
            $committeeBudgets,
            $chair,
            $treasurer,
        );

        $manager->flush();
        $this->applyBackdating($manager);
    }

    /**
     * @return class-string<Fixture>[]
     */
    #[Override]
    public function getDependencies(): array
    {
        return [
            MeetingPointFixture::class,
            UserFixture::class,
        ];
    }

    /**
     * A closed thread on a document with two versions: the first comment was written before v1.1, the rest after.
     */
    private function seedAgendaDiscussion(
        ObjectManager $manager,
        MeetingDocument $agenda,
        Meeting $meeting,
        User $chair,
        User $secretary,
    ): void {
        $asker = $this->user('user-8030');

        $question = $this->createComment(
            $manager,
            $agenda,
            $asker,
            'The agenda puts the budget under 7b, but the budget document is under 7a. Which point do we use?',
            $meeting->date->modify('-20 days 20:15'),
            versionLabel: 'v1.0',
        );
        $answer = $this->createComment(
            $manager,
            $agenda,
            $secretary,
            'Both, in that order: 7a is the budget itself and 7b explains it. The agenda has been corrected in v1.1.',
            $meeting->date->modify('-13 days 09:12'),
            $question,
        );
        $thanks = $this->createComment(
            $manager,
            $agenda,
            $asker,
            'Clear, thanks.',
            $meeting->date->modify('-12 days 21:40'),
            $answer,
        );
        $this->react(
            $manager,
            $thanks,
            $this->user('user-8033'),
            MeetingDocumentCommentReactionType::Agree,
        );

        $hoodies = $this->createComment(
            $manager,
            $agenda,
            $this->user('user-8031'),
            'When does the new hoodie order arrive?',
            $meeting->date->modify('-10 days 16:05'),
        );
        $hoodies->removeByBoard(
            $chair,
            MeetingDocumentCommentRemovalReason::Irrelevant,
            null,
        );

        $this->react(
            $manager,
            $question,
            $this->user('user-8032'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $question,
            $this->user('user-8033'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $question,
            $this->user('user-8031'),
            MeetingDocumentCommentReactionType::Disagree,
        );
        $this->react(
            $manager,
            $answer,
            $this->user('user-8032'),
            MeetingDocumentCommentReactionType::Agree,
        );
    }

    /**
     * The budget's thread, which runs over both meetings: written at the complete GMM and continued on the copy added
     * to the upcoming one. Removal, withdrawal and a reply to a withdrawn comment are here.
     */
    private function seedBudgetDiscussion(
        ObjectManager $manager,
        MeetingDocument $budget,
        MeetingDocument $upcomingBudget,
        Meeting $meeting,
        User $chair,
        User $treasurer,
    ): void {
        $member = $this->user('user-8032');

        $question = $this->createComment(
            $manager,
            $budget,
            $member,
            'How much of this budget is already committed to the committees?',
            $meeting->date->modify('-6 days 09:00'),
        );
        $explanation = $this->createComment(
            $manager,
            $budget,
            $treasurer,
            'About a third. The committee allocations for this year are on page 4; the rest is still free.',
            $meeting->date->modify('-5 days 10:30'),
            $question,
        );
        $followUp = $this->createComment(
            $manager,
            $budget,
            $member,
            'That is a lot less than I expected. Thanks.',
            $meeting->date->modify('-4 days 06:45'),
            $explanation,
        );
        $transport = $this->createComment(
            $manager,
            $budget,
            $this->user('user-8031'),
            'The transport line went up compared to last year. Is that the away day?',
            $meeting->date->modify('-4 days 08:20'),
            $question,
        );

        $dismissive = $this->createComment(
            $manager,
            $budget,
            $this->user('user-8033'),
            'Just cancel the whole thing and start over.',
            $meeting->date->modify('-6 days 10:00'),
        );
        $process = $this->createComment(
            $manager,
            $budget,
            $chair,
            'That is not how the process works: the GMM adopts or rejects this budget.',
            $meeting->date->modify('-5 days 12:00'),
            $dismissive,
        );
        $dismissive->withdraw($this->user('user-8033'));

        $personal = $this->createComment(
            $manager,
            $budget,
            $this->user('user-8030'),
            'Does this mean the treasurer is stepping down?',
            $meeting->date->modify('-6 days 11:00'),
        );
        $personal->removeByBoard(
            $treasurer,
            MeetingDocumentCommentRemovalReason::Other,
            'This is about a person, not the budget.',
        );

        $this->react(
            $manager,
            $question,
            $this->user('user-8030'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $question,
            $this->user('user-8033'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $question,
            $this->user('user-8031'),
            MeetingDocumentCommentReactionType::Disagree,
        );
        $this->react(
            $manager,
            $explanation,
            $this->user('user-8030'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $followUp,
            $this->user('user-8031'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $transport,
            $this->user('user-8030'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $process,
            $this->user('user-8032'),
            MeetingDocumentCommentReactionType::Agree,
        );

        // Posted under the upcoming meeting's appearance, so the thread continues while the meeting discusses it.
        $later = $this->createComment(
            $manager,
            $upcomingBudget,
            $this->user('user-8033'),
            'Is anything different in the copy for this meeting?',
            new DateTimeImmutable('-1 day 19:30'),
        );
        $same = $this->createComment(
            $manager,
            $upcomingBudget,
            $treasurer,
            'No: it is the same v2.1 the GMM discussed in October. The decision is on this meeting\'s agenda.',
            new DateTimeImmutable('-1 day 21:00'),
            $later,
        );
        $this->react(
            $manager,
            $later,
            $this->user('user-8030'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $same,
            $this->user('user-8033'),
            MeetingDocumentCommentReactionType::Agree,
        );
    }

    /**
     * A closed thread with a withdrawn comment next to a discussion that went ahead.
     */
    private function seedFinancialReportDiscussion(
        ObjectManager $manager,
        MeetingDocument $document,
        Meeting $meeting,
        User $treasurer,
    ): void {
        $question = $this->createComment(
            $manager,
            $document,
            $this->user('user-8031'),
            'The reserves went down more than this document explains. Was the renovation paid from them?',
            $meeting->date->modify('-15 days 13:00'),
        );
        $answer = $this->createComment(
            $manager,
            $document,
            $treasurer,
            'Yes. The renovation was approved in the spring and the first instalment came from the reserves.',
            $meeting->date->modify('-14 days 10:00'),
            $question,
        );
        $mistake = $this->createComment(
            $manager,
            $document,
            $this->user('user-8032'),
            'Never mind, I misread the table.',
            $meeting->date->modify('-9 days 08:00'),
        );
        $mistake->withdraw($this->user('user-8032'));

        $chatter = $this->createComment(
            $manager,
            $document,
            $this->user('user-8031'),
            'Just checking whether this thread still works.',
            $meeting->date->modify('-8 days 12:00'),
        );
        $chatter->removeByBoard(
            $treasurer,
            MeetingDocumentCommentRemovalReason::Unnecessary,
            null,
        );

        $this->react(
            $manager,
            $question,
            $this->user('user-8030'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $answer,
            $this->user('user-8030'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $answer,
            $this->user('user-8032'),
            MeetingDocumentCommentReactionType::Agree,
        );
    }

    /**
     * The open thread: replies, reactions, a withdrawal and two board removals, one of each reason that needs an
     * explanation and one that does not.
     */
    private function seedUpcomingAgendaDiscussion(
        ObjectManager $manager,
        MeetingDocument $document,
        User $chair,
        User $secretary,
    ): void {
        $order = $this->createComment(
            $manager,
            $document,
            $this->user('user-8030'),
            'Should the committee updates come before the budget? That is the order in the agenda.',
            new DateTimeImmutable('-2 days 09:00'),
        );
        $agendaOrder = $this->createComment(
            $manager,
            $document,
            $chair,
            'Yes. The committees report first, so the budget can be discussed with their figures at hand.',
            new DateTimeImmutable('-2 days 10:00'),
            $order,
        );
        $agreement = $this->createComment(
            $manager,
            $document,
            $this->user('user-8031'),
            'That works; keep the order.',
            new DateTimeImmutable('-2 days 11:00'),
            $order,
        );

        $hostile = $this->createComment(
            $manager,
            $document,
            $this->user('user-8032'),
            'Nobody on this board knows what they are doing anyway.',
            new DateTimeImmutable('-1 day 13:30'),
        );
        $hostile->removeByBoard(
            $chair,
            MeetingDocumentCommentRemovalReason::Offensive,
            null,
        );

        $timing = $this->createComment(
            $manager,
            $document,
            $this->user('user-8032'),
            'The agenda gives three committees fifteen minutes together. That is not enough to say anything useful.',
            new DateTimeImmutable('-1 day 14:00'),
        );

        $withdrawn = $this->createComment(
            $manager,
            $document,
            $this->user('user-8033'),
            'Withdrawn: I found the answer in the minutes of the previous meeting.',
            new DateTimeImmutable('-1 day 15:00'),
        );
        $withdrawn->withdraw($this->user('user-8033'));

        $duplicate = $this->createComment(
            $manager,
            $document,
            $this->user('user-8031'),
            'See my comment above about the committee updates.',
            new DateTimeImmutable('-1 day 16:00'),
        );
        $duplicate->removeByBoard(
            $secretary,
            MeetingDocumentCommentRemovalReason::Duplicate,
            null,
        );

        $personal = $this->createComment(
            $manager,
            $document,
            $this->user('user-8030'),
            'Can the board say anything about the situation with one of the committee chairs?',
            new DateTimeImmutable('-1 day 17:00'),
        );
        $personal->removeByBoard(
            $chair,
            MeetingDocumentCommentRemovalReason::Other,
            'It names a member\'s personal circumstances, which does not belong on the agenda.',
        );

        $this->react(
            $manager,
            $order,
            $this->user('user-8031'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $order,
            $this->user('user-8032'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $agendaOrder,
            $this->user('user-8031'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $agreement,
            $this->user('user-8030'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $timing,
            $this->user('user-8030'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $timing,
            $this->user('user-8033'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $timing,
            $this->user('user-8031'),
            MeetingDocumentCommentReactionType::Disagree,
        );
    }

    /**
     * A thread the board locked: its replies and reactions are readable but take no new entries.
     */
    private function seedCommitteeBudgetsDiscussion(
        ObjectManager $manager,
        MeetingDocument $document,
        User $chair,
        User $treasurer,
    ): void {
        $question = $this->createComment(
            $manager,
            $document,
            $this->user('user-8032'),
            'The robotics committee spent more than planned. Where does that show in this document?',
            new DateTimeImmutable('-2 days 08:30'),
        );
        $answer = $this->createComment(
            $manager,
            $document,
            $treasurer,
            'Line 14 shows the correction; it is taken from the general reserve.',
            new DateTimeImmutable('-2 days 09:30'),
            $question,
        );

        $question->lock($chair);

        $this->react(
            $manager,
            $question,
            $this->user('user-8031'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $question,
            $this->user('user-8033'),
            MeetingDocumentCommentReactionType::Agree,
        );
        $this->react(
            $manager,
            $answer,
            $this->user('user-8032'),
            MeetingDocumentCommentReactionType::Agree,
        );
    }

    private function createDocument(
        ObjectManager $manager,
        Meeting $meeting,
        ?string $pointReference,
        string $name,
        int $position,
        ?MeetingDocumentSeries $series = null,
    ): MeetingDocument {
        if (null === $series) {
            $series = new MeetingDocumentSeries();
            $manager->persist($series);
        }

        $document = new MeetingDocument();
        $document->setSeries($series);
        $document->setMeeting($meeting);

        if (null !== $pointReference) {
            $document->point = $this->getReference(
                $pointReference,
                MeetingPoint::class,
            );
        }

        $document->name = $name;
        $document->displayPosition = $position;

        $manager->persist($document);

        return $document;
    }

    private function createVersion(
        ObjectManager $manager,
        MeetingDocument $document,
        string $label,
        ?User $uploader,
        ?DateTimeImmutable $uploadedAt,
    ): void {
        $version = new MeetingDocumentVersion();
        $version->setDocument($document);
        $version->versionLabel = $label;
        $version->path = $this->storePdf(
            sprintf(
                '%s %s',
                $document->name,
                $label,
            ),
            $document->meeting,
        );
        $version->uploadedBy = $uploader;
        $version->uploadedAt = $uploadedAt;

        $manager->persist($version);
        $manager->flush();
    }

    private function createComment(
        ObjectManager $manager,
        MeetingDocument $document,
        User $author,
        string $body,
        DateTimeImmutable $createdAt,
        ?MeetingDocumentComment $parent = null,
        ?string $versionLabel = null,
    ): MeetingDocumentComment {
        $comment = new MeetingDocumentComment();
        $comment->setSeries($document->series);
        $comment->setAuthor($author->member);
        $comment->authorName = $author->getDisplayName();
        $comment->documentName = $document->name;
        $comment->postedUnderVersionLabel = $versionLabel ?? $document->getLatestVersion()?->versionLabel;
        $comment->body = $body;
        $comment->setPostedUnder($document);
        $comment->setParent($parent);

        $manager->persist($comment);
        $this->backdated[] = [
            $comment,
            $createdAt,
        ];

        return $comment;
    }

    private function react(
        ObjectManager $manager,
        MeetingDocumentComment $comment,
        User $member,
        MeetingDocumentCommentReactionType $type,
    ): void {
        $reaction = new MeetingDocumentCommentReaction();
        $reaction->member = $member->member;
        $reaction->type = $type;
        $comment->addReaction($reaction);

        $manager->persist($reaction);
    }

    /**
     * Comments are written after the flush, because the trait sets `createdAt` itself on persist.
     */
    private function applyBackdating(ObjectManager $manager): void
    {
        if ([] === $this->backdated) {
            return;
        }

        if (!$manager instanceof EntityManagerInterface) {
            throw new RuntimeException('Backdating the discussion needs the Doctrine ORM entity manager.');
        }

        $query = $manager->createQuery(
            'UPDATE ' . MeetingDocumentComment::class . ' c SET c.createdAt = :createdAt WHERE c.id = :id',
        );

        foreach ($this->backdated as [$comment, $createdAt]) {
            $query->setParameter(
                'createdAt',
                $createdAt,
            )
                ->setParameter(
                    'id',
                    $comment->id,
                )
                ->execute();
        }
    }

    private function user(string $reference): User
    {
        return $this->getReference(
            $reference,
            User::class,
        );
    }

    /**
     * Store a tiny generated PDF, so downloads work against the storage backend without shipping binaries.
     */
    private function storePdf(
        string $marker,
        Meeting $meeting,
    ): string {
        $temporaryFile = tempnam(
            sys_get_temp_dir(),
            'fixture-pdf-',
        );

        if (false === $temporaryFile) {
            throw new RuntimeException('Could not create a temporary file for a fixture PDF.');
        }

        file_put_contents(
            $temporaryFile,
            sprintf(
                "%%PDF-1.4\n%% %s\n%%%%EOF\n",
                $marker,
            ),
        );

        try {
            return $this->fileStorage->store(
                StorageNamespace::MeetingDocument,
                $temporaryFile,
                $meeting->getStorageScope(),
            )->path;
        } finally {
            unlink($temporaryFile);
        }
    }

    /**
     * @return string[]
     */
    #[Override]
    public static function getGroups(): array
    {
        return ['application'];
    }
}
