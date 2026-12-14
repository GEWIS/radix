<?php

declare(strict_types=1);

namespace App\Entity\Association;

use App\Entity\Application\RevisableInterface;
use App\Entity\Application\RevisionInterface;
use App\Entity\Application\Traits\IdentifiableTrait;
use App\Entity\Application\Traits\RevisableTrait;
use App\Entity\Application\Traits\TimestampableTrait;
use App\Entity\Association\Member as MemberModel;
use App\Entity\Career\Company;
use App\Repository\Association\BodyInformationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\HasLifecycleCallbacks;
use Doctrine\ORM\Mapping\JoinColumn;
use Doctrine\ORM\Mapping\ManyToOne;
use Doctrine\ORM\Mapping\OneToMany;
use Doctrine\ORM\Mapping\OneToOne;
use Doctrine\ORM\Mapping\OrderBy;
use Doctrine\ORM\Mapping\UniqueConstraint;
use Override;
use RuntimeException;
use SortDirection;

/**
 * A body's page on the website, which is the one thing about a body that GEWIS itself writes: the body and everything
 * about its installation comes from the decisions, and this is what its members get to say alongside that.
 *
 * The page is a stable aggregate with exactly one row per body; everything the members write is on a chain of
 * {@see BodyInformationRevision}s, so the board sees what changed before the website does. What the public reads is
 * {@see self::getLiveRevision()}; what the body is working on is {@see self::getCurrentRevision()}.
 */
#[Entity(repositoryClass: BodyInformationRepository::class)]
#[HasLifecycleCallbacks]
#[UniqueConstraint(
    fields: ['body'],
)]
class BodyInformation implements RevisableInterface
{
    use IdentifiableTrait;
    use RevisableTrait;
    use TimestampableTrait;

    #[OneToOne(
        targetEntity: Body::class,
        inversedBy: 'bodyInformation',
    )]
    #[JoinColumn(
        referencedColumnName: 'id',
        nullable: false,
    )]
    public Body $body;

    /**
     * The full chain of revisions, newest first.
     *
     * @var Collection<array-key, BodyInformationRevision>
     */
    #[OneToMany(
        targetEntity: BodyInformationRevision::class,
        mappedBy: 'bodyInformation',
        cascade: ['persist'],
    )]
    #[OrderBy(['revisionNumber' => SortDirection::Descending])]
    private Collection $revisions;

    /**
     * The working head of the chain (the most recent revision, regardless of state).
     */
    #[ManyToOne(targetEntity: BodyInformationRevision::class)]
    #[JoinColumn(nullable: true)]
    private ?BodyInformationRevision $currentRevision = null;

    /**
     * The publicly live revision (the latest approved one), or null while the board has approved nothing.
     */
    #[ManyToOne(targetEntity: BodyInformationRevision::class)]
    #[JoinColumn(nullable: true)]
    private ?BodyInformationRevision $liveRevision = null;

    public function __construct()
    {
        $this->revisions = new ArrayCollection();
    }

    /**
     * @return Collection<array-key, BodyInformationRevision>
     */
    #[Override]
    public function getRevisions(): Collection
    {
        return $this->revisions;
    }

    public function addRevision(BodyInformationRevision $revision): void
    {
        if ($this->revisions->contains($revision)) {
            return;
        }

        $this->revisions->add($revision);
        $revision->bodyInformation = $this;
    }

    #[Override]
    public function getCurrentRevision(): ?BodyInformationRevision
    {
        return $this->currentRevision;
    }

    public function setCurrentRevision(?BodyInformationRevision $currentRevision): void
    {
        $this->currentRevision = $currentRevision;
    }

    #[Override]
    public function getLiveRevision(): ?BodyInformationRevision
    {
        return $this->liveRevision;
    }

    public function setLiveRevision(?BodyInformationRevision $liveRevision): void
    {
        $this->liveRevision = $liveRevision;
    }

    #[Override]
    public function markRevisionLive(RevisionInterface $revision): void
    {
        if (!$revision instanceof BodyInformationRevision) {
            throw new RuntimeException('A body\'s page can only be made live by one of its own revisions.');
        }

        $this->setLiveRevision($revision);
    }

    #[Override]
    public function getResourceId(): string
    {
        return 'body-information';
    }

    /**
     * Only the board reviews what a body writes about itself, so there is no reviewer role beyond the board.
     *
     * @inheritDoc
     */
    #[Override]
    public function getReviewerRoles(): array
    {
        return [];
    }

    /**
     * The body itself, which is what gives its installed members the right to edit its page.
     */
    #[Override]
    public function getResourceBody(): Body
    {
        return $this->body;
    }

    /**
     * A page belongs to a body rather than to the member who wrote it, so there is no creator to defer to.
     */
    #[Override]
    public function getResourceCreator(): ?MemberModel
    {
        return null;
    }

    #[Override]
    public function getResourceCompany(): ?Company
    {
        return null;
    }

    /**
     * Whether anything the board approved is on the website yet.
     */
    public function isPublished(): bool
    {
        return null !== $this->liveRevision;
    }

    /**
     * Display proxy. The body's email address, which is shown to members only.
     */
    public function getEmail(): ?string
    {
        return $this->liveRevision?->email;
    }

    /**
     * Display proxy. The body's own website, if it keeps one.
     */
    public function getWebsite(): ?string
    {
        return $this->liveRevision?->website;
    }

    /**
     * Display proxy. The line or two that introduces the body on an overview card.
     */
    public function getShortDescription(): ?DecisionLocalisedText
    {
        return $this->liveRevision?->shortDescription;
    }

    /**
     * Display proxy. What the body says about itself on its own page.
     */
    public function getDescription(): ?DecisionLocalisedText
    {
        return $this->liveRevision?->description;
    }

    /**
     * Display proxy. The banner across the top of the body's page.
     */
    public function getBannerPath(): ?string
    {
        return $this->liveRevision?->bannerPath;
    }

    /**
     * Display proxy. The image the body is shown by on an overview.
     */
    public function getLogoPath(): ?string
    {
        return $this->liveRevision?->logoPath;
    }

    /**
     * Display proxy. Where else the body can be followed.
     *
     * @return Collection<array-key, BodySocialLink>
     */
    public function getSocialLinks(): Collection
    {
        return $this->liveRevision?->getSocialLinks() ?? new ArrayCollection();
    }

    /**
     * Display proxy. The labels of the body's page, which the overviews show on the body's card.
     *
     * @return Collection<array-key, BodyLabel>
     */
    public function getLabels(): Collection
    {
        return $this->liveRevision?->getLabels() ?? new ArrayCollection();
    }
}
