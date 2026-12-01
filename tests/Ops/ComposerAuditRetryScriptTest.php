<?php

declare(strict_types=1);

namespace App\Tests\Ops;

use PHPUnit\Framework\TestCase;

final class ComposerAuditRetryScriptTest extends TestCase
{
    public function testSuccessOnFirstAttemptCallsAuditOnce(): void
    {
        $root = $this->fixture();
        $bin = $this->fakeAudit($root, [
            ['exit' => 0, 'output' => "No security vulnerability advisories found.\n"],
        ]);

        $result = $this->runScript($root, $bin);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('composer-audit: ok attempts=1', $result['output']);
        self::assertStringNotContainsString('attempt=2', $result['output']);
        self::assertSame(1, $this->callCount($root));
    }

    public function testPackagist502RetriesAndSucceedsOnSecondAttempt(): void
    {
        $root = $this->fixture();
        $bin = $this->fakeAudit($root, [
            [
                'exit' => 100,
                'output' => "The \"https://packagist.org/api/security-advisories/\" file could not be downloaded (HTTP/2 502 )\n",
            ],
            ['exit' => 0, 'output' => "No security vulnerability advisories found.\n"],
        ]);

        $result = $this->runScript($root, $bin);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('transient_network_error detected', $result['output']);
        self::assertStringContainsString('composer-audit: ok attempts=2', $result['output']);
        self::assertSame(2, $this->callCount($root));
    }

    public function testPackagist502RetriesTwiceAndSucceedsOnThirdAttempt(): void
    {
        $root = $this->fixture();
        $err = "The \"https://packagist.org/api/security-advisories/\" file could not be downloaded (HTTP/2 502 )\n";
        $bin = $this->fakeAudit($root, [
            ['exit' => 100, 'output' => $err],
            ['exit' => 100, 'output' => $err],
            ['exit' => 0, 'output' => "No security vulnerability advisories found.\n"],
        ]);

        $result = $this->runScript($root, $bin);

        self::assertSame(0, $result['exit']);
        self::assertStringContainsString('composer-audit: ok attempts=3', $result['output']);
        self::assertSame(3, $this->callCount($root));
    }

    public function testVulnerabilityFindingExit1DoesNotRetry(): void
    {
        $root = $this->fixture();
        $bin = $this->fakeAudit($root, [
            [
                'exit' => 1,
                'output' => "Found 1 security vulnerability advisory affecting 1 package.\n",
            ],
        ]);

        $result = $this->runScript($root, $bin);

        self::assertSame(1, $result['exit']);
        self::assertStringContainsString('no_retry reason=non_transient_or_finding exit=1', $result['output']);
        self::assertStringNotContainsString('attempt=2', $result['output']);
        self::assertSame(1, $this->callCount($root));
    }

    public function testAbandonedPackageExit2DoesNotRetry(): void
    {
        $root = $this->fixture();
        $bin = $this->fakeAudit($root, [
            [
                'exit' => 2,
                'output' => "Found 1 abandoned package.\n",
            ],
        ]);

        $result = $this->runScript($root, $bin);

        self::assertSame(2, $result['exit']);
        self::assertStringContainsString('no_retry reason=non_transient_or_finding exit=2', $result['output']);
        self::assertSame(1, $this->callCount($root));
    }

    public function testExit100WithoutTransientMarkerDoesNotRetry(): void
    {
        $root = $this->fixture();
        $bin = $this->fakeAudit($root, [
            ['exit' => 100, 'output' => "The \"https://packagist.org/api/security-advisories/\" file could not be downloaded (HTTP/2 404 Not Found)\n"],
        ]);

        $result = $this->runScript($root, $bin);

        self::assertSame(100, $result['exit']);
        self::assertStringContainsString('no_retry reason=non_transient_or_finding exit=100', $result['output']);
        self::assertSame(1, $this->callCount($root));
    }

    public function testPersistent502FailsAfterThreeAttemptsWithOriginalExitCode(): void
    {
        $root = $this->fixture();
        $err = "The \"https://packagist.org/api/security-advisories/\" file could not be downloaded (HTTP/2 502 )\n";
        $bin = $this->fakeAudit($root, [
            ['exit' => 100, 'output' => $err],
            ['exit' => 100, 'output' => $err],
            ['exit' => 100, 'output' => $err],
        ]);

        $result = $this->runScript($root, $bin);

        self::assertSame(100, $result['exit']);
        self::assertStringContainsString('composer-audit: failed after retries exit=100', $result['output']);
        self::assertSame(3, $this->callCount($root));
    }

