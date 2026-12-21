<?php

declare(strict_types=1);

namespace App\Twig\Components\Association;

use App\Entity\Association\AbstractDocumentVersion;
use Doctrine\Common\Collections\Collection;
use Symfony\UX\TwigComponent\Attribute\AsTwigComponent;

/**
 * The collapsed list of the older versions of a versioned document: every version except the newest, newest first,
 * each with its label, upload date, optional uploader and a download link. `versions` is the full collection in
 * upload order, `route` the download route that takes the version id as its `version` parameter, `collapseId` the
 * unique id of the collapse the History button toggles, and `showUploader` adds the uploading member, as the
 * management pages do.
 */
#[AsTwigComponent(
    name: 'Association:VersionHistory',
    template: 'components/Association/VersionHistory.html.twig',
)]
final class VersionHistory
{
    /**
     * The versions in upload order; the last one is the current version and stays out of the list.
     *
     * @var Collection<array-key, AbstractDocumentVersion>
     */
    public Collection $versions;

    /** The name of the download route that takes the version id as its `version` parameter. */
    public string $route;

    /** The unique id of the collapse the History button toggles. */
    public string $collapseId;

    /** Show the uploading member next to each version, as the management pages do. */
    public bool $showUploader = false;
}
