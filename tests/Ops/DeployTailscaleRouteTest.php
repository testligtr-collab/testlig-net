<?php

declare(strict_types=1);

namespace App\Tests\Ops;

use PHPUnit\Framework\TestCase;

/**
 * SSH to the VDS can go over Tailscale when the hosting firewall drops GitHub's
 * changing runner addresses. The pinned host key stays the trust anchor.
 */
final class DeployTailscaleRouteTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = \dirname(__DIR__, 2);
    }

    public function testTailscaleJoinIsEphemeralTaggedAndKeepsTheSecretOffTheCommandLine(): void
    {
        $script = (string) file_get_contents($this->root.'/deploy/vds/gha-tailscale-up.sh');

        self::assertStringContainsString('ephemeral=true', $script);
        self::assertStringContainsString('--advertise-tags=tag:ci', $script);
        self::assertStringContainsString('--auth-key="file:${key_file}"', $script);
        self::assertStringContainsString('--accept-routes=false', $script);
        self::assertStringContainsString('--accept-dns=false', $script);
        self::assertStringContainsString("trap 'rm -f \"\$key_file\"' EXIT", $script);
        self::assertStringContainsString('https://pkgs.tailscale.com/stable/ubuntu/', $script);
        preg_match_all('/^.*\$\{?TS_OAUTH_SECRET.*$/m', $script, $uses);
        foreach ($uses[0] as $line) {
            self::assertTrue(
                str_contains($line, '> "$key_file"') || str_starts_with(trim($line), 'case ') || str_starts_with(trim($line), ': '),
                $line,
            );
        }
        self::assertStringNotContainsString('set -x', $script);
        self::assertDoesNotMatchRegularExpression('/\bssh\s/', $script);
    }

    public function testSshConfigKeepsThePinnedHostKeyOnTheTailscaleRoute(): void
    {
        $config = (string) file_get_contents($this->root.'/deploy/vds/gha-ssh-config.sh');

        self::assertStringContainsString('HostName ${SSH_TARGET}', $config);
        self::assertStringContainsString('HostKeyAlias ${VDS_HOST}', $config);
        self::assertStringContainsString('gha-tailscale-up.sh', $config);
        self::assertStringContainsString('100\\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])', $config);
        self::assertStringContainsString('StrictHostKeyChecking yes', $config);
    }

    public function testEverySshWorkflowPassesTheOptionalTailscaleSecrets(): void
    {
        $seen = 0;
        foreach (glob($this->root.'/.github/workflows/*.yml') ?: [] as $path) {
            $text = (string) file_get_contents($path);
            $configs = substr_count($text, 'VDS_SSH_KNOWN_HOSTS: ${{ secrets.VDS_SSH_KNOWN_HOSTS }}');
            if (0 === $configs) {
                continue;
            }
            ++$seen;
            self::assertGreaterThanOrEqual($configs, substr_count($text, 'TS_OAUTH_SECRET: ${{ secrets.TS_OAUTH_SECRET }}'), $path);
            self::assertGreaterThanOrEqual($configs, substr_count($text, 'VDS_TAILSCALE_HOST: ${{ secrets.VDS_TAILSCALE_HOST }}'), $path);
        }
        self::assertGreaterThanOrEqual(19, $seen);
    }

    public function testWithoutTheSecretTheDirectRouteIsWrittenAsBefore(): void
    {
        $config = $this->runConfig([]);

        self::assertSame(0, $config['code'], $config['output']);
        self::assertStringContainsString('ssh_route=direct', $config['output']);
        self::assertStringContainsString('HostName 212.87.197.196', $config['ssh_config']);
        self::assertStringNotContainsString('HostKeyAlias', $config['ssh_config']);
    }

    public function testATailscaleSecretWithoutAValidTailnetAddressStopsBeforeJoining(): void
    {
        foreach (['', '212.87.197.196', '100.200.1.1', '10.0.0.1'] as $host) {
            $config = $this->runConfig(['TS_OAUTH_SECRET' => 'tskey-client-test', 'VDS_TAILSCALE_HOST' => $host]);

            self::assertNotSame(0, $config['code'], $host);
            self::assertStringNotContainsString('tailscale_joined', $config['output'], $host);
            self::assertStringNotContainsString('tskey-client-test', $config['output'], $host);
        }
    }

    /**
     * @param array<string, string> $extra
     *
     * @return array{code: int, output: string, ssh_config: string}
     */
    private function runConfig(array $extra): array
    {
        $home = sys_get_temp_dir().'/testlig-ts-'.bin2hex(random_bytes(4));
        mkdir($home, 0700, true);
        $bin = $home.'/bin';
        mkdir($bin);
        file_put_contents($bin.'/ssh-add', "#!/bin/sh\necho '256 SHA256:x test (ED25519)'\n");
        chmod($bin.'/ssh-add', 0755);
        $env = [
            'HOME' => $home,
            'PATH' => $bin.':/usr/bin:/bin',
            'SSH_AUTH_SOCK' => $home.'/agent.sock',
            'VDS_HOST' => '212.87.197.196',
            'VDS_USER' => 'deploy',
            'VDS_SSH_KNOWN_HOSTS' => '212.87.197.196 ssh-ed25519 AAAAtest',
        ] + $extra;
        $process = proc_open(['bash', $this->root.'/deploy/vds/gha-ssh-config.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($process);
        $sshConfig = is_file($home.'/.ssh/config') ? (string) file_get_contents($home.'/.ssh/config') : '';
        exec('rm -rf '.escapeshellarg($home));

        return ['code' => $code, 'output' => $output, 'ssh_config' => $sshConfig];
    }

    public function testHttpsChecksFollowTheTailscaleRouteOnlyWhenItIsUsed(): void
    {
        $workflow = (string) file_get_contents($this->root.'/.github/workflows/deploy.yml');
        $route = strpos($workflow, 'gha-tailscale-hosts.sh');
        $smoke = strpos($workflow, '- name: External smoke');
        $revision = strpos($workflow, '- name: External revision');
        self::assertNotFalse($route);
        self::assertNotFalse($smoke);
        self::assertNotFalse($revision);
        self::assertLessThan($smoke, $route, 'The route is set before the HTTPS checks.');

        $script = (string) file_get_contents($this->root.'/deploy/vds/gha-tailscale-hosts.sh');
        self::assertStringContainsString('testlig.net www.testlig.net', $script);
        self::assertStringContainsString('100\\.(6[4-9]|[7-9][0-9]|1[01][0-9]|12[0-7])', $script);
        self::assertStringNotContainsString('-k', $script);
        self::assertStringNotContainsString('--insecure', $script);
        self::assertDoesNotMatchRegularExpression('/(echo|printf)[^\n]*TS_OAUTH_SECRET/', $script);

        foreach ([[], ['TS_OAUTH_SECRET' => 'tskey-client-x', 'VDS_TAILSCALE_HOST' => '8.8.8.8']] as $env) {
            $process = proc_open(['bash', $this->root.'/deploy/vds/gha-tailscale-hosts.sh'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env + ['PATH' => '/usr/bin:/bin']);
            self::assertIsResource($process);
            $out = (string) stream_get_contents($pipes[1]).(string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);
            if ([] === $env) {
                self::assertSame(0, $code);
                self::assertStringContainsString('https_route=direct', $out);
            } else {
                self::assertNotSame(0, $code, 'A non-Tailscale address is refused before touching /etc/hosts.');
                self::assertStringNotContainsString('tskey-client-x', $out);
            }
        }
    }
}
