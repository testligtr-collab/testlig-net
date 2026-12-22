<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Entity\Location;
use App\Enum\LocationLevel;
use App\Enum\SchoolStage;
use App\Enum\SchoolType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * A few provinces, districts and schools for school list tests.
 * The real MEB school list is loaded later through the admin upload.
 */
final class SchoolListFixtures
{
    /**
     * @return array<string, Location> keyed by school or place name
     */
    public static function seed(EntityManagerInterface $em): array
    {
        $now = new \DateTimeImmutable();
        $created = [];

        $data = [
            'G78 İstanbul' => [
                'G78 Kadıköy' => [
                    ['G78 Kadıköy Atatürk Ortaokulu', SchoolType::Devlet, [SchoolStage::Ortaokul], 'G78-751234'],
                    ['G78 Bilgi Koleji Kadıköy Kampüsü', SchoolType::Ozel, [SchoolStage::Ilkokul, SchoolStage::Ortaokul], 'G78-982211'],
                    ['G78 Moda Anadolu Lisesi', SchoolType::Devlet, [SchoolStage::Lise], 'G78-752044'],
                ],
                'G78 Üsküdar' => [
                    ['G78 Doğa Koleji Göztepe', SchoolType::Ozel, [SchoolStage::Ilkokul, SchoolStage::Ortaokul, SchoolStage::Lise], 'G78-990017'],
                ],
            ],
            'G78 Ankara' => [
                'G78 Çankaya' => [
                    ['G78 Fenerbahçe İlkokulu', SchoolType::Devlet, [SchoolStage::Ilkokul], 'G78-751908'],
                ],
            ],
        ];

        foreach ($data as $provinceName => $districts) {
            $province = Location::create(LocationLevel::Province, $provinceName, null, $now);
            $em->persist($province);
            $created[$provinceName] = $province;
            foreach ($districts as $districtName => $schools) {
                $district = Location::create(LocationLevel::District, $districtName, $province, $now);
                $em->persist($district);
                $created[$districtName] = $district;
                foreach ($schools as [$name, $type, $stages, $code]) {
                    $school = Location::create(LocationLevel::School, $name, $district, $now);
                    $school->updateSchoolDetails($type, $code, $stages, $now);
                    $em->persist($school);
                    $created[$name] = $school;
                }
            }
        }
        $em->flush();

        return $created;
    }
}
