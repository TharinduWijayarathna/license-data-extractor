<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Service\LicenceTextFacts;
use PHPUnit\Framework\TestCase;

class LicenceTextFactsTest extends TestCase
{
    private const LICENCE = "0881/26/R\t\t\tLCS/VEN/4315/2024\n"
        . "SAMARA COMMUNICATION AND PHONE SHOP\n"
        . "30.09.2026\n"
        . "SALE, OFFER FOR SALE, DEAL IN, INSTALL, MAINTAIN AND REPAIR OF WIRED AND WIRELESS COMMUNICATION APPARATUS "
        . "AND ACCESSORIES EXCLUDING SATELLITE RECEIVERS, GPS VEHICLE TRACKING DEVICES AT UNDER MENTIONED   PREMISES.\n"
        . "NO. 178, ANAGARIKA DHARMAPALA MAWATHA, MATARA.\n"
        . "NO.48, TANGALLE ROAD, BELIATTA.\n"
        . "13.10.2026";

    public function testOverridesModelGuessesWithFactsFromTheText(): void
    {
        $record = LicenceTextFacts::apply([
            'VLNumber' => '0881/26/R',
            'EffectiveDate' => '13/10/2026',
            'Wired' => false,
            'Wireless' => true,
            'Exclusions' => ['SAT', 'GPSVT', 'RCT'],
            'Addresses' => ['NO. 178, ANAGARIKA DHARMAPALA MAWATHA, MATARA.', 'NO.48, TANGALLE ROAD, BELIATTA.'],
            'Districts' => ['MATARA', 'BELIATTA'],
            'DistrictsVerified' => false,
        ], self::LICENCE);

        $this->assertSame('0881/26/R', $record['VLNumber']);
        $this->assertSame('30/09/2026', $record['EffectiveDate']);
        $this->assertTrue($record['Wired']);
        $this->assertTrue($record['Wireless']);
        $this->assertSame(['SAT', 'GPSVT'], $record['Exclusions']);
        // BELIATTA is a town both town lists place in HAMBANTOTA
        $this->assertSame(['MATARA', 'HAMBANTOTA'], $record['Districts']);
        $this->assertTrue($record['DistrictsVerified']);
        $this->assertArrayNotHasKey('DistrictsSource', $record);
    }

    public function testLabelledEffectiveDateWins(): void
    {
        $this->assertSame('05/01/2026', LicenceTextFacts::effectiveDate("ISSUED 01.01.2026\nEFFECTIVE DATE: 5/1/2026"));
    }

    public function testALoneUnlabelledDateIsLeftToTheModel(): void
    {
        $this->assertNull(LicenceTextFacts::effectiveDate("LCS/VEN/4315/2024\n13.10.2026"));
        $this->assertNull(LicenceTextFacts::effectiveDate('no dates here'));
    }

    public function testFileNumbersAreNotMistakenForDates(): void
    {
        $this->assertNull(LicenceTextFacts::effectiveDate("0881/26/R LCS/VEN/4315/2024\n0882/26/R LCS/VEN/12/2024"));
    }

    public function testExclusionCodesFromWording(): void
    {
        $this->assertSame(
            ['CP', 'SAT', 'GPSVT', 'RCT'],
            LicenceTextFacts::exclusions('CELLULAR PHONES, SATELLITE RECEIVERS, GPS VEHICLE TRACKING DEVICES AND REMOTE CONTROL TOYS')
        );
        $this->assertSame([], LicenceTextFacts::exclusions(''));
    }

    public function testWirelessOnlyLicenceWithoutExclusions(): void
    {
        $record = LicenceTextFacts::apply(
            ['Wired' => true, 'Exclusions' => ['CP']],
            "SALE OF WIRELESS COMMUNICATION APPARATUS AT UNDER MENTIONED PREMISES.\nNO. 1, MAIN STREET, KANDY."
        );

        $this->assertFalse($record['Wired']);
        $this->assertTrue($record['Wireless']);
        $this->assertSame([], $record['Exclusions']);
    }

