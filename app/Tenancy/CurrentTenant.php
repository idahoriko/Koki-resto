<?php

namespace App\Tenancy;

/**
 * Holds the tenant for the current request or job. Registered as a scoped singleton,
 * so it resets between requests and queued jobs.
 */
class CurrentTenant
{
    private ?int $id = null;

    public function set(?int $tenantId): void
    {
        $this->id = $tenantId;
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function has(): bool
    {
        return $this->id !== null;
    }

    /**
     * Run a callback as another tenant, then restore the previous one.
     */
    public function run(int $tenantId, callable $callback): mixed
    {
        $previous = $this->id;
        $this->id = $tenantId;

        try {
            return $callback();
        } finally {
            $this->id = $previous;
        }
    }
}
