<?php

namespace Dynamic\ElementalTemplates\Controller;

use Dynamic\ElementalTemplates\Models\Template;
use Psr\Log\LoggerInterface;
use SilverStripe\Assets\Folder;
use SilverStripe\Assets\Image;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Member;
use SilverStripe\Security\Security;
use SilverStripe\Security\SecurityToken;
use SilverStripe\Versioned\Versioned;

/**
 * Controller for handling screenshot uploads from the CMS.
 * Receives base64-encoded image data and saves it as the template's draft LayoutImage.
 * The image is published with its template, see Template::$owns.
 */
class ScreenshotUploadController extends Controller
{
    /**
     * Folder that holds captured screenshots. Only images in here are ever cleaned up.
     */
    private const SCREENSHOT_FOLDER = 'Uploads/template-screenshots';

    private static $url_segment = 'template-screenshot-upload';

    private static $url_handlers = [
        'upload' => 'upload',
        '' => 'index',
    ];

    private static $allowed_actions = [
        'upload',
        'index',
    ];

    /**
     * Default action - returns error for direct access.
     *
     * @return HTTPResponse
     */
    public function index(): HTTPResponse
    {
        return $this->jsonResponse(['error' => 'POST to /upload required'], 400);
    }

    /**
     * Handle screenshot upload from CMS.
     * Expects POST with:
     * - templateID: int
     * - screenshot: base64 encoded image data
     * - SecurityID: CSRF token
     *
     * @param HTTPRequest $request
     * @return HTTPResponse
     */
    public function upload(HTTPRequest $request): HTTPResponse
    {
        // Check for logged in user
        $member = Security::getCurrentUser();
        if (!$member) {
            return $this->jsonResponse(['error' => 'Not authenticated'], 401);
        }

        // Verify CSRF token
        if (!SecurityToken::inst()->checkRequest($request)) {
            return $this->jsonResponse(['error' => 'Invalid security token'], 403);
        }

        // Only accept POST
        if (!$request->isPOST()) {
            return $this->jsonResponse(['error' => 'POST required'], 405);
        }

        $templateID = (int) $request->postVar('templateID');
        $screenshotData = $request->postVar('screenshot');

        if (!$templateID || !$screenshotData) {
            return $this->jsonResponse(['error' => 'Missing required parameters'], 400);
        }

        // This is a front-end route, so it reads Live unless told otherwise. Templates are
        // edited on Draft, and one that was never published exists only there.
        return Versioned::withVersionedMode(function () use ($templateID, $screenshotData, $member): HTTPResponse {
            Versioned::set_stage(Versioned::DRAFT);

            return $this->saveUpload($templateID, $screenshotData, $member);
        });
    }

    /**
     * Save the screenshot against the template. Must run in the Draft reading mode.
     *
     * @param int $templateID
     * @param string $screenshotData
     * @param Member $member
     * @return HTTPResponse
     */
    private function saveUpload(int $templateID, string $screenshotData, Member $member): HTTPResponse
    {
        // Find template
        $template = Template::get()->byID($templateID);
        if (!$template) {
            return $this->jsonResponse(['error' => 'Template not found'], 404);
        }

        // Check edit permission
        if (!$template->canEdit($member)) {
            return $this->jsonResponse(['error' => 'Permission denied'], 403);
        }

        try {
            // Decode base64 image
            $imageData = $this->decodeBase64Image($screenshotData);
            if (!$imageData) {
                return $this->jsonResponse(['error' => 'Invalid image data'], 400);
            }

            // Save the image
            $image = $this->saveScreenshot($template, $imageData);

            // Update template's LayoutImage
            $previousImageID = (int) $template->LayoutImageID;
            $template->LayoutImageID = $image->ID;
            $template->write();

            $this->archivePreviousScreenshot($previousImageID, $template);

            return $this->jsonResponse([
                'success' => true,
                'message' => 'Screenshot saved successfully',
                'imageID' => $image->ID,
                'imageURL' => $image->getURL(),
            ]);
        } catch (\Exception $e) {
            return $this->jsonResponse(['error' => 'Failed to save screenshot: ' . $e->getMessage()], 500);
        }
    }

