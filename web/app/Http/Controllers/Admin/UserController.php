<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Billing\Quota;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/** Admin-only: list accounts and change their role. Routes sit behind role:admin. */
class UserController extends Controller
{
    public function index(Request $request, Quota $quota): View
    {
        $users = User::query()
            ->when($request->filled('q'), function ($q) use ($request) {
                $term = $request->string('q');
                $q->where(fn ($w) => $w->where('name', 'like', "%{$term}%")->orWhere('email', 'like', "%{$term}%"));
            })
            ->when($request->filled('role'), fn ($q) => $q->where('role', $request->string('role')))
            ->withCount(['jobOpenings', 'ledSessions', 'manualAssessments'])
            ->orderBy('name')
            ->paginate(20)
            ->withQueryString();

        return view('admin.users.index', [
            'users' => $users,
            'filters' => $request->only('q', 'role'),
            'quota' => $quota,
        ]);
    }

    public function updateRole(Request $request, User $user): RedirectResponse
    {
        $data = $request->validate([
            'role' => ['required', Rule::in(User::ROLES)],
        ]);

        if ($user->is($request->user()) && $data['role'] !== User::ROLE_ADMIN) {
            return back()->with('status', 'Anda tidak bisa mencabut peran admin dari akun sendiri.');
        }

        $user->update($data);

        return back()->with('status', "Peran {$user->name} diubah menjadi ".status_label($user->role).'.');
    }

    /** Manual plan activation (ADR-015): no payment is processed; the admin records what was agreed. */
    public function updatePlan(Request $request, User $user, Quota $quota): RedirectResponse
    {
        $data = $request->validate([
            'plan' => ['required', Rule::in(array_keys(config('plans.plans')))],
        ]);
        if ($user->isAdmin()) {
            return back()->with('status', 'Akun admin tidak memakai paket.');
        }

        $quota->activate($user, $data['plan']);
        $plan = config("plans.plans.{$data['plan']}");

        return back()->with('status', "Paket {$plan['name']} diaktifkan untuk {$user->name}"
            .($user->plan_expires_at ? ' sampai '.$user->plan_expires_at->translatedFormat('d M Y') : '').'.');
    }
}
