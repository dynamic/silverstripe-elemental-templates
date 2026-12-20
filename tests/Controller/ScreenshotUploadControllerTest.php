<?php

namespace Dynamic\ElementalTemplates\Tests\Controller;

use Dynamic\ElementalTemplates\Controller\ScreenshotUploadController;
use Dynamic\ElementalTemplates\Form\TemplatePickerField;
use Dynamic\ElementalTemplates\Models\Template;
use Psr\Log\LoggerInterface;
use SilverStripe\Assets\AssetControlExtension;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\Image;
use SilverStripe\CMS\Model\RedirectorPage;
use SilverStripe\CMS\Model\SiteTree;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Security\SecurityToken;
use SilverStripe\Versioned\Versioned;

class ScreenshotUploadControllerTest extends FunctionalTest
{
    private const UPLOAD_URL = 'template-screenshot-upload/upload';

    private const TOKEN = 'screenshot-upload-test-token';

    /**
     * @var bool
     */
    protected $usesDatabase = true;

    /**
     * Makes every generated PNG different, as real captures are.
     */
    private int $pngCount = 0;

    protected function setUp(): void
    {
        parent::setUp();

        TestAssetStore::activate('ScreenshotUploadControllerTest');
        // FunctionalTest switches CSRF checks off; this endpoint is tested with them on.
        SecurityToken::enable();
        $this->logInWithPermission('ADMIN');
        $this->session()->set(SecurityToken::inst()->getName(), self::TOKEN);
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();

        parent::tearDown();
    }

    public function testUploadForNeverPublishedTemplateSucceeds()
    {
        $template = $this->makeTemplate();

        $response = $this->upload($template);

        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
        $image = $this->draftLayoutImage($template);
        $this->assertSame([400, 300], [$image->getWidth(), $image->getHeight()]);
        $this->assertStringStartsWith('Uploads/template-screenshots/', $image->getFilename());
        $this->assertFalse($this->existsOnStage(Template::class, $template->ID, Versioned::LIVE));
    }

    public function testSecondUploadRemovesTheFirstImageFromBothStages()
    {
        $template = $this->makeTemplate();
        $first = $this->uploadImageID($template);
        $this->publish($template);
        $this->assertTrue($this->existsOnStage(Image::class, $first, Versioned::LIVE));

        $second = $this->uploadImageID($template);

        $this->assertNotSame($first, $second);
        $this->assertFalse($this->existsOnStage(Image::class, $first, Versioned::DRAFT));
        $this->assertFalse($this->existsOnStage(Image::class, $first, Versioned::LIVE));
        $this->assertTrue($this->existsOnStage(Image::class, $second, Versioned::DRAFT));
    }

    public function testTemplateOwnsItsLayoutImage()
    {
        $this->assertContains('LayoutImage', Config::inst()->get(Template::class, 'owns'));
    }

    public function testScreenshotGoesLiveWithItsTemplate()
    {
        $template = $this->makeTemplate();
        $this->publish($template);

        $imageID = $this->uploadImageID($template);
        $this->assertFalse($this->existsOnStage(Image::class, $imageID, Versioned::LIVE));

        $this->publish($template);
        $this->assertTrue($this->existsOnStage(Image::class, $imageID, Versioned::LIVE));
    }

    public function testImageFromAnotherFolderIsKept()
    {
        // The second folder only shares a name prefix with the screenshot folder.
        foreach (['Uploads/templates', 'Uploads/template-screenshots-archive'] as $folder) {
            $template = $this->makeTemplate();
            $chosen = Image::create();
            $chosen->setFromString($this->png(), $folder . '/chosen.png');
            $chosen->write();
            $template->LayoutImageID = $chosen->ID;
            $template->write();
            $this->publish($template);

            $this->uploadImageID($template);

            $this->assertTrue($this->existsOnStage(Image::class, $chosen->ID, Versioned::DRAFT), $folder);
            $this->assertTrue($this->existsOnStage(Image::class, $chosen->ID, Versioned::LIVE), $folder);
        }
    }

    public function testScreenshotUsedByAnotherDraftTemplateIsKept()
    {
        $template = $this->makeTemplate();
        $shared = $this->uploadImageID($template);
        $other = $this->makeTemplate();
        $other->LayoutImageID = $shared;
        $other->write();

        $this->uploadImageID($template);

        $this->assertTrue($this->existsOnStage(Image::class, $shared, Versioned::DRAFT));
    }

