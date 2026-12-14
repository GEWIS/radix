<?php

declare(strict_types=1);

namespace App\Entity\Register\SubDecision;

use App\Entity\Application\Enums\Languages;
use App\Entity\Register\Enums\BodyTypes;
use App\Entity\Register\Enums\MeetingTypes;
use App\Entity\Register\SubDecision;
use App\Repository\Register\SubDecision\FoundationRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping\Column;
use Doctrine\ORM\Mapping\Entity;
use Doctrine\ORM\Mapping\OneToMany;
use Override;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Foundation of a body.
 */
#[Entity(repositoryClass: FoundationRepository::class)]
class Foundation extends SubDecision
{
    /**
     * Abbreviation (only set when a body is founded)
     */
    #[Column(type: Types::STRING)]
    public string $abbr;

    /**
     * Name (only set when a body is founded)
     */
    #[Column(type: Types::STRING)]
    public string $name;

    /**
     * Purpose (only set when a body is founded)
     */
    #[Column(
        type: Types::STRING,
        nullable: true,
    )]
    private ?string $purpose = null;

    /**
     * Type of the body.
     */
    #[Column(
        name: 'bodyType',
        enumType: BodyTypes::class,
    )]
    public BodyTypes $bodyType;

    /**
     * References from other subdecisions to this body.
     *
     * @var Collection<array-key, FoundationReference>
     */
    #[OneToMany(
        targetEntity: FoundationReference::class,
        mappedBy: 'foundation',
    )]
    private Collection $references;

    public function __construct()
    {
        $this->references = new ArrayCollection();
    }

    /**
     * Get the purpose.
     */
    public function getPurpose(): ?string
    {
        return $this->purpose;
    }

    /**
     * Set the purpose.
     */
    public function setPurpose(string $purpose): void
    {
        $this->purpose = $purpose;
    }

    /**
     * Get the references.
     *
     * @return Collection<array-key, FoundationReference>
     */
    public function getReferences(): Collection
    {
        return $this->references;
    }

    #[Override]
    protected function getTranslatedTemplate(
        TranslatorInterface $translator,
        Languages $language,
    ): string {
        if (BodyTypes::SC !== $this->bodyType) {
            return $translator->trans(
                '%BODY_TYPE% %BODY_NAME% met afkorting %BODY_ABBR% wordt opgericht.',
                locale: $language->getLangParam(),
            );
        }

        return $translator->trans(
            'De stemcommissie voor %BODY_PURPOSE% van de %MEETING_NUMBER%e %MEETING_TYPE% met afkorting %BODY_ABBR% wordt opgericht.', // phpcs:ignore -- user-visible strings should not be split
            locale: $language->getLangParam(),
        );
    }

    #[Override]
    public function getTranslatedContent(
        TranslatorInterface $translator,
        Languages $language,
    ): string {
        $replacements = [
            '%BODY_ABBR%' => $this->abbr,
        ];

        if (BodyTypes::SC !== $this->bodyType) {
            $replacements += [
                '%BODY_TYPE%' => $this->bodyType->trans(
                    $translator,
                    $language->getLangParam(),
                ),
                '%BODY_NAME%' => $this->name,
            ];
        } else {
            $replacements += [
                '%MEETING_TYPE%' => $this->getMeetingType()->trans(
                    $translator,
                    $language->getLangParam(),
                ),
                '%MEETING_NUMBER%' => $this->getMeetingNumber(),
                '%BODY_PURPOSE%' => $this->getPurpose(),
            ];
        }

        /** @psalm-suppress InvalidArgument */
        return $this->replaceContentPlaceholders(
            $this->getTranslatedTemplate(
                $translator,
                $language,
            ),
            $replacements,
        );
    }

    /**
     * Get an array with all information.
     *
     * Mostly useful for usage with JSON.
     *
     * @return array{
     *     meeting_type: MeetingTypes,
     *     meeting_number: int,
     *     decision_point: int,
     *     decision_number: int,
     *     subdecision_sequence: int,
     *     name: string,
     *     abbr: string,
     *     purpose: string|null,
     *     bodytype: BodyTypes,
     * }
     */
    public function toArray(): array
    {
        $decision = $this->decision;

        return [
            'meeting_type' => $decision->meeting->type,
            'meeting_number' => $decision->meeting->getNumber(),
            'decision_point' => $decision->point,
            'decision_number' => $decision->number,
            'subdecision_sequence' => $this->sequence,
            'name' => $this->name,
            'abbr' => $this->abbr,
            'purpose' => $this->getPurpose(),
            'bodytype' => $this->bodyType,
        ];
    }
}
