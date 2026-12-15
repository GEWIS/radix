<?php

declare(strict_types=1);

namespace App\Entity\Application\Traits;

/**
 * The two {@see \App\Entity\Application\RevisableInterface} methods that are uniform across every revisable: make
 * the live revision the current one again, and detach the aggregate from its revisions.
 *
 * The rest of the revision machinery cannot be shared and stays on each entity: the pointer properties map to
 * per-domain revision classes (a different `targetEntity` each), the accessors are typed to the narrow revision
 * (`?ActivityRevision`, not `?RevisionInterface`), and `markRevisionLive()` has to `instanceof`-check its own revision
 * class to narrow it before storing it. An entity using the trait therefore provides `$currentRevision` and
 * `$liveRevision` together with the `setCurrentRevision()`, `setLiveRevision()` and `getLiveRevision()` accessors
 * called here.
 */
trait RevisableTrait
{
    public function restoreLiveRevision(): void
    {
        $this->setCurrentRevision($this->getLiveRevision());
    }

    public function detachRevisions(): void
    {
        $this->setCurrentRevision(null);
        $this->setLiveRevision(null);
    }
}
