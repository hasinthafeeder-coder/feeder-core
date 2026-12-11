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
        $this->assertCount(44, $banks);

        $first = $banks[0];
        $this->assertIsString($first['bank_code']);
        $this->assertNotSame('', $first['bank_code']);

        $branches = $catalog->listBranchesForBank($first['bank_code']);
        $this->assertIsArray($branches);
        $this->assertNotEmpty($branches);
        $this->assertIsString($branches[0]['branch_code']);

        $resolved = $catalog->resolveSelection($first['bank_code'], $branches[0]['branch_code']);
        $this->assertNotNull($resolved);
        $this->assertSame($first['bank_code'], $resolved['bank_code']);
        $this->assertSame($branches[0]['branch_code'], $resolved['branch_code']);
        $this->assertSame($first['bank_name'], $resolved['bank_name']);
        $this->assertSame($branches[0]['branch_name'], $resolved['branch_name']);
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
