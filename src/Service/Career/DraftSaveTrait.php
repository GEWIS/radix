<?php

declare(strict_types=1);

namespace App\Service\Career;

use App\Entity\Application\AbstractRevision;
use App\Entity\Application\RevisableInterface;
use App\Entity\User\CompanyUser;
use App\Entity\User\User;

/**
 * What every draft save ends with: the actor is stamped as the last editor, the revision is touched, the change is
 * persisted, and any edit lock the actor has on the resource is released. Releasing a lock the actor does not have
 * does nothing, so this is safe for the callers that never took one.
 *
 * Users of this trait inject {@see \Doctrine\ORM\EntityManagerInterface} as `$entityManager` and
 * {@see \App\Service\Application\EditLockService} as `$editLockService`.
 */
trait DraftSaveTrait
{
    protected function completeDraftSave(
        AbstractRevision $draft,
        RevisableInterface $resource,
        User|CompanyUser $actor,
    ): void {
        if ($actor instanceof User) {
            $draft->setLastEditedBy($actor);
        } else {
            $draft->setLastEditedByCompanyUser($actor);
        }

        $draft->touch();

        $this->entityManager->flush();

        $this->editLockService->release(
            $resource,
            $actor,
        );
    }
}
