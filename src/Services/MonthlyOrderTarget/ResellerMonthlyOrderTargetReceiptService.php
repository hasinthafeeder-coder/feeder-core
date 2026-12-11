<?php

namespace Feeder\Core\Services\MonthlyOrderTarget;

use Feeder\Core\Enums\ApplicationType;
use Feeder\Core\Enums\CompanyStatus;
use Feeder\Core\Enums\FileCategory;
use Feeder\Core\Enums\ResellerMonthlyOrderTargetObligationStatus;
use Feeder\Core\Enums\ResellerMonthlyOrderTargetReceiptStatus;
use Feeder\Core\Models\Company;
use Feeder\Core\Models\File;
use Feeder\Core\Models\ResellerMonthlyOrderTargetObligation;
use Feeder\Core\Models\ResellerMonthlyOrderTargetReceipt;
use Feeder\Core\Models\User;
use Feeder\Core\Services\FileService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Fine-payment receipt upload and admin review for monthly order-target obligations.
 *
 * Uploading a receipt never reactivates the account. Approval marks the fine paid
 * and reactivates only when the suspension is attributable to this feature and no
 * other open monthly-target fine remains.
 */
class ResellerMonthlyOrderTargetReceiptService
{
    public const PERMISSION_REVIEW = 'resellers.monthly_target_fine.review';

    public const MAX_KILOBYTES = 10240;

    /**
     * @var list<string>
     */
    public const ALLOWED_MIMES = [
        'application/pdf',
        'image/jpeg',
    ];

    /**
     * @var list<string>
     */
    public const ALLOWED_EXTENSIONS = [
        'pdf',
        'jpg',
        'jpeg',
    ];

    public function __construct(
        private readonly FileService $files,
        private readonly ResellerMonthlyOrderTargetSuspensionService $suspensions,
    ) {}

    public function submitReceipt(
        ResellerMonthlyOrderTargetObligation $obligation,
        User $actor,
        UploadedFile $file,
    ): ResellerMonthlyOrderTargetReceipt {
        $this->assertActorOwnsObligation($actor, $obligation);
        $this->assertObligationAcceptsReceipt($obligation);
        $this->assertValidReceiptFile($file);

        $uploaded = $this->uploadReceipt($obligation, $actor, $file);

        return DB::transaction(function () use ($obligation, $actor, $file, $uploaded) {
            $obligation = ResellerMonthlyOrderTargetObligation::query()
                ->lockForUpdate()
                ->findOrFail($obligation->id);

            $this->assertObligationAcceptsReceipt($obligation);

            $previous = ResellerMonthlyOrderTargetReceipt::query()
                ->where('obligation_id', $obligation->id)
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (
                $previous !== null
                && $previous->review_status === ResellerMonthlyOrderTargetReceiptStatus::PENDING_REVIEW
            ) {
                throw ValidationException::withMessages([
                    'receipt' => 'A receipt is already pending review for this monthly fine.',
                ]);
            }

            if (
                $previous !== null
                && $previous->review_status === ResellerMonthlyOrderTargetReceiptStatus::APPROVED
            ) {
                throw ValidationException::withMessages([
                    'receipt' => 'This monthly fine already has an approved receipt.',
                ]);
            }

            $replacesId = null;
            if (
                $previous !== null
                && $previous->review_status === ResellerMonthlyOrderTargetReceiptStatus::REJECTED
            ) {
                $replacesId = $previous->id;
            }

            return ResellerMonthlyOrderTargetReceipt::query()->create([
                'obligation_id' => $obligation->id,
                'file_uuid' => $uploaded['uuid'],
                'original_name' => $uploaded['original_name'] ?? $file->getClientOriginalName(),
                'review_status' => ResellerMonthlyOrderTargetReceiptStatus::PENDING_REVIEW->value,
                'submitted_by' => $actor->id,
                'submitted_at' => now(),
                'replaces_receipt_id' => $replacesId,
            ]);
        });
    }

