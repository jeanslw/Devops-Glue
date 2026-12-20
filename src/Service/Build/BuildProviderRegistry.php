<?php

namespace App\Service\Build;

use App\Exceptions\ApiException;
use App\Service\Logger;

class BuildProviderRegistry
{
    /** @var array<string, callable> */
    private array $factories = [];
    private ?Logger $logger = null;

    public function __construct(?Logger $logger = null)
    {
        $this->logger = $logger;
    }

    public function register(string $name, callable $factory): void
    {
        $this->factories[$name] = $factory;
    }

    public function create(string $name): BuildProviderInterface
    {
        if (!isset($this->factories[$name])) {
            $names = implode(', ', array_keys($this->factories));
            throw new ApiException("Unsupported build system: {$name} (registered: {$names})", 400, null, 'api.build_system_unsupported', ['name' => $name, 'names' => $names]);
        }
        try {
            return ($this->factories[$name])();
        } catch (\Throwable $e) {
            $this->logger?->error("Failed to create build provider [{$name}]", ['error' => $e->getMessage()]);
            throw new ApiException("Build system [{$name}] initialization failed: " . $e->getMessage(), 500, null, 'api.build_system_init_failed', ['name' => $name, 'detail' => $e->getMessage()]);
        }
    }

    public function isRegistered(string $name): bool
    {
        return isset($this->factories[$name]);
    }

    /** @return string[] */
    public function getRegisteredNames(): array
    {
        return array_keys($this->factories);
    }
}
