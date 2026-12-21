<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\LoginActivity;
use App\Models\User;
use Carbon\Carbon;
use App\Support\Csv;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Owner only: staff accounts, branches and the access log.
 * Public sign-up was removed, so this is the only way to create an account.
 */
class StaffController extends Controller
{
    public function index(Request $r)
    {
        [$query, $filters] = $this->logQuery($r);
        $log = $query->paginate(40)->withQueryString()->fragment('access');

        $users = User::with('branch')->orderByRaw("CASE WHEN role = 'owner' THEN 0 ELSE 1 END")
            ->orderByDesc('is_active')->orderBy('branch_id')->orderBy('name')->get();

        // Warnings count only attempts the owner has not reviewed yet (and at most the last 7 days)
        $since = $this->alertsSince();
        $logins30 = LoginActivity::where('event', 'login')->where('created_at', '>=', now()->subDays(30))
            ->selectRaw('user_id, COUNT(*) AS n')->groupBy('user_id')->pluck('n', 'user_id');
        $failedNew = LoginActivity::whereIn('event', ['failed', 'blocked'])->where('created_at', '>', $since)
            ->whereNotNull('user_id')->selectRaw('user_id, COUNT(*) AS n')->groupBy('user_id')->pluck('n', 'user_id');
        $unknownNew = LoginActivity::where('event', 'failed')->whereNull('user_id')->where('created_at', '>', $since)->count();

        return view('owner.staff', $filters + [
            'users' => $users,
            'deleted' => User::onlyTrashed()->with('branch')->orderByDesc('deleted_at')->get(),
            'branches' => Branch::withCount(['staff' => fn ($q) => $q->where('is_active', true)])->orderBy('branch_id')->get(),
            'log' => $log,
            'log_accounts' => User::withTrashed()->orderBy('name')->get(['id', 'name', 'username', 'deleted_at']),
            'events' => LoginActivity::EVENTS,
            'logins30' => $logins30,
            'failed7' => $failedNew,
            'unknown_failed7' => $unknownNew,
            'alerts_since' => $since,
            'reviewed_at' => auth()->user()->access_reviewed_at,
        ]);
    }

    /** The access log, filtered by ?user=&event=&days= (shared by the page, the export and the print view). */
    private function logQuery(Request $r): array
    {
        $logUser = ctype_digit((string) $r->query('user')) ? (int) $r->query('user') : null;
        $logEvent = array_key_exists((string) $r->query('event'), LoginActivity::EVENTS) ? $r->query('event') : null;
        $logDays = in_array((int) $r->query('days'), [1, 7, 30, 90, 0], true) && $r->query('days') !== null ? (int) $r->query('days') : 30;

        $query = LoginActivity::with('user')
            ->when($logUser, fn ($q) => $q->where('user_id', $logUser))
            ->when($logEvent, fn ($q) => $q->where('event', $logEvent))
            ->when($logDays > 0, fn ($q) => $q->where('created_at', '>=', now()->subDays($logDays)))
            ->orderByDesc('created_at')->orderByDesc('activity_id');

        return [$query, ['log_user' => $logUser, 'log_event' => $logEvent, 'log_days' => $logDays]];
    }

    /** Failed/blocked attempts after this moment are "new": the later of the last review and 7 days ago. */
    private function alertsSince()
    {
        $reviewed = auth()->user()->access_reviewed_at;
        $weekAgo = now()->subDays(7);

        return $reviewed && $reviewed->gt($weekAgo) ? $reviewed : $weekAgo;
    }

    /** Clears the warning badge: the owner has seen the failed and blocked attempts. The entries stay in the log. */
    public function reviewAccess()
    {
        auth()->user()->forceFill(['access_reviewed_at' => now()])->save();

        return redirect('/owner/staff#access')->with('success', 'Marked as reviewed. The warning will come back only if there are new failed or blocked log-ins.');
    }

