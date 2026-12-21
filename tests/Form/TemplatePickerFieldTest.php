<?php

namespace Dynamic\ElementalTemplates\Tests\Form;

use DNADesign\Elemental\Models\ElementalArea;
use DNADesign\Elemental\Models\ElementContent;
use Dynamic\ElementalTemplates\Form\TemplatePickerField;
use Dynamic\ElementalTemplates\Models\Template;
use Dynamic\ElementalTemplates\Tests\TestOnly\AltAreaSamplePage;
use Dynamic\ElementalTemplates\Tests\TestOnly\SamplePage;
use Dynamic\ElementalTemplates\Tests\TestOnly\SamplePageTwo;
use SilverStripe\Dev\SapphireTest;

class TemplatePickerFieldTest extends SapphireTest
{
    /**
     * @var bool
     */
    protected $usesDatabase = true;

    /**
     * @var string[]
     */
    protected static $extra_dataobjects = [
        SamplePage::class,
        SamplePageTwo::class,
    ];

    public function testPageTypeFilterIncludesAncestorsAndUntypedTemplates()
    {
        $exact = $this->makeTemplate('Exact', SamplePage::class);
        $ancestor = $this->makeTemplate('Ancestor', \Page::class);
        $universal = $this->makeTemplate('Universal', null);
        $descendant = $this->makeTemplate('Descendant', SamplePageTwo::class);

        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template', SamplePage::class);
        $titles = $field->getTemplates()->column('Title');

        // The page's own class, an ancestor class, and untyped templates are listed.
        $this->assertContains('Exact', $titles);
        $this->assertContains('Ancestor', $titles);
        $this->assertContains('Universal', $titles);

        // So is a template typed for a descendant class.
        $this->assertContains('Descendant', $titles);
    }

    public function testUntypedTemplateAppearsForAnyPageType()
    {
        $this->makeTemplate('Universal', null);
        $this->makeTemplate('OtherTyped', SamplePageTwo::class);
        // Neither an ancestor nor a descendant of SamplePage.
        $this->makeTemplate('Unrelated', AltAreaSamplePage::class);

        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template', SamplePage::class);
        $titles = $field->getTemplates()->column('Title');

        $this->assertContains('Universal', $titles);
        $this->assertContains('OtherTyped', $titles);
        $this->assertContains('Unrelated', $titles);
    }

    public function testTemplateTypedForAnotherPageTypeIsOffered()
    {
        $template = $this->makeTemplate('OtherTyped', SamplePageTwo::class);

        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template', SamplePage::class);

        $this->assertSame(['OtherTyped'], $field->getTemplates()->column('Title'));

        $html = (string) $field->Field();
        $this->assertStringContainsString(sprintf('data-template-id="%d"', $template->ID), $html);
        $this->assertStringNotContainsString('No templates available', $html);
    }

    public function testPageTypeFilterAccessorsKeepTheirValue()
    {
        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template', SamplePage::class);
        $this->assertSame(SamplePage::class, $field->getPageTypeFilter());

        $this->assertSame($field, $field->setPageTypeFilter(SamplePageTwo::class));
        $this->assertSame(SamplePageTwo::class, $field->getPageTypeFilter());
    }

    public function testNoPageTypeFilterReturnsAllTemplates()
    {
        $this->makeTemplate('Typed', SamplePageTwo::class);
        $this->makeTemplate('Untyped', null);

        // The page type argument is optional; every template is listed without it too.
        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template');
        $titles = $field->getTemplates()->column('Title');

        $this->assertContains('Typed', $titles);
        $this->assertContains('Untyped', $titles);
    }

    public function testGroupedTemplatesFollowConfiguredCategoryOrder()
    {
        // Created out of configured order on purpose; groups must come back in
        // the template_categories order with uncategorised templates last.
        $this->makeTemplate('Band', null, 'Conversion');
        $this->makeTemplate('Hero', null, 'Heroes');
        $this->makeTemplate('Loose', null, null);

        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template');
        $groups = $field->getGroupedTemplates();

        $this->assertEquals(['Heroes', 'Conversion', 'Other'], $groups->column('Title'));
        $this->assertEquals(['Loose'], $groups->last()->Templates->column('Title'));
    }

    public function testUnknownCategoryGroupsAfterConfiguredOnes()
    {
        $this->makeTemplate('Custom', null, 'Bespoke Category');
        $this->makeTemplate('Hero', null, 'Heroes');

        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template');
        $groups = $field->getGroupedTemplates();

        $this->assertEquals(['Heroes', 'Bespoke Category'], $groups->column('Title'));
    }

    public function testRealOtherCategoryDoesNotDuplicateHeading()
    {
        Template::config()->set('template_categories', ['Heroes', 'Other']);

        $this->makeTemplate('Hero', null, 'Heroes');
        $this->makeTemplate('RealOther', null, 'Other');
        $this->makeTemplate('Loose', null, null);

        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template');
        $titles = $field->getGroupedTemplates()->column('Title');

        // Exactly one "Other" group — the uncategorised template merges into the
        // real category rather than spawning a second identically-titled group.
        $this->assertSame(['Heroes', 'Other'], $titles);
        $other = $field->getGroupedTemplates()->find('Title', 'Other');
        $this->assertEquals(['RealOther', 'Loose'], $other->Templates->column('Title'));
    }

    public function testAllUncategorisedRendersSingleUnlabelledGroup()
    {
        $this->makeTemplate('One', null, null);
        $this->makeTemplate('Two', null, null);

        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template');
        $groups = $field->getGroupedTemplates();

        // A library with no categories renders flat: one group, no heading.
        $this->assertEquals(1, $groups->count());
        $this->assertSame('', $groups->first()->Title);
        $this->assertEquals(2, $groups->first()->Templates->count());
    }

