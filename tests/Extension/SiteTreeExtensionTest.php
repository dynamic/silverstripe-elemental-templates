<?php

namespace Dynamic\ElementalTemplates\Tests\Extension;

use DNADesign\Elemental\Models\ElementalArea;
use DNADesign\Elemental\Models\ElementContent;
use Dynamic\ElementalTemplates\Extension\SiteTreeExtension;
use Dynamic\ElementalTemplates\Models\Template;
use Dynamic\ElementalTemplates\Service\TemplateApplicator;
use Dynamic\ElementalTemplates\Tests\TestOnly\AltAreaSamplePage;
use Dynamic\ElementalTemplates\Tests\TestOnly\NoAreaPage;
use Dynamic\ElementalTemplates\Tests\TestOnly\NoAreaTemplate;
use Dynamic\ElementalTemplates\Tests\TestOnly\OnlyAltArea;
use Dynamic\ElementalTemplates\Tests\TestOnly\SamplePage;
use Dynamic\ElementalTemplates\Tests\TestOnly\TestTemplate;
use LeKoala\CmsActions\CustomAction;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\Tab;
use SilverStripe\Forms\TabSet;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Control\Session;
use SilverStripe\Security\Member;
use SilverStripe\Versioned\Versioned;

class SiteTreeExtensionTest extends SapphireTest
{
    protected static $fixture_file = 'CMSPageAddControllerExtensionTest.yml';

    /**
     * @var string[]
     */
    protected static $extra_dataobjects = [
        SamplePage::class,
        TestTemplate::class,
        NoAreaTemplate::class,
        AltAreaSamplePage::class,
        OnlyAltArea::class,
        NoAreaPage::class,
    ];

    protected static $required_extensions = [
        SamplePage::class => [
            \DNADesign\Elemental\Extensions\ElementalPageExtension::class,
        ],
        AltAreaSamplePage::class => [
            \DNADesign\Elemental\Extensions\ElementalPageExtension::class,
        ],
        // Not ElementalPageExtension: that would add the 'ElementalArea' relation this fixture is without.
        OnlyAltArea::class => [
            \DNADesign\Elemental\Extensions\ElementalAreasExtension::class,
        ],
    ];

    public function testApplyTemplateThrowsValidationExceptionOnAjax()
    {
        $page = $this->objFromFixture(SamplePage::class, 'testPage');

        $extension = new SiteTreeExtension();
        $extension->setOwner($page);

        // Mock ajax request
        $request = new HTTPRequest('POST', '/');
        $request->addHeader('X-Requested-With', 'XMLHttpRequest');
        $request->setSession(new Session([]));

        $controller = new Controller();
        $controller->setRequest($request);
        $controller->pushCurrent();

        $form = $this->createMock(Form::class);
        $data = ['ApplyTemplateID' => 9999]; // non-existent

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('The selected template could not be found.');

        try {
            $extension->applyTemplate($data, $form);
        } finally {
            $controller->popCurrent();
        }
    }

    public function testApplyTemplateReturnsStringOnAjaxSuccess()
    {
        $this->logInWithPermission('ADMIN');

        $page = $this->objFromFixture(SamplePage::class, 'testPage');
        $template = $this->objFromFixture(TestTemplate::class, 'testTemplate');

        $extension = new SiteTreeExtension();
        $extension->setOwner($page);

        // Mock ajax request
        $request = new HTTPRequest('POST', '/');
        $request->addHeader('X-Requested-With', 'XMLHttpRequest');
        $request->setSession(new Session([]));

        $controller = new Controller();
        $controller->setRequest($request);
        $controller->pushCurrent();

        $form = $this->createMock(Form::class);
        $data = ['ApplyTemplateID' => $template->ID]; // valid existing template

        try {
            $result = $extension->applyTemplate($data, $form);
            $this->assertIsString($result);
            $this->assertNotSame('', trim($result));
        } finally {
            $controller->popCurrent();
        }
    }

