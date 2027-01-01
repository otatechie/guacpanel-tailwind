<?php

namespace App\Traits;

trait HasProtectedPermission
{
    protected function getProtectedPermissions(): array
    {
        return [
            'view-dashboard',
            'manage-users',
            'view-users',
            'create-users',
            'edit-users',
            'delete-users',
            'ban-users',
            'impersonate-users',
            'manage-settings',
            'manage-security-settings',
            'view-sessions',
            'manage-sessions',
            'view-health',
            'view-audits',
            'view-failed-jobs',
            'manage-failed-jobs',
            'view-backups',
            'manage-backups',
            'view-personalisation',
            'manage-personalisation',
            'manage-roles',
            'manage-permissions',
            'view-permissions-roles',
            'view-login-history',
            'manage-login-history',
            'manage-notifications',
        ];
    }

    protected function isProtectedPermission(string $permissionName): bool
    {
        $protectedPermissions = array_map('strtolower', $this->getProtectedPermissions());

        return in_array(strtolower(trim($permissionName)), $protectedPermissions);
    }

    protected function getProtectedPermissionsForValidation(): string
    {
        return implode(',', $this->getProtectedPermissions());
    }
}