    public function approveReceipt(
        ResellerMonthlyOrderTargetReceipt $receipt,
        User $reviewer,
    ): ResellerMonthlyOrderTargetReceipt {
        $this->assertCanReview($reviewer);

        return DB::transaction(function () use ($receipt, $reviewer) {
            $receipt = ResellerMonthlyOrderTargetReceipt::query()
                ->lockForUpdate()
                ->findOrFail($receipt->id);

            if ($receipt->review_status !== ResellerMonthlyOrderTargetReceiptStatus::PENDING_REVIEW) {
                throw ValidationException::withMessages([
                    'receipt' => 'Only pending receipts can be approved.',
                ]);
            }

            $obligation = ResellerMonthlyOrderTargetObligation::query()
                ->lockForUpdate()
                ->findOrFail($receipt->obligation_id);

            $receipt->update([
                'review_status' => ResellerMonthlyOrderTargetReceiptStatus::APPROVED->value,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'rejection_remark' => null,
            ]);

            $obligation->update([
                'status' => ResellerMonthlyOrderTargetObligationStatus::PAID->value,
                'paid_at' => now(),
                'paid_by' => $reviewer->id,
                'suspension_applied' => false,
            ]);

            $this->suspensions->reactivateAfterReceiptApproval($obligation->fresh(), $reviewer);

            return $receipt->fresh();
        });
    }

    public function rejectReceipt(
        ResellerMonthlyOrderTargetReceipt $receipt,
        User $reviewer,
        string $remark,
    ): ResellerMonthlyOrderTargetReceipt {
        $this->assertCanReview($reviewer);

        $remark = trim($remark);
        if ($remark === '') {
            throw ValidationException::withMessages([
                'rejection_remark' => 'A rejection remark is required.',
            ]);
        }

        return DB::transaction(function () use ($receipt, $reviewer, $remark) {
            $receipt = ResellerMonthlyOrderTargetReceipt::query()
                ->lockForUpdate()
                ->findOrFail($receipt->id);

            if ($receipt->review_status !== ResellerMonthlyOrderTargetReceiptStatus::PENDING_REVIEW) {
                throw ValidationException::withMessages([
                    'receipt' => 'Only pending receipts can be rejected.',
                ]);
            }

            $receipt->update([
                'review_status' => ResellerMonthlyOrderTargetReceiptStatus::REJECTED->value,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now(),
                'rejection_remark' => $remark,
            ]);

            // Account remains suspended; fine remains MISSED.
            return $receipt->fresh();
        });
    }

    public function authorizeFileAccess(User $actor, string $fileUuid): void
    {
        $fileUuid = strtoupper(trim($fileUuid));

        if ($fileUuid === '') {
            abort(404);
        }

        $receipt = ResellerMonthlyOrderTargetReceipt::query()
            ->where('file_uuid', $fileUuid)
            ->first();

        $file = File::query()->where('uuid', $fileUuid)->first();
        $isMonthlyReceipt = $receipt !== null
            || ($file !== null && (string) $file->category === FileCategory::MONTHLY_TARGET_FINE_RECEIPT->value);

        if (! $isMonthlyReceipt) {
            return;
        }

        if ($this->actorCanReview($actor)) {
            return;
        }

        if ($receipt === null) {
            abort(403);
        }

        $receipt->loadMissing('obligation');
        $obligation = $receipt->obligation;

        if ($obligation === null || (int) $actor->company_id !== (int) $obligation->reseller_company_id) {
            abort(403);
        }
    }

