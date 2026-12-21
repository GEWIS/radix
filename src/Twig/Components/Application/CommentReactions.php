<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The reaction buttons under a comment. When `open` is false the buttons show the counts only and are disabled.
 */
#[AsTwigComponent(
    name: 'Application:CommentReactions',
    template: 'components/Application/CommentReactions.html.twig',
)]
final class CommentReactions
{
    public object $comment;

    /** @var list<object> */
    public array $types;

    public mixed $mine = null;

    public bool $open = false;
}
