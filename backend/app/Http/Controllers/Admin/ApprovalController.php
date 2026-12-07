<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\IdType;
use App\Models\User;
use App\Models\UserIdDocument;
use App\Services\Accounts\ApplicationService;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;

class ApprovalController extends Controller
{
    public function __construct(private readonly ApplicationService $applications) {}

    public function index(Request $request)
    {
        $status = $request->query('status', User::STATUS_PENDING);
        $users = User::with(['application.idType'])
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->when($request->query('q'), fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%$s%")->orWhere('email', 'like', "%$s%")->orWhere('mobile', 'like', "%$s%")))
            ->oldest('status_changed_at')->paginate(25)->withQueryString();

        return Inertia::render('Admin/Approvals/Index', [
            'filters' => ['status' => $status, 'q' => $request->query('q')],
            'counts' => User::selectRaw('status, count(*) c')->groupBy('status')->pluck('c', 'status'),
            'applications' => $users->through(fn ($u) => [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'mobile' => $u->mobile, 'status' => $u->status,
                'status_label' => ApplicationService::statusLabel($u->status), 'id_type' => $u->application?->idType?->name,
                'submitted_at' => $u->application?->submitted_at?->toIso8601String(), 'submission_count' => $u->application?->submission_count ?? 0,
            ]),
        ]);
    }

    public function show(User $user)
    {
        $app = $this->applications->forUser($user)->load(['idType', 'reviewer']);

        return Inertia::render('Admin/Approvals/Show', [
            'applicant' => [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'mobile' => $user->mobile,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(), 'mobile_verified_at' => $user->mobile_verified_at?->toIso8601String(),
                'status' => $user->status, 'status_label' => ApplicationService::statusLabel($user->status), 'created_at' => $user->created_at->toIso8601String(),
            ],
            'application' => [
                'id_type' => $app->idType?->name, 'id_number_masked' => $app->id_number_encrypted ?? $app->id_number_masked, 'intended_use' => $app->intended_use,
                'submitted_at' => $app->submitted_at?->toIso8601String(), 'submission_count' => $app->submission_count,
                'reviewer_message' => $app->reviewer_message, 'requested_fields' => $app->requested_fields ?? [],
            ],
            'documents' => UserIdDocument::where('user_id', $user->id)->whereNull('superseded_at')->get()->map(fn ($d) => [
                'id' => $d->id, 'side' => $d->side, 'name' => $d->original_name, 'mime' => $d->mime, 'size_bytes' => $d->size_bytes, 'uploaded_at' => $d->created_at->toIso8601String(),
            ]),
            'requirements' => $this->applications->requirements($user),
            'decisions' => $user->decisions()->with('admin')->get()->map(fn ($d) => [
                'action' => $d->action, 'reason' => $d->reason, 'internal_note' => $d->internal_note, 'requested_fields' => $d->requested_fields,
                'admin' => $d->admin?->name, 'from' => $d->from_status, 'to' => $d->to_status, 'at' => $d->created_at->toIso8601String(),
            ]),
            'policy' => \App\Models\PolicyAcceptance::where('user_id', $user->id)->whereIn('policy', ['terms', 'privacy'])->get(['policy', 'version', 'accepted_at']),
            'actions' => collect(ApplicationService::TRANSITIONS)->filter(fn ($t) => in_array($user->status, $t[0], true))->keys()->values(),
            'requestable_fields' => ApplicationService::REQUESTABLE_FIELDS,
        ]);
    }

    public function decide(Request $request, User $user)
    {
        $data = $request->validate([
            'action' => ['required', 'in:approve,request_info,reject,suspend,reinstate'],
            'reason' => ['nullable', 'string', 'max:1000'],
            'internal_note' => ['nullable', 'string', 'max:2000'],
            'requested_fields' => ['nullable', 'array'],
        ]);
        if (in_array($data['action'], ['suspend', 'reinstate'], true) && ! $request->user('admin')->hasPermission('users.suspend')) {
            abort(403);
        }
        $this->applications->review($user, $request->user('admin'), $data['action'], $data['reason'] ?? null, $data['internal_note'] ?? null, $data['requested_fields'] ?? []);

        return back()->with('success', 'Decision recorded.');
    }

    /** Streams a private ID document to an authorised reviewer and logs the view. */
    public function document(Request $request, UserIdDocument $document)
    {
        Audit::record('document.viewed', $document, ['side' => $document->side], $request->user('admin'), $document->user_id);

        return Storage::disk($document->disk)->response($document->path, 'document-'.$document->id.'.'.pathinfo($document->path, PATHINFO_EXTENSION), [
            'Content-Type' => $document->mime,
            'Cache-Control' => 'no-store, private',
            'Content-Disposition' => 'inline',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'",
        ]);
    }

    public function idTypes()
    {
        return Inertia::render('Admin/Approvals/IdTypes', ['types' => IdType::orderBy('sort_order')->get()]);
    }

    public function saveIdType(Request $request, ?IdType $idType = null)
    {
        $data = $request->validate([
            'code' => ['required', 'alpha_dash', 'max:40', 'unique:id_types,code,'.($idType?->id ?? 'NULL')],
            'name' => ['required', 'string', 'max:100'],
            'number_required' => ['boolean'],
            'number_pattern' => ['nullable', 'string', 'max:200'],
            'number_hint' => ['nullable', 'string', 'max:200'],
            'document_requirement' => ['required', 'in:required,optional,none'],
            'active' => ['boolean'],
            'sort_order' => ['integer'],
        ]);
        if (! empty($data['number_pattern']) && @preg_match('/^'.$data['number_pattern'].'$/', '') === false) {
            return back()->withErrors(['number_pattern' => 'Invalid pattern.']);
        }
        $idType ? $idType->update($data) : IdType::create($data);
        Audit::record('settings.id_type_saved', null, ['code' => $data['code']]);

        return back()->with('success', 'ID type saved.');
    }
}
