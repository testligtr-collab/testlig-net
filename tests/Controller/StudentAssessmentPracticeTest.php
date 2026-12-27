<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\Assessment;
use App\Entity\AssessmentAttemptItem;
use App\Entity\CurriculumLearningOutcome;
use App\Entity\Question;
use App\Entity\QuestionRevision;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\AssessmentAttemptFailureReason;
use App\Enum\AssessmentAttemptStatus;
use App\Enum\AssessmentScope;
use App\Enum\AssessmentType;
use App\Enum\GradeLevel;
use App\Enum\NavigationMode;
use App\Enum\OptionOrderMode;
use App\Enum\QuestionDifficulty;
use App\Enum\QuestionOrderMode;
use App\Enum\QuestionScope;
use App\Enum\QuestionType;
use App\Enum\ResourceAccessClass;
use App\Enum\ResultReleasePolicy;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Exception\AssessmentAttemptException;
use App\Question\Content\QuestionContentDocument;
use App\Repository\AssessmentAttemptItemRepository;
use App\Repository\AssessmentAttemptRepository;
use App\Repository\AssessmentPlatformPracticeRepository;
use App\Repository\AssessmentRepository;
use App\Repository\QuestionRevisionRepository;
use App\Repository\UserRepository;
use App\Service\AccessPackageManager;
use App\Service\AssessmentAttemptManager;
use App\Service\AssessmentManager;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\QuestionManager;
use App\Service\StudentAssessmentPractice;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\QuestionBankDbCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class StudentAssessmentPracticeTest extends WebTestCase
{
    use \App\Tests\Support\PlatformSettingsTestSupport;

    protected function setUp(): void
    {
        Clock::set(new NativeClock());
        $this->purge();
    }

    protected function tearDown(): void
    {
        Clock::set(new NativeClock());
        $this->purge();
        parent::tearDown();
    }

    public function testAnonymousRedirectsAndOtherRolesAreForbidden(): void
    {
        $client = static::createClient();
        $client->request('GET', '/ogrenci/testler');
        self::assertResponseRedirects('/giris');

        $this->createActive('practice-teacher@example.com', UserRole::Teacher);
        $client = static::createClient();
        $this->login($client, 'practice-teacher@example.com');
        $client->request('GET', '/ogrenci/testler');
        self::assertResponseStatusCodeSame(403);

        $this->createPrivileged('practice-admin@example.com', UserRole::Admin);
        $client = static::createClient();
        $this->login($client, 'practice-admin@example.com');
        $client->request('GET', '/ogrenci/testler');
        self::assertResponseStatusCodeSame(403);
    }

    public function testIncompleteOnboardingRedirects(): void
    {
        $this->createActive('practice-new@example.com', UserRole::Student);
        $client = static::createClient();
        $this->login($client, 'practice-new@example.com');
        $client->request('GET', '/ogrenci/testler');
        self::assertResponseRedirects('/ogrenci/kurulum');
    }

    public function testStudentSeesOnlyPublishedTestsForTheirGrade(): void
    {
        $seed = $this->seed('p61a');
        $student = $this->createActive('practice-grade@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade1);
        $client = static::createClient();
        $this->login($client, 'practice-grade@example.com');

        $client->request('GET', '/ogrenci/yanlislarim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="mistakes-empty"]');

        $client->request('GET', '/ogrenci/testler');
        self::assertResponseIsSuccessful();
        $cache = (string) $client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cache);
        self::assertStringContainsString('private', $cache);
        self::assertStringContainsString('Sinif testi', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('Teste başla', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('Baska sinif testi', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('Taslak testi', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('Arsiv testi', (string) $client->getResponse()->getContent());

        $client->request('GET', '/ogrenci/testler/'.$seed['other']);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/ogrenci/testler/'.$seed['draft']);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/ogrenci/testler/'.$seed['archived']);
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/ogrenci/testler/'.str_repeat('a', 32));
        self::assertResponseStatusCodeSame(404);
    }

    public function testStartIsUniqueAndAnswersStayWithTheOwner(): void
    {
        $seed = $this->seed('p61b');
        $owner = $this->createActive('practice-owner@example.com', UserRole::Student);
        $this->completeOnboarding($owner, GradeLevel::Grade1);
        $other = $this->createActive('practice-other@example.com', UserRole::Student);
        $this->completeOnboarding($other, GradeLevel::Grade1);

        $client = static::createClient();
        $this->login($client, 'practice-owner@example.com');
        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/baslat', ['_token' => 'nope']);
        self::assertResponseRedirects('/ogrenci/testler/'.$seed['main']);
        self::assertSame(0, $this->countRows('assessment_attempts'));

        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main']);
        $client->submit($crawler->filter('#student-test-start')->form());
        $crawler = $client->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString('Doğru cevap', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('opt_b', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString($seed['hidden'], (string) $client->getResponse()->getContent());
        self::assertStringContainsString('Bir nedir?', (string) $client->getResponse()->getContent());

        $token = (string) $crawler->filter('#student-test-answer input[name="_token"]')->attr('value');
        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/baslat', ['_token' => $token]);
        $client->followRedirect();
        self::assertSame(1, $this->countRows('assessment_attempts'));
        $client->request('GET', '/ogrenci/testler');
        self::assertStringContainsString('Devam et', (string) $client->getResponse()->getContent());

        self::ensureKernelShutdown();
        $otherClient = static::createClient();
        $this->login($otherClient, 'practice-other@example.com');
        $otherClient->request('GET', '/ogrenci/testler/'.$seed['main'].'/sonuc');
        self::assertResponseStatusCodeSame(404);
        $crawler = $otherClient->request('GET', '/ogrenci/testler/'.$seed['main']);
        $otherClient->submit($crawler->filter('#student-test-start')->form());
        $otherClient->followRedirect();
        self::assertStringNotContainsString('Doğru cevap', (string) $otherClient->getResponse()->getContent());
        self::assertSame(2, $this->countRows('assessment_attempts'));
    }

    public function testScoringIsDeterministicAndSubmittedAnswersStayFixed(): void
    {
        $seed = $this->seed('p61c');
        $student = $this->createActive('practice-score@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade1);
        $client = static::createClient();
        $this->login($client, 'practice-score@example.com');
        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main']);
        self::assertStringContainsString('Toplam 6 puan', (string) $client->getResponse()->getContent());
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();

        $crawler = $client->getCrawler();
        $token = (string) $crawler->filter('#student-test-answer input[name="_token"]')->attr('value');
        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/cevap', [
            '_token' => $token,
            'position' => '1',
            'choice' => '1',
            'expected_version' => '0',
            'score' => '100',
            'correct' => '1',
        ]);
        self::assertResponseRedirects();
        $client->followRedirect();
        self::assertStringContainsString('Kaydedildi', (string) $client->getResponse()->getContent());

        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/cevap', [
            '_token' => $token,
            'position' => '1',
            'choice' => '1',
            'expected_version' => '0',
        ]);
        $client->followRedirect();
        self::assertStringContainsString('başka bir kayıtla güncellendi', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main'].'/coz?s=1');
        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/cevap', [
            '_token' => (string) $crawler->filter('#student-test-answer input[name="_token"]')->attr('value'),
            'position' => '1',
            'choice' => '2',
            'expected_version' => (string) $crawler->filter('input[name="expected_version"]')->attr('value'),
        ]);
        $client->followRedirect();

        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main'].'/coz?s=2');
        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/cevap', [
            '_token' => (string) $crawler->filter('#student-test-answer input[name="_token"]')->attr('value'),
            'position' => '2',
            'choice' => '1',
            'expected_version' => (string) $crawler->filter('input[name="expected_version"]')->attr('value'),
        ]);
        $client->followRedirect();

        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main'].'/coz?s=1');
        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/bitir', [
            '_token' => (string) $crawler->filter('#student-test-finish input[name="_token"]')->attr('value'),
        ]);
        $client->followRedirect();
        self::assertStringContainsString('onay kutusunu işaretle', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main'].'/coz?s=1');
        $finishToken = (string) $crawler->filter('#student-test-finish input[name="_token"]')->attr('value');
        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/bitir', [
            '_token' => $finishToken,
            'confirm' => '1',
        ]);
        $client->followRedirect();
        $page = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Doğru cevap', $page);
        self::assertStringContainsString('Bir nedir? B', $page);
        self::assertStringContainsString('Iki nedir? A', $page);
        self::assertStringContainsString('Cozum metni', $page);
        self::assertStringContainsString('>Doğru<', $page);
        self::assertStringContainsString('>Yanlış<', $page);
        self::assertStringContainsString('>Boş<', $page);
        self::assertStringContainsString('1 / 6', $page);
        self::assertStringContainsString('%16,67', $page);
        self::assertStringNotContainsString('16.6666', $page);
        self::assertStringNotContainsString('opt_', $page);
        self::assertStringNotContainsString($seed['hidden'], $page);
        self::assertStringNotContainsString('correctStableKey', $page);
        self::assertSame(1, $this->countRows('assessment_scoring_runs'));
        // Görev 84: the finished practice is projected into the outcome mastery snapshot.
        self::assertSame(3, $this->snapshotSum('total_count', 'practice-score@example.com'));
        self::assertSame(1, $this->snapshotSum('correct_count', 'practice-score@example.com'));

        // Yanlışlarım: only the wrong and the blank question, with the correct answer.
        $crawler = $client->request('GET', '/ogrenci/yanlislarim');
        self::assertResponseIsSuccessful();
        self::assertCount(2, $crawler->filter('[data-testid="mistakes-list"] .mistake-item'));
        self::assertSelectorTextContains('[data-testid="mistakes-summary"]', '1 yanlış');
        self::assertSelectorTextContains('[data-testid="mistakes-summary"]', '1 boş');
        self::assertStringNotContainsString('correctStableKey', (string) $client->getResponse()->getContent());
        // X02 aralıklı tekrar: a fresh mistake comes up for review one day after the test.
        self::assertSelectorNotExists('[data-testid="mistakes-due"]');
        self::assertSelectorNotExists('[data-testid="mistake-due-pill"]');
        self::assertCount(2, $crawler->filter('.mistake-item__next'));

        // X02: re-solving a wrong question; a correct answer moves it out of the notebook.
        $retry = $crawler->filter('[data-testid="mistake-retry"]')->first();
        $retryToken = (string) $retry->filter('input[name="_token"]')->attr('value');
        $retryKey = (string) $retry->filter('input[name="key"]')->attr('value');
        $correctText = trim($crawler->filter('.mistake-item')->first()->filter('.mistake-item__correct strong')->text());
        $labels = $retry->filter('.mistake-retry__option')->each(static fn ($label): string => trim($label->text()));
        $correctIndex = array_search($correctText, $labels, true);
        self::assertIsInt($correctIndex);
        $wrongIndex = 0 === $correctIndex ? 1 : 0;
        $client->request('POST', '/ogrenci/yanlislarim/tekrar-coz', ['_token' => 'bad', 'key' => $retryKey, 'choice' => (string) $correctIndex]);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/ogrenci/yanlislarim/tekrar-coz', ['_token' => $retryToken, 'key' => $retryKey, 'choice' => (string) $wrongIndex]);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Olmadı.', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('yeniden tekrar listene gelecek', (string) $client->getResponse()->getContent());
        self::assertCount(2, $crawler->filter('[data-testid="mistakes-list"] .mistake-item'));
        self::assertSame(1, $this->countRows('student_mistake_reviews'));
        $reviewConnection = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $reviewConnection);
        self::assertSame('1', (string) $reviewConnection->getConnection()->fetchOne('SELECT wrong_retries FROM student_mistake_reviews'));
        $reviewConnection->getConnection()->executeStatement("UPDATE student_mistake_reviews SET next_review_at = '2020-01-01 00:00:00'");
        $crawler = $client->request('GET', '/ogrenci/yanlislarim');
        self::assertSelectorTextContains('[data-testid="mistakes-due"]', '1 sorunun tekrar zamanı geldi');
        self::assertCount(1, $crawler->filter('[data-testid="mistake-due-pill"]'));
        $crawler = $client->request('GET', '/ogrenci/yanlislarim?tekrar=1');
        self::assertCount(1, $crawler->filter('[data-testid="mistakes-list"] .mistake-item'));
        self::assertSame($retryKey, (string) $crawler->filter('[data-testid="mistake-retry"] input[name="key"]')->attr('value'));
        self::assertCount(1, $crawler->filter('[data-testid="mistake-retry"] input[name="tekrar"]'));
        $client->request('GET', '/ogrenci');
        self::assertSelectorTextContains('[data-testid="dashboard-mistakes-due"]', '1 yanlışının tekrar zamanı geldi');
        $client->request('POST', '/ogrenci/yanlislarim/tekrar-coz', ['_token' => $retryToken, 'key' => 'zzzz:9', 'choice' => '0']);
        $client->followRedirect();
        self::assertStringContainsString('artık listende değil', (string) $client->getResponse()->getContent());
        $client->request('POST', '/ogrenci/yanlislarim/tekrar-coz', ['_token' => $retryToken, 'key' => $retryKey, 'choice' => (string) $correctIndex]);
        $crawler = $client->followRedirect();
        self::assertStringContainsString('Bu soruyu öğrendin', (string) $client->getResponse()->getContent());
        self::assertCount(1, $crawler->filter('[data-testid="mistakes-list"] .mistake-item'));
        self::assertSelectorTextContains('[data-testid="mistakes-summary"]', '1 öğrenildi');
        self::assertSame(1, $this->countRows('student_mistake_mastery'));
        self::assertSame(0, $this->countRows('student_mistake_reviews'), 'A learned question leaves the review schedule.');

        // Görev 83: the student reports a question from the result page; the platform team closes it.
        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main'].'/sonuc');
        $reportForm = $crawler->filter('#soru-1 form.question-report__form');
        self::assertCount(1, $reportForm);
        $reportToken = (string) $reportForm->filter('input[name="_token"]')->attr('value');
        $reportUrl = '/ogrenci/testler/'.$seed['main'].'/soru/1/bildir';
        $client->request('POST', $reportUrl, ['_token' => $reportToken, 'reason' => 'nope']);
        $client->followRedirect();
        self::assertStringContainsString('Bir bildirim nedeni seç.', (string) $client->getResponse()->getContent());
        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/soru/99/bildir', ['_token' => $reportToken, 'reason' => 'wrong_answer']);
        $client->followRedirect();
        self::assertStringContainsString('Soru bulunamadı.', (string) $client->getResponse()->getContent());
        $client->request('POST', $reportUrl, ['_token' => $reportToken, 'reason' => 'wrong_answer', 'note' => 'B şıkkı da doğru olabilir']);
        $client->followRedirect();
        self::assertStringContainsString('Bildirimin alındı', (string) $client->getResponse()->getContent());
        $client->request('POST', $reportUrl, ['_token' => $reportToken, 'reason' => 'other']);
        $client->followRedirect();
        self::assertStringContainsString('zaten bildirdin', (string) $client->getResponse()->getContent());
        self::assertSame(1, $this->countRows('question_reports'));

        self::ensureKernelShutdown();
        $this->createPrivileged('practice-report-admin@example.com', UserRole::Admin);
        $reviewer = static::createClient();
        $this->login($reviewer, 'practice-report-admin@example.com');
        $reviewer->request('GET', '/yonetim/sorular');
        self::assertStringContainsString('Bildirilen sorular (1)', (string) $reviewer->getResponse()->getContent());
        $crawler = $reviewer->request('GET', '/yonetim/sorular/bildirimler');
        self::assertResponseIsSuccessful();
        $list = (string) $reviewer->getResponse()->getContent();
        self::assertStringContainsString('Doğru cevap yanlış görünüyor', $list);
        self::assertStringContainsString('B şıkkı da doğru olabilir', $list);
        self::assertStringNotContainsString('practice-score@example.com', $list);
        $reviewer->submit($crawler->filter('[data-testid="question-reports"] form')->selectButton('Düzeltildi')->form());
        self::assertResponseRedirects('/yonetim/sorular/bildirimler');
        $reviewer->followRedirect();
        self::assertStringContainsString('Açık bildirim yok', (string) $reviewer->getResponse()->getContent());

        self::ensureKernelShutdown();
        $this->createActive('practice-report-plain@example.com', UserRole::Teacher);
        $editor = static::createClient();
        $this->login($editor, 'practice-report-plain@example.com');
        $editor->request('GET', '/yonetim/sorular/bildirimler');
        self::assertResponseStatusCodeSame(403);

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, 'practice-score@example.com');

        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/bitir', [
            '_token' => $finishToken,
            'confirm' => '1',
        ]);
        $client->followRedirect();
        self::assertSame(1, $this->countRows('assessment_scoring_runs'));

        $client->request('POST', '/ogrenci/testler/'.$seed['main'].'/cevap', [
            '_token' => $token,
            'position' => '1',
            'choice' => '1',
            'expected_version' => '1',
        ]);
        $client->followRedirect();
        $client->request('GET', '/ogrenci/testler/'.$seed['main'].'/sonuc');
        self::assertStringContainsString('Bir nedir? B', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['penalty']);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();
        self::assertStringContainsString('Bu test şu an çözülemiyor', (string) $client->getResponse()->getContent());
    }

    public function testServerClosesATimedAttemptAndRejectsForeignAnswers(): void
    {
        $seed = $this->seed('p61d', 60);
        $student = $this->createActive('practice-time@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade1);
        $clock = new MockClock(new \DateTimeImmutable('2026-09-26 10:00:00', new \DateTimeZone('UTC')));
        Clock::set($clock);

        $client = static::createClient();
        $this->login($client, 'practice-time@example.com');
        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['timed']);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();
        self::assertStringContainsString('Süre bitişi', (string) $client->getResponse()->getContent());

        $clock->modify('+3 minutes');
        $client->request('GET', '/ogrenci/testler/'.$seed['timed'].'/coz');
        self::assertResponseRedirects('/ogrenci/testler/'.$seed['timed'].'/sonuc');
        $client->followRedirect();
        self::assertStringContainsString('Boş', (string) $client->getResponse()->getContent());

        Clock::set(new NativeClock());
        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main']);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();

        $owner = $this->freshUser('practice-time@example.com');
        $first = $this->attemptFor($owner, $seed['main']);
        $second = $this->attemptFor($owner, $seed['timed']);
        $foreign = $this->firstItem($second);
        $manager = static::getContainer()->get(AssessmentAttemptManager::class);
        self::assertInstanceOf(AssessmentAttemptManager::class, $manager);
        try {
            $manager->saveAnswer($first, $foreign, $owner, [
                'version' => 1,
                'answerType' => 'single_choice',
                'selectedStableKey' => 'opt_b',
            ], 0, 'practice_save');
            self::fail('An item from another attempt must be rejected.');
        } catch (AssessmentAttemptException $exception) {
            self::assertSame(AssessmentAttemptFailureReason::ItemNotFound, $exception->getReason());
        }

        $own = $this->firstItem($first);
        try {
            $manager->saveAnswer($first, $own, $owner, [
                'version' => 1,
                'answerType' => 'single_choice',
                'selectedStableKey' => 'opt_z',
            ], 0, 'practice_save');
            self::fail('An option from outside the sealed question must be rejected.');
        } catch (AssessmentAttemptException $exception) {
            self::assertSame(AssessmentAttemptFailureReason::AnswerInvalid, $exception->getReason());
        }
    }

    public function testHistoryAndAuthorizedReportStayInsideTheProvenScope(): void
    {
        $seed = $this->seed('p62');
        $owner = $this->createActive('practice-history@example.com', UserRole::Student);
        $this->completeOnboarding($owner, GradeLevel::Grade1);
        $other = $this->createActive('practice-history-other@example.com', UserRole::Student);
        $this->completeOnboarding($other, GradeLevel::Grade1);

        $client = static::createClient();
        $client->request('GET', '/ogrenci/testler/gecmisim');
        self::assertResponseRedirects('/giris');
        $client->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        self::assertResponseRedirects('/giris');

        $this->login($client, 'practice-history@example.com');
        $client->request('GET', '/ogrenci/testler/gecmisim');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Henüz tamamladığın', (string) $client->getResponse()->getContent());

        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main']);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();
        $client->request('GET', '/ogrenci/testler/gecmisim');
        $open = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Devam ediyor', $open);
        self::assertStringContainsString('Çözüme dön', $open);
        self::assertStringNotContainsString('16.6666', $open);
        self::assertStringNotContainsString('%16,67', $open);
        self::assertStringNotContainsString('Doğru cevap', $open);

        $this->answerAndFinish($client, $seed['main']);
        $client->request('GET', '/ogrenci/testler/gecmisim');
        $history = (string) $client->getResponse()->getContent();
        $cache = (string) $client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cache);
        self::assertStringContainsString('private', $cache);
        self::assertStringContainsString('Sinif testi', $history);
        self::assertStringContainsString('Tamamlandı', $history);
        self::assertStringContainsString('%16,67', $history);
        self::assertStringContainsString('1 / 6', $history);
        self::assertStringNotContainsString('16.6666', $history);
        self::assertStringContainsString('Sonucu görüntüle', $history);
        self::assertStringNotContainsString('Doğru cevap', $history);
        self::assertStringNotContainsString('practice-history@example.com', $history);
        self::assertStringNotContainsString($seed['hidden'], $history);
        self::assertStringNotContainsString('opt_', $history);
        self::assertStringNotContainsString('correctStableKey', $history);

        self::ensureKernelShutdown();
        $otherClient = static::createClient();
        $this->login($otherClient, 'practice-history-other@example.com');
        $otherClient->request('GET', '/ogrenci/testler/gecmisim');
        self::assertStringNotContainsString('16.6666', (string) $otherClient->getResponse()->getContent());
        self::assertStringNotContainsString('%16,67', (string) $otherClient->getResponse()->getContent());
        $otherClient->request('GET', '/ogrenci/testler/'.$seed['main'].'/sonuc');
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $admin = static::createClient();
        $this->login($admin, 'p62-ed@example.com');
        $admin->request('GET', '/yonetim/testler/'.$seed['hidden']);
        self::assertStringContainsString('Sonuçlar', (string) $admin->getResponse()->getContent());
        $admin->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        $report = (string) $admin->getResponse()->getContent();
        $reportCache = (string) $admin->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $reportCache);
        self::assertStringContainsString('private', $reportCache);
        self::assertStringContainsString('Ayşe Yılmaz', $report);
        self::assertStringContainsString('%16,67', $report);
        self::assertStringContainsString('1 / 6', $report);
        self::assertStringNotContainsString('16.6666', $report);
        self::assertStringNotContainsString('practice-history@example.com', $report);
        self::assertStringNotContainsString('Doğru cevap', $report);
        self::assertStringNotContainsString('opt_', $report);
        self::assertStringNotContainsString('correctStableKey', $report);
        $admin->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar?page=2');
        self::assertStringContainsString('Bu sayfada sonuç yok', (string) $admin->getResponse()->getContent());
        $admin->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar?q=Yokboyle');
        self::assertStringContainsString('Aramanla eşleşen sonuç yok', (string) $admin->getResponse()->getContent());
        $admin->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar/1');
        $detail = (string) $admin->getResponse()->getContent();
        self::assertStringContainsString('Doğru cevap', $detail);
        self::assertStringContainsString('Öğrencinin cevabı', $detail);
        self::assertStringContainsString('Bir nedir? B', $detail);
        self::assertStringContainsString('Cozum metni', $detail);
        self::assertStringContainsString('aui-result__question', $detail);
        self::assertStringContainsString('Sonuç listesine dön', $detail);
        self::assertStringContainsString('page=1', $detail);
        $admin->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar/1?q=Ay&page=1');
        $linked = (string) $admin->getResponse()->getContent();
        self::assertStringContainsString('q=Ay', $linked);
        self::assertStringContainsString('page=1', $linked);
        self::assertStringContainsString('Sonuç listesine dön', $linked);
        self::assertStringNotContainsString('practice-history@example.com', $detail);
        self::assertStringNotContainsString('opt_', $detail);
        $admin->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar/9');
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $super = static::createClient();
        $this->login($super, 'p62-sa@example.com');
        $super->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Ayşe Yılmaz', (string) $super->getResponse()->getContent());

        $this->createActive('practice-report-teacher@example.com', UserRole::Teacher);
        self::ensureKernelShutdown();
        $teacher = static::createClient();
        $this->login($teacher, 'practice-report-teacher@example.com');
        $teacher->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        self::assertResponseStatusCodeSame(403);

        $this->createPrivileged('practice-report-mod@example.com', UserRole::Moderator);
        self::ensureKernelShutdown();
        $moderator = static::createClient();
        $this->login($moderator, 'practice-report-mod@example.com');
        $moderator->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        self::assertResponseStatusCodeSame(403);

        self::ensureKernelShutdown();
        $studentAdmin = static::createClient();
        $this->login($studentAdmin, 'practice-history@example.com');
        $studentAdmin->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        self::assertResponseStatusCodeSame(403);

        $this->createPrivileged('practice-report-head@example.com', UserRole::HeadTeacher);
        self::ensureKernelShutdown();
        $head = static::createClient();
        $this->login($head, 'practice-report-head@example.com');
        $head->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        self::assertResponseStatusCodeSame(403);
        $head->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar/1');
        self::assertResponseStatusCodeSame(403);

        $this->createPrivileged('practice-report-expert@example.com', UserRole::ExpertTeacher);
        self::ensureKernelShutdown();
        $expert = static::createClient();
        $this->login($expert, 'practice-report-expert@example.com');
        $expert->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        self::assertResponseStatusCodeSame(403);
        $expert->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar/1');
        self::assertResponseStatusCodeSame(403);

        $this->createPrivileged('practice-report-parent@example.com', UserRole::Parent);
        self::ensureKernelShutdown();
        $parent = static::createClient();
        $this->login($parent, 'practice-report-parent@example.com');
        $parent->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        self::assertResponseStatusCodeSame(403);
        $parent->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar/1');
        self::assertResponseStatusCodeSame(403);

        self::ensureKernelShutdown();
        $empty = static::createClient();
        $this->login($empty, 'p62-ed@example.com');
        $empty->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar?q=');
        self::assertResponseIsSuccessful();
    }

    public function testAdminResultListKeepsUnscoredAttemptsAndClosedAnswers(): void
    {
        $seed = $this->seed('rstat');
        $openUser = $this->createActive('rstat-open@example.com', UserRole::Student);
        $this->completeOnboarding($openUser, GradeLevel::Grade1);
        $cancelledUser = $this->createActive('rstat-cancel@example.com', UserRole::Student);
        $this->completeOnboarding($cancelledUser, GradeLevel::Grade1);

        $client = static::createClient();
        $this->login($client, 'rstat-open@example.com');
        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main']);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();
        $open = $this->attemptFor($this->freshUser('rstat-open@example.com'), $seed['main']);
        self::assertSame(AssessmentAttemptStatus::InProgress, $open->getStatus());

        self::ensureKernelShutdown();
        $admin = static::createClient();
        $this->login($admin, 'rstat-ed@example.com');
        $admin->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar/1');
        $closed = (string) $admin->getResponse()->getContent();
        self::assertStringContainsString('Bu deneme henüz tamamlanmadı.', $closed);
        self::assertStringNotContainsString('Doğru cevap', $closed);
        self::assertStringNotContainsString('Çözüm', $closed);
        self::assertStringNotContainsString('opt_', $closed);
        self::assertSame(
            AssessmentAttemptStatus::InProgress,
            $this->attemptFor($this->freshUser('rstat-open@example.com'), $seed['main'])->getStatus(),
        );

        $admin->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        $openList = (string) $admin->getResponse()->getContent();
        self::assertStringContainsString('Devam ediyor', $openList);
        self::assertStringContainsString('İncele', $openList);
        self::assertStringContainsString('page=1', $openList);
        self::assertStringContainsString('—', $openList);
        self::assertStringNotContainsString('henüz sonuç yok', $openList);
        self::assertStringNotContainsString('Doğru cevap', $openList);

        self::ensureKernelShutdown();
        $cancelClient = static::createClient();
        $this->login($cancelClient, 'rstat-cancel@example.com');
        $crawler = $cancelClient->request('GET', '/ogrenci/testler/'.$seed['main']);
        $cancelClient->submit($crawler->filter('#student-test-start')->form());
        $cancelClient->followRedirect();
        $attempt = $this->attemptFor($this->freshUser('rstat-cancel@example.com'), $seed['main']);
        /** @var AssessmentAttemptManager $manager */
        $manager = static::getContainer()->get(AssessmentAttemptManager::class);
        $manager->cancel($attempt, $this->freshUser('rstat-sa@example.com'), 'report_cancel', 'cancelled_by_admin');

        self::ensureKernelShutdown();
        $admin = static::createClient();
        $this->login($admin, 'rstat-ed@example.com');
        $admin->request('GET', '/yonetim/testler/'.$seed['hidden'].'/sonuclar');
        $mixed = (string) $admin->getResponse()->getContent();
        self::assertStringContainsString('İptal', $mixed);
        self::assertStringContainsString('Devam ediyor', $mixed);
        self::assertStringNotContainsString('henüz sonuç yok', $mixed);
        self::assertStringNotContainsString('Aramanla eşleşen sonuç yok', $mixed);
        /** @var AssessmentRepository $assessments */
        $assessments = static::getContainer()->get(AssessmentRepository::class);
        $other = $assessments->findOneBy(['code' => $seed['other']]);
        self::assertInstanceOf(Assessment::class, $other);
        $admin->request('GET', '/yonetim/testler/'.$other->getId()->toRfc4122().'/sonuclar/1');
        self::assertResponseStatusCodeSame(404);
    }

    public function testAdminResultDetailRendersFormattedStemInsideTheCompletedRun(): void
    {
        $this->seed('rfmt');
        self::bootKernel();
        $author = $this->freshUser('rfmt-sa@example.com');
        $publisher = $this->freshUser('rfmt-ed@example.com');
        /** @var \App\Repository\SubjectRepository $subjects */
        $subjects = static::getContainer()->get(\App\Repository\SubjectRepository::class);
        $subject = $subjects->findOneBy(['code' => 'rfmt_s']);
        self::assertInstanceOf(Subject::class, $subject);
        /** @var \App\Repository\CurriculumLearningOutcomeRepository $outcomes */
        $outcomes = static::getContainer()->get(\App\Repository\CurriculumLearningOutcomeRepository::class);
        $outcome = $outcomes->findOneBy(['code' => 'rfmt_lo']);
        self::assertInstanceOf(CurriculumLearningOutcome::class, $outcome);
        /** @var QuestionManager $questions */
        $questions = static::getContainer()->get(QuestionManager::class);
        /** @var AssessmentManager $assessments */
        $assessments = static::getContainer()->get(AssessmentManager::class);
        $stem = new QuestionContentDocument(QuestionContentDocument::SCHEMA_VERSION, [
            ['type' => 'paragraph', 'inlines' => [
                ['type' => 'text', 'text' => 'Kalın kök ', 'marks' => ['bold']],
                ['type' => 'text', 'text' => 'eğik devam', 'marks' => ['italic']],
            ]],
            ['type' => 'list', 'style' => 'bullet', 'items' => ['Liste maddesi']],
            ['type' => 'math', 'latex' => '\\frac{3}{4}+123456789012345678901234567890'],
        ]);
        $explanation = new QuestionContentDocument(QuestionContentDocument::SCHEMA_VERSION, [
            ['type' => 'paragraph', 'text' => 'Cozum satiri'],
        ]);
        $question = $questions->createDraftQuestion(
            $author,
            QuestionScope::Platform,
            null,
            $subject,
            GradeLevel::Grade1,
            QuestionType::SingleChoice,
            $stem,
            $explanation->toArray(),
            [
                ['stableKey' => 'opt_a', 'content' => QuestionContentDocument::paragraph('Bir'), 'position' => 1],
                ['stableKey' => 'opt_b', 'content' => QuestionContentDocument::paragraph('Iki'), 'position' => 2],
            ],
            ['correctStableKey' => 'opt_b'],
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            QuestionDifficulty::Easy,
            'create_q_rich_stem',
        );
        $questions->submitForReview($question, $author, 'ready_for_review');
        $questions->publish($question, $publisher, 'publish_approved');
        $assessment = $this->publishAssessment($assessments, $author, $publisher, $subject, GradeLevel::Grade1, 'Bicimli sonuc testi', null, null, [
            [$question, '2.50', '0.00'],
        ]);
        $code = $assessment->getCode();
        $id = $assessment->getId()->toRfc4122();
        self::ensureKernelShutdown();

        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        /** @var UserAccountLifecycle $lifecycle */
        $lifecycle = static::getContainer()->get(UserAccountLifecycle::class);
        $student = $factory->createAndPersist('rfmt-student@example.com', 'Guclu-Parola-123!', str_repeat('Uzunad', 8), 'Kaydi', UserRole::Student);
        $lifecycle->markEmailVerifiedAndActivate($student);
        self::ensureKernelShutdown();
        $this->completeOnboarding($student, GradeLevel::Grade1);

        $client = static::createClient();
        $this->login($client, 'rfmt-student@example.com');
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/coz?s=1');
        $client->request('POST', '/ogrenci/testler/'.$code.'/cevap', [
            '_token' => (string) $crawler->filter('#student-test-answer input[name="_token"]')->attr('value'),
            'position' => '1',
            'choice' => '2',
            'expected_version' => (string) $crawler->filter('input[name="expected_version"]')->attr('value'),
        ]);
        $client->followRedirect();
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/coz?s=1');
        $client->request('POST', '/ogrenci/testler/'.$code.'/bitir', [
            '_token' => (string) $crawler->filter('#student-test-finish input[name="_token"]')->attr('value'),
            'confirm' => '1',
        ]);
        $client->followRedirect();

        self::ensureKernelShutdown();
        $admin = static::createClient();
        $this->login($admin, 'rfmt-ed@example.com');
        $admin->request('GET', '/yonetim/testler/'.$id.'/sonuclar');
        $list = (string) $admin->getResponse()->getContent();
        self::assertStringContainsString(str_repeat('Uzunad', 8), $list);
        self::assertStringContainsString('İncele', $list);
        self::assertStringNotContainsString('rfmt-student@example.com', $list);
        $admin->request('GET', '/yonetim/testler/'.$id.'/sonuclar/1');
        $detail = (string) $admin->getResponse()->getContent();
        self::assertMatchesRegularExpression('/<strong>\s*Kalın kök\s*<\/strong>/', $detail);
        self::assertMatchesRegularExpression('/<em>\s*eğik devam\s*<\/em>/', $detail);
        self::assertStringContainsString('Liste maddesi', $detail);
        self::assertStringContainsString('q-frac', $detail);
        self::assertStringContainsString('123456789012345678901234567890', $detail);
        self::assertStringContainsString('Çözüm', $detail);
        self::assertStringContainsString('Cozum satiri', $detail);
        self::assertStringContainsString('Öğrencinin cevabı', $detail);
        self::assertStringContainsString('Doğru cevap', $detail);
        self::assertStringNotContainsString('opt_', $detail);
        self::assertStringNotContainsString('correctStableKey', $detail);
        self::assertStringNotContainsString('ciphertext', $detail);
        self::assertStringNotContainsString('rfmt-student@example.com', $detail);
        self::assertSame(
            AssessmentAttemptStatus::Submitted,
            $this->attemptFor($this->freshUser('rfmt-student@example.com'), $code)->getStatus(),
        );
    }

    public function testDashboardContinueCardBindsOwnedInProgressAndHidesOthers(): void
    {
        $seed = $this->seed('pcont');
        $owner = $this->createActive('practice-continue@example.com', UserRole::Student);
        $this->completeOnboarding($owner, GradeLevel::Grade1);
        $other = $this->createActive('practice-continue-other@example.com', UserRole::Student);
        $this->completeOnboarding($other, GradeLevel::Grade1);

        $client = static::createClient();
        $this->login($client, 'practice-continue@example.com');
        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main']);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();

        $client->request('GET', '/ogrenci');
        self::assertResponseIsSuccessful();
        $html = (string) $client->getResponse()->getContent();
        self::assertSelectorTextContains('section[aria-labelledby="continue-heading"]', 'Sinif testi');
        self::assertSelectorTextContains('section[aria-labelledby="continue-heading"]', 'Devam ediyor');
        self::assertSelectorExists('section[aria-labelledby="continue-heading"] a[href="/ogrenci/testler/'.$seed['main'].'/coz"]');
        self::assertStringNotContainsString('correctStableKey', $html);
        self::assertStringNotContainsString('ciphertext', $html);
        self::assertStringNotContainsString('Doğru cevap', $html);
        self::assertStringNotContainsString('opt_', $html);
        self::assertStringNotContainsString($seed['hidden'], $html);

        $practice = static::getContainer()->get(StudentAssessmentPractice::class);
        self::assertInstanceOf(StudentAssessmentPractice::class, $practice);
        $card = $practice->continueCard($this->freshUser('practice-continue@example.com'), GradeLevel::Grade1);
        self::assertNotNull($card);
        self::assertSame($seed['main'], $card->code);
        $encoded = json_encode($card, \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('correctStableKey', $encoded);
        self::assertStringNotContainsString('ciphertext', $encoded);
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $encoded);

        self::ensureKernelShutdown();
        $otherClient = static::createClient();
        $this->login($otherClient, 'practice-continue-other@example.com');
        $otherClient->request('GET', '/ogrenci');
        self::assertSelectorTextContains('section[aria-labelledby="continue-heading"]', 'Şu anda devam eden bir testin yok.');
        self::assertSelectorNotExists('section[aria-labelledby="continue-heading"] a[href*="/coz"]');
        self::assertStringNotContainsString('Sinif testi', (string) $otherClient->getResponse()->getContent());
        $otherPractice = static::getContainer()->get(StudentAssessmentPractice::class);
        self::assertInstanceOf(StudentAssessmentPractice::class, $otherPractice);
        self::assertNull($otherPractice->continueCard($this->freshUser('practice-continue-other@example.com'), GradeLevel::Grade1));
    }

    public function testDashboardContinueCardOmitsFinishedAndExpiredWithoutWriting(): void
    {
        $seed = $this->seed('pdone', 60);
        $student = $this->createActive('practice-continue-done@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade1);
        $clock = new MockClock(new \DateTimeImmutable('2026-10-06 10:00:00', new \DateTimeZone('UTC')));
        Clock::set($clock);

        $client = static::createClient();
        $this->login($client, 'practice-continue-done@example.com');
        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['main']);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();
        $this->answerAndFinish($client, $seed['main']);
        $client->request('GET', '/ogrenci');
        self::assertSelectorTextContains('section[aria-labelledby="continue-heading"]', 'Şu anda devam eden bir testin yok.');

        $crawler = $client->request('GET', '/ogrenci/testler/'.$seed['timed']);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();
        $before = $this->attemptFor($this->freshUser('practice-continue-done@example.com'), $seed['timed']);
        self::assertSame(AssessmentAttemptStatus::InProgress, $before->getStatus());
        $statusBefore = $before->getStatus();
        $startedBefore = $before->getStartedAt();
        $expiresBefore = $before->getExpiresAt();
        $submittedBefore = $before->getSubmittedAt();

        $clock->modify('+3 minutes');
        $client->request('GET', '/ogrenci');
        self::assertSelectorTextContains('section[aria-labelledby="continue-heading"]', 'Şu anda devam eden bir testin yok.');
        self::assertSelectorNotExists('section[aria-labelledby="continue-heading"] a[href*="/coz"]');

        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->clear();
        $after = $this->attemptFor($this->freshUser('practice-continue-done@example.com'), $seed['timed']);
        self::assertSame($statusBefore, $after->getStatus());
        self::assertSame(AssessmentAttemptStatus::InProgress, $after->getStatus());
        self::assertEquals($startedBefore, $after->getStartedAt());
        self::assertEquals($expiresBefore, $after->getExpiresAt());
        self::assertEquals($submittedBefore, $after->getSubmittedAt());
        Clock::set(new NativeClock());
    }

    public function testDashboardContinueCardPicksTheLaterStartedAttempt(): void
    {
        $seed = $this->seed('ppick');
        $student = $this->createActive('practice-continue-pick@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade1);
        $clock = new MockClock(new \DateTimeImmutable('2026-10-06 11:00:00', new \DateTimeZone('UTC')));
        Clock::set($clock);

        $client = static::createClient();
        $this->login($client, 'practice-continue-pick@example.com');
        $practice = static::getContainer()->get(StudentAssessmentPractice::class);
        self::assertInstanceOf(StudentAssessmentPractice::class, $practice);
        $owner = $this->freshUser('practice-continue-pick@example.com');
        $practice->start($owner, GradeLevel::Grade1, $seed['main']);
        $clock->modify('+1 minute');
        $practice->start($this->freshUser('practice-continue-pick@example.com'), GradeLevel::Grade1, $seed['timed']);

        $first = $this->attemptFor($this->freshUser('practice-continue-pick@example.com'), $seed['main']);
        $second = $this->attemptFor($this->freshUser('practice-continue-pick@example.com'), $seed['timed']);
        self::assertLessThan($second->getStartedAt(), $first->getStartedAt());
        $client->request('GET', '/ogrenci');
        self::assertSelectorExists('section[aria-labelledby="continue-heading"] a[href="/ogrenci/testler/'.$seed['timed'].'/coz"]');
        self::assertSelectorNotExists('section[aria-labelledby="continue-heading"] a[href="/ogrenci/testler/'.$seed['main'].'/coz"]');
        Clock::set(new NativeClock());
    }

    public function testDashboardContinueCardBreaksStartedAtTiesByAttemptId(): void
    {
        $clock = new MockClock(new \DateTimeImmutable('2026-10-06 12:00:00', new \DateTimeZone('UTC')));
        Clock::set($clock);
        $seed = $this->seed('ptie');
        $student = $this->createActive('practice-continue-tie@example.com', UserRole::Student);
        $this->completeOnboarding($student, GradeLevel::Grade1);

        $client = static::createClient();
        $this->login($client, 'practice-continue-tie@example.com');
        $practice = static::getContainer()->get(StudentAssessmentPractice::class);
        self::assertInstanceOf(StudentAssessmentPractice::class, $practice);
        $practice->start($this->freshUser('practice-continue-tie@example.com'), GradeLevel::Grade1, $seed['main']);
        $practice->start($this->freshUser('practice-continue-tie@example.com'), GradeLevel::Grade1, $seed['timed']);

        $owner = $this->freshUser('practice-continue-tie@example.com');
        $first = $this->attemptFor($owner, $seed['main']);
        $second = $this->attemptFor($owner, $seed['timed']);
        self::assertEquals($first->getStartedAt(), $second->getStartedAt());
        $expectedCode = $first->getId()->compare($second->getId()) > 0 ? $seed['main'] : $seed['timed'];
        $hiddenCode = $expectedCode === $seed['main'] ? $seed['timed'] : $seed['main'];
        $client->request('GET', '/ogrenci');
        self::assertSelectorExists('section[aria-labelledby="continue-heading"] a[href="/ogrenci/testler/'.$expectedCode.'/coz"]');
        self::assertSelectorNotExists('section[aria-labelledby="continue-heading"] a[href="/ogrenci/testler/'.$hiddenCode.'/coz"]');
        Clock::set(new NativeClock());
    }

    public function testReviewQueueListsPlatformItemsWaitingForReviewOnlyToReviewers(): void
    {
        $seed = $this->seed('rq');
        $teacher = $this->createActive('rq-teacher@example.com', UserRole::Teacher);
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement("UPDATE assessments SET status = 'in_review' WHERE code = ?", [$seed['draft']]);
        self::ensureKernelShutdown();

        $client = static::createClient();
        $this->login($client, 'rq-sa@example.com');
        $crawler = $client->request('GET', '/yonetim/inceleme-kuyrugu');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        $rows = $crawler->filter('[data-testid="review-queue"] li[data-kind]');
        self::assertCount(1, $rows);
        self::assertSame('test', $rows->attr('data-kind'));
        self::assertStringContainsString('Taslak testi', $rows->text());
        self::assertStringContainsString('/yonetim/testler/', (string) $rows->filter('a.edu-btn')->attr('href'));
        self::assertStringContainsString('Taslak testi', $crawler->filter('[data-testid="review-queue-selected"]')->text(), 'The first row opens in the side panel.');
        $key = (string) $rows->filter('a.edu-row__main')->attr('href');
        self::assertStringContainsString('sec=test-', $key);
        $client->request('GET', '/yonetim/inceleme-kuyrugu?tur=game');
        self::assertResponseIsSuccessful();
        self::assertSelectorNotExists('[data-testid="review-queue"]');
        self::assertGreaterThan(0, $crawler->filter('a[href="/yonetim/inceleme-kuyrugu"]')->count(), 'The menu links the queue.');
        $crawler = $client->request('GET', '/yonetim/inceleme-kuyrugu?tur=question');
        self::assertSelectorNotExists('[data-testid="review-queue"]');

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, $teacher->getEmail());
        $client->request('GET', '/yonetim/inceleme-kuyrugu');
        self::assertResponseStatusCodeSame(403);
    }

    public function testGuestSolvesAFreeTestAndTheRunMovesIntoTheNewAccount(): void
    {
        $this->cleanupPlatformSettings('guest-%@example.com');
        $seed = $this->seed('guest');
        $this->createActive('guest-claim@example.com', UserRole::Student);
        $client = static::createClient();
        $client->request('GET', '/deneme-sinavi');
        self::assertResponseStatusCodeSame(404, 'The guest exam is off by default.');
        $client->request('GET', '/giris');
        self::assertSelectorNotExists('[data-testid="login-guest-exam"]');

        $this->seedSettingsRow(['feature_flags' => json_encode(['guest_exam' => true], \JSON_THROW_ON_ERROR)]);
        $client->request('GET', '/giris');
        self::assertSelectorExists('[data-testid="login-guest-exam"]');
        $crawler = $client->request('GET', '/deneme-sinavi');
        self::assertResponseIsSuccessful();
        $list = $crawler->filter('[data-testid="guest-exam-list"]')->text();
        self::assertStringContainsString('Sinif testi', $list);
        self::assertStringNotContainsString('Taslak testi', $list);
        self::assertStringNotContainsString('Arsiv testi', $list);
        $client->request('GET', '/deneme-sinavi/'.$seed['draft'].'/coz');
        self::assertResponseStatusCodeSame(404);

        $token = (string) $crawler->filter('[data-testid="guest-exam-list"] input[name="_token"]')->first()->attr('value');
        $client->request('POST', '/deneme-sinavi/'.$seed['main'].'/basla', ['_token' => 'bad']);
        self::assertResponseStatusCodeSame(403);
        $client->request('POST', '/deneme-sinavi/'.$seed['main'].'/basla', ['_token' => $token]);
        self::assertResponseRedirects('/deneme-sinavi/'.$seed['main'].'/coz?s=1');
        $guestCookie = $client->getCookieJar()->get('testlig_guest_exam');
        self::assertNotNull($guestCookie);
        $client->followRedirect();
        self::assertSelectorTextContains('[data-testid="guest-exam-question"]', 'Bir nedir?');
        self::assertStringNotContainsString('opt_', (string) $client->getResponse()->getContent());
        $client->request('POST', '/deneme-sinavi/'.$seed['main'].'/cevap', ['_token' => $token, 'position' => '1', 'choice' => '2']);
        self::assertResponseRedirects('/deneme-sinavi/'.$seed['main'].'/coz?s=2');
        $client->request('POST', '/deneme-sinavi/'.$seed['main'].'/cevap', ['_token' => $token, 'position' => '2', 'choice' => '1']);
        $client->request('POST', '/deneme-sinavi/'.$seed['main'].'/cevap', ['_token' => $token, 'position' => '3', 'choice' => '9']);
        $client->followRedirect();
        self::assertStringContainsString('Önce bir seçenek işaretle.', (string) $client->getResponse()->getContent());

        // Another visitor (no cookie) cannot reach the run.
        $client->getCookieJar()->expire('testlig_guest_exam');
        $client->request('GET', '/deneme-sinavi/'.$seed['main'].'/coz');
        self::assertResponseRedirects('/deneme-sinavi');
        $client->getCookieJar()->set($guestCookie);

        $client->request('POST', '/deneme-sinavi/'.$seed['main'].'/bitir', ['_token' => $token]);
        self::assertResponseRedirects('/deneme-sinavi/'.$seed['main'].'/sonuc');
        $client->followRedirect();
        self::assertSelectorTextContains('[data-testid="guest-exam-score"]', '%33');
        self::assertSelectorTextContains('[data-testid="guest-exam-score"]', '1 doğru · 1 yanlış · 1 boş');
        self::assertSelectorExists('[data-testid="guest-exam-claim"]');
        $page = (string) $client->getResponse()->getContent();
        self::assertStringNotContainsString('Cozum metni', $page, 'Explanations stay behind sign-up.');
        self::assertStringNotContainsString('Bir nedir? B', $page);
        $client->request('POST', '/deneme-sinavi/'.$seed['main'].'/cevap', ['_token' => $token, 'position' => '3', 'choice' => '1']);
        self::assertResponseRedirects('/deneme-sinavi/'.$seed['main'].'/coz?s=3');
        $client->followRedirect();
        self::assertResponseRedirects('/deneme-sinavi/'.$seed['main'].'/sonuc', null, 'A finished run cannot change.');

        // Sign-up: the student picks grade 1 and opens the dashboard; the run becomes their attempt.
        $this->completeOnboarding($this->freshUser('guest-claim@example.com'), GradeLevel::Grade1);
        $this->login($client, 'guest-claim@example.com');
        self::assertSame('/ogrenci', $client->getRequest()->getPathInfo());
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('denemesi hesabına eklendi', (string) $client->getResponse()->getContent());
        self::assertNull($client->getCookieJar()->get('testlig_guest_exam'), 'The guest cookie is cleared after the claim.');
        self::assertSame('imported', (string) $this->guestConnection()->fetchOne('SELECT claim_result FROM guest_exam_runs'));
        $client->request('GET', '/ogrenci/testler/'.$seed['main'].'/sonuc');
        self::assertResponseIsSuccessful();
        $result = (string) $client->getResponse()->getContent();
        self::assertStringContainsString('Cozum metni', $result);
        self::assertStringContainsString('1 / 6', $result, 'Only the first question (1 point) was right.');
        $client->request('GET', '/ogrenci');
        self::assertStringNotContainsString('denemesi hesabına eklendi', (string) $client->getResponse()->getContent());

        // Nightly purge: runs older than the 30-day cookie can never be claimed and are removed.
        $purge = new \Symfony\Component\Console\Tester\CommandTester(
            (new \Symfony\Bundle\FrameworkBundle\Console\Application(self::$kernel ?? self::bootKernel()))->find('app:guest-exam:purge'),
        );
        $purge->execute([]);
        self::assertStringContainsString('older_than_30_days=0', $purge->getDisplay());
        self::assertSame(1, (int) $this->guestConnection()->fetchOne('SELECT COUNT(*) FROM guest_exam_runs'));
        $this->guestConnection()->executeStatement('UPDATE guest_exam_runs SET started_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 31 DAY)');
        $purge->execute(['--dry-run' => true]);
        self::assertStringContainsString('older_than_30_days=1 dry_run=1', $purge->getDisplay());
        self::assertSame(1, (int) $this->guestConnection()->fetchOne('SELECT COUNT(*) FROM guest_exam_runs'));
        $purge->execute([]);
        self::assertSame(0, (int) $this->guestConnection()->fetchOne('SELECT COUNT(*) FROM guest_exam_runs'));

        $this->guestConnection()->executeStatement('DELETE FROM guest_exam_runs');
        $this->cleanupPlatformSettings('guest-%@example.com');
    }

    private function guestConnection(): \Doctrine\DBAL\Connection
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return $em->getConnection();
    }

    public function testMigrationDeclaresThePracticeBinding(): void
    {
        $path = \dirname(__DIR__, 2).'/migrations/Version20260926120000.php';
        self::assertFileExists($path);
        $source = (string) file_get_contents($path);
        self::assertStringContainsString('assessment_platform_practices', $source);
        self::assertStringContainsString('uniq_platform_practice_user_assessment', $source);
        self::assertStringContainsString('FK_C126490DA76ED395', $source);
        self::assertStringContainsString('ON DELETE RESTRICT', $source);
    }

    private function snapshotSum(string $column, string $email): int
    {
        self::assertContains($column, ['total_count', 'correct_count']);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return (int) $em->getConnection()->fetchOne(
            'SELECT COALESCE(SUM(s.'.$column.'), 0) FROM outcome_mastery_snapshots s INNER JOIN users u ON u.id = s.user_id WHERE u.email = ?',
            [$email],
        );
    }

    /**
     * @return array{main: string, other: string, draft: string, archived: string, penalty: string, timed: string, hidden: string}
     */
    private function seed(string $prefix, ?int $timedSeconds = null): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $container = static::getContainer();
        /** @var UserFactory $factory */
        $factory = $container->get(UserFactory::class);
        /** @var UserRepository $users */
        $users = $container->get(UserRepository::class);
        $author = $factory->createAndPersist($prefix.'-sa@example.com', 'Guclu-Parola-123!', 'S', 'A', UserRole::Student);
        $author->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $author->transitionTo(UserStatus::Active);
        $author->addGlobalRole(UserRole::SuperAdmin);
        $users->save($author);
        $publisher = $factory->createAndPersist($prefix.'-ed@example.com', 'Guclu-Parola-123!', 'E', 'D', UserRole::Teacher);
        $publisher->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $publisher->transitionTo(UserStatus::Active);
        $publisher->addGlobalRole(UserRole::Admin);
        $users->save($publisher);

        /** @var SubjectManager $subjects */
        $subjects = $container->get(SubjectManager::class);
        /** @var CurriculumProgramManager $programs */
        $programs = $container->get(CurriculumProgramManager::class);
        /** @var CurriculumUnitManager $units */
        $units = $container->get(CurriculumUnitManager::class);
        /** @var CurriculumTopicManager $topics */
        $topics = $container->get(CurriculumTopicManager::class);
        /** @var CurriculumLearningOutcomeManager $outcomes */
        $outcomes = $container->get(CurriculumLearningOutcomeManager::class);
        /** @var QuestionManager $questions */
        $questions = $container->get(QuestionManager::class);
        /** @var AssessmentManager $assessments */
        $assessments = $container->get(AssessmentManager::class);

        $subject = $subjects->create($author, $prefix.'_s', 'Ders '.$prefix, 'create_s');
        $program = $programs->createDraft($subject, $author, GradeLevel::Grade1, $prefix.'_p', 'P', '1.0', 'create_p');
        $unit = $units->create($program, $author, $prefix.'_u', 'U', 1, 'create_u');
        $topic = $topics->createRoot($unit, $author, $prefix.'_t', 'T', 1, 'create_t');
        $outcome = $outcomes->create($topic, $author, $prefix.'_lo', 'Kazanim', 1, 'create_lo');
        $programs->publish($program, $author, 'publish_p');
        $grade2 = $programs->createDraft($subject, $author, GradeLevel::Grade2, $prefix.'_p2', 'P2', '1.0', 'create_p2');
        $unit2 = $units->create($grade2, $author, $prefix.'_u2', 'U2', 1, 'create_u2');
        $topic2 = $topics->createRoot($unit2, $author, $prefix.'_t2', 'T2', 1, 'create_t2');
        $outcome2 = $outcomes->create($topic2, $author, $prefix.'_lo2', 'Kazanim 2', 1, 'create_lo2');
        $programs->publish($grade2, $author, 'publish_p2');

        $first = $this->question($questions, $author, $publisher, $subject, GradeLevel::Grade1, $outcome, 'Bir nedir?', null);
        $second = $this->question($questions, $author, $publisher, $subject, GradeLevel::Grade1, $outcome, 'Iki nedir?', null);
        $third = $this->question($questions, $author, $publisher, $subject, GradeLevel::Grade1, $outcome, 'Uc nedir?', 'Cozum metni');
        $otherQuestion = $this->question($questions, $author, $publisher, $subject, GradeLevel::Grade2, $outcome2, 'Diger nedir?', null);
        $penaltyQuestion = $this->question($questions, $author, $publisher, $subject, GradeLevel::Grade1, $outcome, 'Ceza nedir?', null);

        $main = $this->publishAssessment($assessments, $author, $publisher, $subject, GradeLevel::Grade1, 'Sinif testi', 'Yönerge metni', null, [
            [$first, '1.00', '0.00'],
            [$second, '3.00', '0.00'],
            [$third, '2.00', '0.00'],
        ]);
        $other = $this->publishAssessment($assessments, $author, $publisher, $subject, GradeLevel::Grade2, 'Baska sinif testi', null, null, [
            [$otherQuestion, '1.00', '0.00'],
        ]);
        $draft = $this->publishAssessment($assessments, $author, $publisher, $subject, GradeLevel::Grade1, 'Taslak testi', null, null, [
            [$first, '1.00', '0.00'],
        ], false);
        $archived = $this->publishAssessment($assessments, $author, $publisher, $subject, GradeLevel::Grade1, 'Arsiv testi', null, null, [
            [$first, '1.00', '0.00'],
        ]);
        $assessments->archive($archived, $publisher, 'archive_obsolete');
        $penalty = $this->publishAssessment($assessments, $author, $publisher, $subject, GradeLevel::Grade1, 'Ceza testi', null, null, [
            [$penaltyQuestion, '1.00', '1.00'],
        ]);
        $timedQuestion = $this->question($questions, $author, $publisher, $subject, GradeLevel::Grade1, $outcome, 'Sure nedir?', null);
        $timed = $this->publishAssessment($assessments, $author, $publisher, $subject, GradeLevel::Grade1, 'Sureli testi', null, $timedSeconds ?? 60, [
            [$timedQuestion, '1.00', '0.00'],
        ]);

        $ids = [
            'main' => $main->getCode(),
            'other' => $other->getCode(),
            'draft' => $draft->getCode(),
            'archived' => $archived->getCode(),
            'penalty' => $penalty->getCode(),
            'timed' => $timed->getCode(),
            'hidden' => $main->getId()->toRfc4122(),
        ];
        self::ensureKernelShutdown();

        return $ids;
    }

    /**
     * @param list<array{0: Question, 1: string, 2: string}> $items
     */
    private function publishAssessment(
        AssessmentManager $assessments,
        User $author,
        User $publisher,
        Subject $subject,
        GradeLevel $grade,
        string $title,
        ?string $instructions,
        ?int $durationSeconds,
        array $items,
        bool $publish = true,
    ): Assessment {
        /** @var QuestionRevisionRepository $revisions */
        $revisions = static::getContainer()->get(QuestionRevisionRepository::class);
        $payload = [];
        $position = 1;
        foreach ($items as [$question, $points, $penalty]) {
            $revision = $revisions->findForQuestionNumber($question, $question->getCurrentRevisionNumber());
            self::assertInstanceOf(QuestionRevision::class, $revision);
            $payload[] = [
                'questionId' => $question->getId(),
                'questionRevisionId' => $revision->getId(),
                'position' => $position,
                'points' => $points,
                'penaltyPoints' => $penalty,
                'required' => true,
            ];
            ++$position;
        }
        $assessment = $assessments->createDraftAssessment(
            $author,
            AssessmentScope::Platform,
            null,
            AssessmentType::Quiz,
            $grade,
            $title,
            null,
            $instructions,
            $durationSeconds,
            NavigationMode::Free,
            QuestionOrderMode::Fixed,
            OptionOrderMode::Fixed,
            ResultReleasePolicy::Manual,
            null,
            [[
                'title' => 'Bolum',
                'instructions' => null,
                'position' => 1,
                'durationSeconds' => null,
                'questionOrderMode' => QuestionOrderMode::Fixed,
                'items' => $payload,
            ]],
            'create_'.substr(sha1($title.$grade->value), 0, 16),
            $subject,
        );
        if ($publish) {
            $assessments->submitForReview($assessment, $author, 'ready_for_review');
            $assessments->publish($assessment, $publisher, 'publish_approved');
            /** @var AccessPackageManager $packages */
            $packages = static::getContainer()->get(AccessPackageManager::class);
            $packages->setAssessmentAccessPolicy(
                $assessment,
                $publisher,
                ResourceAccessClass::Free,
                'test_seed_free',
            );
        }

        return $assessment;
    }

    private function question(
        QuestionManager $questions,
        User $actor,
        User $publisher,
        Subject $subject,
        GradeLevel $grade,
        CurriculumLearningOutcome $outcome,
        string $stem,
        ?string $explanation,
    ): Question {
        $question = $questions->createDraftQuestion(
            $actor,
            QuestionScope::Platform,
            null,
            $subject,
            $grade,
            QuestionType::SingleChoice,
            QuestionContentDocument::paragraph($stem),
            null === $explanation ? null : QuestionContentDocument::paragraph($explanation)->toArray(),
            [
                ['stableKey' => 'opt_a', 'content' => QuestionContentDocument::paragraph($stem.' A'), 'position' => 1],
                ['stableKey' => 'opt_b', 'content' => QuestionContentDocument::paragraph($stem.' B'), 'position' => 2],
            ],
            ['correctStableKey' => 'opt_b'],
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            QuestionDifficulty::Easy,
            'create_q_'.substr(sha1($stem.$grade->value), 0, 12),
        );
        $questions->submitForReview($question, $actor, 'ready_for_review');
        $questions->publish($question, $publisher, 'publish_approved');

        return $question;
    }

    private function createActive(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        /** @var UserAccountLifecycle $lifecycle */
        $lifecycle = static::getContainer()->get(UserAccountLifecycle::class);
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ayşe', 'Yılmaz', $role);
        $lifecycle->markEmailVerifiedAndActivate($user);
        self::ensureKernelShutdown();

        return $user;
    }

    private function createPrivileged(string $email, UserRole $role): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        /** @var UserFactory $factory */
        $factory = static::getContainer()->get(UserFactory::class);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Test', 'Kullanici', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $users->save($user);
        self::ensureKernelShutdown();
    }

    private function completeOnboarding(User $user, GradeLevel $grade): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $fresh = $this->freshUser($user->getEmail());
        /** @var StudentProfileManager $manager */
        $manager = static::getContainer()->get(StudentProfileManager::class);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = $grade;
        $manager->completeOnboarding($fresh, $dto);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $fresh);
        self::ensureKernelShutdown();
    }

    private function answerAndFinish(KernelBrowser $client, string $code): void
    {
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/coz?s=1');
        $client->request('POST', '/ogrenci/testler/'.$code.'/cevap', [
            '_token' => (string) $crawler->filter('#student-test-answer input[name="_token"]')->attr('value'),
            'position' => '1',
            'choice' => '2',
            'expected_version' => (string) $crawler->filter('input[name="expected_version"]')->attr('value'),
        ]);
        $client->followRedirect();
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/coz?s=2');
        $client->request('POST', '/ogrenci/testler/'.$code.'/cevap', [
            '_token' => (string) $crawler->filter('#student-test-answer input[name="_token"]')->attr('value'),
            'position' => '2',
            'choice' => '1',
            'expected_version' => (string) $crawler->filter('input[name="expected_version"]')->attr('value'),
        ]);
        $client->followRedirect();
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/coz?s=1');
        $client->request('POST', '/ogrenci/testler/'.$code.'/bitir', [
            '_token' => (string) $crawler->filter('#student-test-finish input[name="_token"]')->attr('value'),
            'confirm' => '1',
        ]);
        $client->followRedirect();
    }

    private function login(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
        $client->followRedirect();
    }

    private function freshUser(string $email): User
    {
        if (!static::$booted) {
            self::bootKernel();
        }
        /** @var UserRepository $users */
        $users = static::getContainer()->get(UserRepository::class);
        $user = $users->findOneBy(['email' => $email]);
        self::assertInstanceOf(User::class, $user);

        return $user;
    }

    private function attemptFor(User $student, string $code): \App\Entity\AssessmentAttempt
    {
        /** @var AssessmentRepository $assessments */
        $assessments = static::getContainer()->get(AssessmentRepository::class);
        $assessment = $assessments->findOneBy(['code' => $code]);
        self::assertInstanceOf(Assessment::class, $assessment);
        /** @var AssessmentPlatformPracticeRepository $practices */
        $practices = static::getContainer()->get(AssessmentPlatformPracticeRepository::class);
        $practice = $practices->findForUserAndAssessment($student, $assessment);
        self::assertNotNull($practice);
        /** @var AssessmentAttemptRepository $attempts */
        $attempts = static::getContainer()->get(AssessmentAttemptRepository::class);
        $attempt = $attempts->findOwnedForDelivery($practice->getDelivery()->getId(), $student->getId());
        self::assertNotNull($attempt);

        return $attempt;
    }

    private function firstItem(\App\Entity\AssessmentAttempt $attempt): AssessmentAttemptItem
    {
        /** @var AssessmentAttemptItemRepository $items */
        $items = static::getContainer()->get(AssessmentAttemptItemRepository::class);
        $rows = $items->findItemsForAttemptOrdered($attempt->getId());
        self::assertNotEmpty($rows);

        return $rows[0];
    }

    private function countRows(string $table): int
    {
        if (!static::$booted) {
            self::bootKernel();
        }
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM '.$table);
    }

    private function purge(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $connection = $em->getConnection();
            QuestionBankDbCleanup::deleteTables($connection, [
                'curriculum_learning_outcomes',
                'curriculum_topics',
                'curriculum_units',
                'curriculum_programs',
                'subjects',
                'security_audit_events',
                'users',
            ]);
            if ($connection->createSchemaManager()->tablesExist(['institutions'])) {
                $connection->executeStatement("DELETE FROM institutions WHERE slug = 'bireysel-deneme'");
            }
        } catch (\Throwable) {
        }
        self::ensureKernelShutdown();
    }
}
