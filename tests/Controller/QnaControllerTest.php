<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Dto\StudentProfileRequest;
use App\Dto\TeacherProfessionalProfileRequest;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\ResourceAccessClass;
use App\Enum\SecurityAuditAction;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\UserRepository;
use App\Service\AccessPackageManager;
use App\Service\CatalogTopicLessonManager;
use App\Service\CatalogWriteService;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\LearningContentManager;
use App\Service\StudentProfileManager;
use App\Service\SubjectManager;
use App\Service\TeacherProfessionalProfileManager;
use App\Service\UserFactory;
use App\Tests\Support\AccessEntitlementDbCleanup;
use App\Tests\Support\LearningContentDbCleanup;
use App\Tests\Support\QnaDbCleanup;
use App\Tests\Support\QuestionBankDbCleanup;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Uid\UuidV7;

final class QnaControllerTest extends WebTestCase
{
    public function testAnonymousRedirectsToLogin(): void
    {
        $client = static::createClient();
        foreach ([
            '/ogrenci/soru-cevap',
            '/ogrenci/soru-cevap/yeni',
            '/calisma-alani/soru-cevap',
            '/yonetim/bolum/soru-cevap',
            '/yonetim/bolum/soru-cevap/uzman-atamalari',
        ] as $path) {
            $client->request('GET', $path);
            self::assertResponseRedirects('/giris');
        }
    }

