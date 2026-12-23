<?php

/** @noinspection PhpUnhandledExceptionInspection */

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use Dukecity\CommandSchedulerBundle\Tests\TypedTestHelpers;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\CommandLoader\CommandLoaderInterface;
use Symfony\Component\Console\Exception\CommandNotFoundException;

/**
 * The allow / deny rules themselves are tested in CommandPolicyTest.
 */
class CommandParserTest extends WebTestCase
{
    use TypedTestHelpers;

    private CommandParser $commandParser;
    private CommandLoaderInterface $commandLoader;

    public function setUp(): void
    {
        self::createClient();

        // the bundle service, configured in config_test.yml
        $this->commandParser = self::service(CommandParser::class);
        $this->commandLoader = self::service(CommandLoaderInterface::class, 'console.command_loader');
    }

    /**
     * A parser of the application commands with another policy.
     */
    private function parser(CommandPolicy $policy): CommandParser
    {
        return new CommandParser($this->commandLoader, $policy);
    }

    public function testGetCommandDetails(): void
    {
        // Single parameter
        $commandDetails = $this->commandParser->getCommandDetails(['about']);

        $this->assertArrayHasKey('about', $commandDetails);
        $this->assertSame('about', $commandDetails['about']['name']);

        // Multiple parameters
        $commandDetails = $this->commandParser->getCommandDetails(
            ['about', 'cache:warmup', 'cache:clear']
        );

        $this->assertArrayHasKey('about', $commandDetails);
        $this->assertSame('about', $commandDetails['about']['name']);

        $command = $commandDetails['about'];
        $this->assertArrayHasKey('usage', $command);
        $this->assertArrayHasKey('description', $command);
        $this->assertArrayHasKey('definition', $command);
    }

    public function testGetCommandDetailsFailed(): void
    {
        $this->expectException(CommandNotFoundException::class);
        $this->commandParser->getCommandDetails(['abc:install']);

        $this->expectException(CommandNotFoundException::class);
        $this->commandParser->getCommandDetails([]);
    }

    /**
     * Check if we get the command-list correct (Default config in config_test.yml).
     */
    public function testGetCommands(): void
    {
        $commands = $this->commandParser->getCommands();

        $this->assertArrayHasKey('about', $commands);
        $this->assertSame('cache:warmup', $commands['cache']['cache:warmup']);
    }

    /**
     * Check if we get the command-list correct (Default config in config_test.yml).
     */
    public function testGetAllowedCommands(): void
    {
        $commands = $this->commandParser->getAllowedCommandDetails();

        $this->assertArrayHasKey('about', $commands);
        $this->assertSame('about', $commands['about']['name']);

        $this->assertArrayHasKey('cache:warmup', $commands);
        $this->assertArrayHasKey('cache:clear', $commands);
    }

    public function testParserUsesTheConfiguredPolicy(): void
    {
        // config_test.yml: excluded_command_namespaces "scheduler", excluded_commands "lint:yaml"
        $this->assertFalse($this->commandParser->isCommandAllowed('scheduler:list'));
        $this->assertFalse($this->commandParser->isCommandAllowed('lint:yaml'));
        $this->assertTrue($this->commandParser->isCommandAllowed('lint:twig'));
        $this->assertFalse($this->commandParser->getPolicy()->isCommandAllowed('lint:yaml'));
    }

    public function testBlacklistingGetCommands(): void
    {
        $commands = $this->parser(new CommandPolicy(excludedNamespaces: ['debug', 'doctrine']))->getCommands();

        $this->assertArrayHasKey('cache', $commands);
        $this->assertArrayNotHasKey('debug', $commands);
        $this->assertSame('cache:clear', $commands['cache']['cache:clear']);
    }

