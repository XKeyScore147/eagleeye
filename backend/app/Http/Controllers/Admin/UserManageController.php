<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BillingReviewItem;
use App\Models\User;
use App\Models\UserIdDocument;
use App\Models\UserSession;
use App\Models\WalletReservation;
use App\Services\Accounts\ApplicationService;
use App\Services\Wallet\WalletService;
use App\Support\Audit;
use App\Support\Money;
use App\Support\Phone;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

/** Super admin: create customers, edit contact details, approve contacts by hand, passwords, sign-out, delete. */
class UserManageController extends Controller
{
    public function __construct(private readonly ApplicationService $applications, private readonly WalletService $wallet) {}

    private function normalize(Request $request): void
    {
        $request->merge(array_filter([
            'email' => $request->has('email') ? mb_strtolower(trim((string) $request->input('email'))) : null,
            'mobile' => $request->has('mobile') ? (Phone::normalize($request->input('mobile')) ?? $request->input('mobile')) : null,
        ], fn ($v) => $v !== null));
    }

    public function store(Request $request)
    {
        $this->normalize($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', 'unique:users,email'],
            'mobile' => ['required', 'regex:/^\+\d{8,15}$/', 'unique:users,mobile'],
            'password' => ['nullable', Password::min(8)->letters()->numbers()],
            'approve' => ['boolean'],
            'contacts_verified' => ['boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['mobile.regex' => 'Enter the mobile number with country code, e.g. +919876543210.']);
        $password = ($data['password'] ?? null) ?: Str::password(12, symbols: false);
        $verified = $request->boolean('contacts_verified', true);
        $admin = $request->user('admin');

        $user = DB::transaction(function () use ($data, $password, $verified) {
            $user = User::create([
                'name' => $data['name'], 'email' => $data['email'], 'mobile' => $data['mobile'], 'password' => $password,
                'status' => User::STATUS_INCOMPLETE, 'status_changed_at' => now(),
                'email_verified_at' => $verified ? now() : null, 'mobile_verified_at' => $verified ? now() : null,
            ]);
            $this->wallet->forUser($user);
            $this->applications->forUser($user);

            return $user;
        });
        Audit::record('user.created_by_admin', $user, ['contacts_verified' => $verified, 'approve' => $request->boolean('approve'), 'note' => $data['note'] ?? null]);
        if ($request->boolean('approve')) {
            $this->applications->review($user, $admin, 'approve', null, $data['note'] ?? 'Created by admin', force: true);
        }

        return redirect("/admin/users/{$user->id}")
            ->with('success', 'Customer created.')
            ->with('generated_password', ($data['password'] ?? null) ? null : $password);
    }

    public function updateProfile(Request $request, User $user)
    {
        $this->normalize($request);
        $data = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190', Rule::unique('users', 'email')->ignore($user->id)],
            'mobile' => ['required', 'regex:/^\+\d{8,15}$/', Rule::unique('users', 'mobile')->ignore($user->id)],
            'mark_verified' => ['boolean'],
        ], ['mobile.regex' => 'Enter the mobile number with country code, e.g. +919876543210.']);
        $before = $user->only(['name', 'email', 'mobile']);
        $user->fill(['name' => $data['name'], 'email' => $data['email'], 'mobile' => $data['mobile']]);
        $markVerified = $request->boolean('mark_verified', true);
        // A changed contact is only "verified" if the admin confirms they checked it.
        if ($user->isDirty('email')) {
            $user->email_verified_at = $markVerified ? now() : null;
        }
        if ($user->isDirty('mobile')) {
            $user->mobile_verified_at = $markVerified ? now() : null;
        }
        $changed = array_keys($user->getDirty());
        $user->save();
        Audit::record('user.profile_edited', $user, ['before' => $before, 'after' => $user->only(['name', 'email', 'mobile']), 'changed' => $changed, 'marked_verified' => $markVerified]);

        return back()->with('success', $changed ? 'Profile updated.' : 'Nothing changed.');
    }

    /** Approve (or undo) a contact detail by hand, e.g. confirmed on a call, instead of an OTP. */
    public function verifyContact(Request $request, User $user)
    {
        $data = $request->validate(['field' => ['required', 'in:email,mobile,both'], 'verified' => ['required', 'boolean'], 'note' => ['nullable', 'string', 'max:300']]);
        $fields = $data['field'] === 'both' ? ['email', 'mobile'] : [$data['field']];
        foreach ($fields as $f) {
            $user->forceFill([$f.'_verified_at' => $data['verified'] ? ($user->{$f.'_verified_at'} ?? now()) : null]);
        }
        $user->save();
        Audit::record($data['verified'] ? 'user.contact_verified_by_admin' : 'user.contact_unverified_by_admin', $user, ['fields' => $fields, 'note' => $data['note'] ?? null]);
        $label = ['email' => 'Email', 'mobile' => 'Mobile', 'both' => 'Email and mobile'][$data['field']];

        return back()->with('success', $label.($data['verified'] ? ' marked as verified.' : ' marked as not verified.'));
    }

