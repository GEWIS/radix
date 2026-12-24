<?php

declare(strict_types=1);

namespace App\Validator\User;

use Attribute;
use Symfony\Component\Validator\Constraint;

/**
 * A custom SCIM group's display name must not match the groups the sync derives from the
 * register: the source correlates groups by display name, and a custom group using a derived
 * group's name would converge the two onto one remote object. The messages are given by the
 * validator, which knows which of the two failures it found.
 */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class ScimGroupName extends Constraint
{
    public const string DERIVED_NAME_ERROR = 'derived_name';
    public const string TAKEN_NAME_ERROR = 'taken_name';
    public const string PREFIX_ERROR = 'missing_prefix';
    public const string INVALID_CHARACTERS_ERROR = 'invalid_characters';

    /**
     * @param string[]|null $groups
     */
    public function __construct(
        ?array $groups = null,
        mixed $payload = null,
    ) {
        parent::__construct(
            null,
            $groups,
            $payload,
        );
    }
}