    public function testWhitelistingGetCommands(): void
    {
        $commands = $this->parser(new CommandPolicy(includedNamespaces: ['cache', 'debug']))->getCommands();

        $this->assertEqualsCanonicalizing(['cache', 'debug'], array_keys($commands));
        $this->assertSame('debug:router', $commands['debug']['debug:router']);
        $this->assertSame('debug:event-dispatcher', $commands['debug']['debug:event-dispatcher']);
    }

    /**
     * Command details must respect excluded namespaces (explicit names and "all").
     */
    public function testBlacklistingGetCommandDetails(): void
    {
        $parser = $this->parser(new CommandPolicy(excludedNamespaces: ['debug']));

        $details = $parser->getCommandDetails(['about', 'debug:event-dispatcher']);
        $this->assertArrayHasKey('about', $details);
        $this->assertArrayNotHasKey('debug:event-dispatcher', $details);

        $allowed = $parser->getAllowedCommandDetails();
        $this->assertArrayHasKey('cache:clear', $allowed);
        $this->assertArrayNotHasKey('debug:event-dispatcher', $allowed);
    }

    /**
     * Command details must respect included namespaces (explicit names and "all").
     */
    public function testWhitelistingGetCommandDetails(): void
    {
        $parser = $this->parser(new CommandPolicy(includedNamespaces: ['cache']));

        $allowed = $parser->getAllowedCommandDetails();
        $this->assertArrayHasKey('cache:clear', $allowed);
        $this->assertArrayNotHasKey('about', $allowed);
        $this->assertArrayNotHasKey('debug:event-dispatcher', $allowed);

        $this->expectException(CommandNotFoundException::class);
        $parser->getCommandDetails(['debug:event-dispatcher']);
    }

    /**
     * Single commands can be hidden, alone or combined with namespace filters.
     */
    public function testExcludedCommands(): void
    {
        $parser = $this->parser(new CommandPolicy(excludedCommands: ['cache:clear', 'about']));

        $commands = $parser->getCommands();
        $this->assertArrayNotHasKey('about', $commands);
        $this->assertArrayNotHasKey('cache:clear', $commands['cache']);
        $this->assertArrayHasKey('cache:warmup', $commands['cache']);

        $details = $parser->getAllowedCommandDetails();
        $this->assertArrayNotHasKey('cache:clear', $details);
        $this->assertArrayHasKey('cache:warmup', $details);

        // combined with included namespaces
        $parser = $this->parser(new CommandPolicy(includedNamespaces: ['cache'], excludedCommands: ['cache:clear', 'about']));
        $commands = $parser->getCommands();
        $this->assertSame(['cache'], array_keys($commands));
        $this->assertArrayNotHasKey('cache:clear', $commands['cache']);

        $this->expectException(CommandNotFoundException::class);
        $parser->getCommandDetails(['cache:clear']);
    }

    public function testDangerousCommandsAreNotListed(): void
    {
        $commands = $this->parser(new CommandPolicy())->reduceNamespacedCommands($this->parser(new CommandPolicy())->getCommands());

        $this->assertArrayNotHasKey('doctrine:query:sql', $commands);
        $this->assertArrayNotHasKey('dbal:run-sql', $commands);
        $this->assertArrayNotHasKey('secrets:set', $commands);
        $this->assertArrayNotHasKey('error:dump', $commands);
        $this->assertArrayNotHasKey('session:clear', $commands);
        $this->assertArrayHasKey('cache:clear', $commands);
    }

    public function testIncludedCommandsAreListed(): void
    {
        $commands = $this->parser(new CommandPolicy(includedCommands: ['cache:pool:prune', 'about']))->getCommands();

        $this->assertSame(['cache' => ['cache:pool:prune' => 'cache:pool:prune'], 'about' => ['about' => 'about']], $commands);
    }

    public function testReduceCommandsWithoutNamespaces(): void
    {
        $this->assertSame(
            ['about' => 'about', 'cache:clear' => 'cache:clear'],
            $this->commandParser->reduceNamespacedCommands(['about' => 'about', 'cache:clear' => 'cache:clear'])
        );
    }
}
