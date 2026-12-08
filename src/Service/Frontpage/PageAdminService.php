<?php

declare(strict_types=1);

namespace App\Service\Frontpage;

use App\Entity\Frontpage\Page;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Writing and removing a custom page.
 *
 * Every save goes through the sanitizer here rather than in the form, so a page written through the visual editor, a
 * page pasted into a textarea and a page put together by anything else all reach the database having been through the
 * same check. What is stored is the sanitized content and nothing else.
 */
final readonly class PageAdminService
{
    public function __construct(
        private PageContentSanitizer $sanitizer,
        private PageImageStore $pageImageStore,
        #[Autowire(service: 'doctrine.orm.application_entity_manager')]
        private EntityManagerInterface $entityManager,
    ) {
    }

    /** The images of a page being created can only be filed under it once it exists, hence after the first flush. */
    public function save(
        Page $page,
        ?string $flowRun = null,
    ): void {
        $content = $page->content;
        $content->updateValues(
            $this->sanitizer->sanitize($content->getValueEN()),
            $this->sanitizer->sanitize($content->getValueNL()),
        );

        $page->touch();
        $this->entityManager->persist($page);
        $this->entityManager->flush();

        if (null === $flowRun) {
            return;
        }

        if (
            !$this->pageImageStore->claim(
                $page->id,
                $flowRun,
                $content,
            )
        ) {
            return;
        }

        $this->entityManager->flush();
    }

    public function delete(Page $page): void
    {
        $scope = $this->pageImageStore->scope(
            $page->id,
            null,
        );

        $this->entityManager->remove($page);
        $this->entityManager->flush();

        if (null === $scope) {
            return;
        }

        $this->pageImageStore->removeAll($scope);
    }
}
