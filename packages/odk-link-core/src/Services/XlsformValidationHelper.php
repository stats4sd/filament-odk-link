<?php

namespace Stats4sd\OdkLink\Core\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Stats4sd\OdkLink\Core\Imports\XlsformTemplate\XlsformTemplateValidator;

/**
 * This helper class aims to centralise business logic to validate the uploaded xlsform template excel file before sending it to test on ODK central.
 * It checks for ODK variables with type "or_other". C3 replaces it with the import validation.
 */
class XlsformValidationHelper
{
    /**
     * A validation to check if the uploaded xlsform template survey excel sheet contains any ODK variable with type "or_other".
     *
     * ODK central does not recommend to use "or_other" as it does not support multiple languages.
     * It is advised to manually add an "Other" option to choices list. Then use a follow-up text question that is only relevant if "Other" is selected'
     *
     *
     * Input parameters:
     *  - pathName is the full file path of the uploaded xlsform template excel file
     *
     * Output parameters:
     *  - a collection of error messages
     */
    public static function validateTypeOrOther($pathName): Collection
    {
        // initialise error messages collection
        $result = collect();

        // convert the uploaded excel file into a collection
        $collection = Excel::toCollection(new XlsformTemplateValidator, $pathName);

        // get type columns of all ODK variables from survey excel sheet
        $types = $collection['survey']->pluck('type');

        // check if any ODK variable with type "or_other"
        foreach ($types as $type) {
            if (Str::contains($type, 'or_other')) {
                $result->add('Type "or_other" is not supported by this platform. It is not recommended by the ODK team, as it does not support translation or choice filters. Please update your form to add an "other" option to your choice lists and a follow-up "enter the other response" question if required. For more information, see the <a href="https://docs.getodk.org/form-question-types/#including-other-as-a-choice" class="text-blue-800 underline">ODK documentation</a>.');

                break;
            }
        }

        return $result;
    }
}
