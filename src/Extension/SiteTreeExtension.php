<?php

namespace Dynamic\ElementalTemplates\Extension;

use DNADesign\Elemental\Extensions\ElementalAreasExtension;
use DNADesign\Elemental\Models\ElementalArea;
use Dynamic\ElementalTemplates\Form\TemplatePickerField;
use Dynamic\ElementalTemplates\Models\Template;
use Dynamic\ElementalTemplates\Service\TemplateApplicator;
use LeKoala\CmsActions\CustomAction;
use Psr\Log\LoggerInterface;
use SilverStripe\Control\Controller;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\Form;
use SilverStripe\Forms\ToggleCompositeField;
use SilverStripe\ORM\DataObject;
use SilverStripe\Core\Validation\ValidationException;

/**
 * Class \Dynamic\ElementalTemplates\Extension\SiteTreeExtension
 *
 * @property \SilverStripe\CMS\Model\SiteTree|\Dynamic\ElementalTemplates\Extension\SiteTreeExtension $owner
 */
class SiteTreeExtension extends Extension
{
    private static $allowed_actions = [
        'applyTemplate'
    ];

    /**
     * Update CMS fields to add a visual template picker in the Content tab.
     *
     * @param FieldList $fields
     */
    public function updateCMSFields(FieldList $fields): void
    {
        // Only show template picker for saved pages that support elemental areas
        if (!$this->owner->ID) {
            return;
        }

        $hasElementalArea = Template::getDecoratedBy(ElementalAreasExtension::class, DataObject::class);
        if (!array_key_exists($this->owner->ClassName, $hasElementalArea)) {
            return;
        }

        // Create the visual template picker field
        $templatePicker = TemplatePickerField::create(
            'ApplyTemplateID',
            _t(__CLASS__ . '.SelectTemplate', 'Select template'),
            $this->owner->ClassName
        )
            ->setPageID($this->owner->ID)
            ->addExtraClass('stacked');

        // Wrap in a collapsible toggle field for cleaner UI
        $templatePanel = ToggleCompositeField::create(
            'TemplatePickerPanel',
            _t(__CLASS__ . '.ApplyTemplate', 'Apply Template to Page'),
            [$templatePicker]
        )
            ->setHeadingLevel(4)
            ->addExtraClass('template-picker-panel');

        // This extension is applied to SiteTree, so it normally runs before
        // ElementalPageExtension on the page class: no ElementalArea field exists here yet,
        // and elemental inserts its area directly before the Metadata field. Anchoring the
        // panel on Metadata therefore places it above the area (issue #121); where the
        // consuming site removes Metadata, the panel is simply appended to Root.Main. The
        // ElementalArea anchor is kept first for the unusual setup that applies
        // ElementalPageExtension to SiteTree itself with its config loading before this
        // module's, in which case the area already exists here.
        if ($fields->dataFieldByName('ElementalArea')) {
            $fields->insertBefore('ElementalArea', $templatePanel);
        } elseif ($fields->fieldByName('Root.Main.Metadata')) {
            $fields->addFieldToTab('Root.Main', $templatePanel, 'Metadata');
        } else {
            $fields->addFieldToTab('Root.Main', $templatePanel);
        }
    }

    /**
     * Update CMS actions using lekoala/silverstripe-cms-actions.
     *
     * This registers:
     *  - "Create Blocks Template" action for creating a new template, and
     *  - "Apply Blocks Template" action for applying an existing one.
     *
     * @param FieldList $actions
     * @return void
     * @throws \ReflectionException
     */
    public function updateCMSActions(FieldList $actions): void
    {
        $canCreate = Template::singleton()->canCreate();
        $hasElementalArea = Template::getDecoratedBy(ElementalAreasExtension::class, DataObject::class);

        // Only add actions if the current page supports elemental areas
        if ($canCreate && array_key_exists($this->getOwner()->ClassName, $hasElementalArea)) {
            $moreOptions = $actions->fieldByName('ActionMenus.MoreOptions');

            if (!$moreOptions) {
                return;
            }

            // "Create Blocks Template" action - creates a template from current page's blocks
            $moreOptions->insertAfter(
                'Information',
                CustomAction::create('CreateTemplate', 'Create Blocks Template')
                    ->setUseButtonTag(true)
                    ->setAttribute('data-url', $this->owner->Link('CreateTemplate'))
            );

            // "Apply Blocks Template" action - triggered by template picker's Apply button
            // Hidden from dropdown via CSS, but needed for JS form submission handling
            if ($this->getOwner()->ID) {
                $moreOptions->insertAfter(
                    'CreateTemplate',
                    $ap = CustomAction::create('ApplyTemplate', 'Apply Blocks Template')
                );
                $ap->setShouldRefresh(true);
                // Pin the post-action reload to this record. Without an explicit URL,
                // cms-actions' addXReload() falls back to the request referer, which
                // resolves to the bare "admin/pages/edit/" (no record ID) and ejects the
                // editor to the pages list. CMSEditLink() keeps the user on the page,
                // refreshing in place to show the applied blocks.
                $ap->setRedirectURL($this->owner->CMSEditLink());
            }
        }
    }

