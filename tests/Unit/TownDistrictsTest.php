<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Service\LicenceNormalizer;
use App\Service\TownDistricts;
use PHPUnit\Framework\TestCase;

class TownDistrictsTest extends TestCase
{
    public function testConfirmedTown(): void
    {
        $this->assertSame(['district' => 'HAMBANTOTA', 'confirmed' => true], TownDistricts::lookup('Beliatta'));
        $this->assertSame(['district' => 'GAMPAHA', 'confirmed' => true], TownDistricts::lookup(' NITTAMBUWA. '));
    }

    public function testTownOnlyOneListKnowsIsNotConfirmed(): void
    {
        $this->assertSame(['district' => 'JAFFNA', 'confirmed' => false], TownDistricts::lookup('CHAVAKACHCHERI'));
    }

    public function testUnknownAndDuplicatedNamesAreNotResolved(): void
    {
        $this->assertNull(TownDistricts::lookup('ATLANTIS'));
        $this->assertNull(TownDistricts::lookup('KOTTAWA'));
        $this->assertNull(TownDistricts::lookup(''));
    }

    public function testEveryDistrictResolvesToItselfAndTableUsesOnlyRealDistricts(): void
    {
        foreach (LicenceNormalizer::DISTRICTS as $district) {
            $this->assertSame(['district' => $district, 'confirmed' => true], TownDistricts::lookup($district));
        }

        $data = require TownDistricts::DATA_FILE;
        $this->assertIsArray($data);
        foreach (['confirmed', 'likely'] as $group) {
            $this->assertIsArray($data[$group]);
            $this->assertNotEmpty($data[$group]);
            $this->assertSame([], array_diff(array_unique(array_values($data[$group])), LicenceNormalizer::DISTRICTS));
        }
        $this->assertSame([], array_intersect_key($data['confirmed'], $data['likely']));
    }

    public function testKeyKeepsLettersOnly(): void
    {
        $this->assertSame('ST ANTHONY S', TownDistricts::key("St. Anthony's"));
    }
}
