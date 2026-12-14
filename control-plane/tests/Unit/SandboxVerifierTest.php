<?php

namespace Tests\Unit;

use App\Services\Triage\SandboxVerifier;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\TestCase;

class SandboxVerifierTest extends TestCase
{
    private string $fixtureRepo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->fixtureRepo = sys_get_temp_dir().'/incident-mcp-fixture-'.Str::uuid()->toString();
        File::ensureDirectoryExists($this->fixtureRepo);

        file_put_contents($this->fixtureRepo.'/calc.php', "<?php\nfunction add_numbers(int \$a, int \$b): int {\n    return \$a - \$b;\n}\n");
        file_put_contents($this->fixtureRepo.'/test.php', "<?php\nrequire __DIR__ . '/calc.php';\nexit(add_numbers(2, 3) === 5 ? 0 : 1);\n");
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->fixtureRepo);
        parent::tearDown();
    }

    public function test_applies_valid_patch_in_isolated_sandbox_and_marks_verified(): void
    {
        $diff = <<<'DIFF'
--- a/calc.php
+++ b/calc.php
@@ -1,4 +1,4 @@
 <?php
 function add_numbers(int $a, int $b): int {
-    return $a - $b;
+    return $a + $b;
 }
DIFF;

        $verifier = new SandboxVerifier;
        $result = $verifier->verify($diff, $this->fixtureRepo, 'php test.php');

        $this->assertTrue($result->verified);
        $this->assertSame('verified', $result->status);
        $this->assertSame(0, $result->exitCode);
        // Original workspace must remain untouched
        $this->assertStringContainsString('return $a - $b;', file_get_contents($this->fixtureRepo.'/calc.php'));
    }

    public function test_returns_failed_when_tests_still_fail_or_patch_cannot_apply(): void
    {
        $wrongDiff = <<<'DIFF'
--- a/calc.php
+++ b/calc.php
@@ -1,4 +1,4 @@
 <?php
 function add_numbers(int $a, int $b): int {
-    return $a - $b;
+    return $a * $b;
 }
DIFF;

        $verifier = new SandboxVerifier;
        $failedTests = $verifier->verify($wrongDiff, $this->fixtureRepo, 'php test.php');

        $this->assertFalse($failedTests->verified);
        $this->assertSame('failed', $failedTests->status);
        $this->assertSame(1, $failedTests->exitCode);

        $badPatch = $verifier->verify('not a valid diff', $this->fixtureRepo, 'php test.php');
        $this->assertFalse($badPatch->verified);
        $this->assertSame('failed', $badPatch->status);
    }

    public function test_returns_skipped_when_configuration_or_patch_is_missing(): void
    {
        $verifier = new SandboxVerifier;
        $skipped = $verifier->verify(null, $this->fixtureRepo, 'php test.php');

        $this->assertFalse($skipped->verified);
        $this->assertSame('skipped', $skipped->status);
    }
}
