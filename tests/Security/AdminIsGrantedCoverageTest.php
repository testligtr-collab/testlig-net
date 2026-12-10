<?php

declare(strict_types=1);

namespace App\Tests\Security;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Finder\Finder;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Guards against new /yonetim Admin controllers shipping without an IsGranted attribute.
 * access_control stays ROLE_USER; this test is the CI gate for attribute coverage.
 */
final class AdminIsGrantedCoverageTest extends TestCase
{
    /**
     * Controllers that intentionally gate outside #[IsGranted] (documented allowlist).
     *
     * @var list<string>
     */
    private const ALLOWLIST = [
        // Default-off diagnostic POST; freshSuperAdmin() + WebRuntimeIdentityGate (opaque 404 when closed).
        'App\\Controller\\Admin\\AdminWebRuntimeIdentityController',
        // Dual permission: ADMIN_CATALOG_VIEW or ADMIN_CATALOG_MAP_CANONICAL (manual isGranted OR).
        'App\\Controller\\Admin\\AdminCatalogController::subjectShow',
    ];

    public function testEveryAdminControllerActionHasIsGrantedOrIsAllowlisted(): void
    {
        $root = \dirname(__DIR__, 2).'/src/Controller/Admin';
        $finder = (new Finder())->files()->in($root)->name('*Controller.php');

        $missing = [];
        foreach ($finder as $file) {
            $class = $this->classNameFromFile($file->getRealPath());
            if (null === $class || !class_exists($class)) {
                continue;
            }
            if (\in_array($class, self::ALLOWLIST, true)) {
                continue;
            }

            $ref = new \ReflectionClass($class);
            if ($ref->isAbstract() || str_ends_with($class, 'AdminBaseController')) {
                continue;
            }

            $classGranted = [] !== $ref->getAttributes(IsGranted::class);
            foreach ($ref->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
                if ($method->getDeclaringClass()->getName() !== $class) {
                    continue;
                }
                if (str_starts_with($method->getName(), '__') && '__invoke' !== $method->getName()) {
                    continue;
                }
                $fqn = $class.'::'.$method->getName();
                if (\in_array($fqn, self::ALLOWLIST, true)) {
                    continue;
                }
                // Skip helpers that are not routed actions (no Route attribute).
                $routes = $method->getAttributes(\Symfony\Component\Routing\Attribute\Route::class);
                if ([] === $routes && '__invoke' !== $method->getName()) {
                    continue;
                }
                if ([] === $routes && '__invoke' === $method->getName()) {
                    $routes = $ref->getAttributes(\Symfony\Component\Routing\Attribute\Route::class);
                }
                if ([] === $routes) {
                    continue;
                }

                $methodGranted = [] !== $method->getAttributes(IsGranted::class);
                if (!$classGranted && !$methodGranted) {
                    $missing[] = $fqn;
                }
            }
        }

        self::assertSame([], $missing, "Admin actions missing #[IsGranted]:\n".implode("\n", $missing));
    }

    private function classNameFromFile(string $path): ?string
    {
        $code = file_get_contents($path);
        if (false === $code) {
            return null;
        }
        if (!preg_match('/namespace\s+([^;]+);/', $code, $ns)) {
            return null;
        }
        if (!preg_match('/\b(?:final\s+)?class\s+(\w+)/', $code, $cls)) {
            return null;
        }

        return $ns[1].'\\'.$cls[1];
    }
}
