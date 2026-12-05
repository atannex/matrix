<?php

declare(strict_types=1);

namespace Atannex\Matrix\Signals;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Events\Reacted;
use Atannex\Matrix\Events\Unreacted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Reactions (config "reactions"): one per actor per item. Reacting with
 * another type switches it.
 *
 * Metrics: reactions, reactions.{type}.
 */
class ReactionSignal extends Signal
{
    /** Reads of the actor's row before giving up on a write that keeps losing races. */
    private const ATTEMPTS = 5;

    public function name(): string
    {
        return 'reaction';
    }

    public function belongsToAccount(): bool
    {
        return true;
    }

    public function owns(string $metric): bool
    {
        return $metric === 'reactions' || str_starts_with($metric, 'reactions.');
    }

    public function recount(string $type, int|string $id): array
    {
        $types = $this->grouped($type, $id, 'type', 'count(*)')->filter();
        $metrics = $types->mapWithKeys(fn (int $count, string $reaction) => ["reactions.{$reaction}" => $count])->all();

        return $types->isEmpty() ? [] : ['reactions' => $types->sum()] + $metrics;
    }

    /**
     * @return array<int, string>
     */
    public function types(): array
    {
        return array_keys((array) config('matrix.reactions', []));
    }

    public function current(Model $item, Actor $actor): ?string
    {
        return $this->about($item)->where('actor_key', $actor->key)->value('type');
    }

    /**
     * Set the actor's reaction (no change when it already is $type).
     *
     * Totals move by one per change, so each write only lands when the row
     * is still as it was read; a concurrent change (a second tab, a double
     * click) makes it read the row again.
     */
    public function react(Model $item, Actor $actor, string $type): string
    {
        $this->validate($type);
        $this->matrix()->guard($item, $this->name(), $actor);

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $reaction = $this->about($item)->where('actor_key', $actor->key)->first();
            $previous = $reaction?->type;

            if ($previous === $type) {
                return $type;
            }

            if ($reaction === null) {
                try {
                    $reaction = $this->newQuery($item)->createOrFirst(
                        $this->subjectKey($item) + ['actor_key' => $actor->key],
                        [...$actor->attributes(), 'type' => $type],
                    );
                } catch (UniqueConstraintViolationException) {
                    continue; // created and removed by other requests meanwhile
                }

                if (! $reaction->wasRecentlyCreated) {
                    continue; // another request created it first
                }

                $this->counters()->increment($item, ['reactions' => 1, "reactions.{$type}" => 1]);
            } elseif ($this->newQuery($item)->whereKey($reaction->getKey())->where('type', $previous)->update(['type' => $type]) === 1) {
                $this->counters()->decrement($item, ["reactions.{$previous}" => 1]);
                $this->counters()->increment($item, ["reactions.{$type}" => 1]);
                $reaction->forceFill(['type' => $type])->syncOriginal();
            } else {
                continue;
            }

            $this->matrix()->dispatch(new Reacted($item, $actor, $reaction, ['type' => $type, 'previous' => $previous]));

            return $type;
        }

        throw new RuntimeException('The reaction kept changing; try again.');
    }

    /**
     * Take the actor's reaction back; returns the type removed.
     */
    public function remove(Model $item, Actor $actor, ?string $only = null): ?string
    {
        $this->matrix()->guard($item, $this->name(), $actor);

        for ($attempt = 0; $attempt < self::ATTEMPTS; $attempt++) {
            $reaction = $this->about($item)->where('actor_key', $actor->key)
                ->when($only, fn ($q) => $q->where('type', $only))
                ->first();

            if ($reaction === null) {
                return null;
            }

            if ($this->newQuery($item)->whereKey($reaction->getKey())->where('type', $reaction->type)->delete() === 1) {
                $this->counters()->decrement($item, ['reactions' => 1, "reactions.{$reaction->type}" => 1]);
                $this->matrix()->dispatch(new Unreacted($item, $actor, $reaction, ['type' => $reaction->type]));

                return $reaction->type;
            }
        }

        throw new RuntimeException('The reaction kept changing; try again.');
    }

    /**
     * No reaction → add it; same type → remove it; other type → switch.
     * Returns the actor's reaction afterwards.
     */
    public function toggle(Model $item, Actor $actor, string $type): ?string
    {
        $this->validate($type);

        if ($this->current($item, $actor) === $type) {
            $this->remove($item, $actor);

            return null;
        }

        return $this->react($item, $actor, $type);
    }

    /**
     * @throws ValidationException
     */
    public function validate(string $type): void
    {
        if (! in_array($type, $this->types(), true)) {
            throw ValidationException::withMessages(['type' => __('Unknown reaction.')]);
        }
    }
}