    /**
     * Regression test for issue #104: a member who may create templates but may not edit the
     * page must not be able to apply one to it (applying replaces the page's blocks).
     */
    public function testApplyTemplateRefusesWhenMemberCannotEditPage()
    {
        $page = $this->objFromFixture(SamplePage::class, 'testPage');
        $template = $this->objFromFixture(TestTemplate::class, 'testTemplate');

        // Restrict editing of the page to a group the member does not belong to.
        $page->CanEditType = 'OnlyTheseUsers';
        $page->write();
        $page->flushCache();
        $areaID = $page->ElementalAreaID;
        $this->assertGreaterThan(0, $areaID, 'The fixture page should have an elemental area.');
        $before = $this->elementIDs($areaID);
        $this->assertNotEmpty($before);

        // Template-create permission only: no CMS/edit permission on this page.
        $this->logInWithPermission('ELEMENTAL_TEMPLATE_CREATE');
        $this->assertFalse($page->canEdit(), 'Precondition: the member must not be able to edit the page.');

        $extension = new SiteTreeExtension();
        $extension->setOwner($page);

        $request = new HTTPRequest('POST', '/');
        $request->addHeader('X-Requested-With', 'XMLHttpRequest');
        $request->setSession(new Session([]));

        $controller = new Controller();
        $controller->setRequest($request);
        $controller->pushCurrent();

        $form = $this->createMock(Form::class);
        $data = ['ApplyTemplateID' => $template->ID];

        try {
            $threw = null;
            try {
                $extension->applyTemplate($data, $form);
            } catch (ValidationException $e) {
                $threw = $e;
            }
            $this->assertNotNull($threw, 'Applying a template to a page the member cannot edit must be refused.');
            $this->assertStringContainsString('do not have permission', $threw?->getMessage() ?? '');

            // Nothing may be applied: the page's blocks are exactly as they were.
            $this->assertSame($before, $this->elementIDs($areaID), 'No block may be added to the page.');
        } finally {
            $controller->popCurrent();
        }
    }

    /**
     * Regression test for issue #104: CreateTemplate() must not copy blocks out of a page the
     * member cannot view.
     */
    public function testCreateTemplateRefusesWhenMemberCannotViewPage()
    {
        $page = $this->objFromFixture(SamplePage::class, 'testPage');

        // Restrict visibility of the page to a group the member does not belong to.
        $page->CanViewType = 'OnlyTheseUsers';
        $page->write();
        $page->flushCache();

        // Template-create permission only: the member may create templates but cannot see this page.
        $this->logInWithPermission('ELEMENTAL_TEMPLATE_CREATE');
        $this->assertFalse($page->canView(), 'Precondition: the member must not be able to view the page.');

        $before = Template::get()->count();
        $threw = $this->callCreateTemplate($page);

        $this->assertInstanceOf(
            ValidationException::class,
            $threw,
            'CreateTemplate() must refuse with a ValidationException, which cms-actions shows as an error.'
        );
        $this->assertStringContainsString('do not have permission', $threw->getMessage());
        $this->assertSame($before, Template::get()->count(), 'No template may be created from an unseen page.');
    }

    /**
     * The other half of the #104 check: a member who can see the page but may not create
     * templates is refused, and nothing is created.
     */
    public function testCreateTemplateRefusesWhenMemberCannotCreateTemplates()
    {
        $page = $this->objFromFixture(SamplePage::class, 'testPage');

        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $this->assertTrue($page->canView(), 'Precondition: the member must be able to view the page.');
        $this->assertFalse(Template::singleton()->canCreate(), 'Precondition: the member must not create templates.');

        $before = Template::get()->count();
        $threw = $this->callCreateTemplate($page);

        $this->assertInstanceOf(ValidationException::class, $threw);
        $this->assertStringContainsString('do not have permission', $threw->getMessage());
        $this->assertSame($before, Template::get()->count(), 'No template may be created without the permission.');
    }

    /**
     * A non-admin member with both permissions gets a template, so the check is not over-restrictive.
     */
    public function testCreateTemplateSucceedsForMemberWithBothPermissions()
    {
        // The CMS edits in Draft, which is also the only stage where the new template's area is created.
        Versioned::set_stage(Versioned::DRAFT);

        $page = $this->objFromFixture(SamplePage::class, 'testPage');

        $this->logInWithPermission(['CMS_ACCESS_CMSMain', 'ELEMENTAL_TEMPLATE_CREATE']);
        $this->assertTrue($page->canView(), 'Precondition: the member must be able to view the page.');

        $sourceIDs = $page->ElementalArea()->Elements()->column('ID');
        $sourceTitles = $page->ElementalArea()->Elements()->column('Title');
        $this->assertNotEmpty($sourceIDs, 'Precondition: the page must have blocks to copy.');

        $before = Template::get()->count();
        $threw = $this->callCreateTemplate($page);

        $this->assertNull($threw, 'Unexpected refusal: ' . ($threw ? $threw->getMessage() : ''));
        $this->assertSame($before + 1, Template::get()->count(), 'A template should have been created.');

        /** @var Template $template */
        $template = Template::get()->sort('ID', 'DESC')->first();
        $copies = $template->Elements()->Elements();
        $this->assertSame($sourceTitles, $copies->column('Title'), 'The template must hold a copy of every block.');
        $this->assertEmpty(
            array_intersect($sourceIDs, $copies->column('ID')),
            'The template must hold copies, not the page\'s own blocks.'
        );
        $this->assertSame(
            $sourceIDs,
            $page->ElementalArea()->Elements()->column('ID'),
            'The source page must keep its blocks.'
        );
    }

