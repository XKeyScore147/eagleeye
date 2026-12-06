<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\AuditEvent;
use Illuminate\Http\Request;
use Inertia\Inertia;

class AuditController extends Controller
{
    public const GROUPS = [
        'documents' => ['document.'],
        'approvals' => ['application.'],
        'publishing' => ['check.', 'credential.'],
        'pricing' => ['pricing.'],
        'financial' => ['wallet.', 'payment.', 'billing.'],
        'access' => ['admin.', 'account.'],
    ];

    public function index(Request $request)
    {
        $group = $request->query('group');
        $events = AuditEvent::latest('id')
            ->when($group && isset(self::GROUPS[$group]), fn ($q) => $q->where(fn ($w) => collect(self::GROUPS[$group])->each(fn ($p) => $w->orWhere('action', 'like', $p.'%'))))
            ->when($request->query('user'), fn ($q, $u) => $q->where('user_id', $u))
            ->when($request->query('action'), fn ($q, $a) => $q->where('action', 'like', "%$a%"))
            ->paginate(50)->withQueryString();
        $admins = Admin::whereIn('id', collect($events->items())->where('actor_type', 'admin')->pluck('actor_id'))->pluck('name', 'id');

        return Inertia::render('Admin/Audit/Index', [
            'filters' => $request->only(['group', 'user', 'action']),
            'groups' => array_keys(self::GROUPS),
            'events' => $events->through(fn ($e) => [
                'id' => $e->id, 'action' => $e->action, 'actor' => $e->actor_type === 'admin' ? ($admins[$e->actor_id] ?? 'Admin #'.$e->actor_id) : ($e->actor_type === 'user' ? 'User #'.$e->actor_id : 'System'),
                'actor_type' => $e->actor_type, 'subject' => $e->subject_type ? $e->subject_type.' #'.$e->subject_id : null, 'user_id' => $e->user_id,
                'context' => $e->context, 'ip' => $e->ip_address, 'at' => $e->created_at->toIso8601String(),
            ]),
        ]);
    }
}
