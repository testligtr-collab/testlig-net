<?php

declare(strict_types=1);

namespace App\Tests\Ops;

use App\Homework\Pdf\HomeworkPdfStoragePaths;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ReleaseDeployScriptTest extends TestCase
{
    /** @var list<string> */
    private array $cleanupDirs = [];

    protected function tearDown(): void
    {
        foreach (array_reverse($this->cleanupDirs) as $dir) {
            $this->removeTree($dir);
        }
        $this->cleanupDirs = [];
        parent::tearDown();
    }

    public function testDeployScriptsHaveValidBashSyntaxAndProductionGuards(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('POSIX bash required for deploy script syntax and execution tests');
        }

        $root = \dirname(__DIR__, 2);
        foreach (['deploy/vds/release-deploy.sh', 'deploy/vds/bootstrap-layout.sh'] as $script) {
            $process = new Process(['bash', '-n', $root.'/'.$script]);
            $process->run();
            self::assertTrue($process->isSuccessful(), $script.': '.$process->getErrorOutput());
        }

        $deployYml = (string) file_get_contents($root.'/.github/workflows/deploy.yml');
        $ghaOnce = (string) file_get_contents($root.'/deploy/vds/gha-deploy-once.sh');
        $deployScript = (string) file_get_contents($root.'/deploy/vds/release-deploy.sh');
        self::assertStringNotContainsString('TESTLIG_RELEASE_SITE_ROOT', $deployYml);
        self::assertStringNotContainsString('TESTLIG_RELEASE_SITE_ROOT', $ghaOnce);
        foreach (['TESTLIG_RELEASE_LSWSCTRL', 'TESTLIG_RELEASE_OLS_INTERVAL', 'TESTLIG_RELEASE_OLS_BUDGET', 'TESTLIG_RELEASE_OLS_STOP_BUDGET', 'TESTLIG_RELEASE_CRON_FILE'] as $fixtureVar) {
            self::assertStringNotContainsString($fixtureVar, $deployYml);
            self::assertStringNotContainsString($fixtureVar, $ghaOnce);
        }
        self::assertStringContainsString('"$LSWSCTRL" restart', $deployScript);
        self::assertStringContainsString('ols_restart=skipped', $deployScript);
        self::assertStringNotContainsString('lswsctrl stop >/dev/null', $deployScript);
        self::assertStringContainsString('recycle_site_lsphp', $deployScript);
        self::assertStringContainsString('each_matching_site_lsphp', $deployScript);
        self::assertStringContainsString('log_lsphp_inventory', $deployScript);
        self::assertStringContainsString('lsphp_seen pid=', $deployScript);
        self::assertStringContainsString('lsphp_recycle=no_match', $deployScript);
        self::assertStringContainsString('lsphp_recycle=done', $deployScript);
        self::assertStringContainsString('local release SHA still mismatched after OLS recycle; rolled back', $deployScript);
        self::assertStringNotContainsString('WARNING local_release_mismatch', $deployScript);
        self::assertStringContainsString('local_release_observed=', $deployScript);
        self::assertLessThan(strpos($deployScript, 'health check'), strpos($deployScript, 'ols_restart_status='));
        self::assertStringContainsString('External revision (served release over HTTPS)', $deployYml);
        self::assertStringContainsString('timeout-minutes: 22', $deployYml);
    }

    public function testReleaseDeployPreservesDurablePdfsAcrossSevenReleasesAndPrunesOldReleases(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('POSIX bash + symlinks required for release-deploy test');
        }

        $repoRoot = \dirname(__DIR__, 2);
        $tmpRoot = $this->tempDir('hwpdf-deploy');
        $siteRoot = $tmpRoot.'/site';
        $binDir = $tmpRoot.'/bin';
        $payloadDir = $tmpRoot.'/payload';
        $tarball = $tmpRoot.'/release.tar.gz';

        self::assertTrue(mkdir($siteRoot.'/shared/var/log', 0755, true));
        self::assertTrue(mkdir($siteRoot.'/shared/public/uploads', 0755, true));
        self::assertTrue(mkdir($siteRoot.'/releases', 0755, true));
        self::assertTrue(mkdir($siteRoot.'/cron.d', 0755, true));
        self::assertTrue(mkdir($binDir, 0755, true));
        self::assertTrue(mkdir($payloadDir.'/var', 0755, true));
        self::assertTrue(mkdir($payloadDir.'/public', 0755, true));
        self::assertTrue(mkdir($payloadDir.'/bin', 0755, true));

        file_put_contents($siteRoot.'/shared/.env.local', "APP_ENV=prod\nHOMEWORK_PDF_UPLOAD_ENABLED=0\n");
        file_put_contents($payloadDir.'/composer.json', '{"name":"test/app"}');
        file_put_contents($payloadDir.'/bin/console', "<?php\n");

        // Pre-existing release with legacy PDF inside release dir -> must migrate to shared/var/homework-pdf.
        $legacyRelease = $siteRoot.'/releases/20260101000000-000000000000';
        self::assertTrue(mkdir($legacyRelease.'/var/homework-pdf', 0700, true));
        $legacyFile = '11111111111111111111111111111111.bin';
        file_put_contents($legacyRelease.'/var/homework-pdf/'.$legacyFile, 'legacy-pdf-bytes');
        touch($legacyRelease, 1_700_000_000);
        self::assertTrue(symlink($legacyRelease, $siteRoot.'/app'));

        // Stub php, composer, runuser, and curl for isolated non-root bash execution.
        $this->writeExecutable($binDir.'/php', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($binDir.'/composer', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($binDir.'/runuser', "#!/usr/bin/env bash\nwhile [[ \$# -gt 0 && \$1 != \"--\" ]]; do shift; done\n[[ \"\${1:-}\" == \"--\" ]] && shift\n\"\$@\"\n");
        $this->writeExecutable($binDir.'/curl', "#!/usr/bin/env bash\nout=''\nwhile [[ \$# -gt 0 ]]; do\n  if [[ \"\$1\" == \"-o\" ]]; then out=\"\$2\"; shift 2; continue; fi\n  shift\ndone\n[[ -n \"\$out\" ]] && printf '{\"status\":\"ok\"}' > \"\$out\"\nprintf '200'\n");

        $tar = new Process(['tar', '-czf', $tarball, '-C', $payloadDir, '.']);
        $tar->run();
        self::assertTrue($tar->isSuccessful(), $tar->getErrorOutput());

        $user = trim((string) (new Process(['id', '-un']))->mustRun()->getOutput());
        $group = trim((string) (new Process(['id', '-gn']))->mustRun()->getOutput());

        $basePath = getenv('PATH');
        $effectivePath = $binDir.':'.(\is_string($basePath) && '' !== $basePath ? $basePath : '/usr/local/bin:/usr/bin:/bin');

        $newSharedFile = '22222222222222222222222222222222.bin';
        for ($i = 1; $i <= 7; ++$i) {
            $sha = str_pad(dechex($i), 40, 'a', \STR_PAD_RIGHT);
            $process = new Process(
                ['bash', $repoRoot.'/deploy/vds/release-deploy.sh', $sha, $tarball],
                null,
                [
                    'PATH' => $effectivePath,
                    'TESTLIG_RELEASE_SITE_ROOT' => $siteRoot,
                    'TESTLIG_RELEASE_CRON_FILE' => $siteRoot.'/cron.d/testlig',
                    'APP_USER' => $user,
                    'APP_GROUP' => $group,
                    'PHP_BIN' => $binDir.'/php',
                    'COMPOSER_BIN' => $binDir.'/composer',
                    'HEALTH_URL' => 'https://127.0.0.1/healthz',
                ],
            );
            $process->run();
            self::assertTrue($process->isSuccessful(), 'Deploy '.$i.' failed: '.$process->getOutput().' / '.$process->getErrorOutput());

            // Ensure strictly increasing timestamps on release dirs so KEEP_RELEASES=5 prune order is deterministic.
            clearstatcache(true);
            $target = realpath($siteRoot.'/app');
            self::assertIsString($target);
            self::assertStringEndsWith('-'.substr($sha, 0, 12), $target);
            touch($target, 1_700_001_000 + ($i * 10));

            if (1 === $i) {
                $durableRoot = $siteRoot.'/shared/var/homework-pdf';
                self::assertDirectoryExists($durableRoot);
                self::assertFileExists($durableRoot.'/'.$legacyFile);
                self::assertSame('legacy-pdf-bytes', file_get_contents($durableRoot.'/'.$legacyFile));
                file_put_contents($durableRoot.'/'.$newSharedFile, 'new-shared-pdf-bytes');
                chmod($durableRoot.'/'.$newSharedFile, 0600);
            }
        }

        // Scheduled jobs are written once per deploy, through the app link, as APP_USER.
        $cron = (string) file_get_contents($siteRoot.'/cron.d/testlig');
        self::assertSame(0644, fileperms($siteRoot.'/cron.d/testlig') & 0777);
        self::assertStringContainsString('15 3 * * * '.$user.' flock -n /tmp/testlig-reports-rebuild.lock', $cron);
        self::assertStringContainsString('app:reports:rebuild --env=prod --no-interaction', $cron);
        self::assertStringContainsString('45 3 * * * '.$user.' flock -n /tmp/testlig-personal-workspace-purge.lock', $cron);
        self::assertStringContainsString('app:personal-workspace:purge --apply --env=prod --no-interaction', $cron);
        self::assertStringContainsString('10 4 * * * '.$user.' flock -n /tmp/testlig-db-backup.lock', $cron);
        self::assertStringContainsString('app:backup:database --env=prod --no-interaction', $cron);
        self::assertStringContainsString('/var/backups ', $cron);
        self::assertStringContainsString('40 4 1 * * '.$user.' flock -n /tmp/testlig-db-backup-verify.lock', $cron);
        self::assertStringContainsString('app:backup:verify --env=prod --no-interaction', $cron);
        self::assertStringContainsString('40 8 * * * '.$user.' flock -n /tmp/testlig-email-digest.lock', $cron);
        self::assertStringContainsString('app:notifications:email-digest --env=prod --no-interaction', $cron);
        self::assertStringContainsString('30 7 * * * '.$user.' flock -n /tmp/testlig-ops-health.lock', $cron);
        self::assertStringContainsString('app:ops:health-check --notify --env=prod --no-interaction', $cron);
        self::assertStringContainsString('20 3 * * * '.$user.' flock -n /tmp/testlig-guest-exam-purge.lock', $cron);
        self::assertStringContainsString('app:guest-exam:purge --env=prod --no-interaction', $cron);
        self::assertStringContainsString('50 3 * * 0 '.$user.' flock -n /tmp/testlig-notification-prune.lock', $cron);
        self::assertStringContainsString('app:notifications:prune --env=prod --no-interaction', $cron);
        self::assertStringContainsString('10 9 * * * '.$user.' flock -n /tmp/testlig-trial-remind.lock', $cron);
        self::assertStringContainsString('app:trial:remind --env=prod --no-interaction', $cron);
        self::assertStringContainsString('10 9 * * 1 '.$user.' flock -n /tmp/testlig-parent-weekly.lock', $cron);
        self::assertStringContainsString('app:parent:weekly-email --env=prod --no-interaction', $cron);
        self::assertStringNotContainsString('--dry-run', $cron);
        self::assertStringContainsString('cd '.$siteRoot.'/app && ', $cron);
        self::assertSame([], glob($siteRoot.'/cron.d/.testlig.*') ?: []);

        // Legacy release + early releases were pruned (only 5 kept).
        $remainingReleases = glob($siteRoot.'/releases/*', \GLOB_ONLYDIR) ?: [];
        self::assertCount(5, $remainingReleases);
        self::assertDirectoryDoesNotExist($legacyRelease);

        // Durable & quarantine directories survive outside releases/ with 0700 and intact 0600 objects.
        $durableDir = $siteRoot.'/shared/var/homework-pdf';
        $quarantineDir = $siteRoot.'/shared/var/homework-pdf-quarantine';
        self::assertDirectoryExists($durableDir);
        self::assertDirectoryExists($quarantineDir);
        self::assertSame(0700, fileperms($durableDir) & 0777);
        self::assertSame(0700, fileperms($quarantineDir) & 0777);
        self::assertSame(0600, fileperms($durableDir.'/'.$legacyFile) & 0777);
        self::assertSame(0600, fileperms($durableDir.'/'.$newSharedFile) & 0777);
        self::assertSame('legacy-pdf-bytes', file_get_contents($durableDir.'/'.$legacyFile));
        self::assertSame('new-shared-pdf-bytes', file_get_contents($durableDir.'/'.$newSharedFile));

        // Active release must symlink var/log and public/uploads, NEVER var/homework-pdf.
        clearstatcache(true);
        $activeRelease = realpath($siteRoot.'/app');
        self::assertIsString($activeRelease);
        self::assertStringEndsWith('-7aaaaaaaaaaa', $activeRelease);
        self::assertDirectoryExists($activeRelease);
        self::assertTrue(is_link($activeRelease.'/var/log'));
        self::assertTrue(is_link($activeRelease.'/public/uploads'));
        self::assertFalse(is_link($activeRelease.'/var/homework-pdf'));

        $paths = new HomeworkPdfStoragePaths($durableDir, $quarantineDir, $siteRoot.'/app');
        self::assertTrue($paths->isSafeDurableDirectoryReady());
        self::assertTrue($paths->isSafeQuarantineDirectoryReady());

        $unsafePaths = new HomeworkPdfStoragePaths('', '', $siteRoot.'/app');
        self::assertFalse($unsafePaths->isSafeDurableDirectoryReady());
    }

    public function testDeployAdoptsPdfsFromEveryOlderReleaseAndKeepsIdenticalDuplicates(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('POSIX bash + symlinks required for release-deploy test');
        }

        [$siteRoot, $tarball, $env] = $this->deployFixture();
        $durable = $siteRoot.'/shared/var/homework-pdf';
        self::assertTrue(mkdir($durable, 0700, true));

        $oldest = $siteRoot.'/releases/20260101000000-000000000001';
        $previous = $siteRoot.'/releases/20260102000000-000000000002';
        foreach ([$oldest, $previous] as $release) {
            self::assertTrue(mkdir($release.'/var/homework-pdf', 0700, true));
        }
        // Only the oldest (non-active) release holds this PDF: a "previous release only" copy would lose it on prune.
        file_put_contents($oldest.'/var/homework-pdf/'.str_repeat('a', 32).'.bin', 'only-in-oldest');
        // Same bytes in an older release and shared: identical duplicate, not a conflict.
        file_put_contents($oldest.'/var/homework-pdf/'.str_repeat('b', 32).'.bin', 'same-bytes');
        file_put_contents($durable.'/'.str_repeat('b', 32).'.bin', 'same-bytes');
        file_put_contents($previous.'/var/homework-pdf/'.str_repeat('c', 32).'.bin', 'only-in-previous');
        // Not a durable store key: left alone, never copied or deleted.
        file_put_contents($previous.'/var/homework-pdf/notes.txt', 'operator note');
        touch($oldest, 1_700_000_000);
        touch($previous, 1_700_000_100);
        self::assertTrue(symlink($previous, $siteRoot.'/app'));

        $process = new Process(['bash', \dirname(__DIR__, 2).'/deploy/vds/release-deploy.sh', str_repeat('d', 40), $tarball], null, $env);
        $process->run();
        self::assertTrue($process->isSuccessful(), $process->getOutput().' / '.$process->getErrorOutput());
        self::assertStringContainsString('homework PDF migration: copied=2 identical=1 skipped=1', $process->getOutput());

        self::assertSame('only-in-oldest', file_get_contents($durable.'/'.str_repeat('a', 32).'.bin'));
        self::assertSame('same-bytes', file_get_contents($durable.'/'.str_repeat('b', 32).'.bin'));
        self::assertSame('only-in-previous', file_get_contents($durable.'/'.str_repeat('c', 32).'.bin'));
        self::assertFileDoesNotExist($durable.'/notes.txt');
        // Copy-only: source PDFs and the foreign file are untouched.
        self::assertFileExists($oldest.'/var/homework-pdf/'.str_repeat('a', 32).'.bin');
        self::assertFileExists($previous.'/var/homework-pdf/notes.txt');
    }

    public function testDeployAbortsBeforeActivationWhenAPdfConflictsWithSharedStorage(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('POSIX bash + symlinks required for release-deploy test');
        }

        [$siteRoot, $tarball, $env] = $this->deployFixture();
        $durable = $siteRoot.'/shared/var/homework-pdf';
        self::assertTrue(mkdir($durable, 0700, true));
        $active = $siteRoot.'/releases/20260101000000-000000000001';
        self::assertTrue(mkdir($active.'/var/homework-pdf', 0700, true));
        $key = str_repeat('e', 32).'.bin';
        file_put_contents($active.'/var/homework-pdf/'.$key, 'release-bytes');
        file_put_contents($durable.'/'.$key, 'DIFFERENT-shared-bytes');
        self::assertTrue(symlink($active, $siteRoot.'/app'));

        $process = new Process(['bash', \dirname(__DIR__, 2).'/deploy/vds/release-deploy.sh', str_repeat('f', 40), $tarball], null, $env);
        $process->run();

        self::assertFalse($process->isSuccessful());
        self::assertStringContainsString('differs between', $process->getErrorOutput());
        self::assertStringContainsString('release not activated', $process->getErrorOutput());
        // Nothing was switched, overwritten or deleted.
        self::assertSame($active, realpath($siteRoot.'/app'));
        self::assertSame('DIFFERENT-shared-bytes', file_get_contents($durable.'/'.$key));
        self::assertSame('release-bytes', file_get_contents($active.'/var/homework-pdf/'.$key));
        self::assertSame([$active], glob($siteRoot.'/releases/*', \GLOB_ONLYDIR) ?: []);
    }

    public function testSuccessfulRestartDoesNotStopOrStartAndLogsRestartOutput(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('POSIX bash + symlinks required for release-deploy test');
        }

        [$siteRoot, $tarball, $env, $previous, $lswsLog] = $this->olsDeployFixture('match');
        $sha = str_repeat('a', 40);
        $process = new Process(['bash', \dirname(__DIR__, 2).'/deploy/vds/release-deploy.sh', $sha, $tarball], null, $env);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getOutput().' / '.$process->getErrorOutput());
        self::assertStringContainsString('ols_restart_status=0', $process->getOutput());
        self::assertStringContainsString('ols_restart_output=[OK] Send SIGUSR1 to fixture', $process->getOutput());
        self::assertStringContainsString('local_release_observed='.$sha, $process->getOutput());
        self::assertStringContainsString('local_release_wait_s=0', $process->getOutput());
        self::assertStringNotContainsString('ols_stop_status=', $process->getOutput());
        self::assertStringNotContainsString('WARNING local_release_mismatch', $process->getOutput());
        self::assertStringContainsString('[deploy] OK release=', $process->getOutput());
        self::assertSame("restart\n", (string) file_get_contents($lswsLog));
        self::assertNotSame($previous, realpath($siteRoot.'/app'));
    }

    public function testStaleReleaseAfterRestartFallsBackToStopStartOnce(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('POSIX bash + symlinks required for release-deploy test');
        }

        [$siteRoot, $tarball, $env, $previous, $lswsLog] = $this->olsDeployFixture('stale-until-start');
        $sha = str_repeat('b', 40);
        $process = new Process(['bash', \dirname(__DIR__, 2).'/deploy/vds/release-deploy.sh', $sha, $tarball], null, $env);
        $process->setTimeout(30);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getOutput().' / '.$process->getErrorOutput());
        self::assertStringContainsString('ols_restart_output=[OK] Send SIGUSR1 to fixture', $process->getOutput());
        self::assertStringContainsString('ols_stop_status=0', $process->getOutput());
        self::assertStringContainsString('lsphp_seen_logged=', $process->getOutput());
        self::assertStringContainsString('lsphp_recycle=no_match', $process->getOutput());
        self::assertStringContainsString('lsphp_recycle=done', $process->getOutput());
        self::assertStringContainsString('ols_start_status=0', $process->getOutput());
        self::assertStringContainsString('local_release_observed='.$sha, $process->getOutput());
        self::assertStringNotContainsString('WARNING local_release_mismatch', $process->getOutput());
        self::assertSame("restart\nstop\nstatus\nlsphp-recycle\nstart\n", (string) file_get_contents($lswsLog));
        self::assertNotSame($previous, realpath($siteRoot.'/app'));
    }

    public function testStaleReleaseClearsAfterLsphpRecycle(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('POSIX bash + symlinks required for release-deploy test');
        }

        [$siteRoot, $tarball, $env, $previous, $lswsLog] = $this->olsDeployFixture('stale-until-recycle');
        $sha = str_repeat('d', 40);
        $process = new Process(['bash', \dirname(__DIR__, 2).'/deploy/vds/release-deploy.sh', $sha, $tarball], null, $env);
        $process->setTimeout(30);
        $process->run();

        self::assertTrue($process->isSuccessful(), $process->getOutput().' / '.$process->getErrorOutput());
        self::assertStringContainsString('ols_stop_status=0', $process->getOutput());
        self::assertStringContainsString('lsphp_seen_logged=', $process->getOutput());
        self::assertStringContainsString('lsphp_recycle=no_match', $process->getOutput());
        self::assertStringContainsString('lsphp_recycle=done', $process->getOutput());
        self::assertStringContainsString('local_release_observed='.$sha, $process->getOutput());
        self::assertStringNotContainsString('WARNING local_release_mismatch', $process->getOutput());
        self::assertSame("restart\nstop\nstatus\nlsphp-recycle\nstart\n", (string) file_get_contents($lswsLog));
        self::assertNotSame($previous, realpath($siteRoot.'/app'));
        self::assertSame($sha, trim((string) file_get_contents($siteRoot.'/shared/CURRENT_REVISION')));
    }

    public function testPersistentStaleReleaseFailsAndRollsBack(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('POSIX bash + symlinks required for release-deploy test');
        }

        [$siteRoot, $tarball, $env, $previous, $lswsLog] = $this->olsDeployFixture('always-stale');
        $sha = str_repeat('c', 40);
        $process = new Process(['bash', \dirname(__DIR__, 2).'/deploy/vds/release-deploy.sh', $sha, $tarball], null, $env);
        $process->setTimeout(30);
        $process->run();

        self::assertFalse($process->isSuccessful());
        self::assertStringContainsString('lsphp_seen_logged=', $process->getOutput());
        self::assertStringContainsString('lsphp_recycle=no_match', $process->getOutput());
        self::assertStringContainsString('lsphp_recycle=done', $process->getOutput());
        self::assertStringContainsString('local_release_mismatch after lsphp recycle; rolling back', $process->getOutput());
        self::assertStringContainsString('rollback -> '.$previous, $process->getOutput());
        self::assertStringContainsString('local release SHA still mismatched after OLS recycle; rolled back', $process->getErrorOutput());
        self::assertStringNotContainsString('[deploy] OK release=', $process->getOutput());
        self::assertStringNotContainsString('WARNING local_release_mismatch', $process->getOutput());
        self::assertSame("restart\nstop\nstatus\nlsphp-recycle\nstart\n", (string) file_get_contents($lswsLog));
        self::assertSame($previous, realpath($siteRoot.'/app'));
        self::assertFileDoesNotExist($siteRoot.'/shared/CURRENT_REVISION');
    }

    public function testHealthFailureAfterRestartStillRollsBack(): void
    {
        if ('\\' === \DIRECTORY_SEPARATOR) {
            self::markTestSkipped('POSIX bash + symlinks required for release-deploy test');
        }

        [$siteRoot, $tarball, $env, $previous, $lswsLog] = $this->olsDeployFixture('match', true);
        $process = new Process(['bash', \dirname(__DIR__, 2).'/deploy/vds/release-deploy.sh', str_repeat('e', 40), $tarball], null, $env);
        $process->run();

        self::assertFalse($process->isSuccessful());
        self::assertStringContainsString('ols_restart_status=0', $process->getOutput());
        self::assertStringContainsString('health failed code=500', $process->getOutput());
        self::assertStringContainsString('rollback -> '.$previous, $process->getOutput());
        self::assertStringContainsString('health check failed after switch; rolled back', $process->getErrorOutput());
        self::assertSame($previous, realpath($siteRoot.'/app'));
        self::assertSame("restart\n", (string) file_get_contents($lswsLog));
        self::assertFileDoesNotExist($siteRoot.'/shared/CURRENT_REVISION');
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, string>}
     */
    private function deployFixture(): array
    {
        $tmpRoot = $this->tempDir('hwpdf-deploy');
        $siteRoot = $tmpRoot.'/site';
        $binDir = $tmpRoot.'/bin';
        $payloadDir = $tmpRoot.'/payload';
        $tarball = $tmpRoot.'/release.tar.gz';

        foreach ([$siteRoot.'/shared/var/log', $siteRoot.'/shared/public/uploads', $siteRoot.'/releases', $binDir, $payloadDir.'/var', $payloadDir.'/public', $payloadDir.'/bin'] as $dir) {
            self::assertTrue(mkdir($dir, 0755, true));
        }
        file_put_contents($siteRoot.'/shared/.env.local', "APP_ENV=prod\nHOMEWORK_PDF_UPLOAD_ENABLED=0\n");
        file_put_contents($payloadDir.'/composer.json', '{"name":"test/app"}');
        file_put_contents($payloadDir.'/bin/console', "<?php\n");

        $this->writeExecutable($binDir.'/php', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($binDir.'/composer', "#!/usr/bin/env bash\nexit 0\n");
        $this->writeExecutable($binDir.'/runuser', "#!/usr/bin/env bash\nwhile [[ \$# -gt 0 && \$1 != \"--\" ]]; do shift; done\n[[ \"\${1:-}\" == \"--\" ]] && shift\n\"\$@\"\n");
        $this->writeExecutable($binDir.'/curl', "#!/usr/bin/env bash\nout=''\nwhile [[ \$# -gt 0 ]]; do\n  if [[ \"\$1\" == \"-o\" ]]; then out=\"\$2\"; shift 2; continue; fi\n  shift\ndone\n[[ -n \"\$out\" ]] && printf '{\"status\":\"ok\"}' > \"\$out\"\nprintf '200'\n");

        $tar = new Process(['tar', '-czf', $tarball, '-C', $payloadDir, '.']);
        $tar->mustRun();

        $basePath = getenv('PATH');

        return [$siteRoot, $tarball, [
            'PATH' => $binDir.':'.(\is_string($basePath) && '' !== $basePath ? $basePath : '/usr/local/bin:/usr/bin:/bin'),
            'TESTLIG_RELEASE_SITE_ROOT' => $siteRoot,
            'TESTLIG_RELEASE_CRON_FILE' => $siteRoot.'/cron.d/testlig',
            'APP_USER' => trim((new Process(['id', '-un']))->mustRun()->getOutput()),
            'APP_GROUP' => trim((new Process(['id', '-gn']))->mustRun()->getOutput()),
            'PHP_BIN' => $binDir.'/php',
            'COMPOSER_BIN' => $binDir.'/composer',
            'HEALTH_URL' => 'https://127.0.0.1/healthz',
        ]];
    }

    /**
     * @return array{0: string, 1: string, 2: array<string, string>, 3: string, 4: string}
     */
    private function olsDeployFixture(string $releaseMode, bool $healthFail = false): array
    {
        [$siteRoot, $tarball, $env] = $this->deployFixture();
        $previous = $siteRoot.'/releases/20260101000000-000000000001';
        self::assertTrue(mkdir($previous, 0755, true));
        self::assertTrue(symlink($previous, $siteRoot.'/app'));

        $binDir = \dirname($env['PHP_BIN']);
        $lswsLog = $binDir.'/lsws.log';
        $lswsState = $binDir.'/lsws.state';
        file_put_contents($lswsState, "running\n");
        $this->writeExecutable($binDir.'/lswsctrl', <<<'BASH'
#!/usr/bin/env bash
printf '%s\n' "$1" >> "$TESTLIG_LSWS_LOG"
case "$1" in
  restart)
    printf '%s\n' '[OK] Send SIGUSR1 to fixture'
    exit 0
    ;;
  stop)
    printf 'stopped\n' > "$TESTLIG_LSWS_STATE"
    printf '%s\n' 'stop-ok'
    exit 0
    ;;
  start)
    printf 'running\n' > "$TESTLIG_LSWS_STATE"
    printf '%s\n' 'start-ok'
    exit 0
    ;;
  status)
    if [[ -f "$TESTLIG_LSWS_STATE" ]] && grep -qx stopped "$TESTLIG_LSWS_STATE"; then
      printf '%s\n' 'litespeed is not running'
    else
      printf '%s\n' 'litespeed is running with PID 1.'
    fi
    exit 0
    ;;
