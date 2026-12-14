<?php

declare(strict_types=1);

namespace App\Tests\Form\Association\BodyPage;

use App\Entity\Association\BodyInformationRevision;
use App\Form\Association\BodyPage\BodyPageData;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Validator\ConstraintViolationInterface;
use Symfony\Component\Validator\Validation;
use Symfony\Component\Validator\Validator\ValidatorInterface;

use function array_map;
use function iterator_to_array;
use function str_repeat;

#[CoversClass(BodyPageData::class)]
final class BodyPageDataTest extends TestCase
{
    /**
     * A body that has never written anything starts with both languages on, so neither is silently dropped the first
     * time it opens the form.
     */
    public function testANewPageStartsWithBothLanguagesEnabled(): void
    {
        $data = BodyPageData::fromRevision(new BodyInformationRevision());

        self::assertTrue($data->languageDutch);
        self::assertTrue($data->languageEnglish);
        self::assertSame(
            [],
            $data->labelIds,
        );
    }

    /**
     * The toggles follow what the page already contains: opening a Dutch-only page must not offer to drop its text, and
     * must not turn English on and then require a translation nobody wrote.
     */
    #[DataProvider('existingText')]
    public function testTheTogglesFollowTheLanguagesThePageIsWrittenIn(
        ?string $dutch,
        ?string $english,
        bool $dutchExpected,
        bool $englishExpected,
    ): void {
        $revision = new BodyInformationRevision();
        $revision->description->updateValues(
            $english,
            $dutch,
        );

        $data = BodyPageData::fromRevision($revision);

        self::assertSame(
            $dutchExpected,
            $data->languageDutch,
        );
        self::assertSame(
            $englishExpected,
            $data->languageEnglish,
        );
    }

    /**
     * @return iterable<string, array{?string, ?string, bool, bool}>
     */
    public static function existingText(): iterable
    {
        yield 'nothing written yet' => [
            null,
            null,
            true,
            true,
        ];

        yield 'Dutch only' => [
            'Tekst',
            null,
            true,
            false,
        ];

        yield 'English only' => [
            null,
            'Text',
            false,
            true,
        ];

        yield 'both languages' => [
            'Tekst',
            'Text',
            true,
            true,
        ];

        yield 'a blank Dutch description' => [
            '   ',
            null,
            true,
            false,
        ];
    }

    /**
     * A language that is off keeps its stored text. The field is disabled and not submitted, so the revision must not
     * be overwritten with the empty form value.
     */
    public function testSwitchingALanguageOffKeepsTheStoredText(): void
    {
        $revision = new BodyInformationRevision();
        $revision->shortDescription->updateValues(
            'Short EN',
            'Kort NL',
        );
        $revision->description->updateValues(
            'Description EN',
            'Beschrijving NL',
        );

        $data = BodyPageData::fromRevision($revision);
        $data->languageEnglish = false;
        $data->shortDescriptionEN = 'ignored';
        $data->descriptionEN = 'ignored';
        $data->shortDescriptionNL = 'Nieuw kort';
        $data->descriptionNL = 'Nieuwe beschrijving';

        $data->applyTo($revision);

        self::assertSame(
            'Short EN',
            $revision->shortDescription->getValueEN(),
        );
        self::assertSame(
            'Description EN',
            $revision->description->getValueEN(),
        );
        self::assertSame(
            'Nieuw kort',
            $revision->shortDescription->getValueNL(),
        );
        self::assertSame(
            'Nieuwe beschrijving',
            $revision->description->getValueNL(),
        );
    }

    public function testAnEnabledLanguageIsWrittenEvenWhenItIsBlank(): void
    {
        $revision = new BodyInformationRevision();
        $revision->description->updateValues(
            'Old EN',
            'Old NL',
        );

        $data = BodyPageData::fromRevision($revision);
        $data->descriptionEN = null;
        $data->descriptionNL = '';
        $data->applyTo($revision);

        self::assertNull($revision->description->getValueEN());
        self::assertSame(
            '',
            $revision->description->getValueNL(),
        );
    }

    /**
     * With both languages off no per-language rule applies, so a page with no text at all would save without this
     * check. The violation is put on the Dutch toggle because that is the control the reader must change.
     */
    public function testAtLeastOneLanguageHasToStayOn(): void
    {
        $data = new BodyPageData();
        $data->languageDutch = false;
        $data->languageEnglish = false;

        $violations = $this->validatePage($data);

        self::assertCount(
            1,
            $violations,
        );
        self::assertArrayHasKey(
            0,
            $violations,
        );
        self::assertSame(
            'languageDutch',
            $violations[0]->getPropertyPath(),
        );
    }

    /**
     * Every enabled language needs both descriptions. A disabled language is not required, even though its fields are
     * still present in the request.
     */
    public function testEachEnabledLanguageNeedsBothDescriptions(): void
    {
        $data = new BodyPageData();
        $data->languageDutch = true;
        $data->languageEnglish = true;
        $data->shortDescriptionNL = 'Kort';
        $data->descriptionNL = ' ';
        $data->shortDescriptionEN = "   \n";
        $data->descriptionEN = 'Description';

        $paths = array_map(
            static fn ($violation): string => $violation->getPropertyPath(),
            iterator_to_array($this->validatePage($data)),
        );

        self::assertSame(
            [
                'descriptionNL',
                'shortDescriptionEN',
            ],
            $paths,
        );
    }

    public function testADisabledLanguageIsNotRequired(): void
    {
        $data = new BodyPageData();
        $data->languageDutch = true;
        $data->languageEnglish = false;
        $data->shortDescriptionNL = 'Kort';
        $data->descriptionNL = 'Beschrijving';

        self::assertCount(
            0,
            $this->validatePage($data),
        );
    }

    /**
     * The form's length limits are step-local: opening the contact step must not complain about a long description
     * that the page step owns.
     */
    public function testTheLengthLimitsBelongToThePageStep(): void
    {
        $data = new BodyPageData();
        $data->shortDescriptionNL = str_repeat(
            'a',
            BodyPageData::SHORT_DESCRIPTION_MAXIMUM + 1,
        );
        $data->shortDescriptionEN = 'Short';
        $data->descriptionNL = 'Beschrijving';
        $data->descriptionEN = 'Description';

        $validator = $this->validator();

        self::assertCount(
            1,
            $validator->validate(
                $data,
                groups: [BodyPageData::STEP_PAGE],
            ),
        );
        self::assertCount(
            0,
            $validator->validate(
                $data,
                groups: [BodyPageData::STEP_CONTACT],
            ),
        );
    }

    /**
     * @return list<ConstraintViolationInterface>
     */
    private function validatePage(BodyPageData $data): iterable
    {
        return iterator_to_array(
            $this->validator()->validate(
                $data,
                groups: [BodyPageData::STEP_PAGE],
            ),
            false,
        );
    }

    private function validator(): ValidatorInterface
    {
        return Validation::createValidatorBuilder()
            ->enableAttributeMapping()
            ->getValidator();
    }
}
