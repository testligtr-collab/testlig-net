<?php

declare(strict_types=1);

namespace App\Legal;

use App\Controller\LegalPageController;
use App\Repository\SitePageRepository;

/**
 * The version of each legal text a user must accept. A published "Sayfalar" text wins;
 * otherwise the in-code text and its fixed update date are the version.
 */
final class LegalDocumentVersions
{
    /** Texts that registration asks the user to accept. */
    public const REQUIRED = ['kullanim-kosullari', 'gizlilik'];

    public function __construct(private readonly SitePageRepository $pages)
    {
    }

    /**
     * @return array<string, array{version: string, digest: ?string}>
     */
    public function current(): array
    {
        $out = [];
        foreach (self::REQUIRED as $key) {
            $out[$key] = $this->versionOf($key);
        }

        return $out;
    }

    /**
     * @return array{version: string, digest: ?string}
     */
    public function versionOf(string $key): array
    {
        $page = $this->pages->findPublishedBySlug(LegalTextCatalog::slugFor($key));
        if (null === $page) {
            return ['version' => 'kod:'.LegalPageController::UPDATED_ON, 'digest' => null];
        }
        $when = $page->getPublishedAt() ?? $page->getUpdatedAt();

        return [
            'version' => 'sayfa:'.$when->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'digest' => hash('sha256', $page->getTitle()."\n".$page->getBody()),
        ];
    }

    /**
     * One string that changes whenever any required text changes.
     */
    public function signature(): string
    {
        $parts = [];
        foreach ($this->current() as $key => $item) {
            $parts[] = $key.'|'.$item['version'];
        }

        return implode(';', $parts);
    }
}
