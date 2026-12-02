<?php

declare(strict_types=1);

namespace App\Tests\Browser;

use App\Entity\Frontpage\PollComment;
use App\Repository\Frontpage\PollRepository;
use App\Tests\Browser\Support\SignsInThroughTheBrowser;

use function sprintf;

/**
 * A permalink to a poll reply opens the collapses that hide it, the way the meeting document discussion's permalink
 * does: the comment-permalink controller is mounted on the poll page as well.
 */
final class PollCommentPermalinkTest extends BrowserTestCase
{
    use SignsInThroughTheBrowser;

    public function testACommentPermalinkOpensTheRepliesThatHideIt(): void
    {
        $deepest = $this->deepReply();
        $parent = $deepest->parent;
        self::assertInstanceOf(
            PollComment::class,
            $parent,
        );
        $grandparent = $parent->parent;
        self::assertInstanceOf(
            PollComment::class,
            $grandparent,
        );

        $client = static::createPantherClient();
        $this->signIn($client);
        $client->request(
            'GET',
            sprintf(
                '/en/polls/%d#poll-comment-%d',
                $deepest->poll->id,
                $deepest->id,
            ),
        );

        $client->waitFor(sprintf('#poll-replies-%d.show', $parent->id));
        $client->waitFor(sprintf('#poll-replies-%d.show', $grandparent->id));
        $client->waitForVisibility(sprintf('#poll-comment-%d', $deepest->id));
    }

    /**
     * The seed contains a poll question with a reply, and that reply with another, so the deepest comment is hidden
     * behind two collapsed panels.
     */
    private function deepReply(): PollComment
    {
        foreach (self::getContainer()->get(PollRepository::class)->findActivePolls() as $poll) {
            foreach ($poll->getComments() as $comment) {
                $parent = $comment->parent;
                if (
                    null !== $parent
                    && null !== $parent->parent
                ) {
                    return $comment;
                }
            }
        }

        self::fail('The seed does not contain a poll with replies several levels deep.');
    }
}
