<?php

declare(strict_types=1);

namespace App\Tests\Form\Association\BodyPage;

use App\Entity\Association\BodyInformationRevision;
use App\Entity\Association\BodyLabel;
use App\Entity\Association\DecisionLocalisedText;
use App\Form\Application\LocalisedTextType;
use App\Form\Application\SocialLinksType;
use App\Form\Association\BodyPage\BodyPageData;
use App\Form\Association\BodyPage\BodyPageFlowType;
use App\Form\Association\BodyPage\ContactStepType;
use App\Form\Association\BodyPage\ImagesStepType;
use App\Form\Association\BodyPage\PageStepType;
use App\Repository\Association\BodyLabelRepository;
use Override;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\CoversClass;
use ReflectionProperty;
use Symfony\Component\Form\Extension\Validator\ValidatorExtension;
use Symfony\Component\Form\Flow\FormFlowInterface;
use Symfony\Component\Form\FormExtensionInterface;
use Symfony\Component\Form\Test\TypeTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Translation\IdentityTranslator;
use Symfony\Component\Validator\Validation;
use Symfony\UX\Autocomplete\Checksum\ChecksumCalculator;
use Symfony\UX\Autocomplete\Form\AutocompleteChoiceTypeExtension;

use function array_map;
use function assert;

#[CoversClass(BodyPageFlowType::class)]
// TypeTestCase creates an unconfigured EventDispatcher mock internally; opt out of the no-expectations notice.
#[AllowMockObjectsWithoutExpectations]
final class BodyPageFlowTypeTest extends TypeTestCase
{
    /**
     * A body's page is edited in three steps, and the page step comes first because nothing else can be shown without
     * the text.
     */
    public function testThePageIsEditedInThreeSteps(): void
    {
        $flow = $this->flow();

        self::assertSame(
            [
                BodyPageData::STEP_PAGE,
                BodyPageData::STEP_CONTACT,
                BodyPageData::STEP_IMAGES,
            ],
            $flow->getCursor()->getSteps(),
        );
    }

    /**
     * Labels group committees by what they offer. A body that cannot carry labels is not offered the picker, which
     * the controller would ignore.
     */
    public function testTheLabelPickerIsOnlyOfferedWhenTheBodyCanCarryLabels(): void
    {
        self::assertFalse($this->flow()->get(BodyPageData::STEP_PAGE)->has('labelIds'));
        self::assertTrue(
            $this->flow(['labels_enabled' => true])
                ->get(BodyPageData::STEP_PAGE)
                ->has('labelIds'),
        );
    }

    /**
     * The picker starts from the labels the revision already carries, read from the data object, so a request cannot
     * open the form without them and drop them on save.
     */
    public function testThePickerStartsFromTheLabelsTheRevisionAlreadyCarries(): void
    {
        $data = BodyPageData::fromRevision($this->revisionWithLabels());

        $field = $this->flow(
            ['labels_enabled' => true],
            $data,
        )->get(BodyPageData::STEP_PAGE)->get('labelIds');

        self::assertSame(
            [7],
            $field->getConfig()->getOption('choices'),
        );
    }

    public function testTheContactStepAsksHowToReachTheBody(): void
    {
        $step = $this->factory->create(
            ContactStepType::class,
            new BodyPageData(),
        );

        foreach (
            [
                'email',
                'website',
                'socialLinks',
            ] as $field
        ) {
            self::assertTrue(
                $step->has($field),
                $field,
            );
        }
    }

    /**
     * The images are unmapped files: the controller stores them and puts the path on the revision, so a form that
     * mapped them would try to bind a string path to an upload.
     */
    public function testTheImagesAreCollectedUnmapped(): void
    {
        $step = $this->factory->create(
            ImagesStepType::class,
            new BodyPageData(),
        );

        foreach (
            [
                'bannerFile',
                'logoFile',
                'bannerCropData',
                'logoCropData',
            ] as $field
        ) {
            self::assertTrue(
                $step->has($field),
                $field,
            );
            self::assertFalse($step->get($field)->getConfig()->getMapped());
        }
    }

    /**
     * @return list<FormExtensionInterface>
     */
    #[Override]
    protected function getExtensions(): array
    {
        return [
            new ValidatorExtension(Validation::createValidator()),
        ];
    }

    /**
     * @return list<AutocompleteChoiceTypeExtension>
     */
    #[Override]
    protected function getTypeExtensions(): array
    {
        return [
            new AutocompleteChoiceTypeExtension(new ChecksumCalculator('test-secret')),
        ];
    }

    /**
     * @return list<BodyPageFlowType|PageStepType|ContactStepType|ImagesStepType|SocialLinksType|LocalisedTextType>
     */
    #[Override]
    protected function getTypes(): array
    {
        $labels = self::createStub(BodyLabelRepository::class);
        $labels->method('findActiveWithName')->willReturnCallback(
            static fn (array $ids): array => array_map(
                static function (int $id): BodyLabel {
                    $label = new BodyLabel();
                    $label->name = new DecisionLocalisedText(
                        'Fun',
                        'Fun',
                    );
                    new ReflectionProperty(
                        BodyLabel::class,
                        'id',
                    )->setValue(
                        $label,
                        $id,
                    );

                    return $label;
                },
                $ids,
            ),
        );

        return [
            new BodyPageFlowType(
                new RequestStack(),
                Validation::createValidator(),
                new IdentityTranslator(),
            ),
            new PageStepType($labels),
            new ContactStepType(),
            new ImagesStepType(),
            new SocialLinksType(),
            new LocalisedTextType(),
        ];
    }

    /**
     * @param array<string, mixed> $options
     */
    private function flow(
        array $options = [],
        ?BodyPageData $data = null,
    ): FormFlowInterface {
        $flow = $this->factory->create(
            BodyPageFlowType::class,
            $data ?? new BodyPageData(),
            $options,
        );
        assert($flow instanceof FormFlowInterface);

        return $flow;
    }

    private function revisionWithLabels(): BodyInformationRevision
    {
        $label = new BodyLabel();
        $label->name = new DecisionLocalisedText(
            'Fun',
            'Fun',
        );
        new ReflectionProperty(
            BodyLabel::class,
            'id',
        )->setValue(
            $label,
            7,
        );

        $revision = new BodyInformationRevision();
        $revision->addLabel($label);

        return $revision;
    }
}
