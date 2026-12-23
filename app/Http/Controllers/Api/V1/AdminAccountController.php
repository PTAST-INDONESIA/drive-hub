<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\SaveAccountRequest;
use App\Http\Resources\Api\V1\AdminAccountResource;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminAccountController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless($request->user()->can('master.accounts.view'), 403, 'Akses tidak diizinkan.');
        $filters = $request->validate([
            'q' => ['nullable', 'string', 'max:100'], 'role' => ['nullable', Rule::in(User::ROLES)],
            'active' => ['nullable', 'boolean'], 'page' => ['nullable', 'integer', 'min:1', 'max:21474836'],
            'per_page' => ['nullable', 'integer', 'in:10,15,25,50,100'],
            'sort' => ['nullable', 'in:nik,name,role,is_active'], 'direction' => ['nullable', 'in:asc,desc'],
        ]);
        $query = User::query();
        if ($request->user()->role !== 'it') {
            $query->whereIn('role', User::ROLES_MANAGED_BY_GA);
        }
        $unfilteredTotal = (clone $query)->count();
        $search = trim($filters['q'] ?? '');
        if ($search !== '') {
            $term = '%'.str_replace(['!', '%', '_', '['], ['!!', '!%', '!_', '!['], $search).'%';
            $query->where(fn (Builder $query): Builder => $query->whereRaw("nik LIKE ? ESCAPE '!'", [$term])
                ->orWhereRaw("name LIKE ? ESCAPE '!'", [$term]));
        }
        if (! empty($filters['role'])) {
            $query->where('role', $filters['role']);
        }
        if (isset($filters['active'])) {
            $query->where('is_active', $filters['active']);
        }

        return AdminAccountResource::collection($query->orderBy($filters['sort'] ?? 'nik', $filters['direction'] ?? 'asc')->orderBy('id')->paginate($filters['per_page'] ?? 15))
            ->additional(['meta' => ['unfiltered_total' => $unfilteredTotal]])
            ->response()->header('Cache-Control', 'no-store, private');
    }

    public function show(Request $request, string $account): JsonResponse
    {
        abort_unless($request->user()->can('master.accounts.view'), 403, 'Akses tidak diizinkan.');
        $record = User::findOrFail($account);
        $this->authorizeTarget($request, $record);

        return (new AdminAccountResource($record))->response()->header('Cache-Control', 'no-store, private');
    }

    public function store(SaveAccountRequest $request): JsonResponse
    {
        return $this->save($request, null)->response()->setStatusCode(201);
    }

    public function update(SaveAccountRequest $request, string $account): AdminAccountResource
    {
        return $this->save($request, $account);
    }

    private function save(SaveAccountRequest $request, ?string $id): AdminAccountResource
    {
        try {
            $account = DB::transaction(function () use ($request, $id): User {
                $this->lockAdministrators($request);
                $account = $id ? User::lockForUpdate()->findOrFail($id) : new User;
                if ($id) {
                    $this->authorizeTarget($request, $account);
                    $this->checkRevision($request, $account);
                }
                $values = $request->safe()->only(['nik', 'name', 'role', 'is_active']);
                if ($values['role'] === 'security' && $account->role !== 'security' && User::where('role', 'security')->exists()) {
                    throw ValidationException::withMessages(['role' => 'Akun Security bersama sudah tersedia.']);
                }
                if ($id) {
                    $this->protectAdministrator($request, $account, $values['role'], $values['is_active']);
                }
                $before = $id ? $account->only(['nik', 'name', 'role', 'is_active']) : null;
                if ($id && $account->role !== $values['role']) {
                    $account->driver()->delete();
                    $account->passenger()->delete();
                }
                $passwordChanged = $request->filled('password');
                if ($passwordChanged) {
                    $values['password'] = Hash::make($request->validated('password'));
                    $values['remember_token'] = null;
                }
                if (! $values['is_active'] || ($id && $account->role !== $values['role'])) {
                    $values['remember_token'] = null;
                }
                $account->forceFill($values)->save();
                $this->audit($request, $account, $id ? 'updated' : 'created', $before, [
                    ...$account->only(['nik', 'name', 'role', 'is_active']),
                    'password_changed' => $passwordChanged,
                ]);

                return $account;
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            abort(409, 'NIK sudah digunakan. Muat ulang data.');
        } catch (QueryException $e) {
            $this->constraint($e);
        }

        return new AdminAccountResource($account);
    }

    public function destroy(Request $request, string $account): Response
    {
        abort_unless($request->user()->can('master.accounts.delete'), 403, 'Akses tidak diizinkan.');
        $request->validate(['revision' => ['required', 'string', 'size:64']]);
        try {
            DB::transaction(function () use ($request, $account): void {
                $this->lockAdministrators($request);
                $record = User::lockForUpdate()->findOrFail($account);
                $this->authorizeTarget($request, $record);
                $this->checkRevision($request, $record);
                $this->protectAdministrator($request, $record, null, false);
                $before = $record->only(['nik', 'name', 'role', 'is_active']);
                $record->driver()->delete();
                $record->passenger()->delete();
                $record->delete();
                $this->audit($request, $record, 'deleted', $before, null);
            }, 3);
        } catch (QueryException $e) {
            $this->constraint($e);
        }

        return response()->noContent();
    }

    private function constraint(QueryException $e): never
    {
        if (in_array((string) $e->getCode(), ['23000', '19'], true)) {
            abort(409, 'Akun masih terhubung ke data operasional. Nonaktifkan akun atau sesuaikan relasinya terlebih dahulu.');
        }
        throw $e;
    }

    private function lockAdministrators(Request $request): void
    {
        User::where('role', 'it')->orderBy('id')->lockForUpdate()->get(['id']);
        $actor = User::findOrFail($request->user()->id);
        $action = $request->isMethod('POST') ? 'create' : ($request->isMethod('DELETE') ? 'delete' : 'edit');
        abort_unless($actor->role === $request->user()->role && $actor->can('master.accounts.'.$action), 403);
    }

    private function authorizeTarget(Request $request, User $account): void
    {
        abort_unless($request->user()->role === 'it' || in_array($account->role, User::ROLES_MANAGED_BY_GA, true), 403, 'Akun ini hanya dapat dikelola oleh IT.');
    }

    private function checkRevision(Request $request, User $account): void
    {
        abort_unless(hash_equals(AdminAccountResource::revision($account), (string) $request->input('revision')), 409, 'Data telah berubah. Muat ulang sebelum menyimpan.');
    }

    private function protectAdministrator(Request $request, User $account, ?string $role, bool $active): void
    {
        if ((string) $account->id === (string) $request->user()->id && ($role !== $account->role || ! $active)) {
            throw ValidationException::withMessages(['is_active' => 'Akun yang sedang digunakan tidak dapat dihapus, dinonaktifkan, atau diganti role.']);
        }
        if ($account->is_setup_admin && ($role !== 'it' || ! $active)) {
            throw ValidationException::withMessages(['role' => 'Akun IT utama dari setup awal tidak dapat dihapus, dinonaktifkan, atau diganti role.']);
        }
        if ($account->role === 'it' && $account->is_active && ($role !== 'it' || ! $active) && ! User::where('role', 'it')->where('is_active', true)->where('id', '!=', $account->id)->exists()) {
            throw ValidationException::withMessages(['role' => 'Harus tersedia minimal satu akun IT aktif.']);
        }
    }

    private function audit(Request $request, User $account, string $action, ?array $before, ?array $after): void
    {
        AuditLog::create(['actor_user_id' => $request->user()->id, 'actor_role' => $request->user()->role, 'action' => 'master.accounts.'.$action, 'subject_type' => User::class, 'subject_id' => $account->id, 'before_values' => $before, 'after_values' => $after, 'ip_address' => $request->ip(), 'user_agent' => $request->userAgent(), 'occurred_at' => now()]);
    }
}
