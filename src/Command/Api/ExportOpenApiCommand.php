<?php

declare(strict_types=1);

namespace App\Command\Api;

use ApiPlatform\OpenApi\Factory\OpenApiFactoryInterface;
use App\State\Api\ApiVersion;
use App\State\Api\ApiVersionRegistry;
use Override;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Component\Yaml\Yaml;

use function count;
use function sprintf;

#[AsCommand(
    name: 'app:api:openapi:export',
    description: 'Export one OpenAPI document per supported API contract version.',
)]
final class ExportOpenApiCommand extends Command
{
    public function __construct(
        private readonly OpenApiFactoryInterface $openApiFactory,
        #[Autowire(service: 'api_platform.openapi.normalizer')]
        private readonly NormalizerInterface $normalizer,
        private readonly ApiVersionRegistry $versions,
        #[Autowire(param: 'kernel.project_dir')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    #[Override]
    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $io = new SymfonyStyle(
            $input,
            $output,
        );
        $filesystem = new Filesystem();
        $directory = $this->projectDir . '/openapi';
        $filesystem->mkdir($directory);

        foreach ($this->versions->all() as $version) {
            $data = $this->normalizer->normalize(
                $this->openApiFactory->__invoke([
                    ApiVersion::OPENAPI_VERSION_CONTEXT => $version->wire,
                    'spec_version' => '3.1.0',
                ]),
                'json',
                ['spec_version' => '3.1.0'],
            );
            $yaml = Yaml::dump(
                $data,
                10,
                2,
                Yaml::DUMP_OBJECT_AS_MAP
                    | Yaml::DUMP_EMPTY_ARRAY_AS_SEQUENCE
                    | Yaml::DUMP_MULTI_LINE_LITERAL_BLOCK
                    | Yaml::DUMP_NUMERIC_KEY_AS_STRING,
            );

            $filesystem->dumpFile(
                $directory . '/' . $version->wire . '.yaml',
                $yaml,
            );

            if ($version->wire !== $this->versions->current()->wire) {
                continue;
            }

            $filesystem->dumpFile(
                $this->projectDir . '/openapi.yaml',
                $yaml,
            );
        }

        $io->success(
            sprintf(
                'Exported %d OpenAPI document(s).',
                count($this->versions->all()),
            ),
        );

        return Command::SUCCESS;
    }
}
