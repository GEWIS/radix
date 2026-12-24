<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\User;

use App\Entity\User\Enums\SecurityEventType;
use App\Entity\User\SecurityLog;
use App\Repository\User\SecurityLogRepository;
use App\Service\User\SecurityEventLogger;
use App\Tests\Integration\DatabaseTestCase;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Request;

final class SecurityEventLoggerTest extends DatabaseTestCase
{
    private const string USER = '8000';

    private const string FIREWALL = 'main';

    private const string ADDRESS = '192.0.2.10';

    private const string FIREFOX = 'Mozilla/5.0 (X11; Linux x86_64; rv:143.0) Gecko/20100101 Firefox/143.0';

    public function testAnEventIsRecordedWithWhereItCameFrom(): void
    {
        $this->logger()->record(
            SecurityEventType::SudoGranted,
            self::USER,
            self::FIREWALL,
            ['mfa' => true],
            $this->request(),
        );

        $entries = $this->repository()->findAllByUser(self::USER);

        self::assertCount(
            1,
            $entries,
        );
        self::assertSame(
            SecurityEventType::SudoGranted,
            $entries[0]->event,
        );
        self::assertSame(
            self::ADDRESS,
            $entries[0]->ipAddress,
        );
        self::assertSame(
            'Firefox 143',
            $entries[0]->browser,
        );
        self::assertSame(
            ['mfa' => true],
            $entries[0]->detail,
        );
        self::assertNotNull($entries[0]->requestId);
    }

    /**
     * The reason the row is written around the ORM. Recording happens halfway through the caller's work, and a
     * `flush()` here would write out whatever else that work had part-built.
     */
    public function testRecordingDoesNotWriteOutTheCallersPendingWork(): void
    {
        $pending = new SecurityLog();
        $pending->occurredAt = new DateTimeImmutable();
        $pending->event = SecurityEventType::SignInSucceeded;
        $pending->userIdentifier = 'unflushed-user';
        $pending->detail = [];

        $this->entityManager->persist($pending);

        $this->logger()->record(
            SecurityEventType::SignInSucceeded,
            self::USER,
            self::FIREWALL,
            [],
            $this->request(),
        );

        // Queried on the connection rather than through the ORM, so the unit of work has no chance to write itself out
        // while the query runs.
        $written = $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM SecurityLog WHERE userIdentifier = ?',
            ['unflushed-user'],
        );

        self::assertSame(
            0,
            (int) $written,
        );

        // The event itself was recorded, which is the other half of the claim.
        self::assertCount(
            1,
            $this->repository()->findAllByUser(self::USER),
        );
    }

    /**
     * An administrator acting on somebody else's account is named as the actor; the row still belongs to the member
     * it was done to.
     */
    public function testAnEventWithoutAnActorNamesNobody(): void
    {
        $this->logger()->record(
            SecurityEventType::SignedOut,
            self::USER,
            self::FIREWALL,
            [],
            $this->request(),
        );

        $entries = $this->repository()->findAllByUser(self::USER);

        self::assertNull($entries[0]->actorIdentifier);
    }

    private function logger(): SecurityEventLogger
    {
        $logger = self::getContainer()->get(SecurityEventLogger::class);
        self::assertInstanceOf(
            SecurityEventLogger::class,
            $logger,
        );

        return $logger;
    }

    private function repository(): SecurityLogRepository
    {
        $repository = self::getContainer()->get(SecurityLogRepository::class);
        self::assertInstanceOf(
            SecurityLogRepository::class,
            $repository,
        );

        return $repository;
    }

    private function request(): Request
    {
        $request = new Request();
        $request->server->set(
            'REMOTE_ADDR',
            self::ADDRESS,
        );
        $request->headers->set(
            'User-Agent',
            self::FIREFOX,
        );

        return $request;
    }
}
