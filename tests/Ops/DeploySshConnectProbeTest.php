<?php

declare(strict_types=1);

namespace App\Tests\Ops;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class DeploySshConnectProbeTest extends TestCase
{
    public function testProbeStepRunsImmediatelyBeforeTheSingleUpload(): void
    {
        $workflow = $this->read('.github/workflows/deploy.yml');
        $parsed = Yaml::parse($workflow);
        self::assertIsArray($parsed);
        $steps = $parsed['jobs']['deploy']['steps'] ?? null;
        self::assertIsArray($steps);

        $names = [];
        $probe = null;
        foreach ($steps as $step) {
            self::assertIsArray($step);
            $names[] = $step['name'] ?? '';
            if ('Probe SSH connectivity (no remote command)' === ($step['name'] ?? null)) {
                $probe = $step;
            }
        }

        self::assertIsArray($probe);
        self::assertSame(6, $probe['timeout-minutes'] ?? null);
        self::assertSame('bash workflow-src/deploy/vds/gha-ssh-connect-probe.sh', $probe['run'] ?? null);
        self::assertArrayNotHasKey('continue-on-error', $probe);

        $probeIndex = array_search('Probe SSH connectivity (no remote command)', $names, true);
        $uploadIndex = array_search('Upload bundle and activate release', $names, true);
        self::assertIsInt($probeIndex);
        self::assertIsInt($uploadIndex);
        self::assertSame($uploadIndex - 1, $probeIndex);

        $configIndex = array_search('Configure SSH client', $names, true);
        self::assertIsInt($configIndex);
        self::assertLessThan($probeIndex, $configIndex);

        self::assertSame('testlig-vds-ssh', $parsed['jobs']['deploy']['concurrency']['group'] ?? null);
    }

    public function testProbeOnlyRunsTrueWithBoundedConnectionOptions(): void
    {
        $script = $this->read('deploy/vds/gha-ssh-connect-probe.sh');

        self::assertStringContainsString('ssh -o BatchMode=yes -o ConnectTimeout=20 -o ControlMaster=no -o ControlPath=none testlig-vds true', $script);
        self::assertStringContainsString('MAX_ATTEMPTS=4', $script);
        self::assertStringContainsString('DELAYS=(0 30 60 120)', $script);
        self::assertStringContainsString('Sunucuya SSH bağlantısı 4 denemede kurulamadı; yükleme yapılmadı.', $script);
        self::assertStringNotContainsString('scp', $script);
        self::assertStringNotContainsString('gha-deploy-once', $script);
        self::assertStringNotContainsString('release-deploy', $script);
        self::assertStringNotContainsString('VDS_HOST', $script);
        self::assertStringNotContainsString('cat "$err_file"', $script);
        self::assertSame(1, preg_match_all('/^\s*(?:if\s+)?ssh\s/m', $script));
    }

    public function testUploadScriptKeepsOneAttempt(): void
    {
        $script = $this->read('deploy/vds/gha-deploy-once.sh');
        self::assertStringContainsString('No retry.', $script);
        self::assertStringNotContainsString('gha-ssh-connect-probe', $script);
        self::assertSame(1, substr_count($script, "\nscp "));
        self::assertSame(1, substr_count($script, "\nssh "));
        self::assertDoesNotMatchRegularExpression('/\bwhile\b|\buntil\b/', $script);
    }

    public function testProbeSucceedsOnFirstConnection(): void
    {
        $result = $this->runProbe(['0']);

        self::assertSame(0, $result['exit']);
        self::assertSame("ssh_probe_attempt=1 result=ok\n", $result['stdout']);
        self::assertSame(1, $result['calls']);
        self::assertSame('', $result['sleeps']);
        self::assertSame('', $result['summary']);
        self::assertSame(['-o BatchMode=yes -o ConnectTimeout=20 -o ControlMaster=no -o ControlPath=none testlig-vds true'], $result['args']);
    }

    public function testProbeRetriesConnectionTimeoutsAndStopsWhenConnected(): void
    {
        $result = $this->runProbe(['timeout', 'timeout', '0']);

        self::assertSame(0, $result['exit']);
        self::assertSame(
            "ssh_probe_attempt=1 result=timeout\nssh_probe_attempt=2 result=timeout\nssh_probe_attempt=3 result=ok\n",
            $result['stdout'],
        );
        self::assertSame(3, $result['calls']);
        self::assertSame("30\n60\n", $result['sleeps']);
        self::assertSame('', $result['summary']);
        self::assertStringNotContainsString('secret-host.example', $result['stdout'].$result['stderr']);
    }

