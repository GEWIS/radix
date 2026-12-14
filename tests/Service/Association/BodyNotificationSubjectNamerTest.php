<?php

declare(strict_types=1);

namespace App\Tests\Service\Association;

use App\Entity\Application\Enums\NotificationType;
use App\Entity\Association\Body;
use App\Entity\Association\BodyInformation;
use App\Entity\Association\BodyInformationRevision;
use App\Repository\Association\BodyInformationRevisionRepository;
use App\Service\Association\BodyNotificationSubjectNamer;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * A page awaiting review is named after the body that wrote it, which is what the board recognises it as; the page
 * itself has no name.
 */
final class BodyNotificationSubjectNamerTest extends TestCase
{
    public function testItOnlyHandlesBodyPageRevisions(): void
    {
        $namer = new BodyNotificationSubjectNamer(self::createStub(BodyInformationRevisionRepository::class));

        self::assertTrue($namer->supports(NotificationType::BodyInformationRevisionAwaitingReview));
        self::assertFalse($namer->supports(NotificationType::CompanyRevisionAwaitingReview));
        self::assertFalse($namer->supports(NotificationType::ActivityAwaitingReview));
    }

    public function testItNamesEachRevisionByTheBodysAbbreviation(): void
    {
        $revision = $this->revision(
            7,
            'BAC',
        );

        $repository = $this->createMock(BodyInformationRevisionRepository::class);
        $repository->expects(self::once())
            ->method('findBy')
            ->with(['id' => [7]])
            ->willReturn([$revision]);

        $names = new BodyNotificationSubjectNamer($repository)->namesFor(
            NotificationType::BodyInformationRevisionAwaitingReview,
            [7],
        );

        self::assertSame(
            [
                7 => [
                    'en' => 'BAC',
                    'nl' => 'BAC',
                ],
            ],
            $names,
        );
    }

    /**
     * A revision that was never persisted has no subject to name, so it must not produce an entry keyed on null.
     */
    public function testARevisionWithoutAnIdentifierIsSkipped(): void
    {
        $repository = self::createStub(BodyInformationRevisionRepository::class);
        $repository->method('findBy')->willReturn([
            $this->revision(
                null,
                'KEUR',
            ),
        ]);

        self::assertSame(
            [],
            new BodyNotificationSubjectNamer($repository)->namesFor(
                NotificationType::BodyInformationRevisionAwaitingReview,
                [1],
            ),
        );
    }

    private function revision(
        ?int $id,
        string $abbr,
    ): BodyInformationRevision {
        $body = new Body();
        $body->abbr = $abbr;

        $information = new BodyInformation();
        $information->body = $body;

        $revision = new BodyInformationRevision();
        $revision->bodyInformation = $information;

        if (null !== $id) {
            new ReflectionProperty(
                BodyInformationRevision::class,
                'id',
            )->setValue(
                $revision,
                $id,
            );
        }

        return $revision;
    }
}
