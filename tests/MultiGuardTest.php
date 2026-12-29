<?php

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\Facades\Impersonation;
use STS\FilamentImpersonate\ImpersonateManager;
use STS\FilamentImpersonate\Tests\Staff;
use STS\FilamentImpersonate\Tests\User;

/*
 * Customers sign in on `web` and staff on `admin`, in one shared session.
 * `web` is listed first, and the current panel uses `admin`.
 */
beforeEach(function () {
    Schema::create('staff', function (Blueprint $table) {
        $table->id();
        $table->string('name');
        $table->string('email')->unique();
        $table->string('password');
        $table->rememberToken();
        $table->timestamps();
        $table->softDeletes();
    });

    config([
        'auth.guards' => [
            'web' => ['driver' => 'session', 'provider' => 'users'],
            'admin' => ['driver' => 'session', 'provider' => 'staff'],
        ],
        'auth.providers.staff' => ['driver' => 'eloquent', 'model' => Staff::class],
    ]);

    $panel = Panel::make()->id('staff')->path('staff')->authGuard('admin');
    Filament::registerPanel($panel);
    Filament::setCurrentPanel($panel);

    $this->customer = createWithId(User::class, 42);
    $this->staff = createWithId(Staff::class, 7);
    $this->otherStaff = createWithId(Staff::class, 2);
});

function createWithId(string $model, int $id): User
{
    return $model::forceCreate([
        'id' => $id,
        'name' => "User {$id}",
        'email' => "user{$id}@example.com",
        'password' => 'password',
    ]);
}

function signIn(string $guard, User $user): void
{
    session()->put(auth()->guard($guard)->getName(), $user->id);
    auth()->forgetGuards();
}

function remember(string $guard, User $user): string
{
    $user->forceFill(['remember_token' => 'token'])->save();
    $cookie = auth()->guard($guard)->getRecallerName();
    request()->cookies->set($cookie, "{$user->id}|token|hash");

    return $cookie;
}

function signedInIds(): array
{
    auth()->forgetGuards();

    return ['web' => auth()->guard('web')->id(), 'admin' => auth()->guard('admin')->id()];
}

describe('impersonating from a panel while another guard is signed in', function () {
    beforeEach(function () {
        signIn('web', $this->customer);
        signIn('admin', $this->staff);
    });

    it('leaves the other guard alone when entering', function () {
        Impersonate::make()->impersonate($this->otherStaff);

        expect(signedInIds())->toBe(['web' => 42, 'admin' => 2]);
        expect(Impersonation::getImpersonatorGuardName())->toBe('admin');
        expect(Impersonation::getImpersonator()->is($this->staff))->toBeTrue();
    });

    it('does not sign in to an unrelated account with the same id when leaving', function () {
        createWithId(User::class, 7);

        Impersonate::make()->impersonate($this->otherStaff);
        $this->get(route('filament-impersonate.leave'));

        expect(signedInIds())->toBe(['web' => 42, 'admin' => 7]);
    });

    it('restores the impersonator when the other provider has no matching id', function () {
        Impersonate::make()->impersonate($this->otherStaff);
        $this->get(route('filament-impersonate.leave'));

        expect(signedInIds())->toBe(['web' => 42, 'admin' => 7]);
    });

    it('restores the impersonator after impersonating on the other guard', function () {
        createWithId(User::class, 7);

        Impersonate::make()->guard('web')->impersonate(createWithId(User::class, 50));
        expect(signedInIds())->toBe(['web' => 50, 'admin' => null]);

        $this->get(route('filament-impersonate.leave'));
        expect(signedInIds())->toBe(['web' => null, 'admin' => 7]);
    });

    it('uses the panel guard when the same user is signed in to both guards', function () {
        config(['auth.guards.admin.provider' => 'users']);
        $user = createWithId(User::class, 7);
        signIn('web', $user);
        signIn('admin', $user);

        // Filament's Authenticate middleware does this on every panel request
        auth()->shouldUse('admin');

        Impersonate::make()->impersonate($this->customer);
        expect(signedInIds())->toBe(['web' => 7, 'admin' => 42]);

        $this->get(route('filament-impersonate.leave'));
        expect(signedInIds())->toBe(['web' => 7, 'admin' => 7]);
    });
});

it('keeps a guard that signs in during impersonation signed in after leaving', function () {
    signIn('admin', $this->staff);
    Impersonate::make()->impersonate($this->otherStaff);
    signIn('web', $this->customer);

    $this->get(route('filament-impersonate.leave'));

    expect(signedInIds())->toBe(['web' => 42, 'admin' => 7]);
});

