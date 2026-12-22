<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The markdown textarea a live component composes a comment with, bound to one of its properties through `model`.
 * `postedEvent` is the browser event the editor clears itself on after the comment posts.
 */
#[AsTwigComponent(
    name: 'Application:MarkdownEditor',
    template: 'components/Application/MarkdownEditor.html.twig',
)]
final class MarkdownEditor
{
    public string $id;

    public int $rows = 3;

    public string $model = 'norender|content';

    public string $postedEvent;

    public string $toolbar = 'comment';
}
