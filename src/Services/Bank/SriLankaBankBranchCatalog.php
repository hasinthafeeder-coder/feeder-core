<?php

namespace Feeder\Core\Services\Bank;

use RuntimeException;

/**
 * Read-only Sri Lankan bank/branch catalog backed by the static JSON dataset.
 * Codes are treated as strings exactly as published (including leading zeros).
 */
class SriLankaBankBranchCatalog
{
    private const DATASET_RELATIVE_PATH = 'resources/data/sri_lanka_bank_branch_codes.json';

    /** @var array<string, array{bank_code: string, bank_name: string, branches: array<string, array{branch_code: string, branch_name: string}>}>|null */
    private ?array $banksByCode = null;

    /**
     * @return list<array{bank_code: string, bank_name: string}>
     */
    public function listBanks(): array
    {
        $banks = [];

        foreach ($this->banksByCode() as $bank) {
            $banks[] = [
                'bank_code' => $bank['bank_code'],
                'bank_name' => $bank['bank_name'],
            ];
        }

        usort(
            $banks,
            static fn (array $left, array $right): int => strcasecmp($left['bank_name'], $right['bank_name'])
        );

        return $banks;
    }

    /**
     * @return list<array{branch_code: string, branch_name: string}>|null
     */
    public function listBranchesForBank(string $bankCode): ?array
    {
        $bank = $this->banksByCode()[$bankCode] ?? null;

        if ($bank === null) {
            return null;
        }

        $branches = array_values($bank['branches']);

        usort(
            $branches,
            static fn (array $left, array $right): int => strcasecmp($left['branch_name'], $right['branch_name'])
        );

        return $branches;
    }

    public function findBankName(string $bankCode): ?string
    {
        return $this->banksByCode()[$bankCode]['bank_name'] ?? null;
    }

    public function findBranchName(string $bankCode, string $branchCode): ?string
    {
        return $this->banksByCode()[$bankCode]['branches'][$branchCode]['branch_name'] ?? null;
    }

    public function isValidBankCode(string $bankCode): bool
    {
        return isset($this->banksByCode()[$bankCode]);
    }

    public function isValidBranchForBank(string $bankCode, string $branchCode): bool
    {
        return isset($this->banksByCode()[$bankCode]['branches'][$branchCode]);
    }

    /**
     * Resolve authoritative names for a bank/branch pair.
     *
     * @return array{bank_code: string, bank_name: string, branch_code: string, branch_name: string}|null
     */
    public function resolveSelection(string $bankCode, string $branchCode): ?array
    {
        $bank = $this->banksByCode()[$bankCode] ?? null;

        if ($bank === null) {
            return null;
        }

        $branch = $bank['branches'][$branchCode] ?? null;

        if ($branch === null) {
            return null;
        }

        return [
            'bank_code' => $bank['bank_code'],
            'bank_name' => $bank['bank_name'],
            'branch_code' => $branch['branch_code'],
            'branch_name' => $branch['branch_name'],
        ];
    }

    /**
     * @return array<string, array{bank_code: string, bank_name: string, branches: array<string, array{branch_code: string, branch_name: string}>}>
     */
    private function banksByCode(): array
    {
        if ($this->banksByCode !== null) {
            return $this->banksByCode;
        }

        $path = $this->datasetPath();

        if (! is_file($path)) {
            throw new RuntimeException('Sri Lankan bank/branch dataset is missing.');
        }

        $decoded = json_decode((string) file_get_contents($path), true);
        $institutions = null;

        if (is_array($decoded)) {
            if (isset($decoded['institutions']) && is_array($decoded['institutions'])) {
                $institutions = $decoded['institutions'];
            } elseif (isset($decoded['banks']) && is_array($decoded['banks'])) {
                $institutions = $decoded['banks'];
            }
        }

        if (! is_array($institutions)) {
            throw new RuntimeException('Sri Lankan bank/branch dataset is invalid.');
        }

        $indexed = [];

        foreach ($institutions as $bank) {
            if (! is_array($bank)) {
                continue;
            }

            $bankCode = isset($bank['bank_code']) ? (string) $bank['bank_code'] : '';
            $bankName = isset($bank['bank_name']) ? trim((string) $bank['bank_name']) : '';

            if ($bankCode === '' || $bankName === '') {
                continue;
            }

            $branches = [];

            foreach (($bank['branches'] ?? []) as $branch) {
                if (! is_array($branch)) {
                    continue;
                }

                $branchCode = isset($branch['branch_code']) ? (string) $branch['branch_code'] : '';
                $branchName = isset($branch['branch_name']) ? trim((string) $branch['branch_name']) : '';

                if ($branchCode === '' || $branchName === '') {
                    continue;
                }

                $branches[$branchCode] = [
                    'branch_code' => $branchCode,
                    'branch_name' => $branchName,
                ];
            }

            $indexed[$bankCode] = [
                'bank_code' => $bankCode,
                'bank_name' => $bankName,
                'branches' => $branches,
            ];
        }

        return $this->banksByCode = $indexed;
    }

    private function datasetPath(): string
    {
        // src/Services/Bank -> package root (feeder-core / vendor/feeder/core)
        return dirname(__DIR__, 3).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, self::DATASET_RELATIVE_PATH);
    }
}
