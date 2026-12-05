<?php

namespace Atannex\Matrix\Tests\Feature;

use Atannex\Matrix\Actor;
use Atannex\Matrix\Facades\Matrix;
use Atannex\Matrix\Signals\Signal;
use Atannex\Matrix\Tests\TestCase;
use Illuminate\Database\Eloquent\Model;

/**
 * The custom signal from the README works as written.
 */
class CustomSignalTest extends TestCase
{
    public function test_a_counter_only_signal_can_be_added(): void
    {
        Matrix::extend(new DownloadSignal);
        $article = $this->article();

        Matrix::signal('download')->record($article, $this->guest());
        Matrix::signal(DownloadSignal::class)->record($article, $this->guest());

        $this->assertSame(2, $article->matrixStats()->downloads);
        $this->assertSame(2, Matrix::counters()->totals(['downloads'])['downloads']);
    }
}

class DownloadSignal extends Signal
{
    public function name(): string
    {
        return 'download';
    }

    public function model(): ?string
    {
        return null; // counter-only: no table of raw rows
    }

    public function table(): ?string
    {
        return null;
    }

    public function identity(): ?array
    {
        return null;
    }

    public function record(Model $item, Actor $actor): void
    {
        $this->matrix()->guard($item, $this->name(), $actor);
        $this->counters()->increment($item, ['downloads' => 1]);
    }
}