    public function testClauseWrappedOverSeveralLinesAsInPdfs(): void
    {
        $text = "0888/26/R LCS/VEN/3374/2019\nMETRIX SALES (PRIVATE) LIMITED\n02.10.2026\n"
            . "IMPORT, SALE, OFFER FOR SALE, DEAL IN, INSTALL, MAINTAIN AND REPAIR OF WIRED AND\n"
            . "WIRELESS COMMUNICATION APPARATUS AND ACCESSORIES EXCLUDING CELLULAR PHONES, SATELLITE\n"
            . "RECEIVERS, GPS VEHICLE TRACKING DEVICES AT UNDER MENTIONED PREMISES.\n"
            . "NO. 5/1A, SAMAGI MAWATHA, DEPANAMA, PANNIPITIYA.\n20.10.2026";

        $record = LicenceTextFacts::apply(
            ['Wired' => false, 'Wireless' => false, 'Exclusions' => [], 'Addresses' => ['NO. 5/1A, SAMAGI MAWATHA, DEPANAMA, PANNIPITIYA.']],
            $text
        );

        $this->assertTrue($record['Wired']);
        $this->assertTrue($record['Wireless']);
        $this->assertSame(['CP', 'SAT', 'GPSVT'], $record['Exclusions']);
        $this->assertSame(['NO. 5/1A, SAMAGI MAWATHA, DEPANAMA, PANNIPITIYA.'], LicenceTextFacts::addresses($text));
        $this->assertSame(['COLOMBO'], $record['Districts']);
    }

    public function testTextWithoutActivitiesClauseKeepsModelAnswers(): void
    {
        $record = LicenceTextFacts::apply(['Wired' => true, 'Exclusions' => ['CP']], 'SOMETHING ELSE ENTIRELY');

        $this->assertTrue($record['Wired']);
        $this->assertSame(['CP'], $record['Exclusions']);
    }

    public function testDistrictsComeFromTheLastAddressPartOnly(): void
    {
        $this->assertSame(
            ['districts' => ['MATARA', 'NUWARA ELIYA'], 'confirmed' => true],
            LicenceTextFacts::districtsOf(['NO. 1, GALLE ROAD, MATARA.', '2. HILL STREET, Nuwara Eliya District'])
        );
        // "COLOMBO ROAD" must not be read as the COLOMBO district: HORANA is in KALUTARA
        $this->assertSame(
            ['districts' => ['KALUTARA'], 'confirmed' => true],
            LicenceTextFacts::districtsOf(['NO. 99, COLOMBO ROAD, POKUNUWITA, HORANA.'])
        );
        $this->assertNull(LicenceTextFacts::districtsOf([]));
    }

    public function testTownsResolveThroughTheTownLists(): void
    {
        $this->assertSame(
            ['districts' => ['COLOMBO', 'COLOMBO', 'COLOMBO'], 'confirmed' => true],
            LicenceTextFacts::districtsOf([
                'NO.42, NARAHENPITA ROAD, PANNIPITIYA.', 'NO.06, DEHIWALA ROAD, BORALESGAMUWA.', 'HOKANDARA, ATHURUGIRIYA.',
            ])
        );
        // Only one list knows RAJAGIRIYA: used, but not confirmed
        $this->assertSame(
            ['districts' => ['COLOMBO', 'COLOMBO'], 'confirmed' => false],
            LicenceTextFacts::districtsOf(['NO.140/21, GEMUNU MAWATHA, NUGEGODA.', 'NO. 171/29, KOSWATTA ROAD, NAWALA, RAJAGIRIYA'])
        );
    }

    public function testUnknownOrDuplicatedTownsAreNotResolved(): void
    {
        $this->assertNull(LicenceTextFacts::districtsOf(['NO. 1, MAIN STREET, KANDY.', 'NO. 2, HIGH STREET, ATLANTIS.']));
        // Sri Lanka Post lists a Kottawa in both COLOMBO and GALLE
        $this->assertNull(LicenceTextFacts::districtsOf(['NO. 1180/5, MALABE ROAD, KOTTAWA.']));
    }

