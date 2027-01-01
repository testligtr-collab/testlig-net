<?php

declare(strict_types=1);

namespace App\TeacherContent;

use App\Entity\Classroom;
use App\Entity\ClassroomStudentEnrollment;
use App\Entity\Institution;
use App\Entity\TeacherClassPost;
use App\Entity\TeacherClassPostClassroom;
use App\Entity\User;
use App\Enum\ClassroomStatus;
use App\Enum\InstitutionMembershipStatus;
use App\Enum\StudentEnrollmentStatus;
use App\Exception\LearningContentException;
use App\LearningContent\Document\VideoEmbed;
use App\LearningContent\Document\VideoUrlParser;
use App\Repository\ClassroomRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\PersonalWorkspace\PersonalTeacherWorkspace;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\Uid\Uuid;

/**
 * "Sınıfım için içerik": create, list and remove a teacher's own posts for the classes of their
 * personal teacher workspace, and list what a student's classes received.
 */
final class TeacherClassPostManager
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PersonalTeacherWorkspace $workspace,
        private readonly ClassroomRepository $classrooms,
        private readonly VideoUrlParser $videos,
        private readonly ActiveVerifiedUserPolicy $actors,
        private readonly ClockInterface $clock,
    ) {
    }

    public function workspaceFor(User $teacher): ?Institution
    {
        if (!$this->actors->isActiveAndVerified($teacher)) {
            return null;
        }

        return $this->workspace->find($teacher);
    }

    /**
     * @return list<Classroom>
     */
    public function classroomsFor(User $teacher): array
    {
        $institution = $this->workspaceFor($teacher);
        if (!$institution instanceof Institution) {
            return [];
        }

        return array_values(array_filter(
            $this->classrooms->findByInstitution($institution),
            static fn (Classroom $c): bool => ClassroomStatus::Active === $c->getStatus(),
        ));
    }

    /**
     * @param list<string> $classroomIds
     *
     * @throws TeacherClassPostException
     */
    public function create(User $teacher, string $kind, string $title, string $videoUrl, string $body, array $classroomIds): TeacherClassPost
    {
        $institution = $this->workspaceFor($teacher);
        if (!$institution instanceof Institution) {
            throw new TeacherClassPostException('Önce Kişisel sınıflarım\'dan kendi sınıf alanını aç.');
        }
        $title = $this->plain($title, TeacherClassPost::TITLE_MAX);
        if ('' === $title) {
            throw new TeacherClassPostException('Başlık yaz.');
        }
        $body = $this->plain($body, TeacherClassPost::BODY_MAX, true);
        $allowed = [];
        foreach ($this->classroomsFor($teacher) as $classroom) {
            $allowed[$classroom->getId()->toRfc4122()] = $classroom;
        }
        $targets = [];
        foreach ($classroomIds as $id) {
            if (isset($allowed[$id])) {
                $targets[$id] = $allowed[$id];
            }
        }
        if ([] === $targets) {
            throw new TeacherClassPostException('En az bir sınıf seç.');
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        if (TeacherClassPost::KIND_VIDEO === $kind) {
            try {
                $embed = $this->videos->parse($videoUrl);
            } catch (LearningContentException) {
                throw new TeacherClassPostException(VideoUrlParser::MESSAGE);
            }
            $post = TeacherClassPost::video($institution, $teacher, $title, $embed->provider, $embed->providerVideoId, '' !== $body ? $body : null, $now);
        } elseif (TeacherClassPost::KIND_NOTE === $kind) {
            if ('' === $body) {
                throw new TeacherClassPostException('Konu anlatımı metnini yaz.');
            }
            $post = TeacherClassPost::note($institution, $teacher, $title, $body, $now);
        } else {
            throw new TeacherClassPostException('İçerik türünü seç.');
        }
        $this->entityManager->wrapInTransaction(function () use ($post, $targets): void {
            $this->entityManager->persist($post);
            foreach ($targets as $classroom) {
                $this->entityManager->persist(new TeacherClassPostClassroom($post, $classroom));
            }
        });

        return $post;
    }

    /**
     * @throws TeacherClassPostException
     */
    public function remove(User $teacher, string $id): void
    {
        $post = Uuid::isValid($id) ? $this->entityManager->find(TeacherClassPost::class, Uuid::fromString($id)) : null;
        if (!$post instanceof TeacherClassPost || !$post->getAuthor()->getId()->equals($teacher->getId()) || null !== $post->getArchivedAt()) {
            throw new TeacherClassPostException('İçerik bulunamadı.');
        }
        $post->archive(\DateTimeImmutable::createFromInterface($this->clock->now()));
        $this->entityManager->flush();
    }

    /**
     * @return list<array{post: TeacherClassPost, classes: list<string>, embed: ?string}>
     */
    public function teacherRows(User $teacher): array
    {
        /** @var list<TeacherClassPost> $posts */
        $posts = $this->entityManager->createQueryBuilder()
            ->select('p')->from(TeacherClassPost::class, 'p')
            ->andWhere('p.author = :teacher')->andWhere('p.archivedAt IS NULL')
            ->setParameter('teacher', $teacher->getId(), 'uuid')
            ->orderBy('p.createdAt', 'DESC')
            ->setMaxResults(200)
            ->getQuery()->getResult();

        return $this->rows($posts);
    }

    /**
     * Posts for the classes the student is actively enrolled in (any teacher's personal workspace).
     *
     * @return list<array{post: TeacherClassPost, classes: list<string>, embed: ?string}>
     */
    public function studentRows(User $student): array
    {
        /** @var list<TeacherClassPost> $posts */
        $posts = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT p')->from(TeacherClassPost::class, 'p')
            ->innerJoin(TeacherClassPostClassroom::class, 'pc', 'WITH', 'pc.post = p')
            ->innerJoin(ClassroomStudentEnrollment::class, 'e', 'WITH', 'e.classroom = pc.classroom')
            ->innerJoin('e.studentMembership', 'm')
            ->innerJoin('pc.classroom', 'c')
            ->andWhere('m.user = :student')
            ->andWhere('m.status = :memberActive')
            ->andWhere('e.status = :enrolled')
            ->andWhere('c.status = :classActive')
            ->andWhere('p.archivedAt IS NULL')
            ->setParameter('student', $student->getId(), 'uuid')
            ->setParameter('memberActive', InstitutionMembershipStatus::Active)
            ->setParameter('enrolled', StudentEnrollmentStatus::Active)
            ->setParameter('classActive', ClassroomStatus::Active)
            ->orderBy('p.createdAt', 'DESC')
            ->setMaxResults(100)
            ->getQuery()->getResult();

        return $this->rows($posts);
    }

    /**
     * @param list<TeacherClassPost> $posts
     *
     * @return list<array{post: TeacherClassPost, classes: list<string>, embed: ?string}>
     */
    private function rows(array $posts): array
    {
        $rows = [];
        foreach ($posts as $post) {
            /** @var list<TeacherClassPostClassroom> $links */
            $links = $this->entityManager->getRepository(TeacherClassPostClassroom::class)->findBy(['post' => $post]);
            $embed = null;
            if (null !== $post->getProvider() && null !== $post->getProviderVideoId() && VideoUrlParser::isProviderId($post->getProvider(), $post->getProviderVideoId())) {
                $embed = (new VideoEmbed($post->getProvider(), $post->getProviderVideoId()))->playerUrl();
            }
            $rows[] = [
                'post' => $post,
                'classes' => array_map(static fn (TeacherClassPostClassroom $l): string => $l->getClassroom()->getName(), $links),
                'embed' => $embed,
            ];
        }

        return $rows;
    }

    private function plain(string $value, int $max, bool $multiline = false): string
    {
        $value = strip_tags($value);
        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
        $value = $multiline ? trim((string) preg_replace("/[ \t]+/u", ' ', $value)) : trim((string) preg_replace('/\s+/u', ' ', $value));

        return mb_substr($value, 0, $max, 'UTF-8');
    }
}
