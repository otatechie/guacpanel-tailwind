<?php

use App\Mail\ExceptionOccurred;
use App\Models\AppNotification;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use OwenIt\Auditing\Models\Audit;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

test('C1: login and register views never expose OAuth client secrets', function () {
    config([
        'services.google.enabled' => true,
        'services.google.client_id' => 'public-google-id',
        'services.google.client_secret' => 'SUPER_SECRET_OAUTH_VALUE',
        'services.google.redirect' => 'https://example.test/auth/social/google/callback',
    ]);

    $response = $this->get(route('login'));

    $response->assertStatus(200);
    expect($response->getContent())->not->toContain('SUPER_SECRET_OAUTH_VALUE')->not->toContain('public-google-id');
});

test('C2: sub-admin with manage-users cannot create a superuser or escalate privileges', function () {
    $superRole = Role::firstOrCreate(['name' => 'superuser']);
    $manageUsers = Permission::firstOrCreate(['name' => 'manage-users']);
    $manageBackups = Permission::firstOrCreate(['name' => 'manage-backups']);
    $backupRole = Role::firstOrCreate(['name' => 'backup-admin']);
    $backupRole->givePermissionTo($manageBackups);

    $subAdmin = User::factory()->create();
    $subAdmin->givePermissionTo($manageUsers);

    // Cannot create a superuser
    $this->actingAs($subAdmin)
        ->post(route('admin.user.store'), [
            'name' => 'Escalated',
            'email' => 'escalated@example.com',
            'password' => 'VeryStrongPass123!',
            'password_confirmation' => 'VeryStrongPass123!',
            'role' => $superRole->id,
        ])
        ->assertForbidden();

    // Cannot create a user with a role holding permissions the actor lacks
    $this->actingAs($subAdmin)
        ->post(route('admin.user.store'), [
            'name' => 'BackupAdmin',
            'email' => 'backupadmin@example.com',
            'password' => 'VeryStrongPass123!',
            'password_confirmation' => 'VeryStrongPass123!',
            'role' => $backupRole->id,
        ])
        ->assertForbidden();

    // Cannot elevate own account to superuser or grant self permissions
    $this->actingAs($subAdmin)
        ->put(route('admin.user.update', $subAdmin), [
            'name' => $subAdmin->name,
            'email' => $subAdmin->email,
            'role' => $superRole->id,
        ])
        ->assertForbidden();

    $this->actingAs($subAdmin)
        ->put(route('admin.user.update', $subAdmin), [
            'name' => $subAdmin->name,
            'email' => $subAdmin->email,
            'permissions' => [$manageBackups->id],
        ])
        ->assertForbidden();

    // Cannot modify a superuser's email or verification status
    $superUser = User::factory()->create(['email_verified_at' => now()]);
    $superUser->assignRole($superRole);

    $this->actingAs($subAdmin)
        ->put(route('admin.user.update', $superUser), [
            'name' => $superUser->name,
            'email' => 'hijacked@example.com',
        ])
        ->assertForbidden();

    expect($superUser->fresh()->email)->not->toBe('hijacked@example.com');

    $this->actingAs($subAdmin)->post(route('admin.user.verification.toggle', $superUser))->assertForbidden();
});

