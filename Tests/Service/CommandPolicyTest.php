<?php

namespace Dukecity\CommandSchedulerBundle\Tests\Service;

use Dukecity\CommandSchedulerBundle\Exception\CommandNotAllowedException;
use Dukecity\CommandSchedulerBundle\Service\CommandPolicy;
use PHPUnit\Framework\TestCase;

class CommandPolicyTest extends TestCase
{
    public function testIsNamespacingValid(): void
    {
        $this->assertTrue(CommandPolicy::isNamespacingValid(['debug', 'doctrine'], []));
        $this->assertTrue(CommandPolicy::isNamespacingValid([], ['debug', 'doctrine']));
        $this->assertTrue(CommandPolicy::isNamespacingValid([], []));
        $this->assertFalse(CommandPolicy::isNamespacingValid(['debug'], ['debug', 'doctrine']));
    }

    public function testExcludedAndIncludedNamespacesCannotBeCombined(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new CommandPolicy(['debug'], ['cache']);
    }

    public function testExcludedNamespaces(): void
    {
        $policy = new CommandPolicy(excludedNamespaces: ['debug']);

        $this->assertFalse($policy->isCommandAllowed('debug:router'));
        $this->assertTrue($policy->isCommandAllowed('cache:clear'));
        $this->assertTrue($policy->isCommandAllowed('about'));
    }

    public function testIncludedNamespaces(): void
    {
        $policy = new CommandPolicy(includedNamespaces: ['cache']);

        $this->assertTrue($policy->isCommandAllowed('cache:clear'));
        $this->assertFalse($policy->isCommandAllowed('debug:router'));
        $this->assertFalse($policy->isCommandAllowed('about'));
    }

    public function testExcludedCommands(): void
    {
        $policy = new CommandPolicy(excludedCommands: ['cache:clear', 'about']);

        $this->assertFalse($policy->isCommandAllowed('cache:clear'));
        $this->assertFalse($policy->isCommandAllowed('about'));
        $this->assertTrue($policy->isCommandAllowed('cache:warmup'));
    }

    /**
     * Commands with direct database / secrets / code generation access are excluded by default,
     * even with empty excluded_commands / namespaces.
     */
    public function testDangerousCommandsAreExcludedByDefault(): void
    {
        $policy = new CommandPolicy();

        foreach ([
            'doctrine:query:sql', 'dbal:run-sql', 'doctrine:schema:drop', 'doctrine:database:drop', 'secrets:set', 'secrets:reveal', 'make:command',
            'error:dump', 'doctrine:schema:update', 'doctrine:migrations:migrate', 'doctrine:migrations:execute',
            'session:clear', 'translation:push', 'scheduler:start', 'scheduler:stop',
            'translation:pull', 'dotenv:dump', 'importmap:require', 'doctrine:migrations:diff', 'server:dump',
            'scheduler:add', 'scheduler:remove', 'scheduler:delete', 'scheduler:disable', 'scheduler:enable', 'scheduler:unlock',
            'scheduler:execute', 'scheduler:execute-immediately', 'scheduler:sync',
            'debug:container', 'debug:config', 'debug:dotenv', 'mailer:test', 'messenger:failed:remove',
            'assets:install', 'translation:extract', 'server:log',
        ] as $name) {
            $this->assertFalse($policy->isCommandAllowed($name), $name);
        }

        $this->assertTrue($policy->isCommandAllowed('doctrine:schema:validate'));
        $this->assertTrue($policy->isCommandAllowed('cache:clear'));
        $this->assertTrue($policy->isCommandAllowed('debug:router'));
        $this->assertTrue($policy->isCommandAllowed('messenger:consume'));
        $this->assertTrue($policy->isCommandAllowed('scheduler:list'));
        $this->assertTrue($policy->isCommandAllowed('scheduler:monitor'));
        $this->assertTrue($policy->isCommandAllowed('scheduler:test'));
    }

    public function testDangerousCommandsCanBeAllowed(): void
    {
        $policy = new CommandPolicy(allowDangerousCommands: true);
        $this->assertTrue($policy->isCommandAllowed('doctrine:query:sql'));
        $this->assertTrue($policy->isCommandAllowed('secrets:set'));

        // explicit exclusions still apply
        $policy = new CommandPolicy(excludedCommands: ['doctrine:query:sql'], allowDangerousCommands: true);
        $this->assertFalse($policy->isCommandAllowed('doctrine:query:sql'));
    }

