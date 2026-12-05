<?php

declare(strict_types=1);

namespace Atannex\Matrix\Http\Controllers;

use Atannex\Matrix\Author;
use Atannex\Matrix\Http\Controllers\Concerns\ResolvesSubjects;
use Atannex\Matrix\Matrix;
use Atannex\Matrix\Signals\CommentSignal;
use Atannex\Matrix\Signals\RatingSignal;
use Atannex\Matrix\Subject;
use Atannex\Matrix\Support\Presenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * JSON API over one item, addressed by its tracking token. Every answer
 * carries the item's fresh totals and the actor's state, so a client can
 * re-render its buttons from any response.
 */
final class EngagementController extends Controller
{
    use ResolvesSubjects;

    public function __construct(
        private readonly Matrix $matrix,
        private readonly Presenter $presenter,
    ) {}

    /**
     * Totals and state for every item on a page in one request: a feed of
     * fifty items costs a handful of queries, not fifty times as many.
     * Unknown, expired and closed items are left out.
     */
    public function batch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'tokens' => ['required', 'array', 'max:100'],
            'tokens.*' => ['required', 'string', 'max:512'],
        ]);

        $actor = $this->matrix->actor();
        $this->matrix->throttle()->ensure('batch', $actor, 'tokens');

        $items = array_filter($this->matrix->tokens()->resolveMany($data['tokens']), fn ($item) => $item->acceptsEngagement());
        $stats = $this->matrix->statsFor($items);
        $states = $this->matrix->statesFor($items, $actor);

        return response()->json(['data' => array_map(function ($item) use ($actor, $stats, $states) {
            $key = $item->getMorphClass().'|'.$item->getKey();

            return $this->presenter->subject($this->matrix->for($item, $actor), $stats[$key], $states[$key]);
        }, $items)]);
    }

    public function show(string $token): JsonResponse
    {
        return $this->respond($this->subject($this->matrix, $token));
    }

    public function react(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['type' => ['required', 'string', 'max:32'], 'toggle' => ['sometimes', 'boolean']]);
        $subject = $this->subject($this->matrix, $token)->throttled('type');

        $request->boolean('toggle', true) ? $subject->toggleReaction($data['type']) : $subject->react($data['type']);

        return $this->respond($subject);
    }

    public function unreact(string $token): JsonResponse
    {
        $subject = $this->subject($this->matrix, $token)->throttled('type');
        $subject->unreact();

        return $this->respond($subject);
    }

    public function rate(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'value' => ['required', 'integer'],
            'dimension' => ['sometimes', 'string', 'max:40'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);

        $subject = $this->subject($this->matrix, $token)->throttled('value');
        // Out-of-range scores are reported on the field the client sent.
        $this->matrix->signal(RatingSignal::class)->validate((int) $data['value'], $data['dimension'] ?? 'overall', field: 'value');
        $subject->rate((int) $data['value'], $data['dimension'] ?? 'overall', $data['comment'] ?? null);

        return $this->respond($subject);
    }

    public function unrate(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['dimension' => ['sometimes', 'string', 'max:40']]);

        $subject = $this->subject($this->matrix, $token)->throttled('value');
        $subject->unrate($data['dimension'] ?? 'overall');

        return $this->respond($subject);
    }

    public function reviews(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['sort' => ['sometimes', 'string', 'max:20']]);
        $page = $this->subject($this->matrix, $token)->reviews(min(50, max(1, $request->integer('per_page', 10))), $data['sort'] ?? 'helpful');
        $actor = $this->matrix->actor();

        return response()->json([
            'data' => collect($page->items())->map(fn ($review) => $this->presenter->review($review, $actor))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function review(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string'],
            'rating' => ['nullable', 'integer'],
            'title' => ['nullable', 'string', 'max:255'],
            'guest_name' => ['nullable', 'string'],
            'guest_email' => ['nullable', 'string'],
        ]);

        $subject = $this->subject($this->matrix, $token)->throttled('body');
        $review = $subject->review($data['body'], isset($data['rating']) ? (int) $data['rating'] : null, $data['title'] ?? null, $this->author($subject, 'review', $data));

        return $this->respond($subject, ['review' => $this->presenter->review($review, $subject->actor())], 201);
    }

    public function unreview(string $token): JsonResponse
    {
        $subject = $this->subject($this->matrix, $token);
        $subject->unreview();

        return $this->respond($subject);
    }

    public function comments(Request $request, string $token): JsonResponse
    {
        $subject = $this->subject($this->matrix, $token);
        $limit = min(50, max(1, $request->integer('limit', 20)));
        $topLevel = $this->matrix->signal(CommentSignal::class)->visible($subject->item(), $subject->actor())->topLevel()->count();

        return response()->json([
            'data' => $subject->comments($limit, max(0, $request->integer('offset')))->map(fn ($c) => $this->presenter->comment($c, $subject->actor()))->all(),
            // total: top-level comments, what limit/offset page over; count: with replies.
            'meta' => ['total' => $topLevel, 'count' => $subject->commentCount(), 'restriction' => $subject->commentRestriction()],
        ]);
    }

    public function comment(Request $request, string $token): JsonResponse
    {
        $data = $request->validate([
            'body' => ['required', 'string'],
            'reply_to' => ['nullable', 'integer'],
            'guest_name' => ['nullable', 'string'],
            'guest_email' => ['nullable', 'string'],
        ]);

        $subject = $this->subject($this->matrix, $token)->throttled('body');
        $comment = $subject->comment($data['body'], $data['reply_to'] ?? null, $this->author($subject, 'comment', $data));

        return $this->respond($subject, ['comment' => $this->presenter->comment($comment, $subject->actor())], 201);
    }

    public function editComment(Request $request, string $token, int $comment): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string']]);
        $subject = $this->subject($this->matrix, $token)->throttled('body');

        return $this->respond($subject, ['comment' => $this->presenter->comment($subject->editComment($comment, $data['body']), $subject->actor())]);
    }

    public function deleteComment(string $token, int $comment): JsonResponse
    {
        $subject = $this->subject($this->matrix, $token);
        $subject->deleteComment($comment);

        return $this->respond($subject);
    }

    public function likeComment(string $token, int $comment): JsonResponse
    {
        $subject = $this->subject($this->matrix, $token)->throttled('comment');
        $liked = $subject->toggleCommentLike($comment);

        return $this->respond($subject, ['liked' => $liked, 'likes' => $subject->findComment($comment)->matrixStats()->likes()]);
    }

    public function share(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['platform' => ['required', 'string', 'max:40']]);

        $subject = $this->subject($this->matrix, $token)->throttled('platform');
        $subject->share($data['platform']);

        return $this->respond($subject);
    }

    public function bookmark(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['collection' => ['sometimes', 'string', 'max:60'], 'note' => ['nullable', 'string', 'max:500']]);

        $subject = $this->subject($this->matrix, $token)->throttled('collection');
        $subject->bookmark($data['collection'] ?? 'default', $data['note'] ?? null);

        return $this->respond($subject);
    }

    public function unbookmark(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['collection' => ['nullable', 'string', 'max:60']]);

        $subject = $this->subject($this->matrix, $token)->throttled('collection');
        $subject->unbookmark($data['collection'] ?? null);

        return $this->respond($subject);
    }

    public function follow(Request $request, string $token): JsonResponse
    {
        $subject = $this->subject($this->matrix, $token)->throttled('follow');
        // No "notify": a new follow notifies, an existing one keeps its choice.
        $subject->follow($request->has('notify') ? $request->boolean('notify') : null);

        return $this->respond($subject);
    }

    public function unfollow(string $token): JsonResponse
    {
        $subject = $this->subject($this->matrix, $token)->throttled('follow');
        $subject->unfollow();

        return $this->respond($subject);
    }

    public function report(Request $request, string $token): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:40'], 'details' => ['nullable', 'string', 'max:2000']]);

        $subject = $this->subject($this->matrix, $token)->throttled('reason');
        $subject->report($data['reason'], $data['details'] ?? null);

        return $this->respond($subject, [], 201);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function respond(Subject $subject, array $extra = [], int $status = 200): JsonResponse
    {
        return response()->json($this->presenter->subject($subject) + $extra, $status);
    }

    /**
     * A guest's signature, asked for only once guests may $signal at all, so
     * a refusal comes before "name required".
     *
     * @param  array<string, mixed>  $data
     */
    private function author(Subject $subject, string $signal, array $data): ?Author
    {
        if (! $subject->actor()->isGuest()) {
            return null;
        }

        $this->matrix->guard($subject->item(), $signal, $subject->actor());

        return Author::make($data['guest_name'] ?? null, $data['guest_email'] ?? null);
    }
}
