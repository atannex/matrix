<?php

declare(strict_types=1);

namespace Atannex\Matrix\Concerns;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Matrix;
use Atannex\Matrix\Models\Counter;
use Atannex\Matrix\Stats;
use Atannex\Matrix\Subject;
use Atannex\Matrix\Support\Connections;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Query\Grammars\Grammar;
use InvalidArgumentException;
use LogicException;

/**
 * Makes a model engageable. Implement Atannex\Matrix\Contracts\Engageable
 * alongside it.
 *
 *     $post->matrix()->like();
 *     $post->matrix()->stats()->views;
 *
 *     Post::withMatrix('views', 'reactions.like')->get();     // ->matrix_views
 *     Post::orderByMatrix('views')->limit(10)->get();
 *     Post::orderByMatrixSince('views', now()->subWeek())->get();
 *     Post::trending(now()->subDays(7))->get();
 *     Post::whereEngagedBy($actor, 'bookmark')->get();         // their saved posts
 *
 * @mixin Model
 */
trait InteractsWithMatrix
{
    public static function bootInteractsWithMatrix(): void
    {
        static::deleted(function (Model $model) {
            $soft = method_exists($model, 'isForceDeleting') && ! $model->isForceDeleting();

            if (! $soft && config('matrix.cleanup_on_delete', true)) {
                app(Matrix::class)->forget($model);
            }
        });
    }

    /**
     * Engage with this item as the given actor (the current one by default).
     */
    public function matrix(?Actor $actor = null): Subject
    {
        return app(Matrix::class)->for($this, $actor);
    }

    public function acceptsEngagement(?string $signal = null): bool
    {
        return true;
    }

    public function matrixSignals(): ?array
    {
        return null;
    }

    public function matrixStats(): Stats
    {
        return app(Matrix::class)->stats($this);
    }

    public function matrixToken(): string
    {
        return app(Matrix::class)->token($this);
    }

    /*
    |--------------------------------------------------------------------------
    | Relations
    |--------------------------------------------------------------------------
    */

    public function matrixCounters(): MorphMany
    {
        return $this->matrixMany('counter');
    }

    public function matrixDaily(): MorphMany
    {
        return $this->matrixMany('daily');
    }

    public function views(): MorphMany
    {
        return $this->matrixMany('view');
    }

    public function clicks(): MorphMany
    {
        return $this->matrixMany('click');
    }

    public function shares(): MorphMany
    {
        return $this->matrixMany('share');
    }

    public function reactions(): MorphMany
    {
        return $this->matrixMany('reaction');
    }

    public function ratings(): MorphMany
    {
        return $this->matrixMany('rating');
    }

    public function reviews(): MorphMany
    {
        return $this->matrixMany('review');
    }

    public function comments(): MorphMany
    {
        return $this->matrixMany('comment');
    }

    public function bookmarks(): MorphMany
    {
        return $this->matrixMany('bookmark');
    }

    public function follows(): MorphMany
    {
        return $this->matrixMany('follow');
    }

    public function reports(): MorphMany
    {
        return $this->matrixMany('report');
    }

    /*
    |--------------------------------------------------------------------------
    | Query scopes
    |--------------------------------------------------------------------------
    */

    /**
     * Eager-load every running total (read with ->matrixStats()).
     */
    public function scopeWithMatrixStats(Builder $query): Builder
    {
        return $query->with('matrixCounters');
    }

    /**
     * Add metrics as columns: "views" → matrix_views, "reactions.like" →
     * matrix_reactions_like.
     */
    public function scopeWithMatrix(Builder $query, string ...$metrics): Builder
    {
        $this->selectAllColumns($query);

        foreach ($metrics as $metric) {
            $query->addSelect([static::matrixAlias($metric) => static::matrixMetric($metric)]);
        }

        return $query;
    }

    /**
     * Add a metric's total since a day as a column ("matrix_{metric}_since").
     */
    public function scopeWithMatrixSince(Builder $query, string $metric, CarbonInterface $since, ?string $alias = null): Builder
    {
        $this->selectAllColumns($query);

        return $query->addSelect([($alias ?? static::matrixAlias($metric).'_since') => static::matrixMetricSince($metric, $since)]);
    }

    public function scopeOrderByMatrix(Builder $query, string $metric, string $direction = 'desc'): Builder
    {
        return $query->orderBy(static::matrixMetric($metric), $this->direction($direction));
    }

    public function scopeOrderByMatrixSince(Builder $query, string $metric, CarbonInterface $since, string $direction = 'desc'): Builder
    {
        return $query->orderBy(static::matrixMetricSince($metric, $since), $this->direction($direction));
    }

    /**
     * Only items whose total passes the comparison (missing totals are 0).
     */
    public function scopeWhereMatrix(Builder $query, string $metric, string $operator, int|float $value): Builder
    {
        if (! in_array($operator, ['=', '>', '>=', '<', '<=', '<>', '!='], true)) {
            throw new InvalidArgumentException("Invalid operator [{$operator}].");
        }

        return $query->where(static::matrixMetric($metric), $operator, $value);
    }

