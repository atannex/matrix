<?php

namespace Atannex\Matrix\Tests\Feature;

use Atannex\Matrix\Support\Connections;
use Atannex\Matrix\Tests\Fixtures\Good;
use Atannex\Matrix\Tests\TestCase;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Query scopes over an item on its own file database: every subquery must
 * read that database, not the default one (two :memory: connections would
 * hide a subquery compiled against the wrong one).
 */
class QueryConnectionsTest extends TestCase
{
    private string $file;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $this->file = tempnam(sys_get_temp_dir(), 'matrix');
        $app['config']->set('database.connections.shop', ['driver' => 'sqlite', 'database' => $this->file, 'prefix' => '', 'foreign_key_constraints' => false]);
        $app['config']->set('matrix.follow_subject_connection', true);
        $app['config']->set('matrix.connections', ['shop']);
        Connections::flush();
    }

    protected function defineDatabaseMigrations(): void
    {
        parent::defineDatabaseMigrations();

        Schema::connection('shop')->create('goods', function (Blueprint $table) {
            $table->id();
            $table->string('title')->default('Toghu');
            $table->boolean('published')->default(true);
            $table->timestamp('published_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });

        $this->artisan('migrate', ['--database' => 'shop', '--path' => realpath(__DIR__.'/../../database/migrations'), '--realpath' => true]);
    }

    protected function tearDown(): void
    {
        DB::purge('shop');
        @unlink($this->file);

        parent::tearDown();
    }

    public function test_totals_scores_and_windows_read_the_items_database(): void
    {
        [$quiet, $popular] = [Good::query()->create(), Good::query()->create()];
        $popular->matrix($this->guest())->view();
        $popular->matrix($this->guest())->view();
        $popular->matrix($this->guest())->like();
        $popular->matrix($this->guest())->rate(4);

        $this->assertSame([$popular->id, $quiet->id], Good::orderByMatrix('views')->pluck('id')->all());
        $this->assertSame(2, (int) Good::withMatrix('views')->find($popular->id)->matrix_views);
        $this->assertSame([$popular->id], Good::whereMatrix('views', '>', 0)->pluck('id')->all());
        $this->assertSame(2, (int) Good::withMatrixSince('views', now()->subDay())->find($popular->id)->matrix_views_since);
        $this->assertSame([$popular->id], Good::whereMatrixSince('views', now()->subDay())->pluck('id')->all());
        $this->assertEqualsWithDelta(3.5, (float) Good::trending(null, ['views' => 1.5, 'reactions.like' => 0.5])->first()->matrix_trending, 0.001);
        $this->assertEqualsWithDelta(3.5, (float) Good::query()->select('id')->addSelect(['s' => Good::matrixScore(['views' => 1.5, 'reactions.like' => 0.5])])->find($popular->id)->s, 0.001);
        $this->assertEqualsWithDelta(4.0, (float) Good::query()->select('id')->addSelect(['r' => Good::matrixAverageRating()])->find($popular->id)->r, 0.001);
    }

    public function test_the_actors_engagement_reads_the_items_database(): void
    {
        [$saved, $other] = [Good::query()->create(), Good::query()->create()];
        $actor = $this->guest();
        $saved->matrix($actor)->like();
        $saved->matrix($actor)->bookmark();

        $this->assertSame('like', Good::withReactionOf($actor)->find($saved->id)->matrix_reaction);
        $this->assertNull(Good::withReactionOf($actor)->find($other->id)->matrix_reaction);
        $this->assertSame([$saved->id], Good::whereEngagedBy($actor, 'bookmark')->pluck('id')->all());
    }

    public function test_a_signal_kept_on_another_database_is_still_found(): void
    {
        config(['matrix.signals.comment.follow_subject' => false]);
        $good = Good::query()->create();
        Good::query()->create();
        $actor = $this->account();
        $good->matrix($actor)->comment('Beautiful ndop work.');

        $this->assertSame(1, DB::table('matrix_comments')->count());
        $this->assertSame([$good->id], Good::whereEngagedBy($actor, 'comment')->pluck('id')->all());
    }

    public function test_reactions_on_another_database_are_still_attached(): void
    {
        config(['matrix.signals.reaction.follow_subject' => false]);
        [$liked, $other] = [Good::query()->create(), Good::query()->create()];
        $actor = $this->account();
        $liked->matrix($actor)->like();

        $this->assertSame(1, DB::table('matrix_reactions')->count(), 'The reaction lives on the default database.');

        $goods = Good::query()->withReactionOf($actor)->orderBy('id')->get();

        $this->assertSame(['like', null], $goods->pluck('matrix_reaction')->all());
        $this->assertFalse($goods[0]->isDirty(), 'The attribute is not a change to save.');
    }
}