    /**
     * Archive the screenshot that was just replaced, on both stages.
     *
     * Leaves alone any image outside the screenshot folder (an editor chose it), any image
     * another template still uses on Draft or Live, and any image something else uses
     * (see isUsedOutsideTemplates()). This template's own Live version is not checked: it shows
     * no thumbnail until the template is published again.
     *
     * The new screenshot is already saved at this point, so a failure here is logged rather
     * than reported as a failed upload.
     *
     * @param int $imageID
     * @param Template $template
     * @return void
     */
    private function archivePreviousScreenshot(int $imageID, Template $template): void
    {
        if (!$imageID || $imageID === (int) $template->LayoutImageID) {
            return;
        }

        try {
            $image = Image::get()->byID($imageID);
            if (!$image || !str_starts_with((string) $image->getFilename(), self::SCREENSHOT_FOLDER . '/')) {
                return;
            }

            foreach ([Versioned::DRAFT, Versioned::LIVE] as $stage) {
                $usedElsewhere = Versioned::get_by_stage(Template::class, $stage)
                    ->filter('LayoutImageID', $imageID)
                    ->exclude('ID', $template->ID)
                    ->exists();
                if ($usedElsewhere) {
                    return;
                }
            }

            if ($this->isUsedOutsideTemplates($image)) {
                return;
            }

            $image->doArchive();
        } catch (\Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->warning(
                'Could not archive replaced template screenshot #' . $imageID . ': ' . $e->getMessage(),
                ['exception' => $e]
            );
        }
    }

    /**
     * Whether a record other than a template uses the image.
     *
     * Draft: DataObject::findAllRelatedData(), the lookup behind the CMS "Used on" table. It
     * covers has_one and many_many relations to the image and HTML links recorded by file link
     * tracking. That method is marked @internal in the framework, though the CMS relies on it.
     *
     * Live: the records that own the image on Live (RecursivePublishable::findOwners()), and
     * every versioned record whose Live version points at it through a has_one, polymorphic
     * ones included (see isUsedByLiveHasOne()). HTML links that exist only in a published
     * version are not seen: file link tracking is not versioned and follows the draft.
     *
     * Templates are checked by the caller, and the image's own folder and owning member are not uses.
     *
     * @param Image $image
     * @return bool
     */
    private function isUsedOutsideTemplates(Image $image): bool
    {
        foreach ($image->findAllRelatedData() as $record) {
            if ($this->isUse($record, $image)) {
                return true;
            }
        }

        return Versioned::withVersionedMode(function () use ($image): bool {
            Versioned::set_stage(Versioned::LIVE);
            $liveImage = Image::get()->byID($image->ID);
            if (!$liveImage) {
                return false;
            }
            foreach ($liveImage->findOwners() as $record) {
                if ($this->isUse($record, $liveImage)) {
                    return true;
                }
            }

            return $this->isUsedByLiveHasOne($liveImage);
        });
    }

