<?php

declare(strict_types=1);

namespace App\DataFixtures\Mailing;

use App\Entity\Register\ListmonkMailingList;
use App\Entity\Register\MailingList;
use Doctrine\Bundle\FixturesBundle\Fixture;
use Doctrine\Bundle\FixturesBundle\FixtureGroupInterface;
use Doctrine\Persistence\ObjectManager;
use Override;

use function ucfirst;

/**
 * The lists a registration offers to subscribe to, each bound to the Listmonk list of the same name.
 *
 * `make seed` creates those Listmonk lists and pins the ids the bindings use, so every binding refers to a list
 * that exists. `database:mailinglist:fetch` then recognises the bound lists instead of adding them again.
 */
class MailingListFixture extends Fixture implements FixtureGroupInterface
{
    public const string REF_LIST_ANNOUNCEMENTS = 'list-announcements';
    public const string REF_LIST_ACTIVITIES = 'list-activities';

    /**
     * Name, descriptions, whether the registration form includes it, whether it is ticked, and the Listmonk id from
     * the seed.
     */
    private const array LISTS = [
        [
            'name' => 'announcements',
            'nl' => 'Mededelingen van de vereniging, waaronder uitnodigingen voor de ALV.',
            'en' => 'Announcements from the association, including invitations to the GMM.',
            // Not offered as a choice: every member is on it, which is what the registration form says.
            'on_form' => false,
            'default' => true,
            'listmonk' => 1,
            'reference' => self::REF_LIST_ANNOUNCEMENTS,
        ],
        [
            'name' => 'activities',
            'nl' => 'Aankondigingen van activiteiten.',
            'en' => 'Announcements of activities.',
            'on_form' => true,
            'default' => true,
            'listmonk' => 2,
            'reference' => self::REF_LIST_ACTIVITIES,
        ],
        [
            'name' => 'vacancies',
            'nl' => 'Vacatures en carrièremogelijkheden van onze partners.',
            'en' => 'Vacancies and career opportunities from our partners.',
            'on_form' => true,
            'default' => false,
            'listmonk' => 3,
            'reference' => null,
        ],
    ];

    #[Override]
    public function load(ObjectManager $manager): void
    {
        foreach (self::LISTS as $definition) {
            $name = $definition['name'];
            // Listmonk reports the name capitalised, so store it that way.
            $displayName = ucfirst($name);

            $list = new MailingList();
            $list->name = $name;
            $list->setNlDescription($definition['nl']);
            $list->setEnDescription($definition['en']);
            $list->onForm = $definition['on_form'];
            $list->defaultSub = $definition['default'];

            $listmonk = new ListmonkMailingList();
            $listmonk->listmonkId = $definition['listmonk'];
            $listmonk->name = $displayName;
            $listmonk->setLastSeen();
            $manager->persist($listmonk);

            $list->listmonkList = $listmonk;

            $manager->persist($list);

            if (null === $definition['reference']) {
                continue;
            }

            $this->addReference(
                $definition['reference'],
                $list,
            );
        }

        $manager->flush();
    }

    /**
     * @return string[]
     */
    #[Override]
    public static function getGroups(): array
    {
        return ['register'];
    }
}
