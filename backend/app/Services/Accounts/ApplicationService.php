<?php

namespace App\Services\Accounts;

use App\Models\Admin;
use App\Models\ApplicationDecision;
use App\Models\IdType;
use App\Models\PolicyAcceptance;
use App\Models\User;
use App\Models\UserApplication;
use App\Models\UserIdDocument;
use App\Services\Notifications\NotificationService;
use App\Support\ApiError;
use App\Support\Audit;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class ApplicationService
{
    public const REQUESTABLE_FIELDS = ['name', 'email', 'mobile', 'id_type', 'id_number', 'document', 'intended_use'];

    public const TRANSITIONS = [
        'approve' => [[User::STATUS_PENDING], User::STATUS_APPROVED],
        'request_info' => [[User::STATUS_PENDING], User::STATUS_MORE_INFO],
        'reject' => [[User::STATUS_PENDING, User::STATUS_MORE_INFO], User::STATUS_REJECTED],
        'suspend' => [[User::STATUS_APPROVED], User::STATUS_SUSPENDED],
        'reinstate' => [[User::STATUS_SUSPENDED], User::STATUS_APPROVED],
    ];

    public function __construct(private readonly NotificationService $notifications) {}

    public function forUser(User $user): UserApplication
    {
        $app = UserApplication::firstOrCreate(['user_id' => $user->id], ['status' => 'draft']);

        return $app->wasRecentlyCreated ? $app->fresh() : $app;
    }

    public function editable(User $user): bool
    {
        return in_array($user->status, [User::STATUS_INCOMPLETE, User::STATUS_MORE_INFO], true);
    }

    public function updateDetails(User $user, array $data): UserApplication
    {
        $this->assertEditable($user);
        $app = $this->forUser($user);
        $changes = [];

        if (array_key_exists('id_type', $data)) {
            $type = IdType::where('code', $data['id_type'])->where('active', true)->first();
            if (! $type) {
                throw new ApiError('validation_failed', 'Check the highlighted fields.', 422, ['fields' => ['id_type' => ['Choose a valid ID type.']]]);
            }
            $changes['id_type_id'] = $type->id;
        }
        $type = IdType::find($changes['id_type_id'] ?? $app->id_type_id);

        if (array_key_exists('id_number', $data)) {
            $number = strtoupper(preg_replace('/\s+/', '', (string) $data['id_number']));
            if ($number !== '' && $type?->number_pattern && ! preg_match('/^'.$type->number_pattern.'$/', $number)) {
                throw new ApiError('validation_failed', 'Check the highlighted fields.', 422, ['fields' => ['id_number' => [$type->number_hint ?: 'Enter a valid ID number.']]]);
            }
            $changes['id_number_encrypted'] = $number ?: null;
            $changes['id_number_masked'] = $number ?: null; // shown in full; column name kept
        }
        if (array_key_exists('intended_use', $data)) {
            $use = trim((string) $data['intended_use']);
            if (mb_strlen($use) < 10 || mb_strlen($use) > 1000) {
                throw new ApiError('validation_failed', 'Check the highlighted fields.', 422, ['fields' => ['intended_use' => ['Describe your intended use in 10–1000 characters.']]]);
            }
            $changes['intended_use'] = $use;
        }
        $app->update($changes);

        return $app->fresh(['idType', 'documents']);
    }

    public function uploadDocument(User $user, UploadedFile $file, string $side = 'front'): UserIdDocument
    {
        $this->assertEditable($user);
        $app = $this->forUser($user);
        $disk = config('eagleeye.documents.disk');
        $ext = strtolower($file->guessExtension() ?: $file->getClientOriginalExtension());
        $path = Storage::disk($disk)->putFileAs('id-documents/'.$user->id, $file, Str::uuid().'.'.$ext);

        return DB::transaction(function () use ($user, $app, $file, $side, $disk, $path) {
            UserIdDocument::where('user_id', $user->id)->where('side', $side)->whereNull('superseded_at')->update(['superseded_at' => now()]);

            return UserIdDocument::create([
                'user_id' => $user->id,
                'user_application_id' => $app->id,
                'disk' => $disk,
                'path' => $path,
                'original_name' => mb_substr(basename($file->getClientOriginalName()), 0, 200),
                'mime' => $file->getMimeType(),
                'size_bytes' => $file->getSize(),
                'sha256' => hash_file('sha256', $file->getRealPath()),
                'side' => $side,
            ]);
        });
    }

    /** Ordered checklist the portal uses to resume signup and to highlight requested fields. */
    public function requirements(User $user): array
    {
        $app = $this->forUser($user)->load('idType');
        $type = $app->idType;
        $hasDoc = UserIdDocument::where('user_id', $user->id)->whereNull('superseded_at')->exists();
        $requested = $user->status === User::STATUS_MORE_INFO ? ($app->requested_fields ?? []) : [];

        $items = [
            'account' => ['label' => 'Account details', 'done' => true],
            'id_type' => ['label' => 'ID type', 'done' => $type !== null],
            'id_number' => ['label' => 'ID number', 'done' => ! ($type?->number_required ?? true) || $app->id_number_masked !== null],
            'document' => ['label' => 'ID document', 'done' => ($type?->document_requirement ?? 'required') !== 'required' || $hasDoc],
            'intended_use' => ['label' => 'Intended use', 'done' => filled($app->intended_use)],
            'email' => ['label' => 'Email verified', 'done' => $user->email_verified_at !== null],
            'mobile' => ['label' => 'Mobile verified', 'done' => $user->mobile_verified_at !== null],
            'terms' => ['label' => 'Terms and privacy accepted', 'done' => PolicyAcceptance::where('user_id', $user->id)->where('policy', 'terms')->exists()],
        ];
        foreach ($items as $k => &$i) {
            $i['key'] = $k;
            $i['requested'] = in_array($k, $requested, true) || ($k === 'account' && array_intersect(['name'], $requested));
        }

        return array_values($items);
    }

    public function submit(User $user): User
    {
        $this->assertEditable($user);
        $missing = array_values(array_filter($this->requirements($user), fn ($i) => ! $i['done']));
        if ($missing) {
            throw new ApiError('application_incomplete', 'Complete every step before submitting.', 422, ['missing' => array_column($missing, 'key')]);
        }

        DB::transaction(function () use ($user) {
            $app = $this->forUser($user);
            $app->update(['status' => 'submitted', 'submitted_at' => now(), 'submission_count' => $app->submission_count + 1]);
            $user->forceFill(['status' => User::STATUS_PENDING, 'status_changed_at' => now()])->save();
        });
        Audit::record('application.submitted', $user, [], $user);

        return $user->fresh();
    }

    /** $force (super admin): approve or reject from any status, e.g. a customer the team set up by hand. */
    public function review(User $user, Admin $admin, string $action, ?string $reason, ?string $internalNote, array $requestedFields = [], bool $force = false): User
    {
        if (! isset(self::TRANSITIONS[$action])) {
            throw new ApiError('invalid_action', 'Unknown review action.', 422);
        }
        [$from, $to] = self::TRANSITIONS[$action];
        if (! in_array($user->status, $from, true) && ! ($force && in_array($action, ['approve', 'reject'], true) && $user->status !== $to)) {
            throw new ApiError('invalid_transition', "Cannot $action an account that is ".str_replace('_', ' ', $user->status).'.', 409);
        }
        if (in_array($action, ['request_info', 'reject', 'suspend'], true) && blank($reason)) {
            throw new ApiError('validation_failed', 'A reason is required.', 422, ['fields' => ['reason' => ['Enter a reason.']]]);
        }
        $requestedFields = array_values(array_intersect($requestedFields, self::REQUESTABLE_FIELDS));
        if ($action === 'request_info' && $requestedFields === []) {
            throw new ApiError('validation_failed', 'Choose at least one field for the user to update.', 422, ['fields' => ['requested_fields' => ['Choose the fields to update.']]]);
        }

        DB::transaction(function () use ($user, $admin, $action, $reason, $internalNote, $requestedFields, $to) {
            ApplicationDecision::create([
                'user_id' => $user->id,
                'admin_id' => $admin->id,
                'action' => $action,
                'reason' => $reason,
                'internal_note' => $internalNote,
                'requested_fields' => $requestedFields ?: null,
                'from_status' => $user->status,
                'to_status' => $to,
            ]);
            $app = $this->forUser($user);
            $appStatus = ['approve' => 'approved', 'request_info' => 'more_info_required', 'reject' => 'rejected'][$action] ?? $app->status;
            $app->update([
                'status' => $appStatus,
                'reviewer_message' => in_array($action, ['request_info', 'reject'], true) ? $reason : ($action === 'approve' ? null : $app->reviewer_message),
                'requested_fields' => $action === 'request_info' ? $requestedFields : null,
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ]);
            $user->forceFill([
                'status' => $to,
                'status_reason' => in_array($action, ['reject', 'suspend'], true) ? $reason : null,
                'status_changed_at' => now(),
            ])->save();

            if (in_array($action, ['approve', 'reject'], true)) {
                UserIdDocument::where('user_id', $user->id)->whereNull('purge_after')
                    ->update(['purge_after' => now()->addDays(config('eagleeye.documents.retention_days_after_decision'))]);
            }
            if ($action === 'suspend') {
                $user->forceFill(['sessions_revoked_at' => now()])->save();
            }
        });

        Audit::record('application.'.$action, $user, ['reason' => $reason, 'requested_fields' => $requestedFields], $admin);

        match ($action) {
            'approve', 'reinstate' => $this->notifications->notify($user, 'application_approved', ['email', 'sms']),
            'request_info' => $this->notifications->notify($user, 'application_more_info', ['email', 'sms'], ['message' => $reason]),
            'reject' => config('eagleeye.notifications.notify_on_rejection') ? $this->notifications->notify($user, 'application_rejected', ['email', 'sms'], ['message' => $reason]) : null,
            'suspend' => $this->notifications->notify($user, 'account_suspended', ['email'], ['message' => $reason]),
        };

        return $user->fresh();
    }

    /** Customer-facing view: never includes internal notes or reviewer identity. */
    public function presentForUser(User $user): array
    {
        $app = $this->forUser($user)->load(['idType', 'documents']);
        $timeline = [['key' => 'created', 'label' => 'Account created', 'at' => $user->created_at?->toIso8601String(), 'state' => 'done']];
        if ($user->contactsVerified()) {
            $timeline[] = ['key' => 'contacts', 'label' => 'Email and mobile verified', 'at' => max($user->email_verified_at, $user->mobile_verified_at)?->toIso8601String(), 'state' => 'done'];
        }
        foreach ($user->decisions()->oldest('id')->get() as $d) {
            $timeline[] = ['key' => $d->action, 'label' => match ($d->action) {
                'approve' => 'Approved', 'request_info' => 'More information requested', 'reject' => 'Not approved',
                'suspend' => 'Account suspended', 'reinstate' => 'Account reinstated', default => ucfirst($d->action),
            }, 'at' => $d->created_at?->toIso8601String(), 'state' => 'done', 'message' => $d->reason];
        }
        if ($app->submitted_at) {
            $timeline[] = ['key' => 'submitted', 'label' => $app->submission_count > 1 ? 'Application resubmitted' : 'Application submitted', 'at' => $app->submitted_at->toIso8601String(), 'state' => 'done'];
        }
        usort($timeline, fn ($a, $b) => strcmp((string) $a['at'], (string) $b['at']));
        if ($user->status === User::STATUS_PENDING) {
            $timeline[] = ['key' => 'review', 'label' => 'Under review', 'at' => null, 'state' => 'current'];
        }

        return [
            'status' => $user->status,
            'status_label' => self::statusLabel($user->status),
            'next_action' => match ($user->status) {
                User::STATUS_INCOMPLETE => ['type' => 'complete_signup', 'label' => 'Finish signing up'],
                User::STATUS_PENDING => ['type' => 'wait', 'label' => 'We are reviewing your application. This usually takes one business day.'],
                User::STATUS_MORE_INFO => ['type' => 'update_fields', 'label' => 'Update your application', 'fields' => $app->requested_fields ?? []],
                User::STATUS_APPROVED => ['type' => 'fund_wallet', 'label' => 'Fund your wallet and run a check'],
                User::STATUS_REJECTED => ['type' => 'none', 'label' => 'Your application was not approved.'],
                User::STATUS_SUSPENDED => ['type' => 'none', 'label' => 'New checks and recharges are blocked. You can still view your wallet history.'],
                default => null,
            },
            'reviewer_message' => in_array($user->status, [User::STATUS_MORE_INFO, User::STATUS_REJECTED, User::STATUS_SUSPENDED], true) ? ($user->status === User::STATUS_SUSPENDED ? $user->status_reason : $app->reviewer_message) : null,
            'requested_fields' => $user->status === User::STATUS_MORE_INFO ? ($app->requested_fields ?? []) : [],
            'editable' => $this->editable($user),
            'details' => [
                'id_type' => $app->idType ? ['code' => $app->idType->code, 'name' => $app->idType->name] : null,
                'id_number_masked' => $app->id_number_encrypted ?? $app->id_number_masked,
                'intended_use' => $app->intended_use,
                'documents' => $app->documents->map(fn ($d) => ['id' => $d->id, 'side' => $d->side, 'name' => $d->original_name, 'size_bytes' => $d->size_bytes, 'uploaded_at' => $d->created_at?->toIso8601String()])->values(),
            ],
            'requirements' => $this->requirements($user),
            'timeline' => $timeline,
        ];
    }

    public static function statusLabel(string $status): string
    {
        return [
            User::STATUS_INCOMPLETE => 'Incomplete',
            User::STATUS_PENDING => 'Pending Approval',
            User::STATUS_MORE_INFO => 'More Information Required',
            User::STATUS_APPROVED => 'Approved',
            User::STATUS_REJECTED => 'Rejected',
            User::STATUS_SUSPENDED => 'Suspended',
        ][$status] ?? $status;
    }

    private function assertEditable(User $user): void
    {
        if (! $this->editable($user)) {
            throw new ApiError('application_locked', 'Your application cannot be edited right now.', 409, ['status' => $user->status]);
        }
    }
}
