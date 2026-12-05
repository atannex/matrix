<?php

declare(strict_types=1);

namespace Atannex\Matrix\Signals;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Events\Read;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Engaged reading time reported by the page (only while the tab is visible
 * and the reader active). Counter-only: no raw rows.
 *
 * Metrics: reads (first report of a page view), read_seconds.
 */
class ReadSignal extends Signal
{
    /** Seconds of clock drift allowed between two reports. */
    private const SLACK = 5;

    public function name(): string
    {
        return 'read';
    }

    public function interactive(): bool
    {
        return false;
    }

    public function identity(): ?array
    {
        return null;
    }

    public function model(): ?string
    {
        return null;
    }

    public function table(): ?string
    {
        return null;
    }

    /**
     * Seconds the page reports, which it can forge: after the first report
     * (capped by "max_seconds"), an actor is credited no more time than has
     * passed since their previous one, and a read counts once per view window.
     */
    public function report(Model $item, Actor $actor, int $seconds, bool $first = false): int
    {
        $key = "matrix:read:{$item->getMorphClass()}:{$item->getKey()}:{$actor->key}";
        $now = now()->getTimestamp();
        $credited = Cache::get($key);

        if (is_int($credited)) {
            $seconds = min($seconds, $now - $credited + self::SLACK);
        }

        // Credit never runs more than the slack ahead of now, so rapid reports gain nothing.
        Cache::put($key, is_int($credited) ? $credited + max(0, $seconds) : $now, (int) $this->config('max_seconds', 1800));

        $first = $first && Cache::add("{$key}:read", true, now()->addMinutes((int) config('matrix.signals.view.window', 30)));

        return $this->record($item, $actor, $seconds, $first);
    }

    public function record(Model $item, Actor $actor, int $seconds, bool $first = false): int
    {
        $seconds = min($seconds, (int) $this->config('max_seconds', 1800));

        if ($seconds < 1 || $actor->isBot() || ! $this->matrix()->guard($item, $this->name(), $actor)) {
            return 0;
        }

        $this->counters()->increment($item, ['read_seconds' => $seconds] + ($first ? ['reads' => 1] : []));
        $this->matrix()->dispatch(new Read($item, $actor, context: ['seconds' => $seconds, 'first' => $first]));

        return $seconds;
    }
}
