<?php

declare(strict_types=1);

namespace App\Entity\Photo;

use App\Entity\Association\Body;

/**
 * All photos tagged with a body.
 * This is a VirtualAlbum, meaning that it is not persisted.
 */
class BodyAlbum extends VirtualAlbum
{
    public function __construct(
        int $id,
        private readonly Body $body,
    ) {
        parent::__construct($id);
    }

    public function getBody(): Body
    {
        return $this->body;
    }
}