    /**
     * Regression test for issue #111: ElementalAreasExtension only creates a template's
     * elemental area on write while the Draft stage is being read, so any request that is not
     * reading Draft (the default reading mode is Stage.Live) leaves the freshly created
     * Template without an area. CreateTemplate() must create that area itself and copy every
     * block into it, instead of running $elements->add() against null.
     */
    public function testCreateTemplateCopiesBlocksWhenTemplateStartsWithoutAnArea()
    {
        Versioned::set_stage(Versioned::DRAFT);
        $page = $this->objFromFixture(SamplePage::class, 'testPage');
        $this->logInWithPermission('ADMIN');

        $sourceIDs = $page->ElementalArea()->Elements()->column('ID');
        $sourceTitles = $page->ElementalArea()->Elements()->column('Title');
        $this->assertNotEmpty($sourceIDs, 'Precondition: the page must have blocks to copy.');

        // The copy runs on the Live stage (the default reading mode) where elemental skips
        // creating the new template's area on write. Publish the fixture page and its area
        // so the source blocks are readable from there; the elements themselves are not
        // versioned.
        $page->publishRecursive();
        $page->ElementalArea()->publishSingle();
        Versioned::set_stage(Versioned::LIVE);
        $page = SamplePage::get()->byID($page->ID);

        $before = Template::get()->count();
        $threw = $this->callCreateTemplate($page);

        $this->assertNull(
            $threw,
            'CreateTemplate() must not fail when the new template starts without an area: '
            . ($threw ? get_class($threw) . ': ' . $threw->getMessage() : '')
        );
        $this->assertSame($before + 1, Template::get()->count(), 'A template should have been created.');

        /** @var Template $template */
        $template = Template::get()->sort('ID', 'DESC')->first();
        $this->assertTrue(
            $template->Elements()->exists(),
            'The template must have been given an elemental area before its blocks are copied.'
        );

        $copies = $template->Elements()->Elements();
        $this->assertSame($sourceTitles, $copies->column('Title'), 'The template must hold a copy of every block.');
        $this->assertEmpty(
            array_intersect($sourceIDs, $copies->column('ID')),
            'The template must hold copies, not the page\'s own blocks.'
        );
        $this->assertSame(
            $sourceIDs,
            $page->ElementalArea()->Elements()->column('ID'),
            'The source page must keep its blocks.'
        );
    }

    /**
     * A new template that could not be given an elemental area (for example, written outside Draft)
     * used to hit an uncaught Error (a 500) and leave an empty template behind; it is now refused and
     * the template removed. NoAreaTemplate forces the missing area so the test does not depend on
     * which elemental version creates areas in which stage.
     */
    public function testCreateTemplateRefusesAndCleansUpWhenTemplateHasNoArea()
    {
        Versioned::set_stage(Versioned::DRAFT);

        $page = $this->objFromFixture(SamplePage::class, 'testPage');
        $this->logInWithPermission('ADMIN');

        $before = Template::get()->count();
        Injector::nest();
        try {
            Injector::inst()->load([Template::class => ['class' => NoAreaTemplate::class]]);
            $threw = $this->callCreateTemplate($page);
        } finally {
            Injector::unnest();
        }

        $this->assertInstanceOf(ValidationException::class, $threw);
        $this->assertStringContainsString('could not be given an elemental area', $threw->getMessage());
        $this->assertSame($before, Template::get()->count(), 'The empty template must be removed.');
    }

