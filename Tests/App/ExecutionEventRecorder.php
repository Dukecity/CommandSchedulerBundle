<?php

namespace App\Tests\App;

use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPostExecutionEvent;
use Dukecity\CommandSchedulerBundle\Event\SchedulerCommandPreExecutionEvent;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Test helper declared in the container: records the execution events and runs callbacks registered by a test.
 *
 * Replaces EventDispatcher::addListener() on the compiled dispatcher (deprecated since Symfony 8.2).
 */
final class ExecutionEventRecorder implements EventSubscriberInterface
{
    /** @var list<object> */
    public array $events = [];

    /** @var array<class-string, list<callable(object): void>> */
    private array $callbacks = [];

    public static function getSubscribedEvents(): array
    {
        return [
            SchedulerCommandPreExecutionEvent::class => 'onEvent',
            SchedulerCommandPostExecutionEvent::class => 'onEvent',
        ];
    }

    /**
     * @param class-string           $eventClass
     * @param callable(object): void $callback
     */
    public function on(string $eventClass, callable $callback): void
    {
        $this->callbacks[$eventClass][] = $callback;
    }

    public function onEvent(object $event): void
    {
        $this->events[] = $event;

        foreach ($this->callbacks[$event::class] ?? [] as $callback) {
            $callback($event);
        }
    }
}
