<?php

namespace App\Services\Approvals;

use App\Models\ApprovalRequest;
use App\Models\User;
use App\Services\Payments\RefundService;
use App\Services\Payments\SettlementService;
use App\Services\Payments\WalletAdjustmentService;
use App\Services\Security\AuditLogger;
use App\Support\ApiError;
use Illuminate\Database\Eloquent\Model;
use Throwable;

/**
 * Maker-checker. A maker submits a sensitive action; a DIFFERENT admin holding the approve permission
 * executes it. The payload is frozen at submission so the checker approves exactly what they see.
 */
class ApprovalService
{
    /** action => [permission needed to approve, executor] */
    private function registry(): array
    {
        return [
            'wallet_adjustment' => ['wallet.adjust.approve', fn (array $p, User $c, ApprovalRequest $r) => app(WalletAdjustmentService::class)->execute($p, $c, $r)],
            'balance_hold' => ['wallet.adjust.approve', fn (array $p, User $c, ApprovalRequest $r) => app(WalletAdjustmentService::class)->executeHold($p, $c, $r)],
            'settlement' => ['settlements.approve', fn (array $p, User $c, ApprovalRequest $r) => app(SettlementService::class)->approve($p['settlement_id'], $c)],
            'refund' => ['refunds.approve', fn (array $p, User $c, ApprovalRequest $r) => app(RefundService::class)->approveAndProcess($p['refund_id'], $c)],
        ];
    }

    public function submit(string $action, array $payload, string $reason, User $maker, ?Model $subject = null): ApprovalRequest
    {
        if (! isset($this->registry()[$action])) {
            throw new \InvalidArgumentException("Unknown approval action {$action}");
        }
        $req = ApprovalRequest::create([
            'action' => $action,
            'payload' => $payload,
            'reason' => $reason,
            'maker_id' => $maker->id,
            'subject_type' => $subject ? $subject::class : null,
            'subject_id' => $subject?->getKey(),
        ]);
        app(AuditLogger::class)->log('approval.submitted', $req, null, $payload, $reason, $maker);

        // When maker-checker is switched off for this action the maker's submission executes directly.
        if (! config('mbnpay.maker_checker.'.$action, true)) {
            return $this->decide($req, $maker, true, 'auto (maker-checker disabled)', bypassSegregation: true);
        }
        return $req;
    }

    public function decide(ApprovalRequest $req, User $checker, bool $approve, ?string $remarks = null, bool $bypassSegregation = false): ApprovalRequest
    {
        [$permission, $executor] = $this->registry()[$req->action];

        if ($req->status !== 'pending') {
            throw ApiError::make('ALREADY_DECIDED', 'This request has already been '.$req->status.'.', 409);
        }
        if (! $bypassSegregation && $req->maker_id === $checker->id) {
            throw ApiError::make('MAKER_CANNOT_APPROVE', 'The person who initiated a request cannot approve it.', 403);
        }
        if (! $checker->hasPermission($permission)) {
            throw ApiError::make('FORBIDDEN', 'You are not allowed to approve this request.', 403);
        }

        $req->checker_id = $checker->id;
        $req->checker_remarks = $remarks;
        $req->decided_at = now();

        if (! $approve) {
            $req->status = 'rejected';
            $req->save();
            $this->onReject($req);
            app(AuditLogger::class)->log('approval.rejected', $req, null, null, $remarks, $checker);
            return $req;
        }

        $req->status = 'approved';
        $req->save();
        try {
            $executor($req->payload, $checker, $req);
            $req->status = 'executed';
        } catch (Throwable $e) {
            $req->status = 'failed';
            $req->error = $e->getMessage();
        }
        $req->save();
        app(AuditLogger::class)->log('approval.'.$req->status, $req, null, $req->payload, $remarks, $checker);
        return $req;
    }

    private function onReject(ApprovalRequest $req): void
    {
        match ($req->action) {
            'settlement' => app(SettlementService::class)->reject($req->payload['settlement_id'], $req->checker_remarks),
            'refund' => app(RefundService::class)->reject($req->payload['refund_id'], $req->checker_remarks),
            default => null,
        };
    }
}
