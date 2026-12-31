<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Entity\Assessment;
use App\Entity\User;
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
use App\Question\Content\QuestionContentDocument;
use App\Repository\AssessmentAttemptRepository;
use App\Repository\AssessmentScoringRunRepository;
use App\Repository\QuestionRevisionRepository;
use App\Repository\UserRepository;
use App\Service\AccessPackageManager;
use App\Service\AssessmentManager;
use App\Service\AssessmentResultReleaseManager;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\ParentLinkQuery;
use App\Service\ParentStudentLinkCodeManager;
use App\Service\QuestionManager;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\UserAccountLifecycle;
use App\Service\UserFactory;
use App\Tests\Support\QuestionBankDbCleanup;
use App\Tests\Support\SchoolListFixtures;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;

final class ParentWeeklyReportHttpTest extends WebTestCase
{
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

    public function testLinkedParentSeesSeededWeeklyCounts(): void
    {
        $seed = $this->seedCatalog('wk1');
        $student = $this->createActive('weekly-student@example.com', UserRole::Student, 'Ada', 'Yılmaz');
        $this->completeOnboarding($student, GradeLevel::Grade5);
        $this->createActive('weekly-parent@example.com', UserRole::Parent, 'Murat', 'Demir');
        $this->link('weekly-student@example.com', 'weekly-parent@example.com');

        Clock::set(new MockClock(new \DateTimeImmutable($this->previousMonday().' 12:00:00', new \DateTimeZone('Europe/Istanbul'))));
        $this->finishReleased($student, $seed['last'], $seed['releaser'], true, false);
        Clock::set(new NativeClock());
        // Not released: a self-study practice shows its score to the child at once, so to the parent too.
        $this->finishReleased($student, $seed['current'], $seed['releaser'], true, true, false);
        $this->completeTopic('weekly-student@example.com', 'Bu hafta konusu', 'Matematik');

        $reference = $this->referenceFor('weekly-parent@example.com', 'Ada Yılmaz');
        $client = static::createClient();
        $this->login($client, 'weekly-parent@example.com');
        $client->request('GET', '/veli/cocuk/'.$reference);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="parent-child-weekly"]');
        // "Çocuğumun özeti": both finished tests over all time, one this week.
        self::assertSelectorTextContains('[data-testid="csum-tests"] strong', '1');
        $client->request('GET', '/veli/cocuk/'.$reference.'?donem=tum');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="csum-tests"] strong', '2');
        self::assertSelectorTextContains('[data-testid="csum-documents"] strong', '0');
        self::assertSelectorExists('[data-testid="child-lessons"]');
        self::assertSelectorTextContains('[data-testid="child-recent"]', 'Test çözdü: Bu hafta testi');
        $client->request('GET', '/veli/cocuk/'.$reference.'?donem=yanlis');
        self::assertSelectorExists('.csum__period.is-active[href$="donem=hafta"]');

        $client->request('GET', '/veli/cocuk/'.$reference.'/haftalik');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="parent-child-tabs"] [aria-current="page"]', 'Haftalık özet');
        $cache = (string) $client->getResponse()->headers->get('Cache-Control');
        self::assertStringContainsString('no-store', $cache);
        self::assertStringContainsString('private', $cache);
        $html = (string) $client->getResponse()->getContent();
        self::assertSelectorTextContains('[data-testid="weekly-summary"]', 'Bitirilen test');
        self::assertSelectorTextContains('[data-testid="weekly-summary"] .weekly-summary__item:nth-child(1) strong', '1');
        self::assertSelectorTextContains('[data-testid="weekly-summary"] .weekly-summary__item:nth-child(2) strong', '2');
        self::assertSelectorTextContains('[data-testid="weekly-summary"] .weekly-summary__item:nth-child(3) strong', '2');
        self::assertSelectorTextContains('[data-testid="weekly-summary"] .weekly-summary__item:nth-child(4) strong', '0');
        self::assertSelectorTextContains('[data-testid="weekly-summary"] .weekly-summary__item:nth-child(5) strong', '0');
        self::assertSelectorTextContains('[data-testid="weekly-summary"] .weekly-summary__item:nth-child(6) strong', '%100');
        self::assertStringContainsString('Bu hafta konusu', $html);
        self::assertStringContainsString('50 puan yükseldi', $html);
        self::assertStringNotContainsString('Gizli soru koku', $html);
        self::assertStringNotContainsString('opt_b', $html);
        self::assertStringNotContainsString('style=', $html);
        self::assertSelectorExists('.weekly-bar');

        $previous = $this->previousMonday();
        $client->request('GET', '/veli/cocuk/'.$reference.'/haftalik?hafta='.$previous);
        self::assertResponseIsSuccessful();
        $lastHtml = (string) $client->getResponse()->getContent();
        self::assertSelectorTextContains('[data-testid="weekly-summary"] .weekly-summary__item:nth-child(1) strong', '1');
        self::assertSelectorTextContains('[data-testid="weekly-summary"] .weekly-summary__item:nth-child(3) strong', '1');
        self::assertSelectorTextContains('[data-testid="weekly-summary"] .weekly-summary__item:nth-child(4) strong', '1');
        self::assertSelectorTextContains('[data-testid="weekly-summary"] .weekly-summary__item:nth-child(6) strong', '%50');
        self::assertStringNotContainsString('Bu hafta konusu', $lastHtml);

        $tooOld = (new \DateTimeImmutable($this->currentMonday(), new \DateTimeZone('Europe/Istanbul')))
            ->modify('-13 weeks')
            ->format('Y-m-d');
        $client->request('GET', '/veli/cocuk/'.$reference.'/haftalik?hafta='.$tooOld);
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('%100', (string) $client->getResponse()->getContent());
        self::assertStringContainsString('Bu hafta konusu', (string) $client->getResponse()->getContent());

        // Haftalık e-posta: off by default, the parent turns it on in the notification settings.
        $settings = $client->request('GET', '/bildirimler/ayarlar');
        self::assertSelectorExists('[data-testid="notification-setting-parent-weekly"]');
        $form = $settings->filter('[data-testid="notification-settings-save"]')->form();
        $field = $form['parent_weekly'];
        self::assertInstanceOf(\Symfony\Component\DomCrawler\Field\ChoiceFormField::class, $field);
        $field->tick();
        $client->submit($form);
        self::assertSame(1, $this->countParentWeekly());
        self::ensureKernelShutdown();
        self::bootKernel();
        $emailer = static::getContainer()->get(\App\Parent\ParentWeeklyEmailer::class);
        self::assertInstanceOf(\App\Parent\ParentWeeklyEmailer::class, $emailer);
        self::assertSame(['due' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0], $emailer->sendDue(), 'The first e-mail is next Monday.');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement('UPDATE parent_weekly_emails SET last_week = DATE_SUB(last_week, INTERVAL 7 DAY)');
        self::assertSame(['due' => 1, 'sent' => 0, 'skipped' => 0, 'failed' => 0], $emailer->sendDue(true));
        self::assertSame(['due' => 1, 'sent' => 1, 'skipped' => 0, 'failed' => 0], $emailer->sendDue());
        self::assertSame(['due' => 0, 'sent' => 0, 'skipped' => 0, 'failed' => 0], $emailer->sendDue(), 'Once per week.');

        self::ensureKernelShutdown();
        $student = static::createClient();
        $this->login($student, 'weekly-student@example.com');
        $student->request('GET', '/bildirimler/ayarlar');
        self::assertSelectorNotExists('[data-testid="notification-setting-parent-weekly"]');
    }

    private function countParentWeekly(): int
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        return (int) $em->getConnection()->fetchOne('SELECT COUNT(*) FROM parent_weekly_emails');
    }

    public function testParentGetsOneWeeklyNewContentNotificationAndCanStopAll(): void
    {
        $this->seedCatalog('wk3');
        $student = $this->createActive('weekly-nc-student@example.com', UserRole::Student, 'Ada', 'Yılmaz');
        $this->completeOnboarding($student, GradeLevel::Grade5);
        $this->createActive('weekly-nc-parent@example.com', UserRole::Parent, 'Murat', 'Demir');
        $this->link('weekly-nc-student@example.com', 'weekly-nc-parent@example.com');

        $notifier = static::getContainer()->get(\App\Parent\ChildNewContentNotifier::class);
        self::assertInstanceOf(\App\Parent\ChildNewContentNotifier::class, $notifier);
        $since = new \DateTimeImmutable('-7 days');
        $first = $notifier->run($since);
        self::assertSame(1, $first['sent'], json_encode($first, \JSON_THROW_ON_ERROR));
        $again = $notifier->run($since);
        self::assertSame(1, $again['sent'], 'Same-week rerun reuses the idempotent notification.');
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $rows = $em->getConnection()->fetchAllAssociative(
            "SELECT n.title, n.body, n.target_route FROM user_notifications n INNER JOIN users u ON u.id = n.recipient_id WHERE u.email = 'weekly-nc-parent@example.com'",
        );
        self::assertCount(1, $rows);
        self::assertSame('Ada için yeni içerik', $rows[0]['title']);
        self::assertMatchesRegularExpression('/^Geçen hafta 5\. sınıfta yeni yayınlananlar: \d+ test\.$/u', (string) $rows[0]['body']);
        self::assertSame('app_parent_child', $rows[0]['target_route']);

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, 'weekly-nc-parent@example.com');
        $crawler = $client->request('GET', '/bildirimler');
        self::assertSelectorTextContains('body', 'Ada için yeni içerik');
        $crawler = $client->request('GET', '/bildirimler/ayarlar');
        self::assertSelectorExists('[data-testid="notification-setting-child_new_content"]');
        $client->submit($crawler->filter('[data-testid="notification-stop-all"]')->form());
        self::assertResponseRedirects('/bildirimler/ayarlar');
        $crawler = $client->followRedirect();
        self::assertCount(0, $crawler->filter('[data-testid="notification-settings-form"] input[type="checkbox"]:checked'));

        $userRepository = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $userRepository);
        $parent = $userRepository->findOneBy(['email' => 'weekly-nc-parent@example.com']);
        self::assertInstanceOf(User::class, $parent);
        $preferences = static::getContainer()->get(\App\Service\Notification\NotificationPreferences::class);
        self::assertInstanceOf(\App\Service\Notification\NotificationPreferences::class, $preferences);
        self::assertTrue($preferences->skipsDelivery($parent, \App\Enum\NotificationType::ChildNewContent));
    }

    public function testUnlinkedParentGets404AndStudentGets403(): void
    {
        $student = $this->createActive('weekly-linked@example.com', UserRole::Student, 'Ada', 'Yılmaz');
        $this->completeOnboarding($student, GradeLevel::Grade5);
        $other = $this->createActive('weekly-other@example.com', UserRole::Student, 'Bora', 'Kaya');
        $this->completeOnboarding($other, GradeLevel::Grade5);
        $this->createActive('weekly-owner@example.com', UserRole::Parent, 'Murat', 'Demir');
        $this->createActive('weekly-stranger@example.com', UserRole::Parent, 'Selin', 'Ak');
        $this->link('weekly-linked@example.com', 'weekly-owner@example.com');
        $reference = $this->referenceFor('weekly-owner@example.com', 'Ada Yılmaz');

        $stranger = static::createClient();
        $this->login($stranger, 'weekly-stranger@example.com');
        $stranger->request('GET', '/veli/cocuk/'.$reference.'/haftalik');
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $learner = static::createClient();
        $this->login($learner, 'weekly-linked@example.com');
        $learner->request('GET', '/veli/cocuk/'.$reference.'/haftalik');
        self::assertResponseStatusCodeSame(403);
    }

    public function testEmptyWeekShowsEmptyState(): void
    {
        $student = $this->createActive('weekly-empty-student@example.com', UserRole::Student, 'Ada', 'Yılmaz');
        $this->completeOnboarding($student, GradeLevel::Grade5);
        $this->createActive('weekly-empty-parent@example.com', UserRole::Parent, 'Murat', 'Demir');
        $this->link('weekly-empty-student@example.com', 'weekly-empty-parent@example.com');
        $reference = $this->referenceFor('weekly-empty-parent@example.com', 'Ada Yılmaz');

        $client = static::createClient();
        $this->login($client, 'weekly-empty-parent@example.com');
        $client->request('GET', '/veli/cocuk/'.$reference.'/haftalik');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="weekly-empty"]');
        self::assertStringContainsString('Bu hafta tamamlanan test veya konu yok.', (string) $client->getResponse()->getContent());
    }

    /**
     * @return array{current: string, last: string, releaser: string}
     */
    private function seedCatalog(string $prefix): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $container = static::getContainer();
        $factory = $container->get(UserFactory::class);
        $users = $container->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserRepository::class, $users);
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

        $subjects = $container->get(SubjectManager::class);
        $programs = $container->get(CurriculumProgramManager::class);
        $units = $container->get(CurriculumUnitManager::class);
        $topics = $container->get(CurriculumTopicManager::class);
        $outcomes = $container->get(CurriculumLearningOutcomeManager::class);
        $questions = $container->get(QuestionManager::class);
        $assessments = $container->get(AssessmentManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        self::assertInstanceOf(CurriculumProgramManager::class, $programs);
        self::assertInstanceOf(CurriculumUnitManager::class, $units);
        self::assertInstanceOf(CurriculumTopicManager::class, $topics);
        self::assertInstanceOf(CurriculumLearningOutcomeManager::class, $outcomes);
        self::assertInstanceOf(QuestionManager::class, $questions);
        self::assertInstanceOf(AssessmentManager::class, $assessments);

        $subject = $subjects->create($author, $prefix.'_s', 'Matematik', 'create_s');
        $program = $programs->createDraft($subject, $author, GradeLevel::Grade5, $prefix.'_p', 'P', '1.0', 'create_p');
        $unit = $units->create($program, $author, $prefix.'_u', 'U', 1, 'create_u');
        $topic = $topics->createRoot($unit, $author, $prefix.'_t', 'T', 1, 'create_t');
        $outcome = $outcomes->create($topic, $author, $prefix.'_lo', 'Kazanim', 1, 'create_lo');
        $programs->publish($program, $author, 'publish_p');

        $first = $this->question($questions, $author, $publisher, $subject, $outcome, 'Gizli soru koku bir');
        $second = $this->question($questions, $author, $publisher, $subject, $outcome, 'Gizli soru koku iki');
        $current = $this->publishAssessment($assessments, $author, $publisher, $subject, 'Bu hafta testi', $first, $second);
        $third = $this->question($questions, $author, $publisher, $subject, $outcome, 'Gizli soru koku uc');
        $fourth = $this->question($questions, $author, $publisher, $subject, $outcome, 'Gizli soru koku dort');
        $last = $this->publishAssessment($assessments, $author, $publisher, $subject, 'Gecen hafta testi', $third, $fourth);
        self::ensureKernelShutdown();

        return [
            'current' => $current->getCode(),
            'last' => $last->getCode(),
            'releaser' => $prefix.'-sa@example.com',
        ];
    }

    private function question(QuestionManager $questions, User $author, User $publisher, \App\Entity\Subject $subject, \App\Entity\CurriculumLearningOutcome $outcome, string $stem): \App\Entity\Question
    {
        $question = $questions->createDraftQuestion(
            $author,
            QuestionScope::Platform,
            null,
            $subject,
            GradeLevel::Grade5,
            QuestionType::SingleChoice,
            QuestionContentDocument::paragraph($stem),
            null,
            [
                ['stableKey' => 'opt_a', 'content' => QuestionContentDocument::paragraph($stem.' A'), 'position' => 1],
                ['stableKey' => 'opt_b', 'content' => QuestionContentDocument::paragraph($stem.' B'), 'position' => 2],
            ],
            ['correctStableKey' => 'opt_b'],
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            QuestionDifficulty::Easy,
            'create_q_'.substr(sha1($stem), 0, 12),
        );
        $questions->submitForReview($question, $author, 'ready_for_review');
        $questions->publish($question, $publisher, 'publish_approved');

        return $question;
    }

    private function publishAssessment(AssessmentManager $assessments, User $author, User $publisher, \App\Entity\Subject $subject, string $title, \App\Entity\Question $first, \App\Entity\Question $second): Assessment
    {
        $revisions = static::getContainer()->get(QuestionRevisionRepository::class);
        self::assertInstanceOf(QuestionRevisionRepository::class, $revisions);
        $items = [];
        $position = 1;
        foreach ([$first, $second] as $question) {
            $revision = $revisions->findForQuestionNumber($question, $question->getCurrentRevisionNumber());
            self::assertNotNull($revision);
            $items[] = [
                'questionId' => $question->getId(),
                'questionRevisionId' => $revision->getId(),
                'position' => $position,
                'points' => '1.00',
                'penaltyPoints' => '0.00',
                'required' => true,
            ];
            ++$position;
        }
        $assessment = $assessments->createDraftAssessment(
            $author,
            AssessmentScope::Platform,
            null,
            AssessmentType::Quiz,
            GradeLevel::Grade5,
            $title,
            null,
            null,
            null,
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
                'items' => $items,
            ]],
            'create_'.substr(sha1($title), 0, 16),
            $subject,
        );
        $assessments->submitForReview($assessment, $author, 'ready_for_review');
        $assessments->publish($assessment, $publisher, 'publish_approved');
        $packages = static::getContainer()->get(AccessPackageManager::class);
        self::assertInstanceOf(AccessPackageManager::class, $packages);
        $packages->setAssessmentAccessPolicy($assessment, $publisher, ResourceAccessClass::Free, 'test_seed_free');

        return $assessment;
    }

    private function finishReleased(User $student, string $code, string $releaserEmail, bool $firstCorrect, bool $secondCorrect, bool $release = true): void
    {
        $client = static::createClient();
        $this->login($client, $student->getEmail());
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code);
        $client->submit($crawler->filter('#student-test-start')->form());
        $client->followRedirect();
        foreach ([1 => $firstCorrect, 2 => $secondCorrect] as $position => $correct) {
            $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/coz?s='.$position);
            $client->request('POST', '/ogrenci/testler/'.$code.'/cevap', [
                '_token' => (string) $crawler->filter('#student-test-answer input[name="_token"]')->attr('value'),
                'position' => (string) $position,
                'choice' => $correct ? '2' : '1',
                'expected_version' => (string) $crawler->filter('input[name="expected_version"]')->attr('value'),
            ]);
            $client->followRedirect();
        }
        $crawler = $client->request('GET', '/ogrenci/testler/'.$code.'/coz?s=1');
        $client->request('POST', '/ogrenci/testler/'.$code.'/bitir', [
            '_token' => (string) $crawler->filter('#student-test-finish input[name="_token"]')->attr('value'),
            'confirm' => '1',
        ]);
        $client->followRedirect();
        self::assertResponseIsSuccessful();

        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        $attempts = static::getContainer()->get(AssessmentAttemptRepository::class);
        $runs = static::getContainer()->get(AssessmentScoringRunRepository::class);
        $releases = static::getContainer()->get(AssessmentResultReleaseManager::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(AssessmentAttemptRepository::class, $attempts);
        self::assertInstanceOf(AssessmentScoringRunRepository::class, $runs);
        self::assertInstanceOf(AssessmentResultReleaseManager::class, $releases);
        $fresh = $users->findOneBy(['email' => $student->getEmail()]);
        $releaser = $users->findOneBy(['email' => $releaserEmail]);
        self::assertInstanceOf(User::class, $fresh);
        self::assertInstanceOf(User::class, $releaser);
        $attempt = null;
        foreach ($attempts->findBy(['user' => $fresh], ['submittedAt' => 'DESC']) as $row) {
            $attempt = $row;
            break;
        }
        self::assertNotNull($attempt);
        $run = $runs->findLatestForAttempt($attempt->getId());
        self::assertNotNull($run);
        if ($release) {
            $releases->release($run, $releaser, 'weekly_seed_release');
        }
        self::ensureKernelShutdown();
    }

    private function completeTopic(string $email, string $topicName, string $subjectName): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getConnection()->executeStatement(
            'INSERT INTO student_topic_progress (user_id, topic_id, subject_slug, unit_slug, topic_slug, subject_name, topic_name, first_seen_at, last_seen_at, completed_at)
             SELECT u.id, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM users u WHERE u.email = ?',
            ['topic-weekly-1', 'matematik', 'sayilar', 'bu-hafta', $subjectName, $topicName, $email],
        );
        self::ensureKernelShutdown();
    }

    private function currentMonday(): string
    {
        return (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul')))
            ->modify('monday this week')
            ->format('Y-m-d');
    }

    private function previousMonday(): string
    {
        return (new \DateTimeImmutable($this->currentMonday(), new \DateTimeZone('Europe/Istanbul')))
            ->modify('-7 days')
            ->format('Y-m-d');
    }

    private function referenceFor(string $parentEmail, string $displayName): string
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        $query = static::getContainer()->get(ParentLinkQuery::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(ParentLinkQuery::class, $query);
        $parent = $users->findOneBy(['email' => $parentEmail]);
        self::assertInstanceOf(User::class, $parent);
        foreach ($query->childrenForParent($parent) as $child) {
            if ($child->displayName === $displayName) {
                $reference = $child->reference;
                self::ensureKernelShutdown();

                return $reference;
            }
        }
        self::fail('Missing child reference.');
    }

    private function link(string $studentEmail, string $parentEmail): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        $manager = static::getContainer()->get(ParentStudentLinkCodeManager::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(ParentStudentLinkCodeManager::class, $manager);
        $student = $users->findOneBy(['email' => $studentEmail]);
        $parent = $users->findOneBy(['email' => $parentEmail]);
        self::assertInstanceOf(User::class, $student);
        self::assertInstanceOf(User::class, $parent);
        $issued = $manager->issue($student);
        $manager->redeem($parent, $issued->displayCode, '203.0.113.90');
        self::ensureKernelShutdown();
    }

    private function login(KernelBrowser $client, string $email): void
    {
        $crawler = $client->request('GET', '/giris');
        $client->submit($crawler->selectButton('Giriş yap')->form([
            '_username' => $email,
            '_password' => 'Guclu-Parola-123!',
        ]));
    }

    private function createActive(string $email, UserRole $role, string $first = 'Ayşe', string $last = 'Yılmaz'): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        $lifecycle = static::getContainer()->get(UserAccountLifecycle::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserAccountLifecycle::class, $lifecycle);
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', $first, $last, $role);
        if (UserStatus::PendingVerification === $user->getStatus()) {
            $lifecycle->markEmailVerifiedAndActivate($user);
        }
        self::ensureKernelShutdown();

        return $user;
    }

    private function completeOnboarding(User $user, GradeLevel $grade): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $users = static::getContainer()->get(UserRepository::class);
        $manager = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(UserRepository::class, $users);
        self::assertInstanceOf(StudentProfileManager::class, $manager);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);
        $dto = new StudentProfileRequest();
        $dto->gradeLevel = $grade;
        $manager->completeOnboarding($fresh, $dto);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        SchoolListFixtures::assignStudentSchool($em, $fresh);
        self::ensureKernelShutdown();
    }

    private function purge(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            $connection = $em->getConnection();
            if ($connection->createSchemaManager()->tablesExist(['student_topic_progress'])) {
                $connection->executeStatement('DELETE FROM student_topic_progress');
            }
            $connection->executeStatement('DELETE FROM parent_weekly_emails');
            $connection->executeStatement("DELETE n FROM user_notifications n INNER JOIN users u ON u.id = n.recipient_id WHERE u.email LIKE 'weekly-%'");
            QuestionBankDbCleanup::deleteTables($connection, [
                'student_profiles',
                'security_audit_events',
            ]);
            foreach (['curriculum_learning_outcomes', 'curriculum_topics', 'curriculum_units', 'curriculum_programs'] as $table) {
                if ($connection->createSchemaManager()->tablesExist([$table])) {
                    $connection->executeStatement('DELETE FROM '.$table.' WHERE code LIKE \'wk%\'');
                }
            }
            if ($connection->createSchemaManager()->tablesExist(['subjects'])) {
                $connection->executeStatement('DELETE FROM subjects WHERE code LIKE \'wk%\'');
            }
            if ($connection->createSchemaManager()->tablesExist(['users'])) {
                $connection->executeStatement('DELETE FROM users WHERE email LIKE \'weekly-%\' OR email LIKE \'wk%\'');
            }
            if ($connection->createSchemaManager()->tablesExist(['institutions'])) {
                $connection->executeStatement("DELETE FROM institutions WHERE slug = 'bireysel-deneme'");
            }
        } catch (\Throwable) {
        }
        self::ensureKernelShutdown();
    }
}