    /**
     * included_commands is an allow list of single commands; it adds up with included_command_namespaces.
     */
    public function testIncludedCommands(): void
    {
        $policy = new CommandPolicy(includedCommands: ['cache:pool:prune', 'about']);
        $this->assertTrue($policy->isCommandAllowed('cache:pool:prune'));
        $this->assertTrue($policy->isCommandAllowed('about'));
        $this->assertFalse($policy->isCommandAllowed('cache:pool:clear'));
        $this->assertFalse($policy->isCommandAllowed('cache:clear'));

        // combined with included namespaces
        $policy = new CommandPolicy(includedNamespaces: ['debug'], includedCommands: ['cache:pool:prune', 'about']);
        $this->assertTrue($policy->isCommandAllowed('debug:router'));
        $this->assertTrue($policy->isCommandAllowed('cache:pool:prune'));
        $this->assertFalse($policy->isCommandAllowed('cache:clear'));

        // exclusions win over the allow list
        $policy = new CommandPolicy(includedNamespaces: ['debug'], excludedCommands: ['about', 'debug:router'], includedCommands: ['cache:pool:prune', 'about']);
        $this->assertFalse($policy->isCommandAllowed('about'));
        $this->assertFalse($policy->isCommandAllowed('debug:router'));
    }

    /**
     * Dangerous commands can't be allowed by included_commands alone.
     */
    public function testIncludedCommandsDoNotAllowDangerousCommands(): void
    {
        $policy = new CommandPolicy(includedCommands: ['doctrine:query:sql', 'scheduler:add', 'about']);
        $this->assertFalse($policy->isCommandAllowed('doctrine:query:sql'));
        $this->assertFalse($policy->isCommandAllowed('scheduler:add'));
        $this->assertTrue($policy->isCommandAllowed('about'));

        $policy = new CommandPolicy(allowDangerousCommands: true, includedCommands: ['doctrine:query:sql']);
        $this->assertTrue($policy->isCommandAllowed('doctrine:query:sql'));
        $this->assertFalse($policy->isCommandAllowed('about'));
    }

    /**
     * allowed_dangerous_commands lifts the block of the listed commands only, the other rules still apply.
     */
    public function testSingleDangerousCommandsCanBeAllowed(): void
    {
        $policy = new CommandPolicy(allowedDangerousCommands: ['assets:install', 'secrets:list', 'make']);
        $this->assertTrue($policy->isCommandAllowed('assets:install'));
        $this->assertTrue($policy->isCommandAllowed('secrets:list'));
        $this->assertTrue($policy->isCommandAllowed('about'), 'no allow list');
        $this->assertFalse($policy->isCommandAllowed('secrets:reveal'));
        $this->assertFalse($policy->isCommandAllowed('doctrine:query:sql'));
        $this->assertFalse($policy->isCommandAllowed('make:command'), 'exact names, no namespaces');

        // exclusions win
        $policy = new CommandPolicy(excludedNamespaces: ['secrets'], excludedCommands: ['assets:install'], allowedDangerousCommands: ['assets:install', 'secrets:list']);
        $this->assertFalse($policy->isCommandAllowed('assets:install'));
        $this->assertFalse($policy->isCommandAllowed('secrets:list'));

        // allow lists still apply
        $policy = new CommandPolicy(includedCommands: ['about', 'assets:install'], allowedDangerousCommands: ['assets:install', 'secrets:list']);
        $this->assertTrue($policy->isCommandAllowed('assets:install'));
        $this->assertFalse($policy->isCommandAllowed('secrets:list'));
    }

    public function testAssertCommandAllowed(): void
    {
        $policy = new CommandPolicy(excludedCommands: ['lint:yaml']);
        $policy->assertCommandAllowed('lint:twig', 'about');

        try {
            $policy->assertCommandAllowed('lint:yam', 'lint:yaml');
            $this->fail('expected CommandNotAllowedException');
        } catch (CommandNotAllowedException $e) {
            $this->assertSame('lint:yaml', $e->getCommandName());
        }
    }
}
