<?php

declare(strict_types=1);

namespace App\Tests\Ops;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Symfony\Component\Yaml\Yaml;

/**
 * The deploy asks the hosting firewall to unban its own runner IPv4 once, before any SSH step,
 * and never fails or leaks anything because of it.
 */
final class DeployHostingUnbanTest extends TestCase
{
    private const STEP = 'Ask hosting firewall to unban runner IP';

    public function testStepRunsOnceBeforeSshSetupAndCannotFailTheDeploy(): void
    {
        $parsed = Yaml::parse((string) file_get_contents(\dirname(__DIR__, 2).'/.github/workflows/deploy.yml'));
        self::assertIsArray($parsed);
        $steps = $parsed['jobs']['deploy']['steps'] ?? null;
        self::assertIsArray($steps);
        $names = array_map(static fn (array $s): string => (string) ($s['name'] ?? ''), $steps);
        self::assertSame(1, \count(array_keys($names, self::STEP, true)));
        $index = array_search(self::STEP, $names, true);
        self::assertIsInt($index);
        self::assertSame('Setup SSH', $names[$index + 1] ?? null);
        $step = $steps[$index];
        self::assertTrue($step['continue-on-error'] ?? false);
        self::assertSame(4, $step['timeout-minutes'] ?? null);
        self::assertSame("\${{ vars.VDS_HOSTING_UNBAN != 'false' }}", $step['if'] ?? null);
        self::assertSame('bash workflow-src/deploy/vds/gha-hosting-unban.sh', $step['run'] ?? null);
        self::assertArrayNotHasKey('env', $step, 'No secret or variable is passed to the unban request.');
        foreach (\array_slice($steps, 0, $index + 1) as $earlier) {
            self::assertDoesNotMatchRegularExpression('/^\s*(?:ssh|scp|rsync|sftp)\s/m', (string) ($earlier['run'] ?? ''));
        }
    }

    /**
     * @return iterable<string, array{string, int, string, string}>
     */
    public static function cases(): iterable
    {
        yield 'unban accepted' => ['20.98.117.64', 0, '200', 'hosting_unban=requested ip=20.98.117.64 http=200 wait=0s'];
        yield 'unban redirect' => ['20.98.117.64', 0, '302', 'hosting_unban=requested ip=20.98.117.64 http=302 wait=0s'];
        yield 'unban server error' => ['20.98.117.64', 0, '500', 'hosting_unban=failed ip=20.98.117.64 http=500'];
        yield 'no ipv4' => ['not-an-ip', 0, '200', 'hosting_unban=skipped reason=no_runner_ipv4'];
        yield 'bad octet' => ['20.98.117.640', 0, '200', 'hosting_unban=skipped reason=no_runner_ipv4'];
        yield 'ipify down' => ['', 28, '200', 'hosting_unban=skipped reason=no_runner_ipv4'];
    }

    #[DataProvider('cases')]
    public function testScriptSendsOnlyTheRunnerIpAndNeverFails(string $ipBody, int $ipStatus, string $httpCode, string $expected): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('POSIX bash required');
        }
        $dir = sys_get_temp_dir().'/hosting-unban-'.bin2hex(random_bytes(4));
        self::assertTrue(mkdir($dir.'/bin', 0755, true));
        file_put_contents($dir.'/ip', $ipBody);
        file_put_contents($dir.'/ipstatus', (string) $ipStatus);
        file_put_contents($dir.'/code', $httpCode);
        // Stub curl: the ipify call prints the body; the unban call prints the HTTP code and logs its args.
        file_put_contents($dir.'/bin/curl', <<<'SH'
#!/usr/bin/env bash
case "$*" in
  *api.ipify.org*) cat "$STUB_DIR/ip"; exit "$(cat "$STUB_DIR/ipstatus")" ;;
  *) printf '%s\n' "$*" >> "$STUB_DIR/unban_calls"; cat "$STUB_DIR/code"; exit 0 ;;
esac
SH);
        chmod($dir.'/bin/curl', 0755);
        $process = new Process(
            ['bash', \dirname(__DIR__, 2).'/deploy/vds/gha-hosting-unban.sh'],
            $dir,
            ['PATH' => $dir.'/bin:/usr/bin:/bin', 'STUB_DIR' => $dir, 'HOSTING_UNBAN_WAIT' => '0', 'SECRET_SENTINEL' => 'must-never-be-printed'],
        );
        $process->run();
        $output = $process->getOutput().$process->getErrorOutput();
        self::assertSame(0, $process->getExitCode(), $output);
        self::assertStringContainsString($expected, $output);
        self::assertStringNotContainsString('must-never-be-printed', $output);
        $calls = is_file($dir.'/unban_calls') ? (string) file_get_contents($dir.'/unban_calls') : '';
        if (str_starts_with($expected, 'hosting_unban=skipped')) {
            self::assertSame('', $calls, 'No unban request without a valid runner IPv4.');
        } else {
            self::assertSame(1, substr_count($calls, "\n"), 'Exactly one unban request.');
            self::assertStringContainsString('--data-urlencode ipblok=20.98.117.64 https://bayihosting.com.tr/unban.php', $calls);
            self::assertStringNotContainsString('must-never-be-printed', $calls);
        }
    }
}
