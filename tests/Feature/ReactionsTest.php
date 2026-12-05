<?php

namespace Atannex\Matrix\Tests\Feature;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Contracts\MatrixEvent;
use Atannex\Matrix\Events\Reacted;
use Atannex\Matrix\Events\Unreacted;
use Atannex\Matrix\Exceptions\EngagementRefused;
use Atannex\Matrix\Models\DailyCounter;
use Atannex\Matrix\Tests\Fixtures\Author;
use Atannex\Matrix\Tests\TestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

class ReactionsTest extends TestCase
{
    public function test_like_unlike_and_switch_keep_one_reaction_per_actor(): void
    {
        $article = $this->article();
        $ada = $this->account();
        $guest = $this->guest();

        $article->matrix($ada)->like();
        $article->matrix($ada)->like(); // idempotent
        $article->matrix($guest)->dislike();

        $stats = $article->matrixStats();
        $this->assertSame(1, $stats->likes());
        $this->assertSame(1, $stats->dislikes());
        $this->assertSame(2, $stats->reactions);
        $this->assertTrue($article->matrix($ada)->liked());

        $article->matrix($ada)->react('love');
        $stats = $article->matrixStats();
        $this->assertSame(0, $stats->likes());
        $this->assertSame(1, $stats->reaction('love'));
        $this->assertEquals(['love' => 1, 'dislike' => 1], $stats->reactionBreakdown());

        $this->assertTrue($article->matrix($guest)->undislike());
        $this->assertSame(0, $article->matrixStats()->dislikes());
        $this->assertFalse($article->matrixStats()->has('reactions.dislike'));
    }

    public function test_reacting_never_recounts_the_items_rows(): void
    {
        $article = $this->article();
        $ada = $this->account();
        $table = config('matrix.tables.reaction');
        $counts = 0;

        DB::listen(function ($query) use ($table, &$counts) {
            if (str_contains($query->sql, $table) && preg_match('/count\(|group by/i', $query->sql)) {
                $counts++;
            }
        });

        $article->matrix($ada)->like();
        $article->matrix($this->guest())->like();
        $article->matrix($ada)->react('love');
        $article->matrix($ada)->unreact();

        $this->assertSame(0, $counts);
        $this->assertEquals(['like' => 1], $article->matrixStats()->reactionBreakdown());
        $this->assertSame(1, $article->matrixStats()->reactions);
    }

    public function test_a_drifted_total_never_goes_below_zero(): void
    {
        $article = $this->article();
        $actor = $this->guest();

        $article->matrix($actor)->like();
        DB::table(config('matrix.tables.counter'))->update(['value' => 0]);
        $article->matrix($actor)->unlike();

        $this->assertSame([], $article->matrixStats()->all());
    }

    public function test_queued_events_carry_no_session_full_ip_or_account_attributes(): void
    {
        Event::fake([Reacted::class]);
        $article = $this->article();
        $user = $this->user();
        $actor = new Actor('user_'.$user->id, $user, 'secret-session', '203.0.113.7', 'Mozilla/5.0 Test');

        $article->matrix($actor)->like();

        Event::assertDispatched(Reacted::class, function (Reacted $event) use ($user, $article) {
            $payload = serialize($event);
            $restored = unserialize($payload);

            $this->assertStringNotContainsString('secret-session', $payload);
            $this->assertStringNotContainsString('203.0.113.7', $payload);
            $this->assertStringNotContainsString((string) $user->getAttribute('email'), $payload);
            $this->assertTrue($restored->actor->user->is($user));
            $this->assertTrue($restored->subject->is($article));
            $this->assertSame('203.0.113.0', $restored->actor->ipAddress);

            return true;
        });
    }

    public function test_toggle_takes_the_same_reaction_back(): void
    {
        $article = $this->article();
        $actor = $this->guest();

        $this->assertTrue($article->matrix($actor)->toggleLike());
        $this->assertFalse($article->matrix($actor)->toggleLike());
        $this->assertSame(0, $article->matrixStats()->likes());
        $this->assertNull($article->matrix($actor)->reaction());
    }

    public function test_events_and_daily_rollups(): void
    {
        Event::fake([Reacted::class, Unreacted::class]);
        $article = $this->article();
        $actor = $this->guest();

        $article->matrix($actor)->like();
        $article->matrix($actor)->unlike();

        Event::assertDispatched(Reacted::class, fn (Reacted $e) => $e->context['type'] === 'like' && $e->positive() && $e instanceof MatrixEvent);
        Event::assertDispatched(Unreacted::class, fn (Unreacted $e) => ! $e->positive());
        $this->assertSame(1, (int) DailyCounter::query()->metric('reactions.like')->sum('value'));
    }

    public function test_unknown_reactions_and_closed_items_are_refused(): void
    {
        $article = $this->article();

        try {
            $article->matrix($this->guest())->react('meh');
            $this->fail('Expected a validation error.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('type', $e->errors());
        }

        $draft = $this->article(['published' => false]);
        $this->expectException(EngagementRefused::class);
        $draft->matrix($this->guest())->like();
    }

    public function test_guests_can_be_shut_out_per_signal(): void
    {
        config(['matrix.signals.reaction.guests' => false]);

        try {
            $this->article()->matrix($this->guest())->like();
            $this->fail('Guests should be refused.');
        } catch (EngagementRefused $e) {
            $this->assertSame(EngagementRefused::SIGN_IN, $e->reason);
        }
    }

    public function test_models_only_take_their_signals(): void
    {
        $writer = Author::query()->create(['name' => 'Chinua']);

        $this->assertTrue($writer->matrix($this->account())->follow()->exists);

        $this->expectException(EngagementRefused::class);
        $writer->matrix($this->account($this->user('Bo')))->like();
    }
}
