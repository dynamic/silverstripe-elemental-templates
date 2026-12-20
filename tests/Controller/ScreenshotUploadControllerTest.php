<?php

namespace Dynamic\ElementalTemplates\Tests\Controller;

use Dynamic\ElementalTemplates\Form\TemplatePickerField;
use Dynamic\ElementalTemplates\Models\Template;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\Image;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Config\Config;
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

    public function testInvalidImageKeepsThePreviousScreenshot()
    {
        $template = $this->makeTemplate();
        $first = $this->uploadImageID($template);

        $response = $this->upload($template, ['screenshot' => 'data:image/png;base64,bm90IGFuIGltYWdl']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame($first, (int) $this->draftLayoutImage($template)->ID);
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
        $template = $this->makeTemplate();
        $before = Versioned::get_reading_mode();

        $this->upload($template);
        $this->assertSame($before, Versioned::get_reading_mode());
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
        return $this->post(self::UPLOAD_URL, array_merge([
            'templateID' => $template->ID,
            'screenshot' => 'data:image/png;base64,' . base64_encode($this->png()),
            'SecurityID' => self::TOKEN,
        ], $overrides));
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
