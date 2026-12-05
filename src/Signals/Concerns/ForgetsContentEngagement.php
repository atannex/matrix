<?php

declare(strict_types=1);

namespace Atannex\Matrix\Signals\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Rows that are engageable themselves (comments, reviews) collect their own
 * reactions, reports and totals. When the item they are about, or their
 * author's account, is deleted, those go with them instead of being left behind.
 */
trait ForgetsContentEngagement
{
    /**
     * @param  array<int, int|string>  $ids
     */
    public function forgetMany(string $type, array $ids): void
    {
        if ($this->table() === null || $this->model() === null) {
            return;
        }

        $contentIds = [];

        foreach (array_chunk($ids, 500) as $chunk) {
            array_push($contentIds, ...$this->base($type)->where('engageable_type', $type)->whereIn('engageable_id', $chunk)->pluck('id')->all());
        }

        if ($contentIds !== []) {
            $this->matrix()->forgetKeys((new ($this->model()))->getMorphClass(), $contentIds);
        }

        parent::forgetMany($type, $ids);
    }

    /**
     * A deleted account's posts go with it (removeAuthored).
     */
    public function forgetUser(int|string $userId): array
    {
        if ($this->table() === null || $this->model() === null) {
            return [];
        }

        foreach ($this->connections() as $connection) {
            foreach ($this->db($connection)->where('user_id', $userId)->pluck('id') as $id) {
                $content = (new ($this->model()))->setConnection($connection)->newQueryWithoutScopes()->find($id);

                // Already gone as a reply to an earlier one.
                if ($content === null) {
                    continue;
                }

                $this->removeAuthored($content);
            }
        }

        return [];
    }

    /**
     * Remove what a deleted account wrote (its replies, own engagement and
     * the item's totals follow through the model's events).
     */
    protected function removeAuthored(Model $content): void
    {
        method_exists($content, 'forceDelete') ? $content->forceDelete() : $content->delete();
    }
}