    /**
     * Issue #76: on a page that hides 'ElementalArea' and shows another area, the template must hold
     * the blocks of the area the author sees, and none from the hidden one.
     */
    public function testCreateTemplateCapturesVisibleAreaNotHiddenArea()
    {
        Versioned::set_stage(Versioned::DRAFT);
        $this->logInWithPermission('ADMIN');

        $page = AltAreaSamplePage::create();
        $page->Title = 'Alt Area Page';
        $page->write();
        $this->assertGreaterThan(0, $page->ElementalAreaID, 'Precondition: the hidden area must exist.');
        $this->assertGreaterThan(0, $page->ElementalHomePageID, 'Precondition: the visible area must exist.');
        $this->assertNotSame($page->ElementalAreaID, $page->ElementalHomePageID);

        $this->addBlock($page->ElementalAreaID, 'Hidden block');
        $this->addBlock($page->ElementalHomePageID, 'Visible block one');
        $this->addBlock($page->ElementalHomePageID, 'Visible block two');

        $template = $this->createTemplateFrom($page);

        $this->assertSame(
            ['Visible block one', 'Visible block two'],
            $template->Elements()->Elements()->column('Title'),
            'The template must hold the visible area\'s blocks only.'
        );
        $this->assertSame(AltAreaSamplePage::class, $template->PageType);
        $this->assertSame(
            ['Visible block one', 'Visible block two'],
            $page->ElementalHomePage()->Elements()->column('Title'),
            'The source page must keep its blocks.'
        );
    }

    /**
     * Issue #76: a page whose only area is not named 'ElementalArea' is captured too.
     */
    public function testCreateTemplateCapturesOnlyAreaWithAnotherName()
    {
        Versioned::set_stage(Versioned::DRAFT);
        $this->logInWithPermission('ADMIN');

        $page = OnlyAltArea::create();
        $page->Title = 'Only Alt Area Page';
        $page->write();
        $this->assertFalse($page->hasMethod('ElementalArea'), 'Precondition: there must be no ElementalArea.');
        $this->addBlock($page->ElementalHomePageID, 'Only block');

        $template = $this->createTemplateFrom($page);

        $this->assertSame(['Only block'], $template->Elements()->Elements()->column('Title'));
    }

    /**
     * A page without any elemental area gives an empty template, not an error: the resolver falls
     * back to the name 'ElementalArea', which such a page does not have.
     */
    public function testCreateTemplateFromPageWithoutAreaGivesEmptyTemplate()
    {
        Versioned::set_stage(Versioned::DRAFT);
        $this->logInWithPermission('ADMIN');

        $page = NoAreaPage::create();
        $page->Title = 'No Area Page';
        $page->write();
        $this->assertFalse($page->hasMethod('ElementalArea'), 'Precondition: there must be no ElementalArea.');

        $template = $this->createTemplateFrom($page);

        $this->assertSame(NoAreaPage::class, $template->PageType);
        $this->assertTrue($template->Elements()->exists(), 'The template must still have its own area.');
        $this->assertCount(0, $template->Elements()->Elements());
    }

    /**
     * The area is resolved before the template is written, so a page whose CMS fields cannot be
     * built leaves no empty template behind.
     */
    public function testCreateTemplateLeavesNoTemplateWhenAreaCannotBeResolved()
    {
        Versioned::set_stage(Versioned::DRAFT);
        $page = $this->objFromFixture(SamplePage::class, 'testPage');
        $this->logInWithPermission('ADMIN');

        $failure = new \RuntimeException('CMS fields failed');
        $applicator = $this->createMock(TemplateApplicator::class);
        $applicator->method('resolveAreaRelationName')->willThrowException($failure);

        $before = Template::get()->count();
        Injector::nest();
        try {
            Injector::inst()->registerService($applicator, TemplateApplicator::class);
            $threw = $this->callCreateTemplate($page);
        } finally {
            Injector::unnest();
        }

        $this->assertSame($failure, $threw);
        $this->assertSame($before, Template::get()->count(), 'No template may be left behind.');
    }

    /**
     * The remaining refusal branches also throw, so cms-actions shows them as errors.
     */
    public function testCreateTemplateRefusesInvalidClassAndMissingPage()
    {
        $page = $this->objFromFixture(SamplePage::class, 'testPage');
        $this->logInWithPermission('ADMIN');

        $before = Template::get()->count();

        $threw = $this->callCreateTemplate($page, ['ID' => $page->ID, 'ClassName' => Member::class]);
        $this->assertInstanceOf(ValidationException::class, $threw);
        $this->assertStringContainsString('Invalid page class', $threw->getMessage());

        $threw = $this->callCreateTemplate($page, ['ID' => 999999, 'ClassName' => SamplePage::class]);
        $this->assertInstanceOf(ValidationException::class, $threw);
        $this->assertStringContainsString('Page not found', $threw->getMessage());

        $this->assertSame($before, Template::get()->count(), 'No template may be created.');
    }

