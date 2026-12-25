<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\EmailNormalizer;
use App\Service\UsernameNormalizer;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Http\Authenticator\AbstractLoginFormAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\CsrfTokenBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\PasswordUpgradeBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Credentials\PasswordCredentials;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\SecurityRequestAttributes;
use Symfony\Component\Security\Http\Util\TargetPathTrait;

/**
 * Form login with normalized-email identifier (or an institution-managed username)
 * and safe local redirects only.
 */
final class LoginFormAuthenticator extends AbstractLoginFormAuthenticator
{
    use TargetPathTrait;

    public const LOGIN_ROUTE = 'app_login';

    public function __construct(
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly EmailNormalizer $emailNormalizer,
        private readonly UserRepository $users,
        private readonly PostLoginDestinationResolver $postLoginDestination,
        private readonly CatalogLoginReturn $catalogReturn,
        private readonly UsernameNormalizer $usernameNormalizer,
    ) {
    }

    public function authenticate(Request $request): Passport
    {
        $email = trim((string) $request->request->get('_username', ''));
        $password = (string) $request->request->get('_password', '');
        $csrfToken = (string) $request->request->get('_csrf_token', '');

        $request->getSession()->set(SecurityRequestAttributes::LAST_USERNAME, $email);

        $normalized = $this->resolveIdentifier($email);

        return new Passport(
            new UserBadge($normalized, function (string $userIdentifier): ?UserInterface {
                return $this->users->findOneByNormalizedEmail($userIdentifier);
            }),
            new PasswordCredentials($password),
            [
                new CsrfTokenBadge('authenticate', $csrfToken),
                new PasswordUpgradeBadge($password, $this->users),
            ],
        );
    }

    /**
     * Email input resolves to the normalized email. Input without "@" is a username of an
     * institution-managed student account (Görev 82); it resolves to that account's
     * identifier so throttling and the session keep using one identifier per account.
     * An unknown username resolves to a value that matches no account. A member code
     * (TL-1234567, M02) resolves the same way for any account that has one.
     */
    private function resolveIdentifier(string $input): string
    {
        if (!str_contains($input, '@')) {
            $memberCode = \App\Service\MemberCodeService::normalize($input);
            if (null !== $memberCode) {
                $user = $this->users->findOneByMemberCode($memberCode);

                return null !== $user ? $user->getUserIdentifier() : 'member:'.$memberCode;
            }
            $username = $this->usernameNormalizer->slug($input);
            if ($this->usernameNormalizer->isValid($username)) {
                $user = $this->users->findOneByUsername($username);
                if (null !== $user && $user->isInstitutionManaged()) {
                    return $user->getUserIdentifier();
                }
            }

            return 'username:'.('' !== $username ? $username : mb_strtolower($input, 'UTF-8'));
        }

        try {
            return $this->emailNormalizer->normalize($input);
        } catch (\InvalidArgumentException) {
            return mb_strtolower($input, 'UTF-8');
        }
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): RedirectResponse
    {
        $session = $request->getSession();
        $target = $this->getTargetPath($session, $firewallName);
        $this->removeTargetPath($session, $firewallName);
        $user = $token->getUser();
        if ($user instanceof User) {
            // A remembered public catalog unit is single use and wins over a stale protected-page target.
            $catalogTarget = $this->catalogReturn->consume($session, $user);
            $path = $catalogTarget ?? $this->sameOriginPath($request, \is_string($target) ? $target : null);

            return new RedirectResponse($this->postLoginDestination->resolve($user, $path)->location($this->urlGenerator));
        }

        return new RedirectResponse($this->urlGenerator->generate(PostLoginRoute::ACCOUNT_HOME));
    }

    /**
     * Symfony stores an absolute URI. Keep only a same-origin path.
     */
    private function sameOriginPath(Request $request, ?string $target): ?string
    {
        if (!\is_string($target) || '' === $target || str_contains($target, '\\')) {
            return null;
        }
        if (str_starts_with($target, '/') && !str_starts_with($target, '//')) {
            return $target;
        }

        $parts = parse_url($target);
        if (!\is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!\in_array($scheme, ['http', 'https'], true) || '' === $host || $scheme !== strtolower($request->getScheme()) || $host !== strtolower($request->getHost())) {
            return null;
        }
        if (isset($parts['port']) && (int) $parts['port'] !== $request->getPort()) {
            return null;
        }
        $path = (string) ($parts['path'] ?? '/');
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';

        return $path.$query;
    }

    protected function getLoginUrl(Request $request): string
    {
        return $this->urlGenerator->generate(self::LOGIN_ROUTE);
    }
}
