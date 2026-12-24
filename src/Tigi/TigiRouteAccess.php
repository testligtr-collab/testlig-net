<?php

declare(strict_types=1);

namespace App\Tigi;

use App\Entity\User;
use App\Service\InstitutionWorkspaceGate;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Routing\Exception\ExceptionInterface as RoutingException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RouterInterface;

/**
 * Resolves allowlisted Tigi buttons to local paths the current viewer may open.
 */
final class TigiRouteAccess
{
    public function __construct(
        private readonly TigiRouteAllowlist $allowlist,
        private readonly RouterInterface $router,
        private readonly UrlGeneratorInterface $urls,
        private readonly Security $security,
        private readonly InstitutionWorkspaceGate $institutions,
    ) {
    }

    public function pathIfAllowed(string $route): ?string
    {
        if (!$this->allowlist->allows($route) || !$this->viewerMayOpen($route)) {
            return null;
        }

        try {
            return $this->urls->generate($route);
        } catch (RoutingException) {
            return null;
        }
    }

    private function viewerMayOpen(string $route): bool
    {
        $path = $this->router->getRouteCollection()->get($route)?->getPath() ?? '';
        if (str_starts_with($path, '/ogrenci')) {
            return $this->security->isGranted('ROLE_STUDENT');
        }
        if (str_starts_with($path, '/veli')) {
            return $this->security->isGranted('ROLE_PARENT');
        }
        if (str_starts_with($path, '/ogretmen')) {
            return $this->security->isGranted('ROLE_TEACHER');
        }
        if (str_starts_with($path, '/kurum')) {
            $user = $this->security->getUser();

            return $user instanceof User
                && InstitutionWorkspaceGate::DENIED !== $this->institutions->resolve($user)->outcome;
        }
        if (str_starts_with($path, '/yonetim')) {
            return $this->security->isGranted('ROLE_ADMIN');
        }
        if (str_starts_with($path, '/calisma-alani')) {
            return $this->security->isGranted('ROLE_USER');
        }
        if (str_starts_with($path, '/destek')
            || str_starts_with($path, '/geri-bildirim')
            || str_starts_with($path, '/hesabim')
            || str_starts_with($path, '/bildirimler')
            || str_starts_with($path, '/basvuru')
        ) {
            return $this->security->isGranted('ROLE_USER');
        }

        return true;
    }
}
