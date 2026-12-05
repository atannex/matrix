<?php

namespace Atannex\Matrix\Tests\Unit;

use Atannex\Matrix\Concerns\InteractsWithMatrix;
use Atannex\Matrix\Contracts\Engageable;
use Atannex\Matrix\Facades\Matrix;
use Atannex\Matrix\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class TokensTest extends TestCase
{
    public function test_tokens_do_not_reveal_the_model_or_its_key(): void
    {
        $article = $this->article();
        $token = $article->matrixToken();
        [$payload] = explode('.', $token);

        $decoded = (string) base64_decode(strtr($payload, '-_', '+/'));

        $this->assertStringNotContainsString('Article', $decoded);
        $this->assertStringNotContainsString('|'.$article->getKey().'|', $decoded);
        $this->assertTrue($article->is(Matrix::tokens()->resolve($token)));
    }

    public function test_tampered_tokens_are_refused(): void
    {
        $token = $this->article()->matrixToken();
        [$payload, $signature] = explode('.', $token);

        $this->assertNull(Matrix::tokens()->resolve(strrev($payload).'.'.$signature));
        $this->assertNull(Matrix::tokens()->resolve($payload.'.'.strrev($signature)));
    }

    public function test_tokens_issued_before_the_id_moved_last_still_resolve(): void
    {
        $article = $this->article();
        $tokens = Matrix::tokens();
        $call = fn (string $method, mixed ...$args) => (new \ReflectionMethod($tokens, $method))->invoke($tokens, ...$args);

        $payload = $call('encode', $call('encrypt', implode('|', [$article->getMorphClass(), $article->getKey(), now()->getTimestamp()])));

        $this->assertTrue($article->is($tokens->resolve($payload.'.'.$call('sign', $payload))));
    }

    public function test_string_keys_with_any_characters_round_trip(): void
    {
        Schema::create('pages', fn (Blueprint $table) => $table->string('slug')->primary());
        $page = Page::query()->create(['slug' => 'a|b|c']);

        $this->assertTrue($page->is(Matrix::tokens()->resolve($page->matrixToken())));
    }
}

class Page extends Model implements Engageable
{
    use InteractsWithMatrix;

    public $incrementing = false;

    public $timestamps = false;

    protected $primaryKey = 'slug';

    protected $keyType = 'string';

    protected $guarded = [];

    public function acceptsEngagement(?string $signal = null): bool
    {
        return true;
    }
}
