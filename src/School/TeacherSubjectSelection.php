<?php

declare(strict_types=1);

namespace App\School;

use App\Entity\Subject;
use App\Entity\TeacherProfessionalProfile;
use App\Entity\TeacherProfessionalProfileSubject;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Subjects selected by a teacher, stored in teacher_professional_profile_subjects.
 */
final class TeacherSubjectSelection
{
    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @return list<Subject>
     */
    public function forProfile(?TeacherProfessionalProfile $profile): array
    {
        if (!$profile instanceof TeacherProfessionalProfile) {
            return [];
        }

        /** @var list<TeacherProfessionalProfileSubject> $rows */
        $rows = $this->em->createQueryBuilder()
            ->select('link', 'subject')
            ->from(TeacherProfessionalProfileSubject::class, 'link')
            ->join('link.subject', 'subject')
            ->andWhere('link.profile = :profile')
            ->setParameter('profile', $profile->getId(), 'uuid')
            ->orderBy('subject.name', 'ASC')
            ->getQuery()
            ->getResult();

        $subjects = [];
        foreach ($rows as $row) {
            $subjects[] = $row->getSubject();
        }
        if ([] === $subjects) {
            $subjects[] = $profile->getSubject();
        }

        return $subjects;
    }

    /**
     * Replaces the selected subjects. Must run inside the caller's transaction.
     *
     * @param list<Subject> $subjects
     */
    public function replace(TeacherProfessionalProfile $profile, array $subjects): void
    {
        $this->em->createQueryBuilder()
            ->delete(TeacherProfessionalProfileSubject::class, 'link')
            ->andWhere('link.profile = :profile')
            ->setParameter('profile', $profile->getId(), 'uuid')
            ->getQuery()
            ->execute();
        foreach ($this->em->getUnitOfWork()->getIdentityMap()[TeacherProfessionalProfileSubject::class] ?? [] as $managed) {
            $this->em->detach($managed);
        }

        $seen = [];
        foreach ($subjects as $subject) {
            $key = $subject->getId()->toRfc4122();
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $this->em->persist(new TeacherProfessionalProfileSubject($profile, $subject));
        }
    }
}
