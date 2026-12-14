<?php

namespace App\Services\Triage;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Throwable;

class SandboxVerifier
{
    public function verify(
        ?string $unifiedDiff,
        ?string $repoPath = null,
        ?string $testCommand = null,
    ): VerificationResult {
        $diff = trim((string) $unifiedDiff);
        $sourceRepo = trim((string) ($repoPath ?? config('triage.sandbox.repo_path', '')));
        $command = trim((string) ($testCommand ?? config('triage.sandbox.test_cmd', '')));

        if ($diff === '' || $sourceRepo === '' || $command === '') {
            return new VerificationResult(
                verified: false,
                status: 'skipped',
                exitCode: 0,
                output: 'Sandbox verification skipped: missing patch, repo_path, or test_cmd.',
                command: $command !== '' ? $command : null,
            );
        }

        if (! is_dir($sourceRepo)) {
            return new VerificationResult(
                verified: false,
                status: 'failed',
                exitCode: 1,
                output: "Sandbox repo path does not exist: {$sourceRepo}",
                command: $command,
            );
        }

        $tempDir = sys_get_temp_dir().'/incident-mcp-sandbox-'.Str::uuid()->toString();
        $timeout = max(5, (int) config('triage.sandbox.timeout', 120));

        try {
            if (! File::copyDirectory($sourceRepo, $tempDir)) {
                return new VerificationResult(
                    verified: false,
                    status: 'failed',
                    exitCode: 1,
                    output: "Failed to copy repository to temporary sandbox directory: {$tempDir}",
                    command: $command,
                );
            }

            $patchResult = $this->applyPatch($tempDir, $diff, $timeout);
            if ($patchResult !== null) {
                return $patchResult;
            }

            $process = Process::fromShellCommandline($command, $tempDir);
            $process->setTimeout($timeout);
            $process->run();

            $exitCode = $process->getExitCode() ?? 1;
            $combinedOutput = trim($process->getOutput()."\n".$process->getErrorOutput());
            $verified = $exitCode === 0;

            return new VerificationResult(
                verified: $verified,
                status: $verified ? 'verified' : 'failed',
                exitCode: $exitCode,
                output: Str::limit($combinedOutput, 8000),
                command: $command,
            );
        } catch (Throwable $e) {
            return new VerificationResult(
                verified: false,
                status: 'failed',
                exitCode: 1,
                output: "Sandbox execution error: {$e->getMessage()}",
                command: $command,
            );
        } finally {
            File::deleteDirectory($tempDir);
        }
    }

    private function applyPatch(string $workingDir, string $diff, int $timeout): ?VerificationResult
    {
        $patchProcess = new Process(['patch', '-p1', '--batch', '--forward'], $workingDir);
        $patchProcess->setInput($diff."\n");
        $patchProcess->setTimeout($timeout);
        $patchProcess->run();

        if ($patchProcess->getExitCode() === 0) {
            return null;
        }

        $gitProcess = new Process(['git', 'apply', '--whitespace=nowarn', '-'], $workingDir);
        $gitProcess->setInput($diff."\n");
        $gitProcess->setTimeout($timeout);
        $gitProcess->run();

        if ($gitProcess->getExitCode() === 0) {
            return null;
        }

        $output = trim(
            "patch failed ({$patchProcess->getExitCode()}): {$patchProcess->getErrorOutput()} {$patchProcess->getOutput()}\n".
            "git apply failed ({$gitProcess->getExitCode()}): {$gitProcess->getErrorOutput()}"
        );

        return new VerificationResult(
            verified: false,
            status: 'failed',
            exitCode: $patchProcess->getExitCode() ?? 1,
            output: Str::limit($output, 4000),
            command: 'patch -p1 --batch --forward',
        );
    }
}
