<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;

/**
 * M02 üye kodu: every account can get a short member code (TL-1234567) to sign in with instead of
 * the e-mail address, and to tell support or a teacher who they are without sharing the e-mail.
 * The code is given the first time it is needed and never changes.
 */
final class MemberCodeService
{
    public const PREFIX = 'TL';
    private const ATTEMPTS = 8;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $users,
    ) {
    }

    public function ensure(User $user): string
    {
        $existing = $user->getMemberCode();
        if (null !== $existing) {
            return $existing;
        }
        for ($i = 0; $i < self::ATTEMPTS; ++$i) {
            $code = self::PREFIX.str_pad((string) random_int(0, 9_999_999), 7, '0', \STR_PAD_LEFT);
            if (null !== $this->users->findOneByMemberCode($code)) {
                continue;
            }
            $user->assignMemberCode($code);
            try {
                $this->entityManager->flush();

                return $code;
            } catch (UniqueConstraintViolationException) {
                // Another request took the same code between the lookup and the write.
                throw new \RuntimeException('Üye kodu verilemedi, sayfayı yenileyin.');
            }
        }

        throw new \RuntimeException('Üye kodu verilemedi, sayfayı yenileyin.');
    }

    /**
     * "tl-1234567", "TL1234567" or " TL 1234567 " → "TL1234567"; anything else → null.
     */
    public static function normalize(string $input): ?string
    {
        $compact = strtoupper((string) preg_replace('/[\s-]+/', '', $input));

        return 1 === preg_match('/^TL\d{7}$/', $compact) ? $compact : null;
    }
}
