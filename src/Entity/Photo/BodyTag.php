<?php

declare(strict_types=1);

namespace App\Entity\Photo;

use App\Entity\Association\Body;
use App\Repository\Photo\BodyTagRepository;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;

/**
 * A tag linking a photo to a body it belongs to or features. Unlike {@see MemberTag} this contains no personal data,
 * so it is excluded from GDPR member exports; in the viewer it links through to the body's page.
 */
#[Entity(repositoryClass: BodyTagRepository::class)]
class BodyTag extends Tag
{
    /**
     * The tagged body. The join column is nullable at the database level only so that {@see MemberTag} rows coexist in
     * the single table; an BodyTag always has a body.
     */
    #[ManyToOne(targetEntity: Body::class)]
    #[JoinColumn(
        referencedColumnName: 'id',
    )]
    public Body $body;

    /**
     * @return array{
     *     id: ?int,
     *     photo_id: ?int,
     *     body_id: ?int,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'photo_id' => $this->photo->id,
            'body_id' => $this->body->id,
        ];
    }
}
