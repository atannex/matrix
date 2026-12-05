<?php

declare(strict_types=1);

namespace Atannex\Matrix;

use Atannex\Matrix\Contracts\Engageable;
use Atannex\Matrix\Contracts\Moderatable;
use Atannex\Matrix\Contracts\ResolvesActors;
use Atannex\Matrix\Enums\ReportStatus;
use Atannex\Matrix\Enums\Status;
use Atannex\Matrix\Events\Engagement;
use Atannex\Matrix\Events\Moderated;
use Atannex\Matrix\Exceptions\EngagementRefused;
use Atannex\Matrix\Models\Comment;
use Atannex\Matrix\Models\Review;
use Atannex\Matrix\Signals\Registry;
use Atannex\Matrix\Signals\Signal;
use Atannex\Matrix\Support\Connections;
use Atannex\Matrix\Support\Counters;
use Atannex\Matrix\Support\Moderation;
use Atannex\Matrix\Support\Throttle;
use Atannex\Matrix\Support\Tokens;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * The engagement matrix: every signal, the counters, and the rules that
 * decide who may send what to which item.
 *
 *     Matrix::for($post)->like();
 *     Matrix::for($post, $actor)->rate(4);
 *     Matrix::stats($post)->views;
 *     Matrix::extend(new PledgeSignal);
 */
final class Matrix
{
    /** Who is moderating while moderate() saves (null: whoever the request is). */
    private ?Actor $moderator = null;

    public function __construct(
        private readonly Registry $signals,
        private readonly Counters $counters,
        private readonly ResolvesActors $actors,
        private readonly Throttle $throttle,
        private readonly Tokens $tokens,
        private readonly Moderation $moderation,
    ) {}

    /*
    |--------------------------------------------------------------------------
    | Entry points
    |--------------------------------------------------------------------------
    */

    /**
     * Engage with an item as an actor (the current one by default).
     */
    public function for(Model $item, ?Actor $actor = null): Subject
    {
        if (! $item instanceof Engageable) {
            throw new InvalidArgumentException(get_class($item).' does not implement '.Engageable::class.'.');
        }

        return new Subject($this, $item, $actor);
    }

    /**
     * The actor making the current request.
     */
    public function actor(): Actor
    {
        return $this->actors->current();
    }

    /**
     * An actor for an account outside a request.
     */
    public function actorFor(Authenticatable $user): Actor
    {
        return Actor::forUser($user);
    }

    public function stats(Model $item): Stats
    {
        return $this->counters->for($item);
    }

    /**
     * @param  iterable<Model>  $items
     * @return array<string, Stats> keyed by "{morph type}|{key}"
     */
    public function statsFor(iterable $items): array
    {
        return $this->counters->many($items);
    }

    /**
     * The actor's own engagement with many items (what Subject::state()
     * returns for one), in at most one query per signal and model type, so
     * a feed costs the same as a single item. Keyed by "{morph type}|{key}".
     *
     * @param  iterable<Model>  $items
     * @return array<string, array{reaction: ?string, ratings: array<string, int>, review: int|string|null, bookmarked: bool, following: bool, reported: bool}>
     */
    public function statesFor(iterable $items, ?Actor $actor = null): array
    {
        $actor ??= $this->actor();
        $states = [];

        foreach (collect($items)->filter()->groupBy(fn (Model $item) => $item->getMorphClass()) as $type => $group) {
            // The actor's rows of a signal about these items; null when none of them takes the signal.
            $rows = fn (string $signal) => $group->contains(fn (Model $item) => $this->supports($item, $signal))
                ? $this->signals->get($signal)->newQuery($type)
                    ->where('engageable_type', $type)
                    ->whereIn('engageable_id', $group->map->getKey()->all())
                    ->where('actor_key', $actor->key)
                : null;

            $reactions = $rows('reaction')?->pluck('type', 'engageable_id') ?? collect();
            $ratings = ($rows('rating')?->get(['engageable_id', 'dimension', 'value']) ?? collect())->groupBy('engageable_id');
            // Oldest first, so the latest review per item is the one kept.
            $reviews = $rows('review')?->orderBy('created_at')->orderBy('id')->pluck('id', 'engageable_id') ?? collect();
            $bookmarked = ($rows('bookmark')?->distinct()->pluck('engageable_id') ?? collect())->flip();
            $following = ($rows('follow')?->pluck('engageable_id') ?? collect())->flip();
            $reported = ($rows('report')?->where('status', ReportStatus::Open->value)->pluck('engageable_id') ?? collect())->flip();

            foreach ($group as $item) {
                $key = $item->getKey();
                $has = fn (string $signal) => $this->supports($item, $signal);

                $states[$type.'|'.$key] = [
                    'reaction' => $has('reaction') ? $reactions->get($key) : null,
                    'ratings' => $has('rating') ? $ratings->get($key, collect())->mapWithKeys(fn (Model $rating) => [$rating->dimension => (int) $rating->value])->all() : [],
                    'review' => $has('review') ? $reviews->get($key) : null,
                    'bookmarked' => $has('bookmark') && $bookmarked->has($key),
                    'following' => $has('follow') && $following->has($key),
                    'reported' => $has('report') && $reported->has($key),
                ];
            }
        }

        return $states;
    }

