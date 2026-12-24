<?php

declare(strict_types=1);

namespace App\Service\ManagedStudent;

use App\Entity\Institution;
use App\Entity\User;

/**
 * Checks every imported row before anything is created (Görev 82 PR C): names, school
 * number format, duplicates in the file and in the institution, and that "sinif + sube"
 * points to exactly one open classroom of the active academic year.
 */
final class StudentImportPlanner
{
    public function __construct(private readonly ManagedStudentAccountManager $students)
    {
    }

    /**
     * @param list<StudentImportRow> $rows
     */
    public function plan(User $actor, Institution $institution, array $rows): StudentImportPlan
    {
        $targets = $this->students->importTargets($actor, $institution);
        $numbers = [];
        foreach ($rows as $row) {
            $n = ManagedStudentAccountManager::normalizeSchoolNumber($row->schoolNumber);
            if (null !== $n) {
                $numbers[] = $n;
            }
        }
        $taken = $this->students->takenSchoolNumbers($institution, array_values(array_unique($numbers)));

        $valid = [];
        $errors = [];
        $seen = [];
        foreach ($rows as $row) {
            $name = trim($row->firstName.' '.$row->lastName);
            $message = null;
            $number = ManagedStudentAccountManager::normalizeSchoolNumber($row->schoolNumber);
            $grade = trim($row->grade);
            $grade = (string) preg_replace('/\D+/', '', $grade);
            if ('' === trim($row->firstName) || '' === trim($row->lastName)) {
                $message = 'Ad ve soyad dolu olmalı.';
            } elseif (null === $number) {
                $message = 'Okul numarası boş ya da geçersiz (yalnız harf, rakam, tire; en çok 20 karakter).';
            } elseif (isset($seen[$number])) {
                $message = \sprintf('Okul numarası dosyada iki kez var (%d. satırla aynı).', $seen[$number]);
            } elseif (isset($taken[$number])) {
                $message = \sprintf('%s numaralı öğrenci kurumda zaten kayıtlı.', $number);
            } elseif ('' === $grade) {
                $message = 'Sınıf boş (1–12 arası bir sayı yaz).';
            } else {
                $key = ManagedStudentAccountManager::targetKey((int) $grade, $row->section);
                if (!\array_key_exists($key, $targets)) {
                    $message = \sprintf('%s. sınıf %s şubesi bu eğitim yılında açık değil.', $grade, '' !== trim($row->section) ? mb_strtoupper(trim($row->section), 'UTF-8') : '(şubesiz)');
                } elseif (null === $targets[$key]) {
                    $message = 'Bu sınıf ve şubeyle birden çok sınıf var; sınıf sayfasından tek tek ekle.';
                }
            }
            if (null !== $number && !isset($seen[$number])) {
                $seen[$number] = $row->row;
            }
            if (null !== $message) {
                $errors[] = new ManagedStudentRowError($row->row, $name, trim($row->schoolNumber), $message);
                continue;
            }
            $classroom = $targets[ManagedStudentAccountManager::targetKey((int) $grade, $row->section)];
            if (null === $classroom) {
                continue;
            }
            $valid[] = [
                'classroom' => $classroom,
                'input' => new ManagedStudentInput(trim($row->firstName), trim($row->lastName), (string) $number, $row->row),
                'grade' => $grade,
                'section' => mb_strtoupper(trim($row->section), 'UTF-8'),
            ];
        }

        return new StudentImportPlan($valid, $errors);
    }
}
