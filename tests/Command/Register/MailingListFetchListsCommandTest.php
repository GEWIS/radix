<?php

declare(strict_types=1);

namespace App\Tests\Command\Register;

use App\Command\Register\MailingListFetchListsCommand;
use App\Service\Register\ListmonkService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * The command refreshes the register from Listmonk. A fetch that missed the server would
 * leave the register holding bindings the server does not know.
 */
#[CoversClass(MailingListFetchListsCommand::class)]
final class MailingListFetchListsCommandTest extends TestCase
{
    public function testFetchesFromListmonk(): void
    {
        $listmonk = $this->createMock(ListmonkService::class);
        $listmonk->expects(self::once())->method('fetchMailingLists');

        $tester = new CommandTester(new MailingListFetchListsCommand($listmonk));

        self::assertSame(
            Command::SUCCESS,
            $tester->execute([]),
        );
        self::assertStringContainsString(
            'Fetching mailing lists from listmonk:',
            $tester->getDisplay(),
        );
    }
}
