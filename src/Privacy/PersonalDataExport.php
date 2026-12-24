<?php

declare(strict_types=1);

namespace App\Privacy;

use App\Entity\InstitutionMembership;
use App\Entity\StudentProfile;
use App\Entity\User;
use App\Repository\PrivacyRequestRepository;
use App\Service\StudentTestHistoryQuery;
use Doctrine\ORM\EntityManagerInterface;

/**
 * M33 KVKK: the person's own data as a JSON document they download from their account page.
 * Only facts about the person; no other person's data, no secrets (password hash, tokens).
 */
final class PersonalDataExport
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly StudentTestHistoryQuery $history,
        private readonly PrivacyRequestRepository $requests,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        $profile = $this->entityManager->getRepository(StudentProfile::class)->findOneBy(['user' => $user]);
        /** @var list<InstitutionMembership> $memberships */
        $memberships = $this->entityManager->getRepository(InstitutionMembership::class)->findBy(['user' => $user]);
        $tests = [];
        foreach ($this->history->listFor($user) as $card) {
            $tests[] = [
                'test' => $card->title,
                'ders' => $card->subject,
                'durum' => $card->stateLabel,
                'tamamlanma' => $card->completedAt,
                'dogru' => $card->correct,
                'yanlis' => $card->incorrect,
                'bos' => $card->unanswered,
                'puan' => $card->earned,
                'yuzde' => $card->percentage,
                'kurum' => $card->institutionName,
            ];
        }
        $latest = $this->requests->latestFor($user);

        return [
            'olusturulma' => (new \DateTimeImmutable('now', new \DateTimeZone('Europe/Istanbul')))->format(\DATE_ATOM),
            'hesap' => [
                'ad' => $user->getFirstName(),
                'soyad' => $user->getLastName(),
                'e_posta' => $user->hasDeliverableEmail() ? $user->getEmail() : null,
                'kullanici_adi' => $user->getUsername(),
                'telefon' => $user->getPhone(),
                'roller' => $user->getRoles(),
                'durum' => $user->getStatus()->value,
                'kayit_tarihi' => $user->getCreatedAt()->format(\DATE_ATOM),
                'son_giris' => $user->getLastLoginAt()?->format(\DATE_ATOM),
                'e_posta_dogrulama' => $user->getEmailVerifiedAt()?->format(\DATE_ATOM),
            ],
            'ogrenci_profili' => $profile instanceof StudentProfile ? [
                'sinif' => $profile->getGradeLevel()->value,
                'okul' => $profile->getSchoolName(),
                'sehir' => $profile->getCity(),
                'ogrenme_hedefi' => $profile->getLearningGoal(),
            ] : null,
            'kurum_uyelikleri' => array_map(static fn (InstitutionMembership $m): array => [
                'kurum' => $m->getInstitution()->getName(),
                'rol' => $m->getRole()->value,
                'durum' => $m->getStatus()->value,
                'okul_numarasi' => $m->getSchoolNumber(),
                'katilma' => $m->getJoinedAt()?->format(\DATE_ATOM),
                'bitis' => $m->getEndedAt()?->format(\DATE_ATOM),
            ], $memberships),
            'testler' => $tests,
            'silme_talebi' => null === $latest ? null : [
                'durum' => $latest->getStatus()->label(),
                'tarih' => $latest->getCreatedAt()->format(\DATE_ATOM),
            ],
        ];
    }
}