    public function testEmptyStateHelpLinkIsWellFormed()
    {
        // With no templates at all the field renders the empty state, whose help
        // link points at the Element Templates admin. The URL must keep the slash
        // between the admin root and the section (issue #64).
        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template', SamplePage::class);

        $html = (string) $field->Field();

        $this->assertStringContainsString('admin/elemental-templates', $html);
        $this->assertStringNotContainsString('adminelemental-templates', $html);
    }

    public function testElementCountIsReadPerTemplate()
    {
        $withBlocks = $this->makeTemplateWithArea('WithBlocks');
        $empty = $this->makeTemplateWithArea('Empty');
        $this->makeTemplate('NoArea', null);

        foreach (['One', 'Two'] as $title) {
            $element = ElementContent::create();
            $element->Title = $title;
            $element->ParentID = $withBlocks->ElementsID;
            $element->write();
        }

        $field = TemplatePickerField::create('ApplyTemplateID', 'Select template');
        $counts = $field->getTemplates()->map('Title', 'ElementCount')->toArray();

        $this->assertSame(2, $counts['WithBlocks']);
        $this->assertSame(0, $counts['Empty']);
        $this->assertSame(0, $counts['NoArea']);
        $this->assertSame($withBlocks->getElementCount(), $counts['WithBlocks']);
        $this->assertSame($empty->getElementCount(), $counts['Empty']);
    }

    public function testSearchControlsRenderOutsideTheSubmittedData()
    {
        $this->makeTemplate('Hero', null);

        $xpath = $this->renderField();

        $input = $this->queryOne($xpath, '//input[@type="search"]');
        // No name: never submitted, and not part of the CMS change tracker's form hash.
        $this->assertFalse($input->hasAttribute('name'));
        $this->assertContains('no-change-track', explode(' ', $input->getAttribute('class')));

        $label = $this->queryOne($xpath, sprintf('//label[@for="%s"]', $input->getAttribute('id')));
        $this->assertSame('Search templates', trim($label->textContent));

        $clear = $this->queryOne($xpath, '//button[contains(@class, "template-picker__search-clear")]');
        $this->assertSame('button', $clear->getAttribute('type'));
        $this->assertTrue($clear->hasAttribute('hidden'));

        $status = $this->queryOne($xpath, sprintf('//*[@id="%s"]', $input->getAttribute('aria-describedby')));
        $this->assertSame('polite', $status->getAttribute('aria-live'));
        $this->assertSame('', trim($status->textContent));
    }

    public function testNoSearchControlsWithoutTemplates()
    {
        $this->assertSame(0, $this->renderField()->query('//input[@type="search"]')->length);
    }

    public function testCardSearchTextIsTheTitleAndFullPlainDescription()
    {
        $template = $this->makeTemplate('Hero  Banner', null);
        $template->Description = '<p>' . str_repeat('filler ', 30) . '</p><h3>Fish</h3><ul><li>&amp;&nbsp;<em>chips</em></li><li>peas</li></ul>';
        $template->write();

        $card = $this->queryOne($this->renderField(), '//label[@data-template-id]');

        // Past the 120 characters the card displays, with markup and entities resolved.
        $this->assertStringContainsString('filler', $card->textContent);
        $this->assertStringNotContainsString('chips', $card->textContent);
        $this->assertSame(
            "Hero Banner\n" . str_repeat('filler ', 30) . 'Fish & chips peas',
            $card->getAttribute('data-search-text')
        );
    }

    public function testCardSearchTextHasNoShortcodeSource()
    {
        $template = $this->makeTemplate('Hero', null);
        $template->Description = '<p>Before [image src="/photo.jpg" class="leftAlone"] after</p>';
        $template->write();

        $card = $this->queryOne($this->renderField(), '//label[@data-template-id]');

        $this->assertSame("Hero\nBefore after", $card->getAttribute('data-search-text'));
    }

    public function testCardSearchTextIsEscaped()
    {
        $title = '"><script>alert(1)</script>';
        $template = $this->makeTemplate($title, null);
        $template->Description = '<p>&quot; onclick=&quot;x &lt;img&gt;</p>';
        $template->write();

        $xpath = $this->renderField();
        $card = $this->queryOne($xpath, '//label[@data-template-id]');

        $this->assertSame(0, $xpath->query('//script')->length);
        $this->assertFalse($card->hasAttribute('onclick'));
        $this->assertSame($title . "\n" . '" onclick="x <img>', $card->getAttribute('data-search-text'));
    }

    public function testCardWithoutTitleOrDescriptionHasEmptySearchText()
    {
        Template::create()->write();

        $card = $this->queryOne($this->renderField(), '//label[@data-template-id]');

        $this->assertTrue($card->hasAttribute('data-search-text'));
        $this->assertSame('', $card->getAttribute('data-search-text'));
    }

    private function renderField(): \DOMXPath
    {
        $html = (string) TemplatePickerField::create('ApplyTemplateID', 'Select template')->Field();

        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new \DOMXPath($document);
    }

    private function queryOne(\DOMXPath $xpath, string $query): \DOMElement
    {
        $nodes = $xpath->query($query);
        $this->assertSame(1, $nodes->length, $query);

        return $nodes->item(0);
    }

    private function makeTemplateWithArea(string $title): Template
    {
        $area = ElementalArea::create();
        $area->write();

        $template = $this->makeTemplate($title, null);
        $template->ElementsID = $area->ID;
        $template->write();

        return $template;
    }

    private function makeTemplate(string $title, ?string $pageType, ?string $category = null): Template
    {
        $template = Template::create();
        $template->Title = $title;
        $template->PageType = $pageType;
        $template->Category = $category;
        $template->write();

        return $template;
    }
}
