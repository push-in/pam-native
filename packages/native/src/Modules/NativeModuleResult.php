<?php

declare(strict_types=1);

namespace Pam\Native\Modules;

use Pam\Native\Internal\Wire;
use Pam\Native\ModuleResultStatus;

final readonly class NativeModuleResult
{
    public function __construct(
        public ModuleResultStatus $status,
        public string $payload,
    ) {
    }

    public function succeeded(): bool
    {
        return $this->status === ModuleResultStatus::Success;
    }

    /**
     * The answer's values; empty when the module answered without any.
     *
     * @return array<string, string|int|float|bool>
     */
    public function values(): array
    {
        return $this->payload === '' ? [] : Wire::decodeMap($this->payload);
    }

    public function message(): string
    {
        return $this->payload;
    }
}