    public function openFineForCompany(Company $company): ?ResellerMonthlyOrderTargetObligation
    {
        return ResellerMonthlyOrderTargetObligation::query()
            ->with(['market', 'currency', 'latestReceipt'])
            ->where('reseller_company_id', $company->id)
            ->where('status', ResellerMonthlyOrderTargetObligationStatus::MISSED->value)
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * @return list<ResellerMonthlyOrderTargetObligation>
     */
    public function obligationsForCompany(Company $company): array
    {
        return ResellerMonthlyOrderTargetObligation::query()
            ->with(['market', 'currency', 'latestReceipt', 'receipts'])
            ->where('reseller_company_id', $company->id)
            ->orderByDesc('period_year')
            ->orderByDesc('period_month')
            ->orderByDesc('id')
            ->get()
            ->all();
    }

    private function assertActorOwnsObligation(User $actor, ResellerMonthlyOrderTargetObligation $obligation): void
    {
        if ((int) $actor->company_id !== (int) $obligation->reseller_company_id) {
            throw ValidationException::withMessages([
                'obligation' => 'You are not authorized to upload a receipt for this fine.',
            ]);
        }

        $company = Company::query()->find($actor->company_id);

        if ($company === null || $company->status !== CompanyStatus::SUSPENDED) {
            throw ValidationException::withMessages([
                'company' => 'Receipt upload is only available while the company is suspended for a monthly fine.',
            ]);
        }
    }

    private function assertObligationAcceptsReceipt(ResellerMonthlyOrderTargetObligation $obligation): void
    {
        if ($obligation->status !== ResellerMonthlyOrderTargetObligationStatus::MISSED) {
            throw ValidationException::withMessages([
                'obligation' => 'Receipts can only be submitted for unpaid monthly target fines.',
            ]);
        }
    }

    private function assertValidReceiptFile(UploadedFile $file): void
    {
        $mime = (string) $file->getMimeType();
        $extension = strtolower((string) $file->getClientOriginalExtension());

        $mimeOk = in_array($mime, self::ALLOWED_MIMES, true);
        $extensionOk = in_array($extension, self::ALLOWED_EXTENSIONS, true);

        if (! $mimeOk && ! $extensionOk) {
            throw ValidationException::withMessages([
                'receipt' => 'Receipt must be a PDF, JPG, or JPEG file.',
            ]);
        }

        if ($file->getSize() > self::MAX_KILOBYTES * 1024) {
            throw ValidationException::withMessages([
                'receipt' => 'Maximum receipt size is 10MB.',
            ]);
        }
    }

    /**
     * @return array{uuid: string, original_name?: string}
     */
    private function uploadReceipt(
        ResellerMonthlyOrderTargetObligation $obligation,
        User $actor,
        UploadedFile $file,
    ): array {
        try {
            $response = $this->files->upload(
                $file,
                ApplicationType::RESELLER->value,
                'MONTHLY_ORDER_TARGET_OBLIGATION',
                $obligation->uuid,
                FileCategory::MONTHLY_TARGET_FINE_RECEIPT->value,
                $actor->uuid,
                [
                    'obligation_uuid' => $obligation->uuid,
                    'period' => $obligation->periodLabel(),
                ],
            );
        } catch (Throwable $exception) {
            report($exception);

            throw ValidationException::withMessages([
                'receipt' => 'The receipt could not be stored. Please try again.',
            ]);
        }

        $uuid = strtoupper((string) ($response['uuid'] ?? $response['data']['uuid'] ?? ''));

        if ($uuid === '') {
            throw ValidationException::withMessages([
                'receipt' => 'The receipt upload did not return a file identifier.',
            ]);
        }

        return [
            'uuid' => $uuid,
            'original_name' => $response['original_name'] ?? $response['data']['original_name'] ?? null,
        ];
    }

    private function assertCanReview(User $reviewer): void
    {
        if (! $this->actorCanReview($reviewer)) {
            throw ValidationException::withMessages([
                'receipt' => 'You are not authorized to review monthly target fine receipts.',
            ]);
        }
    }

    private function actorCanReview(User $actor): bool
    {
        return method_exists($actor, 'hasPermission')
            && $actor->hasPermission(self::PERMISSION_REVIEW);
    }
}
