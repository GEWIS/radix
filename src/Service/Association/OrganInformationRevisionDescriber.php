<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Application\RevisionInterface;
use App\Entity\Association\OrganInformationRevision;
use App\Service\Application\AbstractRevisionDescriber;
use App\ViewModel\Application\Review\RevisionFieldKind;
use App\ViewModel\Application\Review\RevisionSection;
use App\ViewModel\Application\Review\RevisionTag;
use Override;

use function assert;
use function Symfony\Component\Translation\t;

/**
 * What a body says about itself: the text on its page, how it is reached, the logo it is recognised by, the banner its
 * own page leads with, and where else it can be followed. The images are described so the board sees the one being
 * proposed beside the one it replaces, which is the part of approving a page that reading the text could never cover.
 */
final class OrganInformationRevisionDescriber extends AbstractRevisionDescriber
{
    #[Override]
    protected function revisionClass(): string
    {
        return OrganInformationRevision::class;
    }

    /**
     * @inheritDoc
     */
    #[Override]
    protected function sections(
        RevisionInterface $revision,
        ?RevisionInterface $previous,
        bool $comparable,
    ): array {
        assert($revision instanceof OrganInformationRevision);
        assert(null === $previous || $previous instanceof OrganInformationRevision);

        return [
            new RevisionSection(
                'page',
                t('Page'),
                [
                    $this->localisedField(
                        t('Short description'),
                        $previous?->shortDescription,
                        $revision->shortDescription,
                        $comparable,
                    ),
                    $this->localisedField(
                        t('Description'),
                        $previous?->description,
                        $revision->description,
                        $comparable,
                        RevisionFieldKind::LongText,
                    ),
                    $this->field(
                        t('Labels'),
                        RevisionFieldKind::Tags,
                        $this->labels($previous),
                        $this->labels($revision),
                        $comparable,
                        emptyLabel: t('No labels.'),
                    ),
                ],
            ),
            new RevisionSection(
                'contact',
                t('Contact details'),
                [
                    $this->field(
                        t('Email address'),
                        RevisionFieldKind::Text,
                        $previous?->email,
                        $revision->email,
                        $comparable,
                        ['width' => 'half'],
                    ),
                    $this->field(
                        t('Website'),
                        RevisionFieldKind::Text,
                        $previous?->website,
                        $revision->website,
                        $comparable,
                        ['width' => 'half'],
                    ),
                ],
            ),
            new RevisionSection(
                'social',
                t('Social media'),
                $this->socialFields(
                    $previous?->getSocialLinks(),
                    $revision->getSocialLinks(),
                    $comparable,
                ),
            ),
            new RevisionSection(
                'images',
                t('Images'),
                [
                    $this->field(
                        t('Logo'),
                        RevisionFieldKind::Image,
                        $previous?->logoPath,
                        $revision->logoPath,
                        $comparable,
                        [
                            'variant' => 'w320',
                            'class' => 'organ-logo',
                        ],
                        emptyLabel: t('No logo.'),
                    ),
                    $this->field(
                        t('Page banner'),
                        RevisionFieldKind::Image,
                        $previous?->bannerPath,
                        $revision->bannerPath,
                        $comparable,
                        [
                            'variant' => 'w640',
                            'class' => 'organ-banner',
                        ],
                        emptyLabel: t('No banner.'),
                    ),
                ],
            ),
        ];
    }

    /**
     * @return list<RevisionTag>
     */
    private function labels(?OrganInformationRevision $revision): array
    {
        $tags = [];

        foreach ($revision?->getLabels() ?? [] as $label) {
            $tags[] = new RevisionTag(
                $label->id,
                $label->name,
            );
        }

        return $tags;
    }
}
