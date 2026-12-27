<?php

declare(strict_types=1);

namespace App\Dto;

use App\Entity\CatalogSubject;
use App\Enum\GradeLevel;
use App\Seo\ContentSeoText;
use Symfony\Component\Validator\Constraints as Assert;

final class CatalogSubjectRequest
{
    #[Assert\NotNull(message: 'Sınıf seviyesi zorunludur.')]
    public ?GradeLevel $gradeLevel = null;

    #[Assert\NotBlank(message: 'Ders adı zorunludur.')]
    #[Assert\Length(
        min: CatalogSubject::NAME_MIN,
        max: CatalogSubject::NAME_MAX,
        minMessage: 'Ders adı en az {{ limit }} karakter olmalıdır.',
        maxMessage: 'Ders adı en fazla {{ limit }} karakter olabilir.',
    )]
    public string $name = '';

    #[Assert\Length(
        max: CatalogSubject::DESCRIPTION_MAX,
        maxMessage: 'Açıklama en fazla {{ limit }} karakter olabilir.',
    )]
    public ?string $description = null;

    #[Assert\NotNull(message: 'Sıra zorunludur.')]
    #[Assert\PositiveOrZero(message: 'Sıra sıfır veya pozitif olmalıdır.')]
    public ?int $position = 0;

    #[Assert\Length(max: ContentSeoText::TITLE_MAX, maxMessage: 'Arama başlığı en fazla {{ limit }} karakter olabilir.')]
    #[Assert\Regex(pattern: '/^[^<>]*$/u', message: 'Arama başlığı HTML etiketi veya < > karakteri içeremez.')]
    public ?string $seoTitle = null;

    #[Assert\Length(max: ContentSeoText::DESCRIPTION_MAX, maxMessage: 'Meta açıklaması en fazla {{ limit }} karakter olabilir.')]
    #[Assert\Regex(pattern: '/^[^<>]*$/u', message: 'Meta açıklaması HTML etiketi veya < > karakteri içeremez.')]
    public ?string $seoDescription = null;

    #[Assert\Length(max: ContentSeoText::OG_TITLE_MAX, maxMessage: 'Open Graph başlığı en fazla {{ limit }} karakter olabilir.')]
    #[Assert\Regex(pattern: '/^[^<>]*$/u', message: 'Open Graph başlığı HTML etiketi veya < > karakteri içeremez.')]
    public ?string $ogTitle = null;

    #[Assert\Length(max: ContentSeoText::OG_DESCRIPTION_MAX, maxMessage: 'Open Graph açıklaması en fazla {{ limit }} karakter olabilir.')]
    #[Assert\Regex(pattern: '/^[^<>]*$/u', message: 'Open Graph açıklaması HTML etiketi veya < > karakteri içeremez.')]
    public ?string $ogDescription = null;
}
