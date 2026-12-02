<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Http\Request;

final class RecordVerificationAccess
{
    public static function can(User $user, string $permission, ?Request $request = null): bool
    {
        $config = config('record_verification.permissions.'.$permission, ['departments' => [], 'positions' => []]);
        $allowedDepartments = array_map('strtolower', (array) ($config['departments'] ?? []));
        $allowedPositions = array_map('strtolower', (array) ($config['positions'] ?? []));
        $assignment = $request?->attributes->get('staff.assignment');
        $department = strtolower((string) ($assignment?->department ?? ''));
        $position = strtolower((string) ($assignment?->position ?? ''));

        if ($assignment && in_array($department, $allowedDepartments, true)) {
            if ($allowedPositions === [] || in_array($position, $allowedPositions, true)) {
                return self::activeAssignment($user, $request);
            }
        }

        $query = $user->staffAssignments()->where('is_active', true)->where('barangay_id', $user->barangay_id)->where('resident_id', $user->resident_id);
        if ($allowedDepartments !== []) {
            $query->whereIn('department', $allowedDepartments);
        }
        if ($allowedPositions !== []) {
            $query->whereIn(\Illuminate\Support\Facades\DB::raw('LOWER(position)'), $allowedPositions);
        }
        return $query->exists() && $user->status === 'active';
    }

    public static function authorize(User $user, string $permission, ?Request $request = null): void
    {
        abort_unless(self::can($user, $permission, $request), 403);
    }

    private static function activeAssignment(User $user, ?Request $request): bool
    {
        if (! $request) return $user->status === 'active';
        $id = $request->session()->get('staff_assignment_id');
        if (! $id) return false;
        return $user->staffAssignments()->whereKey($id)->where('is_active', true)->where('barangay_id', $user->barangay_id)->exists();
    }
}
