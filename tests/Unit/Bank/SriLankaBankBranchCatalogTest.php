<?php

namespace Tests\Unit\Bank;

use Feeder\Core\Services\Bank\SriLankaBankBranchCatalog;
use PHPUnit\Framework\TestCase;

class SriLankaBankBranchCatalogTest extends TestCase
{
    public function test_dataset_loads_and_preserves_string_codes(): void
    {
        $catalog = new SriLankaBankBranchCatalog();
        $banks = $catalog->listBanks();

        $this->assertNotEmpty($banks);
        $this->assertCount(66, $banks);

        $branchTotal = 0;
        $bankWithBranches = null;
        $branches = [];

        foreach ($banks as $bank) {
            $this->assertIsString($bank['bank_code']);
            $this->assertNotSame('', $bank['bank_code']);
            $this->assertNotSame('', $bank['bank_name']);

            $bankBranches = $catalog->listBranchesForBank($bank['bank_code']);
            $this->assertIsArray($bankBranches);
            $branchTotal += count($bankBranches);

            if ($bankWithBranches === null && $bankBranches !== []) {
                $bankWithBranches = $bank;
                $branches = $bankBranches;
            }
        }

        $this->assertSame(4119, $branchTotal);
        $this->assertNotNull($bankWithBranches);
        $this->assertIsString($branches[0]['branch_code']);

        $resolved = $catalog->resolveSelection($bankWithBranches['bank_code'], $branches[0]['branch_code']);
        $this->assertNotNull($resolved);
        $this->assertSame($bankWithBranches['bank_code'], $resolved['bank_code']);
        $this->assertSame($branches[0]['branch_code'], $resolved['branch_code']);
        $this->assertSame($bankWithBranches['bank_name'], $resolved['bank_name']);
        $this->assertSame($branches[0]['branch_name'], $resolved['branch_name']);
    }

    public function test_bank_of_ceylon_city_office_keeps_leading_zero_branch_code(): void
    {
        $catalog = new SriLankaBankBranchCatalog();

        $this->assertSame('Bank of Ceylon', $catalog->findBankName('7010'));
        $this->assertTrue($catalog->isValidBranchForBank('7010', '001'));
        $this->assertSame('City Office', $catalog->findBranchName('7010', '001'));
        $this->assertFalse($catalog->isValidBranchForBank('7010', '1'));

        $resolved = $catalog->resolveSelection('7010', '001');
        $this->assertNotNull($resolved);
        $this->assertSame('7010', $resolved['bank_code']);
        $this->assertSame('001', $resolved['branch_code']);
        $this->assertSame('City Office', $resolved['branch_name']);
    }

    public function test_branch_from_another_bank_is_rejected(): void
    {
        $catalog = new SriLankaBankBranchCatalog();
        $banks = $catalog->listBanks();
        $this->assertGreaterThanOrEqual(2, count($banks));

        $bankA = $banks[0]['bank_code'];
        $foreignBranchCode = null;

        foreach ($banks as $bank) {
            if ($bank['bank_code'] === $bankA) {
                continue;
            }

            foreach ($catalog->listBranchesForBank($bank['bank_code']) as $branch) {
                if (! $catalog->isValidBranchForBank($bankA, $branch['branch_code'])) {
                    $foreignBranchCode = $branch['branch_code'];
                    break 2;
                }
            }
        }

        $this->assertNotNull($foreignBranchCode);
        $this->assertNull($catalog->resolveSelection($bankA, $foreignBranchCode));
        $this->assertFalse($catalog->isValidBranchForBank($bankA, $foreignBranchCode));
        $this->assertNull($catalog->resolveSelection($bankA, '___missing_branch___'));
    }
}