    /**
     * Only items with some of this metric since a day.
     */
    public function scopeWhereMatrixSince(Builder $query, string $metric, CarbonInterface $since): Builder
    {
        return $query->whereExists(static::dailyQuery($metric, $since)->where('value', '>', 0)->selectRaw('1'));
    }

    /**
     * Ordered by a weighted engagement score over the daily rollups since
     * a day (default: the last 7 days, weights from "score.weights").
     *
     * @param  array<string, int|float>|null  $weights
     */
    public function scopeTrending(Builder $query, ?CarbonInterface $since = null, ?array $weights = null): Builder
    {
        $this->selectAllColumns($query);

        return $query
            ->addSelect(['matrix_trending' => static::matrixScoreSince($since ?? now()->subDays(6)->startOfDay(), $weights)])
            ->orderByDesc('matrix_trending');
    }

    /**
     * Items the actor engaged with through a signal ("bookmark", "follow",
     * "reaction", …), e.g. their saved stories.
     *
     * @param  array<string, mixed>  $where  extra column filters (e.g. ['collection' => 'later'])
     */
    public function scopeWhereEngagedBy(Builder $query, Actor $actor, string $signal, array $where = []): Builder
    {
        $rows = app(Matrix::class)->signal($signal)->newQuery($this->getMorphClass())
            ->where('engageable_type', $this->getMorphClass())
            ->where('actor_key', $actor->key)
            ->where($where);

        // One statement cannot read two databases: fetch the ids first.
        if (Connections::target($rows->getModel()->getConnectionName()) !== Connections::target($query->getModel()->getConnectionName())) {
            return $query->whereIn($this->qualifyColumn($this->getKeyName()), $rows->pluck('engageable_id'));
        }

        return $query->whereExists($rows->whereColumn('engageable_id', $this->qualifyColumn($this->getKeyName()))->selectRaw('1')->toBase());
    }

    /**
     * The actor's reaction type as a "matrix_reaction" attribute: a column of
     * the query, or, when reactions live on another database, filled in by a
     * second query once the models are loaded.
     */
    public function scopeWithReactionOf(Builder $query, Actor $actor): Builder
    {
        $reactions = app(Matrix::class)->signal('reaction')->newQuery($this->getMorphClass())
            ->where('engageable_type', $this->getMorphClass())
            ->where('actor_key', $actor->key);

        if (Connections::target($reactions->getConnection()->getName()) === Connections::target($query->getConnection()->getName())) {
            $this->selectAllColumns($query);

            return $query->addSelect(['matrix_reaction' => $reactions
                ->select('type')
                ->whereColumn('engageable_id', $this->qualifyColumn($this->getKeyName()))
                ->limit(1)]);
        }

        if (! method_exists($query, 'afterQuery')) {
            throw new LogicException('withReactionOf() across databases needs a Laravel version with Builder::afterQuery().');
        }

        return $query->afterQuery(function ($models) use ($reactions) {
            $models = collect($models)->filter(fn ($model) => $model instanceof Model);
            $types = $models->isEmpty() ? collect() : (clone $reactions)->whereIn('engageable_id', $models->map->getKey()->all())->pluck('type', 'engageable_id');

            // Synced, so the attribute is not taken for a change to save.
            $models->each(fn (Model $model) => $model->setRawAttributes(['matrix_reaction' => $types->get($model->getKey())] + $model->getAttributes(), true));
        });
    }

    /*
    |--------------------------------------------------------------------------
    | Subqueries (for your own selects and orders)
    |--------------------------------------------------------------------------
    */

    /**
     * Correlated subquery: this row's running total of a metric (0 if none).
     */
    public static function matrixMetric(string $metric): Builder
    {
        $model = new static;
        $query = static::totalsQuery('counter');
        $value = $query->getGrammar()->wrap('value');

        return $query
            ->selectRaw("coalesce(max({$value}), 0)")
            ->whereColumn('engageable_id', $model->qualifyColumn($model->getKeyName()))
            ->where('engageable_type', $model->getMorphClass())
            ->where('metric', $metric);
    }

    /**
     * Correlated subquery: weighted sum of this row's running totals (the
     * all-time counterpart of matrixScoreSince()).
     *
     * @param  array<string, int|float>|null  $weights
     */
    public static function matrixScore(?array $weights = null): Builder
    {
        $weights = array_filter($weights ?? (array) config('matrix.score.weights', []));

        if ($weights === []) {
            throw new InvalidArgumentException('A score needs at least one weighted metric.');
        }

        $model = new static;
        $query = static::totalsQuery('counter');

        return $query
            ->whereColumn('engageable_id', $model->qualifyColumn($model->getKeyName()))
            ->where('engageable_type', $model->getMorphClass())
            ->whereIn('metric', array_keys($weights))
            ->selectRaw(...static::weighted($query->getGrammar(), $weights));
    }