    /**
     * Deletes access-log entries, in bulk only. The owner types CLEAR to confirm.
     *   mode=age   : entries older than 7, 30 or 90 days, or everything (older_than=0)
     *   mode=range : entries from a date to a date. Without times the whole days are deleted
     *                (from 12:00 AM of the first day to 11:59 PM of the last day); with times,
     *                only from that time up to that time.
     * There is deliberately no delete button for a single entry: the log is an audit trail.
     * "Log cleared" notes are never deleted, so every removal (what window, how many, by whom) stays visible.
     */
    public function clearAccess(Request $r)
    {
        $mode = $r->input('mode', 'age') === 'range' ? 'range' : 'age';
        $messages = [
            'confirm.in' => 'Type CLEAR in capital letters to confirm.',
            'confirm.required' => 'Type CLEAR to confirm.',
            'to_date.after_or_equal' => 'The "to" date must be the same as or after the "from" date.',
        ];

        if ($mode === 'age') {
            $data = $r->validate([
                'older_than' => 'required|integer|in:0,7,30,90',
                'confirm' => ['required', Rule::in(['CLEAR'])],
            ], $messages);
            $days = (int) $data['older_than'];
            [$from, $to] = [null, $days > 0 ? now()->subDays($days) : null];
            $what = $days > 0 ? "older than {$days} days" : 'all entries';
        } else {
            $data = $r->validate([
                'from_date' => 'required|date',
                'from_time' => 'nullable|date_format:H:i',
                'to_date' => 'required|date|after_or_equal:from_date',
                'to_time' => 'nullable|date_format:H:i',
                'confirm' => ['required', Rule::in(['CLEAR'])],
            ], $messages);
            [$from, $to] = $this->clearRange($data);
            if ($to->lt($from)) {
                return redirect('/owner/staff#access')->withInput()
                    ->withErrors(['to_time' => 'The "to" time must be after the "from" time.']);
            }
            $what = 'from ' . $from->format('M d, Y g:i A') . ' to ' . $to->format('M d, Y g:i A');
        }

        $deleted = $this->clearQuery($from, $to)->delete();
        auth()->user()->forceFill(['access_reviewed_at' => now()])->save();

        LoginActivity::record('cleared', auth()->user(), null,
            "Deleted {$deleted} entr" . ($deleted === 1 ? 'y' : 'ies') . " ({$what}) by " . auth()->user()->name);

        return redirect('/owner/staff#access')->with('success', "Access log cleared: {$deleted} entr" . ($deleted === 1 ? 'y' : 'ies') . " deleted ({$what}).");
    }

    /** How many entries a "Clear log" would delete, so the owner sees it before confirming. JSON. */
    public function clearPreview(Request $r)
    {
        if ($r->query('mode') === 'range') {
            $data = $r->validate([
                'from_date' => 'required|date',
                'from_time' => 'nullable|date_format:H:i',
                'to_date' => 'required|date',
                'to_time' => 'nullable|date_format:H:i',
            ]);
            [$from, $to] = $this->clearRange($data);
            if ($to->lt($from)) {
                return response()->json(['count' => 0, 'error' => 'The end is before the start.']);
            }
            $label = 'from ' . $from->format('M d, Y g:i A') . ' to ' . $to->format('M d, Y g:i A');
        } else {
            $days = (int) $r->query('older_than', 90);
            $days = in_array($days, [0, 7, 30, 90], true) ? $days : 90;
            [$from, $to] = [null, $days > 0 ? now()->subDays($days) : null];
            $label = $days > 0 ? "older than {$days} days" : 'all entries';
        }

        return response()->json(['count' => $this->clearQuery($from, $to)->count(), 'label' => $label]);
    }

    /** Start and end of a date range; a missing time means the whole day (12:00 AM / 11:59:59 PM). */
    private function clearRange(array $data): array
    {
        $from = Carbon::parse($data['from_date'] . ' ' . ($data['from_time'] ?? '00:00'))->startOfMinute();
        $to = !empty($data['to_time'])
            ? Carbon::parse($data['to_date'] . ' ' . $data['to_time'])->endOfMinute()
            : Carbon::parse($data['to_date'])->endOfDay();

        return [$from, $to];
    }

