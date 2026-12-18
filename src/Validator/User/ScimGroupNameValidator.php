<?php

declare(strict_types=1);

namespace App\Validator\User;

use App\Entity\Register\Enums\InstallationFunctions;
use App\Entity\User\Group;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupRepository;
use Override;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Exception\UnexpectedTypeException;
use Symfony\Component\Validator\Exception\UnexpectedValueException;

use function in_array;
use function is_string;
use function mb_strtoupper;
use function str_starts_with;
use function substr;
use function Symfony\Component\Translation\t;
use function trim;

final class ScimGroupNameValidator extends ConstraintValidator
{
    public function __construct(
        private readonly GroupRepository $groupRepository,
        private readonly BodyRepository $bodyRepository,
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

        if (
            null === $value
            || '' === trim($value)
        ) {
            return;
        }

        if (!is_string($value)) {
            throw new UnexpectedValueException(
                $value,
                'string',
            );
        }

        if ($this->isDerivedName($value)) {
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

        $object = $this->context->getObject();
        if (
            !$this->groupRepository->displayNameExists(
                $value,
                $object instanceof Group ? $object : null,
            )
        ) {
            return;
        }

        $this->context->buildViolation(
            t(
                'Another group already carries this name.',
                [],
                'validators',
            )->getMessage(),
        )
            ->setCode(ScimGroupName::TAKEN_NAME_ERROR)
            ->addViolation();
    }

    /**
     * Whether the name is one the sync derives: the fixed status names, the board, membership
     * type and historical prefixes, and a body's membership, inactive and function names. The
     * body family is matched exactly, because the composed custom names carry the name in
     * capitals and the derived function names are not.
     */
    private function isDerivedName(string $name): bool
    {
        $upper = mb_strtoupper($name);
        if (
            in_array(
                $upper,
                [
                    'MEMBERS',
                    'GRADUATES',
                    'KEYHOLDERS',
                ],
                true,
            )
        ) {
            return true;
        }

        foreach (
            [
                'BOARD_',
                'MEMBER_',
                'HIST_BODY_',
            ] as $prefix
        ) {
            if (
                str_starts_with(
                    $upper,
                    $prefix,
                )
            ) {
                return true;
            }
        }

        if (
            !str_starts_with(
                $name,
                'BODY_',
            )
        ) {
            return false;
        }

        $rest = substr(
            $name,
            5,
        );
        foreach ($this->bodyRepository->findAllForSyncSelect() as $body) {
            if (
                $rest === $body->abbr
                || $rest === $body->abbr . '_Inactive'
            ) {
                return true;
            }

            foreach (InstallationFunctions::cases() as $function) {
                if (
                    !$function->isAdministrative()
                    && $rest === $body->abbr . '_' . $function->name
                ) {
                    return true;
                }
            }
        }

        return false;
    }
}
