<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Entity\Association\Meeting;
use App\Entity\Association\MeetingDocument;
use App\Entity\Association\MeetingDocumentComment;
use App\Repository\Association\MeetingDocumentRepository;
use App\Repository\Association\MeetingRepository;
use App\Tests\Browser\Support\SignsInThroughTheBrowser;

use function sprintf;

/**
 * A permalink to a comment in an earlier discussion opens the collapses that hide it.
 *
 * The page renders previous discussions collapsed, so a link to one of their comments lands on a hidden anchor unless
 * the comment-permalink controller opens the panels around it. That runs in the browser and nowhere else.
 */
final class MeetingDocumentDiscussionTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    private const string BUDGET = 'Budget';

    public function testACommentPermalinkOpensTheDiscussionThatContainsIt(): void
    {
        $upcoming = self::getContainer()->get(MeetingRepository::class)->findUpcomingALVs()[0];
        self::assertInstanceOf(
            Meeting::class,
            $upcoming,
        );
        $document = $this->documentNamed(
            $upcoming,
            self::BUDGET,
        );

        $target = $this->nestedReply($document);
        $previous = $target->getPostedUnder();
        self::assertInstanceOf(
            MeetingDocument::class,
            $previous,
        );
        $parent = $target->getParent();
        self::assertInstanceOf(
            MeetingDocumentComment::class,
            $parent,
        );

        $client = static::createPantherClient();
        $this->signIn($client);
        $client->request(
            'GET',
            $this->discussionUrl(
                $document,
                $target,
            ),
        );

        $client->waitFor(sprintf(
            '#previous-discussion-%d.show',
            $previous->id,
        ));
        $client->waitFor(sprintf(
            '#meeting-document-replies-%d.show',
            $parent->id,
        ));
        $client->waitForVisibility('#comment-' . $target->id);
    }

    private function nestedReply(MeetingDocument $document): MeetingDocumentComment
    {
        foreach ($document->series->getComments() as $comment) {
            $parent = $comment->getParent();
            if (
                null === $parent
                || null === $parent->getParent()
                || $comment->getPostedUnder()?->id === $document->id
            ) {
                continue;
            }

            return $comment;
        }

        self::fail('The seed does not contain a nested reply to an earlier discussion.');
    }

    private function discussionUrl(
        MeetingDocument $document,
        MeetingDocumentComment $comment,
    ): string {
        return sprintf(
            '/en/meetings/%s/%d/documents/%d/discussion#comment-%d',
            $document->meeting->type->urlToken(),
            $document->meeting->number,
            $document->id,
            $comment->id,
        );
    }

    private function documentNamed(
        Meeting $meeting,
        string $name,
    ): MeetingDocument {
        foreach (self::getContainer()->get(MeetingDocumentRepository::class)->findForMeeting($meeting) as $document) {
            if ($document->name === $name) {
                return $document;
            }
        }

        self::fail(sprintf('The seed does not contain the document %s.', $name));
    }
}
