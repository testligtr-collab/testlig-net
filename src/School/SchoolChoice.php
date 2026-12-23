<?php

declare(strict_types=1);

namespace App\School;

use App\Entity\Location;
use App\Entity\SchoolSuggestion;
use App\Entity\StudentProfile;
use App\Entity\TeacherProfessionalProfile;
use App\Entity\User;
use App\Enum\SchoolSuggestionStatus;
use App\Enum\SchoolType;
use App\Repository\LocationRepository;
use App\Repository\SchoolSuggestionRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Reads and validates the school chosen on the student and teacher first-login forms:
 * either an active school from the list, or a suggestion ("Okulum listede yok").
 */
final class SchoolChoice
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly SchoolSearch $search,
        private readonly SchoolSuggestionRepository $suggestions,
        private readonly LocationRepository $locations,
    ) {
    }

    public function catalogOpen(): bool
    {
        return $this->locations->hasActiveSchoolChain();
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{school: Location|null, suggestion: array{district: Location, name: string, type: SchoolType|null}|null}
     */
    public function resolve(array $input): array
    {
        $mode = $this->string($input, 'school_mode');
        if ('suggestion' === $mode) {
            $district = $this->search->findDistrict($this->string($input, 'district'), $this->string($input, 'province'));
            if (!$district instanceof Location) {
                throw new SchoolListException('Öneri için il ve ilçe seçin.');
            }
            $name = trim($this->string($input, 'suggestion_name'));
            if ('' === $name || mb_strlen($name, 'UTF-8') > SchoolSuggestion::NAME_MAX) {
                throw new SchoolListException(\sprintf('Okul adı 1 ile %d karakter arasında olmalı.', SchoolSuggestion::NAME_MAX));
            }
            $typeInput = $this->string($input, 'suggestion_type');
            $type = '' === $typeInput ? null : SchoolType::tryFrom($typeInput);
            if ('' !== $typeInput && !$type instanceof SchoolType) {
                throw new SchoolListException('Okul türü Devlet veya Özel olmalı.');
            }
            $province = $district->getParent();
            if (!$province instanceof Location) {
                throw new SchoolListException('Öneri için il ve ilçe seçin.');
            }

            return ['school' => null, 'suggestion' => ['district' => $district, 'name' => $name, 'type' => $type]];
        }

        $school = $this->search->findActiveSchool($this->string($input, 'school'));
        if (!$school instanceof Location) {
            throw new SchoolListException('Devam etmek için listeden okulunu seç ya da “Okulum listede yok, ekle” ile okulunu yaz.');
        }
        $districtId = $this->string($input, 'district');
        $district = $school->getParent();
        if ('' !== $districtId && (!$district instanceof Location || !Uuid::isValid($districtId) || !$district->getId()->equals(Uuid::fromString($districtId)))) {
            throw new SchoolListException('Seçilen okul, seçilen ilçede değil.');
        }

        return ['school' => $school, 'suggestion' => null];
    }

    /**
     * Stores a suggestion for the user. Must run inside the caller's transaction.
     *
     * @param array{district: Location, name: string, type: SchoolType|null} $suggestion
     */
    public function storeSuggestion(User $user, array $suggestion, \DateTimeImmutable $now): SchoolSuggestion
    {
        $province = $suggestion['district']->getParent();
        if (!$province instanceof Location) {
            throw new SchoolListException('Öneri için il ve ilçe seçin.');
        }
        $record = SchoolSuggestion::create($user, $province, $suggestion['district'], $suggestion['name'], $suggestion['type'], $now);
        $this->em->persist($record);

        return $record;
    }

    public function hasSuggestion(User $user): bool
    {
        foreach ($this->suggestions->findForUser($user) as $suggestion) {
            if (SchoolSuggestionStatus::Reddedildi !== $suggestion->getStatus()) {
                return true;
            }
        }

        return false;
    }

    public function latestSuggestion(User $user): ?SchoolSuggestion
    {
        foreach ($this->suggestions->findForUser($user) as $suggestion) {
            if (SchoolSuggestionStatus::Reddedildi !== $suggestion->getStatus()) {
                return $suggestion;
            }
        }

        return null;
    }

    public function studentNeedsSchool(User $user, ?StudentProfile $profile): bool
    {
        if (!$this->catalogOpen()) {
            return false;
        }
        if ($profile instanceof StudentProfile && $profile->getSchoolLocation() instanceof Location) {
            return false;
        }

        return !$this->hasSuggestion($user);
    }

    public function teacherNeedsSchool(User $user, ?TeacherProfessionalProfile $profile): bool
    {
        if ($profile instanceof TeacherProfessionalProfile
            && $profile->getSchoolLocation() instanceof Location
            && null !== $profile->getTeachingKind()) {
            return false;
        }
        if ($profile instanceof TeacherProfessionalProfile && null !== $profile->getTeachingKind() && $this->hasSuggestion($user)) {
            return false;
        }
        if (!$this->catalogOpen() && $profile instanceof TeacherProfessionalProfile && null !== $profile->getTeachingKind()) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $input
     */
    private function string(array $input, string $key): string
    {
        $value = $input[$key] ?? '';

        return \is_string($value) ? trim($value) : '';
    }
}
