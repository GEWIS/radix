<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Scim;

use App\Service\Scim\ScimClientInterface;
use App\Tests\MessageHandler\Scim\FakeScimClient;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Kernel and browser tests must never reach an identity provider: the test container binds the
 * in-memory stand-in through the interface every sync service depends on.
 */
final class ScimClientWiringTest extends KernelTestCase
{
    public function testKernelTestsUseTheInMemoryScimClient(): void
    {
        self::bootKernel();

        self::assertInstanceOf(
            FakeScimClient::class,
            self::getContainer()->get(ScimClientInterface::class),
        );
    }
}
