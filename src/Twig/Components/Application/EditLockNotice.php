<?php

declare(strict_types=1);

namespace App\Twig\Components\Application;

use App\Entity\Application\EditLock;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The notice shown when an edit is blocked by someone else's edit lock: the holder, since when, and a way back.
 * `lock` is null when the lock has no holder (a lapsed heartbeat or a removed account), in which case the notice
 * says somebody else is editing without naming them. `takeOverUrl` is optional; when it is given the control still
 * only shows to the board, which is who may force a lock open.
 */
#[AsTwigComponent(
    name: 'Application:EditLockNotice',
    template: 'components/Application/EditLockNotice.html.twig',
)]
final class EditLockNotice
{
    public ?EditLock $lock = null;

    public string $subject;

    public string $backUrl;

    public string $backLabel;

    public ?string $takeOverUrl = null;
}