    /**
     * Handler to apply the selected template to this page.
     *
     * Logs key checkpoints for troubleshooting.
     *
     * @param array $data Form data, expecting an 'ApplyTemplateID' field.
     * @param Form $form
     * @return string|\SilverStripe\Control\HTTPResponse
     * @throws \SilverStripe\Core\Validation\ValidationException
     * @throws \Exception
     */
    public function applyTemplate($data, Form $form)
    {
        $this->logAction("applyTemplate triggered", "debug");

        $isAjax = (bool)(Controller::curr()?->getRequest()?->isAjax());

        $templateID = $data['ApplyTemplateID'] ?? null;
        if (!$templateID) {
            $message = 'Please select a template before applying.';
            $this->logAction("No template ID provided in the form data.", "warning");
            if ($isAjax) {
                throw ValidationException::create($message);
            }
            $form->sessionMessage($message, 'warning');
            return Controller::curr()->redirectBack();
        }

        // Ensure the template is retrieved before passing it to the service
        $template = Template::get()->byID($templateID);
        if (!$template) {
            $message = 'The selected template could not be found.';
            $this->logAction("No template found with ID: " . $templateID, "error");
            if ($isAjax) {
                throw ValidationException::create($message);
            }
            $form->sessionMessage($message, 'bad');
            return Controller::curr()->redirectBack();
        }

        // Applying a template replaces the page's blocks, so the member must be allowed to
        // edit this page. Template::canCreate() (checked when the action is rendered) only
        // says they may work with templates at all, not with this particular page.
        if (!$this->owner->canEdit()) {
            $message = 'You do not have permission to edit this page.';
            $this->logAction(
                "applyTemplate denied for a member without edit permission on page ID: " . $this->owner->ID,
                "warning"
            );
            if ($isAjax) {
                throw ValidationException::create($message);
            }
            $form->sessionMessage($message, 'bad');
            return Controller::curr()->redirectBack();
        }

        /** @var TemplateApplicator $applicator */
        $applicator = Injector::inst()->get(TemplateApplicator::class);
        $result = $applicator->applyTemplateToRecord($this->owner, $template);

        if (!$result['success']) {
            $this->logAction($result['message'], "error");
            if ($isAjax) {
                throw ValidationException::create($result['message']);
            }
            $form->sessionMessage($result['message'], 'bad');
            return Controller::curr()->redirectBack();
        }

        if ($isAjax) {
            return $result['message'];
        }

        $form->sessionMessage($result['message'], 'good');
        return Controller::curr()->redirectBack();
    }

