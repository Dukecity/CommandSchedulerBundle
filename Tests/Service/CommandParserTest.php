<?php

/** @noinspection PhpUnhandledExceptionInspection */

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Service\CommandParser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Console\Exception\CommandNotFoundException;

class CommandParserTest extends WebTestCase
{
    private ?CommandParser $commandParser = null;

    /**
     * {@inheritdoc}
     */
    public function setUp(): void
    {
        $client = self::createClient();
        $normalContainer = $client->getContainer();
        $specialContainer = $normalContainer->get('test.service_container');

        // $normalContainer->getParameter("excluded_command_namespaces"); # scheduler
        $this->commandParser = $specialContainer->get(CommandParser::class);
    }

    public function testGetCommandDetails(): void
    {
        // Single parameter
        $commandDetails = $this->commandParser->getCommandDetails(['about']);

        $this->assertIsArray($commandDetails);
        $this->assertArrayHasKey('about', $commandDetails);
        $this->assertSame('about', $commandDetails['about']['name']);

        // Multiple parameters
        $commandDetails = $this->commandParser->getCommandDetails(
            ['about', 'assets:install', 'cache:clear']
        );

        $this->assertIsArray($commandDetails);
        $this->assertArrayHasKey('about', $commandDetails);
        $this->assertSame('about', $commandDetails['about']['name']);

        $command = $commandDetails['about'];
        $this->assertArrayHasKey('name', $command);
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

        $this->assertIsArray($commands);
        $this->assertArrayHasKey('about', $commands);
        $this->assertSame('assets:install', $commands['assets']['assets:install']);
    }

    /**
     * Check if we get the command-list correct (Default config in config_test.yml).
     */
    public function testGetAllowedCommands(): void
    {
        $commands = $this->commandParser->getAllowedCommandDetails();

        $this->assertIsArray($commands);
        $this->assertArrayHasKey('about', $commands);
        $this->assertSame('about', $commands['about']['name']);

        $this->assertArrayHasKey('assets:install', $commands);
        $this->assertArrayHasKey('cache:clear', $commands);
    }

    /**
     * Check if we get the command-list correct.
     */
    public function testIsNamespacingValid(): void
    {
        $this->assertTrue($this->commandParser->isNamespacingValid(['debug', 'doctrine'], []));
        $this->assertTrue($this->commandParser->isNamespacingValid([], ['debug', 'doctrine']));
        $this->assertTrue($this->commandParser->isNamespacingValid([], []));
        $this->assertFalse($this->commandParser->isNamespacingValid(['debug'], ['debug', 'doctrine']));
    }

    /**
     * Check if we get the command-list correct.
     */
    public function testBlacklistingGetCommands(): void
    {
        $this->commandParser->setExcludedNamespaces(['debug', 'doctrine']);
        $this->commandParser->setIncludedNamespaces([]);

        $commands = $this->commandParser->getCommands();

        $this->assertIsArray($commands);
        $this->assertArrayHasKey('cache', $commands);
        $this->assertArrayNotHasKey('debug', $commands);
        $this->assertSame('cache:clear', $commands['cache']['cache:clear']);
    }

    /**
     * Check if we get the command-list correct.
     */
    public function testWhitelistingGetCommands(): void
    {
        $this->commandParser->setExcludedNamespaces([]);
        $this->commandParser->setIncludedNamespaces(['cache', 'debug']);

        $commands = $this->commandParser->getCommands();

        $this->assertIsArray($commands);
        $this->assertArrayHasKey('debug', $commands);
        $this->assertSame('debug:config', $commands['debug']['debug:config']);
        $this->assertSame('debug:container', $commands['debug']['debug:container']);
    }

    /**
     * TODO how to test? default it is always env="test" in AppKernel
     * Check if we get the command-list correct.
     */
    /*
    public function testEnvironmentGetCommands()
    {
        $this->commandParser->setExcludedNamespaces([]);
        $this->commandParser->setIncludedNamespaces(["cache", "debug"]);

        $commands = $this->commandParser->getCommands("prod");

        $this->assertIsArray($commands);
        $this->assertArrayHasKey("cache", $commands);
        $this->assertArrayNotHasKey("debug", $commands);
        $this->assertSame("cache:clear", $commands["cache"]["cache:clear"]);
    }*/

