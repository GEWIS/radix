<?php

declare(strict_types=1);

namespace App\Tests\Validator\User;

use App\Entity\Association\Body;
use App\Entity\User\Group;
use App\Repository\Association\BodyRepository;
use App\Repository\User\GroupRepository;
use App\Service\Scim\ScimGroupCatalog;
use App\Tests\Integration\DatabaseTestCase;
use App\Validator\User\ScimGroupName;
use App\Validator\User\ScimGroupNameValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Validator\Context\ExecutionContext;
use Symfony\Component\Validator\Exception\UnexpectedValueException;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * The custom group name must not match the groups the sync derives from the register: the
 * source correlates groups by display name, and a custom group using a derived group's name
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
        yield 'everyone' => ['EVERYONE'];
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
        yield 'body prefix for an association-wide group' => ['BODY_POWER'];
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
                'BODY_' . $body->abbr . '_Active',
                'BODY_' . $body->abbr . '_Inactive',
                'BODY_' . $body->abbr . '_ChairSecretary',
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

    public function testItRequiresTheBodyPrefixForABodyCustomGroup(): void
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );
        $group = new Group(
            displayName: 'Stripped_name',
            derived: false,
            body: $body,
        );

        self::assertSame(
            [ScimGroupName::PREFIX_ERROR],
            $this->codesFor(
                'Stripped_name',
                $group,
            ),
        );
    }

    public function testItAcceptsABodyCustomGroupWithItsPrefix(): void
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );
        $group = new Group(
            displayName: 'BODY_' . $body->abbr . '_STUDY',
            derived: false,
            body: $body,
        );

        self::assertSame(
            [],
            $this->codesFor(
                'BODY_' . $body->abbr . '_STUDY',
                $group,
            ),
        );
    }

    #[DataProvider('invalidCharacters')]
    public function testItRefusesNamesWithOtherThanLettersNumbersAndUnderscores(
        string $name,
    ): void {
        self::assertSame(
            [ScimGroupName::INVALID_CHARACTERS_ERROR],
            $this->codesFor(
                $name,
            ),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidCharacters(): iterable
    {
        yield 'space' => ['Study group'];
        yield 'hyphen' => ['Study-group'];
        yield 'dot' => ['Study.group'];
        yield 'slash' => ['Study/group'];
    }

    public function testItRefusesInvalidCharactersInABodyCustomGroupSuffix(): void
    {
        $body = self::getContainer()->get(BodyRepository::class)->findAllForSyncSelect()[0];
        self::assertInstanceOf(
            Body::class,
            $body,
        );
        $name = 'BODY_' . $body->abbr . '_STUDY GROUP';
        $group = new Group(
            displayName: $name,
            derived: false,
            body: $body,
        );

        self::assertSame(
            [ScimGroupName::INVALID_CHARACTERS_ERROR],
            $this->codesFor(
                $name,
                $group,
            ),
        );
    }

    public function testItAcceptsUnicodeLettersInAName(): void
    {
        self::assertSame(
            [],
            $this->codesFor(
                'GROUP_Étude_2026',
            ),
        );
    }

    public function testItRequiresTheGroupPrefixForAnAssociationWideCustomGroup(): void
    {
        self::assertSame(
            [ScimGroupName::PREFIX_ERROR],
            $this->codesFor(
                'Study_group',
            ),
        );
        self::assertSame(
            [],
            $this->codesFor(
                'GROUP_Study_group',
            ),
        );
    }

    public function testItRefusesANameAnotherGroupAlreadyCarries(): void
    {
        $this->aCustomGroup('GROUP_Taken_name');

        self::assertSame(
            [ScimGroupName::TAKEN_NAME_ERROR],
            $this->codesFor(
                'GROUP_Taken_name',
            ),
        );
    }

    public function testItLetsAGroupKeepItsOwnName(): void
    {
        $group = $this->aCustomGroup('GROUP_Study_group');

        self::assertSame(
            [],
            $this->codesFor(
                'GROUP_Study_group',
                $group,
            ),
        );
    }

    public function testItAcceptsANameNoGroupCarries(): void
    {
        self::assertSame(
            [],
            $this->codesFor(
                'GROUP_Study_group',
            ),
        );
    }

    public function testANonStringValueIsRejectedAsAnUnexpectedValue(): void
    {
        $this->expectException(UnexpectedValueException::class);

        $constraint = new ScimGroupName();
        $translator = self::createStub(TranslatorInterface::class);
        $context = new ExecutionContext(
            self::createStub(ValidatorInterface::class),
            new Group(
                'Group',
                derived: false,
            ),
            $translator,
        );
        $validator = self::getContainer()->get(ScimGroupNameValidator::class);
        $validator->validateInContext(
            123,
            $constraint,
            $context,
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
            new ScimGroupCatalog(
                self::getContainer()->get(BodyRepository::class),
            ),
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
