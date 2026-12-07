<?php

declare(strict_types=1);

namespace GigTally;

use WP_Error;
use WP_User;

final class Access
{
    private ?array $membership = null;

    public function membership(?int $userId = null): ?array
    {
        global $wpdb;
        $userId ??= get_current_user_id();
        if ($userId === get_current_user_id() && $this->membership !== null) {
            return $this->membership ?: null;
        }
        if ($userId < 1) {
            return null;
        }
        $table = $wpdb->prefix . 'gigtally_organization_users';
        $row = $wpdb->get_row($wpdb->prepare(
            "SELECT * FROM {$table} WHERE user_id = %d AND active = 1 ORDER BY id ASC LIMIT 1",
            $userId
        ), ARRAY_A);
        if ($userId === get_current_user_id()) {
            $this->membership = $row ?: [];
        }
        return $row ?: null;
    }

    public function organization_id(): int
    {
        return (int) ($this->membership()['organization_id'] ?? 0);
    }

    public function role(): string
    {
        return (string) ($this->membership()['role'] ?? '');
    }

    public function can(string $capability): bool
    {
        if (! is_user_logged_in()) {
            return false;
        }
        $role = $this->role();
        if ($role === '') {
            return $capability === 'onboard';
        }
        $map = [
            'owner' => ['view', 'record', 'edit_own', 'manage_time', 'approve', 'manage_projects', 'manage_customers', 'manage_users', 'reports', 'invoices', 'settings'],
            'administrator' => ['view', 'record', 'edit_own', 'manage_time', 'approve', 'manage_projects', 'manage_customers', 'manage_users', 'reports', 'invoices', 'settings'],
            'manager' => ['view', 'record', 'edit_own', 'manage_time', 'approve', 'manage_projects', 'manage_customers', 'reports', 'invoices'],
            'worker' => ['view', 'record', 'edit_own', 'reports'],
        ];
        return in_array($capability, $map[$role] ?? [], true);
    }

    public function rest(string $capability = 'view'): bool|WP_Error
    {
        if (! is_user_logged_in()) {
            return new WP_Error('gigtally_auth_required', 'Please sign in to GigTally.', ['status' => 401]);
        }
        if (! $this->can($capability)) {
            return new WP_Error('gigtally_forbidden', 'You do not have permission to do that.', ['status' => 403]);
        }
        return true;
    }

    public function clear(): void
    {
        $this->membership = null;
    }

    public function user_payload(WP_User $user): array
    {
        $photoId = (int) get_user_meta($user->ID, 'gigtally_profile_photo_id', true);
        $photoUrl = $photoId && wp_attachment_is_image($photoId) ? wp_get_attachment_image_url($photoId, 'thumbnail') : false;
        return [
            'id' => $user->ID,
            'name' => $user->display_name,
            'email' => $user->user_email,
            'initials' => implode('', array_map(static fn ($part) => strtoupper(substr($part, 0, 1)), array_slice(preg_split('/\s+/', trim($user->display_name)) ?: [], 0, 2))),
            'photo_url' => is_string($photoUrl) ? $photoUrl : '',
        ];
    }
}
