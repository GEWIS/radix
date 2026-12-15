<?php

declare(strict_types=1);

namespace App\Service\Checker;

use App\Entity\Register\Meeting as MeetingModel;
use App\Entity\Register\SubDecision\Abrogation as AbrogationModel;
use App\Entity\Register\SubDecision\Foundation as FoundationModel;
use App\Repository\Checker\BodyRepository;
use Override;
use Symfony\Contracts\Service\ResetInterface;

use function array_keys;
use function array_map;
use function in_array;

class Body implements ResetInterface
{
    /**
     * The bodies of the meeting most recently queried, for the same reason as in {@see Installation}.
     *
     * @var array<string, FoundationModel>|null
     */
    private ?array $foundations = null;

    private ?string $foundationsFor = null;

    public function __construct(private readonly BodyRepository $bodyRepository)
    {
    }

    /** A memo from an earlier request can predate a change to the register. */
    #[Override]
    public function reset(): void
    {
        $this->foundations = null;
        $this->foundationsFor = null;
    }

    /**
     * Get the hashes of all the bodies after $meeting
     *
     * @return string[]
     */
    public function getAllBodies(MeetingModel $meeting): array
    {
        return array_keys($this->getAllBodyFoundations($meeting));
    }

    /**
     * Get the bodies that exist after $meeting, by hash.
     *
     * Where {@see self::getAllBodies()} returns the hashes on their own, this keeps the foundations themselves, so
     * that the body a decision refers to can still be identified.
     *
     * @return array<string, FoundationModel>
     */
    public function getAllBodyFoundations(MeetingModel $meeting): array
    {
        $key = $meeting->type->value . '-' . $meeting->getNumber();

        if (
            null !== $this->foundations
            && $key === $this->foundationsFor
        ) {
            return $this->foundations;
        }

        $abrogated = array_map(
            static function (AbrogationModel $body): string {
                return $body->foundation->getHash();
            },
            $this->bodyRepository->getAllBodyAbrogations($meeting),
        );

        $bodies = [];

        foreach ($this->bodyRepository->getAllBodyFoundations($meeting) as $foundation) {
            $hash = $foundation->getHash();

            if (
                in_array(
                    $hash,
                    $abrogated,
                    true,
                )
            ) {
                continue;
            }

            $bodies[$hash] = $foundation;
        }

        $this->foundations = $bodies;
        $this->foundationsFor = $key;

        return $bodies;
    }

    /**
     * @return FoundationModel[]
     */
    public function getBodiesCreatedAtMeeting(MeetingModel $meeting): array
    {
        return $this->bodyRepository->getBodiesCreatedAtMeeting($meeting);
    }
}