    /** Entries in [from, to] (either side open when null). "Log cleared" notes are never included. */
    private function clearQuery($from, $to)
    {
        return LoginActivity::where('event', '!=', 'cleared')
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from))
            ->when($to, fn ($q) => $q->where('created_at', $from ? '<=' : '<', $to));
    }

    /** CSV of the filtered access log (all pages), opens in Excel. */
    public function exportAccess(Request $r)
    {
        [$query, $filters] = $this->logQuery($r);
        $rows = $query->get();
        $file = 'access-log-' . now()->format('Y-m-d-His') . '.csv';

        return response()->streamDownload(function () use ($rows) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF"); // UTF-8 mark so Excel shows ñ and ₱ correctly
            Csv::row($out, ['Date', 'Time', 'Name', 'Username', 'Account', 'What happened', 'Details', 'Device', 'IP address']);
            foreach ($rows as $row) {
                Csv::row($out, [
                    $row->created_at->format('Y-m-d'), $row->created_at->format('h:i:s A'),
                    $row->user?->name ?? '', $row->username,
                    $row->user ? ($row->user->trashed() ? 'deleted' : ($row->user->isOwner() ? 'owner' : 'staff')) : 'no such account',
                    LoginActivity::EVENTS[$row->event][0] ?? $row->event, $row->detail, $row->device, $row->ip,
                ]);
            }
            fclose($out);
        }, $file, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /** Printable page of the filtered access log (all pages). Opens the print dialog; "Save as PDF" works there. */
    public function printAccess(Request $r)
    {
        [$query, $filters] = $this->logQuery($r);
        $account = $filters['log_user'] ? User::withTrashed()->find($filters['log_user']) : null;

        return view('owner.access-print', $filters + [
            'rows' => $query->limit(2000)->get(),
            'events' => LoginActivity::EVENTS,
            'account' => $account,
        ]);
    }

    /** Create an account for a new staff member. The owner gives them the username and first password. */
    public function store(Request $r)
    {
        $data = $r->validate([
            'name' => 'required|string|max:100',
            'username' => 'required|string|alpha_dash|min:4|max:50|unique:users,username',
            'branch_id' => 'required|integer|exists:branches,branch_id',
            'password' => 'required|string|min:8|max:100|confirmed',
        ], [
            'username.unique' => 'That username is already used by an active, switched-off or deleted account. Choose another one.',
        ]);

        $user = User::create([
            'name' => $data['name'],
            'username' => $data['username'],
            'password' => $data['password'], // hashed by the User model cast
            'role' => 'staff',
            'branch_id' => $data['branch_id'],
            'is_active' => true,
        ]);
        LoginActivity::record('created', $user, null, 'By ' . auth()->user()->name . ', branch ' . $user->branch?->branch_name);

        return redirect('/owner/staff')->with('success', "Account created for {$data['name']}. Give them the username \"{$data['username']}\" and the password; they can change it after logging in.");
    }

    /** Change a staff member's name or branch, or switch the account on/off. */
    public function update(Request $r, $id)
    {
        $user = User::findOrFail($id);
        abort_if($user->isOwner(), 403, 'Owner accounts are not changed here.');

        $data = $r->validate([
            'name' => 'required|string|max:100',
            'branch_id' => 'required|integer|exists:branches,branch_id',
            'is_active' => 'required|boolean',
        ]);

        $changes = [];
        if ($user->name !== $data['name']) {
            $changes[] = "name {$user->name} → {$data['name']}";
        }
        if ((int) $user->branch_id !== (int) $data['branch_id']) {
            $changes[] = 'branch → ' . Branch::find($data['branch_id'])?->branch_name;
        }
        if ($user->is_active !== (bool) $data['is_active']) {
            $changes[] = $data['is_active'] ? 'switched on' : 'switched off';
        }

        $user->update($data);
        if ($changes) {
            LoginActivity::record('updated', $user, null, ucfirst(implode(', ', $changes)) . ' by ' . auth()->user()->name);
        }

        return redirect('/owner/staff')->with('success', "Saved {$user->name}." . (!$user->is_active ? ' The account is switched off and cannot log in.' : ''));
    }

    /** Set a new password when a staff member forgets theirs. */
    public function resetPassword(Request $r, $id)
    {
        $user = User::findOrFail($id);
        abort_if($user->isOwner(), 403, 'Change the owner password on the "My password" page.');

        $data = $r->validate(['password' => 'required|string|min:8|max:100']);
        $user->update(['password' => $data['password']]);
        LoginActivity::record('password', $user, null, 'Reset by ' . auth()->user()->name);

        return redirect('/owner/staff')->with('success', "New password set for {$user->name}.");
    }

    /**
     * Delete a staff account.
     * - No records yet (e.g. made by mistake): the account is removed completely.
     * - Has records: the account can no longer log in and leaves the list, but production, stock,
     *   end-of-day and cash records keep showing who made them. It can be restored.
     */
    public function destroy(Request $r, $id)
    {
        $user = User::findOrFail($id);
        abort_if($user->isOwner() || $user->id === auth()->id(), 403, 'Owner accounts cannot be deleted.');

        $r->validate(['confirm_username' => ['required', Rule::in([$user->username])]], [
            'confirm_username.in' => "Type the username \"{$user->username}\" exactly to confirm the delete.",
            'confirm_username.required' => "Type the username \"{$user->username}\" to confirm the delete.",
        ]);

        $by = 'By ' . auth()->user()->name;

        if (!$user->hasRecords()) {
            DB::transaction(function () use ($user, $by) {
                LoginActivity::record('deleted', $user, null, "{$by}. No records, removed completely");
                LoginActivity::where('user_id', $user->id)->update(['user_id' => null]); // the log keeps the username
                $user->forceDelete();
            });

            return redirect('/owner/staff')->with('success', "{$user->name}'s account was removed completely (it had no records).");
        }

        DB::transaction(function () use ($user, $by) {
            $user->forceFill(['is_active' => false, 'remember_token' => null])->save();
            $user->delete();
            LoginActivity::record('deleted', $user, null, "{$by}. Records kept");
        });

        return redirect('/owner/staff')->with('success', "{$user->name}'s account was deleted. It can no longer log in; their past records keep their name. You can restore it under \"Deleted accounts\".");
    }

    /** Undo a delete. The account comes back switched off, so the owner decides when it may log in again. */
    public function restore($id)
    {
        $user = User::onlyTrashed()->findOrFail($id);
        $user->restore();
        LoginActivity::record('restored', $user, null, 'By ' . auth()->user()->name . '. Still switched off');

        return redirect('/owner/staff')->with('success', "{$user->name}'s account was restored. It is switched off; switch it on under Edit when they may log in again.");
    }

    public function storeBranch(Request $r)
    {
        $data = $r->validate([
            'branch_name' => 'required|string|max:100|unique:branches,branch_name',
            'location' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:255',
        ]);
        Branch::create($data);

        return redirect('/owner/staff')->with('success', "Branch {$data['branch_name']} added. Set its delivery schedule on the Deliveries page.");
    }

    public function updateBranch(Request $r, $id)
    {
        $branch = Branch::findOrFail($id);
        $data = $r->validate([
            'branch_name' => ['required', 'string', 'max:100', Rule::unique('branches', 'branch_name')->ignore($branch->branch_id, 'branch_id')],
            'location' => 'nullable|string|max:100',
            'description' => 'nullable|string|max:255',
        ]);
        $branch->update($data);

        return redirect('/owner/staff')->with('success', "Branch {$branch->branch_name} saved.");
    }
}
