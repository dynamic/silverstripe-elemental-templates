<?php

namespace Dynamic\ElementalTemplates\Tests\Extension;

use DNADesign\Elemental\Extensions\ElementalAreasExtension;
use DNADesign\Elemental\Forms\ElementalAreaField;
use DNADesign\Elemental\Forms\MoveFormFactory;
use DNADesign\Elemental\Models\BaseElement;
use DNADesign\Elemental\Models\ElementalArea;
use DNADesign\Elemental\Models\ElementContent;
use Dynamic\ElementalTemplates\Models\Template;
use Dynamic\ElementalTemplates\Tests\TestOnly\SamplePage;
use InvalidArgumentException;
use ReflectionMethod;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Versioned\Versioned;

/**
 * Template has ElementalAreasExtension, so elemental's Move action (elemental 6.2+) treats it as a
 * possible parent unless its own `allowed_elements` rules every block out. The template editor takes
 * its palette from the template's PageType instead, so it must not be affected.
 */
class TemplateMoveTargetTest extends SapphireTest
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
    ];

    protected function setUp(): void
    {
        parent::setUp();

        // Current elemental only creates a record's areas on the draft stage (6.0.0 does on any stage).
        Versioned::set_stage(Versioned::DRAFT);

        // The type lists depend on canCreate(), and elemental 6.2+ caches them per process.
        $this->logInWithPermission('ADMIN');
        if (method_exists(ElementalAreasExtension::class, 'reset')) {
            ElementalAreasExtension::reset();
        }
        if (class_exists(MoveFormFactory::class)) {
            MoveFormFactory::reset();
        }
    }

    public function testTemplateIsNotAValidMoveParent(): void
    {
        $this->requireMoveSupport();

        $method = new ReflectionMethod(MoveFormFactory::class, 'getValidParentClasses');
        $classes = $method->invoke(MoveFormFactory::create(), ElementContent::create());

        $this->assertContains(SamplePage::class, $classes, 'Control: an elemental page is a valid parent');
        $this->assertNotContains(Template::class, $classes);
    }

    public function testPageBlockCannotBeMovedIntoATemplate(): void
    {
        $this->requireMoveSupport();

        $page = $this->createPage();
        $block = $this->createBlock($page->ElementalArea());
        $templateArea = $this->createTemplate()->Elements();

        // moveTo() throws the same exception type for an unsaved or identical area.
        $this->assertTrue($templateArea->isInDB());
        $this->assertNotEquals($page->ElementalAreaID, $templateArea->ID);

        $thrown = null;
        try {
            $block->moveTo($templateArea);
        } catch (InvalidArgumentException $e) {
            $thrown = $e;
        }

        $this->assertNotNull($thrown, 'moveTo() must reject a template area');
        $this->assertEquals($page->ElementalAreaID, ElementContent::get()->byID($block->ID)->ParentID);
    }

    public function testTemplateBlockCanBeMovedToAPage(): void
    {
        $this->requireMoveSupport();

        $block = $this->createBlock($this->createTemplate()->Elements());
        $page = $this->createPage();

        $block->moveTo($page->ElementalArea());

        $this->assertEquals($page->ElementalAreaID, ElementContent::get()->byID($block->ID)->ParentID);
    }

    public function testTemplateEditorStillOffersThePageTypePalette(): void
    {
        $field = $this->createTemplate()->getCMSFields()->dataFieldByName('Elements');

        $this->assertInstanceOf(ElementalAreaField::class, $field);
        $this->assertNotEmpty($field->getTypes());
        $this->assertEquals(SamplePage::singleton()->getElementalTypes(), $field->getTypes());
    }

    private function requireMoveSupport(): void
    {
        if (!class_exists(MoveFormFactory::class) || !method_exists(BaseElement::class, 'moveTo')) {
            $this->markTestSkipped('The Move block action requires dnadesign/silverstripe-elemental 6.2 or later');
        }
    }

    private function createPage(): SamplePage
    {
        $page = SamplePage::create();
        $page->Title = 'Sample page';
        $page->write();

        return $page;
    }

    private function createTemplate(): Template
    {
        $template = Template::create();
        $template->Title = 'Sample template';
        $template->PageType = SamplePage::class;
        $template->write();

        return $template;
    }

    private function createBlock(ElementalArea $area): ElementContent
    {
        $block = ElementContent::create();
        $block->Title = 'Block';
        $block->ParentID = $area->ID;
        $block->write();

        return $block;
    }
}
