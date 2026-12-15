<?php

declare(strict_types=1);

namespace App\Entity\Association;

use App\Entity\Application\AbstractRevision;
use App\Entity\Application\AbstractRevisionComment;
use App\Entity\Application\Enums\SocialPlatform;
use App\Entity\Application\RevisableInterface;
use App\Entity\Application\Traits\HasSocialLinksTrait;
use App\Repository\Association\BodyInformationRevisionRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\HasLifecycleCallbacks;
use Doctrine\ORM\Mapping\InverseJoinColumn;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\JoinTable;
use Doctrine\ORM\Mapping\ManyToMany;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OneToOne;
use Override;

/**
 * Everything a body says about itself at one point in the chain: the descriptions, how to reach it, the images its page
 * and its card are shown by, and where else it can be followed. The stable {@see BodyInformation} keeps only the
 * identity and which revision is which, so a change to any of this goes past the board before the website shows it.
 *
 * Each image is kept twice over: the original that was uploaded, so the crop can be adjusted again without uploading
 * the file a second time, and the cropped result that is actually served. The crop itself is stored as fractions of the
 * original, which means it survives the original being served at any size.
 */
#[Entity(repositoryClass: BodyInformationRevisionRepository::class)]
#[HasLifecycleCallbacks]
class BodyInformationRevision extends AbstractRevision
{
    use HasSocialLinksTrait;

    #[ManyToOne(
        targetEntity: BodyInformation::class,
        inversedBy: 'revisions',
    )]
    #[JoinColumn(
        name: 'bodyInformation_id',
        nullable: false,
    )]
    public BodyInformation $bodyInformation;

    /**
     * The revision this one supersedes (null for the first revision in the chain).
     */
    #[ManyToOne(targetEntity: self::class)]
    #[JoinColumn(nullable: true)]
    private ?BodyInformationRevision $previousRevision = null;

    /**
     * The line or two that introduces the body on an overview card.
     */
    #[OneToOne(
        targetEntity: DecisionLocalisedText::class,
        cascade: [
            'persist',
            'remove',
        ],
        orphanRemoval: true,
    )]
    #[JoinColumn(
        name: 'shortDescription_id',
        referencedColumnName: 'id',
        nullable: false,
    )]
    public DecisionLocalisedText $shortDescription;

    /**
     * What the body has to say about itself on its own page, as markdown.
     */
    #[OneToOne(
        targetEntity: DecisionLocalisedText::class,
        cascade: [
            'persist',
            'remove',
        ],
        orphanRemoval: true,
    )]
    #[JoinColumn(
        name: 'description_id',
        referencedColumnName: 'id',
        nullable: false,
    )]
    public DecisionLocalisedText $description;

    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $email = null;

    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $website = null;

    /**
     * The image as it was uploaded, kept so the crop can be adjusted later.
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $bannerSource = null;

    /**
     * The part of the source the cover shows, as fractions of the source.
     *
     * @var array<string, float>|null
     */
    #[Column(
        type: Types::JSON,
        nullable: true,
    )]
    public ?array $bannerCrop = null;

    /**
     * The cropped cover, which is what the page is served.
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $bannerPath = null;

    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $logoSource = null;

    /**
     * The part of the source the thumbnail shows, as fractions of the source.
     *
     * @var array<string, float>|null
     */
    #[Column(
        type: Types::JSON,
        nullable: true,
    )]
    public ?array $logoCrop = null;

    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    public ?string $logoPath = null;

    /** @var Collection<array-key, BodySocialLink> */
    #[OneToMany(
        targetEntity: BodySocialLink::class,
        mappedBy: 'revision',
        cascade: [
            'persist',
            'remove',
        ],
        orphanRemoval: true,
    )]
    private Collection $socialLinks;

    /**
     * The labels of this revision of the body's page. Each revision owns its own assignments (carried forward when a
     * draft is cloned), so label changes are staged with the revision and only become public on approval.
     *
     * @var Collection<array-key, BodyLabel>
     */
    #[ManyToMany(
        targetEntity: BodyLabel::class,
        inversedBy: 'revisions',
        cascade: ['persist'],
    )]
    #[JoinTable]
    #[JoinColumn(
        referencedColumnName: 'id',
    )]
    #[InverseJoinColumn(
        referencedColumnName: 'id',
    )]
    private Collection $labels;

    public function __construct()
    {
        $this->socialLinks = new ArrayCollection();
        $this->labels = new ArrayCollection();

        // A form cannot bind to a revision that has no localised texts, so they are initialised here.
        // Doctrine does not run this when it hydrates a stored revision, so nothing is thrown away.
        $this->shortDescription = new DecisionLocalisedText(
            null,
            null,
        );
        $this->description = new DecisionLocalisedText(
            null,
            null,
        );
    }

    #[Override]
    public function getRevisable(): RevisableInterface
    {
        return $this->bodyInformation;
    }

    /**
     * @return class-string<AbstractRevisionComment>
     */
    #[Override]
    public function getCommentClass(): string
    {
        return BodyInformationRevisionComment::class;
    }

    /**
     * The body this revision describes, which the aggregate stores because it never changes.
     */
    public function getBody(): Body
    {
        return $this->bodyInformation->body;
    }

    #[Override]
    public function getPreviousRevision(): ?BodyInformationRevision
    {
        return $this->previousRevision;
    }

    public function setPreviousRevision(?BodyInformationRevision $previousRevision): void
    {
        $this->previousRevision = $previousRevision;
    }

    #[Override]
    public function detachPreviousRevision(): void
    {
        $this->previousRevision = null;
    }

    /**
     * @return Collection<array-key, BodySocialLink>
     */
    #[Override]
    public function getSocialLinks(): Collection
    {
        return $this->socialLinks;
    }

    #[Override]
    protected function newSocialLink(SocialPlatform $platform): BodySocialLink
    {
        $link = new BodySocialLink($platform);
        $link->revision = $this;

        return $link;
    }

    /**
     * @return Collection<array-key, BodyLabel>
     */
    public function getLabels(): Collection
    {
        return $this->labels;
    }

    /**
     * @param BodyLabel[] $labels
     */
    public function addLabels(array $labels): void
    {
        foreach ($labels as $label) {
            $this->addLabel($label);
        }
    }

    public function addLabel(BodyLabel $label): void
    {
        if ($this->labels->contains($label)) {
            return;
        }

        $this->labels->add($label);
        $label->addRevision($this);
    }

    /**
     * @param BodyLabel[] $labels
     */
    public function removeLabels(array $labels): void
    {
        foreach ($labels as $label) {
            $this->removeLabel($label);
        }
    }

    public function removeLabel(BodyLabel $label): void
    {
        if (!$this->labels->contains($label)) {
            return;
        }

        $this->labels->removeElement($label);
        $label->removeRevision($this);
    }
}
