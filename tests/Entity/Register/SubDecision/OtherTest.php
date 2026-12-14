<?php

declare(strict_types=1);

namespace App\Tests\Entity\Register\SubDecision;

use App\Entity\Application\Enums\Languages;
use App\Entity\Register\SubDecision\Other;
use App\Tests\Support\BuildsDecisions;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Other::class)]
class OtherTest extends TestCase
{
    use BuildsDecisions;

    public function testReadsInTheLanguageItWasWrittenIn(): void
    {
        $other = $this->other(
            $this->decision(),
            'Er wordt een taart gekocht.',
            1,
            'A cake is bought.',
        );

        self::assertSame(
            'Er wordt een taart gekocht.',
            $other->getTranslatedContent(
                $this->translator(),
                Languages::Dutch,
            ),
        );
        self::assertSame(
            'A cake is bought.',
            $other->getTranslatedContent(
                $this->translator(),
                Languages::English,
            ),
        );
    }

    public function testApologisesUntilItHasBeenTranslated(): void
    {
        $other = $this->other(
            $this->decision(),
            'Er wordt een taart gekocht.',
        );

        self::assertNull($other->contentEN);
        self::assertSame(
            'Er wordt een taart gekocht.',
            $other->getTranslatedContent(
                $this->translator(),
                Languages::Dutch,
            ),
        );
        self::assertSame(
            'If you are reading this, the secretary has not done their job.',
            $other->getTranslatedContent(
                $this->translator(),
                Languages::English,
            ),
        );
    }

    public function testKeepsWhatWasDecidedWhenItIsTranslated(): void
    {
        $other = $this->other(
            $this->decision(),
            'Er wordt een taart gekocht.',
        );
        $other->contentEN = 'A cake is bought.';

        self::assertSame(
            'Er wordt een taart gekocht.',
            $other->contentNL,
        );
        self::assertSame(
            'A cake is bought.',
            $other->getTranslatedContent(
                $this->translator(),
                Languages::English,
            ),
        );
    }
}
