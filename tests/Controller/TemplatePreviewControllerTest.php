<?php

namespace Dynamic\ElementalTemplates\Tests\Controller;

use DNADesign\Elemental\Models\ElementalArea;
use DNADesign\Elemental\Models\ElementContent;
use PHPUnit\Framework\Attributes\DataProvider;
use SilverStripe\Dev\FunctionalTest;
use Dynamic\ElementalTemplates\Form\TemplatePickerField;
use Dynamic\ElementalTemplates\Models\Template;
use Dynamic\ElementalTemplates\Tests\TestOnly\ElementOne;
use Dynamic\ElementalTemplates\Tests\TestOnly\SamplePage;
use Dynamic\ElementalTemplates\Tests\TestOnly\SamplePageTwo;
use Dynamic\ElementalTemplates\Tests\Unmanifested\AbstractSamplePage;

class TemplatePreviewControllerTest extends FunctionalTest
{
    private const DRAFT_BLOCK_TEXT = 'DRAFT-ONLY-BLOCK-TEXT';

    /**
     * @var bool
     */
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        $this->logInWithPermission('ADMIN');
    }

    public function testContentOnlyPreviewRendersForTypedTemplate()
    {
        $template = $this->makeTemplate('Typed Template', \Page::class);
        $response = $this->get('template-preview/' . $template->ID . '?content_only=1');

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testContentOnlyPreviewRendersForUntypedTemplate()
    {
        // A template with no PageType must preview against the base Page rather
        // than 500ing (previously "Invalid Page Type"). Regression guard for the
        // untyped-template support added alongside the Category feature.
        $template = $this->makeTemplate('Untyped Template', null);
        $response = $this->get('template-preview/' . $template->ID . '?content_only=1');

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testTemplatePreviewPageNotFound()
    {
        $response = $this->get('template-preview/99999'); // Non-existent ID

        $this->assertEquals(404, $response->getStatusCode(), 'Non-existent template should return 404.');
    }

    public function testAnonymousVisitorCannotPreview()
    {
        $template = $this->makeTemplate('Private Template', \Page::class);
        $this->logOut();
        $this->autoFollowRedirection = false;

        foreach (['', '?content_only=1'] as $suffix) {
            $response = $this->get('template-preview/' . $template->ID . $suffix);

            $this->assertContains(
                $response->getStatusCode(),
                [302, 403],
                'Anonymous request must be redirected to login or refused, not rendered.'
            );
            $this->assertStringNotContainsString('Private Template', (string) $response->getBody());
        }
    }

    public function testAnonymousProbeDoesNotRevealWhichIdsExist()
    {
        $this->logOut();
        $this->autoFollowRedirection = false;

        $missing = $this->get('template-preview/99999');
        $this->assertContains($missing->getStatusCode(), [302, 403], 'Anonymous 404 would reveal that the ID is unused.');
    }

    public function testMemberWithoutCmsAccessIsRefused()
    {
        $template = $this->makeTemplate('Private Template', \Page::class);
        $this->logOut();
        $this->logInWithPermission('SOME_UNRELATED_PERMISSION');
        $this->autoFollowRedirection = false;

        $response = $this->get('template-preview/' . $template->ID);

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertStringNotContainsString('Private Template', (string) $response->getBody());
    }

    public function testCmsUserPreviewIsNotIndexable()
    {
        $template = $this->makeTemplate('Typed Template', \Page::class);
        $response = $this->get('template-preview/' . $template->ID . '?content_only=1');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringContainsString('noindex', (string) $response->getHeader('X-Robots-Tag'));
    }

    public function testEditorWithPagesSectionAccessCanPreview()
    {
        // Ordinary content editors hold CMS_ACCESS_CMSMain, not the CMS_ACCESS wildcard.
        $template = $this->makeTemplate('Typed Template', \Page::class);
        $this->logOut();
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $response = $this->get('template-preview/' . $template->ID . '?content_only=1');

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function testFullPreviewOfUntypedTemplateRendersOneDocument()
    {
        $template = $this->makeTemplate('Untyped Template', null);

        $this->assertSingleDocumentPreview($template);
    }

    public function testFullPreviewOfPageTemplateRendersOneDocument()
    {
        $template = $this->makeTemplate('Page Template', \Page::class);

        $this->assertSingleDocumentPreview($template);
    }

    public function testFullPreviewOfNamespacedPageTypeWithoutLayoutTemplateDoesNotError()
    {
        // SamplePage has no Layout/SamplePage.ss, so the preview falls back to Page.
        $template = $this->makeTemplate('Sample Template', SamplePage::class);

        $this->assertSingleDocumentPreview($template);
    }

    public function testFullPreviewUsesTheLayoutTemplateOfTheTemplatePageType()
    {
        // SamplePageTwo has its own Layout template in the test theme, which must win
        // over the Page fallback while still rendering inside the one Page wrapper.
        $template = $this->makeTemplate('Typed Layout Template', SamplePageTwo::class);

        $this->useTestTheme(__DIR__, 'previewtest', function () use ($template) {
            $response = $this->get('template-preview/' . $template->ID);
            $body = (string) $response->getBody();

            $this->assertEquals(200, $response->getStatusCode());
            $this->assertSame(1, substr_count($body, '<html'), 'Preview must be a single HTML document.');
            $this->assertSame(1, substr_count($body, 'SITE-HEADER'), 'Header must not be doubled.');
            $this->assertSame(1, substr_count($body, 'TYPED-LAYOUT'), 'The type-specific layout must render.');
            $this->assertSame(0, substr_count($body, 'main-element-area'), 'The Page layout must not render.');
        });
    }

    public function testFullPreviewExposesThePageVariableToThePageTemplate()
    {
        // Content-only mode passes $Page, so a site's Page.ss can use it in the full preview too.
        $template = $this->makeTemplate('Page Variable Template', SamplePage::class);

        $this->useTestTheme(__DIR__, 'previewtest', function () use ($template) {
            $response = $this->get('template-preview/' . $template->ID);

            $this->assertEquals(200, $response->getStatusCode());
            $this->assertStringContainsString(
                '<div class="page-variable">Page Variable Template</div>',
                (string) $response->getBody()
            );
        });
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideUnusablePageTypes(): array
    {
        return [
            // Has its own template in the test theme, which must not become the preview wrapper.
            'DataObject that is not a page' => [ElementOne::class],
            // Has no create() method at all.
            'class outside the ORM' => [\stdClass::class],
            'class that no longer exists' => ['Dynamic\\ElementalTemplates\\Tests\\RemovedPage'],
            // A SiteTree, but create() cannot instantiate it.
            'abstract page class' => [AbstractSamplePage::class],
        ];
    }

    #[DataProvider('provideUnusablePageTypes')]
    public function testFullPreviewFallsBackToPageForAnUnusablePageType(string $pageType)
    {
        $template = $this->makeTemplate('Fallback Template', $pageType);

        $body = $this->assertSingleDocumentPreview($template);

        $this->assertStringNotContainsString('WRONG-TEMPLATE', $body);
    }

    #[DataProvider('provideUnusablePageTypes')]
    public function testContentOnlyPreviewFallsBackToPageForAnUnusablePageType(string $pageType)
    {
        $template = $this->makeTemplate('Fallback Template', $pageType);
        $response = $this->get('template-preview/' . $template->ID . '?content_only=1');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringContainsString('Fallback Template - Preview', (string) $response->getBody());
    }

    public function testCmsEditorPreviewsAnUnpublishedTemplateInTheDraftStage()
    {
        $template = $this->makeDraftTemplate();
        $this->logOut();
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $response = $this->get('template-preview/' . $template->ID . '?content_only=1&stage=Stage');

        $this->assertEquals(200, $response->getStatusCode());
        $this->assertStringContainsString(self::DRAFT_BLOCK_TEXT, (string) $response->getBody());
    }

    public function testUnpublishedTemplateIsNotFoundWithoutTheDraftStage()
    {
        $template = $this->makeDraftTemplate();
        $this->logOut();
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $response = $this->get('template-preview/' . $template->ID . '?content_only=1');

        $this->assertEquals(404, $response->getStatusCode());
    }

    public function testAnonymousVisitorCannotPreviewTheDraftStage()
    {
        $template = $this->makeDraftTemplate();
        $this->logOut();
        $this->autoFollowRedirection = false;

        $response = $this->get('template-preview/' . $template->ID . '?content_only=1&stage=Stage');

        // Versioned refuses the draft stage to a visitor by redirecting to the login form.
        $this->assertEquals(302, $response->getStatusCode());
        $this->assertStringContainsString('Security/login', (string) $response->getHeader('Location'));
        $this->assertStringNotContainsString(self::DRAFT_BLOCK_TEXT, (string) $response->getBody());
    }

    public function testTemplateOnlyEditorIsRefusedTheDraftStageOfAPublishedTemplate()
    {
        // Documented: previewing from the CMS needs a draft-viewing permission, which the
        // Elemental Templates section alone does not grant (Versioned.non_live_permissions).
        $template = $this->makeTemplate('Published Template', \Page::class);
        $this->logOut();
        $this->logInWithPermission(['CMS_ACCESS_TemplateAdmin', 'ELEMENTAL_TEMPLATE_EDIT']);
        $this->autoFollowRedirection = false;

        $response = $this->get('template-preview/' . $template->ID . '?content_only=1&stage=Stage');

        $this->assertEquals(403, $response->getStatusCode());
        $this->assertStringNotContainsString('Published Template', (string) $response->getBody());
    }

    public function testPreviewActionReadsTheDraftStage()
    {
        $template = $this->makeDraftTemplate();

        $preview = $template->getCMSActions()->fieldByName('action_doCustomAction[PreviewTemplate]');

        $this->assertNotNull($preview);
        $this->assertSame(
            "window.open('" . $template->getPreviewLink() . "?stage=Stage', '_blank')",
            $preview->getAttribute('onclick')
        );
    }

    public function testCaptureButtonReadsTheDraftStage()
    {
        $template = $this->makeDraftTemplate();

        $capture = $template->getCMSActions()->fieldByName('action_doCustomAction[CaptureScreenshot]');

        $this->assertNotNull($capture);
        $this->assertSame(
            $template->getPreviewLink() . '?content_only=1&stage=Stage',
            $capture->getAttribute('data-preview-url')
        );
    }

    public function testPickerCardPreviewLinkReadsTheDraftStage()
    {
        $template = $this->makeDraftTemplate();

        $card = TemplatePickerField::create('ApplyTemplateID', 'Select template')
            ->getTemplates()
            ->find('ID', $template->ID);

        $this->assertNotNull($card);
        $this->assertSame($template->getPreviewLink() . '?stage=Stage', $card->PreviewLink);
    }

    public function testEmittedPreviewLinksStayStageless()
    {
        $template = $this->makeDraftTemplate();
        $base = 'http://localhost/template-preview/' . $template->ID;

        $this->assertSame($base, $template->getPreviewLink());
        $this->assertSame($base, $template->Link());
        $this->assertSame($base . '?content_only=1', $template->getContentOnlyPreviewLink());
    }

    /**
     * The full preview must render the site's Page template once, with the layout
     * inside it, not a whole document nested inside a second Page template.
     */
    private function assertSingleDocumentPreview(Template $template): string
    {
        $body = '';

        $this->useTestTheme(__DIR__, 'previewtest', function () use ($template, &$body) {
            $response = $this->get('template-preview/' . $template->ID);
            $body = (string) $response->getBody();

            $this->assertEquals(200, $response->getStatusCode());
            $this->assertSame(1, substr_count($body, '<html'), 'Preview must be a single HTML document.');
            $this->assertSame(1, substr_count($body, 'SITE-HEADER'), 'Header must not be doubled.');
            $this->assertSame(1, substr_count($body, 'main-element-area'), 'Layout must render once.');
        });

        return $body;
    }

    private function makeTemplate(string $title, ?string $pageType): Template
    {
        $template = Template::create();
        $template->Title = $title;
        $template->PageType = $pageType;
        $template->write();
        // Template is Versioned; a plain front-end GET reads the Live stage, so
        // publish it or the controller's byID() lookup 404s.
        $template->publishSingle();

        return $template;
    }

    /**
     * A template written but never published, holding one draft block with known text.
     */
    private function makeDraftTemplate(): Template
    {
        $area = ElementalArea::create();
        $area->write();

        $template = Template::create();
        $template->Title = 'Draft Template';
        $template->PageType = \Page::class;
        $template->ElementsID = $area->ID;
        $template->write();

        $block = ElementContent::create();
        $block->Title = 'Draft block';
        $block->HTML = '<p>' . self::DRAFT_BLOCK_TEXT . '</p>';
        $block->ParentID = $area->ID;
        $block->write();

        return $template;
    }
}