    public function testResolvedDistrictsAreMarkedVerified(): void
    {
        $record = LicenceTextFacts::apply(
            ['Addresses' => ['NO. 1, MAIN STREET, KANDY.'], 'Districts' => ['MATALE'], 'DistrictsVerified' => false],
            ''
        );

        $this->assertSame(['KANDY'], $record['Districts']);
        $this->assertTrue($record['DistrictsVerified']);
    }

    public function testDistrictFromOneTownListIsMarkedForChecking(): void
    {
        $record = LicenceTextFacts::apply(
            ['Addresses' => ['NO. 05, KANDY ROAD, CHAVAKACHCHERI.'], 'Districts' => ['KANDY'], 'DistrictsVerified' => false],
            ''
        );

        $this->assertSame(['JAFFNA'], $record['Districts']);
        $this->assertFalse($record['DistrictsVerified']);
        $this->assertSame('towns', $record['DistrictsSource']);
    }

    public function testColomboPostalZonesResolveToColombo(): void
    {
        $this->assertSame(
            ['districts' => ['COLOMBO', 'COLOMBO', 'COLOMBO'], 'confirmed' => true],
            LicenceTextFacts::districtsOf(['P61 B OLCOTT MAWATHA, COLOMBO 11.', 'NO. 250/21, LIBERTY PLAZA, COLOMBO-03.', 'NO. 96, MODARA, COLOMBO-15'])
        );
    }

    public function testSplitsADocumentIntoOneSectionPerLicence(): void
    {
        $text = "DEPARTMENT LETTERHEAD\n0881/26/R LCS/VEN/1/2024\nA\n0882 / 26 / N LCS/VEN/2/2024\nB\n\n1003/26/A\nC";

        $this->assertSame(
            ["DEPARTMENT LETTERHEAD\n0881/26/R LCS/VEN/1/2024\nA", "0882 / 26 / N LCS/VEN/2/2024\nB\n", "1003/26/A\nC"],
            LicenceTextFacts::sections($text)
        );
        $this->assertSame(['NO NUMBERS'], LicenceTextFacts::sections('NO NUMBERS'));
    }

    public function testReadsPrintedAddressesAcrossLines(): void
    {
        $text = "0888/26/R LCS/VEN/3374/2019\nMETRIX\n02.10.2026\n"
            . "SALE OF WIRED COMMUNICATION APPARATUS AT UNDER MENTIONED PREMISES.\n"
            . "NO. 5/1A, SAMAGI MAWATHA,  DEPANAMA, PANNIPITIYA.\n"
            . "NO. 1180/5, KOTTAWA\r\n\nMALABE RD, PANNIPITIYA.\n"
            . "NO. 171/29, KOSWATTA ROAD,\nNAWALA, RAJAGIRIYA\n"
            . "20.10.2026\nSIGNED";

        $this->assertSame(
            [
                'NO. 5/1A, SAMAGI MAWATHA, DEPANAMA, PANNIPITIYA.',
                'NO. 1180/5, KOTTAWA MALABE RD, PANNIPITIYA.',
                'NO. 171/29, KOSWATTA ROAD, NAWALA, RAJAGIRIYA',
            ],
            LicenceTextFacts::addresses($text)
        );
        $this->assertSame([], LicenceTextFacts::addresses('NO ACTIVITIES CLAUSE'));
    }

    public function testSnapsSlipsToThePrintedAddress(): void
    {
        $printed = ['NO.335/2102, LOTUS GARDEN APARTMENT, HOKANDARA, ATHURUGIRIYA.', 'NO. 1, MAIN STREET, KANDY.'];

        $this->assertSame(
            $printed,
            LicenceTextFacts::snapAddresses(['NO.335/2102, LOTUS GARDEN APARTMENT, HOKANDARA, ATHURUGIRYA.', '1. NO. 1, MAIN STREET, KANDY.'], $printed)
        );
    }

