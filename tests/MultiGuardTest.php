<?php

use Filament\Facades\Filament;
use Filament\Panel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use STS\FilamentImpersonate\Actions\Impersonate;
use STS\FilamentImpersonate\Facades\Impersonation;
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

    it('matches ids regardless of type', function () {
        $this->staff->mergeCasts(['id' => 'string']);
        expect($this->staff->getAuthIdentifier())->toBe('7');

        Impersonation::enter($this->staff, $this->otherStaff, 'admin');

        expect(Impersonation::getImpersonatorGuardName())->toBe('admin');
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
