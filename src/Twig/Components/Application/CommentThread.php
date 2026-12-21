<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * One comment and its replies; the item both discussion threads render with, recursively.
 *
 * `discussion` is the live component the thread belongs to: the controls bind to its actions and properties, and
 * its methods (`isOpen`, `canSpeak`, `reactionTypes`, ...) decide what a comment may do. `options` adapts the item
 * to the domain: `authorField`/`timeField`/`bodyField` name the comment properties carrying the writer, the moment
 * and the text; `anchorPrefix`/`repliesPrefix`/`editorPrefix` prefix the permalink, replies collapse and reply
 * editor ids; `postedEvent` clears the reply editor after a reply; `memberNames` shows the member behind the name
 * for board readers; `moderated` plus `moderation` (`removalKind`, `restoreRoute`, `withdrawRoute`, `removeRoute`,
 * `csrfPrefix`) turn on board moderation; `readOnly` freezes the thread.
 */
#[AsTwigComponent(
    name: 'Application:CommentThread',
    template: 'components/Application/CommentThread.html.twig',
)]
final class CommentThread
{
    public object $comment;

    public int $depth = 0;

    public object $discussion;

    /** @var array<string, mixed> */
    public array $options = [];
}
