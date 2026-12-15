<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Application\AbstractRevision;
use App\Entity\Application\RevisionInterface;
use App\Entity\Association\BodyInformationRevision;
use App\Workflow\AbstractRevisionCloner;
use Override;

use function assert;

/**
 * Spawns the next draft {@see BodyInformationRevision} from an existing one, whether because the board requested
 * changes, because a rejected page is being reopened, or because a body wants to change what is already on the website.
 * The localised texts and the social links are deep-copied into fresh rows so orphan removal can never delete the
 * source revision's content; the images and the crops on them are copied by value.
 */
final readonly class BodyInformationRevisionCloner extends AbstractRevisionCloner
{
    #[Override]
    public function supports(RevisionInterface $revision): bool
    {
        return $revision instanceof BodyInformationRevision;
    }

    #[Override]
    protected function spawnDraft(RevisionInterface $source): BodyInformationRevision
    {
        assert($source instanceof BodyInformationRevision);

        $information = $source->bodyInformation;

        $draft = new BodyInformationRevision();
        $draft->setPreviousRevision($source);
        $information->addRevision($draft);
        $information->setCurrentRevision($draft);

        return $draft;
    }

    #[Override]
    protected function copyContent(
        RevisionInterface $source,
        AbstractRevision $draft,
    ): void {
        assert($source instanceof BodyInformationRevision);
        assert($draft instanceof BodyInformationRevision);

        $draft->shortDescription = $source->shortDescription->copy();
        $draft->description = $source->description->copy();
        $draft->email = $source->email;
        $draft->website = $source->website;
        $draft->bannerSource = $source->bannerSource;
        $draft->bannerCrop = $source->bannerCrop;
        $draft->bannerPath = $source->bannerPath;
        $draft->logoSource = $source->logoSource;
        $draft->logoCrop = $source->logoCrop;
        $draft->logoPath = $source->logoPath;

        foreach ($source->getSocialLinks() as $link) {
            $copy = $link->copy();
            $copy->revision = $draft;
            $draft->getSocialLinks()->add($copy);
        }

        $draft->addLabels($source->getLabels()->toArray());
    }
}