describe('calling enter() directly while another guard is signed in', function () {
    beforeEach(function () {
        createWithId(User::class, 7);
        signIn('web', $this->customer);
        signIn('admin', $this->staff);
    });

    it('finds the guard the impersonator is signed in to', function () {
        Impersonation::enter($this->staff, $this->otherStaff, 'admin');
        expect(signedInIds())->toBe(['web' => 42, 'admin' => 2]);

        Impersonation::leave();
        expect(signedInIds())->toBe(['web' => 42, 'admin' => 7]);
    });

    it('does not confuse users from different providers that share an id', function () {
        signIn('web', User::find(7));

        Impersonation::enter($this->staff, $this->otherStaff, 'admin');

        expect(signedInIds())->toBe(['web' => 7, 'admin' => 2]);
    });

    it('tells apart users of the same model on different guards', function () {
        config(['auth.guards.admin.provider' => 'users']);

        Impersonation::enter(User::find(7), createWithId(User::class, 50), 'admin');
        expect(signedInIds())->toBe(['web' => 42, 'admin' => 50]);

        Impersonation::leave();
        expect(signedInIds())->toBe(['web' => 42, 'admin' => 7]);
    });

    it('accepts a subclass of the signed-in user model', function () {
        $staff = (new class extends Staff {})->newQuery()->find(7);

        Impersonation::enter($staff, $this->otherStaff, 'admin');
        expect(signedInIds())->toBe(['web' => 42, 'admin' => 2]);

        expect(Impersonation::leave())->toBeTrue();
        expect(signedInIds())->toBe(['web' => 42, 'admin' => 7]);
    });

    it('remembers the default guard it entered with', function () {
        auth()->shouldUse('admin');
        Impersonation::enter($this->staff, $this->otherStaff);
        expect(Impersonation::getImpersonatorGuardUsingName())->toBe('admin');

        auth()->shouldUse('web');
        Impersonation::leave();

        expect(signedInIds())->toBe(['web' => 42, 'admin' => 7]);
    });
});

it('finishes an impersonation that was started without a recorded guard', function () {
    // The session as v5.8 left it after enter() without a guard name, when `admin` was the default
    signIn('admin', $this->otherStaff);
    session()->put([
        ImpersonateManager::SESSION_KEY => 42,
        ImpersonateManager::SESSION_GUARD => 'web',
        ImpersonateManager::SESSION_GUARD_USING => null,
    ]);

    expect(Impersonation::leave())->toBeTrue();
    expect(signedInIds())->toBe(['web' => 42, 'admin' => null]);
});

it('falls back to the signed-in guard when the impersonator is not signed in anywhere', function () {
    signIn('admin', $this->staff);

    Impersonation::enter(createWithId(Staff::class, 9), $this->otherStaff, 'admin');

    expect(Impersonation::getImpersonatorGuardName())->toBe('admin');
});

describe('remember me cookies', function () {
    beforeEach(function () {
        signIn('web', $this->customer);
        signIn('admin', $this->staff);
        $this->cookie = remember('admin', $this->staff);
        $this->target = createWithId(User::class, 50);
    });

    it('sets the cookie aside so it cannot end an impersonation on another guard', function () {
        Impersonate::make()->guard('web')->impersonate($this->target);

        expect(signedInIds())->toBe(['web' => 50, 'admin' => null]);
        expect(Impersonation::isImpersonating())->toBeTrue();
        expect(cookie()->queued($this->cookie)->isCleared())->toBeTrue();
    });

    it('restores the cookie with its full lifetime when leaving', function () {
        Impersonate::make()->guard('web')->impersonate($this->target);

        $response = $this->get(route('filament-impersonate.leave'));

        $response->assertCookie($this->cookie, '7|token|hash');
        expect($response->getCookie($this->cookie)->getExpiresTime())->toBeGreaterThan(now()->addDays(399)->timestamp);
        expect(signedInIds())->toBe(['web' => null, 'admin' => 7]);
    });

    it('leaves cookies alone when impersonating on the same guard', function () {
        $webCookie = auth()->guard('web')->getRecallerName();
        request()->cookies->set($webCookie, '42|token|hash');

        Impersonate::make()->impersonate($this->otherStaff);

        expect(signedInIds())->toBe(['web' => 42, 'admin' => 2]);
        expect(Impersonation::isImpersonating())->toBeTrue();
        expect(cookie()->hasQueued($this->cookie))->toBeFalse();
        expect(cookie()->hasQueued($webCookie))->toBeFalse();
    });
});

it('skips a default guard that is not session based when finding the impersonator', function () {
    signIn('web', $this->customer);
    config(['auth.guards.api' => ['driver' => 'proxy', 'provider' => 'users']]);
    auth()->viaRequest('proxy', fn () => auth()->guard('web')->user());
    auth()->shouldUse('api');

    expect(Impersonation::enter($this->customer, createWithId(User::class, 50), 'web'))->toBeTrue();
    expect(signedInIds()['web'])->toBe(50);

    expect(Impersonation::leave())->toBeTrue();
    expect(signedInIds()['web'])->toBe(42);
});
