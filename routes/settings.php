<?php

use App\Dns\DnsProviders;
use App\Http\Controllers\Settings\BackupStorageController;
use App\Http\Controllers\Settings\DnsProviderController;
use App\Http\Controllers\Settings\MonitoringController;
use App\Http\Controllers\Settings\NotificationController;
use App\Http\Controllers\Settings\ProfileController;
use App\Http\Controllers\Settings\SecurityController;
use App\Http\Controllers\Settings\SshKeyController;
use App\Http\Controllers\Settings\TeamController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function () {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::inertia('settings/appearance', 'settings/appearance')->name('appearance.edit');

    // SSH keys log in as root and as every site user, on every server.
    Route::middleware('can:admin')->group(function () {
        Route::get('settings/ssh-keys', [SshKeyController::class, 'edit'])->name('ssh-keys.edit');
        Route::post('settings/ssh-keys', [SshKeyController::class, 'store'])->name('ssh-keys.store');
        Route::post('settings/ssh-keys/resend', [SshKeyController::class, 'resend'])->name('ssh-keys.resend');
        Route::delete('settings/ssh-keys/{sshKey}', [SshKeyController::class, 'destroy'])->name('ssh-keys.destroy');

        Route::get('settings/notifications', [NotificationController::class, 'edit'])->name('notifications.edit');
        Route::put('settings/notifications', [NotificationController::class, 'update'])->name('notifications.update');
        Route::post('settings/notifications/test', [NotificationController::class, 'test'])
            ->middleware('throttle:6,1')
            ->name('notifications.test');

        Route::get('settings/monitoring', [MonitoringController::class, 'edit'])->name('monitoring.edit');
        Route::put('settings/monitoring', [MonitoringController::class, 'update'])->name('monitoring.update');

        // DNS provider credentials (Cloudflare, Hostinger, Namecheap), to point domains at servers. Tried before they are saved.
        Route::get('settings/dns', [DnsProviderController::class, 'edit'])->name('dns.edit');
        Route::put('settings/dns/{provider}', [DnsProviderController::class, 'update'])->whereIn('provider', DnsProviders::KEYS)->middleware('throttle:10,1')->name('dns.update');
        Route::delete('settings/dns/{provider}', [DnsProviderController::class, 'destroy'])->whereIn('provider', DnsProviders::KEYS)->name('dns.destroy');

        // Each change is tried against the bucket before it is saved.
        Route::get('settings/backup-storage', [BackupStorageController::class, 'index'])->name('backup-storage.index');
        Route::post('settings/backup-storage', [BackupStorageController::class, 'store'])->middleware('throttle:10,1')->name('backup-storage.store');
        Route::put('settings/backup-storage/{storage}', [BackupStorageController::class, 'update'])->middleware('throttle:10,1')->name('backup-storage.update');
        Route::delete('settings/backup-storage/{storage}', [BackupStorageController::class, 'destroy'])->name('backup-storage.destroy');
    });

    Route::get('settings/team', [TeamController::class, 'index'])->name('team.index');
    Route::post('settings/team/invitations', [TeamController::class, 'invite'])->name('team.invite');
    Route::post('settings/team/invitations/{invitation}/resend', [TeamController::class, 'resend'])->name('team.invitations.resend');
    Route::delete('settings/team/invitations/{invitation}', [TeamController::class, 'revoke'])->name('team.invitations.revoke');
    Route::put('settings/team/members/{user}', [TeamController::class, 'updateRole'])->name('team.members.role');
    Route::delete('settings/team/members/{user}', [TeamController::class, 'remove'])->name('team.members.remove');
});

Route::get('.well-known/passkey-endpoints', function () {
    return response()->json([
        'enroll' => route('security.edit'),
        'manage' => route('security.edit'),
    ]);
})->name('well-known.passkeys');
