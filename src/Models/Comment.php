<?php

declare(strict_types=1);

namespace Atannex\Matrix\Models;

use Atannex\Matrix\Concerns\InteractsWithMatrix;
use Atannex\Matrix\Contracts\Engageable;
use Atannex\Matrix\Contracts\Moderatable;
use Atannex\Matrix\Facades\Matrix;
use Atannex\Matrix\Models\Concerns\HasAuthor;
use Atannex\Matrix\Models\Concerns\IsMatrixRecord;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A comment or reply by an account (user_id) or a guest (guest_name /
 * guest_email). Comments are engageable themselves: they collect
 * reactions and reports.
 *
 *   Top-level:         parent_id = null,       root_id = null,     depth 0
 *   Reply:             parent_id = parent id,  root_id = top id,   depth 1..max
 */
class Comment extends Model implements Engageable, Moderatable
{
    use HasAuthor;
    use InteractsWithMatrix;
    use IsMatrixRecord;

    public const MATRIX_KEY = 'comment';

    /** Actor key prefix of a comment whose author deleted their account. */
    public const ORPHANED = 'deleted_';

    protected $guarded = ['id'];

    protected $casts = [
        'depth' => 'integer',
        'pinned_at' => 'datetime',
    ];

    /**
     * Keep the commented item's totals in step however the comment changes
     * (posted, moderated in an admin panel, deleted).
     */
    protected static function booted(): void
    {
        static::created(fn (Comment $comment) => Matrix::commentsChanged($comment, created: true));
        static::updated(function (Comment $comment) {
            if ($comment->wasChanged('status')) {
                Matrix::commentsChanged($comment);
            }
        });

        // Replies go with their comment. Deleted here rather than by the
        // foreign key alone, so what was recorded about them goes too.
        static::deleting(function (Comment $comment) {
            $replies = $comment->replyIds();

            if ($replies === []) {
                return;
            }

            if (config('matrix.cleanup_on_delete', true)) {
                Matrix::forgetKeys($comment->getMorphClass(), $replies);
            }

            $comment->newQuery()->whereKey($replies)->delete();
        });

        static::deleted(function (Comment $comment) {
            Matrix::commentsChanged($comment);

            // A placeholder kept for its replies goes with the last of them.
            $parent = $comment->parent_id === null ? null : $comment->newQuery()->find($comment->parent_id);

            if ($parent?->isOrphaned() && ! $parent->replies()->exists()) {
                $parent->delete();
            }
        });
    }

    /**
     * Its author deleted their account; it stays, without author or text,
     * so the replies of others keep their place in the thread.
     */
    public function isOrphaned(): bool
    {
        return str_starts_with((string) $this->getAttribute('actor_key'), self::ORPHANED);
    }

    public function matrixSignals(): ?array
    {
        return ['reaction', 'report'];
    }

    public function acceptsEngagement(?string $signal = null): bool
    {
        return $this->isApproved() && ! $this->isOrphaned();
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(static::class, 'parent_id');
    }

    public function root(): BelongsTo
    {
        return $this->belongsTo(static::class, 'root_id');
    }

    public function replies(): HasMany
    {
        return $this->hasMany(static::class, 'parent_id')->oldest();
    }

    public function thread(): HasMany
    {
        return $this->hasMany(static::class, 'root_id')->oldest();
    }

    public function scopeTopLevel(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('parent_id'));
    }

    public function scopePinnedFirst(Builder $query): Builder
    {
        return $query->orderByRaw($query->qualifyColumn('pinned_at').' is null')->orderByDesc($query->qualifyColumn('pinned_at'));
    }

    /**
     * Keys of every reply below this comment, at any depth.
     *
     * @return array<int, int|string>
     */
    public function replyIds(): array
    {
        $ids = [];
        $level = [$this->getKey()];

        while ($level !== []) {
            $level = $this->newQuery()->whereIn('parent_id', $level)->pluck($this->getKeyName())->all();
            array_push($ids, ...$level);
        }

        return $ids;
    }

    public function isReply(): bool
    {
        return $this->parent_id !== null;
    }

    public function isPinned(): bool
    {
        return $this->pinned_at !== null;
    }
}
