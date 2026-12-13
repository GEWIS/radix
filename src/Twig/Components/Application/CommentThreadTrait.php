<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use App\Attribute\Application\ReadOnlySafe;
use App\Entity\Association\Member;
use App\Entity\User\User;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\UX\LiveComponent\Attribute\LiveAction;
use Symfony\UX\LiveComponent\Attribute\LiveArg;
use Symfony\UX\LiveComponent\Attribute\LiveProp;

use function assert;

/**
 * The surface two comment thread components share: the reply in progress, the expansion a posted reply opens, the
 * editor a re-render leaves alone, the member writing, and the redirect after a lost reaction race. What a comment
 * is and who may write one differ per domain, so the actions that write stay in the components. A using class
 * promotes the security and URL generator services in its constructor.
 */
trait CommentThreadTrait
{
    #[LiveProp(writable: true)]
    public ?int $replyTo = null;

    #[LiveProp(writable: true)]
    public string $replyContent = '';

    /**
     * The comment whose replies are opened by the server rather than by the reader: the one just replied to, so what
     * was written does not end up inside a collapsed thread.
     */
    #[LiveProp]
    public ?int $expanded = null;

    /** Component-local, transient: what went wrong, shown on the render right after an action. */
    public ?string $problem = null;

    #[LiveAction]
    #[ReadOnlySafe]
    public function startReply(#[LiveArg]
    int $comment,): void
    {
        $this->replyTo = $comment;
        $this->replyContent = '';
    }

    #[LiveAction]
    #[ReadOnlySafe]
    public function cancelReply(): void
    {
        $this->replyTo = null;
        $this->replyContent = '';
    }

    /**
     * Another tab saved its reaction before this request did, and the unique index rejects the duplicate. The
     * entity manager is closed, so the thread cannot be rendered from it: send the reader back to the thread, which
     * reloads it with a fresh manager.
     */
    protected function redirectAfterReactionRace(): RedirectResponse
    {
        [
            $route, $parameters
        ] = $this->threadRoute();

        return new RedirectResponse(
            $this->urlGenerator->generate(
                $route,
                $parameters,
            ),
        );
    }

    /**
     * The route that leads back to this thread, for the redirect above.
     *
     * @return array{0: string, 1: array<array-key, mixed>}
     */
    abstract protected function threadRoute(): array;

    /**
     * A re-render does not touch the editor inside `data-live-ignore`, so clearing the bound property does not clear
     * the box. The browser event makes the editor clear its content.
     */
    private function clearEditors(string $event): void
    {
        $this->dispatchBrowserEvent($event);
    }

    private function currentMember(): Member
    {
        $user = $this->security->getUser();
        assert($user instanceof User);

        return $user->member;
    }
}
