<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\KycDocument;
use App\Models\User;
use App\Services\Security\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class KycController extends Controller
{
    public function queue(Request $request)
    {
        $q = User::whereIn('type', ['merchant', 'partner'])
            ->whereIn('kyc_status', (array) $request->input('kyc_status', ['submitted', 'pending']))
            ->withCount('kycDocuments')->with('parent:id,name')->orderBy('updated_at');
        return $this->paged($q, $request);
    }

    public function documents(User $user)
    {
        return $this->ok($user->kycDocuments()->with('reviewer:id,name')->get());
    }

    public function download(KycDocument $document, AuditLogger $audit)
    {
        $audit->log('kyc.document.viewed', $document);
        return Storage::disk('local')->download($document->file_path);
    }

    public function reviewDocument(Request $request, KycDocument $document, AuditLogger $audit)
    {
        $data = $request->validate(['status' => 'required|in:approved,rejected', 'remarks' => 'nullable|string|max:500']);
        $document->update($data + ['reviewed_by' => $request->user()->id, 'reviewed_at' => now()]);
        $audit->log('kyc.document.'.$data['status'], $document, null, $data);
        return $this->ok($document);
    }

    /** Final KYC decision for the account. */
    public function decide(Request $request, User $user, AuditLogger $audit)
    {
        $data = $request->validate(['kyc_status' => 'required|in:approved,rejected,pending', 'reason' => 'required|string|min:3']);
        if ($data['kyc_status'] === 'approved' && $user->kycDocuments()->where('status', '!=', 'approved')->exists()) {
            return response()->json(['status' => 'failed', 'error_code' => 'DOCUMENTS_PENDING', 'message' => 'All KYC documents must be approved first.'], 422);
        }
        $audit->changeUserField($user, 'kyc_status', $data['kyc_status'], $data['reason']);
        return $this->ok($user->fresh());
    }
}