    public function token(Model $item): string
    {
        if (config('matrix.cookie.issue_on_render', true)) {
            $this->actors->guestKey(); // once per request; queues the cookie when the browser has none
        }

        return $this->tokens->issue($item);
    }

    /*
    |--------------------------------------------------------------------------
    | Signals
    |--------------------------------------------------------------------------
    */

    /**
     * @template T of Signal
     *
     * @param  string|class-string<T>  $name
     * @return ($name is class-string<T> ? T : Signal)
     */
    public function signal(string $name): Signal
    {
        if (class_exists($name)) {
            foreach ($this->signals->all() as $signal) {
                if ($signal instanceof $name) {
                    return $signal;
                }
            }
        }

        return $this->signals->get($name);
    }

    /**
     * @return array<string, Signal>
     */
    public function signals(): array
    {
        return $this->signals->all();
    }

    /**
     * Add (or replace) a signal.
     */
    public function extend(Signal $signal): void
    {
        $this->signals->register($signal);
    }

    /**
     * Whether the item's model takes this signal at all.
     */
    public function supports(Model $item, string $signal): bool
    {
        if (! $item instanceof Engageable || ! $this->signals->has($signal)) {
            return false;
        }

        $allowed = $item->matrixSignals();

        return $allowed === null || in_array($signal, $allowed, true);
    }

    /**
     * May the actor send this signal to the item right now? Interactive
     * signals throw when not; tracking signals return false.
     *
     * @throws EngagementRefused
     */
    public function guard(Model $item, string $signal, Actor $actor, bool $ignoreClosed = false): bool
    {
        $refusal = match (true) {
            ! $this->supports($item, $signal) => EngagementRefused::unsupported($signal),
            ! $ignoreClosed && ! $item->acceptsEngagement($signal) => EngagementRefused::closed($signal),
            $actor->isGuest() && ! $this->signals->get($signal)->allowsGuests() => EngagementRefused::signIn(),
            default => null,
        };

        if ($refusal === null) {
            return true;
        }

        if ($this->signals->get($signal)->interactive()) {
            throw $refusal;
        }

        return false;
    }

    /*
    |--------------------------------------------------------------------------
    | Moderation
    |--------------------------------------------------------------------------
    */

    /**
     * Whether the actor moderates, optionally for one comment or review.
     */
    public function isModerator(?Actor $actor, ?Model $content = null): bool
    {
        return $this->moderation->isModerator($actor, $content);
    }

    /**
     * Decide who moderates, e.g. fn ($user) => $user->hasRole('editor').
     */
    public function moderatorsUsing(?Closure $callback): void
    {
        $this->moderation->moderatorsUsing($callback);
    }

    /**
     * Hold what some signed-in users write for a moderator (Moderation::holdUsing).
     */
    public function holdUsing(?Closure $callback): void
    {
        $this->moderation->holdUsing($callback);
    }

    /**
     * Set a comment's or review's status (moderators only).
     */
    public function moderate(Model&Moderatable $content, Status $status, Actor $moderator): Model
    {
        if (! $this->isModerator($moderator, $content)) {
            throw EngagementRefused::forbidden();
        }

        // writtenContentChanged() announces the change in the moderator's name.
        $this->moderator = $moderator;

        try {
            $content->forceFill(['status' => $status])->save();
        } finally {
            $this->moderator = null;
        }

        return $content;
    }

    /**
     * Keep the commented item's totals in step and announce moderation;
     * called by the Comment model whenever a comment changes.
     */
    public function commentsChanged(Comment $comment, bool $created = false): void
    {
        $this->writtenContentChanged($comment, 'comment', 'comments', $created);
    }

    public function reviewsChanged(Review $review, bool $created = false): void
    {
        $this->writtenContentChanged($review, 'review', 'reviews', $created);
    }