test('C3: socialite blocks disabled providers, enforces 2FA, and respects disabled registration', function () {
    config(['services.google.enabled' => false]);

    $this->get(route('social.redirect', ['provider' => 'google']))->assertNotFound();
    $this->get(route('social.callback', ['provider' => 'google', 'code' => 'abc']))->assertNotFound();
    $this->get(route('social.redirect', ['provider' => 'mailgun']))->assertNotFound();

    // Enabled provider must enforce 2FA on existing user with confirmed 2FA
    config(['services.google.enabled' => true]);
    $userWith2fa = User::factory()->create([
        'email' => 'mfa@example.com',
        'two_factor_secret' => encrypt('secret'),
        'two_factor_confirmed_at' => now(),
    ]);

    $socialUser = new SocialiteUser();
    $socialUser->map(['id' => '123', 'name' => 'MFA User', 'email' => 'mfa@example.com']);
    $socialUser->user = ['email_verified' => true];

    Socialite::shouldReceive('driver->user')->once()->andReturn($socialUser);

    $this->get(route('social.callback', ['provider' => 'google', 'code' => 'valid-code']))->assertRedirect(
        route('two-factor.login'),
    );

    $this->assertGuest();
    expect(session('login.id'))->toBe($userWith2fa->id);

    // Registration disabled blocks new user creation via OAuth
    config(['guacpanel.registration_enabled' => false]);
    $newSocial = new SocialiteUser();
    $newSocial->map(['id' => '456', 'name' => 'New OAuth', 'email' => 'brandnew@example.com']);
    $newSocial->user = ['email_verified' => true];

    Socialite::shouldReceive('driver->user')->once()->andReturn($newSocial);

    $this->get(route('social.callback', ['provider' => 'google', 'code' => 'valid-code']))->assertRedirect(
        route('login'),
    );

    $this->assertDatabaseMissing('users', ['email' => 'brandnew@example.com']);
});

test('C4: magic link enforces 2FA, respects registration flag, and clears cache on setting update', function () {
    Setting::updateOrCreate([], ['passwordless_login' => true]);
    Cache::forget('passwordless_login');

    // Warm the cache
    $this->get(route('magic.create'))->assertOk();

    // Disabling passwordless login must invalidate cache immediately
    Setting::first()->update(['passwordless_login' => false]);
    $this->get(route('magic.create'))->assertNotFound();

    // Re-enable passwordless login, disable registration
    Setting::first()->update(['passwordless_login' => true]);
    config(['guacpanel.registration_enabled' => false]);
    $this->get(route('magic.create'))->assertNotFound();

    // Magic link authenticate must enforce 2FA
    config(['guacpanel.registration_enabled' => true]);
    $userWith2fa = User::factory()->create([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_confirmed_at' => now(),
    ]);

    $token = Str::random(64);
    Cache::put(
        "magic_link:{$token}",
        ['user_id' => $userWith2fa->id, 'created_at' => now()->timestamp],
        now()->addMinutes(10),
    );
    $url = URL::temporarySignedRoute('magic.login.authenticate', now()->addMinutes(5), ['token' => $token]);

    $this->get($url)->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
    expect(session('login.id'))->toBe($userWith2fa->id);
});

test('H1: login view does not expose demo credentials when demo mode is disabled', function () {
    config([
        'guacpanel.demo.enabled' => false,
        'guacpanel.demo.login.username' => 'secret-demo@example.com',
        'guacpanel.demo.login.password' => 'SuperSecretDemoPass99',
    ]);

    $response = $this->get(route('login'));

    $response->assertOk();
    expect($response->getContent())->not->toContain('secret-demo@example.com')->not->toContain('SuperSecretDemoPass99');
});

test('H2: password change and expired password endpoints require state flag and current password', function () {
    $user = User::factory()->create([
        'force_password_change' => false,
        'password_expiry_at' => now()->addDays(30),
    ]);

    Setting::updateOrCreate([], ['password_expiry' => true]);

    // Rejected when force_password_change is false
    $this->actingAs($user)
        ->post(route('user.password.change.update'), [
            'current_password' => 'password',
            'password' => 'BrandNewPass123!',
            'password_confirmation' => 'BrandNewPass123!',
        ])
        ->assertForbidden();

    // Rejected when password is not expired
    $this->actingAs($user)
        ->post(route('user.password.expired.update'), [
            'current_password' => 'password',
            'password' => 'BrandNewPass123!',
            'password_confirmation' => 'BrandNewPass123!',
        ])
        ->assertForbidden();

    // Rejected without current_password even when forced
    $user->update(['force_password_change' => true]);
    $this->actingAs($user)
        ->post(route('user.password.change.update'), [
            'password' => 'BrandNewPass123!',
            'password_confirmation' => 'BrandNewPass123!',
        ])
        ->assertSessionHasErrors('current_password');
});

