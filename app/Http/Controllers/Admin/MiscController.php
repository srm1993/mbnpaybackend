<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\AuditLog;
use App\Models\BankAccount;
use App\Models\PlatformSetting;
use App\Models\SupportTicket;
use App\Models\WebhookDelivery;
use App\Services\Security\AuditLogger;
use Illuminate\Http\Request;

/** Audit log, bank accounts, support desk, announcements, platform settings, webhook logs. */
class MiscController extends Controller
{
    public function audit(Request $request)
    {
        $q = AuditLog::with('actor:id,name,type')->orderByDesc('id');
        if ($request->filled('action')) {
            $q->where('action', 'like', $request->action.'%');
        }
        if ($request->filled('actor_id')) {
            $q->where('actor_id', $request->actor_id);
        }
        return $this->paged($q, $request);
    }

    public function banks(Request $request)
    {
        $q = BankAccount::with('user:id,name,user_code')->orderByDesc('id');
        if ($request->filled('user_id')) {
            $q->where('user_id', $request->user_id);
        }
        if ($request->input('scope') === 'platform') {
            $q->whereNull('user_id');
        }
        if ($request->filled('is_verified')) {
            $q->where('is_verified', $request->boolean('is_verified'));
        }
        return $this->paged($q, $request);
    }

    public function storePlatformBank(Request $request, AuditLogger $audit)
    {
        $data = $request->validate(['bank_name' => 'required|string', 'holder_name' => 'required|string', 'account_number' => 'required|digits_between:6,20', 'ifsc' => 'required|regex:/^[A-Z]{4}0[A-Z0-9]{6}$/', 'branch' => 'nullable|string']);
        $b = new BankAccount(collect($data)->except('account_number')->all() + ['purpose' => 'platform', 'is_verified' => true]);
        $b->setAccountNumberPlain($data['account_number']);
        $b->save();
        $audit->log('bank.platform.created', $b);
        return $this->ok($b, 'Saved', 201);
    }

    public function verifyBank(Request $request, BankAccount $bank, AuditLogger $audit)
    {
        $data = $request->validate(['is_verified' => 'required|boolean', 'status' => 'sometimes|in:active,inactive', 'reason' => 'required|string|min:3']);
        $before = $bank->only(['is_verified', 'status']);
        $bank->fill(collect($data)->except('reason')->all())->save();
        $audit->log('bank.verification', $bank, $before, $data, $data['reason']);
        return $this->ok($bank);
    }

    public function tickets(Request $request)
    {
        $q = SupportTicket::with('user:id,name,user_code', 'assignee:id,name')->orderByDesc('id');
        $q->whereIn('status', $request->input('resolved') ? ['resolved', 'closed'] : ['open', 'in_progress']);
        return $this->paged($q, $request);
    }

    public function replyTicket(Request $request, SupportTicket $ticket)
    {
        $data = $request->validate(['message' => 'nullable|string|max:4000', 'status' => 'nullable|in:open,in_progress,resolved,closed', 'assigned_to' => 'nullable|exists:users,id']);
        if (! empty($data['message'])) {
            $thread = $ticket->thread ?? [];
            $thread[] = ['by' => $request->user()->name, 'admin' => true, 'message' => $data['message'], 'at' => now()->toIso8601String()];
            $ticket->thread = $thread;
        }
        $ticket->fill(collect($data)->only(['status', 'assigned_to'])->filter()->all())->save();
        return $this->ok($ticket);
    }

    public function announcements()
    {
        return $this->ok(Announcement::orderByDesc('id')->limit(100)->get());
    }

    public function storeAnnouncement(Request $request)
    {
        $data = $request->validate(['title' => 'required|string|max:150', 'body' => 'required|string|max:4000', 'audience' => 'required|string|max:40', 'level' => 'in:info,warning,maintenance', 'starts_at' => 'nullable|date', 'ends_at' => 'nullable|date']);
        return $this->ok(Announcement::create($data + ['created_by' => $request->user()->id]), 'Published', 201);
    }

    public function settings()
    {
        return $this->ok(PlatformSetting::all()->pluck('value', 'key'));
    }

    public function saveSettings(Request $request, AuditLogger $audit)
    {
        $data = $request->validate(['settings' => 'required|array']);
        foreach ($data['settings'] as $key => $value) {
            PlatformSetting::updateOrCreate(['key' => $key], ['value' => $value]);
        }
        $audit->log('settings.updated', null, null, array_keys($data['settings']));
        return $this->ok(null, 'Settings saved');
    }

    public function webhookLogs(Request $request)
    {
        $q = WebhookDelivery::with('user:id,name,user_code')->orderByDesc('id');
        if ($request->filled('status')) {
            $q->where('status', $request->status);
        }
        return $this->paged($q, $request);
    }
}
