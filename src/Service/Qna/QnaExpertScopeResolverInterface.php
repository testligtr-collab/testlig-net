<?php

declare(strict_types=1);

namespace App\Service\Qna;

use App\Dto\QnaExpertScopeDecision;
use App\Entity\QnaQuestion;
use App\Entity\User;

/**
 * Resolves the server-verified Q&A subject scope for an expert teacher.
 * Never grants blanket cross-subject or cross-institution access from a role alone.
 */
interface QnaExpertScopeResolverInterface
{
    public function resolve(User $actor): QnaExpertScopeDecision;

    public function canAccessQuestion(User $actor, QnaQuestion $question): bool;
}
