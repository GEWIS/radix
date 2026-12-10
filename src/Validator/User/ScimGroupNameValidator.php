<?php

declare(strict_types=1);

namespace App\Validator\User;

use App\Entity\User\Group;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupCatalog;
use App\Service\Scim\ScimGroupKey;
use Override;
use Symfony\Component\Form\Form;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

use function is_string;
use function mb_strlen;
use function mb_strtoupper;
use function mb_substr;
use function preg_match;
use function str_starts_with;
use function Symfony\Component\Translation\t;
use function trim;

final class ScimGroupNameValidator extends ConstraintValidator
{
    public function __construct(
        private readonly GroupRepository $groupRepository,
        private readonly ScimGroupCatalog $catalog,
    ) {
    }

    #[Override]
    public function validate(
        mixed $value,
        Constraint $constraint,
    ): void {
        if (!$constraint instanceof ScimGroupName) {
            throw new UnexpectedTypeException(
                $constraint,
                ScimGroupName::class,
            );
        }

        if (null === $value) {
            return;
        }

        if (!is_string($value)) {
            throw new UnexpectedValueException(
                $value,
                'string',
            );
        }

        if ('' === trim($value)) {
            return;
        }

        $group = $this->groupFromContext();
        $characters = $value;
        if (null !== $group?->body) {
            $prefix = ScimGroupKey::bodyPrefix($group->body->abbr);
            if (
                !str_starts_with(
                    mb_strtoupper($value),
                    mb_strtoupper($prefix),
                )
            ) {
                $this->context->buildViolation(
                    t(
                        'The name must start with %prefix%.',
                        ['%prefix%' => $prefix],
                        'validators',
                    )->getMessage(),
                )
                    ->setCode(ScimGroupName::PREFIX_ERROR)
                    ->addViolation();

                return;
            }

            $characters = mb_substr(
                $value,
                mb_strlen($prefix),
            );
        }

        if (
            1 !== preg_match(
                '/\A[\p{L}\p{N}_]+\z/u',
                $characters,
            )
        ) {
            $this->context->buildViolation(
                t(
                    'The name may contain only letters, numbers, and underscores.',
                    [],
                    'validators',
                )->getMessage(),
            )
                ->setCode(ScimGroupName::INVALID_CHARACTERS_ERROR)
                ->addViolation();

            return;
        }

        if (
            $this->catalog->isReservedForCustomGroup(
                $value,
                $group?->body,
            )
        ) {
            $this->context->buildViolation(
                t(
                    'This name belongs to a group the sync derives from the register; choose another.',
                    [],
                    'validators',
                )->getMessage(),
            )
                ->setCode(ScimGroupName::DERIVED_NAME_ERROR)
                ->addViolation();

            return;
        }

        if (
            !$this->groupRepository->displayNameExists(
                $value,
                $group,
            )
        ) {
            return;
        }

        $this->context->buildViolation(
            t(
                'Another group already has this name.',
                [],
                'validators',
            )->getMessage(),
        )
        ->setCode(ScimGroupName::TAKEN_NAME_ERROR)
        ->addViolation();
    }

    private function groupFromContext(): ?Group
    {
        $object = $this->context->getObject();
        if ($object instanceof Group) {
            return $object;
        }

        if (!$object instanceof Form) {
            return null;
        }

        $data = $object->getData();
        if ($data instanceof Group) {
            return $data;
        }

        $data = $object->getParent()?->getData();

        return $data instanceof Group
            ? $data
            : null;
    }
}
