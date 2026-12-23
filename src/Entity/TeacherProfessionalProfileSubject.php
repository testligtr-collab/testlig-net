<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Additional subjects of a teacher professional profile. The profile's own subject_id stays
 * the primary subject; this table keeps every subject the teacher selected.
 */
#[ORM\Entity]
#[ORM\Table(name: 'teacher_professional_profile_subjects')]
#[ORM\Index(name: 'idx_teacher_profile_subjects_subject', columns: ['subject_id'])]
class TeacherProfessionalProfileSubject
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'teacher_professional_profile_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private TeacherProfessionalProfile $profile;

    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'subject_id', referencedColumnName: 'id', nullable: false, onDelete: 'RESTRICT')]
    private Subject $subject;

    public function __construct(TeacherProfessionalProfile $profile, Subject $subject)
    {
        $this->profile = $profile;
        $this->subject = $subject;
    }

    public function getProfile(): TeacherProfessionalProfile
    {
        return $this->profile;
    }

    public function getSubject(): Subject
    {
        return $this->subject;
    }
}