    public function testIsCommandAllowed(): void
    {
        $this->commandParser->setIncludedNamespaces([]);
        $this->commandParser->setExcludedNamespaces(['debug']);
        $this->assertFalse($this->commandParser->isCommandAllowed('debug:container'));
        $this->assertTrue($this->commandParser->isCommandAllowed('cache:clear'));
        $this->assertTrue($this->commandParser->isCommandAllowed('about'));

        $this->commandParser->setExcludedNamespaces([]);
        $this->commandParser->setIncludedNamespaces(['cache']);
        $this->assertTrue($this->commandParser->isCommandAllowed('cache:clear'));
        $this->assertFalse($this->commandParser->isCommandAllowed('debug:container'));
        $this->assertFalse($this->commandParser->isCommandAllowed('about'));
    }

    /**
     * Command details must respect excluded namespaces (explicit names and "all").
     */
    public function testBlacklistingGetCommandDetails(): void
    {
        $this->commandParser->setIncludedNamespaces([]);
        $this->commandParser->setExcludedNamespaces(['debug']);

        $details = $this->commandParser->getCommandDetails(['about', 'debug:container']);
        $this->assertArrayHasKey('about', $details);
        $this->assertArrayNotHasKey('debug:container', $details);

        $allowed = $this->commandParser->getAllowedCommandDetails();
        $this->assertArrayHasKey('cache:clear', $allowed);
        $this->assertArrayNotHasKey('debug:container', $allowed);
    }

    /**
     * Command details must respect included namespaces (explicit names and "all").
     */
    public function testWhitelistingGetCommandDetails(): void
    {
        $this->commandParser->setExcludedNamespaces([]);
        $this->commandParser->setIncludedNamespaces(['cache']);

        $allowed = $this->commandParser->getAllowedCommandDetails();
        $this->assertArrayHasKey('cache:clear', $allowed);
        $this->assertArrayNotHasKey('about', $allowed);
        $this->assertArrayNotHasKey('debug:container', $allowed);

        $this->expectException(CommandNotFoundException::class);
        $this->commandParser->getCommandDetails(['debug:container']);
    }

    /**
     * Single commands can be hidden, alone or combined with namespace filters.
     */
    public function testExcludedCommands(): void
    {
        $this->commandParser->setIncludedNamespaces([]);
        $this->commandParser->setExcludedNamespaces([]);
        $this->commandParser->setExcludedCommands(['cache:clear', 'about']);

        $this->assertFalse($this->commandParser->isCommandAllowed('cache:clear'));
        $this->assertFalse($this->commandParser->isCommandAllowed('about'));
        $this->assertTrue($this->commandParser->isCommandAllowed('cache:warmup'));

        $commands = $this->commandParser->getCommands();
        $this->assertArrayNotHasKey('about', $commands);
        $this->assertArrayNotHasKey('cache:clear', $commands['cache']);
        $this->assertArrayHasKey('cache:warmup', $commands['cache']);

        $details = $this->commandParser->getAllowedCommandDetails();
        $this->assertArrayNotHasKey('cache:clear', $details);
        $this->assertArrayHasKey('cache:warmup', $details);

        // combined with included namespaces
        $this->commandParser->setIncludedNamespaces(['cache']);
        $commands = $this->commandParser->getCommands();
        $this->assertSame(['cache'], array_keys($commands));
        $this->assertArrayNotHasKey('cache:clear', $commands['cache']);

        $this->expectException(CommandNotFoundException::class);
        $this->commandParser->getCommandDetails(['cache:clear']);
    }