    /**
     * Whether the Live version of a versioned record other than a template points at the image
     * through a has_one. Ownership is not required: a published page can link a file it does not
     * own, after its draft has moved on to another one.
     *
     * @param Image $image
     * @return bool
     */
    private function isUsedByLiveHasOne(Image $image): bool
    {
        $schema = DataObject::getSchema();
        $imageClasses = array_values(ClassInfo::ancestry($image->ClassName));

        foreach (ClassInfo::subclassesFor(DataObject::class, false) as $class) {
            if (is_a($class, Template::class, true) || !$class::has_extension(Versioned::class)) {
                continue;
            }
            if (!$class::singleton()->hasStages()) {
                continue;
            }

            // Relations declared on this class only: a query on it covers its subclasses.
            $hasOnes = (array) Config::inst()->get($class, 'has_one', Config::UNINHERITED);
            foreach (array_keys($hasOnes) as $relation) {
                $component = $schema->hasOneComponent($class, $relation);
                $polymorphic = $component === DataObject::class;
                if (!$polymorphic && !is_a($image, (string) $component)) {
                    continue;
                }
                $table = $schema->tableForField($class, $relation . 'ID');
                if (!$table || !ClassInfo::hasTable($table . '_' . Versioned::LIVE)) {
                    continue;
                }

                $list = Versioned::get_by_stage($class, Versioned::LIVE)->filter($relation . 'ID', $image->ID);
                if ($polymorphic) {
                    $list = $list->filter($relation . 'Class', $imageClasses);
                }
                if ($list->exists()) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param DataObject $record
     * @param Image $image
     * @return bool
     */
    private function isUse(DataObject $record, Image $image): bool
    {
        if ($record instanceof Template) {
            return false;
        }
        if ($record instanceof Folder && (int) $record->ID === (int) $image->ParentID) {
            return false;
        }
        if ($record instanceof Member && (int) $record->ID === (int) $image->OwnerID) {
            return false;
        }

        return true;
    }

    /**
     * Decode base64 image data.
     *
     * @param string $base64Data
     * @return array|null ['mime' => string, 'data' => binary]
     */
    protected function decodeBase64Image(string $base64Data): ?array
    {
        // Remove data URL prefix if present
        if (preg_match('/^data:image\/(\w+);base64,/', $base64Data, $matches)) {
            $declaredExtension = $matches[1];
            $base64Data = substr($base64Data, strpos($base64Data, ',') + 1);
        } else {
            $declaredExtension = 'png';
        }

        $data = base64_decode($base64Data);
        if ($data === false) {
            return null;
        }

        // Validate that the decoded data is actually a valid image
        $imageInfo = @getimagesizefromstring($data);
        if ($imageInfo === false) {
            return null;
        }

        // Map IMAGETYPE constants to extensions
        $typeToExtension = [
            IMAGETYPE_PNG => 'png',
            IMAGETYPE_JPEG => 'jpg',
            IMAGETYPE_GIF => 'gif',
            IMAGETYPE_WEBP => 'webp',
        ];

        $actualExtension = $typeToExtension[$imageInfo[2]] ?? null;
        if (!$actualExtension) {
            return null; // Unsupported image type
        }

        // Normalize declared extension
        $normalizedDeclared = ($declaredExtension === 'jpeg') ? 'jpg' : $declaredExtension;

        // Ensure actual image type matches declared extension
        if ($actualExtension !== $normalizedDeclared) {
            return null;
        }

        $mimeTypes = [
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
        ];

        return [
            'extension' => $actualExtension,
            'mime' => $mimeTypes[$actualExtension] ?? 'image/png',
            'data' => $data,
        ];
    }

    /**
     * Save screenshot as a draft Image asset.
     *
     * @param Template $template
     * @param array $imageData
     * @return Image
     */
    protected function saveScreenshot(Template $template, array $imageData): Image
    {
        // Use uniqid for better filename uniqueness than time()
        $filename = 'template-preview-' . $template->ID . '-' . uniqid() . '.' . $imageData['extension'];

        // Create new image (always create new to avoid issues with existing)
        $image = Image::create();
        $image->setFromString($imageData['data'], self::SCREENSHOT_FOLDER . '/' . $filename);
        $image->write();

        return $image;
    }

    /**
     * Return JSON response.
     *
     * @param array $data
     * @param int $code
     * @return HTTPResponse
     */
    protected function jsonResponse(array $data, int $code = 200): HTTPResponse
    {
        $response = HTTPResponse::create(json_encode($data));
        $response->addHeader('Content-Type', 'application/json');
        $response->setStatusCode($code);
        return $response;
    }
}