test('H3: 2FA QR code and recovery codes are hidden without recent password confirmation', function () {
    $user = User::factory()->create([
        'two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'),
        'two_factor_recovery_codes' => encrypt(json_encode(['code-one', 'code-two'])),
        'two_factor_confirmed_at' => now(),
    ]);

    $this->actingAs($user)
        ->get(route('user.index'))
        ->assertOk()
        ->assertInertia(
            fn($page) => $page
                ->where('qrCodeSvg', null)
                ->where('recoveryCodes', [])
                ->where('twoFactorSecretsLocked', true)
                ->where('user.two_factor_enabled', true),
        );

    // With recent password confirmation, secrets are visible
    $this->actingAs($user)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->get(route('user.two.factor'))
        ->assertOk()
        ->assertInertia(
            fn($page) => $page
                ->where('twoFactorSecretsLocked', false)
                ->where('recoveryCodes', ['code-one', 'code-two']),
        );
});

test('H4: typesense endpoints enforce permissions and never expose the raw API key', function () {
    config(['scout.typesense.client-settings.search_only_key' => 'RAW_TYPESENSE_SECRET_KEY']);

    $regularUser = User::factory()->create();
    $this->actingAs($regularUser)->get('/typesense/scoped-key')->assertForbidden();
    $this->actingAs($regularUser)
        ->postJson('/typesense/multi-search', [
            'searches' => [['collection' => 'users', 'q' => 'admin']],
        ])
        ->assertForbidden();

    $perm = Permission::firstOrCreate(['name' => 'view-users']);
    $admin = User::factory()->create();
    $admin->givePermissionTo($perm);

    $response = $this->actingAs($admin)->getJson('/typesense/scoped-key');
    $response->assertOk()->assertJson(['configured' => true]);
    expect($response->getContent())->not->toContain('RAW_TYPESENSE_SECRET_KEY');
});

test('H5: impersonation prevents vertical escalation and allows stopping under mandatory 2FA', function () {
    $impersonatePerm = Permission::firstOrCreate(['name' => 'impersonate-users']);
    $manageSettingsPerm = Permission::firstOrCreate(['name' => 'manage-settings']);

    $supportAgent = User::factory()->create([
        'two_factor_secret' => encrypt('secret'),
        'two_factor_confirmed_at' => now(),
    ]);
    $supportAgent->givePermissionTo($impersonatePerm);

    $higherAdmin = User::factory()->create();
    $higherAdmin->givePermissionTo($manageSettingsPerm);

    // Cannot impersonate user with higher permissions
    $this->actingAs($supportAgent)
        ->post(route('admin.user.impersonate.start', $higherAdmin))
        ->assertSessionHas('error');
    $this->assertAuthenticatedAs($supportAgent);

    // Can impersonate regular user and stop even when mandatory 2FA is enabled
    Setting::updateOrCreate([], ['two_factor_authentication' => true]);
    $regularTarget = User::factory()->create(['two_factor_secret' => null]);

    $this->actingAs($supportAgent)
        ->post(route('admin.user.impersonate.start', $regularTarget))
        ->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($regularTarget);

    $this->post(route('admin.user.impersonate.stop'))->assertRedirect(route('admin.user.index'));
    $this->assertAuthenticatedAs($supportAgent);
});

test('H6: audits never persist passwords, 2FA secrets, or restore tokens', function () {
    config(['audit.console' => true]);

    $user = User::factory()->create();
    $user->update([
        'password' => bcrypt('SecretPassword123!'),
        'two_factor_secret' => encrypt('TOPSECRET2FA'),
        'two_factor_recovery_codes' => encrypt(json_encode(['rec-1'])),
        'restore_token' => 'SENSITIVE_RESTORE_TOKEN',
    ]);

    $audits = Audit::where('auditable_id', $user->id)->get();
    expect($audits)->not->toBeEmpty();

    foreach ($audits as $audit) {
        $serialized = json_encode([$audit->old_values, $audit->new_values]);
        expect($serialized)
            ->not->toContain('password')
            ->not->toContain('two_factor_secret')
            ->not->toContain('two_factor_recovery_codes')
            ->not->toContain('restore_token')
            ->not->toContain('SENSITIVE_RESTORE_TOKEN');
    }
});