    /**
     * Commands with direct database / secrets / code generation access are excluded by default,
     * even with empty excluded_commands / namespaces.
     */
    public function testDangerousCommandsAreExcludedByDefault(): void
    {
        $this->commandParser->setIncludedNamespaces([]);
        $this->commandParser->setExcludedNamespaces([]);
        $this->commandParser->setExcludedCommands([]);

        foreach ([
            'doctrine:query:sql', 'dbal:run-sql', 'doctrine:schema:drop', 'doctrine:database:drop', 'secrets:set', 'secrets:reveal', 'make:command',
            'error:dump', 'doctrine:schema:update', 'doctrine:migrations:migrate', 'doctrine:migrations:execute',
            'session:clear', 'translation:push', 'scheduler:start', 'scheduler:stop',
            'translation:pull', 'dotenv:dump', 'importmap:require', 'doctrine:migrations:diff', 'server:dump',
            'scheduler:add', 'scheduler:remove', 'scheduler:delete', 'scheduler:disable', 'scheduler:unlock',
            'scheduler:execute', 'scheduler:execute-immediately',
        ] as $name) {
            $this->assertFalse($this->commandParser->isCommandAllowed($name), $name);
        }
        $this->assertTrue($this->commandParser->isCommandAllowed('doctrine:schema:validate'));
        $this->assertTrue($this->commandParser->isCommandAllowed('cache:clear'));
        $this->assertTrue($this->commandParser->isCommandAllowed('scheduler:list'));
        $this->assertTrue($this->commandParser->isCommandAllowed('scheduler:monitor'));
        $this->assertTrue($this->commandParser->isCommandAllowed('scheduler:test'));

        $commands = $this->commandParser->reduceNamespacedCommands($this->commandParser->getCommands());
        $this->assertArrayNotHasKey('doctrine:query:sql', $commands);
        $this->assertArrayNotHasKey('dbal:run-sql', $commands);
        $this->assertArrayNotHasKey('secrets:set', $commands);
        $this->assertArrayNotHasKey('error:dump', $commands);
        $this->assertArrayNotHasKey('session:clear', $commands);
    }

    public function testDangerousCommandsCanBeAllowed(): void
    {
        $parser = new CommandParser(self::$kernel, [], [], [], true);

        $this->assertTrue($parser->isCommandAllowed('doctrine:query:sql'));
        $this->assertTrue($parser->isCommandAllowed('secrets:set'));

        // explicit exclusions still apply
        $parser->setExcludedCommands(['doctrine:query:sql']);
        $this->assertFalse($parser->isCommandAllowed('doctrine:query:sql'));
    }

    /**
     * included_commands is an allow list of single commands; it adds up with included_command_namespaces.
     */
    public function testIncludedCommands(): void
    {
        $this->commandParser->setIncludedNamespaces([]);
        $this->commandParser->setExcludedNamespaces([]);
        $this->commandParser->setExcludedCommands([]);
        $this->commandParser->setIncludedCommands(['cache:pool:prune', 'about']);

        $this->assertTrue($this->commandParser->isCommandAllowed('cache:pool:prune'));
        $this->assertTrue($this->commandParser->isCommandAllowed('about'));
        $this->assertFalse($this->commandParser->isCommandAllowed('cache:pool:clear'));
        $this->assertFalse($this->commandParser->isCommandAllowed('cache:clear'));

        $commands = $this->commandParser->getCommands();
        $this->assertSame(['cache' => ['cache:pool:prune' => 'cache:pool:prune'], 'about' => ['about' => 'about']], $commands);

        // combined with included namespaces
        $this->commandParser->setIncludedNamespaces(['debug']);
        $this->assertTrue($this->commandParser->isCommandAllowed('debug:router'));
        $this->assertTrue($this->commandParser->isCommandAllowed('cache:pool:prune'));
        $this->assertFalse($this->commandParser->isCommandAllowed('cache:clear'));

        // exclusions win over the allow list
        $this->commandParser->setExcludedCommands(['about', 'debug:router']);
        $this->assertFalse($this->commandParser->isCommandAllowed('about'));
        $this->assertFalse($this->commandParser->isCommandAllowed('debug:router'));
    }

    /**
     * Dangerous commands can't be allowed by included_commands alone.
     */
    public function testIncludedCommandsDoNotAllowDangerousCommands(): void
    {
        $parser = new CommandParser(self::$kernel, [], [], [], false, ['doctrine:query:sql', 'scheduler:add', 'about']);

        $this->assertFalse($parser->isCommandAllowed('doctrine:query:sql'));
        $this->assertFalse($parser->isCommandAllowed('scheduler:add'));
        $this->assertTrue($parser->isCommandAllowed('about'));

        $parser = new CommandParser(self::$kernel, [], [], [], true, ['doctrine:query:sql']);
        $this->assertTrue($parser->isCommandAllowed('doctrine:query:sql'));
        $this->assertFalse($parser->isCommandAllowed('about'));
    }
}
