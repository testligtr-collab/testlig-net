<?php

declare(strict_types=1);

namespace App\Tests\Controller\Admin;

use App\Entity\CurriculumLearningOutcome;
use App\Entity\LearningContent;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentStatus;
use App\Enum\LearningContentType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\LearningContent\Content\LearningContentDocument;
use App\Repository\UserRepository;
use App\Service\CurriculumLearningOutcomeManager;
use App\Service\CurriculumProgramManager;
use App\Service\CurriculumTopicManager;
use App\Service\CurriculumUnitManager;
use App\Service\LearningContentManager;
use App\Service\SubjectManager;
use App\Service\UserFactory;
use App\Tests\Support\PlatformSettingsTestSupport;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

final class AdminInteractiveCatalogTest extends WebTestCase
{
    use PlatformSettingsTestSupport;

    private const EMAIL_LIKE = 'g81c_%@example.com';

    protected function setUp(): void
    {
        parent::setUp();
        $this->cleanupPlatformSettings(self::EMAIL_LIKE);
        $this->purge();
    }

    protected function tearDown(): void
    {
        $this->purge();
        $this->cleanupPlatformSettings(self::EMAIL_LIKE);
        parent::tearDown();
    }

    public function testGamesListPreviewJsonPublishAndFlagGate(): void
    {
        $author = $this->persistUser('g81c_author@example.com', UserRole::SuperAdmin);
        $reviewer = $this->persistUser('g81c_reviewer@example.com', UserRole::SuperAdmin);
        [$subject] = $this->seedCurriculum($author, 'g81c_game', 'g81c_game_lo');
        $game = $this->createGame($author, $subject, 'g81c_game_pack', 'Admin balon', 'game:sinif-1:aile-dy');
        $id = $game->getId()->toRfc4122();

        $client = $this->browser();
        $client->loginUser($author);
        $crawler = $client->request('GET', '/yonetim/bolum/oyunlar');
        self::assertResponseIsSuccessful();
        self::assertResponseHeaderSame('Cache-Control', 'no-store, private');
        self::assertSelectorTextContains('h1', 'Oyunlar');
        self::assertStringContainsString('Admin balon', $crawler->html());
        self::assertSelectorExists('iframe.aui-interactive-preview[sandbox="allow-scripts allow-top-navigation-by-user-activation"]');
        self::assertSelectorNotExists('iframe[sandbox*="allow-same-origin"]');

        $client->request('GET', '/yonetim/bolum/oyunlar/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#payload-json');
        self::assertSelectorNotExists('input[name="html"]');
        self::assertSelectorTextContains('body', 'HB.1.3.1');
        self::assertSelectorTextContains('body', 'yayımlı programda henüz yok');

        $token = $this->csrf($client, 'interactive_admin_'.$id);
        $client->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/json', [
            '_token' => $token,
            'payload_json' => '{"title":"Admin balon 2","guest":true,"signupUrl":"/kayit"}',
        ]);
        self::assertResponseRedirects('/yonetim/bolum/oyunlar/'.$id);
        $fresh = $this->reload($game);
        $revision = $fresh->getCurrentRevision();
        self::assertNotNull($revision);
        self::assertSame('Admin balon 2', $revision->getStructuredContent()['data']['title'] ?? null);
        self::assertSame('game:sinif-1:aile-dy', $revision->getSourceReference());

        $client->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/json', [
            '_token' => $this->csrf($client, 'interactive_admin_'.$id),
            'payload_json' => '["not-an-object"]',
        ]);
        self::assertResponseRedirects('/yonetim/bolum/oyunlar/'.$id);

        $client->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/kazanim', [
            '_token' => $this->csrf($client, 'interactive_admin_'.$id),
        ]);
        self::assertResponseRedirects('/yonetim/bolum/oyunlar/'.$id);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Bağlanabilir yayımlı kazanım yok.');
        $client->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/kazanim', [
            '_token' => $this->csrf($client, 'interactive_admin_'.$id),
            'outcome_code' => 'g81c_game_lo',
        ]);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'g81c_game_lo');

        $client->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/incelemeye-gonder', [
            '_token' => $this->csrf($client, 'interactive_admin_'.$id),
        ]);
        self::assertResponseRedirects('/yonetim/bolum/oyunlar/'.$id);

        $publisher = $this->browser();
        $publisher->loginUser($this->reloadUser($reviewer));
        $publisher->request('GET', '/yonetim/bolum/oyunlar/'.$id);
        $publisher->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/yayimla', [
            '_token' => $this->csrf($publisher, 'interactive_admin_'.$id),
        ]);
        self::assertResponseRedirects('/yonetim/bolum/oyunlar/'.$id);
        self::assertSame(LearningContentStatus::Published, $this->reload($game)->getStatus());

        $publisher->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/geri-cek', [
            '_token' => $this->csrf($publisher, 'interactive_admin_'.$id),
        ]);
        self::assertSame(LearningContentStatus::Draft, $this->reload($game)->getStatus());

        $this->seedSettingsRow(['feature_flags' => ['interactive_catalog' => false]]);
        $guest = $this->browser();
        $guest->request('GET', '/oyunlar');
        self::assertResponseStatusCodeSame(404);
        $guest->request('GET', '/etkinlik/'.$id.'/oynat');
        self::assertResponseStatusCodeSame(404, 'Bayrak kapalıyken misafir oynatıcıyı açamaz.');
        $admin = $this->browser();
        $admin->loginUser($this->reloadUser($author));
        $admin->request('GET', '/yonetim/bolum/oyunlar');
        self::assertResponseIsSuccessful();
        // Yönetim önizlemesi bayrak kapalıyken de çalışır (yalnız Süper Yönetici).
        $admin->request('GET', '/etkinlik/'.$id.'/oynat');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('no-store', (string) $admin->getResponse()->headers->get('Cache-Control'));
    }

    public function testGamesListFiltersAndBulkSubmit(): void
    {
        $author = $this->persistUser('g81c_bulk@example.com', UserRole::SuperAdmin);
        [$subject] = $this->seedCurriculum($author, 'g81c_bulk', 'g81c_bulk_lo');
        $first = $this->createGame($author, $subject, 'g81c_bulk_a', 'Toplu Kelebek', 'game:sinif-1:bulk-a');
        $second = $this->createGame($author, $subject, 'g81c_bulk_b', 'Toplu Sincap', 'game:sinif-1:bulk-b');

        $client = $this->browser();
        $client->loginUser($author);
        foreach ([$first, $second] as $game) {
            $id = $game->getId()->toRfc4122();
            $client->request('GET', '/yonetim/bolum/oyunlar/'.$id);
            $client->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/kazanim', [
                '_token' => $this->csrf($client, 'interactive_admin_'.$id),
                'outcome_code' => 'g81c_bulk_lo',
            ]);
        }

        $crawler = $client->request('GET', '/yonetim/bolum/oyunlar?q=kelebek');
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Toplu Kelebek', $crawler->html());
        self::assertStringNotContainsString('Toplu Sincap', $crawler->html());
        self::assertSelectorExists('form#isim-bulk input[name="_token"]');
        self::assertSelectorExists('input.isim-check[form="isim-bulk"][name="ids[]"]');

        $client->request('GET', '/yonetim/bolum/oyunlar');
        $client->request('POST', '/yonetim/bolum/oyunlar/toplu', [
            '_token' => $this->csrf($client, 'interactive_bulk_games'),
            '_back' => '/yonetim/bolum/oyunlar?durum=draft',
            'islem' => 'submit',
            'ids' => [$first->getId()->toRfc4122(), $second->getId()->toRfc4122(), 'not-a-uuid'],
        ]);
        self::assertResponseRedirects('/yonetim/bolum/oyunlar?durum=draft');
        self::assertSame(LearningContentStatus::InReview, $this->reload($first)->getStatus());
        self::assertSame(LearningContentStatus::InReview, $this->reload($second)->getStatus());
        $client->followRedirect();
        self::assertSelectorTextContains('body', '2 kayıt incelemeye gönderildi.');

        $crawler = $client->request('GET', '/yonetim/bolum/oyunlar?durum=in_review');
        self::assertStringContainsString('Toplu Sincap', $crawler->html());
        $crawler = $client->request('GET', '/yonetim/bolum/oyunlar?durum=draft');
        self::assertStringNotContainsString('Toplu Sincap', $crawler->html());

        $client->request('POST', '/yonetim/bolum/oyunlar/toplu', [
            '_token' => 'wrong',
            'islem' => 'submit',
            'ids' => [$first->getId()->toRfc4122()],
        ]);
        self::assertResponseStatusCodeSame(403);

        $client->request('GET', '/yonetim/bolum/oyunlar');
        $client->request('POST', '/yonetim/bolum/oyunlar/toplu', [
            '_token' => $this->csrf($client, 'interactive_bulk_games'),
            '_back' => 'https://evil.example/yonetim/bolum/oyunlar',
            'islem' => 'submit',
            'ids' => [$first->getId()->toRfc4122()],
        ]);
        self::assertResponseRedirects('/yonetim/bolum/oyunlar');

        $client->request('GET', '/yonetim/bolum/oyunlar');
        $client->request('POST', '/yonetim/bolum/oyunlar/toplu', [
            '_token' => $this->csrf($client, 'interactive_bulk_games'),
            'islem' => 'publish',
            'ids' => [$first->getId()->toRfc4122()],
        ]);
        self::assertResponseRedirects('/yonetim/bolum/oyunlar');
        self::assertSame(LearningContentStatus::Published, $this->reload($first)->getStatus(), 'Süper Yönetici kendi kaydını toplu yayımlayabilir.');
        $client->followRedirect();
        self::assertSelectorTextContains('body', '1 kayıt yayımlandı.');

        $reviewer = $this->persistUser('g81c_bulkrev@example.com', UserRole::SuperAdmin);
        $publisher = $this->browser();
        $publisher->loginUser($reviewer);
        $publisher->request('GET', '/yonetim/bolum/oyunlar');
        $publisher->request('POST', '/yonetim/bolum/oyunlar/toplu', [
            '_token' => $this->csrf($publisher, 'interactive_bulk_games'),
            'islem' => 'publish',
            'ids' => [$second->getId()->toRfc4122()],
        ]);
        self::assertSame(LearningContentStatus::Published, $this->reload($first)->getStatus());
        self::assertSame(LearningContentStatus::Published, $this->reload($second)->getStatus());
        $publisher->followRedirect();
        self::assertSelectorTextContains('body', '1 kayıt yayımlandı.');
    }

    public function testBulkActionCanUseTheCurrentFilterInsteadOfTicks(): void
    {
        $author = $this->persistUser('g81c_scope@example.com', UserRole::SuperAdmin);
        [$subject] = $this->seedCurriculum($author, 'g81c_scope', 'g81c_scope_lo');
        $match = $this->createGame($author, $subject, 'g81c_scope_a', 'Süzgeç Kaplumbağa', 'game:sinif-1:scope-a');
        $other = $this->createGame($author, $subject, 'g81c_scope_b', 'Süzgeç Dışı Zürafa', 'game:sinif-1:scope-b');

        $client = $this->browser();
        $client->loginUser($author);
        foreach ([$match, $other] as $game) {
            $id = $game->getId()->toRfc4122();
            $client->request('GET', '/yonetim/bolum/oyunlar/'.$id);
            $client->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/kazanim', [
                '_token' => $this->csrf($client, 'interactive_admin_'.$id),
                'outcome_code' => 'g81c_scope_lo',
            ]);
        }
        $client->request('GET', '/yonetim/bolum/oyunlar?q=kaplumba');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('form#isim-bulk input[name="kapsam"][value="suzgec"]');
        self::assertSelectorExists('form#isim-bulk input[name="suzgec[q]"][value="kaplumba"]');

        $client->request('POST', '/yonetim/bolum/oyunlar/toplu', [
            '_token' => $this->csrf($client, 'interactive_bulk_games'),
            'islem' => 'submit',
            'kapsam' => 'suzgec',
            'suzgec' => ['q' => 'kaplumba', 'ders' => '', 'sinif' => '', 'durum' => 'draft'],
        ]);
        self::assertResponseRedirects('/yonetim/bolum/oyunlar');
        self::assertSame(LearningContentStatus::InReview, $this->reload($match)->getStatus());
        self::assertSame(LearningContentStatus::Draft, $this->reload($other)->getStatus(), 'Süzgeç dışındaki kayda dokunulmaz.');

        $client->request('GET', '/yonetim/bolum/oyunlar');
        $client->request('POST', '/yonetim/bolum/oyunlar/toplu', [
            '_token' => $this->csrf($client, 'interactive_bulk_games'),
            'islem' => 'publish',
            'kapsam' => 'suzgec',
            'suzgec' => ['q' => 'süzgeç', 'durum' => 'in_review'],
        ]);
        self::assertSame(LearningContentStatus::Published, $this->reload($match)->getStatus());
        self::assertSame(LearningContentStatus::Draft, $this->reload($other)->getStatus());
    }

    public function testEngineSimulationCanPublishAndParagraphDraftStaysClosed(): void
    {
        $author = $this->persistUser('g81c_sim_author@example.com', UserRole::SuperAdmin);
        $reviewer = $this->persistUser('g81c_sim_reviewer@example.com', UserRole::SuperAdmin);
        [$subject, $outcome] = $this->seedCurriculum($author, 'g81c_sim', 'g81c_sim_lo');

        $manager = static::getContainer()->get(LearningContentManager::class);
        self::assertInstanceOf(LearningContentManager::class, $manager);
        $engine = $manager->createDraft(
            $author,
            LearningContentScope::Platform,
            null,
            $subject,
            GradeLevel::Grade1,
            LearningContentType::Simulation,
            'g81c_sim_engine',
            'Motor pizza',
            null,
            ['engine' => 'sim:kesir-pizza', 'task' => null],
            [],
            'g81c_sim_engine_create',
        );
        $paragraph = $manager->createDraft(
            $author,
            LearningContentScope::Platform,
            null,
            $subject,
            GradeLevel::Grade1,
            LearningContentType::Simulation,
            'g81c_sim_para',
            'Paragraf sim',
            null,
            LearningContentDocument::paragraph('Simülasyon taslağı.'),
            [['learningOutcome' => $outcome, 'isPrimary' => true]],
            'g81c_sim_para_create',
        );

        $client = $this->browser();
        $client->loginUser($author);
        $html = $client->request('GET', '/yonetim/bolum/simulasyonlar')->html();
        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Motor pizza', $html);
        self::assertStringContainsString('Paragraf sim', $html);
        self::assertSelectorExists('a[href="/yonetim/bolum/simulasyonlar/yeni"]');

        $engineId = $engine->getId()->toRfc4122();
        $client->request('GET', '/yonetim/bolum/simulasyonlar/'.$engineId);
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('iframe.aui-interactive-preview');
        $client->request('POST', '/yonetim/bolum/simulasyonlar/'.$engineId.'/incelemeye-gonder', [
            '_token' => $this->csrf($client, 'interactive_admin_'.$engineId),
        ]);
        self::assertSame(LearningContentStatus::InReview, $this->reload($engine)->getStatus());

        $paraId = $paragraph->getId()->toRfc4122();
        $client->request('GET', '/yonetim/icerikler/'.$paraId);
        self::assertSelectorNotExists('form[action$="/incelemeye-gonder"]');
        $lifecycle = $this->csrf($client, 'learning_content_lifecycle_'.$paraId);
        $client->request('POST', '/yonetim/icerikler/'.$paraId.'/incelemeye-gonder', [
            '_token' => $lifecycle,
            'note' => 'g81c_para_blocked',
        ]);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Simülasyon taslakları henüz incelemeye veya yayına alınamaz.');
        self::assertSame(LearningContentStatus::Draft, $this->reload($paragraph)->getStatus());

        $publisher = $this->browser();
        $publisher->loginUser($this->reloadUser($reviewer));
        $publisher->request('GET', '/yonetim/bolum/simulasyonlar/'.$engineId);
        $publisher->request('POST', '/yonetim/bolum/simulasyonlar/'.$engineId.'/yayimla', [
            '_token' => $this->csrf($publisher, 'interactive_admin_'.$engineId),
        ]);
        self::assertSame(LearningContentStatus::Published, $this->reload($engine)->getStatus());
    }

    public function testMissingOutcomeCodeStaysEmptyAndAccessIsClosed(): void
    {
        $author = $this->persistUser('g81c_miss_sa@example.com', UserRole::SuperAdmin);
        [$subject] = $this->seedCurriculum($author, 'g81c_miss', 'g81c_miss_lo');
        $game = $this->createGame($author, $subject, 'g81c_miss_pack', 'Eslesmeyen oyun', 'game:sinif-1:yok-boyle-paket');
        $id = $game->getId()->toRfc4122();

        $client = $this->browser();
        $client->loginUser($author);
        $client->request('GET', '/yonetim/bolum/oyunlar/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('body', 'Önerilen kod yok.');
        $client->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/kazanim', [
            '_token' => $this->csrf($client, 'interactive_admin_'.$id),
        ]);
        $client->followRedirect();
        self::assertSelectorTextContains('body', 'Bağlanabilir yayımlı kazanım yok.');

        $client->request('POST', '/yonetim/bolum/oyunlar/'.$id.'/json', [
            '_token' => 'invalid',
            'payload_json' => '{}',
        ]);
        self::assertResponseStatusCodeSame(403);

        $deniedUsers = [
            $this->persistUser('g81c_deny_admin@example.com', UserRole::Admin),
            $this->persistUser('g81c_deny_teacher@example.com', UserRole::Teacher),
        ];
        foreach ($deniedUsers as $deniedUser) {
            $denied = $this->browser();
            $denied->loginUser($this->reloadUser($deniedUser));
            $denied->request('GET', '/yonetim/bolum/oyunlar');
            self::assertResponseStatusCodeSame(403);
        }
        $anon = $this->browser();
        $anon->request('GET', '/yonetim/bolum/oyunlar');
        self::assertResponseRedirects('/giris');
    }

    /**
     * @return array{0: Subject, 1: CurriculumLearningOutcome}
     */
    private function seedCurriculum(User $sa, string $prefix, string $outcomeCode): array
    {
        $subjects = static::getContainer()->get(SubjectManager::class);
        $programs = static::getContainer()->get(CurriculumProgramManager::class);
        $units = static::getContainer()->get(CurriculumUnitManager::class);
        $topics = static::getContainer()->get(CurriculumTopicManager::class);
        $outcomes = static::getContainer()->get(CurriculumLearningOutcomeManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);
        self::assertInstanceOf(CurriculumProgramManager::class, $programs);
        self::assertInstanceOf(CurriculumUnitManager::class, $units);
        self::assertInstanceOf(CurriculumTopicManager::class, $topics);
        self::assertInstanceOf(CurriculumLearningOutcomeManager::class, $outcomes);

        $subject = $subjects->create($sa, $prefix.'_s', 'Subj '.$prefix, 'g81c_cs');
        $program = $programs->createDraft($subject, $sa, GradeLevel::Grade1, $prefix.'_p', 'P', '1.0', 'g81c_cp');
        $unit = $units->create($program, $sa, $prefix.'_u', 'U', 1, 'g81c_cu');
        $topic = $topics->createRoot($unit, $sa, $prefix.'_t', 'T', 1, 'g81c_ct');
        $outcome = $outcomes->create($topic, $sa, $outcomeCode, 'O', 1, 'g81c_clo');
        $programs->publish($program, $sa, 'g81c_pp');

        return [$subject, $outcome];
    }

    private function createGame(User $author, Subject $subject, string $code, string $title, string $sourceReference): LearningContent
    {
        $manager = static::getContainer()->get(LearningContentManager::class);
        self::assertInstanceOf(LearningContentManager::class, $manager);

        return $manager->createDraft(
            $author,
            LearningContentScope::Platform,
            null,
            $subject,
            GradeLevel::Grade1,
            LearningContentType::EducationalGame,
            $code,
            $title,
            null,
            ['engine' => 'game:balon', 'data' => ['title' => $title, 'guest' => true, 'signupUrl' => '/kayit']],
            [],
            'g81c_game_create',
            sourceReference: $sourceReference,
        );
    }

    private function persistUser(string $email, UserRole $role): User
    {
        self::ensureKernelShutdown();
        self::bootKernel();
        $factory = static::getContainer()->get(UserFactory::class);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserRepository::class, $users);
        $initial = $role->isPrivilegedBootstrapRole() ? UserRole::Teacher : $role;
        $user = $factory->createAndPersist($email, 'Guclu-Parola-123!', 'Ada', 'Yilmaz', $initial);
        $user->markEmailVerified(new \DateTimeImmutable('2026-01-01 00:00:00'));
        $user->transitionTo(UserStatus::Active);
        if ($initial !== $role) {
            $user->addGlobalRole($role);
        }
        $users->save($user);

        return $user;
    }

    private function reload(LearningContent $content): LearningContent
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->clear();
        $fresh = $em->find(LearningContent::class, $content->getId());
        self::assertInstanceOf(LearningContent::class, $fresh);

        return $fresh;
    }

    private function reloadUser(User $user): User
    {
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $fresh = $users->find($user->getId());
        self::assertInstanceOf(User::class, $fresh);

        return $fresh;
    }

    private function csrf(KernelBrowser $client, string $intention): string
    {
        $request = $client->getRequest();
        $session = $request->getSession();
        $stack = $client->getContainer()->get('request_stack');
        self::assertInstanceOf(RequestStack::class, $stack);
        $stack->push($request);
        try {
            $tokens = $client->getContainer()->get('security.csrf.token_manager');
            self::assertInstanceOf(CsrfTokenManagerInterface::class, $tokens);
            $value = $tokens->getToken($intention)->getValue();
            $session->save();

            return $value;
        } finally {
            $stack->pop();
        }
    }

    private function purge(): void
    {
        if (!static::$booted) {
            self::bootKernel();
        }
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $connection->executeStatement("DELETE FROM learning_contents WHERE code LIKE 'g81c%'");
        $connection->executeStatement("DELETE o FROM curriculum_learning_outcomes o INNER JOIN curriculum_programs p ON p.id = o.curriculum_program_id WHERE p.code LIKE 'g81c%'");
        $connection->executeStatement("DELETE t FROM curriculum_topics t INNER JOIN curriculum_units u ON u.id = t.unit_id INNER JOIN curriculum_programs p ON p.id = u.curriculum_program_id WHERE p.code LIKE 'g81c%'");
        $connection->executeStatement("DELETE u FROM curriculum_units u INNER JOIN curriculum_programs p ON p.id = u.curriculum_program_id WHERE p.code LIKE 'g81c%'");
        $connection->executeStatement("DELETE FROM curriculum_programs WHERE code LIKE 'g81c%'");
        $connection->executeStatement("DELETE FROM subjects WHERE code LIKE 'g81c%'");
        $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'g81c_%@example.com'");
        $em->clear();
        self::ensureKernelShutdown();
    }
}
