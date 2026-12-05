<?php

declare(strict_types=1);

namespace Atannex\Matrix\Support;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Enums\Status;
use Atannex\Matrix\Matrix;
use Atannex\Matrix\Models\Comment;
use Atannex\Matrix\Models\Review;
use Atannex\Matrix\Stats;
use Atannex\Matrix\Signals\CommentSignal;
use Atannex\Matrix\Subject;
use Illuminate\Support\Arr;

/**
 * Public JSON shapes for the API. Never includes emails, IPs, actor keys or
 * report counts.
 */
final class Presenter
{
    public function __construct(
        private readonly Matrix $matrix,
    ) {}

    /**
     * The item's totals and the actor's state; pass both when they were
     * loaded for many items at once (Matrix::statsFor(), statesFor()).
     *
     * @param  array<string, mixed>|null  $state
     * @return array<string, mixed>
     */
    public function subject(Subject $subject, ?Stats $stats = null, ?array $state = null): array
    {
        $stats ??= $subject->stats();

        return [
            'stats' => Arr::except($stats->toArray(), 'reports'),
            'reactions' => $stats->reactionBreakdown(),
            'state' => $state ?? $subject->state(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function comment(Comment $comment, ?Actor $actor): array
    {
        $comments = $this->matrix->signal(CommentSignal::class);
        $stats = $comment->matrixStats();
        $status = $this->status($comment, $actor);

        return [
            'id' => $comment->getKey(),
            'parent_id' => $comment->parent_id,
            'depth' => $comment->depth,
            // A deleted account's placeholder: the client shows "[deleted]".
            'deleted' => $comment->isOrphaned(),
            'author' => $comment->isOrphaned() ? null : $comment->authorName(),
            'body' => $comment->isOrphaned() ? null : $comment->body,
            'status' => $status->value,
            'pending' => $status === Status::Pending,
            'edited' => $comment->isEdited(),
            'pinned' => $comment->isPinned(),
            'created_at' => $comment->created_at?->toIso8601String(),
            'reactions' => $stats->reactionBreakdown(),
            'likes' => $stats->likes(),
            'my_reaction' => $comment->getAttribute('matrix_reaction'),
            'mine' => $actor !== null && $comment->isWrittenBy($actor),
            'can_edit' => $actor !== null && $comments->canEdit($comment, $actor),
            'can_delete' => $actor !== null && $comments->canDelete($comment, $actor),
            'replies' => $comment->relationLoaded('replies')
                ? $comment->replies->map(fn (Comment $reply) => $this->comment($reply, $actor))->all()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function review(Review $review, ?Actor $actor): array
    {
        $stats = $review->matrixStats();
        $status = $this->status($review, $actor);

        return [
            'id' => $review->getKey(),
            'author' => $review->authorName(),
            'title' => $review->title,
            'body' => $review->body,
            'rating' => $review->rating,
            'status' => $status->value,
            'pending' => $status === Status::Pending,
            'edited' => $review->isEdited(),
            'created_at' => $review->created_at?->toIso8601String(),
            'helpful' => $stats->reaction('helpful'),
            'my_reaction' => $review->getAttribute('matrix_reaction'),
            'mine' => $actor !== null && $review->isWrittenBy($actor),
        ];
    }

    /**
     * Spam looks pending to its author: telling a spammer they were caught
     * only teaches them to rephrase.
     */
    private function status(Comment|Review $content, ?Actor $actor): Status
    {
        return $content->status === Status::Spam && ! $this->matrix->isModerator($actor, $content) ? Status::Pending : $content->status;
    }
}
