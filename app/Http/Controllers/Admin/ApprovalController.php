<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ApprovalRequest;
use App\Services\Approvals\ApprovalService;
use Illuminate\Http\Request;

class ApprovalController extends Controller
{
    public function index(Request $request)
    {
        $q = ApprovalRequest::with('maker:id,name', 'checker:id,name')->orderByDesc('id');
        $q->where('status', $request->input('status', 'pending'));
        if ($request->filled('action')) {
            $q->where('action', $request->action);
        }
        return $this->paged($q, $request);
    }

    public function decide(Request $request, ApprovalRequest $approval, ApprovalService $service)
    {
        $data = $request->validate(['decision' => 'required|in:approve,reject', 'remarks' => 'nullable|required_if:decision,reject|string|max:500']);
        $result = $service->decide($approval, $request->user(), $data['decision'] === 'approve', $data['remarks'] ?? null);
        return $this->ok($result->load('maker:id,name', 'checker:id,name'), $result->status === 'failed' ? 'Approved but execution failed: '.$result->error : 'Done');
    }
}
