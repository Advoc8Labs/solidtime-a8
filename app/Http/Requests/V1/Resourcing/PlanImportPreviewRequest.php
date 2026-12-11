<?php

declare(strict_types=1);

namespace App\Http\Requests\V1\Resourcing;

use App\Http\Requests\V1\BaseFormRequest;
use App\Models\Organization;
use App\Service\Resourcing\PlanImportService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\In;

/**
 * @property Organization $organization Organization from model binding
 */
class PlanImportPreviewRequest extends BaseFormRequest
{
    use ResourcingRules;

    /**
     * Largest file or CSV text, in kilobytes.
     */
    public const int MAX_KILOBYTES = 1024;

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, array<string|ValidationRule|In>>
     */
    public function rules(): array
    {
        return [
            // Export of the sheet as a CSV (or TSV) file, or an XLSX file. At most 1 MB. Required without csv.
            'file' => [
                'nullable',
                'required_without:csv',
                'file',
                'extensions:csv,tsv,txt,xlsx',
                'max:'.self::MAX_KILOBYTES,
            ],
            // The CSV as text (e.g. pasted). At most 1 MB. Required without file.
            'csv' => [
                'nullable',
                'required_without:file',
                'string',
                'max:'.(self::MAX_KILOBYTES * 1024),
            ],
            // Order of numeric dates in the week headers, like 4/1/2027: mdy (default) or dmy
            'date_format' => [
                'nullable',
                'string',
                Rule::in([PlanImportService::DATE_FORMAT_MDY, PlanImportService::DATE_FORMAT_DMY]),
            ],
            // Week of the W1 column (any day of it, Y-m-d). Default: the start of the project.
            'first_week' => [
                'nullable',
                'date_format:Y-m-d',
            ],
        ];
    }

    public function getDateFormat(): string
    {
        $value = $this->input('date_format');

        return $value === PlanImportService::DATE_FORMAT_DMY ? PlanImportService::DATE_FORMAT_DMY : PlanImportService::DATE_FORMAT_MDY;
    }

    public function getFirstWeek(): ?Carbon
    {
        return $this->dateInput('first_week');
    }

    public function getUploadedFile(): ?UploadedFile
    {
        $file = $this->file('file');

        return $file instanceof UploadedFile ? $file : null;
    }

    public function isSpreadsheet(): bool
    {
        $file = $this->getUploadedFile();

        return $file !== null && strtolower($file->getClientOriginalExtension()) === 'xlsx';
    }

    /**
     * Text of the CSV, from the file or the csv field.
     */
    public function getCsv(): string
    {
        $file = $this->getUploadedFile();
        if ($file !== null) {
            return (string) $file->get();
        }

        return (string) $this->input('csv', '');
    }
}
