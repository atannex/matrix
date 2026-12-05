# Matrix

[![Tests](https://github.com/atannex/matrix/actions/workflows/tests.yml/badge.svg)](https://github.com/atannex/matrix/actions/workflows/tests.yml)
[![PHP 8.3+](https://img.shields.io/badge/PHP-8.3%2B-777BB4?logo=php&logoColor=white)](composer.json)
[![Laravel 11 | 12 | 13](https://img.shields.io/badge/Laravel-11%20%7C%2012%20%7C%2013-FF2D20?logo=laravel&logoColor=white)](composer.json)
[![License: MIT](https://img.shields.io/badge/License-MIT-2ea44f.svg)](LICENSE)

**A complete engagement system for Laravel applications.**

Matrix makes it easy to add user interactions to your Laravel application. Track views, likes, reactions, comments, ratings, reviews, bookmarks, shares, follows, and more without building an engagement system from scratch.

Whether you're developing a blog, social platform, marketplace, video platform, learning management system, or online community, Matrix gives you a consistent way to manage how users interact with your content.

It works with authenticated users and guest visitors, while providing engagement statistics you can use for reporting, analytics, and content ranking.

## Why Matrix?

Building engagement functionality usually means creating multiple database tables, relationships, controllers, queries, counters, and tracking mechanisms.

Matrix brings these capabilities together in one package.

- **One interface:** Manage different types of engagement through your Eloquent models.
- **Guest support:** Allow visitors to interact without creating an account.
- **Built-in statistics:** Retrieve views, likes, comments, ratings, and other engagement metrics.
- **Content discovery:** Sort and retrieve popular and trending content.
- **Frontend integration:** Use the included JavaScript client to connect your interface.
- **Moderation:** Manage comments, reviews, and reported content.
- **Extensible:** Add your own engagement signals when your application needs them.

Matrix also provides engagement counters, daily statistics, visitor states, trending calculations, moderation, and configurable abuse protection.

## Installation

Install Matrix using Composer:

```bash
composer require atannex/matrix
```

Run the installer:

```bash
php artisan matrix:install
```

The installer publishes the required configuration and JavaScript resources and offers to run the database migrations.

If you prefer to run the migrations yourself:

```bash
php artisan migrate
```

Your application is now ready to use Matrix.

**Important:** If your application uses UUID or ULID primary keys, configure the appropriate key types in `config/matrix.php` before running migrations.

## Getting started

### 1. Add Matrix to your model

For example, let's make a `Post` model support engagement.

Open `app/Models/Post.php`:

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

That's all you need to prepare your model.

You can use Matrix with other Eloquent models, including articles, products, videos, courses, and user profiles.

### 2. Record interactions

You can now record interactions directly from your model.

```php
// Record a view.
$post->matrix()->view();

// Like a post.
$post->matrix()->like();

// Add a comment.
$post->matrix()->comment('Great article!');

// Rate content.
$post->matrix()->rate(5);

// Bookmark content.
$post->matrix()->bookmark();

// Record a share.
$post->matrix()->share('whatsapp');
```

Matrix automatically resolves the current visitor, whether they are authenticated or browsing as a guest.

### 3. Retrieve engagement statistics

Getting engagement information is straightforward.

```php
$stats = $post->matrixStats();

$views = $stats->views;
$likes = $stats->likes();
$comments = $stats->comments;
$rating = $stats->averageRating();
```

You can use these values in controllers, Blade templates, API resources, dashboards, and reporting systems.

### 4. Find popular content

Matrix includes query scopes for retrieving popular and trending content.

```php
$posts = Post::trending()
    ->take(10)
    ->get();
```

You can also sort content by a particular engagement metric:

```php
$posts = Post::orderByMatrix('views')
    ->paginate(20);
```

This makes it easier to build popular posts, most-viewed articles, trending videos, and other content discovery features.

## Frontend integration

Matrix includes a lightweight JavaScript client that allows you to connect engagement functionality directly to your frontend.

It works without requiring additional JavaScript dependencies.

For example, add the Matrix token to your Blade template:

```blade
<article data-matrix-token="{{ $post->matrixToken() }}"
         data-matrix-track="view read">

    <h2>{{ $post->title }}</h2>

    <button data-matrix-action="like">
        Like
        <span data-matrix-stat="reactions.like"></span>
    </button>

    <span data-matrix-stat="views"></span>
    views

</article>
```

Initialize the client:

```javascript
import { Matrix } from './vendor/matrix.js';

Matrix.autoTrack();
```

The client can automatically handle supported engagement actions, update statistics, and track content visibility and reading activity.

For applications that require more control, Matrix also provides a direct JavaScript API.

## Guest visitors

Not every visitor needs an account to interact with your application.

Matrix supports both authenticated users and guest visitors.

For example:

1. A visitor opens an article.
2. They like or bookmark the article.
3. They create an account later.
4. Their eligible guest engagement can be associated with their new account.

This allows your application to support guest engagement without losing eligible interaction history when visitors register.

You can customize this behavior through the package configuration.

## Engagement statistics and analytics

Matrix provides more than simple interaction counts.

You can retrieve calculated metrics such as:

- Average ratings.
- Bayesian ratings.
- Reaction breakdowns.
- Share statistics.
- Average reading time.
- Engagement scores.
- Trending scores.
- Daily engagement totals.

For applications with multiple content items, Matrix also provides eager-loading methods to retrieve statistics efficiently.

```php
$posts = Post::withMatrixStats()
    ->latest()
    ->paginate(20);
```

This helps avoid unnecessary database queries when displaying engagement information across content feeds.

## Security and privacy

Matrix includes configurable protections designed to help reduce engagement abuse and unnecessary exposure of visitor information.

These include:

- Visitor and IP-based rate limiting.
- Encrypted and signed tracking tokens.
- Bot and crawler filtering.
- Reading-time validation.
- Duplicate comment prevention.
- Configurable content restrictions.
- IP anonymization options.
- Controlled API responses.
- Automatic engagement cleanup when accounts or content are deleted.

Your application's authentication, authorization, and moderation policies remain under your control.

## Customization

Matrix is designed to work with different application requirements.

You can customize:

- Database tables and model classes.
- Engagement signals and reaction types.
- Visitor identification.
- Rating criteria and scoring.
- Comment and review moderation.
- API routes and frontend behavior.
- Database connections.

You can also register custom engagement signals when you need to track interactions beyond the built-in features.

For example, your application could introduce a download signal without modifying the package's core functionality.

## Documentation

The sections above cover the essential setup and common usage.

For advanced functionality, configuration options, JavaScript integration, custom signals, database connections, moderation, analytics, and maintenance, refer to the package's configuration file and source code.

## Contributing

Contributions, bug reports, and feature suggestions are welcome.

If you discover a problem or have an idea that could improve Matrix, feel free to open an issue or submit a pull request.

## License

Matrix is open-source software released under the [MIT License](LICENSE).

## Maintained by ATANNEX

Developed and maintained by **ATANNEX**.

[GitHub Repository](https://github.com/atannex/matrix)
