# Matrix

[![Tests](https://github.com/atannex/matrix/actions/workflows/tests.yml/badge.svg)](https://github.com/atannex/matrix/actions/workflows/tests.yml)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](composer.json)
[![Laravel 11 | 12 | 13](https://img.shields.io/badge/Laravel-11%20%7C%2012%20%7C%2013-FF2D20?logo=laravel&logoColor=white)](composer.json)
[![License: MIT](https://img.shields.io/badge/License-MIT-2ea44f.svg)](LICENSE)

**Matrix is an engagement and interaction package for Laravel applications.**

It gives your Eloquent models the ability to collect and manage user interactions such as views, likes, reactions, comments, ratings, reviews, bookmarks, shares, follows, and reports.

Whether you are building a publishing platform, online community, marketplace, learning management system, or content application, Matrix provides the tools to manage engagement without having to build these features from scratch.

It works with both authenticated users and guest visitors, and keeps engagement statistics ready for reporting, ranking, and analytics.

## What can you do with Matrix?

Once installed, you can start recording interactions directly from your Eloquent models.

```php
// Record a view.
$post->matrix()->view();

// Like a post.
$post->matrix()->like();

// Add a comment.
$post->matrix()->comment('This is a great article!');

// Rate content.
$post->matrix()->rate(5);

// Save something for later.
$post->matrix()->bookmark();

// Share content.
$post->matrix()->share('whatsapp');
```

You can also retrieve engagement statistics:

```php
$stats = $post->matrixStats();

$stats->views;
$stats->likes();
$stats->averageRating();
$stats->comments;
```

And find your most popular content:

```php
$posts = Post::trending()
    ->take(10)
    ->get();
```

Matrix handles the underlying records, counters, database queries, and visitor identification.

## Features

Matrix comes with the engagement features most modern applications need.

| Feature | Description |

|---|---|
| Views | Track how many times content has been viewed. |
| Reading time | Measure how long visitors actively spend reading. |
| Clicks | Track clicks from search results, cards, and other placements. |
| Shares | Record shares across supported platforms. |
| Reactions | Support likes, dislikes, love, and custom reactions. |
| Ratings | Collect numerical ratings with optional criteria. |
| Reviews | Allow visitors to submit written reviews. |
| Comments | Support threaded discussions, replies, and moderation. |
| Bookmarks | Let users save content into named collections. |
| Follows | Allow users to follow authors and other models. |
| Reports | Let visitors report inappropriate content. |

Other capabilities include:

- Guest engagement without requiring registration.
- Automatic transfer of guest activity when someone signs in.
- Fast engagement counters and daily statistics.
- Trending content and engagement-based rankings.
- Database-level filtering and sorting.
- Comment and review moderation.
- Configurable rate limiting and abuse protection.
- A JSON API for browser interactions.
- A lightweight JavaScript client with no additional dependencies.
- Custom engagement signals and replaceable models.
- Support for multiple database connections.
- Automatic cleanup when users or engaged models are deleted.

## Installation

### 1. Install through Composer

Run the following command inside your Laravel project:

```bash
composer require atannex/matrix
```

Composer will download the package and register its Laravel integration.

### 2. Run the installer

```bash
php artisan matrix:install
```

The installer publishes the configuration file and JavaScript client and offers to run the database migrations.

### 3. Run migrations manually (optional)

If you prefer to manage installation yourself:

```bash
php artisan vendor:publish --tag=matrix-config

php artisan vendor:publish --tag=matrix-js

php artisan migrate
```

The package migrations run directly from Matrix, so publishing them is not required.

If you need to customize the migration files, publish them using:

```bash
php artisan vendor:publish --tag=matrix-migrations
```

**Important:** If your application uses UUID or ULID primary keys, configure `morph_key` and `user_key` in `config/matrix.php` before running migrations.

For example, use `uuid` or `ulid` instead of the default integer key type.

## Getting started

### 1. Prepare your Eloquent model

Choose the model you want to make engageable. For example, you might want users to interact with posts.

Open your `Post` model and add the Matrix interface and trait:

```php
<?php

namespace App\Models;

use Atannex\Matrix\Concerns\InteractsWithMatrix;
use Atannex\Matrix\Contracts\Engageable;
use Illuminate\Database\Eloquent\Model;

class Post extends Model implements Engageable
{
    use InteractsWithMatrix;
}
```

That's all you need to make your model work with Matrix.

You can use the same approach with other Eloquent models, such as:

- Articles
- Products
- Videos
- Courses
- Comments
- User profiles

### 2. Record user interactions

You can now record engagement anywhere in your Laravel application.

For example, inside a controller:

```php
public function like(Post $post)
{
    $post->matrix()->like();

    return back();
}
```

Or record several different interactions:

```php
$post->matrix()->view();

$post->matrix()->like();

$post->matrix()->comment('Excellent content!');

$post->matrix()->share('whatsapp');
```

Matrix automatically identifies the current visitor, whether they are logged in or browsing as a guest.

### 3. Retrieve engagement statistics

Use `matrixStats()` whenever you need to display engagement information.

```php
$stats = $post->matrixStats();

$views = $stats->views;

$likes = $stats->likes();

$comments = $stats->comments;

$rating = $stats->averageRating();
```

You can use these values in Blade templates, controllers, API resources, dashboards, and analytics pages.

## Understanding visitors and accounts

Matrix identifies every interaction through an actor.

An actor represents the person or browser responsible for an interaction.

There are two built-in actor types:

### Working with actors

Matrix automatically resolves the current visitor:

```php
$post->matrix();
```

You can also specify an actor manually:

```php
use Atannex\Matrix\Actor;

$post->matrix(Actor::forUser($user));

$post->matrix(Actor::guest($browserId));
```

Or perform an action as another user:

```php
$post->matrix()->as(
    Actor::forUser($otherUser)
)->like();
```

### What happens when a guest signs in?

Matrix can automatically associate a guest's previous engagement with their newly authenticated account.

For example:

1. A visitor reads an article.
2. They like the article without creating an account.
3. Later, they register or sign in.
4. Matrix transfers their eligible guest engagement to their account.

If the account has already performed the same interaction, the account's existing record takes priority.

You can disable this behavior through the `claim_on_login` configuration option.

The guest cookie is issued when a page renders a Matrix token. If your application uses a cookie-consent banner, you can configure `cookie.issue_on_render` to `false`.

## Working with engagement features

The following examples show how to use each of Matrix's built-in engagement features.

### Views and reading time

Record when someone visits your content:

```php
$outcome = $post->matrix()->view();
```

Matrix returns a `ViewOutcome` indicating whether the visit was a first view, first view today, repeat, or ignored.

By default, repeated visits within the configured view window (30 minutes) are not counted again.

Reading time can also be recorded:

```php
$post->matrix()->read(45);
```

This records 45 seconds of reading time, subject to the server-side validation rules.

Retrieve average reading time:

```php
$post->matrixStats()->averageReadSeconds();
```

Matrix's browser client can automatically track reading time while the visitor is active and the content is visible.

### Click tracking

Track clicks from different parts of your application:

```php
$post->matrix()->click([
    'placement' => 'search',
    'page' => '/search',
]);
```

This is useful for understanding where visitors discover your content.

You can configure allowed click placements and how long raw click records are retained.

### Shares

Record when someone shares your content:

```php
$post->matrix()->share('whatsapp');
```

Get a breakdown of shares by platform:

```php
$post->matrixStats()->shareBreakdown();
```

Example result:

```php
[
    'whatsapp' => 12,
    'link' => 4,
]
```

Supported platform names must be configured in `signals.share.platforms`.

### Reactions

Matrix supports reactions beyond the traditional like button.

```php
// Add or change a reaction.
$post->matrix()->react('love');

// Remove the current reaction.
$post->matrix()->unreact();

// Toggle a reaction.
$post->matrix()->toggleReaction('love');
```

You can also use the dedicated methods:

```php
$post->matrix()->like();

$post->matrix()->unlike();

$post->matrix()->toggleLike();

$post->matrix()->dislike();

$post->matrix()->undislike();

$post->matrix()->toggleDislike();
```

Check the current visitor's reaction:

```php
$post->matrix()->reaction();

$post->matrix()->liked();
```

Get reaction statistics:

```php
$post->matrixStats()->reactionBreakdown();
```

Reaction types, emojis, and sentiment values are managed through `config/matrix.php`.

### Ratings

Allow visitors to rate your content.

```php
$post->matrix()->rate(4);
```

You can also collect ratings for specific criteria:

```php
$post->matrix()->rate(
    5,
    'quality',
    'Excellent quality'
);
```

Retrieve the visitor's ratings:

```php
$post->matrix()->rating();

$post->matrix()->ratings();
```

Remove a rating:

```php
$post->matrix()->unrate('quality');
```

Get rating statistics:

```php
$stats = $post->matrixStats();

$stats->averageRating();

$stats->averageRating('quality');

$stats->bayesianRating();

$stats->ratingHistogram();
```

Bayesian ratings help prevent content with very few ratings from receiving an artificially high ranking.

You can configure the minimum and maximum scores, rating criteria, and rating behavior in `config/matrix.php`.

### Reviews

Reviews allow visitors to share written feedback, optionally accompanied by a rating.

```php
$post->matrix()->review(
    'Fits perfectly and the colours are rich.',
    rating: 5,
    title: 'Lovely'
);
```

Guest visitors can also submit reviews with their name and email:

```php
use Atannex\Matrix\Author;

$post->matrix()->review(
    'Arrived quickly.',
    4,
    guest: Author::make('Ama', 'ama@example.com')
);
```

The guest's email is not displayed publicly.

Retrieve the current visitor's review:

```php
$post->matrix()->myReview();
```

Retrieve reviews:

```php
$post->matrix()->reviews(
    perPage: 10,
    sort: 'helpful'
);
```

Available sorting options:

- `helpful`
- `highest`
- `lowest`
- `newest`

Remove a review:

```php
$post->matrix()->unreview();
```

Reviews can be moderated just like comments. Authors can also edit their reviews within the configured editing window.

### Comments and replies

Matrix supports threaded comments, allowing visitors to participate in discussions.

Create a comment:

```php
$comment = $post->matrix()->comment(
    'Great article!'
);
```

Reply to an existing comment:

```php
$reply = $post->matrix()->comment(
    'I completely agree!',
    replyTo: $comment->id
);
```

Retrieve comments:

```php
$comments = $post->matrix()->comments(
    limit: 20,
    offset: 0
);
```

Edit a comment:

```php
$post->matrix()->editComment(
    $comment->id,
    'Updated comment text'
);
```

Delete a comment:

```php
$post->matrix()->deleteComment($comment->id);
```

Like or unlike a comment:

```php
$post->matrix()->toggleCommentLike($comment->id);
```

Check whether a visitor can comment:

```php
$restriction = $post->matrix()->commentRestriction();
```

If commenting is restricted, Matrix provides the reason.

Comment behavior can be customized through `config/matrix.php`, including:

- Maximum reply depth.
- Editing time limits.
- Guest comment moderation.
- Email verification requirements.
- Maximum number of links.
- Blocked words.
- Minimum and maximum comment lengths.
- Duplicate comment prevention.

### Bookmarks

Allow visitors to save content for later.

Add an item to the default collection:

```php
$post->matrix()->bookmark();
```

Create or use a named collection:

```php
$post->matrix()->bookmark(
    'weekend',
    note: 'Read this on Saturday'
);
```

Check whether an item has been bookmarked:

```php
$post->matrix()->bookmarked();
```

Check a specific collection:

```php
$post->matrix()->bookmarked('weekend');
```

Remove a bookmark:

```php
$post->matrix()->unbookmark('weekend');
```

You can also retrieve a visitor's bookmark collection counts:

```php
Matrix::signal('bookmark')->collections(
    Matrix::actor()
);
```

Find content bookmarked by a particular actor:

```php
Post::whereEngagedBy(
    Matrix::actor(),
    'bookmark',
    ['collection' => 'weekend']
)->get();
```

### Follows

Matrix allows users to follow other engageable models, such as authors or user profiles.

Follow an author:

```php
$author->matrix()->follow();
```

Follow without notifications:

```php
$author->matrix()->follow(notify: false);
```

Check whether the visitor is following:

```php
$author->matrix()->following();
```

Unfollow:

```php
$author->matrix()->unfollow();
```

Retrieve followers who should receive notifications:

```php
$followers = Matrix::signal('follow')
    ->about($author)
    ->notifiable()
    ->with('user')
    ->get();
```

Following is restricted to authenticated accounts by default.

### Reports

Allow visitors to report inappropriate content.

```php
$comment->matrix()->report(
    'spam',
    'Posted the same link multiple times.'
);
```

Check whether the current visitor has reported the content:

```php
$comment->matrix()->reported();
```

Report reasons are configured through `reports.reasons`.

When content reaches the configured reporting threshold, Matrix can automatically hide it while it awaits moderation.

Moderators can resolve reports:

```php
use Atannex\Matrix\Enums\ReportStatus;

Matrix::signal('report')->resolve(
    $report,
    Matrix::actor(),
    ReportStatus::Resolved,
    'The comment was removed.'
);
```

## Displaying engagement statistics

The `matrixStats()` method gives you access to an item's engagement totals.

```php
$stats = $post->matrixStats();
```

You can retrieve individual metrics:

```php
$stats->views;

$stats->comments;

$stats->get('reactions.love');

$stats['shares.whatsapp'];
```

You can also check whether a metric has a non-zero value:

```php
$stats->has('comments');
```

Retrieve all statistics:

```php
$stats->all();

$stats->toArray();
```

### Available calculated statistics

Matrix also provides methods for calculated engagement values.

| Method | Purpose |

|---|---|
| `likes()` | Total likes. |
| `dislikes()` | Total dislikes. |
| `reaction($type)` | Count for a particular reaction. |
| `reactionBreakdown()` | Breakdown of reaction types. |
| `shareBreakdown()` | Shares grouped by platform. |
| `averageRating()` | Average rating. |
| `bayesianRating()` | Adjusted rating based on the site-wide average. |
| `ratingsCount()` | Number of ratings. |
| `ratingHistogram()` | Distribution of ratings. |
| `averageReviewRating()` | Average rating from approved reviews. |
| `averageReadSeconds()` | Average reading time. |
| `approval()` | Wilson lower-bound approval score. |
| `score()` | Weighted engagement score. |
| `hotness()` | Engagement score adjusted for content age. |

### Site-wide statistics

You can also retrieve statistics across your entire application.

```php
use Atannex\Matrix\Facades\Matrix;

// Total views and comments.
Matrix::counters()->totals([
    'views',
    'comments',
]);

// Statistics for posts only.
Matrix::counters()->totals(
    ['views'],
    Post::class
);

// Statistics for the last 30 days.
Matrix::counters()->totalsBetween(
    now()->subDays(30),
    now(),
    ['views']
);

// Daily views for a particular post.
Matrix::counters()->dailyBetween(
    now()->subDays(13),
    now(),
    ['views'],
    $post
);

// Most viewed posts this week.
Matrix::counters()->top(
    Post::class,
    'views',
    now()->subWeek(),
    limit: 10
);
```

These methods are useful for analytics dashboards, reporting systems, and administrative panels.

## Building feeds and content lists

When displaying multiple posts, avoid loading statistics separately for every item.

Matrix provides eager-loading methods to retrieve engagement information efficiently.

```php
$posts = Post::withMatrixStats()
    ->latest()
    ->paginate(20);
```

You can then access statistics without triggering an additional query for each post:

```php
foreach ($posts as $post) {
    echo $post->matrixStats()->views;
}
```

You can also retrieve statistics and visitor states for an entire collection:

```php
$stats = Matrix::statsFor($posts);

$states = Matrix::statesFor($posts);
```

`statesFor()` provides the current visitor's engagement state across the supplied items.

This is useful when building feeds where you need to show whether someone has liked, bookmarked, rated, or followed something.

## Finding popular and trending content

Matrix provides database-level query scopes for sorting and filtering content by engagement.

### Sort by views

```php
$posts = Post::orderByMatrix('views')
    ->paginate();
```

### Find posts with at least 10 comments

```php
$posts = Post::whereMatrix(
    'comments',
    '>=',
    10
)->get();
```

### Retrieve engagement metrics with your query

```php
$posts = Post::withMatrix(
    'views',
    'reactions.like'
)->get();
```

### Find trending content

```php
$posts = Post::trending()
    ->take(10)
    ->get();
```

By default, trending uses weighted engagement over the last seven days.

You can customize the period and metric weights:

```php
$posts = Post::trending(
    now()->subDay(),
    [
        'views' => 1,
        'comments' => 5,
    ]
)->get();
```

### Query statistics within a date range

```php
Post::orderByMatrixSince(
    'views',
    now()->subDays(30)
)->get();
```

Other available methods include:

```php
Post::withMatrixSince(
    'views',
    now()->subDays(30)
)->get();

Post::whereMatrixSince(
    'shares',
    now()->subWeek()
)->get();
```

### Find content interacted with by a particular visitor

```php
Post::whereEngagedBy(
    $actor,
    'bookmark'
)->get();
```

Filter by a specific reaction:

```php
Post::whereEngagedBy(
    $actor,
    'reaction',
    ['type' => 'love']
)->get();
```

Retrieve the visitor's reaction with each post:

```php
Post::withReactionOf($actor)->get();
```

These queries are executed at the database level, allowing them to work with your existing Eloquent queries and pagination.

## Comment and review moderation

Matrix includes moderation tools to help keep user-generated content under control.

Comments and reviews can have four statuses:

| Status | Meaning |

|---|---|
| `pending` | Waiting for approval. |
| `approved` | Approved and publicly visible. |
| `rejected` | Rejected by a moderator. |
| `spam` | Identified as spam. |

Only approved content is publicly visible. Authors can still see their own pending submissions.

### Configure moderators

By default, Matrix uses the `matrix.moderate` authorization gate.

Define it in your application:

```php
use Illuminate\Support\Facades\Gate;

Gate::define(
    'matrix.moderate',
    fn (User $user) => $user->is_admin
);
```

You can also define custom moderator logic:

```php
Matrix::moderatorsUsing(
    fn (User $user, ?Model $content) =>
        $user->hasRole('editor')
);
```

### Automatically hold content

You can hold submissions from restricted users:

```php
Matrix::holdUsing(
    fn (User $user) => $user->is_restricted
);
```

### Approve or reject content

```php
use Atannex\Matrix\Enums\Status;

Matrix::moderate(
    $comment,
    Status::Approved,
    Matrix::actor()
);

Matrix::moderate(
    $review,
    Status::Rejected,
    Matrix::actor()
);
```

Matrix automatically updates the relevant counters when moderation changes the visibility of content.

## Protecting your application from abuse

Matrix includes configurable protections for engagement endpoints.

These include:

- Per-visitor rate limiting.
- Per-IP rate limiting.
- IPv6 subnet-based limits.
- Encrypted and signed item tokens.
- Bot and crawler filtering.
- Server-side reading-time validation.
- Duplicate comment prevention.
- Configurable content restrictions.
- Allow-lists for client-supplied metric names.

For example, you can apply rate limiting directly to a comment action:

```php
$post->matrix()
    ->throttled('body')
    ->comment($request->input('body'));
```

Rate limits are configured through `config('matrix.limits')`.

## Using Matrix in your frontend

Matrix includes a lightweight JavaScript client that communicates with its JSON API.

It has no additional JavaScript dependencies.

After installation, the client is published to:

```text
resources/js/vendor/matrix.js
```

You can import it into your JavaScript bundle or serve it directly as an ES module.

### 1. Add the required Blade meta tags

Your page should include the CSRF token:

```blade
<meta name="csrf-token" content="{{ csrf_token() }}">
```

If you changed the Matrix API prefix, specify it as well:

```blade
<meta name="matrix-base" content="/matrix">
```

### 2. Add Matrix attributes to your content

For example, create a post card:

```blade
<article
    data-matrix-token="{{ $post->matrixToken() }}"
    data-matrix-track="view read"
>
    <h2>{{ $post->title }}</h2>

    <button data-matrix-action="like">
        Like
        <span data-matrix-stat="reactions.like"></span>
    </button>

    <span data-matrix-stat="views"></span>
    views
</article>
```

### 3. Initialize the JavaScript client

```html
<script type="module">
    import { Matrix } from '/js/vendor/matrix.js';

    Matrix.autoTrack();
</script>
```

That's it.

Matrix will automatically initialize the supported elements on the page.

### What does autoTrack() do?

When you call `Matrix.autoTrack()`, the client:

1. Tracks views when an item becomes sufficiently visible.
2. Measures active reading time while the visitor is reading.
3. Loads engagement totals and visitor states in a batch request.
4. Connects buttons to the appropriate Matrix actions.
5. Updates every copy of an item when its engagement changes.
6. Prevents duplicate initialization when called again.

This is particularly useful for applications with infinite scrolling or dynamically loaded content.

### Available HTML actions

The `data-matrix-action` attribute supports:

- `like`
- `dislike`
- `react`
- `unreact`
- `rate`
- `unrate`
- `unreview`
- `share`
- `bookmark`
- `unbookmark`
- `follow`
- `unfollow`
- `report`
- `likeComment`
- `deleteComment`

### Using JavaScript directly

If you prefer more control over frontend interactions, use the Matrix JavaScript API.

```javascript
import { Matrix } from './vendor/matrix.js';

const post = new Matrix(token);

// Track views and reading time.
post.trackView(element);

const stopReading = post.trackReading({
    element
});

// Track clicks.
post.trackClick({
    placement: 'related'
});

// Record a reaction.
const result = await post.react('like');

// Submit a rating.
await post.rate(5, {
    dimension: 'overall'
});

// Add a comment.
await post.comment('Great read!', {
    replyTo: 12
});

// Retrieve comments.
await post.comments({
    limit: 20,
    offset: 0
});

// Submit a review.
await post.review('Lovely', {
    rating: 5,
    guestName: 'Ama',
    guestEmail: 'ama@example.com'
});

// Record a share.
await post.share('whatsapp');

// Bookmark content.
await post.bookmark('weekend');

// Follow an author.
await post.follow(false);

// Report content.
await post.report('spam');
```

For applications that dynamically load content, you can load multiple items in one request:

```javascript
await Matrix.load(
    document.querySelectorAll('[data-matrix-token]')
);
```

### Listening for Matrix events

The JavaScript client dispatches events that you can listen for in your application.

Listen for successful updates:

```javascript
document.addEventListener('matrix:updated', ({ detail }) => {
    const { stats, reactions, state } = detail;

    // Update your application interface.
});
```

Listen for errors:

```javascript
document.addEventListener('matrix:error', ({ detail }) => {
    const { status, message, errors, reason } = detail;

    if (reason === 'sign_in') {
        // Ask the visitor to sign in.
    }
});
```

### Using your own API routes

If you prefer to handle requests through your own controllers, disable the package routes:

```php
// config/matrix.php

'routes' => [
    'enabled' => false,
],
```

You can then call Matrix methods directly from your application.

## Listening for engagement events

Matrix dispatches events whenever an engagement action occurs.

This makes it possible to integrate Matrix with other application features, such as:

- Activity feeds.
- Notifications.
- Webhooks.
- Analytics.
- Audit systems.
- External integrations.

All Matrix events implement the `MatrixEvent` contract.

You can listen for them using Laravel's event system:

```php
use Atannex\Matrix\Contracts\MatrixEvent;
use Illuminate\Support\Facades\Event;

Event::listen(
    MatrixEvent::class,
    function (MatrixEvent $event) {
        $event->signal();

        $event->positive();

        $event->subject;

        $event->actor;

        $event->record;

        $event->context;
    }
);
```

Available events include:

| Event | Description |

|---|---|
| `Viewed` | An item was viewed. |
| `Read` | Reading activity was recorded. |
| `Clicked` | An item was clicked. |
| `Shared` | Content was shared. |
| `Reacted` | A reaction was added or changed. |
| `Unreacted` | A reaction was removed. |
| `Rated` | A rating was submitted or changed. |
| `Unrated` | A rating was removed. |
| `Reviewed` | A review was created or edited. |
| `ReviewRemoved` | A review was removed. |
| `Commented` | A comment was created. |
| `CommentEdited` | A comment was edited. |
| `CommentRemoved` | A comment was removed. |
| `Bookmarked` | Content was bookmarked. |
| `Unbookmarked` | A bookmark was removed. |
| `Followed` | An item was followed. |
| `Unfollowed` | An item was unfollowed. |
| `Reported` | Content was reported. |
| `ReportResolved` | A report was resolved. |
| `Moderated` | A comment or review was moderated. |

Events are safe to queue. Their serialized representation does not carry user attributes, session IDs, or full IP addresses.

## Privacy and data protection

Matrix includes several measures to reduce unnecessary exposure of visitor information.

- IP addresses used for analytics can be anonymized.
- Bots, crawlers, and link previews are excluded from view counts.
- API responses do not expose emails, IP addresses, actor keys, or report counts.
- Tracking tokens are encrypted and expire after their configured lifetime.
- Queued events do not carry full IP addresses or session information.
- Account deletion triggers the configured engagement cleanup process.

If `atannex/detector` is installed, Matrix can use its bot detection list, which includes more than 200 named bots.

### Deleting engagement data

Matrix automatically manages engagement cleanup when an engageable model or user is permanently deleted, provided `cleanup_on_delete` is enabled.

When an engageable model is deleted, its engagement records and associated totals are removed.

When a user is deleted:

- Their reactions, bookmarks, follows, reports, comments, and reviews are removed.
- Affected counters are updated.
- Replies from other users are preserved.
- Comments with replies can remain as anonymous placeholders.
- Views, ratings, shares, and clicks can remain in aggregate statistics without identifying the deleted account.

You can also trigger cleanup manually:

```php
Matrix::forget($post);

Matrix::forgetUser($user);
```

## Using multiple databases

Matrix supports storing engagement data on separate database connections.

This is useful when your application has models distributed across multiple databases.

Configure the connection in `config/matrix.php`:

```php
'follow_subject_connection' => true,

'connections' => [
    'shop',
],
```

Run the Matrix migrations on the additional connection:

```bash
php artisan migrate --database=shop
```

Each configured database must contain the Matrix tables.

If a model belongs to a database that has not been configured, Matrix refuses engagement operations for that model rather than silently allowing incomplete cleanup or rebuilding.

You can also configure individual signals to use a separate database connection through `signals.{name}.follow_subject`.

## Extending Matrix

Matrix is designed to be extended when your application needs functionality beyond the built-in engagement signals.

### Creating a custom signal

For example, suppose your application needs to track file downloads.

You can create a custom signal:

```php
use Atannex\Matrix\Actor;
use Atannex\Matrix\Signals\Signal;
use Illuminate\Database\Eloquent\Model;

class DownloadSignal extends Signal
{
    public function name(): string
    {
        return 'download';
    }

    public function model(): ?string
    {
        return null;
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
        $this->matrix()->guard(
            $item,
            $this->name(),
            $actor
        );

        $this->counters()->increment(
            $item,
            ['downloads' => 1]
        );
    }
}
```

Register the signal in a service provider:

```php
Matrix::extend(new DownloadSignal);
```

You can now record downloads:

```php
Matrix::signal('download')->record(
    $file,
    Matrix::actor()
);
```

And retrieve the counter:

```php
$file->matrixStats()->downloads;
```

Signals that maintain raw records must also implement the appropriate `recount()` and `owns()` methods so their metrics can be rebuilt.

### Replacing built-in models

You can replace Matrix models with your own subclasses.

This allows you to introduce custom relationships, casts, or application-specific behavior.

Configure replacements through:

```php
config('matrix.models');
```

Table names can also be customized through:

```php
config('matrix.tables');
```

### Custom actor resolution

If your application uses a different authentication system, you can provide your own actor resolver.

Implement:

```php
Atannex\Matrix\Contracts\ResolvesActors
```

Then bind your implementation through Laravel's service container.

This is particularly useful for applications using custom API authentication or token-based authentication.

## Artisan commands

Matrix provides several Artisan commands for managing and maintaining engagement data.

| Command | Purpose |

|---|---|
| `php artisan matrix:install` | Install Matrix configuration and JavaScript resources. |
| `php artisan matrix:recount` | Rebuild engagement totals from raw records. |
| `php artisan matrix:prune` | Remove expired raw click records while preserving totals. |
| `php artisan matrix:stats {type} {id}` | Display an item's statistics and scores. |
| `php artisan matrix:signals` | List registered engagement signals. |

### Rebuilding statistics

If you need to rebuild counters:

```bash
php artisan matrix:recount
```

You can also restrict the operation to a specific model type:

```bash
php artisan matrix:recount --type=App\\Models\\Post
```

### Cleaning up old click records

Matrix allows old raw click records to be removed while retaining their aggregate statistics.

Run:

```bash
php artisan matrix:prune
```

You can schedule this command to run automatically.

In `routes/console.php`:

```php
use Illuminate\Support\Facades\Schedule;

Schedule::command('matrix:prune')->daily();
```

## Configuration

After installation, Matrix publishes:

```text
config/matrix.php
```