    public function testRealHttpEndToEndScopeAssignmentAnswerRevocationAndIsolation(): void
    {
        $seed = $this->seedWorld();

        // 1. Student flow: topic page has slug link (no UUIDs), CSRF & validation enforced, PRG & HTML escape work.
        $studentClient = $this->newClient();
        $this->login($studentClient, $seed['studentEmail']);

        $studentClient->request('GET', $seed['topicPath']);
        self::assertResponseIsSuccessful();
        $topicHtml = (string) $studentClient->getResponse()->getContent();
        self::assertSelectorExists('a[href^="/ogrenci/soru-cevap/yeni?ders="]');
        self::assertDoesNotMatchRegularExpression('/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i', $topicHtml);

        $crawler = $studentClient->request('GET', '/ogrenci/soru-cevap/yeni?ders=matematik-qna&unite=sayilar-qna&konu=toplama-qna');
        self::assertResponseIsSuccessful();
        $token = (string) $crawler->filter('input[name="_token"]')->attr('value');

        // Bad CSRF -> 403
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => 'gecersiz-csrf',
            'topic_key' => $seed['topicKey'],
            'question_text' => 'Gecerli uzunlukta soru metni.',
        ]);
        self::assertResponseStatusCodeSame(403);

        // Invalid topic -> 422
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => $token,
            'topic_key' => 'yok/yok/yok',
            'question_text' => 'Gecerli uzunlukta soru metni.',
        ]);
        self::assertResponseStatusCodeSame(422);

        // Empty / whitespace -> 422
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => $token,
            'topic_key' => $seed['topicKey'],
            'question_text' => "   \t\n ",
        ]);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('[role="alert"]', 'Soru metni boş olamaz.');

        // Too long -> 422
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => $token,
            'topic_key' => $seed['topicKey'],
            'question_text' => str_repeat('a', 2001),
        ]);
        self::assertResponseStatusCodeSame(422);

        // Valid POST -> 303 PRG to detail; HTML escaped; no script execution.
        $xssPayload = '<script>alert("xss")</script> Toplama sorusu '.str_repeat('uzunkelimesarmalama', 8);
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => $token,
            'topic_key' => $seed['topicKey'],
            'question_text' => $xssPayload,
        ]);
        self::assertResponseStatusCodeSame(303);
        $studentClient->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('body', 'Yanıt bekliyor');
        $detailHtml = (string) $studentClient->getResponse()->getContent();
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $detailHtml);
        self::assertStringNotContainsString('<script>alert(', $detailHtml);

        $detailPath = $studentClient->getRequest()->getPathInfo();
        $questionId = basename($detailPath);

        // Ask a second pending question so we can test pre-rendered form submission after revocation.
        $crawler2 = $studentClient->request('GET', '/ogrenci/soru-cevap/yeni?ders=matematik-qna&unite=sayilar-qna&konu=toplama-qna');
        $token2 = (string) $crawler2->filter('input[name="_token"]')->attr('value');
        $studentClient->request('POST', '/ogrenci/soru-cevap/yeni', [
            '_token' => $token2,
            'topic_key' => $seed['topicKey'],
            'question_text' => 'Ikinci bekleyen toplama sorusu',
        ]);
        self::assertResponseStatusCodeSame(303);
        $studentClient->followRedirect();
        $secondDetailPath = $studentClient->getRequest()->getPathInfo();
        $secondQuestionId = basename($secondDetailPath);

        $studentClient->request('GET', '/ogrenci/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Toplama');
        self::assertSelectorTextContains('body', 'Yanıt bekliyor');

        // 2. Other student cannot read question detail (404) and sees empty list.
        $otherClient = $this->newClient();
        $this->login($otherClient, $seed['otherStudentEmail']);
        $otherClient->request('GET', '/ogrenci/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Henüz gönderdiğin bir soru yok.');
        self::assertStringNotContainsString('uzunkelimesarmalama', (string) $otherClient->getResponse()->getContent());
        $otherClient->request('GET', $detailPath);
        self::assertResponseStatusCodeSame(404);

        // 3. Unauthorized workspace roles (Teacher, Moderator, Student, Admin) -> 403 on workspace Q&A & answer POST.
        foreach ([$seed['teacherEmail'], $seed['moderatorEmail'], $seed['studentEmail'], $seed['adminEmail']] as $email) {
            $denied = $this->newClient();
            $this->login($denied, $email);
            $denied->request('GET', '/calisma-alani/soru-cevap');
            self::assertResponseStatusCodeSame(403);
            $denied->request('GET', '/calisma-alani/soru-cevap/'.$questionId);
            self::assertResponseStatusCodeSame(403);
            $denied->request('POST', '/calisma-alani/soru-cevap/'.$questionId.'/yanitla', ['answer_text' => 'Deneme']);
            self::assertResponseStatusCodeSame(403);
        }

        // 4. ExpertTeacher BEFORE assignment (even with self-edited profile) sees fail-closed empty queue and opaque 404 on detail/POST.
        $expertClient = $this->newClient();
        $this->login($expertClient, $seed['expertEmail']);
        $expertClient->request('GET', '/calisma-alani/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorExists('#teacher-sidebar a[href="/calisma-alani/soru-cevap"][aria-current="page"]');
        self::assertSelectorTextContains('body', 'Kapsamınızda görüntülenecek soru yok');
        self::assertStringNotContainsString('uzunkelimesarmalama', (string) $expertClient->getResponse()->getContent());

        $expertClient->request('GET', '/calisma-alani/soru-cevap/'.$questionId);
        self::assertResponseStatusCodeSame(404);
        $expertClient->request('POST', '/calisma-alani/soru-cevap/'.$questionId.'/yanitla', ['answer_text' => 'Yetkisiz yanit']);
        self::assertResponseStatusCodeSame(404);

        // 5. Admin (ROLE_ADMIN), Expert, Teacher are denied /yonetim/bolum/soru-cevap & assignment routes (403).
        $fakeAssignmentId = (new UuidV7())->toRfc4122();
        foreach ([$seed['adminEmail'], $seed['expertEmail'], $seed['teacherEmail']] as $email) {
            $denied = $this->newClient();
            $this->login($denied, $email);
            $denied->request('GET', '/yonetim/bolum/soru-cevap');
            self::assertResponseStatusCodeSame(403);
            $denied->request('GET', '/yonetim/bolum/soru-cevap/uzman-atamalari');
            self::assertResponseStatusCodeSame(403);
            $denied->request('POST', '/yonetim/bolum/soru-cevap/uzman-atamalari', [
                'expert_id' => $seed['expertId'],
                'subject_id' => $seed['subjectId'],
            ]);
            self::assertResponseStatusCodeSame(403);
            $denied->request('POST', '/yonetim/bolum/soru-cevap/uzman-atamalari/'.$fakeAssignmentId.'/kaldir');
            self::assertResponseStatusCodeSame(403);
        }

        // 6. SuperAdmin inspects /yonetim/bolum/soru-cevap (privacy bounds kept, CTA visible), then opens assignment screen.
        $saClient = $this->newClient();
        $this->login($saClient, $seed['saEmail']);
        $saClient->request('GET', '/yonetim');
        self::assertResponseIsSuccessful();
        $qnaLink = $saClient->getCrawler()->filter('#panel-sidebar a[href="/yonetim/bolum/soru-cevap"]');
        self::assertCount(1, $qnaLink);

        $saClient->request('GET', '/yonetim/bolum/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Soru-cevap');
        self::assertSelectorExists('a[href="/yonetim/bolum/soru-cevap/uzman-atamalari"]');
        self::assertSelectorTextContains('[data-metric="total"]', '2');
        self::assertSelectorTextContains('[data-metric="pending"]', '2');
        self::assertSelectorTextContains('[data-metric="answered"]', '0');
        self::assertSelectorTextContains('.aui-qna__table', '1. sınıf · Matematik · Sayılar · Toplama');
        self::assertSelectorTextContains('.aui-qna__table', 'Yanıt bekliyor');

        $adminHtml = (string) $saClient->getResponse()->getContent();
        self::assertStringNotContainsString($seed['studentEmail'], $adminHtml);
        self::assertStringNotContainsString('OgrenciAd', $adminHtml);
        self::assertStringNotContainsString('uzunkelimesarmalama', $adminHtml);
        self::assertStringNotContainsString('alert(', $adminHtml);
        self::assertSelectorNotExists('.aui-qna form');
        self::assertSelectorNotExists('.aui-qna textarea');
        self::assertSelectorNotExists('.aui-qna button');
        self::assertStringNotContainsString('Yanıtı gönder', $adminHtml);
        self::assertStringNotContainsString('/yanitla', $adminHtml);

        $assignCrawler = $saClient->request('GET', '/yonetim/bolum/soru-cevap/uzman-atamalari');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Uzman ders atamaları');
        $assignToken = (string) $assignCrawler->filter('form.aui-qna-assign-form input[name="_token"]')->attr('value');

        // Bad CSRF on assign -> 403 and zero rows inserted.
        $saClient->request('POST', '/yonetim/bolum/soru-cevap/uzman-atamalari', [
            '_token' => 'kotu-csrf',
            'expert_id' => $seed['expertId'],
            'subject_id' => $seed['subjectId'],
        ]);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->countActiveAssignments());

        // Ineligible targets / inactive subject -> 422 and zero rows inserted.
        foreach ([
            [$seed['teacherId'], $seed['subjectId']],
            [$seed['unverifiedExpertId'], $seed['subjectId']],
            [$seed['inactiveExpertId'], $seed['subjectId']],
            [$seed['expertId'], $seed['inactiveSubjectId']],
        ] as [$badExpert, $badSubject]) {
            $saClient->request('POST', '/yonetim/bolum/soru-cevap/uzman-atamalari', [
                '_token' => $assignToken,
                'expert_id' => $badExpert,
                'subject_id' => $badSubject,
            ]);
            self::assertResponseStatusCodeSame(422);
        }
        self::assertSame(0, $this->countActiveAssignments());

        // SuperAdmin assigns Expert B to Fen Bilimleri (otherSubject) -> Matematik questions remain hidden from Expert B.
        $saClient->request('POST', '/yonetim/bolum/soru-cevap/uzman-atamalari', [
            '_token' => $assignToken,
            'expert_id' => $seed['otherExpertId'],
            'subject_id' => $seed['otherSubjectId'],
        ]);
        self::assertResponseStatusCodeSame(303);

        $otherExpertClient = $this->newClient();
        $this->login($otherExpertClient, $seed['otherExpertEmail']);
        $otherExpertClient->request('GET', '/calisma-alani/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Bekleyen soru yok');
        self::assertStringNotContainsString('uzunkelimesarmalama', (string) $otherExpertClient->getResponse()->getContent());
        $otherExpertClient->request('GET', '/calisma-alani/soru-cevap/'.$questionId);
        self::assertResponseStatusCodeSame(404);
        $otherExpertClient->request('POST', '/calisma-alani/soru-cevap/'.$questionId.'/yanitla', ['answer_text' => 'Farkli ders']);
        self::assertResponseStatusCodeSame(404);

        // SuperAdmin assigns Expert A to Matematik via real form -> 303 PRG -> duplicate submit keeps 1 active row for Expert A.
        $this->useClient($saClient);
        $saClient->request('POST', '/yonetim/bolum/soru-cevap/uzman-atamalari', [
            '_token' => $assignToken,
            'expert_id' => $seed['expertId'],
            'subject_id' => $seed['subjectId'],
        ]);
        self::assertResponseStatusCodeSame(303);
        $assignCrawler = $saClient->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Uzman ders ataması kaydedildi.');
        self::assertSelectorTextContains('.aui-qna-assign__table', $seed['expertEmail']);
        self::assertSelectorTextContains('.aui-qna-assign__table', 'Matematik');

        // Duplicate POST -> no second active row for Expert A + Matematik.
        $saClient->request('POST', '/yonetim/bolum/soru-cevap/uzman-atamalari', [
            '_token' => $assignToken,
            'expert_id' => $seed['expertId'],
            'subject_id' => $seed['subjectId'],
        ]);
        self::assertResponseStatusCodeSame(303);
        $assignCrawler = $saClient->followRedirect();
        self::assertSame(2, $this->countActiveAssignments()); // Expert A + Matematik, Expert B + Fen Bilimleri

        // Find the revoke form for Expert A's assignment.
        $expertARevokeAction = '';
        $expertARevokeToken = '';
        foreach ($assignCrawler->filter('[data-qna-assignment-row]') as $rowNode) {
            $rowText = $rowNode->textContent;
            if (str_contains($rowText, $seed['expertEmail'])) {
                $rowCrawler = new \Symfony\Component\DomCrawler\Crawler($rowNode);
                $expertARevokeAction = (string) $rowCrawler->filter('form.aui-qna-revoke-form')->attr('action');
                $expertARevokeToken = (string) $rowCrawler->filter('form.aui-qna-revoke-form input[name="_token"]')->attr('value');
                break;
            }
        }
        self::assertNotSame('', $expertARevokeAction);
        self::assertNotSame('', $expertARevokeToken);

        // 7. Expert A opens queue, answers q1 via real form, and opens q2 pre-rendered form before revocation.
        $this->useClient($expertClient);
        $expertClient->request('GET', '/calisma-alani/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Matematik');
        self::assertSelectorTextContains('body', 'Yanıt bekliyor (2)');
        self::assertSelectorTextContains('body', 'Toplama');

        $q1DetailCrawler = $expertClient->request('GET', '/calisma-alani/soru-cevap/'.$questionId);
        self::assertResponseIsSuccessful();
        $answerToken1 = (string) $q1DetailCrawler->filter('form.ws-qna-form input[name="_token"]')->attr('value');

        $q2DetailCrawler = $expertClient->request('GET', '/calisma-alani/soru-cevap/'.$secondQuestionId);
        self::assertResponseIsSuccessful();
        $staleAnswerToken2 = (string) $q2DetailCrawler->filter('form.ws-qna-form input[name="_token"]')->attr('value');

        $expertAnswer = 'Birlikleri birler basamagindan baslayarak toplayip onlugu elde ekle. <script>alert("ans")</script>';
        $expertClient->request('POST', '/calisma-alani/soru-cevap/'.$questionId.'/yanitla', [
            '_token' => $answerToken1,
            'answer_text' => $expertAnswer,
        ]);
        self::assertResponseStatusCodeSame(303);
        $expertClient->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Yanıtlandı');
        self::assertSelectorNotExists('form.ws-qna-form');

        // Second answer submit on q1 fails 409 without changing original answer.
        $expertClient->request('POST', '/calisma-alani/soru-cevap/'.$questionId.'/yanitla', [
            '_token' => $answerToken1,
            'answer_text' => 'Ikinci ezme denemesi',
        ]);
        self::assertResponseStatusCodeSame(409);

        // 8. Student opens q1 detail again -> sees Yanıtlandı + escaped expert answer.
        $this->useClient($studentClient);
        $studentClient->request('GET', $detailPath);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Yanıtlandı');
        $studentAnswerHtml = (string) $studentClient->getResponse()->getContent();
        self::assertStringContainsString('Birlikleri birler basamagindan baslayarak toplayip onlugu elde ekle.', $studentAnswerHtml);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;ans&quot;)&lt;/script&gt;', $studentAnswerHtml);
        self::assertStringNotContainsString('<script>alert("ans")', $studentAnswerHtml);

        // 9. Bad CSRF on revoke -> 403; valid revoke -> 303 PRG, preserves questions & answers.
        $this->useClient($saClient);
        $saClient->request('POST', $expertARevokeAction, ['_token' => 'gecersiz-csrf']);
        self::assertResponseStatusCodeSame(403);
        self::assertSame(2, $this->countActiveAssignments());

        $saClient->request('POST', $expertARevokeAction, ['_token' => $expertARevokeToken]);
        self::assertResponseStatusCodeSame(303);
        $saClient->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Uzman ders ataması kaldırıldı.');
        self::assertSame(1, $this->countActiveAssignments()); // Only Expert B remains

        // 10. Revoked Expert A's subsequent requests fail closed: queue empty, detail/POST opaque 404.
        $this->useClient($expertClient);
        $expertClient->request('GET', '/calisma-alani/soru-cevap');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Kapsamınızda görüntülenecek soru yok');
        $expertClient->request('GET', '/calisma-alani/soru-cevap/'.$questionId);
        self::assertResponseStatusCodeSame(404);
        $expertClient->request('GET', '/calisma-alani/soru-cevap/'.$secondQuestionId);
        self::assertResponseStatusCodeSame(404);
        $expertClient->request('POST', '/calisma-alani/soru-cevap/'.$secondQuestionId.'/yanitla', [
            '_token' => $staleAnswerToken2,
            'answer_text' => 'Eski form ile iptal sonrasi yanit',
        ]);
        self::assertResponseStatusCodeSame(404);

        // 11. Student still reads q1 recorded answer even after expert assignment was revoked.
        $this->useClient($studentClient);
        $studentClient->request('GET', $detailPath);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Yanıtlandı');
        self::assertSelectorTextContains('body', 'Birlikleri birler basamagindan baslayarak toplayip onlugu elde ekle.');

        // 12. Assignment audit events never record email/question/answer/raw form payload.
        $conn = $this->getConnection();
        $auditRows = $conn->fetchFirstColumn(
            'SELECT metadata FROM security_audit_events WHERE action IN (:a1, :a2)',
            [
                'a1' => SecurityAuditAction::QnaExpertSubjectAssigned->value,
                'a2' => SecurityAuditAction::QnaExpertSubjectRevoked->value,
            ],
        );
        self::assertGreaterThanOrEqual(2, \count($auditRows));
        foreach ($auditRows as $metadataJson) {
            self::assertIsString($metadataJson);
            self::assertStringNotContainsString($seed['expertEmail'], $metadataJson);
            self::assertStringNotContainsString('Birlikleri', $metadataJson);
            self::assertStringNotContainsString('uzunkelimesarmalama', $metadataJson);
        }
    }

    /**
     * @return array{
     *     saEmail: string,
     *     adminEmail: string,
     *     teacherEmail: string,
     *     teacherId: string,
     *     moderatorEmail: string,
     *     expertEmail: string,
     *     expertId: string,
     *     otherExpertEmail: string,
     *     otherExpertId: string,
     *     unverifiedExpertId: string,
     *     inactiveExpertId: string,
     *     studentEmail: string,
     *     otherStudentEmail: string,
     *     subjectId: string,
     *     otherSubjectId: string,
     *     inactiveSubjectId: string,
     *     topicPath: string,
     *     topicKey: string
     * }
     */
    private function seedWorld(): array
    {
        self::ensureKernelShutdown();
        self::bootKernel();

        $sa = $this->persistUser('qna-http-sa@example.com', UserRole::SuperAdmin, 'Ust', 'Yonetici');
        $admin = $this->persistUser('qna-http-admin@example.com', UserRole::Admin, 'Panel', 'Yonetici');
        $teacher = $this->persistUser('qna-http-teacher@example.com', UserRole::Teacher, 'Normal', 'Ogretmen');
        $moderator = $this->persistUser('qna-http-mod@example.com', UserRole::Moderator, 'Mod', 'Kullanici');
        $expert = $this->persistUser('qna-http-expert@example.com', UserRole::ExpertTeacher, 'Uzman', 'Ogretmen');
        $otherExpert = $this->persistUser('qna-http-expert-b@example.com', UserRole::ExpertTeacher, 'Diger', 'Uzman');
        $unverifiedExpert = $this->persistUser('qna-http-expert-unver@example.com', UserRole::ExpertTeacher, 'Onaysiz', 'Uzman', verified: false);
        $inactiveExpert = $this->persistUser('qna-http-expert-inact@example.com', UserRole::ExpertTeacher, 'Pasif', 'Uzman', active: false);
        $student = $this->persistUser('qna-http-student@example.com', UserRole::Student, 'OgrenciAd', 'Soyad');
        $other = $this->persistUser('qna-http-other@example.com', UserRole::Student, 'DigerAd', 'Soyad');

        $profiles = static::getContainer()->get(StudentProfileManager::class);
        self::assertInstanceOf(StudentProfileManager::class, $profiles);
        foreach ([$student, $other] as $st) {
            $dto = new StudentProfileRequest();
            $dto->gradeLevel = GradeLevel::Grade1;
            $profiles->completeOnboarding($st, $dto);
            $em = static::getContainer()->get(EntityManagerInterface::class);
            self::assertInstanceOf(EntityManagerInterface::class, $em);
            \App\Tests\Support\SchoolListFixtures::assignStudentSchool($em, $st);
        }

        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        $subject = $subjects->create($sa, 'qna_http_math', 'Matematik', 'seed');
        $otherSubject = $subjects->create($sa, 'qna_http_fen', 'Fen Bilimleri', 'seed');
        $inactiveSubject = $subjects->create($sa, 'qna_http_arch', 'Arsiv Ders', 'seed');
        $subjects->archive($inactiveSubject, $sa, 'seed');

        // Expert claims Matematik via self-editable profile (must still stay fail-closed!).
        $profProfiles = static::getContainer()->get(TeacherProfessionalProfileManager::class);
        self::assertInstanceOf(TeacherProfessionalProfileManager::class, $profProfiles);
        $profReq = new TeacherProfessionalProfileRequest();
        $profReq->subject = $subject;
        $profReq->gradeLevels = [GradeLevel::Grade1];
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $chain = \App\Tests\Support\SchoolListFixtures::schoolChainIds($em);
        $profReq->provinceId = $chain['province'];
        $profReq->districtId = $chain['district'];
        $profReq->schoolId = $chain['school'];
        $profProfiles->save($expert, $profReq);
        \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $expert);

        $programs = static::getContainer()->get(CurriculumProgramManager::class);
        self::assertInstanceOf(CurriculumProgramManager::class, $programs);
        $units = static::getContainer()->get(CurriculumUnitManager::class);
        self::assertInstanceOf(CurriculumUnitManager::class, $units);
        $topics = static::getContainer()->get(CurriculumTopicManager::class);
        self::assertInstanceOf(CurriculumTopicManager::class, $topics);
        $outcomes = static::getContainer()->get(CurriculumLearningOutcomeManager::class);
        self::assertInstanceOf(CurriculumLearningOutcomeManager::class, $outcomes);

        $program = $programs->createDraft($subject, $sa, GradeLevel::Grade1, 'qna_http_p', 'Program', '1.0', 'seed');
        $unit = $units->create($program, $sa, 'qna_http_u', 'Unit', 1, 'seed');
        $topic = $topics->createRoot($unit, $sa, 'qna_http_t', 'Topic', 1, 'seed');
        $outcome = $outcomes->create($topic, $sa, 'qna_http_lo', 'Outcome', 1, 'seed');
        $programs->publish($program, $sa, 'seed');

        $catalog = static::getContainer()->get(CatalogWriteService::class);
        self::assertInstanceOf(CatalogWriteService::class, $catalog);
        $cSubject = $catalog->createSubject(GradeLevel::Grade1, 'Matematik', null, 1, 'matematik-qna');
        $catalog->assignCanonicalSubject($sa, $cSubject->getId(), $subject->getId(), 'seed');
        $catalog->publishSubject($cSubject->getId());
        $cUnit = $catalog->createUnit($cSubject->getId(), 'Sayılar', null, 0, 'sayilar-qna');
        $catalog->publishUnit($cUnit->getId());
        $cTopic = $catalog->createTopic($cUnit->getId(), 'Toplama', null, 0, 15, 'toplama-qna');
        $catalog->publishTopic($cTopic->getId());

        $contents = static::getContainer()->get(LearningContentManager::class);
        self::assertInstanceOf(LearningContentManager::class, $contents);
        $access = static::getContainer()->get(AccessPackageManager::class);
        self::assertInstanceOf(AccessPackageManager::class, $access);
        $placements = static::getContainer()->get(CatalogTopicLessonManager::class);
        self::assertInstanceOf(CatalogTopicLessonManager::class, $placements);

        $content = $contents->createDraft(
            $teacher,
            LearningContentScope::Platform,
            null,
            $subject,
            GradeLevel::Grade1,
            LearningContentType::TopicExplanation,
            'qna_http_lc',
            'Toplama Anlatimi',
            null,
            LearningContentDocument::paragraph('Toplama dersi'),
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            'seed',
        );
        $contents->submitForReview($content, $teacher, 'seed');
        $contents->publish($content, $admin, 'seed');
        $access->setLearningContentAccessPolicy($content, $admin, ResourceAccessClass::Free, 'seed');
        $placement = $placements->create($admin, $cTopic->getId(), $content->getId(), 'Toplama Anlatimi', null, 0, 'seed', 'toplama-anlatimi-qna');
        $placements->publish($admin, $placement->getId(), 'seed');

        self::ensureKernelShutdown();

        return [
            'saEmail' => 'qna-http-sa@example.com',
            'adminEmail' => 'qna-http-admin@example.com',
            'teacherEmail' => 'qna-http-teacher@example.com',
            'teacherId' => $teacher->getId()->toRfc4122(),
            'moderatorEmail' => 'qna-http-mod@example.com',
            'expertEmail' => 'qna-http-expert@example.com',
            'expertId' => $expert->getId()->toRfc4122(),
            'otherExpertEmail' => 'qna-http-expert-b@example.com',
            'otherExpertId' => $otherExpert->getId()->toRfc4122(),
            'unverifiedExpertId' => $unverifiedExpert->getId()->toRfc4122(),
            'inactiveExpertId' => $inactiveExpert->getId()->toRfc4122(),
            'studentEmail' => 'qna-http-student@example.com',
            'otherStudentEmail' => 'qna-http-other@example.com',
            'subjectId' => $subject->getId()->toRfc4122(),
            'otherSubjectId' => $otherSubject->getId()->toRfc4122(),
            'inactiveSubjectId' => $inactiveSubject->getId()->toRfc4122(),
            'topicPath' => '/ogrenci/dersler/matematik-qna/sayilar-qna/toplama-qna',
            'topicKey' => 'matematik-qna/sayilar-qna/toplama-qna',
        ];
    }

    private function persistUser(
        string $email,
        UserRole $role,
        string $first,
        string $last,
        bool $verified = true,
        bool $active = true,
    ): User {
        $factory = static::getContainer()->get(UserFactory::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', $first, $last, $initial);
        if ($verified) {
            $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
            $user->transitionTo(UserStatus::Active);
            if (!$active) {
                $user->transitionTo(UserStatus::Suspended);
            }
        }
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $users->save($user);
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        \App\Tests\Support\SchoolListFixtures::completeTeacher($em, $user);

        return $user;
    }

    private function countActiveAssignments(): int
    {
        return (int) $this->getConnection()->fetchOne(
            "SELECT COUNT(*) FROM qna_expert_subject_assignments WHERE status = 'active'",
        );
    }

    private function getConnection(): \Doctrine\DBAL\Connection
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get(EntityManagerInterface::class);

        return $em->getConnection();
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

    private function newClient(): KernelBrowser
    {
        self::ensureKernelShutdown();

        return static::createClient();
    }

    private function useClient(KernelBrowser $client): void
    {
        self::getClient($client);
    }

    protected function tearDown(): void
    {
        try {
            self::ensureKernelShutdown();
            self::bootKernel();
            /** @var EntityManagerInterface $em */
            $em = static::getContainer()->get(EntityManagerInterface::class);
            $conn = $em->getConnection();
            $sm = $conn->createSchemaManager();
            QnaDbCleanup::deleteAll($conn);
            if ($sm->tablesExist(['catalog_topic_lessons'])) {
                $conn->executeStatement('DELETE FROM catalog_topic_lessons');
            }
            AccessEntitlementDbCleanup::deleteAll($conn);
            LearningContentDbCleanup::deleteLearningContents($conn);
            foreach (['catalog_topics', 'catalog_units', 'catalog_subjects', 'teacher_professional_profiles', 'student_profiles'] as $table) {
                if ($sm->tablesExist([$table])) {
                    $conn->executeStatement('DELETE FROM '.$table);
                }
            }
            if ($sm->tablesExist(['curriculum_topics'])) {
                $conn->executeStatement('DELETE FROM curriculum_topics WHERE parent_id IS NOT NULL');
            }
            QuestionBankDbCleanup::deleteTables($conn, [
                'curriculum_learning_outcomes',
                'curriculum_topics',
                'curriculum_units',
                'curriculum_programs',
                'subjects',
            ]);
            if ($sm->tablesExist(['users'])) {
                $conn->executeStatement('DELETE FROM users');
            }
        } finally {
            parent::tearDown();
        }
    }
}
