<?php

declare(strict_types=1);

namespace Atannex\Matrix\Signals;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Events\Clicked;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/**
 * Click-throughs: someone opening the item from a listing. Repeat clicks by
 * the same actor inside "signals.click.debounce" seconds count once.
 * Placements listed in "signals.click.placements" are also counted apart. Raw
 * rows are pruned, so the total is counter-only.
 *
 * Metrics: clicks, clicks.{placement}.
 */
class ClickSignal extends Signal
{
    public function name(): string
    {
        return 'click';
    }

    public function interactive(): bool
    {
        return false;
    }

    public function identity(): ?array
    {
        return null;
    }

    /**
     * @param  array{placement?: ?string, page?: ?string, referrer_host?: ?string}  $context
     */
    public function record(Model $item, Actor $actor, array $context = []): bool
    {
        if ($actor->isBot() || ! $this->matrix()->guard($item, $this->name(), $actor)) {
            return false;
        }

        // One click per actor per debounce window, also when two arrive at once.
        $debounce = max(1, (int) $this->config('debounce', 10));

        if (! Cache::add("matrix:click:{$item->getMorphClass()}:{$item->getKey()}:{$actor->key}", true, $debounce)) {
            return false;
        }

        $placement = $this->clean($context['placement'] ?? null, 80);

        $click = $this->newQuery($item)->create([
            ...$this->subjectKey($item),
            ...$actor->attributes([]),
            'placement' => $placement,
            'page' => $this->clean($context['page'] ?? null, 255),
            'referrer_host' => $this->clean($context['referrer_host'] ?? null, 255),
        ]);

        $amounts = ['clicks' => 1];

        // Only configured placements get a metric of their own, so clients cannot invent metric names.
        if ($placement !== null && in_array($placement, (array) $this->config('placements', []), true)) {
            $amounts["clicks.{$placement}"] = 1;
        }

        $this->counters()->increment($item, $amounts);
        $this->matrix()->dispatch(new Clicked($item, $actor, $click, $context));

        return true;
    }

    private function clean(mixed $value, int $max): ?string
    {
        return is_string($value) && trim($value) !== '' ? mb_substr(trim($value), 0, $max) : null;
    }
}