    public function setPassword(Request $request, User $user)
    {
        $data = $request->validate(['password' => ['nullable', Password::min(8)->letters()->numbers()], 'sign_out' => ['boolean']]);
        $password = ($data['password'] ?? null) ?: Str::password(12, symbols: false);
        $user->forceFill(['password' => $password])->save();
        if ($request->boolean('sign_out', true)) {
            $this->revokeAll($user);
        }
        Audit::record('user.password_set_by_admin', $user, ['generated' => ! ($data['password'] ?? null), 'signed_out' => $request->boolean('sign_out', true)]);

        return back()->with('success', 'Password changed.')->with('generated_password', ($data['password'] ?? null) ? null : $password);
    }

    public function signOut(User $user)
    {
        $this->revokeAll($user);
        Audit::record('user.signed_out_by_admin', $user);

        return back()->with('success', 'Signed out of the app and the web portal on every device.');
    }

    /** Approve or reject straight away, whatever stage the application is at. */
    public function forceStatus(Request $request, User $user)
    {
        $data = $request->validate(['action' => ['required', 'in:approve,reject'], 'reason' => ['nullable', 'required_if:action,reject', 'string', 'max:1000']]);
        $this->applications->review($user, $request->user('admin'), $data['action'], $data['reason'] ?? null, 'Direct decision from Users', force: true);

        return back()->with('success', $data['action'] === 'approve' ? 'Customer approved.' : 'Customer rejected.');
    }

    public function destroy(Request $request, User $user)
    {
        $request->validate(['confirm_email' => ['required', 'in:'.$user->email]], ['confirm_email.in' => 'Type the customer\'s email exactly to confirm.']);
        if (WalletReservation::where('user_id', $user->id)->where('status', 'active')->exists()) {
            return back()->withErrors(['confirm_email' => 'This customer has checks running. Try again when they finish.']);
        }
        $balance = $this->wallet->forUser($user)->fresh()->availablePaise();
        DB::transaction(function () use ($user, $balance) {
            if ($balance > 0) {
                BillingReviewItem::create(['user_id' => $user->id, 'kind' => 'closed_account_balance', 'amount_paise' => $balance, 'description' => 'Account deleted by admin with remaining wallet balance; arrange a refund.', 'subject_type' => 'user', 'subject_id' => $user->id]);
            }
            UserIdDocument::where('user_id', $user->id)->update(['purge_after' => now()]);
            $this->revokeAll($user);
            // Financial and audit records stay; contact details are anonymised so they can sign up again.
            $user->forceFill([
                'name' => 'Deleted user', 'email' => 'deleted+'.$user->id.'@invalid.eagleeye', 'mobile' => '+000'.str_pad((string) $user->id, 9, '0', STR_PAD_LEFT),
                'deletion_requested_at' => now(), 'password' => bin2hex(random_bytes(16)),
            ])->save();
            $user->delete();
        });
        Audit::record('user.deleted_by_admin', $user, ['balance_paise' => $balance]);

        return redirect('/admin/users')->with('success', 'Customer deleted.'.($balance > 0 ? ' '.Money::format($balance).' balance was sent to billing review for a refund.' : ''));
    }

    public function export(Request $request)
    {
        $users = User::with('wallet')
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->when($request->query('q'), fn ($q, $s) => $q->where(fn ($w) => $w->where('name', 'like', "%$s%")->orWhere('email', 'like', "%$s%")->orWhere('mobile', 'like', "%$s%")))
            ->orderBy('id');
        Audit::record('users.exported', null, $request->only(['q', 'status']));

        return response()->streamDownload(function () use ($users) {
            $out = fopen('php://output', 'w');
            fputcsv($out, ['ID', 'Name', 'Email', 'Email verified', 'Mobile', 'Mobile verified', 'Status', 'Available (INR)', 'Joined']);
            $users->chunk(500, function ($chunk) use ($out) {
                foreach ($chunk as $u) {
                    // Prefix cells that a spreadsheet would run as a formula.
                    $safe = fn ($v) => is_string($v) && preg_match('/^[=+\-@]/', $v) ? "'".$v : $v;
                    fputcsv($out, array_map($safe, [$u->id, $u->name, $u->email, $u->email_verified_at ? 'yes' : 'no', $u->mobile, $u->mobile_verified_at ? 'yes' : 'no',
                        $u->status, number_format(($u->wallet?->availablePaise() ?? 0) / 100, 2, '.', ''), $u->created_at->toDateString()]));
                }
            });
            fclose($out);
        }, 'eagleeye-customers-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv']);
    }

    private function revokeAll(User $user): void
    {
        $user->tokens()->delete();
        UserSession::where('user_id', $user->id)->whereNull('revoked_at')->update(['revoked_at' => now()]);
        $user->forceFill(['sessions_revoked_at' => now(), 'remember_token' => Str::random(60)])->save();
    }
}