    public function testProbeFailsAfterFourAttemptsWithoutStartingUpload(): void
    {
        $result = $this->runProbe(['timeout', 'other', 'timeout', 'timeout', '0']);

        self::assertSame(1, $result['exit']);
        self::assertSame(
            "ssh_probe_attempt=1 result=timeout\nssh_probe_attempt=2 result=other\nssh_probe_attempt=3 result=timeout\nssh_probe_attempt=4 result=timeout\nssh_probe_result=failed\n",
            $result['stdout'],
        );
        self::assertSame(4, $result['calls']);
        self::assertSame("30\n60\n120\n", $result['sleeps']);
        self::assertSame("Sunucuya SSH bağlantısı 4 denemede kurulamadı; yükleme yapılmadı.\n", $result['summary']);
        self::assertStringNotContainsString('secret-host.example', $result['stdout'].$result['stderr'].$result['summary']);
    }

    /**
     * @param list<string> $outcomes each item is 0, timeout, or other
     *
     * @return array{exit:int, stdout:string, stderr:string, calls:int, sleeps:string, summary:string, args:list<string>}
     */
    private function runProbe(array $outcomes): array
    {
        $bash = $this->bashBinary();
        self::assertNotNull($bash, 'bash is required to run the SSH connection probe');

        $root = str_replace('\\', '/', sys_get_temp_dir()).'/ssh-connect-probe-'.bin2hex(random_bytes(4));
        mkdir($root.'/bin', 0777, true);
        file_put_contents($root.'/outcomes', implode("\n", $outcomes)."\n");
        file_put_contents($root.'/bin/ssh', <<<'BASH'
#!/usr/bin/env bash
dir="$(cd "$(dirname "$0")/.." && pwd)"
printf '%s\n' "$*" >> "$dir/ssh-args"
n=0
if [ -f "$dir/calls" ]; then n="$(cat "$dir/calls")"; fi
n=$((n + 1))
printf '%s' "$n" > "$dir/calls"
outcome="$(sed -n "${n}p" "$dir/outcomes")"
case "$outcome" in
  0) exit 0 ;;
  timeout)
    printf '%s\n' 'ssh: connect to host secret-host.example port 22: Connection timed out' >&2
    exit 255
    ;;
  *)
    printf '%s\n' 'ssh: connect to host secret-host.example port 22: Connection refused' >&2
    exit 255
    ;;
esac
BASH);
        file_put_contents($root.'/bin/sleep', <<<'BASH'
#!/usr/bin/env bash
dir="$(cd "$(dirname "$0")/.." && pwd)"
printf '%s\n' "$1" >> "$dir/sleeps"
exit 0
BASH);
        chmod($root.'/bin/ssh', 0755);
        chmod($root.'/bin/sleep', 0755);
        $summary = $root.'/summary.md';
        file_put_contents($summary, '');

        $script = $this->root().'/deploy/vds/gha-ssh-connect-probe.sh';
        $command = \sprintf(
            'export PATH=%s:"$PATH"; export GITHUB_STEP_SUMMARY=%s; bash %s',
            escapeshellarg($this->bashPath($bash, $root.'/bin')),
            escapeshellarg($this->bashPath($bash, $summary)),
            escapeshellarg($this->bashPath($bash, $script)),
        );

        $pipes = [];
        $process = proc_open([$bash, '-c', $command], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);

        $args = is_file($root.'/ssh-args') ? array_values(array_filter(explode("\n", str_replace("\r", '', (string) file_get_contents($root.'/ssh-args'))), static fn (string $line): bool => '' !== $line)) : [];

        return [
            'exit' => $exit,
            'stdout' => str_replace("\r", '', $stdout),
            'stderr' => $stderr,
            'calls' => is_file($root.'/calls') ? (int) file_get_contents($root.'/calls') : 0,
            'sleeps' => is_file($root.'/sleeps') ? str_replace("\r", '', (string) file_get_contents($root.'/sleeps')) : '',
            'summary' => str_replace("\r", '', (string) file_get_contents($summary)),
            'args' => $args,
        ];
    }

    private function read(string $relative): string
    {
        $text = file_get_contents($this->root().'/'.$relative);
        self::assertIsString($text, $relative);

        return str_replace("\r\n", "\n", $text);
    }

    private function root(): string
    {
        return \dirname(__DIR__, 2);
    }

    private function bashPath(string $bash, string $path): string
    {
        $path = str_replace('\\', '/', $path);
        if (1 !== preg_match('#^([A-Za-z]):/(.*)$#', $path, $matches)) {
            return $path;
        }
        $suffix = strtolower($matches[1]).'/'.$matches[2];
        $output = [];
        exec(escapeshellarg($bash).' -c '.escapeshellarg('if [ -d /mnt/c ]; then echo mnt; else echo unix; fi'), $output);

        return str_contains(implode('', $output), 'mnt') ? '/mnt/'.$suffix : '/'.$suffix;
    }

    private function bashBinary(): ?string
    {
        $git = 'C:\\Program Files\\Git\\bin\\bash.exe';
        if (is_file($git)) {
            return $git;
        }

        return 'bash';
    }
}
