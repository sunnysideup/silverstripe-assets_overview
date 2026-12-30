<?php

namespace Sunnysideup\AssetsOverview\Reports;

use SilverStripe\Model\List\SS_List;
use SilverStripe\Model\ArrayData;
use Override;
use RuntimeException;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\OptionsetField;
use SilverStripe\ORM\DataList;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DataQuery;
use SilverStripe\Reports\Report;
use SilverStripe\SiteConfig\SiteConfig;
use Sunnysideup\AssetsOverview\Admin\AssetsOverviewAdmin;
use Sunnysideup\AssetsOverview\Api\ImageFieldFinder;

/**
 * Base "abstract" class creating reports on your data.
 *
 * Creating reports
 * ================
 *
 * Creating a new report is a matter overloading a few key methods
 *
 *  {@link title()}: Return the title - i18n is your responsibility
 *  {@link description()}: Return the description - i18n is your responsibility
 *  {@link sourceQuery()}: Return a SS_List of the search results
 *  {@link columns()}: Return information about the columns in this report.
 *  {@link parameterFields()}: Return a FieldList of the fields that can be used to filter this
 *  report.
 *
 * If you wish to modify the report in more extreme ways, you could overload these methods instead.
 *
 * {@link getReportField()}: Return a FormField in the place where your report's TableListField
 * usually appears.
 * {@link getCMSFields()}: Return the FieldList representing the complete right-hand area of the
 * report, including the title, description, parameter fields, and results.
 *
 * Showing reports to the user
 * ===========================
 *
 * Right now, all subclasses of SS_Report will be shown in the ReportAdmin. In SS3 there is only
 * one place where reports can go, so this class is greatly simplifed from its version in SS2.
 *
 * @method DataList|SS_List sourceRecords($params = [], $sort = null, $limit = null) List of records to show for this report
 */
class ImagesPerFieldReport extends Report
{
    /**
     * This is the title of the report,
     * used by the ReportAdmin templates.
     *
     * @var string
     */
    protected $title = 'Images per field';

    /**
     * This is a description about what this
     * report does. Used by the ReportAdmin
     * templates.
     *
     * @var string
     */
    protected $description = 'Choose an image field and see what images have been added';

    /**
     * The class of object being managed by this report.
     * Set by overriding in your subclass.
     */
    protected $dataClass = DataObject::class;

    /**
     * A field that specifies the sort order of this report.
     *
     * @var int
     */
    protected $sort = 999;

    protected $classNameUsed = '';

    protected $fieldUsed = '';

    protected $typeUsed = '';

    #[Override]
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();
        $fields->renameField('updatereport', 'Show Images');