    /**
     * Create a template from the current page.
     *
     * Requires that the member may create templates at all and may view the source page:
     * the new template carries a copy of that page's blocks.
     *
     * Failures throw instead of returning: cms-actions reports an action that returns nothing as
     * "Action ... was done" with a success status, and turns an exception into an error message.
     *
     * @param array $data
     * @param Form $form
     * @return void
     * @throws \SilverStripe\Core\Validation\ValidationException
     */
    public function CreateTemplate($data, $form): void
    {
        $pageID = $data['ID'];
        $className = $data['ClassName'];

        // Ensure the class exists and is a valid subclass of SiteTree
        if (!class_exists($className) || !is_subclass_of($className, \SilverStripe\CMS\Model\SiteTree::class)) {
            $this->logAction("Invalid page class: {$className}", "error");
            throw ValidationException::create('Invalid page class.');
        }

        // Retrieve the page by ID
        if ($page = $className::get()->byID($pageID)) {
            // Creating a template copies the source page's blocks, so the member needs both
            // the template-create permission and access to the page being copied.
            if (!Template::singleton()->canCreate() || !$page->canView()) {
                $this->logAction(
                    "CreateTemplate denied for a member without template-create permission "
                    . "or view permission on page ID: {$pageID}",
                    "warning"
                );
                throw ValidationException::create('You do not have permission to create a template from this page.');
            }

            // Copy from the first area shown in the CMS, which is not always 'ElementalArea' (issue
            // #76). If the page has areas but shows none, the resolver falls back to the first one
            // declared. If it has none at all, the resolver returns a name the page does not have
            // and the template is left empty. The resolver calls getCMSFields(), so calling it from
            // updateCMSFields() would recurse. It runs before the template is written, so a failure
            // in getCMSFields() leaves no empty template behind.
            /** @var TemplateApplicator $applicator */
            $applicator = Injector::inst()->get(TemplateApplicator::class);
            $relationName = $applicator->resolveAreaRelationName($page);
            $sourceArea = $page->hasMethod($relationName) ? $page->$relationName() : null;
            $this->logAction(
                $sourceArea
                    ? "CreateTemplate copies area '{$relationName}' of page ID: {$pageID}"
                    : "CreateTemplate found no elemental area on page ID: {$pageID}",
                "debug"
            );

            $template = Template::create();
            $template->Title = 'Template from ' . $page->Title;
            $template->PageType = $page->ClassName;
            $template->write();

            // Give the template an elemental area before any block is copied into it.
            // ElementalAreasExtension::ensureElementalAreasExist() only creates the area on
            // write while the Draft stage is being read, so a request that is not reading
            // Draft (e.g. the default Stage.Live reading mode) leaves the freshly created
            // template without one, and $elements->add() below would run against null (issue
            // #111). Create the area here, the same way the extension does, so every copied
            // block has somewhere to land.
            if (!$template->Elements()->exists()) {
                $newArea = ElementalArea::create();
                $newArea->OwnerClassName = $template->ClassName;
                $newArea->write();
                $template->ElementsID = $newArea->ID;
                $template->write();
            }

            // Initialize elements variable
            $elements = null;

            // Ensure template has elemental area before accessing elements
            if ($template->Elements() && $template->Elements()->exists()) {
                $elements = $template->Elements()->Elements();
            }

            // Duplicate elements from the area resolved above
            if ($sourceArea && $sourceArea->exists()) {
                // Safety net for a template whose area still cannot be resolved after the
                // explicit creation above (e.g. a subclass that overrides Elements()).
                // Without an area there is nowhere to copy the blocks to, and
                // $elements->add() would be an uncaught Error (a 500, since cms-actions only
                // catches Exception), so remove the empty template and refuse.
                if ($elements === null) {
                    $this->logAction(
                        "CreateTemplate could not create an elemental area for template ID: {$template->ID}",
                        "error"
                    );
                    // Template is Versioned: archive removes it from every stage, not just the current one.
                    $template->doArchive();
                    throw ValidationException::create('The template could not be given an elemental area.');
                }
                foreach ($sourceArea->Elements() as $element) {
                    $newElement = $element->duplicate();
                    $newElement->write();
                    $elements->add($newElement);
                }
            }

            $template->write();

            // Redirect to the newly created template's CMS edit link
            Controller::curr()->redirect($template->CMSEditLink());
        } else {
            $this->logAction("Page not found with ID: {$pageID}", "error");
            throw ValidationException::create('Page not found.');
        }
    }

    /**
     * Logs messages using SilverStripe's logging system.
     *
     * @param string $message The log message
     * @param string $level (default: 'info') The log level (info, debug, warning, error)
     */
    protected function logAction(string $message, string $level = 'info'): void
    {
        /** @var LoggerInterface $logger */
        $logger = Injector::inst()->get(LoggerInterface::class);
        switch ($level) {
            case 'error':
                $logger->error($message);
                break;
            case 'warning':
                $logger->warning($message);
                break;
            case 'debug':
                $logger->debug($message);
                break;
            default:
                $logger->info($message);
                break;
        }
    }
}
