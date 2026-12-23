<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Entity\LearningContent;
use App\Entity\Subject;
use App\Entity\User;
use App\Enum\GradeLevel;
use App\Enum\LearningContentScope;
use App\Enum\LearningContentType;
use App\Enum\UserRole;
use App\Enum\UserStatus;
use App\Repository\UserRepository;
use App\Service\LearningContentManager;
use App\Service\SubjectManager;
use App\Service\UserFactory;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

final class InteractivePlayHttpTest extends WebTestCase
{
    private const PASSWORD = 'Guclu-Parola-123!';

    protected function tearDown(): void
    {
        $this->purge();
        parent::tearDown();
    }

    public function testPublishedGamePlaySendsSandboxCspAndDraftIsHiddenFromStudents(): void
    {
        $client = static::createClient();
        $this->purge();
        $author = $this->user('g81_author@example.com', UserRole::SuperAdmin);
        $reviewer = $this->user('g81_reviewer@example.com', UserRole::SuperAdmin);
        $student = $this->user('g81_student@example.com', UserRole::Student);
        $subject = $this->subject($author, 'g81_mat', 'Matematik G81 Play');
        $manager = static::getContainer()->get(LearningContentManager::class);
        self::assertInstanceOf(LearningContentManager::class, $manager);

        $draft = $manager->createDraft(
            $author,
            LearningContentScope::Platform,
            null,
            $subject,
            GradeLevel::Grade3,
            LearningContentType::EducationalGame,
            'g81_balon',
            'Balon deneme',
            null,
            ['engine' => 'game:balon', 'data' => ['title' => 'Balon </script>', 'guest' => true, 'signupUrl' => '/kayit']],
            [],
            'g81_create',
        );

        $client->request('GET', '/etkinlik/'.$draft->getId()->toRfc4122().'/oynat');
        self::assertResponseStatusCodeSame(404);

        $client->loginUser($student);
        $client->request('GET', '/etkinlik/'.$draft->getId()->toRfc4122().'/oynat');
        self::assertResponseStatusCodeSame(404);

        $client->loginUser($author);
        $client->request('GET', '/etkinlik/'.$draft->getId()->toRfc4122().'/oynat');
        self::assertResponseIsSuccessful();
        self::assertSame(
            "sandbox allow-scripts allow-top-navigation-by-user-activation; default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data:; font-src data:",
            $client->getResponse()->headers->get('Content-Security-Policy'),
        );
        self::assertSame('nosniff', $client->getResponse()->headers->get('X-Content-Type-Options'));
        self::assertStringContainsString('Balon <\/script>', (string) $client->getResponse()->getContent());

        $manager->submitForReview($draft, $author, 'g81_submit');
        $published = $this->reload($draft);
        $manager->publish($published, $reviewer, 'g81_publish');

        $client->restart();
        $client->request('GET', '/etkinlik/'.$draft->getId()->toRfc4122().'/oynat');
        self::assertResponseIsSuccessful();
        self::assertSame(
            "sandbox allow-scripts allow-top-navigation-by-user-activation; default-src 'none'; script-src 'unsafe-inline'; style-src 'unsafe-inline'; img-src data:; font-src data:",
            $client->getResponse()->headers->get('Content-Security-Policy'),
        );
        self::assertStringNotContainsString('allow-same-origin', (string) $client->getResponse()->headers->get('Content-Security-Policy'));
    }

    private function user(string $email, UserRole $role): User
    {
        $factory = static::getContainer()->get(UserFactory::class);
        $users = static::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserFactory::class, $factory);
        self::assertInstanceOf(UserRepository::class, $users);
        $created = $factory->createAndPersist($email, self::PASSWORD, 'Ada', 'Yilmaz', UserRole::Student);
        if (UserRole::SuperAdmin === $role) {
            $created->addGlobalRole(UserRole::SuperAdmin);
        }
        $created->markEmailVerified(new \DateTimeImmutable('now'));
        $created->transitionTo(UserStatus::Active);
        $users->save($created);

        return $created;
    }

    private function subject(User $actor, string $code, string $name): Subject
    {
        $subjects = static::getContainer()->get(SubjectManager::class);
        self::assertInstanceOf(SubjectManager::class, $subjects);

        return $subjects->create($actor, $code, $name, 'g81_subject');
    }

    private function reload(LearningContent $content): LearningContent
    {
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $fresh = $em->find(LearningContent::class, $content->getId());
        self::assertInstanceOf(LearningContent::class, $fresh);

        return $fresh;
    }

    private function purge(): void
    {
        if (!static::$booted) {
            return;
        }
        $em = static::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();
        $connection->executeStatement("DELETE ia FROM interactive_attempts ia INNER JOIN learning_contents c ON c.id = ia.content_id WHERE c.code LIKE 'g81%'");
        $connection->executeStatement("DELETE FROM learning_contents WHERE code LIKE 'g81%'");
        $connection->executeStatement("DELETE FROM subjects WHERE code LIKE 'g81%'");
        $connection->executeStatement("DELETE FROM users WHERE normalized_email LIKE 'g81_%@example.com'");
        $em->clear();
    }
}
