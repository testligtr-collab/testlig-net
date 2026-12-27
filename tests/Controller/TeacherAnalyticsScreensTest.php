<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\Assessment;
use App\Entity\AssessmentDelivery;
use App\Entity\AssessmentDeliveryRecipient;
use App\Entity\AssessmentPublication;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\QuestionRevision;
use App\Entity\User;
use App\Enum\AssessmentDeliveryAudienceType;
use App\Enum\AssessmentScope;
use App\Enum\AssessmentType;
use App\Enum\GradeLevel;
use App\Enum\NavigationMode;
use App\Enum\OptionOrderMode;
use App\Enum\QuestionOrderMode;
use App\Enum\ResultReleasePolicy;
use App\Repository\AssessmentPublicationRepository;
use App\Repository\QuestionRevisionRepository;
use App\Service\AssessmentScoringManager;
use App\Service\InvitationCodeDigestHasher;
use App\Tests\Support\AssessmentAttemptTestFixtures;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class TeacherAnalyticsScreensTest extends WebTestCase
{
    use AssessmentAttemptTestFixtures;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupDeliveryFixtures();
    }

    protected function tearDown(): void
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $this->rebindDeliveryFixtures();
        $this->cleanupDeliveryFixtures();
        self::ensureKernelShutdown();
        parent::tearDown();
    }

    public function testTeacherSeesOutcomeItemAndTrendScreens(): void
    {
        $ctx = $this->institutionDelivery('m13a');
        $this->finishWrong($ctx);

        $hasher = $this->hasher();
        $deliveryRef = $hasher->workspaceReference('delivery', $ctx['delivery']->getId());
        $classroomRef = $hasher->workspaceReference('classroom', $ctx['classroom']->getId());
        // Institution overview: the classroom's test success is computed from its own deliveries only.
        $workspaceQuery = static::getContainer()->get(\App\Service\InstitutionWorkspaceQuery::class);
        self::assertInstanceOf(\App\Service\InstitutionWorkspaceQuery::class, $workspaceQuery);
        $averages = $workspaceQuery->classroomAverages($ctx['classroom']->getInstitution());
        self::assertArrayHasKey($classroomRef, $averages);
        self::assertSame(1, $averages[$classroomRef]['results']);
        self::assertSame(0, $averages[$classroomRef]['average']);
        $enrollment = $this->em->getRepository(ClassroomStudentEnrollment::class)->findOneBy([
            'classroom' => $ctx['classroom'],
            'studentMembership' => $ctx['studentMembership'],
        ]);
        self::assertInstanceOf(ClassroomStudentEnrollment::class, $enrollment);
        $studentRef = $hasher->workspaceReference('student_enrollment', $enrollment->getId());

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, 'm13a-teacher@example.com');

        $client->request('GET', '/ogretmen/siniflarim');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="teacher-class-progress"]');

        $client->request('GET', '/ogretmen/atamalar/'.$deliveryRef.'/sonuclar');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="results-analysis-link"]');

        $client->request('GET', '/ogretmen/atamalar/'.$deliveryRef.'/analiz');
        self::assertResponseIsSuccessful();
        self::assertSame('no-store, private', $client->getResponse()->headers->get('Cache-Control'));
        self::assertSelectorTextContains('[data-testid="teacher-test-analysis"]', 'Kurum testi m13a');
        self::assertSelectorTextContains('[data-testid="analysis-outcomes"]', 'lo_m13a');
        self::assertSelectorTextContains('[data-testid="analysis-items"]', '%0');
        self::assertSelectorTextContains('[data-testid="analysis-items"]', 'A (1)');
        self::assertSelectorTextContains('[data-testid="analysis-hardest"]', 'En çok zorlanılan sorular');
        self::assertSelectorTextContains('[data-testid="analysis-hardest"]', '%0 doğru');
        self::assertStringNotContainsString('opt_a', (string) $client->getResponse()->getContent());
        self::assertStringNotContainsString('style=', (string) $client->getResponse()->getContent());

        $client->request('GET', '/ogretmen/siniflar/'.$classroomRef.'/gelisim');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('[data-testid="progress-students"]', 'A U');
        self::assertSelectorTextContains('[data-testid="progress-students"]', 'Ortalama %');
        self::assertSelectorTextContains('.pui-stats', 'Sınıf ortalaması');

        $client->request('GET', '/ogretmen/siniflar/'.$classroomRef.'/gelisim/'.$studentRef);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('[data-testid="progress-chart"]');
        self::assertSelectorTextContains('[data-testid="progress-points"]', 'Kurum testi m13a');
        self::assertSelectorExists('meter');
    }

    public function testOtherTeacherStudentAndUnknownStudentAreHidden(): void
    {
        $own = $this->institutionDelivery('m13own');
        $other = $this->institutionDelivery('m13oth');
        $hasher = $this->hasher();
        $ownDelivery = $hasher->workspaceReference('delivery', $own['delivery']->getId());
        $ownClassroom = $hasher->workspaceReference('classroom', $own['classroom']->getId());
        $otherDelivery = $hasher->workspaceReference('delivery', $other['delivery']->getId());
        $otherClassroom = $hasher->workspaceReference('classroom', $other['classroom']->getId());
        $enrollment = $this->em->getRepository(ClassroomStudentEnrollment::class)->findOneBy([
            'classroom' => $own['classroom'],
            'studentMembership' => $own['studentMembership'],
        ]);
        self::assertInstanceOf(ClassroomStudentEnrollment::class, $enrollment);
        $studentRef = $hasher->workspaceReference('student_enrollment', $enrollment->getId());

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, 'm13own-teacher@example.com');
        $client->request('GET', '/ogretmen/atamalar/'.$otherDelivery.'/analiz');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/ogretmen/siniflar/'.$otherClassroom.'/gelisim');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/ogretmen/siniflar/'.$ownClassroom.'/gelisim/'.str_repeat('a', 20));
        self::assertResponseStatusCodeSame(404);

        self::ensureKernelShutdown();
        $client = static::createClient();
        $this->login($client, 'm13own-student@example.com');
        $client->request('GET', '/ogretmen/atamalar/'.$ownDelivery.'/analiz');
        self::assertResponseStatusCodeSame(404);
        $client->request('GET', '/ogretmen/siniflar/'.$ownClassroom.'/gelisim/'.$studentRef);
        self::assertResponseStatusCodeSame(404);
    }

    /**
     * @return array{
     *     student: User,
     *     studentMembership: \App\Entity\InstitutionMembership,
     *     classroom: \App\Entity\Classroom,
     *     delivery: AssessmentDelivery
     * }
     */
    private function institutionDelivery(string $prefix): array
    {
        $ctx = $this->publishedDeliveryContext($prefix);
        $subject = $this->subjects()->create($ctx['sa'], 'math_'.$prefix.'_i', 'Math '.$prefix.' kurum', 'create_subj_i');
        $draft = $this->programs()->createDraft($subject, $ctx['sa'], GradeLevel::Grade9, 'math_'.$prefix.'_i', 'Math', '1.0', 'prog_i');
        $unit = $this->units()->create($draft, $ctx['sa'], 'u1', 'Unit', 1, 'create_u_i');
        $topic = $this->topics()->createRoot($unit, $ctx['sa'], 't1', 'Topic', 1, 'create_t_i');
        $outcome = $this->outcomes()->create($topic, $ctx['sa'], 'lo_'.$prefix, 'Outcome', 1, 'create_lo_i');
        $this->programs()->publish($draft, $ctx['sa'], 'pub_curr_i');
        $question = $this->createPublishedPlatformQuestion($ctx['sa'], $ctx['reviewer'], $subject, $outcome, $prefix.'_i');
        $revisions = static::getContainer()->get(QuestionRevisionRepository::class);
        self::assertInstanceOf(QuestionRevisionRepository::class, $revisions);
        $revision = $revisions->findForQuestionNumber($question, 1);
        self::assertInstanceOf(QuestionRevision::class, $revision);
        $assessment = $this->assessments()->createDraftAssessment(
            $ctx['owner'],
            AssessmentScope::Institution,
            $ctx['institution'],
            AssessmentType::Quiz,
            GradeLevel::Grade9,
            'Kurum testi '.$prefix,
            null,
            null,
            3600,
            NavigationMode::Free,
            QuestionOrderMode::Fixed,
            OptionOrderMode::Fixed,
            ResultReleasePolicy::Immediate,
            null,
            [$this->sectionWithItem($question, $revision)],
            'create_inst_'.$prefix,
            $subject,
        );
        $this->assessments()->submitForReview($assessment, $ctx['owner'], 'submit_inst_'.$prefix);
        $assessment = $this->em->find(Assessment::class, $assessment->getId());
        self::assertInstanceOf(Assessment::class, $assessment);
        $publisher = $this->users->find($ctx['sa']->getId());
        self::assertInstanceOf(User::class, $publisher);
        $this->assessments()->publish($assessment, $publisher, 'publish_inst_'.$prefix);
        $assessment = $this->em->find(Assessment::class, $assessment->getId());
        self::assertInstanceOf(Assessment::class, $assessment);
        $publications = static::getContainer()->get(AssessmentPublicationRepository::class);
        self::assertInstanceOf(AssessmentPublicationRepository::class, $publications);
        $publication = $publications->findOneBy(['assessment' => $assessment, 'publicationNumber' => 1]);
        self::assertInstanceOf(AssessmentPublication::class, $publication);
        [$opens, $closes] = $this->defaultWindow();
        $delivery = $this->deliveries()->createDraft(
            $ctx['institution'],
            $publication,
            AssessmentDeliveryAudienceType::Classroom,
            $ctx['classroom'],
            null,
            $ctx['owner'],
            $opens,
            $closes,
            2,
            null,
            null,
            'create_del_'.$prefix,
        );
        $this->deliveries()->activate($delivery, $ctx['owner'], 'activate_del_'.$prefix);
        $delivery = $this->em->find(AssessmentDelivery::class, $delivery->getId());
        self::assertInstanceOf(AssessmentDelivery::class, $delivery);
        $recipient = $this->em->getRepository(AssessmentDeliveryRecipient::class)->findOneBy([
            'delivery' => $delivery,
            'user' => $ctx['student'],
        ]);
        self::assertInstanceOf(AssessmentDeliveryRecipient::class, $recipient);

        return [
            'student' => $ctx['student'],
            'studentMembership' => $ctx['studentMembership'],
            'classroom' => $ctx['classroom'],
            'delivery' => $delivery,
        ];
    }

    /**
     * @param array{student: User, delivery: AssessmentDelivery} $ctx
     */
    private function finishWrong(array $ctx): void
    {
        $student = $this->reloadUser($ctx['student']->getId());
        $attempt = $this->attempts()->startAttempt(
            $this->reloadDelivery($ctx['delivery']->getId()),
            $student,
            'start_m13a',
        );
        $this->attempts()->saveAnswer(
            $attempt,
            $this->firstAttemptItem($attempt),
            $student,
            $this->singleChoicePayload('opt_a'),
            0,
            'save_m13a',
        );
        $this->attempts()->submit($attempt, $student, 'submit_m13a');
        $scoring = static::getContainer()->get(AssessmentScoringManager::class);
        self::assertInstanceOf(AssessmentScoringManager::class, $scoring);
        $scoring->scoreAttempt($this->reloadAttempt($attempt->getId()), null, 'score_m13a');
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

    private function hasher(): InvitationCodeDigestHasher
    {
        $service = static::getContainer()->get(InvitationCodeDigestHasher::class);
        self::assertInstanceOf(InvitationCodeDigestHasher::class, $service);

        return $service;
    }
}
