<?php

declare(strict_types=1);

namespace Atannex\Matrix\Http\Controllers;

use Atannex\Matrix\Contracts\Engageable;
use Atannex\Matrix\Contracts\ResolvesClickTargets;
use Atannex\Matrix\Matrix;
use Atannex\Matrix\Signals\ReadSignal;
use Atannex\Matrix\Subject;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Validator;

/**
 * Tracking beacons sent by matrix.js (navigator.sendBeacon): page views,
 * engaged reading time, click-throughs. Always a bodiless answer, and a bare
 * 422 rather than a redirect when the input is invalid.
 */
final class BeaconController extends Controller
{
    public function view(Request $request, Matrix $matrix): Response
    {
        return $this->guard($request, ['token' => ['required', 'string', 'max:512']], fn (array $data) => $this->track(
            $matrix,
            fn () => $matrix->tokens()->resolve((string) $data['token']),
            fn (Subject $subject) => $subject->view(),
        ));
    }

    public function read(Request $request, Matrix $matrix): Response
    {
        $rules = [
            'token' => ['required', 'string', 'max:512'],
            'seconds' => ['required', 'integer', 'min:1', 'max:86400'],
            'first' => ['sometimes', 'boolean'],
        ];

        return $this->guard($request, $rules, fn (array $data) => $this->track(
            $matrix,
            fn () => $matrix->tokens()->resolve((string) $data['token']),
            fn (Subject $subject) => $matrix->signal(ReadSignal::class)->report($subject->item(), $subject->actor(), (int) $data['seconds'], (bool) ($data['first'] ?? false)),
        ));
    }

    /**
     * A click-through, addressed by the item's token or, when the app binds
     * matrix.beacon.click_targets, by the link's url.
     */
    public function click(Request $request, Matrix $matrix): Response
    {
        $rules = [
            'token' => ['required_without:url', 'nullable', 'string', 'max:512'],
            'url' => ['required_without:token', 'nullable', 'string', 'max:2048'],
            'placement' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9 _\-:.\/]+$/'],
            'page' => ['nullable', 'string', 'max:255'],
            // document.referrer's host: the beacon's own Referer is always this site.
            'referrer' => ['nullable', 'string', 'max:255', 'regex:/^[A-Za-z0-9.\-]+$/'],
        ];

        return $this->guard($request, $rules, function (array $data) use ($matrix) {
            $page = isset($data['page']) ? parse_url((string) $data['page'], PHP_URL_PATH) : null;

            $context = [
                'placement' => $data['placement'] ?? null,
                // Path only: query strings can carry personal data.
                'page' => is_string($page) && $page !== '' ? mb_substr($page, 0, 255) : null,
                'referrer_host' => $data['referrer'] ?? null,
            ];

            return $this->track($matrix, fn () => $this->clickTarget($matrix, $data), fn (Subject $subject) => $subject->click($context));
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function clickTarget(Matrix $matrix, array $data): ?Engageable
    {
        if (! empty($data['token'])) {
            return $matrix->tokens()->resolve((string) $data['token']);
        }

        $class = config('matrix.beacon.click_targets');
        $resolver = $class ? app($class) : null;

        return $resolver instanceof ResolvesClickTargets ? $resolver->resolve((string) $data['url']) : null;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @param  callable(array<string, mixed>): Response  $then
     */
    private function guard(Request $request, array $rules, callable $then): Response
    {
        $validator = Validator::make($request->all(), $rules);

        return $validator->fails() ? response()->noContent(422) : $then($validator->validated());
    }

    /**
     * Throttled before the item is looked up, so floods cost no queries.
     *
     * @param  callable(): ?Engageable  $item
     * @param  callable(Subject): mixed  $record
     */
    private function track(Matrix $matrix, callable $item, callable $record): Response
    {
        $actor = $matrix->actor();

        if (! $matrix->throttle()->attempt('beacon', $actor)) {
            return response()->noContent(429);
        }

        $item = $item();

        if ($item === null) {
            return response()->noContent(config('matrix.beacon.silent') ? 204 : 404);
        }

        $record($matrix->for($item, $actor));

        return response()->noContent();
    }
}
