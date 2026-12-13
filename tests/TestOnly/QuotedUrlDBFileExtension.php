<?php

namespace Dynamic\ElementalTemplates\Tests\TestOnly;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Appends a query string carrying a double quote to every generated file URL.
 *
 * The asset store sanitises filenames, so a real upload cannot produce a URL
 * with a `"` in it; a URL-rewriting extension (a CDN or signing module, for
 * example) can. Tests use this to prove the URL is escaped in the markup.
 */
class QuotedUrlDBFileExtension extends Extension implements TestOnly
{
    public const SUFFIX = '?v="onerror="alert(1)';

    protected function updateURL(string &$url): void
    {
        $url .= self::SUFFIX;
    }
}
