<?php

use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

/*
|--------------------------------------------------------------------------
| Notification channels
|--------------------------------------------------------------------------
|
| `NotificationCreated` broadcasts to one of these depending on who the
| notification targets. A client may only subscribe to:
|
|  - its own user channel
|  - one of its own tenant-record channels (portal logins)
|  - the channel for its current role, in its own organization
|  - its own organization's global channel
|
| The role and global channels carry the organization in their name and are refused to anyone else, so one
| customer's alerts can never be heard by another.
|
*/

Broadcast::channel('notifications.user.{id}', function (User $user, string $id) {
    return $user->id === $id || in_array($id, $user->tenantRecordIds(), true);
});

Broadcast::channel('notifications.org.{organization}.role.{role}', function (User $user, string $organization, string $role) {
    return $user->organizationId === $organization && $user->role === $role;
});

Broadcast::channel('notifications.org.{organization}.all', fn (User $user, string $organization) => $user->organizationId === $organization);
