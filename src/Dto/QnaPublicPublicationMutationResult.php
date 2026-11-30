<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\QnaPublicPublication;

final readonly class QnaPublicPublicationMutationResult
{
    public function __construct(
        public bool $changed,
        public QnaPublicPublication $publication,
    ) {
    }
}