    public function testUsesThePrintedListWhenTheModelMissedAnAddress(): void
    {
        $printed = ['NO. P58, BODHIRAJA MAWATHA, COLOMBO 11.', 'NO. P56, BODHIRAJA MAWATHA, COLOMBO 11.'];

        $this->assertSame($printed, LicenceTextFacts::snapAddresses(['NO. P58, BODHIRAJA MAWATHA, COLOMBO 11.'], $printed));
        // A printed line that is not a known place (a note): keep the model's
        $this->assertSame(
            ['NO.42, NARAHENPITA ROAD, NAWALA, RAJAGIRIYA.'],
            LicenceTextFacts::snapAddresses(['NO.42, NARAHENPITA ROAD, NAWALA, RAJAGIRIYA.'], ['NO.42, NARAHENPITA ROAD, NAWALA, RAJAGIRIYA.', 'OUTLETS ARE ATTACHED HEREWITH.'])
        );
    }

    public function testWarnsWhenTheAddressCountDoesNotMatchThePrintedList(): void
    {
        $text = "SALE OF WIRED COMMUNICATION APPARATUS AT UNDER MENTIONED PREMISES.\n"
            . "NO. 1, MAIN STREET, KANDY.\nNO. 2, LAKE ROAD, KOTTAWA.\n20.10.2026";
        $record = LicenceTextFacts::apply(['Addresses' => ['NO. 1, MAIN STREET, KANDY.']], $text);

        // KOTTAWA is in two districts, so the printed list is not used; the gap is flagged instead
        $this->assertSame(['NO. 1, MAIN STREET, KANDY.'], $record['Addresses']);
        $this->assertSame(['The licence seems to list 2 premises but 1 address(es) were read; check the addresses'], $record['Warnings']);
    }

    public function testKeepsModelAddressesWhenThePrintedOnesDoNotLineUp(): void
    {
        $model = ['NO. 1, MAIN STREET, KANDY.', 'NO. 2, HIGH STREET, GALLE.'];

        // Different count: the text split differently
        $this->assertSame($model, LicenceTextFacts::snapAddresses($model, ['NO. 1, MAIN STREET, KANDY. NO. 2, HIGH STREET, GALLE.']));
        // Same count but a different address: not a slip
        $this->assertSame($model, LicenceTextFacts::snapAddresses($model, ['NO. 1, MAIN STREET, KANDY.', 'TEMPLE ROAD, MATARA.']));
        $this->assertSame($model, LicenceTextFacts::snapAddresses($model, []));
    }

    public function testWarnsWhenPremisesAreListedInAnAttachment(): void
    {
        $text = "SALE OF WIRED COMMUNICATION APPARATUS AT UNDER MENTIONED PREMISES.\n"
            . "NO.42, NARAHENPITA ROAD, NAWALA, RAJAGIRIYA.\nOUTLETS ARE ATTACHED HEREWITH.\n20.10.2026";
        $record = LicenceTextFacts::apply(['Addresses' => ['NO.42, NARAHENPITA ROAD, NAWALA, RAJAGIRIYA.']], $text);

        // The note line is not an address, so the model's single address is kept
        $this->assertSame(['NO.42, NARAHENPITA ROAD, NAWALA, RAJAGIRIYA.'], $record['Addresses']);
        $this->assertSame(['The licence says more premises are listed in an attachment; add them by hand'], $record['Warnings']);
        $this->assertArrayNotHasKey('Warnings', LicenceTextFacts::apply([], self::LICENCE));
    }

    public function testDropsNumberingTheDocumentDoesNotPrint(): void
    {
        $text = "NO.P 72, OLCOTT MAWATHA, COLOMBO 11.\n1. NO. 5, MAIN STREET,\nKANDY.";

        $this->assertSame(
            ['NO.P 72, OLCOTT MAWATHA, COLOMBO 11.', '1. NO. 5, MAIN STREET, KANDY.', 7],
            LicenceTextFacts::dropAddedNumbering(['1. NO.P 72, OLCOTT MAWATHA, COLOMBO 11.', '1. NO. 5, MAIN STREET, KANDY.', 7], $text)
        );
    }
}
