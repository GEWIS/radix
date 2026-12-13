<?php

declare(strict_types=1);

namespace App\Entity\Photo;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Exception;
use Override;

/**
 * An album that will never be stored in the database as such.
 */
class VirtualAlbum extends Album
{
    public function __construct(int $id)
    {
        parent::__construct();

        $this->id = $id;
    }

    /**
     * @return Album|null $parent
     */
    #[Override]
    public function getParent(): ?Album
    {
        return null;
    }

    /**
     * @throws Exception
     */
    #[Override]
    public function setParent(?Album $parent): void
    {
        throw new Exception('Method is not implemented');
    }

    /**
     * @return Collection<array-key, Album>
     */
    #[Override]
    public function getChildren(): Collection
    {
        return new ArrayCollection();
    }

    /**
     * @return Collection<array-key, Photo>
     */
    #[Override]
    public function getPhotos(): Collection
    {
        return $this->photos;
    }

    /**
     * @throws Exception
     */
    #[Override]
    public function addAlbum(Album $album): void
    {
        throw new Exception('Method is not implemented');
    }

    #[Override]
    public function getPhotoCount(bool $includeSubAlbums = false): int
    {
        return $this->photos->count();
    }

    #[Override]
    public function getAlbumCount(): int
    {
        return 0;
    }
}