    public function testScreenshotUsedByAnotherLiveTemplateIsKept()
    {
        $template = $this->makeTemplate();
        $shared = $this->uploadImageID($template);
        $other = $this->makeTemplate();
        $other->LayoutImageID = $shared;
        $other->write();
        $this->publish($other);
        // Only the Live version of the other template still uses the image.
        $other->LayoutImageID = 0;
        $other->write();

        $this->uploadImageID($template);

        $this->assertTrue($this->existsOnStage(Image::class, $shared, Versioned::DRAFT));
        $this->assertTrue($this->existsOnStage(Image::class, $shared, Versioned::LIVE));
    }

    public function testScreenshotUsedByAPageIsKept()
    {
        $template = $this->makeTemplate();
        $shared = $this->uploadImageID($template);
        $this->publish($template);
        $page = RedirectorPage::create();
        $page->Title = 'Uses the screenshot';
        $page->RedirectionType = 'File';
        $page->LinkToFileID = $shared;
        $page->write();

        $this->uploadImageID($template);

        $this->assertTrue($this->existsOnStage(Image::class, $shared, Versioned::DRAFT));
        $this->assertTrue($this->existsOnStage(Image::class, $shared, Versioned::LIVE));
    }

    public function testScreenshotStillLinkedByAPublishedPageIsKept()
    {
        // RedirectorPage does not own LinkToFile, so only its Live version refers to the image.
        $template = $this->makeTemplate();
        $shared = $this->uploadImageID($template);
        $this->publish($template);
        $page = RedirectorPage::create();
        $page->Title = 'Published link to the screenshot';
        $page->RedirectionType = 'File';
        $page->LinkToFileID = $shared;
        $page->write();
        $page->publishSingle();
        $page->LinkToFileID = 0;
        $page->write();

        $this->uploadImageID($template);

        $this->assertTrue($this->existsOnStage(Image::class, $shared, Versioned::DRAFT));
        $this->assertTrue($this->existsOnStage(Image::class, $shared, Versioned::LIVE));
    }

    public function testScreenshotLinkedFromHtmlContentIsKept()
    {
        $template = $this->makeTemplate();
        $shared = $this->uploadImageID($template);
        $page = SiteTree::create();
        $page->Title = 'Links the screenshot';
        $page->Content = '<p>[image src="/assets/shared.png" id="' . $shared . '"]</p>';
        $page->write();
        $this->assertSame(1, Image::get()->byID($shared)->BackLinkTrackingCount());

        $this->uploadImageID($template);

        $this->assertTrue($this->existsOnStage(Image::class, $shared, Versioned::DRAFT));
    }

