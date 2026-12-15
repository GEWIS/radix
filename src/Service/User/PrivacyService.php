<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Entity\Association\Member;
use App\Entity\User\Enums\UserRoles;
use App\Entity\User\User;
use App\Entity\User\UserSettings;
use App\Repository\User\UserSettingsRepository;
use Symfony\Bundle\SecurityBundle\Security;

use function array_fill_keys;
use function array_map;

/**
 * The single source of truth for member-data visibility rules. Currently it decides who may see a member's year of
 * birth, which gates the age on the birthday panel and the birth date on their profile page; it is the hook future
 * surfaces (address / email in member search) will reuse.
 *
 * Year-of-birth rule: the board and admins always see it. Otherwise it is reciprocal - seeing anyone's year
 * of birth requires sharing one's own, and a member who hides theirs is shown ageless to everyone but the board.
 */
final readonly class PrivacyService
{
    public function __construct(
        private Security $security,
        private UserSettingsRepository $settingsRepository,
    ) {
    }

    public function canSeeYearOfBirth(Member $member): bool
    {
        if ($this->security->isGranted(UserRoles::Board->value)) {
            return true;
        }

        if (!$this->viewerSharesOwnYearOfBirth()) {
            return false;
        }

        return !$this->hidesYearOfBirth($this->settingsRepository->find($member->lidnr));
    }

    /**
     * Whether the current viewer may see each target member's year of birth, keyed by `lidnr`. Resolves the viewer's
     * privilege and own setting once, and, when relevant, loads every target's setting in a single query.
     *
     * @param Member[] $targets
     *
     * @return array<int, bool>
     */
    public function yearOfBirthVisibilityFor(array $targets): array
    {
        $lidnrs = array_map(
            static fn (Member $member): int => $member->lidnr,
            $targets,
        );

        if ($this->security->isGranted(UserRoles::Board->value)) {
            return array_fill_keys(
                $lidnrs,
                true,
            );
        }

        if (!$this->viewerSharesOwnYearOfBirth()) {
            return array_fill_keys(
                $lidnrs,
                false,
            );
        }

        $settings = $this->settingsRepository->findByLidnrs($lidnrs);

        $visibility = [];
        foreach ($lidnrs as $lidnr) {
            $visibility[$lidnr] = !$this->hidesYearOfBirth($settings[$lidnr] ?? null);
        }

        return $visibility;
    }

    private function viewerSharesOwnYearOfBirth(): bool
    {
        $viewer = $this->security->getUser();

        return $viewer instanceof User
            && !$viewer->hasHiddenYearOfBirth();
    }

    private function hidesYearOfBirth(?UserSettings $settings): bool
    {
        return $settings->hideYearOfBirth ?? false;
    }
}
