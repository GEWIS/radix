<?php

declare(strict_types=1);

namespace App\Service\User;

use App\Entity\User\Enums\ExternalAppSignature;
use App\Entity\User\Enums\SecurityEventType;
use App\Entity\User\ExternalApp;
use App\Entity\User\ExternalAppAuthentication;
use App\Entity\User\User;
use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use IgorPhp\IgorBundle\Attribute\WorkerSafe;
use Jose\Component\Core\JWK;
use Jose\Component\Core\JWKSet;
use Jose\Component\KeyManagement\JWKFactoryInterface;
use Jose\Component\Signature\JWSBuilderInterface;
use Jose\Component\Signature\Serializer\CompactSerializer;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

use function array_map;
use function bin2hex;
use function json_encode;
use function random_bytes;
use function sprintf;
use function strval;

use const JSON_THROW_ON_ERROR;

class ExternalAppService
{
    public function __construct(
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private readonly EntityManagerInterface $entityManager,
        private readonly JWSBuilderInterface $jwsBuilder,
        private readonly JWKFactoryInterface $jwkFactory,
        private readonly JWKSet $signingKeySet,
        private readonly SecurityEventLogger $securityEvents,
    ) {
    }

    /**
     * Mint a short-lived signed token for the external application and return the callback URL the browser should
     * navigate to. Also records the authentication, which drives the reminder and the member's security overview.
     */
    public function callbackWithToken(
        ExternalApp $app,
        User $user,
        ?string $nonce = null,
    ): string {
        $member = $user->member;
        $issuedAt = new DateTimeImmutable();

        // A nonce supplied by the application is echoed back so it can bind the token to its request.
        $claims = [
            'iss' => 'https://gewis.nl/',
            'exp' => $issuedAt->modify('+5 minutes')->getTimestamp(),
            'iat' => $issuedAt->getTimestamp(),
            'nonce' => $nonce ?? bin2hex(random_bytes(16)),
        ];

        // The standard `sub` subject claim always identifies the member; the opt-in `lidnr` claim is deprecated and
        // will be removed before the end of 2026.
        $claims['sub'] = strval($member->lidnr);

        foreach ($app->getClaims() as $claim) {
            $claims[$claim->value] = $claim->getValue($member);
        }

        $this->logAuthentication(
            $app,
            $user,
        );

        $this->securityEvents->record(
            SecurityEventType::ExternalAppAuthorised,
            $user->getUserIdentifier(),
            'main',
            ['application' => $app->appId],
        );

        return $app->callback . $app->tokenDelivery->separator() . $this->sign(
            $app,
            $claims,
        );
    }

    /**
     * Write a registration, whether it is new or an edit to one that already exists: persisting something the entity
     * manager is already tracking does nothing, so the two cases do not need to be told apart here.
     */
    public function save(ExternalApp $app): void
    {
        $this->entityManager->persist($app);
        $this->entityManager->flush();
    }

    /**
     * The public keys external applications fetch from the JWKS endpoint to verify a modern token. Only the public part
     * of each association key is exposed; the shared secrets are never part of this set.
     */
    public function publicKeySet(): JWKSet
    {
        return new JWKSet(array_map(
            static fn (JWK $key): JWK => $key->toPublic(),
            $this->signingKeySet->all(),
        ));
    }

    /**
     * @param array<string, bool|int|string|null> $claims
     */
    #[WorkerSafe(
        reason: 'The JWS builder is immutable: withPayload() and addSignature() return modified copies.',
    )]
    private function sign(
        ExternalApp $app,
        array $claims,
    ): string {
        $signature = $app->signature;

        if ($signature->usesSharedSecret()) {
            $key = $this->jwkFactory->fromSecret($app->secret ?? '');
            $header = ['alg' => $signature->value];
        } else {
            $key = $this->signingKey($signature);
            $header = [
                'alg' => $signature->value,
                'kid' => $key->get('kid'),
            ];
        }

        $jws = $this->jwsBuilder
            ->withPayload(json_encode($claims, JSON_THROW_ON_ERROR))
            ->addSignature(
                $key,
                $header,
            )
            ->build();

        return new CompactSerializer()->serialize(
            $jws,
            0,
        );
    }

    /**
     * Pick the association key that signs the given algorithm. Every key names the single algorithm it is for, so the
     * match is on `alg`: the library refuses a key whose `alg` is not the one being signed with, which is why PS512
     * and RS512 have an RSA key each rather than sharing one.
     */
    private function signingKey(ExternalAppSignature $signature): JWK
    {
        if ($signature->usesSharedSecret()) {
            throw new RuntimeException(sprintf(
                'Signature "%s" does not sign with an association key.',
                $signature->value,
            ));
        }

        foreach ($this->signingKeySet->all() as $key) {
            if (
                !$key->has('alg')
                || $signature->value !== $key->get('alg')
            ) {
                continue;
            }

            return $key;
        }

        throw new RuntimeException(sprintf(
            'The external application key set has no key for signing algorithm "%s".',
            $signature->value,
        ));
    }

    private function logAuthentication(
        ExternalApp $app,
        User $user,
    ): void {
        $authentication = new ExternalAppAuthentication();
        $authentication->user = $user;
        $authentication->externalApp = $app;
        $authentication->time = new DateTimeImmutable();

        $this->entityManager->persist($authentication);
        $this->entityManager->flush();
    }
}
