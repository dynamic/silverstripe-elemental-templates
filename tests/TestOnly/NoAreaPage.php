<?php

namespace Dynamic\ElementalTemplates\Tests\TestOnly;

use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Dev\TestOnly;

/**
 * Test-only page without any elemental area relation.
 *
 * The class name is deliberately short, for the table-name reason described on OnlyAltArea.
 */
class NoAreaPage extends SiteTree implements TestOnly
{
    private static $table_name = 'NoAreaPage';
}
