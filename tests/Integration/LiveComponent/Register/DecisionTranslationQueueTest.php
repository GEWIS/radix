<?php

declare(strict_types=1);

namespace App\Tests\Integration\LiveComponent\Register;

use App\Service\Register\DecisionTranslationFormFactory;
use App\Service\Register\Meeting;
use App\Tests\Support\RegisterBuilder;
use App\Twig\Components\Register\DecisionTranslationQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class DecisionTranslationQueueTest extends KernelTestCase
{
    private Meeting $meetingService;

    protected function setUp(): void
    {
        self::bootKernel();

        $this->meetingService = self::getContainer()->get(Meeting::class);
        $this->pushRequest();
    }

    public function testTheDefaultPageSizeMatchesTheTranslationPageDefault(): void
    {
        $component = $this->component();

        self::assertSame(
            25,
            $component->pageSize,
        );
    }

    public function testAGotoPageServesTheRequestedSliceWithFormActionsForThatPage(): void
    {
        $this->addUntranslatedDecisions(30);
        $component = $this->component();
        $component->pageSize = 10;

        $first = $component->getRows();
        self::assertCount(
            10,
            $first,
        );
        self::assertGreaterThan(
            10,
            $component->getTotalCount(),
        );

        $component->gotoPage(2);

        self::assertSame(
            2,
            $component->page,
        );
        self::assertCount(
            10,
            $component->getRows(),
        );
        $action = $component->getRows()[0]->form->vars['action'];
        self::assertIsString($action);
        self::assertStringContainsString(
            'page=2',
            $action,
        );
        self::assertStringContainsString(
            'pageSize=10',
            $action,
        );
    }

    public function testAPageBeyondTheLastOneStopsAtTheLastOne(): void
    {
        $this->addUntranslatedDecisions(30);
        $component = $this->component();
        $component->pageSize = 10;

        $component->gotoPage(999);

        self::assertSame(
            $component->getTotalPages(),
            $component->page,
        );
        self::assertNotEmpty($component->getRows());
    }

    public function testAnUnsupportedPageSizeFallsBackToTheSmallestOfferedSize(): void
    {
        $component = $this->component();
        $component->pageSize = 7;

        $component->onPageSizeUpdated();

        self::assertSame(
            10,
            $component->pageSize,
        );
        self::assertSame(
            1,
            $component->page,
        );
    }

    private function component(): DecisionTranslationQueue
    {
        return new DecisionTranslationQueue(
            $this->meetingService,
            self::getContainer()->get(DecisionTranslationFormFactory::class),
            self::getContainer()->get(UrlGeneratorInterface::class),
        );
    }

    private function addUntranslatedDecisions(int $count): void
    {
        $entityManager = self::getContainer()->get(EntityManagerInterface::class);
        $builder = new RegisterBuilder($entityManager);
        $meeting = $builder->meeting();

        for ($i = 0; $i < $count; $i++) {
            $builder->decideFreely(
                $meeting,
                'Untranslated decision ' . $i,
            );
        }
    }

    private function pushRequest(): void
    {
        $session = self::getContainer()->get('session.factory')->createSession();
        self::assertInstanceOf(
            FlashBagAwareSessionInterface::class,
            $session,
        );
        $request = new Request();
        $request->setLocale('en');
        $request->setSession($session);
        self::getContainer()->get('request_stack')->push($request);
    }
}
