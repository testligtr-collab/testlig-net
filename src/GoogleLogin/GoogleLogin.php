<?php

declare(strict_types=1);

namespace App\GoogleLogin;

use App\Dto\SecurityAuditContext;
use App\Entity\GoogleLoginSettings;
use App\Entity\User;
use App\Entity\UserGoogleIdentity;
use App\Enum\SecurityAuditAction;
use App\Enum\SecurityAuditActorType;
use App\Enum\SecurityAuditOutcome;
use App\Enum\UserRole;
use App\Repository\UserRepository;
use App\Service\ActiveVerifiedUserPolicy;
use App\Service\EmailNormalizer;
use App\Service\SecurityAuditRecorder;
use App\Storage\StorageCredentialCipher;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * M02 Google ile giriş (OAuth 2.0 authorization code flow, no extra package).
 *
 * Signs in only an existing Testlig account whose e-mail Google reports as verified; it never
 * creates accounts (role choice and consent stay on the registration page). Accounts with a
 * platform staff role (SuperAdmin, Admin, Moderator) keep using their password. Off until a
 * SuperAdmin saves a client id + secret and turns it on.
 */
class GoogleLogin
{
    public const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    public const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    public const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';
    private const SESSION_STATE = 'google_login_state';
    private const STAFF_ROLES = [UserRole::SuperAdmin, UserRole::Admin, UserRole::Moderator];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StorageCredentialCipher $cipher,
        private readonly HttpClientInterface $httpClient,
        private readonly UserRepository $users,
        private readonly EmailNormalizer $emails,
        private readonly ActiveVerifiedUserPolicy $activeUsers,
        private readonly UserPasswordHasherInterface $passwords,
        private readonly SecurityAuditRecorder $audit,
        private readonly ClockInterface $clock,
    ) {
    }

    public function settings(): ?GoogleLoginSettings
    {
        $row = $this->entityManager->find(GoogleLoginSettings::class, GoogleLoginSettings::KEY);

        return $row instanceof GoogleLoginSettings ? $row : null;
    }

    public function isAvailable(): bool
    {
        $settings = $this->settings();

        return null !== $settings && $settings->isEnabled() && '' !== $settings->getClientId()
            && null !== $this->secret($settings);
    }

    /**
     * @throws GoogleLoginException
     */
    public function save(User $actor, string $currentPassword, bool $enabled, string $clientId, string $clientSecret): void
    {
        if (!$this->activeUsers->isActiveVerifiedSuperAdmin($actor)) {
            throw new GoogleLoginException('Bu ayarı yalnız Süper Yönetici değiştirebilir.');
        }
        if ('' === $currentPassword || !$this->passwords->isPasswordValid($actor, $currentPassword)) {
            throw new GoogleLoginException('Mevcut parolan doğrulanamadı.');
        }
        $clientId = trim($clientId);
        $clientSecret = trim($clientSecret);
        if ('' !== $clientId && 1 !== preg_match('/^[0-9]{6,30}-[a-z0-9]{10,64}\.apps\.googleusercontent\.com$/', $clientId)) {
            throw new GoogleLoginException('İstemci kimliği "…apps.googleusercontent.com" ile biten Google değeri olmalı.');
        }
        if ('' !== $clientSecret && (\strlen($clientSecret) < 10 || \strlen($clientSecret) > 200 || 1 === preg_match('/\s/', $clientSecret))) {
            throw new GoogleLoginException('İstemci gizli anahtarı geçersiz görünüyor.');
        }
        $settings = $this->settings();
        if (null === $settings) {
            $settings = new GoogleLoginSettings();
            $this->entityManager->persist($settings);
        }
        $hasSecret = '' !== $clientSecret || null !== $settings->getClientSecretCipher();
        if ($enabled && ('' === $clientId || !$hasSecret)) {
            throw new GoogleLoginException('Açmak için istemci kimliği ve gizli anahtar gerekli.');
        }
        $settings->update(
            $enabled,
            $clientId,
            '' === $clientSecret ? null : $this->cipher->encrypt($clientSecret),
            '' === $clientSecret ? null : $this->cipher->last4($clientSecret),
            $actor,
            \DateTimeImmutable::createFromInterface($this->clock->now()),
        );
        $this->audit->record(new SecurityAuditContext(
            action: SecurityAuditAction::GoogleLoginSettingsUpdated,
            actorType: SecurityAuditActorType::User,
            outcome: SecurityAuditOutcome::Success,
            actorUser: $actor,
            metadata: ['enabled' => $enabled, 'secret_changed' => '' !== $clientSecret],
            captureRequestHashes: false,
        ), false);
        $this->entityManager->flush();
    }

    /**
     * @throws GoogleLoginException
     */
    public function authorizationUrl(SessionInterface $session, string $redirectUri): string
    {
        $settings = $this->requireAvailable();
        $state = bin2hex(random_bytes(24));
        $session->set(self::SESSION_STATE, ['state' => $state, 'at' => time()]);

        return self::AUTHORIZE_URL.'?'.http_build_query([
            'client_id' => $settings->getClientId(),
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'prompt' => 'select_account',
            'access_type' => 'online',
        ]);
    }

    /**
     * Exchanges the code and returns the Testlig account to sign in.
     *
     * @throws GoogleLoginException          with a message for the user
     * @throws GoogleSignupRequiredException when the verified Google identity has no account yet
     */
    public function accountFor(SessionInterface $session, string $state, string $code, string $redirectUri): User
    {
        $settings = $this->requireAvailable();
        $expected = $session->get(self::SESSION_STATE);
        $session->remove(self::SESSION_STATE);
        if (!\is_array($expected) || !\is_string($expected['state'] ?? null) || !hash_equals($expected['state'], $state)
            || !\is_int($expected['at'] ?? null) || time() - $expected['at'] > 600) {
            throw new GoogleLoginException('Google ile giriş süresi doldu ya da bozuldu. Lütfen yeniden dene.');
        }
        if ('' === $code || \strlen($code) > 2048) {
            throw new GoogleLoginException('Google girişi tamamlanmadı.');
        }
        try {
            $token = $this->httpClient->request('POST', self::TOKEN_URL, [
                'body' => [
                    'code' => $code,
                    'client_id' => $settings->getClientId(),
                    'client_secret' => (string) $this->secret($settings),
                    'redirect_uri' => $redirectUri,
                    'grant_type' => 'authorization_code',
                ],
                'max_redirects' => 0,
                'timeout' => 15,
            ])->toArray(false);
            $accessToken = $token['access_token'] ?? null;
            if (!\is_string($accessToken) || '' === $accessToken) {
                throw new GoogleLoginException('Google girişi tamamlanmadı.');
            }
            $info = $this->httpClient->request('GET', self::USERINFO_URL, [
                'headers' => ['Authorization' => 'Bearer '.$accessToken],
                'max_redirects' => 0,
                'timeout' => 15,
            ])->toArray(false);
        } catch (GoogleLoginException $exception) {
            throw $exception;
        } catch (\Throwable) {
            throw new GoogleLoginException('Google\'a şu an ulaşılamıyor. Lütfen biraz sonra yeniden dene.');
        }
        $sub = $info['sub'] ?? null;
        $email = $info['email'] ?? null;
        if (!\is_string($sub) || 1 !== preg_match('/^[0-9A-Za-z_-]{1,64}$/', $sub) || !\is_string($email) || true !== ($info['email_verified'] ?? null)) {
            throw new GoogleLoginException('Google hesabının e-posta adresi doğrulanmamış.');
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $identity = $this->entityManager->getRepository(UserGoogleIdentity::class)->findOneBy(['googleSub' => $sub]);
        $user = $identity instanceof UserGoogleIdentity ? $identity->getUser() : $this->users->findOneByNormalizedEmail($this->emails->normalize($email));
        if (!$user instanceof User) {
            throw new GoogleSignupRequiredException(
                $sub,
                $email,
                \is_string($info['given_name'] ?? null) ? $info['given_name'] : '',
                \is_string($info['family_name'] ?? null) ? $info['family_name'] : '',
            );
        }
        foreach (self::STAFF_ROLES as $role) {
            if (\in_array($role->value, $user->getRoles(), true)) {
                throw new GoogleLoginException('Yönetici hesapları Google ile giremez; e-posta ve parolanla giriş yap.');
            }
        }
        if (!$this->activeUsers->isActiveAndVerified($user)) {
            throw new GoogleLoginException('Bu hesap şu an giriş yapamıyor. E-posta doğrulamasını tamamla ya da destekle iletişime geç.');
        }
        $linked = $this->entityManager->find(UserGoogleIdentity::class, $user->getId());
        if ($linked instanceof UserGoogleIdentity && $linked->getGoogleSub() !== $sub) {
            throw new GoogleLoginException('Bu Testlig hesabı başka bir Google hesabına bağlı.');
        }
        if (null === $linked) {
            $this->entityManager->persist(new UserGoogleIdentity($user, $sub, $now));
        } else {
            $linked->touch($now);
        }
        $this->entityManager->flush();

        return $user;
    }

    private function requireAvailable(): GoogleLoginSettings
    {
        $settings = $this->settings();
        if (null === $settings || !$this->isAvailable()) {
            throw new GoogleLoginException('Google ile giriş şu an kapalı.');
        }

        return $settings;
    }

    private function secret(GoogleLoginSettings $settings): ?string
    {
        $cipher = $settings->getClientSecretCipher();

        return null === $cipher ? null : $this->cipher->decrypt($cipher);
    }
}