    public function testWorkflowAndScriptStayStrictAndBounded(): void
    {
        $ci = (string) file_get_contents($this->root('.github/workflows/ci.yml'));
        $script = (string) file_get_contents($this->root('.github/scripts/composer-audit-with-transient-retry.sh'));

        self::assertStringContainsString('Security audit', $ci);
        self::assertStringContainsString('composer-audit-with-transient-retry.sh', $ci);
        self::assertStringNotContainsString('--ignore-unreachable', $ci);
        self::assertStringNotContainsString('--ignore-unreachable', $script);
        self::assertStringNotContainsString('continue-on-error', $ci);
        self::assertDoesNotMatchRegularExpression('/uses:\s*\S*retry/i', $ci);
        self::assertStringNotContainsString('while ', $script);
        self::assertStringNotContainsString('until ', $script);
    }

    /**
     * @param list<array{exit: int, output: string}> $responses
     */
    private function fakeAudit(string $root, array $responses): string
    {
        $binDir = $root.'/bin';
        $respDir = $root.'/responses';
        mkdir($binDir, 0700, true);
        mkdir($respDir, 0700, true);
        foreach ($responses as $index => $response) {
            file_put_contents($respDir.'/'.$index.'.out', $response['output']);
            file_put_contents($respDir.'/'.$index.'.exit', (string) $response['exit']);
        }

        $rootBash = $this->bashPath($root);
        $script = <<<SH
#!/usr/bin/env bash
set -u
root={$this->bashQuote($rootBash)}
state="\${root}/state"
resp="\${root}/responses"
mkdir -p "\${state}"
count_file="\${state}/calls"
if [[ -f "\${count_file}" ]]; then
  count=\$(cat "\${count_file}")
else
  count=0
fi
echo "\$((count + 1))" > "\${count_file}"
idx=\${count}
out="\${resp}/\${idx}.out"
code="\${resp}/\${idx}.exit"
if [[ ! -f "\${out}" || ! -f "\${code}" ]]; then
  echo "fake audit missing response for attempt \${idx}" >&2
  exit 99
fi
cat "\${out}"
exit "\$(cat "\${code}")"
SH;
        $path = $binDir.'/fake-composer-audit';
        file_put_contents($path, $script);
        chmod($path, 0700);

        return $path;
    }

    /**
     * @return array{exit: int, output: string}
     */
    private function runScript(string $root, string $bin): array
    {
        $bash = $this->bashBinary();
        $script = $this->bashPath($this->root('.github/scripts/composer-audit-with-transient-retry.sh'));
        $binPath = $this->bashPath($bin);
        $env = [
            'COMPOSER_AUDIT_BIN' => $binPath,
            'COMPOSER_AUDIT_RETRY_SLEEP_SECONDS' => '0',
            'PATH' => getenv('PATH') ?: '',
            'SystemRoot' => getenv('SystemRoot') ?: '',
            'TMP' => getenv('TMP') ?: sys_get_temp_dir(),
            'TEMP' => getenv('TEMP') ?: sys_get_temp_dir(),
            'TMPDIR' => getenv('TMPDIR') ?: sys_get_temp_dir(),
        ];
        $pipes = [];
        $process = proc_open(
            [$bash, $script],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $env,
        );
        self::assertIsResource($process);
        $stdout = stream_get_contents($pipes[1]) ?: '';
        $stderr = stream_get_contents($pipes[2]) ?: '';
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        return [
            'exit' => $exit,
            'output' => $stdout.$stderr,
        ];
    }

    private function callCount(string $root): int
    {
        $file = $root.'/state/calls';
        if (!is_file($file)) {
            return 0;
        }

        return (int) trim((string) file_get_contents($file));
    }

    private function fixture(): string
    {
        $root = sys_get_temp_dir().'/testlig-composer-audit-'.bin2hex(random_bytes(8));
        mkdir($root.'/state', 0700, true);

        return $root;
    }

    private function root(string $path): string
    {
        return \dirname(__DIR__, 2).\DIRECTORY_SEPARATOR.str_replace('/', \DIRECTORY_SEPARATOR, $path);
    }

    private function bashPath(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        if (1 === preg_match('/^([A-Za-z]):\/(.*)$/', $normalized, $matches)) {
            return '/'.strtolower($matches[1]).'/'.$matches[2];
        }

        return $normalized;
    }

    private function bashQuote(string $value): string
    {
        return "'".str_replace("'", "'\\''", $value)."'";
    }

    private function bashBinary(): string
    {
        foreach (['C:\\Program Files\\Git\\bin\\bash.exe', 'bash'] as $candidate) {
            if ('bash' !== $candidate && !is_file($candidate)) {
                continue;
            }
            $pipes = [];
            $process = @proc_open([$candidate, '-c', 'echo ok'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!\is_resource($process)) {
                continue;
            }
            $stdout = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            if (\is_string($stdout) && str_contains($stdout, 'ok')) {
                return $candidate;
            }
        }
        self::fail('bash is required to run the Composer audit retry fixture');
    }
}
