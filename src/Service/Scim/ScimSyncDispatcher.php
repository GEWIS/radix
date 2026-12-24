<?php

declare(strict_types=1);

namespace App\Service\Scim;

use App\Entity\Association\AssociationYear;
use App\Entity\Association\SubDecision\Foundation as DecisionFoundation;
use App\Entity\Register\Decision as RegisterDecision;
use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\Register\SubDecision;
use App\Entity\Register\SubDecision\Annulment;
use App\Entity\Register\SubDecision\Board\Discharge as BoardDischarge;
use App\Entity\Register\SubDecision\Board\Installation as BoardInstallation;
use App\Entity\Register\SubDecision\Board\Release as BoardRelease;
use App\Entity\Register\SubDecision\Discharge;
use App\Entity\Register\SubDecision\Foundation;
use App\Entity\Register\SubDecision\FoundationReference;
use App\Entity\Register\SubDecision\Installation;
use App\Entity\Register\SubDecision\Key\Granting as KeyGranting;
use App\Entity\Register\SubDecision\Key\Withdrawal as KeyWithdrawal;
use App\Entity\User\Enums\ScimGroupStatus;
use App\Message\Scim\DeleteGroupMessage;
use App\Message\Scim\DeleteUserMessage;
use App\Message\Scim\SyncAllMessage;
use App\Message\Scim\SyncGroupMessage;
use App\Message\Scim\SyncUserMessage;
use App\Repository\Association\BodyMemberRepository;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupRepository;
use Symfony\Component\Lock\Key;
use Symfony\Component\Messenger\MessageBusInterface;

use function array_keys;
use function array_unique;
use function array_values;

/**
 * Dispatches the SCIM sync messages, either for a register write or on an administrator's
 * request from the sync page. Every handler re-reads the state itself, so only identifiers
 * travel: a member's lidnr, or a group's source key.
 *
 * A body write dispatches the body's groups and the function group of the function it changes:
 * the top-level group, a fraternity's active and inactive groups when they are affected, the
 * chair-secretary group when the chair or secretary changes, and a body-level change dispatches
 * the shape groups so a removed body's groups are cleaned up. A board write dispatches the board
 * groups the change affects, including the per-year group of an installation and both function
 * groups of a release or discharge; a key grant or withdrawal dispatches the fixed keyholders
 * group. An annulment is treated as the effects of the decision
 * it annuls, never as a board change on its own. The administrator's requests reuse the same
 * messages: a per-object sync for one body or member, or one sweep message for everything.
 */
