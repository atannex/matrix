<?php

declare(strict_types=1);

namespace Atannex\Matrix\Listeners;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Matrix;
use Atannex\Matrix\Support\ActorResolver;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * On sign-in (including right after registration), what the browser did as
 * a guest becomes part of the account.
 */
final class ClaimGuestActivity
{
    public function __construct(
        private readonly Matrix $matrix,
    ) {}

    public function handle(Login $event): void
    {
        if ($event->guard !== (config('matrix.guard') ?? config('auth.defaults.guard')) || ! is_a($event->user, (string) config('matrix.user_model'))) {
            return;
        }

        // Never let bookkeeping break a sign-in.
        try {
            $actors = $this->matrix->actors();
            // Only a browser that already has a guest id has anything to claim.
            $guestKey = $actors instanceof ActorResolver ? $actors->knownGuestKey() : $actors->guestKey();

            if ($guestKey !== null) {
                $this->matrix->claim($guestKey, Actor::forUser($event->user));
            }
        } catch (Throwable $e) {
            Log::warning('Could not claim guest engagement on sign-in.', [
                'user_id' => $event->user->getAuthIdentifier(),
                'error' => $e->getMessage(),
            ]);
        }
    }
}
