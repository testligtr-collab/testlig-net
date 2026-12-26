<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\AssessmentDelivery;
use App\GuestExam\ExamCodeEntry;
use App\GuestExam\GuestExamException;
use App\Tests\Support\AssessmentAttemptTestFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * M02 kodla sınav: a teacher's code lets a pupil without an account solve one active class
 * assignment; the teacher sees the result by name; a revoked code stops working.
 */
final class ExamCodeHttpTest extends WebTestCase
{
    use AssessmentAttemptTestFixtures;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupDeliveryFixtures();
        $this->em->getConnection()->executeStatement('DELETE FROM guest_exam_runs');
        $this->em->getConnection()->executeStatement('DELETE FROM exam_access_codes');
        $this->em->getConnection()->executeStatement('DELETE FROM platform_settings');
        $this->forgetPlatformSettings();
    }

    protected function tearDown(): void
    {
        if (isset($this->em)) {
            try {
                self::ensureKernelShutdown();
                self::bootKernel();
                $this->rebindDeliveryFixtures();
                $this->em->getConnection()->executeStatement('DELETE FROM guest_exam_runs');
                $this->em->getConnection()->executeStatement('DELETE FROM exam_access_codes');
                $this->em->getConnection()->executeStatement('DELETE FROM platform_settings');
                $this->cleanupDeliveryFixtures();
            } catch (\Throwable) {
            }
        }
        parent::tearDown();
    }

    private function entityManager(): EntityManagerInterface
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em;
    }

    private function forgetPlatformSettings(): void
    {
        $cache = static::getContainer()->get('cache.app');
        if ($cache instanceof \Symfony\Contracts\Cache\CacheInterface) {
            $cache->delete(\App\PlatformSettings\PlatformSettingsProvider::CACHE_KEY);
        }
    }

    public function testPupilSolvesWithTheTeachersCodeAndTheTeacherSeesTheName(): void
    {
        $fx = $this->activatedClassroomDelivery('excode1');
        $entry = static::getContainer()->get(ExamCodeEntry::class);
        self::assertInstanceOf(ExamCodeEntry::class, $entry);
        $delivery = $this->em->find(AssessmentDelivery::class, $fx['delivery']->getId());
        self::assertInstanceOf(AssessmentDelivery::class, $delivery);
        self::assertTrue($entry->supports($delivery));
        self::assertTrue($entry->isOpen($delivery));
        $code = $entry->issue($this->reloadUser($fx['teacher']->getId()), $delivery)->getCode();
        self::assertMatchesRegularExpression('/^[A-Z2-9]{3}-[A-Z2-9]{3}$/', $code);
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne("SELECT COUNT(*) FROM security_audit_events WHERE action = 'exam_access_code_issued'"));

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->forgetPlatformSettings();
        $client->request('GET', '/sinav-kodu');
        self::assertResponseStatusCodeSame(404, 'Off by default.');
        $this->em = $this->entityManager();
        $this->em->getConnection()->executeStatement(
            "INSERT INTO platform_settings (id, settings_key, maintenance_enabled, maintenance_message, banner_enabled, banner_text, banner_tone, feature_flags, version, created_at, updated_at)
             VALUES (UNHEX(REPLACE(UUID(), '-', '')), 'platform', 0, '', 0, '', 'info', ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())",
            [json_encode(['code_exam' => true], \JSON_THROW_ON_ERROR)],
        );
        $this->forgetPlatformSettings();
        self::ensureKernelShutdown();
        $client = static::createClient();
        $crawler = $client->request('GET', '/sinav-kodu');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $client->getResponse()->headers->get('Cache-Control'));
        $token = (string) $crawler->filter('[data-testid="code-exam-enter"] input[name="_token"]')->attr('value');

        $client->request('POST', '/sinav-kodu', ['_token' => $token, 'code' => 'ZZZ-ZZZ', 'name' => 'Ayşe Kaya']);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[data-testid="code-exam-error"]', 'bulunamadı');
        $client->request('POST', '/sinav-kodu', ['_token' => $token, 'code' => $code, 'name' => '<b>x</b>']);
        self::assertResponseStatusCodeSame(422);
        $client->request('POST', '/sinav-kodu', ['_token' => 'bad', 'code' => $code, 'name' => 'Ayşe Kaya']);
        self::assertResponseStatusCodeSame(403);

        $client->request('POST', '/sinav-kodu', ['_token' => $token, 'code' => strtolower(str_replace('-', '', $code)), 'name' => 'Ayşe Kaya']);
        self::assertResponseRedirects('/sinav-kodu/coz?s=1');
        $crawler = $client->followRedirect();
        self::assertSelectorExists('[data-testid="code-exam-question"]');
        $answerToken = (string) $crawler->filter('[data-testid="code-exam-question"] input[name="_token"]')->attr('value');
        $client->request('POST', '/sinav-kodu/cevap', ['_token' => $answerToken, 'position' => '1', 'choice' => '2']);
        self::assertResponseRedirects();
        $client->request('POST', '/sinav-kodu/bitir', ['_token' => $answerToken]);
        self::assertResponseRedirects('/sinav-kodu/sonuc');
        $client->followRedirect();
        self::assertSelectorExists('[data-testid="code-exam-score"]');
        self::assertStringNotContainsString('opt_b', (string) $client->getResponse()->getContent());

        $this->em = $this->entityManager();
        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM guest_exam_runs WHERE claim_result IS NOT NULL'), 'Never claimed into practice.');
        $entry = static::getContainer()->get(ExamCodeEntry::class);
        self::assertInstanceOf(ExamCodeEntry::class, $entry);
        $delivery = $this->em->find(AssessmentDelivery::class, $fx['delivery']->getId());
        self::assertInstanceOf(AssessmentDelivery::class, $delivery);
        $rows = $entry->resultsFor($delivery);
        self::assertCount(1, $rows);
        self::assertSame('Ayşe Kaya', $rows[0]['name']);

        // A revoked code stops new entries.
        $entry->revoke($this->em->find(\App\Entity\User::class, $fx['teacher']->getId()) ?? throw new \LogicException(), $delivery);
        self::assertNull($entry->activeFor($delivery));
        try {
            $entry->start($code, 'Ali Veli', 'test-client');
            self::fail('Revoked code.');
        } catch (GuestExamException $e) {
            self::assertStringContainsString('bulunamadı', $e->getMessage());
        }
    }
}
