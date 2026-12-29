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

/** Sign in with "remember me", and send the cookie that Laravel creates with the current request. */
function signInAndRemember(string $guard, User $user): string
{
    auth()->guard($guard)->login($user, remember: true);
    $cookie = cookie()->queued(auth()->guard($guard)->getRecallerName());

    cookie()->unqueue($cookie->getName());
    request()->cookies->set($cookie->getName(), $cookie->getValue());
    auth()->forgetGuards();

    return $cookie->getName();
}

function signedInIds(): array
{
    auth()->forgetGuards();

    // Not id(), which returns the session's id even if that user no longer exists
    return ['web' => auth()->guard('web')->user()?->id, 'admin' => auth()->guard('admin')->user()?->id];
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

    it('finds the right guard when both hold the same user', function (string $guard) {
        config(['auth.guards.admin.provider' => 'users']);
        signIn('web', User::find(7));

        Impersonation::enter(auth()->guard($guard)->user(), $this->customer, $guard);
        expect(signedInIds())->toBe([...['web' => 7, 'admin' => 7], $guard => 42]);

        Impersonation::leave();
        expect(signedInIds())->toBe(['web' => 7, 'admin' => 7]);
    })->with(['web', 'admin']);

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
        Schema::table('users', fn (Blueprint $table) => $table->rememberToken());

        $this->webCookie = signInAndRemember('web', $this->customer);
        $this->cookie = signInAndRemember('admin', $this->staff);
        $this->webCookieValue = request()->cookies->get($this->webCookie);
        $this->cookieValue = request()->cookies->get($this->cookie);
        $this->target = createWithId(User::class, 50);
    });

    it('starts with cookies that can sign the users back in', function () {
        session()->flush();

        expect(signedInIds())->toBe(['web' => 42, 'admin' => 7]);
    });

    it('sets aside the cookies of both guards so they cannot end the impersonation', function () {
        Impersonate::make()->guard('web')->impersonate($this->target);

        expect(signedInIds())->toBe(['web' => 50, 'admin' => null]);
        expect(Impersonation::isImpersonating())->toBeTrue();
        expect(cookie()->queued($this->cookie)->isCleared())->toBeTrue();
        expect(cookie()->queued($this->webCookie)->isCleared())->toBeTrue();
    });

    it('restores the cookies with their full lifetime when leaving', function () {
        Impersonate::make()->guard('web')->impersonate($this->target);

        $response = $this->get(route('filament-impersonate.leave'));

        $response->assertCookie($this->cookie, $this->cookieValue);
        $response->assertCookie($this->webCookie, $this->webCookieValue);
        expect($response->getCookie($this->cookie)->getExpiresTime())->toBeGreaterThan(now()->addDays(399)->timestamp);
        expect(signedInIds())->toBe(['web' => null, 'admin' => 7]);
    });

    it('uses the lifetime set on the guard', function () {
        auth()->guard('admin')->setRememberDuration(30);
        Impersonate::make()->guard('web')->impersonate($this->target);

        $response = $this->get(route('filament-impersonate.leave'));

        expect($response->getCookie($this->cookie)->getExpiresTime())
            ->toBeGreaterThan(now()->addMinutes(28)->timestamp)
            ->toBeLessThan(now()->addMinutes(32)->timestamp);
    });

    it('restores a cookie saved by an older version as a session cookie', function () {
        Impersonate::make()->impersonate($this->otherStaff);
        session()->put(ImpersonateManager::REMEMBER_PREFIX, ['remember_web_old', '42|token|hash']);

        $response = $this->get(route('filament-impersonate.leave'));

        $response->assertCookie('remember_web_old', '42|token|hash');
        expect($response->getCookie('remember_web_old')->getExpiresTime())->toBe(0);
    });

    it('keeps the cookie when entering fails', function () {
        $target = Mockery::mock(User::class)->makePartial();
        $target->shouldReceive('getAuthIdentifier')->once()->andThrow(new RuntimeException('Failed'));
        $target->shouldReceive('getAuthIdentifier')->andReturn(50);

        expect(Impersonation::enter($this->staff, $target, 'web'))->toBeFalse();

        expect(cookie()->hasQueued($this->cookie))->toBeFalse();
        expect(signedInIds()['admin'])->toBe(7);
    });

    it('leaves the cookies of other guards alone', function () {
        Impersonate::make()->impersonate($this->otherStaff);

        expect(signedInIds())->toBe(['web' => 42, 'admin' => 2]);
        expect(cookie()->queued($this->cookie)->isCleared())->toBeTrue();
        expect(cookie()->hasQueued($this->webCookie))->toBeFalse();

        $response = $this->get(route('filament-impersonate.leave'));

        $response->assertCookie($this->cookie, $this->cookieValue);
        $response->assertCookieMissing($this->webCookie);
        expect(signedInIds())->toBe(['web' => 42, 'admin' => 7]);
    });

    it('restores the impersonator when the target was deleted', function (string $guard) {
        $target = $guard === 'web' ? $this->target : $this->otherStaff;
        Impersonate::make()->guard($guard)->impersonate($target);
        $target->delete();

        expect(signedInIds()[$guard])->toBeNull();
        expect(Impersonation::isImpersonating())->toBeTrue();

        expect(Impersonation::leave())->toBeTrue();
        expect(signedInIds()['admin'])->toBe(7);
        expect(cookie()->queued($this->cookie)->getValue())->toBe($this->cookieValue);
    })->with(['web', 'admin']);
});

it('skips guards that are not session based when finding the impersonator', function () {
    signIn('web', $this->customer);
    config(['auth.guards' => ['api' => ['driver' => 'proxy', 'provider' => 'users'], ...config('auth.guards')]]);
    auth()->viaRequest('proxy', fn () => auth()->guard('web')->user());
    auth()->shouldUse('api');

    expect(Impersonation::enter(auth()->user(), createWithId(User::class, 50), 'web'))->toBeTrue();
    expect(signedInIds()['web'])->toBe(50);

    expect(Impersonation::leave())->toBeTrue();
    expect(signedInIds()['web'])->toBe(42);
});

it('does not touch unrelated guards once it has found the impersonator', function () {
    signIn('web', $this->customer);
    config([
        'auth.guards.tenant' => ['driver' => 'session', 'provider' => 'tenants'],
        'auth.providers.tenants' => ['driver' => 'database', 'table' => 'users', 'connection' => 'not_configured'],
    ]);

    // The default guard isn't usable either
    auth()->shouldUse('tenant');

    expect(Impersonation::enter(auth()->guard('web')->user(), createWithId(User::class, 50), 'web'))->toBeTrue();
    expect(Impersonation::leave())->toBeTrue();
    expect(signedInIds()['web'])->toBe(42);
});
