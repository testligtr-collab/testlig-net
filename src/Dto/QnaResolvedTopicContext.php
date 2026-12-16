<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\CatalogSubject;
use App\Entity\CatalogTopic;
use App\Entity\CatalogUnit;
use App\Entity\Subject;
use App\Enum\GradeLevel;
use App\Enum\QnaQuestionScope;

final readonly class QnaResolvedTopicContext
{
    public function __construct(
        public CatalogTopic $catalogTopic,
        public CatalogUnit $catalogUnit,
        public CatalogSubject $catalogSubject,
        public Subject $canonicalSubject,
        public GradeLevel $gradeLevel,
        public QnaQuestionScope $scope,
    ) {
    }
}
