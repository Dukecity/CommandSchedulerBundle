<?php

namespace Dukecity\CommandSchedulerBundle\Tests;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Dukecity\CommandSchedulerBundle\Entity\ScheduledCommand;
use Liip\TestFixturesBundle\Services\DatabaseToolCollection;
use Liip\TestFixturesBundle\Services\DatabaseTools\AbstractDatabaseTool;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * Typed access to services, the entity manager, fixtures and JSON responses in kernel tests (phpstan level max).
 *
 * @phpstan-require-extends \Symfony\Bundle\FrameworkBundle\Test\KernelTestCase
 */
trait TypedTestHelpers
{
    /**
     * A service of the test container (private services included), checked against its class.
     *
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    protected static function service(string $class, ?string $id = null): object
    {
        $service = static::getContainer()->get($id ?? $class);
        Assert::assertInstanceOf($class, $service);

        return $service;
    }

    /**
     * The kernel of the test (booted by createClient() or bootKernel()).
     */
    protected static function bootedKernel(): KernelInterface
    {
        Assert::assertNotNull(static::$kernel, 'boot the kernel first');

        return static::$kernel;
    }

    /**
     * A string parameter of the test container.
     */
    protected static function parameter(string $name): string
    {
        $value = static::getContainer()->getParameter($name);
        Assert::assertIsString($value, $name);

        return $value;
    }

    protected static function entityManager(?string $name = null): EntityManagerInterface
    {
        $manager = static::service(ManagerRegistry::class, 'doctrine')->getManager($name);
        Assert::assertInstanceOf(EntityManagerInterface::class, $manager);

        return $manager;
    }

    protected static function databaseTool(): AbstractDatabaseTool
    {
        return static::service(DatabaseToolCollection::class)->get();
    }

    /**
     * A scheduled command that must exist (fails the test instead of returning null).
     */
    protected static function findCommand(int $id, ?EntityManagerInterface $em = null): ScheduledCommand
    {
        $command = ($em ?? static::entityManager())->find(ScheduledCommand::class, $id);
        Assert::assertInstanceOf(ScheduledCommand::class, $command, sprintf('scheduled command %d', $id));

        return $command;
    }

    /**
     * A scheduled command that must exist, by name.
     */
    protected static function findCommandByName(string $name, ?EntityManagerInterface $em = null): ScheduledCommand
    {
        $command = ($em ?? static::entityManager())->getRepository(ScheduledCommand::class)->findOneBy(['name' => $name]);
        Assert::assertInstanceOf(ScheduledCommand::class, $command, sprintf('scheduled command "%s"', $name));

        return $command;
    }

    /**
     * The decoded JSON body of a response, or of a JSON string.
     *
     * @return array<mixed>
     */
    protected static function json(Response|string|false $content): array
    {
        if ($content instanceof Response) {
            $content = $content->getContent();
        }
        Assert::assertIsString($content);

        $data = json_decode($content, true, 512, \JSON_THROW_ON_ERROR);
        Assert::assertIsArray($data);

        return $data;
    }

    /**
     * A value of decoded JSON that must be an array.
     *
     * @return array<mixed>
     */
    protected static function asArray(mixed $value): array
    {
        Assert::assertIsArray($value);

        return $value;
    }

    /**
     * A value of decoded JSON that must be a list of objects (arrays).
     *
     * @return list<array<mixed>>
     */
    protected static function asRows(mixed $value): array
    {
        Assert::assertIsArray($value);
        Assert::assertIsList($value);

        return array_map(static::asArray(...), $value);
    }

    protected static function asString(mixed $value): string
    {
        Assert::assertIsString($value);

        return $value;
    }
}
