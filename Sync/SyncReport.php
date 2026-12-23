<?php

namespace Dukecity\CommandSchedulerBundle\Sync;

/**
 * What scheduler:sync changed (or would change with --dry-run), by scheduled command name.
 */
final class SyncReport
{
    /** @var list<string> */
    public array $created = [];

    /** @var array<string, list<string>> the changed fields */
    public array $updated = [];

    /** @var list<string> */
    public array $unchanged = [];

    /** @var list<string> definition removed: disabled */
    public array $disabled = [];

    /** @var list<string> definition removed: deleted (--prune) */
    public array $removed = [];

    /** @var array<string, list<string>> the violations */
    public array $errors = [];

    public function hasChanges(): bool
    {
        return [] !== $this->created || [] !== $this->updated || [] !== $this->disabled || [] !== $this->removed;
    }
}