    /**
     * Runs CreateTemplate() for a page inside a minimal controller, returning what it threw (or null).
     *
     * @param SiteTree $page
     * @param array|null $data Posted data; defaults to the page's own ID and class.
     * @return \Throwable|null
     */
    protected function callCreateTemplate(SiteTree $page, ?array $data = null): ?\Throwable
    {
        $extension = new SiteTreeExtension();
        $extension->setOwner($page);

        $request = new HTTPRequest('POST', '/');
        $request->setSession(new Session([]));

        $controller = new Controller();
        $controller->setRequest($request);
        $controller->pushCurrent();

        $form = $this->createMock(Form::class);
        $data ??= ['ID' => $page->ID, 'ClassName' => $page->ClassName];

        try {
            $extension->CreateTemplate($data, $form);
        } catch (\Throwable $e) {
            return $e;
        } finally {
            $controller->popCurrent();
        }

        return null;
    }

    /**
     * Runs CreateTemplate() for a page, asserts that it made exactly one template and returns it.
     */
    protected function createTemplateFrom(SiteTree $page): Template
    {
        $before = Template::get()->count();
        $threw = $this->callCreateTemplate($page);

        $this->assertNull($threw, 'Unexpected refusal: ' . ($threw ? $threw->getMessage() : ''));
        $this->assertSame($before + 1, Template::get()->count(), 'A template should have been created.');

        /** @var Template $template */
        $template = Template::get()->sort('ID', 'DESC')->first();

        return $template;
    }

    /**
     * Adds a content block with the given title to an elemental area.
     */
    protected function addBlock(int $areaID, string $title): void
    {
        $block = ElementContent::create();
        $block->Title = $title;
        $block->ParentID = $areaID;
        $block->write();
    }

    /**
     * IDs of the elements currently in an elemental area, in sort order.
     *
     * @param int $areaID
     * @return array<int>
     */
    protected function elementIDs(int $areaID): array
    {
        $area = ElementalArea::get()->byID($areaID);
        if (!$area) {
            return [];
        }
        return $area->Elements()->column('ID');
    }

    /**
     * Regression test for issue #121: the template picker panel must sit above the elemental
     * area in Root.Main, not below it. Elemental inserts its area before the Metadata field,
     * so updateCMSFields() anchors the panel on Metadata too.
     */
    public function testTemplatePickerPanelPrecedesElementalArea()
    {
        $page = $this->objFromFixture(SamplePage::class, 'testPage');
        $this->assertGreaterThan(0, $page->ID, 'Precondition: the fixture page must be saved.');

        $fields = $page->getCMSFields();
        $names = array_map(
            static fn ($field): string => (string) $field->getName(),
            $fields->findOrMakeTab('Root.Main')->Fields()->toArray()
        );

        $index = array_search('ElementalArea', $names, true);
        $this->assertNotFalse(
            $index,
            'Root.Main must contain an ElementalArea field. Order was: ' . json_encode($names)
        );
        $this->assertGreaterThan(0, $index, 'ElementalArea must have a preceding field.');
        $this->assertSame(
            'TemplatePickerPanel',
            $names[$index - 1],
            'The field directly before ElementalArea must be the TemplatePickerPanel. Order was: '
            . json_encode($names)
        );
    }

    public function testApplyTemplateActionRedirectsToCurrentRecord()
    {
        $this->logInWithPermission('ADMIN');

        $page = $this->objFromFixture(SamplePage::class, 'testPage');

        $extension = new SiteTreeExtension();
        $extension->setOwner($page);

        // Build the minimal ActionMenus.MoreOptions structure updateCMSActions() expects.
        // Tab::create() signature is ($name, $title, ...$children) — the Information field
        // must be passed as a child, not as the title.
        $moreOptions = Tab::create('MoreOptions', 'More Options', LiteralField::create('Information', 'info'));
        $actions = FieldList::create(TabSet::create('ActionMenus', $moreOptions));

        $extension->updateCMSActions($actions);

        $applyAction = null;
        foreach ($moreOptions->getChildren() as $field) {
            if ($field instanceof CustomAction && $field->actionName() === 'ApplyTemplate') {
                $applyAction = $field;
                break;
            }
        }

        $this->assertInstanceOf(
            CustomAction::class,
            $applyAction,
            'The ApplyTemplate action should be registered for an elemental page.'
        );
        // Without an explicit redirect URL the post-action reload falls back to the
        // referer and ejects the editor to /admin/pages (issue #63).
        $this->assertSame($page->CMSEditLink(), $applyAction->getRedirectURL());
    }
}
