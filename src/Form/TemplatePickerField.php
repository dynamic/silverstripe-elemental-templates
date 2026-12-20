<?php

namespace Dynamic\ElementalTemplates\Form;

use DNADesign\Elemental\Models\BaseElement;
use Dynamic\ElementalTemplates\Models\Template;
use SilverStripe\Admin\AdminRootController;
use SilverStripe\Control\Controller;
use SilverStripe\Core\ClassInfo;
use SilverStripe\Forms\FormField;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Model\ArrayData;
use SilverStripe\ORM\FieldType\DBHTMLText;

/**
 * A visual template picker field that displays templates as a grid of cards
 * with preview images.
 */
class TemplatePickerField extends FormField
{
    /**
     * @var string
     */
    protected $schemaDataType = FormField::SCHEMA_DATA_TYPE_SINGLESELECT;

    /**
     * @var array
     */
    protected $templates = [];

    /**
     * @var string|null Filter templates by page type
     */
    protected $pageTypeFilter = null;

    /**
     * @var int|null The page ID for apply actions
     */
    protected $pageID = null;

    /**
     * @param string $name Field name
     * @param string|null $title Field title
     * @param string|null $pageTypeFilter Filter templates to specific page type
     */
    public function __construct(string $name, ?string $title = null, ?string $pageTypeFilter = null)
    {
        parent::__construct($name, $title);
        $this->pageTypeFilter = $pageTypeFilter;
    }

    /**
     * Set the page type filter for templates
     *
     * @param string|null $pageType
     * @return $this
     */
    public function setPageTypeFilter(?string $pageType): TemplatePickerField
    {
        $this->pageTypeFilter = $pageType;
        return $this;
    }

    /**
     * Get the page type filter
     *
     * @return string|null
     */
    public function getPageTypeFilter(): ?string
    {
        return $this->pageTypeFilter;
    }

    /**
     * Set the page ID for apply actions
     *
     * @param int|null $pageID
     * @return $this
     */
    public function setPageID(?int $pageID): TemplatePickerField
    {
        $this->pageID = $pageID;
        return $this;
    }

    /**
     * Get the page ID
     *
     * @return int|null
     */
    public function getPageID(): ?int
    {
        return $this->pageID;
    }

    /**
     * @var ArrayList|null Memoised result of getTemplates(); cleared on setValue().
     */
    protected ?ArrayList $templatesCache = null;

    /**
     * Reset the memoised template list when the field value changes, so the
     * IsSelected flags stay in sync with the selection.
     *
     * @param mixed $value
     * @param mixed $data
     * @return $this
     */
    public function setValue($value, $data = null)
    {
        $this->templatesCache = null;
        return parent::setValue($value, $data);
    }

    /**
     * Get templates as an ArrayList for use in templates. Memoised because a
     * single render calls this from getGroupedTemplates() and hasTemplates(),
     * and each pass runs a query plus per-template image scaling.
     *
     * @return ArrayList
     */
    public function getTemplates(): ArrayList
    {
        if ($this->templatesCache !== null) {
            return $this->templatesCache;
        }

        $list = ArrayList::create();
        // Eager load the layout image and count every template's blocks in one query below,
        // so the picker costs a fixed number of queries instead of about three per template.
        $templates = Template::get()->eagerLoad('LayoutImage');

        // Filter by page type if set. A template matches when its PageType is the
        // current class or any ancestor of it (a template tagged "Page" applies to a
        // "BlockPage" too), or when it has no PageType at all (untyped = applies to
        // any page type). Filtering in PHP keeps the NULL/blank handling explicit —
        // a `filter('PageType', ...)` query would silently exclude untyped templates.
        if ($this->pageTypeFilter) {
            $ancestry = array_map('strtolower', array_values(ClassInfo::ancestry($this->pageTypeFilter)));
            $matched = ArrayList::create();
            foreach ($templates as $template) {
                $pageType = $template->PageType;
                $isUniversal = ($pageType === null || $pageType === '');
                if ($isUniversal || in_array(strtolower($pageType), $ancestry, true)) {
                    $matched->push($template);
                }
            }
            $templates = $matched;
        }

        $elementCounts = $this->getElementCounts($templates);

        foreach ($templates as $template) {
            $thumbnail = null;
            $thumbnailUrl = null;

            if ($template->LayoutImage() && $template->LayoutImage()->exists()) {
                // Use ScaleWidth for fixed width but auto height to show full template preview
                $thumbnail = $template->LayoutImage()->ScaleWidth(200);
                $thumbnailUrl = $thumbnail ? $thumbnail->getURL() : null;
            }

            $list->push(ArrayData::create([
                'ID' => $template->ID,
                'Title' => $template->Title,
                'Category' => trim((string) $template->Category),
                'Description' => $template->dbObject('Description'),
                'SearchText' => $this->getSearchText($template),
                'HasThumbnail' => (bool) $thumbnailUrl,
                'ThumbnailURL' => $thumbnailUrl,
                // Draft stage: the picker lists unpublished templates too.
                'PreviewLink' => Controller::join_links($template->getPreviewLink(), '?stage=Stage'),
                'IsSelected' => (int) $this->getValue() === (int) $template->ID,
                'ElementCount' => $elementCounts[(int) $template->ElementsID] ?? 0,
            ]));
        }

        return $this->templatesCache = $list;
    }