final readonly class ScimSyncDispatcher
{
    public function __construct(
        private MessageBusInterface $messageBus,
        private ScimGroupResolver $groupResolver,
        private ScimMemberGroups $memberGroups,
        private BodyRepository $bodyRepository,
        private BodyMemberRepository $bodyMemberRepository,
        private GroupRepository $groupRepository,
    ) {
    }

    /**
     * A member's data has changed, or the member has come into existence; sync the account. The
     * optional group keys are the old and new groups of a state change whose removals must also
     * be pushed.
     *
     * @param list<string>|null $resyncGroupKeys
     */
    public function memberChanged(
        int $lidnr,
        ?array $resyncGroupKeys = null,
    ): void {
        $this->messageBus->dispatch(new SyncUserMessage(
            $lidnr,
            $resyncGroupKeys,
        ));
    }

    /**
     * A member has been removed from the register. The account is deleted at once using the SCIM
     * id captured before the projection row went, and the groups the member was in are synced
     * again so the member is removed from them at once.
     *
     * @param list<string> $refs
     */
    public function memberRemoved(
        array $refs,
        ?string $scimId,
        int $lidnr,
    ): void {
        if (null !== $scimId) {
            $this->messageBus->dispatch(new DeleteUserMessage(
                $lidnr,
                $scimId,
            ));
        }

        $this->groupRefsChanged($refs);
    }

    /**
     * The group source keys a member belongs to, or may have belonged to before a state change.
     *
     * @return list<string>
     */
    public function refsForMember(int $lidnr): array
    {
        return $this->memberGroups->refsForMember($lidnr);
    }

    /**
     * A subdecision has been written to the register; sync every group its projection touches.
     */
    public function subDecisionChanged(SubDecision $subDecision): void
    {
        $this->groupRefsChanged(
            $this->effectiveGroupRefs(
                $this->effectiveSubDecisions($subDecision),
            ),
        );
    }

    /**
     * The group source keys a decision's subdecisions touch, read before the decision is removed
     * from the projection.
     *
     * @return list<string>
     */
    public function refsForDecision(RegisterDecision $decision): array
    {
        return $this->effectiveGroupRefs(
            $this->effectiveSubDecisionsOfDecision($decision),
        );
    }

    /**
     * Dispatches the group syncs for already-computed source keys, deduplicated.
     *
     * @param list<string> $refs
     */
    public function groupRefsChanged(array $refs): void
    {
        foreach (array_values(array_unique($refs)) as $ref) {
            $this->messageBus->dispatch(new SyncGroupMessage($ref));
        }
    }

    /**
     * Syncs one body and every group it owns, by its foundation hash, the same identifier a body
     * write dispatches.
     */
    public function syncBody(string $foundationHash): void
    {
        foreach ($this->groupResolver->refsForBody($foundationHash) as $sourceKey) {
            $this->messageBus->dispatch(new SyncGroupMessage($sourceKey));
        }
    }

    /**
     * The remote deletions and container resyncs needed when an annulment removes the body its
     * target decision founded, captured while the body and its group rows still exist.
     *
     * @return array{deleteRemoteIds: list<string>, ancestorKeys: list<string>}
     */
    public function bodyRemovalPlanForAnnulment(SubDecision $subDecision): array
    {
        if (!$subDecision instanceof Annulment) {
            return $this->emptyBodyRemovalPlan();
        }

        return $this->bodyRemovalPlanForDecision($subDecision->target);
    }

    /**
     * The remote deletions and container resyncs needed when deleting a decision removes a body
     * its foundation subdecision founded. Only direct Foundation subdecisions remove a body:
     * deleting an annulment restores one.
     *
     * @return array{deleteRemoteIds: list<string>, ancestorKeys: list<string>}
     */
    public function bodyRemovalPlanForDecision(RegisterDecision $decision): array
    {
        $hashes = [];
        foreach ($decision->getSubdecisions() as $subDecision) {
            if (!$subDecision instanceof Foundation) {
                continue;
            }

            $hashes[$this->projectionHash($subDecision)] = true;
        }

        $deleteRemoteIds = [];
        $ancestorKeys = [];
        foreach (array_keys($hashes) as $hash) {
            $body = $this->bodyRepository->findByFoundationHash($hash);
            if (null === $body) {
                continue;
            }

            foreach ($this->groupRepository->findByBody($body) as $group) {
                if (null !== $group->scimId) {
                    $deleteRemoteIds[] = $group->scimId;
                }

                if (null === $group->id) {
                    continue;
                }

                $ancestorKeys = [
                    ...$ancestorKeys,
                    ...$this->groupRepository->findAncestorSourceKeys((int) $group->id),
                ];
            }
        }

        return [
            'deleteRemoteIds' => array_values(array_unique($deleteRemoteIds)),
            'ancestorKeys' => array_values(array_unique($ancestorKeys)),
        ];
    }

    /**
     * @param array{deleteRemoteIds: list<string>, ancestorKeys: list<string>} $plan
     */
    public function bodyGroupsRemoved(array $plan): void
    {
        foreach ($plan['deleteRemoteIds'] ?? [] as $remoteId) {
            $this->messageBus->dispatch(new DeleteGroupMessage($remoteId));
        }

        $this->groupRefsChanged($plan['ancestorKeys'] ?? []);
    }

    /**
     * The full sweep an administrator asks for, queued as one message: the worker creates the
     * missing accounts first and then pushes each group once. It repairs out-of-band changes, so
     * it ignores the content hashes.
     */
    public function syncAll(?Key $lockKey = null): void
    {
        $this->messageBus->dispatch(new SyncAllMessage(
            fullRepair: true,
            lockKey: $lockKey,
        ));
    }

    /**
     * The subdecisions whose projection effects a write brings about: an annulment reverts the
     * subdecisions of its target, and an annulment of an annulment reverts them again.
     *
     * @return list<SubDecision>
     */
    private function effectiveSubDecisions(SubDecision $subDecision): array
    {
        if ($subDecision instanceof Annulment) {
            return $this->effectiveSubDecisionsOfDecision($subDecision->target);
        }

        return [$subDecision];
    }

    /**
     * @return list<SubDecision>
     */
    private function effectiveSubDecisionsOfDecision(RegisterDecision $decision): array
    {
        $subDecisions = [];
        foreach ($decision->getSubdecisions() as $subDecision) {
            $subDecisions = [
                ...$subDecisions,
                ...$this->effectiveSubDecisions($subDecision),
            ];
        }

        return $subDecisions;
    }

    /**
     * @param list<SubDecision> $subDecisions
     *
     * @return list<string>
     */
    private function effectiveGroupRefs(array $subDecisions): array
    {
        $keys = [];
        $seen = [];
        $add = static function (string $key) use (&$keys, &$seen): void {
            if (isset($seen[$key])) {
                return;
            }

            $seen[$key] = true;
            $keys[] = $key;
        };

        foreach ($subDecisions as $subDecision) {
            $foundation = $this->foundationOf($subDecision);
            if (null !== $foundation) {
                $hash = $this->projectionHash($foundation);
                $add($hash);

                $function = $this->bodyFunctionOf($subDecision);
                $fraternity = $foundation->bodyType->allowsInactiveMembers();
                if (null === $function) {
                    // A foundation, abrogation or another body-level reference can change
                    // which body groups exist, including removing them with the body.
                    $add($hash . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX);
                    if ($fraternity) {
                        $add($hash . ScimGroupKey::BODY_ACTIVE_SUFFIX);
                        $add($hash . ScimGroupKey::BODY_INACTIVE_SUFFIX);
                    }

                    $body = $this->bodyRepository->findByFoundationHash($hash);
                    if (null !== $body) {
                        $functions = $this->bodyMemberRepository->findFunctionsByBody((int) $body->id);
                        foreach ($functions as $historicalFunction) {
                            if ($historicalFunction->isAdministrative()) {
                                continue;
                            }

                            $add(ScimGroupKey::bodyFunctionKey(
                                $hash,
                                $historicalFunction,
                            ));
                        }
                    }
                } else {
                    if (InstallationFunctions::InactiveMember === $function) {
                        if ($fraternity) {
                            $add($hash . ScimGroupKey::BODY_INACTIVE_SUFFIX);
                        }
                    } else {
                        if ($fraternity) {
                            $add($hash . ScimGroupKey::BODY_ACTIVE_SUFFIX);
                        }

                        if (
                            InstallationFunctions::Chair === $function
                            || InstallationFunctions::Secretary === $function
                        ) {
                            $add($hash . ScimGroupKey::BODY_CHAIR_SECRETARY_SUFFIX);
                        }
                    }

                    if (
                        InstallationFunctions::Member !== $function
                        && InstallationFunctions::InactiveMember !== $function
                    ) {
                        $add(ScimGroupKey::bodyFunctionKey(
                            $hash,
                            $function,
                        ));
                    }
                }
            }

            if (
                !($subDecision instanceof KeyGranting)
                && !($subDecision instanceof KeyWithdrawal)
            ) {
                continue;
            }

            $add(ScimGroupStatus::Keyholders->value);
        }

        $boardTouched = false;
        $boardFunctionKeys = [];
        foreach ($subDecisions as $subDecision) {
            if (
                !$subDecision instanceof BoardInstallation
                && !$subDecision instanceof BoardRelease
                && !$subDecision instanceof BoardDischarge
            ) {
                continue;
            }

            $boardTouched = true;
            $boardFunctionKeys = [
                ...$boardFunctionKeys,
                ...$this->boardFunctionKeys($subDecision),
            ];
        }

        if ($boardTouched) {
            $add(ScimGroupKey::BOARD_CURRENT);
            $add(ScimGroupKey::BOARD_RECENT);
            foreach ($boardFunctionKeys as $functionKey) {
                $add($functionKey);
            }
        }

        return $keys;
    }

    /**
     * The board groups a board subdecision's projection changes: an installation fills the
     * function's current group and the per-year group; a release moves them to the released-but-
     * undischarged group, changing both current and Plus; a discharge empties both.
     *
     * @return list<string>
     */
    private function boardFunctionKeys(SubDecision $subDecision): array
    {
        if ($subDecision instanceof BoardInstallation) {
            $installDate = $subDecision->date;
            $yearKey = (string) (
                AssociationYear::fromDate($installDate)->getYear()
                - ScimGroupKey::FOUNDING_FIRST_YEAR
            );

            return [
                ScimGroupKey::boardFunctionKey($subDecision->function),
                $yearKey,
            ];
        }

        if (
            $subDecision instanceof BoardRelease
            || $subDecision instanceof BoardDischarge
        ) {
            $functionKey = ScimGroupKey::boardFunctionKey(
                $subDecision->installation->function,
            );

            return [
                $functionKey,
                $functionKey . ScimGroupKey::BOARD_FUNCTION_PLUS_SUFFIX,
            ];
        }

        return [];
    }

    /**
     * The body function a subdecision's projection changes, or null when it names none.
     */
    private function bodyFunctionOf(SubDecision $subDecision): ?InstallationFunctions
    {
        return match (true) {
            $subDecision instanceof Installation => $subDecision->function,
            $subDecision instanceof Discharge => $subDecision->installation->function,
            default => null,
        };
    }

    private function foundationOf(SubDecision $subDecision): ?Foundation
    {
        return match (true) {
            $subDecision instanceof Foundation => $subDecision,
            $subDecision instanceof FoundationReference => $subDecision->foundation,
            $subDecision instanceof Discharge => $subDecision->installation->foundation,
            default => null,
        };
    }

    /**
     * The projection's form of a foundation hash. The register and the projection render the same
     * composite key differently (space-separated vs hyphenated), and the resolver looks bodies up
     * by the projection's form, so the dispatcher must match it exactly.
     */
    private function projectionHash(Foundation $foundation): string
    {
        return DecisionFoundation::hashFor(
            $foundation->getMeetingType()->value,
            $foundation->getMeetingNumber(),
            $foundation->getDecisionPoint(),
            $foundation->getDecisionNumber(),
            $foundation->sequence,
        );
    }

    /**
     * @return array{deleteRemoteIds: list<string>, ancestorKeys: list<string>}
     */
    private function emptyBodyRemovalPlan(): array
    {
        return [
            'deleteRemoteIds' => [],
            'ancestorKeys' => [],
        ];
    }
}
