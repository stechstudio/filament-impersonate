<?php

namespace STS\FilamentImpersonate;

use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use STS\FilamentImpersonate\Events\EnterImpersonation;
use STS\FilamentImpersonate\Events\LeaveImpersonation;

class ImpersonateManager
{
    const SESSION_KEY = 'impersonated_by';
    const SESSION_GUARD = 'impersonator_guard';
    const SESSION_GUARD_USING = 'impersonator_guard_using';
    const REMEMBER_PREFIX = 'remember_web';

    public function isImpersonating(): bool
    {
        return session()->has(static::SESSION_KEY);
    }

    public function getImpersonatorId(): int|string|null
    {
        return session(static::SESSION_KEY);
    }

    public function getImpersonator(): ?Authenticatable
    {
        $id = $this->getImpersonatorId();

        if (is_null($id)) {
            return null;
        }

        return $this->findUserByGuard($id, $this->getImpersonatorGuardName());
    }

    public function getImpersonatorGuardName(): ?string
    {
        return session(static::SESSION_GUARD);
    }

    public function getImpersonatorGuardUsingName(): ?string
    {
        return session(static::SESSION_GUARD_USING);
    }

    public function enter(Authenticatable $from, Authenticatable $to, ?string $guardName = null): bool
    {
        try {
            $fromId = $from->getAuthIdentifier();
            $toId = $to->getAuthIdentifier();
            $currentGuard = $this->findGuardNameFor($from);

            // Record the real name, since the default guard can differ by the time we leave
            $guardName ??= auth()->getDefaultDriver();

            // Resolve both guards and capture session keys before manipulating state
            $fromGuard = $this->resolveSessionGuard($currentGuard);
            $toGuard = $this->resolveSessionGuard($guardName);

            session()->put(static::SESSION_KEY, $fromId);
            session()->put(static::SESSION_GUARD, $currentGuard);
            session()->put(static::SESSION_GUARD_USING, $guardName);

            // Clear current user from session (no events fired)
            session()->forget($fromGuard->getName());
            session()->forget($fromGuard->getRecallerName());

            // Set target user in session (no events fired, no session ID migration)
            session()->put($toGuard->getName(), $toId);

            $this->saveAuthCookieInSession();

            // Force auth to re-read from session
            auth()->forgetGuards();
        } catch (\Throwable $e) {
            Log::warning('Impersonation enter() failed: '.$e->getMessage(), [
                'guard' => $guardName,
                'from' => $from->getAuthIdentifier(),
                'to' => $to->getAuthIdentifier(),
            ]);

            $this->clear();

            return false;
        }

        event(new EnterImpersonation($from, $to));

        return true;
    }

    public function leave(): bool
    {
        try {
            // Impersonations started before v5.9 may not have recorded a guard
            $usingGuard = $this->getImpersonatorGuardUsingName() ?? $this->getCurrentAuthGuardName();

            $impersonated = auth()->guard($usingGuard)->user();
            $impersonator = $this->findUserByGuard($this->getImpersonatorId(), $this->getImpersonatorGuardName());

            if (! $impersonator) {
                $this->clear();
                return false;
            }

            // Resolve both guards and capture session keys before manipulating state
            $currentGuard = $this->resolveSessionGuard($usingGuard);
            $impersonatorGuard = $this->resolveSessionGuard($this->getImpersonatorGuardName());

            // Clear impersonated user from session
            session()->forget($currentGuard->getName());
            session()->forget($currentGuard->getRecallerName());

            // Restore impersonator in session
            session()->put($impersonatorGuard->getName(), $impersonator->getAuthIdentifier());

            // Force auth to re-read from session
            auth()->forgetGuards();

            $this->extractAuthCookieFromSession();
            $this->clear();
        } catch (\Throwable $e) {
            Log::warning('Impersonation leave() failed: '.$e->getMessage());

            $this->clear();

            return false;
        }

        event(new LeaveImpersonation($impersonator, $impersonated));

        return true;
    }

    public function clear(): void
    {
        session()->forget([
            static::SESSION_KEY,
            static::SESSION_GUARD,
            static::SESSION_GUARD_USING,
            static::REMEMBER_PREFIX,
        ]);
    }

    protected function resolveSessionGuard(?string $guardName): SessionGuard
    {
        $guard = auth()->guard($guardName);

        if (! $guard instanceof SessionGuard) {
            throw new \RuntimeException(
                "Impersonation requires a session-based auth guard. Guard [{$guardName}] is not a session guard."
            );
        }

        return $guard;
    }

    protected function findUserByGuard(int|string $id, ?string $guardName): ?Authenticatable
    {
        if (empty($guardName)) {
            $guardName = config('auth.defaults.guard', 'web');
        }

        $providerName = config("auth.guards.{$guardName}.provider");

        if (empty($providerName)) {
            return null;
        }

        return auth()->createUserProvider($providerName)?->retrieveById($id);
    }

    /**
     * Find the guard this user is signed in to. Other guards can be signed in
     * to different users in the same session, so the user has to match. The
     * default guard goes first, because Filament sets it to the panel's guard.
     */
    protected function findGuardNameFor(Authenticatable $user): ?string
    {
        // Stop at the first match, since unrelated guards may not be usable on this request
        foreach ([auth()->getDefaultDriver(), ...array_keys(config('auth.guards'))] as $name) {
            $guard = auth()->guard($name);

            if ($guard instanceof SessionGuard && $this->isSameUser($guard->user(), $user)) {
                return $name;
            }
        }

        return $this->getCurrentAuthGuardName();
    }

    protected function isSameUser(?Authenticatable $current, Authenticatable $user): bool
    {
        if ($current instanceof Model && $user instanceof Model) {
            return $current->is($user);
        }

        return $current !== null
            && $current::class === $user::class
            && $current->getAuthIdentifier() === $user->getAuthIdentifier();
    }

    protected function getCurrentAuthGuardName(): ?string
    {
        foreach (array_keys(config('auth.guards')) as $guard) {
            if (auth()->guard($guard)->check()) {
                return $guard;
            }
        }

        return null;
    }

    /**
     * Set aside the impersonator's "remember me" cookie while a different guard
     * is in use. Otherwise it would sign them back in to their own guard, and
     * that login would end the impersonation. On the same guard the target's
     * session takes priority over the cookie, so it can stay.
     */
    protected function saveAuthCookieInSession(): void
    {
        $guardName = $this->getImpersonatorGuardName();

        if ($guardName === $this->getImpersonatorGuardUsingName()) {
            return;
        }

        $key = $this->resolveSessionGuard($guardName)->getRecallerName();
        $val = request()->cookies->get($key);

        if (! $val) {
            return;
        }

        // Laravel remembers logins for 576,000 minutes (400 days) by default
        $minutes = config("auth.guards.{$guardName}.remember", 576000);

        session()->put(static::REMEMBER_PREFIX, [$key, $val, $minutes]);

        // Remove it from this request too, as later middleware may check the guard
        request()->cookies->remove($key);
        cookie()->queue(cookie()->forget($key));
    }

    protected function extractAuthCookieFromSession(): void
    {
        $saved = session(static::REMEMBER_PREFIX);

        if (! is_array($saved) || count($saved) < 2) {
            return;
        }

        // Versions before v5.9 didn't save a lifetime, so those stay session cookies
        cookie()->queue($saved[0], $saved[1], $saved[2] ?? 0);
    }
}