    /**
     * Plain text the client-side search matches against: the title and the full description (the
     * card only shows the start of it), one per line so a search cannot match across the two.
     *
     * @param Template $template
     * @return string
     */
    private function getSearchText(Template $template): string
    {
        // RAW() resolves shortcodes, so their source never becomes searchable.
        $field = $template->dbObject('Description');
        $html = $field instanceof DBHTMLText ? (string) $field->RAW() : '';

        // Plain() only separates paragraphs and line breaks, so keep other adjacent blocks apart too.
        $description = preg_replace(
            '#</(?:h[1-6]|li|dt|dd|td|th|div|blockquote|pre|figcaption)>#i',
            '$0 ',
            $html
        );
        $lines = [
            (string) $template->Title,
            DBHTMLText::create()->setValue($description)->Plain(),
        ];

        return trim(implode("\n", array_map(
            static fn (string $line): string => trim(preg_replace('/\s+/u', ' ', $line) ?? $line),
            $lines
        )));
    }

    /**
     * Block counts keyed by ElementalArea ID, for every area the given templates use, read in
     * one query in the current stage.
     *
     * @param iterable<Template> $templates
     * @return array<int, int>
     */
    private function getElementCounts(iterable $templates): array
    {
        $areaIDs = [];
        foreach ($templates as $template) {
            if ($template->ElementsID) {
                $areaIDs[] = (int) $template->ElementsID;
            }
        }

        if (!$areaIDs) {
            return [];
        }

        return array_count_values(
            array_map('intval', BaseElement::get()->filter('ParentID', array_unique($areaIDs))->column('ParentID'))
        );
    }

    /**
     * Templates grouped by Category for rendering, via the shared
     * {@see Template::groupByCategory()} algorithm so grouping matches the
     * page-add dropdown exactly. When no template has a category the single
     * group has a blank Title so the field renders as a flat, heading-less list.
     *
     * @return ArrayList
     */
    public function getGroupedTemplates(): ArrayList
    {
        $grouped = Template::groupByCategory($this->getTemplates());

        $groups = ArrayList::create();
        foreach ($grouped as $category => $templates) {
            $list = ArrayList::create();
            foreach ($templates as $template) {
                $list->push($template);
            }
            $groups->push(ArrayData::create([
                'Title' => $category,
                'Templates' => $list,
            ]));
        }

        return $groups;
    }

    /**
     * Check if there are any templates available
     *
     * @return bool
     */
    public function hasTemplates(): bool
    {
        return $this->getTemplates()->count() > 0;
    }

    /**
     * Get the field type for templates
     *
     * @return string
     */
    public function Type(): string
    {
        return 'templatepicker';
    }

    /**
     * Get field attributes
     *
     * @return array
     */
    public function getAttributes(): array
    {
        $attrs = parent::getAttributes();
        $attrs['data-field-type'] = 'template-picker';
        return $attrs;
    }

    /**
     * Render the field content
     *
     * @param array $properties
     * @return \SilverStripe\ORM\FieldType\DBHTMLText
     */
    public function Field($properties = [])
    {
        $properties = array_merge($properties, [
            'GroupedTemplates' => $this->getGroupedTemplates(),
            'hasTemplates' => $this->hasTemplates(),
            'PageID' => $this->getPageID(),
            'AdminURL' => AdminRootController::admin_url('elemental-templates'),
        ]);

        return $this->customise($properties)->renderWith(
            'Dynamic\\ElementalTemplates\\Form\\TemplatePickerField'
        );
    }
}
