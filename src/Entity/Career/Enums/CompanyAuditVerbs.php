<?php

declare(strict_types=1);

namespace App\Entity\Career\Enums;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * The actions recorded against a company, each rendering as a full timeline sentence. What happened to the profile and
 * the vacancies themselves is not here: the revision chain and its diffs already say that, in more detail than a
 * sentence could.
 */
enum CompanyAuditVerbs: string
{
    case CompanyCreated = 'company_created';
    case PackageCreated = 'package_created';
    case PackageUpdated = 'package_updated';
    case PackageDeleted = 'package_deleted';
    case BannerReplaced = 'banner_replaced';
    case LogoUploaded = 'logo_uploaded';

    public function message(
        string $actor,
        string $detail,
    ): TranslatableMessage {
        $parameters = [
            '%actor%' => $actor,
            '%detail%' => $detail,
        ];

        return match ($this) {
            self::CompanyCreated => new TranslatableMessage(
                '%actor% added this company',
                $parameters,
            ),
            self::PackageCreated => new TranslatableMessage(
                '%actor% added the %detail% package',
                $parameters,
            ),
            self::PackageUpdated => new TranslatableMessage(
                '%actor% changed the %detail% package',
                $parameters,
            ),
            self::PackageDeleted => new TranslatableMessage(
                '%actor% removed the %detail% package',
                $parameters,
            ),
            self::BannerReplaced => new TranslatableMessage(
                '%actor% put a new banner on the site',
                $parameters,
            ),
            self::LogoUploaded => new TranslatableMessage(
                '%actor% uploaded a new logo',
                $parameters,
            ),
        };
    }
}
