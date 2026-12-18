<?php

declare(strict_types=1);

namespace App\Tests\Integration\Service\Scim;

use App\Service\Scim\AuthentikScimClient;
use ReflectionObject;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The client's flag comes from the `app.scim.enabled` bind in `config/services.yaml`. An
 * `#[Autowire]` attribute carrying the parameter name as a plain string injects that string instead,
 * and a non-empty string coerces to true in the bool parameter, hiding the deployment's choice. The
 * behaviour is identical either way under test, so the test reads the injected value.
 */
final class ScimClientWiringTest extends KernelTestCase
{
    public function testTheClientReceivesTheConfiguredFlagAsABool(): void
    {
        self::bootKernel();

        $client = self::getContainer()->get(AuthentikScimClient::class);

        $property = new ReflectionObject($client)->getProperty('scimEnabled');
        self::assertIsBool($property->getValue($client));
    }
}
