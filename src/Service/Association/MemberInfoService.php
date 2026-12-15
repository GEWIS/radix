<?php

declare(strict_types=1);

namespace App\Service\Association;

use App\Entity\Association\BoardMember;
use App\Entity\Association\Body;
use App\Entity\Association\BodyMember;
use App\Entity\Association\Member;
use App\Repository\Association\MemberRepository;
use DateTimeImmutable;
use Symfony\Contracts\Translation\TranslatorInterface;

use function array_values;
use function usort;

/**
 * @phpstan-type BodyMembershipType = array{
 *     body: Body,
 *     functions: list<string>,
 * }
 * @phpstan-type BoardMembershipType = array{
 *     function: string,
 *     installDate: DateTimeImmutable,
 *     releaseDate: DateTimeImmutable|null,
 * }
 */
class MemberInfoService
{
    public function __construct(
        private readonly MemberRepository $memberRepository,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * Group a member's body installations into the bodies they are currently part of and those they used to be part
     * of, each with the functions (other than plain membership) they had there.
     *
     * @return array{
     *     current: list<BodyMembershipType>,
     *     historical: list<BodyMembershipType>,
     * }
     */
    public function getBodyMemberships(Member $member): array
    {
        return [
            'current' => $this->groupByBody($this->memberRepository->findCurrentInstallations($member)),
            'historical' => $this->groupByBody($this->memberRepository->findHistoricalInstallations($member)),
        ];
    }

    /**
     * @return array{
     *     current: list<BoardMembershipType>,
     *     historical: list<BoardMembershipType>,
     * }
     */
    public function getBoardMemberships(Member $member): array
    {
        $installations = $member->getBoardInstallations()->toArray();
        usort(
            $installations,
            static fn (BoardMember $a, BoardMember $b): int => $b->installDate <=> $a->installDate,
        );

        $current = [];
        $historical = [];

        foreach ($installations as $installation) {
            $entry = [
                'function' => $installation->function->trans($this->translator),
                'installDate' => $installation->installDate,
                'releaseDate' => $installation->releaseDate,
            ];

            if ($member->isCurrentBoard($installation)) {
                $current[] = $entry;
            } else {
                $historical[] = $entry;
            }
        }

        return [
            'current' => $current,
            'historical' => $historical,
        ];
    }

    /**
     * @param BodyMember[] $installations
     *
     * @return list<BodyMembershipType>
     */
    private function groupByBody(array $installations): array
    {
        $bodies = [];

        foreach ($installations as $installation) {
            $body = $installation->body;
            $abbreviation = $body->abbr;

            if (!isset($bodies[$abbreviation])) {
                $bodies[$abbreviation] = [
                    'body' => $body,
                    'functions' => [],
                ];
            }

            $function = $installation->function;
            if ($function->isAdministrative()) {
                continue;
            }

            $bodies[$abbreviation]['functions'][] = $function->trans($this->translator);
        }

        return array_values($bodies);
    }
}