    public function testInvalidImageKeepsThePreviousScreenshot()
    {
        $template = $this->makeTemplate();
        $first = $this->uploadImageID($template);

        $response = $this->upload($template, ['screenshot' => 'data:image/png;base64,bm90IGFuIGltYWdl']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame($first, (int) $this->draftLayoutImage($template)->ID);
    }

    public function testFailedCleanupIsLoggedAndTheUploadStillSucceeds()
    {
        $template = $this->makeTemplate();
        $first = $this->uploadImageID($template);

        $failingExtension = new class extends AssetControlExtension {
            protected function onBeforeArchive(): void
            {
                throw new \Error('Archive failed');
            }
        };
        Injector::inst()->registerService($failingExtension, AssetControlExtension::class);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with($this->stringContains('#' . $first));
        Injector::inst()->registerService($logger, LoggerInterface::class);

        $second = $this->uploadImageID($template);

        $this->assertSame($second, (int) $this->draftLayoutImage($template)->ID);
        $this->assertTrue($this->existsOnStage(Image::class, $first, Versioned::DRAFT));
    }

    public function testLiveTemplateShowsPlaceholderUntilRepublished()
    {
        $template = $this->makeTemplate();
        $this->uploadImageID($template);
        $this->publish($template);
        $this->uploadImageID($template);

        $this->assertStringNotContainsString('<img', $this->renderPicker(Versioned::LIVE));
        $this->assertStringContainsString('template-picker__placeholder', $this->renderPicker(Versioned::LIVE));

        $this->publish($template);
        $this->assertStringContainsString('<img', $this->renderPicker(Versioned::LIVE));
    }

    public function testDraftScreenshotLoadsInThePickerForAnotherEditor()
    {
        $this->uploadImageID($this->makeTemplate());
        $this->logOut();
        $this->session()->clearAll();
        $this->logInWithPermission('CMS_ACCESS_CMSMain');

        $this->assertSame(1, preg_match('/<img src="([^"]+)"/', $this->renderPicker(Versioned::DRAFT), $matches));
        $response = $this->get(ltrim($matches[1], '/'));

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testReadingModeIsRestored()
    {
        // Calls the controller directly: Director restores the reading mode after a test request,
        // which would hide a leak.
        $template = $this->makeTemplate();
        $request = new HTTPRequest('POST', self::UPLOAD_URL, [], $this->uploadVars($template));
        $request->setSession($this->session());
        $controller = ScreenshotUploadController::create();
        $controller->setRequest($request);
        $controller->pushCurrent();

        try {
            Versioned::withVersionedMode(function () use ($controller, $request): void {
                Versioned::set_stage(Versioned::LIVE);
                $before = Versioned::get_reading_mode();

                $response = $controller->upload($request);

                $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());
                $this->assertSame($before, Versioned::get_reading_mode());
            });
        } finally {
            $controller->popCurrent();
        }
    }

    public function testMemberWithOnlyTheTemplateEditPermissionCanReplaceAScreenshot()
    {
        $this->logInWithPermission('ELEMENTAL_TEMPLATE_EDIT');
        $template = $this->makeTemplate();
        $first = $this->uploadImageID($template);

        $this->uploadImageID($template);

        $this->assertFalse($this->existsOnStage(Image::class, $first, Versioned::DRAFT));
    }

    public function testUnknownOrArchivedTemplateIsNotFound()
    {
        $template = $this->makeTemplate();
        $template->doArchive();

        $this->assertSame(404, $this->upload($template)->getStatusCode(), 'Archived');
        $this->assertSame(404, $this->upload($template, ['templateID' => 99999])->getStatusCode(), 'Unknown');
        $this->assertSame(0, Versioned::get_by_stage(Image::class, Versioned::DRAFT)->count());
    }

    public function testUploadIsRefusedWithoutAccess()
    {
        $template = $this->makeTemplate();

        $this->assertSame(403, $this->upload($template, ['SecurityID' => 'wrong'])->getStatusCode(), 'Bad token');
        $this->assertSame(
            405,
            $this->get(self::UPLOAD_URL . '?SecurityID=' . self::TOKEN)->getStatusCode(),
            'GET request'
        );

        $this->logOut();
        $this->assertSame(401, $this->upload($template)->getStatusCode(), 'Anonymous');

        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $this->session()->set(SecurityToken::inst()->getName(), self::TOKEN);
        $this->assertSame(403, $this->upload($template)->getStatusCode(), 'Member who cannot edit templates');

        $this->assertSame(0, (int) $this->draft($template)->LayoutImageID);
    }

    private function makeTemplate(): Template
    {
        $template = Template::create();
        $template->Title = 'Screenshot Template';
        $template->write();

        return $template;
    }

    /**
     * @param array<string, mixed> $overrides
     */
    private function upload(Template $template, array $overrides = []): HTTPResponse
    {
        return $this->post(self::UPLOAD_URL, array_merge($this->uploadVars($template), $overrides));
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadVars(Template $template): array
    {
        return [
            'templateID' => $template->ID,
            'screenshot' => 'data:image/png;base64,' . base64_encode($this->png()),
            'SecurityID' => self::TOKEN,
        ];
    }

    private function uploadImageID(Template $template): int
    {
        $response = $this->upload($template);
        $this->assertSame(200, $response->getStatusCode(), (string) $response->getBody());

        return (int) json_decode((string) $response->getBody(), true)['imageID'];
    }

    private function png(): string
    {
        $image = imagecreatetruecolor(400, 300);
        imagefill($image, 0, 0, ++$this->pngCount);
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function draft(Template $template): Template
    {
        return Versioned::get_by_stage(Template::class, Versioned::DRAFT)->byID($template->ID);
    }

    private function draftLayoutImage(Template $template): Image
    {
        return Versioned::get_by_stage(Image::class, Versioned::DRAFT)->byID($this->draft($template)->LayoutImageID);
    }

    private function publish(Template $template): void
    {
        $this->draft($template)->publishRecursive();
    }

    private function existsOnStage(string $class, int $id, string $stage): bool
    {
        return Versioned::get_by_stage($class, $stage)->filter('ID', $id)->exists();
    }

    private function renderPicker(string $stage): string
    {
        return Versioned::withVersionedMode(function () use ($stage): string {
            Versioned::set_stage($stage);

            return (string) TemplatePickerField::create('ElementalTemplate')->FieldHolder();
        });
    }
}