esac
exit 0
BASH);
        $healthCode = $healthFail ? '500' : '200';
        $this->writeExecutable($binDir.'/curl', str_replace(
            ['__HEALTH_CODE__', '__RELEASE_MODE__'],
            [$healthCode, $releaseMode],
            <<<'BASH'
#!/usr/bin/env bash
out=''
dump_headers=0
url=''
prev=''
for arg in "$@"; do
  if [[ "$prev" == "-o" ]]; then out="$arg"; fi
  if [[ "$arg" == "-D" ]]; then dump_headers=1; fi
  case "$arg" in
    http*) url="$arg" ;;
  esac
  prev="$arg"
done
if [[ "$url" == *healthz* ]]; then
  if [[ -n "$out" && "$out" != /dev/null ]]; then
    printf '{"status":"ok"}' > "$out"
  fi
  printf '__HEALTH_CODE__'
  exit 0
fi
observed='ffffffffffffffffffffffffffffffffffffffff'
if [[ "__RELEASE_MODE__" == "match" ]]; then
  observed="$(tr -d '[:space:]' < "$TESTLIG_RELEASE_SITE_ROOT/app/REVISION")"
elif [[ "__RELEASE_MODE__" == "stale-until-start" ]] && grep -qx start "$TESTLIG_LSWS_LOG" 2>/dev/null; then
  observed="$(tr -d '[:space:]' < "$TESTLIG_RELEASE_SITE_ROOT/app/REVISION")"
elif [[ "__RELEASE_MODE__" == "stale-until-recycle" ]] && grep -qx lsphp-recycle "$TESTLIG_LSWS_LOG" 2>/dev/null; then
  observed="$(tr -d '[:space:]' < "$TESTLIG_RELEASE_SITE_ROOT/app/REVISION")"
fi
if [[ "$dump_headers" == 1 ]]; then
  printf 'HTTP/1.1 200\r\n'
  printf 'X-Testlig-Release: %s\r\n' "$observed"
  printf '\r\n'
fi
if [[ -n "$out" && "$out" != /dev/null ]]; then
  printf '{"status":"ok"}' > "$out"
fi
printf '200'
exit 0
BASH,
        ));

        $env['TESTLIG_RELEASE_LSWSCTRL'] = $binDir.'/lswsctrl';
        $env['TESTLIG_RELEASE_OLS_INTERVAL'] = '1';
        $env['TESTLIG_RELEASE_OLS_BUDGET'] = '2';
        $env['TESTLIG_RELEASE_OLS_STOP_BUDGET'] = '2';
        $env['TESTLIG_LSWS_LOG'] = $lswsLog;
        $env['TESTLIG_LSWS_STATE'] = $lswsState;

        $previousReal = realpath($previous);
        self::assertIsString($previousReal);

        return [$siteRoot, $tarball, $env, $previousReal, $lswsLog];
    }

    private function writeExecutable(string $path, string $content): void
    {
        file_put_contents($path, $content);
        chmod($path, 0755);
    }

    private function tempDir(string $prefix): string
    {
        $dir = sys_get_temp_dir().\DIRECTORY_SEPARATOR.$prefix.'-'.bin2hex(random_bytes(4));
        self::assertTrue(mkdir($dir, 0700));
        $this->cleanupDirs[] = $dir;

        return $dir;
    }

    private function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            @unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $this->removeTree($path.\DIRECTORY_SEPARATOR.$entry);
        }
        @rmdir($path);
    }
}
