<?php

declare(strict_types=1);

namespace App\Tests\Validator\User;

use App\Entity\Association\Body;
use App\Entity\User\Group;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupRepository;
use App\Tests\Integration\DatabaseTestCase;
use App\Validator\User\ScimGroupName;
use App\Validator\User\ScimGroupNameValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Context\ExecutionContext;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The custom group name must not collide with the groups the sync derives from the register: the
 * source correlates groups by display name, and a custom group wearing a derived group's name
 * would converge the two onto one remote object.
 */
#[CoversClass(ScimGroupNameValidator::class)]
#[CoversClass(ScimGroupName::class)]
final class ScimGroupNameValidatorTest extends DatabaseTestCase
{
    #[DataProvider('fixedStatusNames')]
    public function testItRefusesTheFixedStatusNames(
        string $name,
    ): void {
        self::assertSame(
            [ScimGroupName::DERIVED_NAME_ERROR],
            $this->codesFor(
                $name,
            ),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function fixedStatusNames(): iterable
    {
        yield 'members' => ['MEMBERS'];
        yield 'graduates' => ['GRADUATES'];
        yield 'keyholders' => ['KEYHOLDERS'];
        yield 'members in any case' => ['members'];
        yield 'graduates in any case' => ['Graduates'];
    }

    #[DataProvider('derivedPrefixes')]
    public function testItRefusesTheDerivedPrefixes(
        string $name,
    ): void {
        self::assertSame(
            [ScimGroupName::DERIVED_NAME_ERROR],
            $this->codesFor(
                $name,
            ),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function derivedPrefixes(): iterable
    {
        yield 'board' => ['BOARD_Current'];
        yield 'board in any case' => ['board_Current'];
        yield 'membership type' => ['MEMBER_Ordinary'];
        yield 'historical body' => ['HIST_BODY_VIER (2025)'];
    }

    /**
     * The body family is matched exactly: a body's membership, inactive and function names.
     */
    public function testItRefusesABodyNameTheSyncDerives(): void
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );

        foreach (
            [
                'BODY_' . $body->abbr,
                'BODY_' . $body->abbr . '_Inactive',
                'BODY_' . $body->abbr . '_Chair',
            ] as $name
        ) {
            self::assertSame(
                [ScimGroupName::DERIVED_NAME_ERROR],
                $this->codesFor(
                    $name,
                ),
                $name . ' is a name the sync derives.',
            );
        }
    }

    public function testItRefusesANameAnotherGroupAlreadyCarries(): void
    {
        $this->aCustomGroup('Taken name');

        self::assertSame(
            [ScimGroupName::TAKEN_NAME_ERROR],
            $this->codesFor(
                'Taken name',
            ),
        );
    }

    public function testItLetsAGroupKeepItsOwnName(): void
    {
        $group = $this->aCustomGroup('Study group');

        self::assertSame(
            [],
            $this->codesFor(
                'Study group',
                $group,
            ),
        );
    }

    public function testItAcceptsANameNoGroupCarries(): void
    {
        self::assertSame(
            [],
            $this->codesFor(
                'Study group',
            ),
        );
    }

    /**
     * A blank name is the NotBlank constraint's business, not this one's.
     */
    #[DataProvider('blankNames')]
    public function testItLeavesABlankNameAlone(
        string $name,
    ): void {
        self::assertSame(
            [],
            $this->codesFor(
                $name,
            ),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function blankNames(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
    }

    /**
     * The violation codes of a name against a fresh validation context.
     *
     * @return list<mixed>
     */
    private function codesFor(
        string $name,
        ?Group $object = null,
    ): array {
        $constraint = new ScimGroupName();
        $translator = self::createStub(
            TranslatorInterface::class,
        );
        $translator->method('trans')->willReturnArgument(0);

        $context = new ExecutionContext(
            self::createStub(ValidatorInterface::class),
            $object ?? new Group(
                displayName: $name,
                derived: false,
            ),
            $translator,
        );
        $context->setNode(
            $name,
            $object,
            null,
            'displayName',
        );
        $context->setConstraint(
            $constraint,
        );

        $validator = new ScimGroupNameValidator(
            self::getContainer()->get(GroupRepository::class),
            self::getContainer()->get(BodyRepository::class),
        );
        $validator->validateInContext(
            $name,
            $constraint,
            $context,
        );

        $codes = [];
        foreach ($context->getViolations() as $violation) {
            $codes[] = $violation->getCode();
        }

        return $codes;
    }

    private function aCustomGroup(
        string $displayName,
    ): Group {
        $group = new Group(
            displayName: $displayName,
            derived: false,
        );
        $this->entityManager->persist($group);
        $this->entityManager->flush();

        $group->sourceKey = 'GROUP:' . $group->id;
        $this->entityManager->flush();

        return $group;
    }
}
