<?php

namespace Ux1\UxStudio\Modules\Seo;

\defined('_JEXEC') or die;

/**
 * Facts of one page (or object): what Context + Meta are in the WordPress edition.
 */
final class Page
{
    /** home | article | category | page | search | other */
    public string $kind = 'other';

    /** article | category | menu | '' : what $id refers to. */
    public string $type = '';

    public int $id = 0;

    public int $number = 1;

    public int $start = 0;

    public string $title = '';

    /** Joomla's native page title of the object ('' when none is set). */
    public string $nativeTitle = '';

    /** Joomla's native meta description. */
    public string $nativeDescription = '';

    /** @var array<string,bool> Joomla's native robots choice. */
    public array $nativeRobots = [];

    /** HTML of the content, or the category description. */
    public string $content = '';

    public string $excerptSource = '';

    public string $category = '';

    public string $author = '';

    /** Author typed by hand into the article's metadata; it is published whatever the author switch says. */
    public string $typedAuthor = '';

    public int $authorId = 0;

    public string $created = '';

    public string $modified = '';

    /** Raw value of the main image field of the object. */
    public string $image = '';

    public string $imageAlt = '';

    public string $search = '';

    public string $language = '*';

    /** Non-SEF internal address ('index.php?...'), '' when the page has none. */
    public string $route = '';

    /** Published and readable by anonymous visitors. */
    public bool $public = true;

    /** Listing without any article (noindex_empty_categories). */
    public bool $empty = false;

    /** @var array<string,mixed> Stored row of the object. */
    public array $meta = [];

    /** @var array<string,mixed> Cached sharing image of the object. */
    public array $imageCache = [];

    /** @var string[] */
    public array $tags = [];

    /** @var array<string,string> Custom fields by name (only when already loaded by Joomla). */
    public array $fields = [];
}