    /**
     * Correlated subquery: this row's average rating (0 when unrated), from
     * the "ratings" and "ratings_sum" totals.
     */
    public static function matrixAverageRating(?string $dimension = null): Builder
    {
        $model = new static;
        $query = static::totalsQuery('counter');
        $grammar = $query->getGrammar();
        [$value, $metric] = [$grammar->wrap('value'), $grammar->wrap('metric')];
        [$count, $sum] = $dimension === null || $dimension === 'overall'
            ? ['ratings', 'ratings_sum']
            : ["ratings:{$dimension}", "ratings_sum:{$dimension}"];

        return $query
            ->selectRaw(
                "coalesce(max(case when {$metric} = ? then {$value} end) * 1.0 / nullif(max(case when {$metric} = ? then {$value} end), 0), 0)",
                [$sum, $count],
            )
            ->whereColumn('engageable_id', $model->qualifyColumn($model->getKeyName()))
            ->where('engageable_type', $model->getMorphClass())
            ->whereIn('metric', [$count, $sum]);
    }

    /**
     * Correlated subquery: this row's daily totals of a metric since a day.
     */
    public static function matrixMetricSince(string $metric, CarbonInterface $since): Builder
    {
        $query = static::dailyQuery($metric, $since);

        return $query->selectRaw('coalesce(sum('.$query->getGrammar()->wrap('value').'), 0)');
    }

    /**
     * Correlated subquery: weighted sum of daily metrics since a day.
     *
     * @param  array<string, int|float>|null  $weights
     */
    public static function matrixScoreSince(CarbonInterface $since, ?array $weights = null): Builder
    {
        $weights = array_filter($weights ?? (array) config('matrix.score.weights', []));

        if ($weights === []) {
            throw new InvalidArgumentException('Trending needs at least one weighted metric.');
        }

        $query = static::dailyQuery(null, $since);

        return $query
            ->whereIn('metric', array_keys($weights))
            ->selectRaw(...static::weighted($query->getGrammar(), $weights));
    }

    public static function matrixAlias(string $metric): string
    {
        return 'matrix_'.Counter::column($metric);
    }

    private static function dailyQuery(?string $metric, CarbonInterface $since): Builder
    {
        $model = new static;

        // Rollup rows are keyed by the application's dates.
        return static::totalsQuery('daily')
            ->whereColumn('engageable_id', $model->qualifyColumn($model->getKeyName()))
            ->where('engageable_type', $model->getMorphClass())
            ->when($metric, fn (Builder $q) => $q->where('metric', $metric))
            ->where('day', '>=', $since->copy()->setTimezone(config('app.timezone'))->toDateString());
    }

    /** Totals ("counter" or "daily") on the connection that holds this model's engagement. */
    private static function totalsQuery(string $key): Builder
    {
        return config("matrix.models.{$key}")::on(Connections::for((new static)->getMorphClass()));
    }

    /**
     * Select SQL and bindings for the weighted sum of metrics (weights cast
     * to decimal so every database takes fractional ones).
     *
     * @param  array<string, int|float>  $weights
     * @return array{0: string, 1: list<mixed>}
     */
    private static function weighted(Grammar $grammar, array $weights): array
    {
        $cases = implode(' ', array_fill(0, count($weights), 'when ? then cast(? as decimal(16,6))'));
        $bindings = [];

        foreach ($weights as $metric => $weight) {
            array_push($bindings, $metric, $weight);
        }

        return ['coalesce(sum('.$grammar->wrap('value').' * case '.$grammar->wrap('metric')." {$cases} else 0 end), 0)", $bindings];
    }

    /**
     * A matrix relation. With matrix.follow_subject_connection on, its rows
     * are read on the connection that holds this item's engagement
     * (Support\Connections), not just whatever Eloquent would inherit.
     */
    private function matrixMany(string $key): MorphMany
    {
        $class = config("matrix.models.{$key}");

        if (! config('matrix.follow_subject_connection', false)) {
            return $this->morphMany($class, 'engageable');
        }

        // A signal kept on one database (matrix.signals.{name}.follow_subject = false) is read there.
        $connection = config("matrix.signals.{$key}.follow_subject", true) ? Connections::forItem($this) : (new $class)->getConnectionName();
        $instance = (new $class)->setConnection($connection);

        return $this->newMorphMany($instance->newQuery(), $this, $instance->qualifyColumn('engageable_type'), $instance->qualifyColumn('engageable_id'), $this->getKeyName());
    }

    private function selectAllColumns(Builder $query): void
    {
        if ($query->getQuery()->columns === null) {
            $query->select($query->qualifyColumn('*'));
        }
    }

    private function direction(string $direction): string
    {
        return strtolower($direction) === 'asc' ? 'asc' : 'desc';
    }
}