    private function writtenContentChanged(Comment|Review $content, string $signal, string $metric, bool $created): void
    {
        $type = $content->getAttribute('engageable_type');
        $id = $content->getAttribute('engageable_id');

        // Forms hand ids over as numeric strings or floats.
        if (is_float($id) || (is_string($id) && ctype_digit($id))) {
            $id = (int) $id;
        }

        if ($type === null || $id === null || ! $this->signals->has($signal)) {
            return;
        }

        $this->counters->refresh($type, $id, $this->signals->get($signal));

        $live = $content->exists && ! (method_exists($content, 'trashed') && $content->trashed());
        $statusChanged = ! $created && $content->wasChanged('status');

        if ($live && $content->isApproved() && ($created || $statusChanged)) {
            $this->counters->incrementKey($type, $id, [], [$metric => 1]);
        }

        if ($live && $statusChanged) {
            // getPrevious() is Laravel 12+; on 11 the original is still unsynced inside `saved`.
            $from = method_exists($content, 'getPrevious')
                ? ($content->getPrevious()['status'] ?? null)
                : $content->getRawOriginal('status');

            $this->dispatch(new Moderated($content, $this->moderator ?? $this->actor(), $content, [
                'from' => $from instanceof Status ? $from : Status::tryFrom((string) $from),
                'to' => $content->status,
            ]));
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Housekeeping
    |--------------------------------------------------------------------------
    */

    /**
     * Carry a guest's engagement over to the account that just signed in.
     *
     * @return int items whose totals changed
     */
    public function claim(string $guestKey, Actor $account): int
    {
        // Only a guest's rows move: never another account's.
        if ($account->isGuest() || ! str_starts_with($guestKey, 'guest_')) {
            return 0;
        }

        $affected = [];

        // Each signal moves the guest's rows on every connection that holds engagement (Support\Connections).
        $transfer = function () use ($guestKey, $account, &$affected) {
            foreach ($this->signals->all() as $signal) {
                foreach ($signal->transfer($guestKey, $account) as $item) {
                    $affected[$item['type'].'|'.$item['id']] = $item;
                }
            }
        };

        $this->transactionOnEach(Connections::all(), $transfer);

        // Merged rows change unique viewers, likes and ratings: recount those items.
        foreach ($affected as $item) {
            $this->counters->recountKey($item['type'], $item['id']);
        }

        return count($affected);
    }

    /**
     * Remove everything recorded about an item (it was deleted for good).
     */
    public function forget(Model $item): void
    {
        $this->forgetKey($item->getMorphClass(), $item->getKey());
    }

    /**
     * Remove everything recorded about an item by morph type and key.
     */
    public function forgetKey(string $type, int|string $id): void
    {
        $this->forgetKeys($type, [$id]);
    }

    /**
     * forgetKey() for several items of one type, a batch of rows per query.
     *
     * @param  array<int, int|string>  $ids
     */
    public function forgetKeys(string $type, array $ids): void
    {
        foreach ($this->signals->all() as $signal) {
            $signal->forgetMany($type, $ids);
        }

        $this->counters->forgetMany($type, $ids);
    }

    /**
     * An account is being deleted: remove what belongs to it, anonymise the
     * rest and recount the items it touched.
     *
     * @return int items whose totals changed
     */
    public function forgetUser(Authenticatable|int|string $user): int
    {
        $id = $user instanceof Authenticatable ? $user->getAuthIdentifier() : $user;
        $affected = [];

        $this->transactionOnEach(Connections::all(), function () use ($id, &$affected) {
            foreach ($this->signals->all() as $signal) {
                foreach ($signal->forgetUser($id) as $item) {
                    $affected[$item['type'].'|'.$item['id']] = $item;
                }
            }
        });

        foreach ($affected as $item) {
            $this->counters->recountKey($item['type'], $item['id']);
        }

        return count($affected);
    }

    public function dispatch(Engagement $event): void
    {
        // Resolved per call, so Event::fake() and late listeners see it.
        app(Dispatcher::class)->dispatch($event);
    }

    /*
    |--------------------------------------------------------------------------
    | Services
    |--------------------------------------------------------------------------
    */

    public function counters(): Counters
    {
        return $this->counters;
    }

    public function throttle(): Throttle
    {
        return $this->throttle;
    }

    public function tokens(): Tokens
    {
        return $this->tokens;
    }

    public function moderation(): Moderation
    {
        return $this->moderation;
    }

    public function actors(): ResolvesActors
    {
        return $this->actors;
    }

    /**
     * Run $work inside a transaction on each connection, nested, so it is
     * kept or rolled back on all of them together as far as each database allows.
     *
     * @param  list<string|null>  $connections
     */
    private function transactionOnEach(array $connections, callable $work): void
    {
        if ($connections === []) {
            $work();

            return;
        }

        $first = array_shift($connections);
        DB::connection($first)->transaction(fn () => $this->transactionOnEach($connections, $work));
    }
}
