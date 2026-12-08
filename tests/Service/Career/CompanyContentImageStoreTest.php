<?php

declare(strict_types=1);

namespace App\Tests\Service\Career;

use App\Entity\Application\Enums\ImageVariant;
use App\Entity\Career\CareerLocalisedText;
use App\Service\Application\FileStorage;
use App\Service\Application\ImageManagerProvider;
use App\Service\Application\VariantGenerator;
use App\Service\Career\CompanyContentImageStore;
use DateTimeImmutable;
use League\Flysystem\Filesystem;
use League\Flysystem\InMemory\InMemoryFilesystemAdapter;
use Override;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

use function base64_decode;
use function dirname;
use function end;
use function explode;
use function file_put_contents;
use function strval;
use function sys_get_temp_dir;
use function tempnam;
use function unlink;

final class CompanyContentImageStoreTest extends TestCase
{
    private const string PNG_BASE64 =
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAAC0lEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private const string RUN = 'a1b2c3d4e5f60718';

    /** @var list<string> */
    private array $tempFiles = [];

    #[Override]
    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }

        $this->tempFiles = [];
    }

    public function testAnUploadIsFiledUnderTheCompanyItWasMadeFor(): void
    {
        [
            $store,
            $storage,
        ] = $this->store();

        $stored = $store->store(
            $this->png(),
            $this->scopeOf(
                $store,
                12,
            ),
        );

        self::assertStringStartsWith(
            'career/12/content/',
            $stored->path,
        );
        self::assertTrue($storage->exists($stored->path));
    }

    public function testAnUploadWithoutACompanyWaitsUnderTheRunOfTheFlow(): void
    {
        [
            $store,
        ] = $this->store();

        $scope = $store->scope(
            null,
            self::RUN,
        );
        self::assertSame(
            'pending/' . self::RUN,
            $scope,
        );

        $stored = $store->store(
            $this->png(),
            $scope,
        );

        self::assertStringStartsWith(
            'career/pending/' . self::RUN . '/content/',
            $stored->path,
        );
    }

    public function testAnythingElseHasNoScopeAtAll(): void
    {
        [
            $store,
        ] = $this->store();

        self::assertNull($store->scope(
            null,
            null,
        ));
        self::assertNull($store->scope(
            null,
            '../../etc',
        ));
        self::assertNull($store->scope(
            null,
            'testing',
        ));
    }

    public function testClaimingMovesThePendingUploadsAndPointsTheDescriptionAtThem(): void
    {
        [
            $store,
            $storage,
        ] = $this->store();

        $pending = $store->store(
            $this->png(),
            (string) $store->scope(
                null,
                self::RUN,
            ),
        )->path;

        $description = new CareerLocalisedText();
        $description->updateValues(
            '<p>![The office](/img/w1280/' . $pending . ')</p>',
            null,
        );

        self::assertTrue($store->claim(
            7,
            self::RUN,
            $description,
        ));

        $moved = 'career/7/content/' . $this->fileName($pending);
        self::assertTrue($storage->exists($moved));
        self::assertFalse($storage->exists($pending));
        self::assertSame(
            '<p>![The office](/img/w1280/' . $moved . ')</p>',
            $description->getValueEN(),
        );
        self::assertNull($description->getValueNL());
    }

    public function testClaimingAnEmptyRunChangesNothing(): void
    {
        [
            $store,
        ] = $this->store();

        $description = new CareerLocalisedText();
        $description->updateValues(
            '<p>Hello</p>',
            null,
        );

        self::assertFalse($store->claim(
            7,
            self::RUN,
            $description,
        ));
        self::assertSame(
            '<p>Hello</p>',
            $description->getValueEN(),
        );
    }

    public function testAnImageIsUnfinishedUntilTheRendererReportsBack(): void
    {
        [
            $store,
        ] = $this->store();

        $scope = $this->scopeOf(
            $store,
            2,
        );
        $path = $store->store(
            $this->png(),
            $scope,
        )->path;

        self::assertTrue($store->isPending($path));
        self::assertFalse($store->list($scope)[0]->ready);

        $store->settle($path);

        self::assertFalse($store->isPending($path));
        self::assertTrue($store->list($scope)[0]->ready);
    }

    public function testRemovingAnImageTakesItsRenditionsWithIt(): void
    {
        [
            $store,
            $storage,
            $generator,
        ] = $this->store();

        $scope = $this->scopeOf(
            $store,
            3,
        );
        // A real image: variant generation decodes the file, and GD refuses the 1x1 PNG the other tests store.
        $path = $store->store(
            $this->fixture(),
            $scope,
        )->path;

        $generator->generateVariant(
            $path,
            ImageVariant::W320,
            85,
            false,
        );
        $cached = $generator->cachePath(
            $path,
            ImageVariant::W320,
        );
        self::assertTrue($storage->exists($cached));

        self::assertTrue($store->remove(
            $scope,
            $path,
        ));
        self::assertFalse($storage->exists($path));
        self::assertFalse($storage->exists($cached));
    }

    public function testTheTopicNamesTheScopeAndNothingWider(): void
    {
        [
            $store,
        ] = $this->store();

        self::assertSame(
            'career/content-images/12',
            $store->topic($this->scopeOf(
                $store,
                12,
            )),
        );
        self::assertSame(
            'career/content-images/pending/' . self::RUN,
            $store->topic(strval($store->scope(
                null,
                self::RUN,
            ))),
        );
    }

    public function testAnImageOfAnotherCompanyIsLeftAlone(): void
    {
        [
            $store,
            $storage,
        ] = $this->store();

        $path = $store->store(
            $this->png(),
            $this->scopeOf(
                $store,
                3,
            ),
        )->path;

        self::assertFalse($store->remove(
            $this->scopeOf(
                $store,
                4,
            ),
            $path,
        ));
        self::assertFalse($store->remove(
            $this->scopeOf(
                $store,
                4,
            ),
            'career/4/../3/content/' . $this->fileName($path),
        ));
        self::assertTrue($storage->exists($path));
    }

    public function testWhatAnUnfinishedCompanyLeftBehindIsPrunedOnceItIsOldEnough(): void
    {
        [
            $store,
            $storage,
        ] = $this->store();

        $path = $store->store(
            $this->png(),
            (string) $store->scope(
                null,
                self::RUN,
            ),
        )->path;

        self::assertSame(
            0,
            $store->prune(new DateTimeImmutable('-1 day')),
        );
        self::assertTrue($storage->exists($path));

        self::assertSame(
            1,
            $store->prune(new DateTimeImmutable('+1 day')),
        );
        self::assertFalse($storage->exists($path));
    }

    /**
     * @return array{CompanyContentImageStore, FileStorage, VariantGenerator}
     */
    private function store(): array
    {
        $storage = new FileStorage(new Filesystem(new InMemoryFilesystemAdapter()));
        $generator = new VariantGenerator(
            $storage,
            new ImageManagerProvider(),
        );

        $messageBus = self::createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(
            static fn (object $message): Envelope => new Envelope($message),
        );

        return [
            new CompanyContentImageStore(
                $storage,
                $generator,
                $messageBus,
                new ArrayAdapter(),
            ),
            $storage,
            $generator,
        ];
    }

    private function scopeOf(
        CompanyContentImageStore $store,
        int $id,
    ): string {
        return (string) $store->scope(
            $id,
            null,
        );
    }

    private function fileName(
        string $path,
    ): string {
        $segments = explode(
            '/',
            $path,
        );

        return (string) end($segments);
    }

    private function fixture(): string
    {
        return dirname(
            __DIR__,
            3,
        ) . '/tests/Resources/images/gala-dinner-1.jpg';
    }

    private function png(): string
    {
        $path = tempnam(
            sys_get_temp_dir(),
            'radix-company-image',
        );
        self::assertIsString($path);

        file_put_contents(
            $path,
            $this->pngBytes(),
        );
        $this->tempFiles[] = $path;

        return $path;
    }

    private function pngBytes(): string
    {
        $bytes = base64_decode(
            self::PNG_BASE64,
            true,
        );
        self::assertIsString($bytes);

        return $bytes;
    }
}
