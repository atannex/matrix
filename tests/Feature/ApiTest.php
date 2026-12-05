<?php

namespace Atannex\Matrix\Tests\Feature;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Contracts\Engageable;
use Atannex\Matrix\Contracts\ResolvesClickTargets;
use Atannex\Matrix\Enums\Status;
use Atannex\Matrix\Facades\Matrix;
use Atannex\Matrix\Models\Click;
use Atannex\Matrix\Models\Follow;
use Atannex\Matrix\Support\Presenter;
use Atannex\Matrix\Tests\Fixtures\Article;
use Atannex\Matrix\Tests\TestCase;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ApiTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('matrix.routes.middleware', []);
    }

    public function test_reactions_and_state_round_trip(): void
    {
        $article = $this->article();
        $token = $article->matrixToken();

        $this->postJson("/matrix/{$token}/reactions", ['type' => 'like'])
            ->assertOk()
            ->assertJsonPath('reactions.like', 1)
            ->assertJsonPath('state.reaction', 'like');

        $this->postJson("/matrix/{$token}/ratings", ['value' => 4])->assertOk()->assertJsonPath('stats.average_rating', 4);
        $this->postJson("/matrix/{$token}/ratings", ['value' => 9])->assertStatus(422)->assertJsonValidationErrors('value');
    }

    public function test_one_batch_request_loads_a_whole_feed_in_a_few_queries(): void
    {
        $user = $this->user();
        $articles = collect(range(1, 20))->map(fn () => $this->article());
        $articles[3]->matrix(Actor::forUser($user))->like();
        $articles[7]->matrix(Actor::forUser($user))->bookmark();
        $articles[9]->matrix($this->guest())->like();
        $closed = $this->article(['published' => false]);

        $tokens = [...$articles->map->matrixToken()->all(), $closed->matrixToken(), 'abc.def'];
        $this->actingAs($user);

        DB::enableQueryLog();
        $response = $this->postJson('/matrix/batch', ['tokens' => $tokens])->assertOk();
        $queries = count(DB::getQueryLog());

        $data = $response->json('data'); // keyed by token, which holds a "."
        $this->assertCount(20, $data, 'Closed and bad tokens are left out.');
        $this->assertSame('like', $data[$tokens[3]]['state']['reaction']);
        $this->assertTrue($data[$tokens[7]]['state']['bookmarked']);
        $this->assertNull($data[$tokens[9]]['state']['reaction']);
        $this->assertSame(1, $data[$tokens[9]]['stats']['reactions']);
        $this->assertLessThanOrEqual(12, $queries, "A feed of 20 items took {$queries} queries.");

        $this->postJson('/matrix/batch', ['tokens' => array_fill(0, 101, $tokens[0])])->assertStatus(422);
    }

    public function test_rendering_a_token_issues_the_guest_cookie_once(): void
    {
        $this->article()->matrixToken();
        $this->article()->matrixToken();

        $this->assertCount(1, Cookie::getQueuedCookies());
        $this->assertSame(config('matrix.cookie.name'), Cookie::getQueuedCookies()[0]->getName());
    }

    public function test_bad_or_expired_tokens_are_not_found(): void
    {
        $this->getJson('/matrix/abc.def')->assertNotFound();

        $token = $this->article()->matrixToken();
        $this->travel(2)->days();
        $this->getJson("/matrix/{$token}")->assertNotFound();
    }

    public function test_guests_comment_with_a_name_and_never_see_emails(): void
    {
        $token = $this->article()->matrixToken();

        $this->postJson("/matrix/{$token}/comments", ['body' => 'Hello from a guest'])->assertStatus(422)->assertJsonValidationErrors('guest_name');

        $this->postJson("/matrix/{$token}/comments", ['body' => 'Hello from a guest', 'guest_name' => 'Zara', 'guest_email' => 'zara@example.com'])
            ->assertCreated()
            ->assertJsonPath('comment.author', 'Zara')
            ->assertJsonPath('comment.pending', true)
            ->assertJsonMissing(['guest_email' => 'zara@example.com']);
    }

    public function test_closed_items_answer_404(): void
    {
        $token = $this->article(['published' => false])->matrixToken();

        $this->postJson("/matrix/{$token}/reactions", ['type' => 'like'])->assertNotFound();
    }

    public function test_beacons_count_views_and_reading(): void
    {
        $article = $this->article();
        $token = $article->matrixToken();

        $this->withHeader('User-Agent', 'Mozilla/5.0')->post('/matrix/beacon/view', ['token' => $token])->assertNoContent();
        $this->withHeader('User-Agent', 'Mozilla/5.0')->post('/matrix/beacon/read', ['token' => $token, 'seconds' => 12])->assertNoContent();
        $this->post('/matrix/beacon/view', ['token' => 'nope.nope'])->assertNoContent(404);

        $this->assertSame(1, $article->matrixStats()->views);
        $this->assertSame(12, $article->matrixStats()->read_seconds);
    }

    public function test_beacons_answer_bare_422_and_can_stay_silent(): void
    {
        $this->post('/matrix/beacon/read', ['token' => 'x', 'seconds' => 'lots'])->assertNoContent(422);

        config(['matrix.beacon.silent' => true]);
        $this->post('/matrix/beacon/view', ['token' => 'nope.nope'])->assertNoContent();
    }

    public function test_click_beacons_can_send_the_link_instead_of_a_token(): void
    {
        $article = $this->article();
        $this->app->instance(ArticleLinks::class, new ArticleLinks);
        config(['matrix.beacon.click_targets' => ArticleLinks::class]);

        $this->withHeader('User-Agent', 'Mozilla/5.0')->post('/matrix/beacon/click', [
            'url' => "/articles/{$article->id}",
            'placement' => 'home:top',
            'page' => '/?utm_source=mail',
        ])->assertNoContent();
        $this->post('/matrix/beacon/click', ['url' => '/elsewhere'])->assertNoContent(404);

        $this->assertSame(1, $article->matrixStats()->clicks);
        $this->assertSame('/', Click::sole()->page, 'Query strings are dropped.');
    }

    public function test_read_beacons_cannot_claim_more_time_than_has_passed(): void
    {
        $article = $this->article();
        $token = $article->matrixToken();
        $this->withCredentials()->withUnencryptedCookie(config('matrix.cookie.name'), (string) Str::uuid())->withHeader('User-Agent', 'Mozilla/5.0');

        $this->post('/matrix/beacon/read', ['token' => $token, 'seconds' => 86400, 'first' => 1])->assertNoContent();
        $this->post('/matrix/beacon/read', ['token' => $token, 'seconds' => 86400, 'first' => 1])->assertNoContent();
        $this->travel(15)->seconds();
        $this->post('/matrix/beacon/read', ['token' => $token, 'seconds' => 86400])->assertNoContent();

        $stats = $article->matrixStats();
        $this->assertSame(1, $stats->reads, 'One read per view window, and only when the page says it is the first report.');
        $this->assertLessThanOrEqual(1800 + 15 + 5, $stats->read_seconds);
        $this->assertGreaterThanOrEqual(1800 + 15, $stats->read_seconds);
    }

    public function test_click_beacons_take_the_referrer_from_the_page(): void
    {
        $article = $this->article();

        $this->withHeader('User-Agent', 'Mozilla/5.0')->withHeader('Referer', 'https://localhost/home')
            ->post('/matrix/beacon/click', ['token' => $article->matrixToken(), 'referrer' => 'news.example.com'])
            ->assertNoContent();
        $this->post('/matrix/beacon/click', ['token' => $article->matrixToken(), 'referrer' => 'bad host/'])->assertNoContent(422);

        $this->assertSame('news.example.com', Click::sole()->referrer_host);
    }

    public function test_comment_likes_answer_like_every_other_write(): void
    {
        $article = $this->article();
        $comment = $article->matrix($this->account())->comment('Worth reading');

        $this->postJson("/matrix/{$article->matrixToken()}/comments/{$comment->id}/like")
            ->assertOk()
            ->assertJsonPath('liked', true)
            ->assertJsonPath('likes', 1)
            ->assertJsonStructure(['stats', 'reactions', 'state']);
    }

    public function test_comment_ids_too_large_for_an_int_are_not_found(): void
    {
        $token = $this->article()->matrixToken();

        $this->postJson("/matrix/{$token}/comments/99999999999999999999/like")->assertNotFound();
    }

    public function test_comments_meta_pages_over_top_level_comments(): void
    {
        $article = $this->article();
        $account = $this->account();
        $parent = $article->matrix($account)->comment('First');
        $article->matrix($account)->comment('A reply', $parent->id);

        $this->getJson("/matrix/{$article->matrixToken()}/comments")
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('meta.count', 2);
    }

    public function test_guests_are_told_to_sign_in_before_being_asked_for_a_name(): void
    {
        config(['matrix.signals.comment.guests' => false, 'matrix.signals.review.guests' => false]);
        $token = $this->article()->matrixToken();

        $this->postJson("/matrix/{$token}/comments", ['body' => 'Hi'])->assertForbidden()->assertJsonPath('reason', 'sign_in');
        $this->postJson("/matrix/{$token}/reviews", ['body' => 'Hi'])->assertForbidden()->assertJsonPath('reason', 'sign_in');
    }

    public function test_open_reports_are_not_public(): void
    {
        $article = $this->article();
        $article->matrix($this->guest())->report('spam');

        $this->getJson("/matrix/{$article->matrixToken()}")->assertOk()->assertJsonMissingPath('stats.reports');
    }

    public function test_spam_looks_pending_to_everyone_but_moderators(): void
    {
        $author = $this->account();
        $comment = $this->article()->matrix($author)->comment('Buy now');
        $comment->update(['status' => Status::Spam]);
        $presenter = $this->app->make(Presenter::class);

        $this->assertSame('pending', $presenter->comment($comment, $author)['status']);
        $this->assertTrue($presenter->comment($comment, $author)['pending']);
        $this->assertSame('spam', $presenter->comment($comment, $this->account($this->user('Mo', moderator: true)))['status']);
    }

    public function test_ipv6_addresses_share_a_limit_per_64(): void
    {
        config(['matrix.limits.beacon' => ['actor' => [100, 60], 'ip' => [1, 60]]]);
        $throttle = Matrix::throttle();

        $this->assertTrue($throttle->attempt('beacon', $this->guestAt('2001:db8:1:2::1')));
        $this->assertFalse($throttle->attempt('beacon', $this->guestAt('2001:db8:1:2:ffff::9')));
        $this->assertTrue($throttle->attempt('beacon', $this->guestAt('2001:db8:1:3::1')));
        $this->assertTrue($throttle->attempt('beacon', $this->guestAt('203.0.113.1')));
        $this->assertTrue($throttle->attempt('beacon', $this->guestAt('203.0.113.2')), 'IPv4 addresses keep their own limit.');
    }

    public function test_following_again_keeps_a_muted_follow_muted(): void
    {
        $token = $this->article()->matrixToken();
        $this->actingAs($this->user());

        $this->postJson("/matrix/{$token}/follow", ['notify' => false])->assertOk()->assertJsonPath('state.following', true);
        $this->postJson("/matrix/{$token}/follow")->assertOk();

        $this->assertFalse(Follow::sole()->notify);
    }

    public function test_actions_are_rate_limited(): void
    {
        config(['matrix.limits.reaction' => ['actor' => [2, 60], 'ip' => [100, 60]]]);
        $token = $this->article()->matrixToken();
        $this->withCredentials()->withUnencryptedCookie(config('matrix.cookie.name'), (string) Str::uuid());

        $this->postJson("/matrix/{$token}/reactions", ['type' => 'like'])->assertOk();
        $this->postJson("/matrix/{$token}/reactions", ['type' => 'like'])->assertOk();
        $this->postJson("/matrix/{$token}/reactions", ['type' => 'like'])->assertStatus(422)->assertJsonValidationErrors('type');
    }

    public function test_array_inputs_are_rejected_instead_of_crashing(): void
    {
        $token = $this->article()->matrixToken();

        $this->deleteJson("/matrix/{$token}/bookmark", ['collection' => ['x']])->assertStatus(422);
        $this->deleteJson("/matrix/{$token}/ratings", ['dimension' => ['x']])->assertStatus(422);
        $this->getJson("/matrix/{$token}/reviews?sort[]=x")->assertStatus(422);
    }

    private function guestAt(string $ip): Actor
    {
        return Actor::guest(null, $ip, 'Mozilla/5.0');
    }
}

final class ArticleLinks implements ResolvesClickTargets
{
    public function resolve(string $url): ?Engageable
    {
        return preg_match('#^/articles/(\d+)$#', $url, $m) ? Article::find((int) $m[1]) : null;
    }
}