test('M1 & M2: regular users do not receive global dashboard metrics or future notifications', function () {
    $regularUser = User::factory()->create();

    $this->actingAs($regularUser)
        ->get(route('dashboard'))
        ->assertOk()
        ->assertInertia(
            fn($page) => $page
                ->where('canViewMetrics', false)
                ->where('stats', null)
                ->where('financialMetrics', null)
                ->where('usersByRole', []),
        );

    $this->actingAs($regularUser)->get('/charts')->assertForbidden();

    // Future scheduled notifications must not appear in user feed
    $viewNotifs = Permission::firstOrCreate(['name' => 'view-notifications']);
    $regularUser->givePermissionTo($viewNotifs);

    AppNotification::create([
        'user_id' => $regularUser->id,
        'scope' => 'user',
        'type' => 'info',
        'title' => 'Future Announcement',
        'message' => 'Not yet public',
        'scheduled_on' => now()->addDay(),
    ]);

    $this->actingAs($regularUser)
        ->getJson('/notifications')
        ->assertOk()
        ->assertJsonMissing(['title' => 'Future Announcement']);
});

test('M3: security headers are attached and guest pages only expose guest Ziggy routes', function () {
    $response = $this->get(route('login'));

    $response
        ->assertOk()
        ->assertHeader('X-Frame-Options', 'DENY')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

    expect($response->headers->get('Content-Security-Policy'))->toContain("frame-ancestors 'none'");
    expect($response->getContent())->not->toContain('admin.backup.download');
});

test('M4: account restore requires POST confirmation and clears restore token', function () {
    config(['guacpanel.user.account.restore_enabled' => true]);

    $user = User::factory()->create(['restore_token' => 'tok-restore-123']);
    $user->delete();

    $url = URL::temporarySignedRoute('uac.restore', now()->addDay(), ['token' => 'tok-restore-123']);

    // GET renders confirmation page without mutating state
    $this->get($url)->assertOk()->assertInertia(fn($page) => $page->component('Auth/ConfirmRestoreAccount'));
    expect(User::withTrashed()->find($user->id)->trashed())->toBeTrue();

    // POST restores the account and clears restore_token
    $this->post($url)->assertRedirect(route('login'));
    $restored = User::find($user->id);
    expect($restored)->not->toBeNull();
    expect($restored->restore_token)->toBeNull();
});

test('M5: nested sensitive request fields are redacted in exception emails and non-zip backups rejected', function () {
    config([
        'exceptions.emailExceptionEnabled' => true,
        'exceptions.emailExceptionsTo' => 'admin@example.com',
        'exceptions.emailExceptionFrom' => 'noreply@example.com',
    ]);
    Mail::fake();

    Route::post('/_boom_nested', function () {
        throw new RuntimeException('nested boom');
    })->middleware('web');

    $this->withSession(['_token' => 'test-token'])->post('/_boom_nested', [
        '_token' => 'test-token',
        'nested' => [
            'client_secret' => 's3cr3t',
            'api_key' => 'k3y',
            'safe' => 'hello',
        ],
    ]);

    Mail::assertSent(ExceptionOccurred::class, function (ExceptionOccurred $mail) {
        $content = (new ReflectionClass($mail))->getProperty('content')->getValue($mail);

        return $content['body']['nested']['client_secret'] === '[REDACTED]' &&
            $content['body']['nested']['api_key'] === '[REDACTED]' &&
            $content['body']['nested']['safe'] === 'hello';
    });

    // Non-zip file inside backup folder cannot be downloaded
    Storage::fake('local');
    Storage::disk('local')->put('GuacPanel/secret.env', 'APP_KEY=secret');
    config(['backup.backup.name' => 'GuacPanel', 'backup.backup.destination.disks' => ['local']]);

    $perm = Permission::firstOrCreate(['name' => 'manage-backups']);
    $admin = User::factory()->create();
    $admin->givePermissionTo($perm);

    $this->actingAs($admin)
        ->get(route('admin.backup.download', ['path' => base64_encode('GuacPanel/secret.env')]))
        ->assertRedirect()
        ->assertSessionHas('error');
});