        return $fields;
    }

    public function sourceRecords($params = [], $sort = null, $limit = null)
    {
        $classNameFieldComboString = (string) ($params['ClassNameFieldCombo'] ?? '');
        $situation = (string) ($params['Situation'] ?? '');
        // only a choice the dropdown offers (class, relation, type). The relation name is called as a
        // method below, so anything else from the address must never get that far.
        if (! array_key_exists($classNameFieldComboString, $this->getClassNameFieldCombos())) {
            $classNameFieldComboString = ',,';
        }

        [$classNameUsed, $fieldUsed, $typeUsed] = explode(',', $classNameFieldComboString);

        if ($classNameUsed && $fieldUsed && class_exists($classNameUsed)) {
            $this->classNameUsed = $classNameUsed;
            $this->fieldUsed = $fieldUsed;
            $this->typeUsed = $typeUsed;
            $isSingularRel = 'has_one' === $typeUsed || 'belongs_to' === $typeUsed;
            // create list
            $list = $classNameUsed::get();
            if ($situation) {
                if ('WithImage' === $situation) {
                    $filterMethod = 'exclude';
                    $existsValue = true;
                } else {
                    $existsValue = false;
                    $filterMethod = 'filter';
                }

                if ($isSingularRel) {
                    $field = $fieldUsed . 'ID';
                    $list = $list->{$filterMethod}([$field => 0]);
                } else {
                    $list = $list->filterByCallBack(
                        fn($item) => (bool) $item->{$fieldUsed}()->exists() === $existsValue
                    );
                }
            }

            return $list;
        }

        return SiteConfig::get()->filter(['ID' => 0]);
    }

    /**
     * Return the {@link DataQuery} that provides your report data.
     *
     * @param array $params
     *
     * @return DataQuery
     */
    #[Override]
    public function sourceQuery($params)
    {
        if (! $this->hasMethod('sourceRecords')) {
            throw new RuntimeException(
                'Please override sourceQuery()/sourceRecords() and columns() or, if necessary, override getReportField()'
            );
        }

        return $this->sourceRecords($params)->dataQuery();
    }

    /**
     * Return a SS_List records for this report.
     *
     * @param array $params
     *
     * @return SS_List
     */
    #[Override]
    public function records($params)
    {
        if ($this->hasMethod('sourceRecords')) {
            return $this->sourceRecords($params);
        }

        $query = $this->sourceQuery($params);
        $results = ArrayList::create();
        foreach ($query->execute() as $data) {
            $class = $this->dataClass();
            $result = Injector::inst()->create($class, $data);
            $results->push($result);
        }

        return $results;
    }

    #[Override]
    public function columns()
    {
        return [
            'Title' => ['title' => 'Title', 'link' => 'CMSEditLink'],
            $this->fieldUsed . '.Link' => ['title' => 'Link', 'link' => $this->fieldUsed . '.URL'],
            $this->fieldUsed . '.CMSThumbnail' => 'Image',
        ];
    }

    /**
     * Return the data class for this report.
     */
    #[Override]
    public function dataClass()
    {
        return $this->dataClass;
    }

    /**
     * counts the number of objects returned.
     *
     * @param array      $params - any parameters for the sourceRecords
     * @param null|mixed $limit
     *
     * @return int
     */
    #[Override]
    public function getCount($params = [], $limit = null)
    {
        return count($this->getClassNameFieldCombos());
    }

    /////////////////////// UI METHODS ///////////////////////

    /**
     * Return the name of this report, which is used by the templates to render the name of the report in the report
     * tree, the left hand pane inside ReportAdmin.
     *
     * @return string
     */
    #[Override]
    public function TreeTitle()
    {
        return $this->title();
    }

    /**
     * Return additional breadcrumbs for this report. Useful when this report is a child of another.
     *
     * @return ArrayData[]
     */
    #[Override]
    public function getBreadcrumbs()
    {
        return [];
    }

    /**
     * Get source params for the report to filter by.
     *
     * @return array
     */
    #[Override]
    protected function getSourceParams()
    {
        $params = [];
        if (Injector::inst()->has(HTTPRequest::class)) {
            /** @var HTTPRequest $request */
            $request = Injector::inst()->get(HTTPRequest::class);
            $params = $request->param('filters') ?: $request->requestVar('filters') ?: [];
        }

        $this->extend('updateSourceParams', $params);

        return $params;
    }

    protected function parameterFields()
    {
        $params = FieldList::create();

        $params->push(
            DropdownField::create(
                'ClassNameFieldCombo',
                'Classname and Field',
                $this->getClassNameFieldCombos()
            )->setEmptyString('--- select record list and image field ---')
        );
        $params->push(
            OptionsetField::create(
                'Situation',
                'Situation',
                [
                    'WithImage' => 'With Image(s)',
                    'Without' => 'Without Image(s)',
                ]
            )->setEmptyString('(Any)')
        );

        return $params;
    }

    protected function getClassNameFieldCombos(): array
    {
        return new ImageFieldFinder()->Fields();
    }

    #[Override]
    public function canView($member = null)
    {
        return AssetsOverviewAdmin::isAllowed($member);
    }
}
