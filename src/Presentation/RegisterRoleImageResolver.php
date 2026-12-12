<?php

declare(strict_types=1);

namespace App\Presentation;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Maps public register character image paths to on-disk availability.
 */
final class RegisterRoleImageResolver
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
    }

    /**
     * @return array<string, bool> flow slug => file exists
     */
    public function availabilityMap(): array
    {
        $map = [];
        foreach (['ogrenci', 'veli', 'ogretmen', 'kurum'] as $slug) {
            $map[$slug] = is_file($this->projectDir.'/public/images/register/'.$slug.'.webp');
        }

        return $map;
    }
}
