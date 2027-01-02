<?php

declare(strict_types=1);

namespace App\Entity;

use Doctrine\ORM\Mapping as ORM;

/**
 * Which classes see a teacher's class post.
 */
#[ORM\Entity]
#[ORM\Table(name: 'teacher_class_post_classrooms')]
class TeacherClassPostClassroom
{
    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'post_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private TeacherClassPost $post;

    #[ORM\Id]
    #[ORM\ManyToOne]
    #[ORM\JoinColumn(name: 'classroom_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Classroom $classroom;

    public function __construct(TeacherClassPost $post, Classroom $classroom)
    {
        $this->post = $post;
        $this->classroom = $classroom;
    }

    public function getPost(): TeacherClassPost
    {
        return $this->post;
    }

    public function getClassroom(): Classroom
    {
        return $this->classroom;
    }
}
