<?php

declare(strict_types=1);

namespace App\Entity\Activity;

use App\Entity\Application\LocalisedText;
use Doctrine\ORM\Mapping\Entity;

/**
 * {@link LocalisedText} for the Activity module.
 *
 * Every association to this is mapped eager: a localised text is read whenever its owner is, so lazy loading would
 * make each one a query of its own.
 */
#[Entity]
class ActivityLocalisedText extends LocalisedText
{
}
