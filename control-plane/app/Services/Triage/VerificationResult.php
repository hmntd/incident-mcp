<?php

namespace App\Services\Triage;

readonly class VerificationResult
{
    public function __construct(
        public bool $verified,
        public string $status,
        public int $exitCode,
        public string $output,
        public ?string $command = null,
    ) {}

    public function toArray(): array
    {
        return [
            'verified' => $this->verified,
            'status' => $this->status,
            'exit_code' => $this->exitCode,
            'output' => $this->output,
            'command' => $this->command,
        ];
    }
}
