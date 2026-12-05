<?php

declare(strict_types=1);

namespace Atannex\Matrix\Signals;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Events\Followed;
use Atannex\Matrix\Events\Unfollowed;
use Atannex\Matrix\Models\Follow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Following an item (an author, a topic, a story) for updates.
 *
 * Metrics: followers.
 */
class FollowSignal extends Signal
{
    public function name(): string
    {
        return 'follow';
    }

    public function belongsToAccount(): bool
    {
        return true;
    }

    public function owns(string $metric): bool
    {
        return $metric === 'followers';
    }

    public function recount(string $type, int|string $id): array
    {
        $count = $this->base($type)->where('engageable_type', $type)->where('engageable_id', $id)->count();

        return $count > 0 ? ['followers' => $count] : [];
    }

    public function has(Model $item, Actor $actor): bool
    {
        return $this->about($item)->where('actor_key', $actor->key)->exists();
    }

    /**
     * Follow the item. $notify sets whether updates are wanted (new follows
     * default to yes); null leaves an existing follow's choice alone.
     */
    public function follow(Model $item, Actor $actor, ?bool $notify = null): Follow
    {
        $this->matrix()->guard($item, $this->name(), $actor);

        try {
            $follow = $this->newQuery($item)->createOrFirst(
                $this->subjectKey($item) + ['actor_key' => $actor->key],
                ['user_id' => $actor->userId(), 'ip_address' => $actor->anonymizedIp(), 'notify' => $notify ?? true],
            );
        } catch (UniqueConstraintViolationException) {
            return $this->follow($item, $actor, $notify); // created and removed by other requests meanwhile
        }

        if ($follow->wasRecentlyCreated) {
            $this->counters()->increment($item, ['followers' => 1]);
            $this->matrix()->dispatch(new Followed($item, $actor, $follow));
        } elseif ($notify !== null && $follow->notify !== $notify) {
            $follow->update(['notify' => $notify]);
        }

        return $follow;
    }

    public function unfollow(Model $item, Actor $actor): bool
    {
        $this->matrix()->guard($item, $this->name(), $actor);

        $follow = $this->about($item)->where('actor_key', $actor->key)->first();

        if ($follow === null) {
            return false;
        }

        // Only the request that removed the row takes from the total.
        if ($this->newQuery($item)->whereKey($follow->getKey())->delete() === 0) {
            return false;
        }

        $this->counters()->decrement($item, ['followers' => 1]);
        $this->matrix()->dispatch(new Unfollowed($item, $actor, $follow));

        return true;
    }

    public function toggle(Model $item, Actor $actor): bool
    {
        if ($this->has($item, $actor)) {
            $this->unfollow($item, $actor);

            return false;
        }

        $this->follow($item, $actor);

        return true;
    }
}
