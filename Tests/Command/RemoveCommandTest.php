<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Command;

use Dukecity\CommandSchedulerBundle\Command\RemoveCommand;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Tester\CommandCompletionTester;
use Symfony\Component\DependencyInjection\ContainerInterface;
// use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Class RemoveCommandTest.
 */
class RemoveCommandTest extends AbstractCommandTestCase
{
    use TypedTestHelpers;

    /**
     * Test scheduler:remove with given command name.
     */
    public function testRemove(): void
    {
        // DataFixtures create 4 records
        $this->loadScheduledCommandFixtures();

        // remove a command that does not exist
        $output = $this->executeCommand(RemoveCommand::class, ['name' => 'abc'], [], 1)->getDisplay();
        $this->assertStringContainsString('Could not', $output);

        // empty command-name
        $output = $this->executeCommand(RemoveCommand::class, ['name' => ''], [], 1)->getDisplay();
        $this->assertStringContainsString('Could not', $output);

        // Remove command
        $output = $this->executeCommand(RemoveCommand::class, ['name' => 'CommandTestTwo'])->getDisplay();
        $this->assertStringContainsString('successfully', $output);

        // Not in DB anymore
        $this->assertNull($this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => 'CommandTestTwo']));

        // Fails now
        $output = $this->executeCommand(RemoveCommand::class, ['name' => 'CommandTestTwo'], [], 1)->getDisplay();
        $this->assertStringContainsString('Could not', $output);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<string>         $expectedSuggestions
     *
     * @throws \Exception
     */
    #[DataProvider('provideCompletionSuggestions')]
    public function testComplete(array $input, array $expectedSuggestions): void
    {
        // the suggestions are the stored commands: don't depend on what an earlier test left in the database
        $this->loadScheduledCommandFixtures();

        $cmd = self::service(RemoveCommand::class);
        $cmd->setApplication(new Application('Test'));
        $tester = new CommandCompletionTester($cmd);

        $suggestions = $tester->complete($input);

        $this->assertSame($expectedSuggestions, $suggestions);
    }

    public static function provideCompletionSuggestions(): \Generator
    {
        yield 'name' => [
            ['CommandTestT'],
            ['CommandTestOne', 'CommandTestTwo', 'CommandTestFour', 'CommandTestFive', 'CommandTestThree'],
        ];
    }

    /**
     * @return MockObject&KernelInterface
     */ /*
    private function getKernel(): KernelInterface
    {
        $container = $this->createMock(ContainerInterface::class);

        $kernel = $this->createMock(KernelInterface::class);
        $kernel
            ->method('getContainer')
            ->willReturn($container);

        $kernel
            ->expects($this->once())
            ->method('getBundles')
            ->willReturn([]);

        return $kernel;
    }*/

    /**
     * Without the name argument, the command asks for it.
     */
    public function testRemoveInteractive(): void
    {
        $this->loadScheduledCommandFixtures();

        $output = $this->executeCommand(RemoveCommand::class, [], ['CommandTestTwo'])->getDisplay();

        $this->assertStringContainsString('Delete Scheduled Command Interactive Wizard', $output);
        $this->assertStringContainsString('Name of Scheduled Command', $output);

        $this->em->clear();
        $this->assertNull($this->em->getRepository(ScheduledCommand::class)->findOneBy(['name' => 'CommandTestTwo']));
    }
}
