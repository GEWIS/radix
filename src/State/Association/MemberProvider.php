<?php

declare(strict_types=1);

namespace App\State\Association;

use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\Pagination\ArrayPaginator;
use ApiPlatform\State\ProviderInterface;
use App\ApiResource\Association\Member as MemberResource;
use App\Entity\Association\BodyMember;
use App\Entity\Association\Member as ProjectedMember;
use App\Entity\User\Enums\ApiPermissions;
use App\Repository\Association\MemberRepository;
use App\Serializer\Api\MemberSerializationGroups;
use App\State\Api\ApiVersion;
use App\State\Api\ApiVersionResolver;
use App\State\Api\CollectionPagination;
use App\Util\Application\QueryValue;
use DateTimeInterface;
use Override;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

use function array_filter;
use function array_map;
use function array_values;
use function iterator_to_array;

/**
 * @implements ProviderInterface<object>
 */
final readonly class MemberProvider implements ProviderInterface
{
    public function __construct(
        private MemberRepository $memberRepository,
        private CollectionPagination $pagination,
        private MemberSerializationGroups $groups,
        private AuthorizationCheckerInterface $authorizationChecker,
        private ApiVersionResolver $versions,
    ) {
    }

    /**
     * @param array<string, mixed> $uriVariables
     * @param array<string, mixed> $context
     */
    #[Override]
    public function provide(
        Operation $operation,
        array $uriVariables = [],
        array $context = [],
    ): object|array {
        $request = $context['request'] ?? null;
        $groups = $this->groups->for(
            $request instanceof Request ? $request : null,
            $operation,
        );
        $legacyBodyNames = $this->versions
            ->resolvedOrCurrent($request instanceof Request ? $request : null)
            ->permits(
                null,
                ApiVersion::V5_10_0,
            );

        return match ($operation->getName()) {
            MemberResource::OPERATION_COLLECTION => $this->normal(
                $operation,
                $context,
                $groups,
                $legacyBodyNames,
            ),
            MemberResource::OPERATION_ACTIVE => $this->active(
                $operation,
                $context,
                $groups,
                QueryValue::isSet(
                    $request instanceof Request ? $request : null,
                    'includeInactive',
                ),
                $legacyBodyNames,
            ),
            MemberResource::OPERATION_BIRTHDAYS => $this->birthdays(
                $operation,
                $context,
                $groups,
                $legacyBodyNames,
            ),
            default => $this->one(
                $uriVariables,
                $groups,
                $legacyBodyNames,
            ),
        };
    }

    /**
     * @param array<string, mixed> $context
     * @param string[]             $groups
     *
     * @return iterable<array-key, MemberResource>
     */
    private function normal(
        Operation $operation,
        array $context,
        array $groups,
        bool $legacyBodyNames,
    ): iterable {
        $window = $this->pagination->window(
            $operation,
            $context,
        );
        $page = $window[0];
        $limit = $window[2];

        $paginator = $this->memberRepository->paginateNormal(
            $page,
            $limit,
        );

        return $this->pagination->paginator(
            $this->resources(
                iterator_to_array(
                    $paginator->getIterator(),
                    false,
                ),
                $groups,
                $legacyBodyNames,
            ),
            $page,
            $limit,
            $paginator->count(),
        );
    }

    /**
     * @param array<string, mixed> $context
     * @param string[]             $groups
     *
     * @return iterable<array-key, MemberResource>
     */
    private function active(
        Operation $operation,
        array $context,
        array $groups,
        bool $includeInactiveFraternity,
        bool $legacyBodyNames,
    ): iterable {
        $window = $this->pagination->window(
            $operation,
            $context,
        );
        $page = $window[0];
        $limit = $window[2];

        $paginator = $this->memberRepository->paginateActive(
            $includeInactiveFraternity,
            $this->allowsDeletedMembers(),
            $page,
            $limit,
        );

        return $this->pagination->paginator(
            $this->resources(
                iterator_to_array(
                    $paginator->getIterator(),
                    false,
                ),
                $groups,
                $legacyBodyNames,
            ),
            $page,
            $limit,
            $paginator->count(),
        );
    }

    /**
     * @param array<string, mixed> $context
     * @param string[]             $groups
     *
     * @return iterable<array-key, MemberResource>
     */
    private function birthdays(
        Operation $operation,
        array $context,
        array $groups,
        bool $legacyBodyNames,
    ): iterable {
        $window = $this->pagination->window(
            $operation,
            $context,
        );
        $offset = $window[1];
        $limit = $window[2];

        $members = $this->memberRepository->findBirthdayMembers();

        return new ArrayPaginator(
            $this->resources(
                $members,
                $groups,
                $legacyBodyNames,
            ),
            $offset,
            $limit,
        );
    }

    /**
     * @param array<string, mixed> $uriVariables
     * @param string[]             $groups
     */
    private function one(
        array $uriVariables,
        array $groups,
        bool $legacyBodyNames,
    ): MemberResource|Response {
        $lidnr = $uriVariables['lidnr'] ?? null;
        $member = null;

        if (null !== $lidnr) {
            $member = $this->memberRepository->findSimple((int) $lidnr);
        }

        if (
            null === $member
            || (
                $member->deleted
                && !$this->allowsDeletedMembers()
            )
        ) {
            return new Response(status: Response::HTTP_NO_CONTENT);
        }

        return $this->resource(
            $member,
            $groups,
            $legacyBodyNames,
        );
    }

    /**
     * @param iterable<array-key, ProjectedMember> $members
     * @param string[]                             $groups
     *
     * @return list<MemberResource>
     */
    private function resources(
        iterable $members,
        array $groups,
        bool $legacyBodyNames,
    ): array {
        $resources = [];

        foreach ($members as $member) {
            $resources[] = $this->resource(
                $member,
                $groups,
                $legacyBodyNames,
            );
        }

        return $resources;
    }

    /**
     * @param string[] $groups
     */
    private function resource(
        ProjectedMember $member,
        array $groups,
        bool $legacyBodyNames,
    ): MemberResource {
        return new MemberResource(
            lidnr: $member->lidnr,
            fullName: $member->getFullName(),
            familyName: $member->lastName,
            middleName: $member->middleName,
            initials: $member->initials,
            givenName: $member->firstName,
            generation: $member->generation,
            hidden: $member->hidden,
            deleted: $member->deleted,
            expiration: $member->expiration->format(DateTimeInterface::ATOM),
            bodies: $this->groups->has(
                $groups,
                MemberResource::GROUP_BODIES,
            )
                ? $this->bodies(
                    $member,
                    $legacyBodyNames,
                )
                : [],
            email: $member->email,
            birthdate: $member->birth->format(DateTimeInterface::ATOM),
            is16Plus: $member->hasReached16(),
            is18Plus: $member->hasReached18(),
            is21Plus: $member->hasReached21(),
            keyholder: $this->groups->has(
                $groups,
                MemberResource::GROUP_KEYHOLDER,
            )
                ? $member->isKeyholder()
                : null,
            membershipType: $member->type->value,
        );
    }

    /**
     * @return array<array-key, array{
     *     body: array{id: int|null, abbreviation: string},
     *     function: string,
     *     installDate: string,
     *     dischargeDate: string|null,
     *     current: bool,
     * }|array{
     *     organ: array{id: int|null, abbreviation: string},
     *     function: string,
     *     installDate: string,
     *     dischargeDate: string|null,
     *     current: bool,
     * }>
     */
    private function bodies(
        ProjectedMember $member,
        bool $legacyBodyNames,
    ): array {
        $bodies = array_values(
            array_map(
                static function (BodyMember $installation): array {
                    return $installation->toArray();
                },
                array_filter(
                    $member->getBodyInstallations()->toArray(),
                    static function (BodyMember $installation): bool {
                        return $installation->isCurrent();
                    },
                ),
            ),
        );

        if (!$legacyBodyNames) {
            return $bodies;
        }

        return array_map(
            static function (array $body): array {
                $renamed = [];

                foreach ($body as $key => $value) {
                    $renamed['body' === $key ? 'organ' : $key] = $value;
                }

                return $renamed;
            },
            $bodies,
        );
    }

    private function allowsDeletedMembers(): bool
    {
        return $this->authorizationChecker->isGranted(ApiPermissions::MembersDeleted->value);
    }
}
