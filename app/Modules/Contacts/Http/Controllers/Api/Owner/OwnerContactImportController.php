<?php

namespace App\Modules\Contacts\Http\Controllers\Api\Owner;

use App\Http\Controllers\Controller;
use App\Modules\Contacts\Http\Requests\Api\Owner\OwnerImportMappingRequest;
use App\Modules\Contacts\Http\Requests\ImportCsvRequest;
use App\Modules\Contacts\Models\ContactImport;
use App\Modules\Contacts\Services\ContactImportService;
use App\Modules\Contacts\Services\ContactService;
use App\Modules\Shared\Traits\AnswersOwnerApi;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Contact files: read one, check its columns, then save the people in it. */
class OwnerContactImportController extends Controller
{
    use AnswersOwnerApi;

    public function __construct(protected ContactImportService $imports) {}

    public function history(Request $request, ContactService $contacts): JsonResponse
    {
        return $this->page(ContactImport::query()->where('workspace_id', $this->storeId($request))->latest('id')->paginate(20), $this->row(...), [
            'countries' => collect($contacts->countryOptions())->map(fn (array $option, string $code): array => ['code' => $code, 'label' => $option['label']])->values(),
        ]);
    }

    /** Reads the file and guesses its columns. Nothing is saved to contacts yet. */
    public function upload(ImportCsvRequest $request): JsonResponse
    {
        $result = $this->imports->parse($request->user(), $request->validated());

        return response()->json(['data' => [
            'id' => $result['import']->id,
            'file_name' => $result['import']->file_name,
            'total' => $result['total_rows'],
            'without_contact' => $result['invalid_rows'],
            'columns' => $result['columns'],
        ]]);
    }

    public function process(OwnerImportMappingRequest $request, string $workspace, int $import): JsonResponse
    {
        abort_unless($this->imports->show($import, $request->user())->status->value === 'pending', 422, __('This file was already imported. Upload it again to import it once more.'));
        $this->imports->process($import, array_map(strval(...), $request->validated('column_mapping')), $request->user());

        return $this->done(__('Import finished.'), $this->row($this->imports->show($import, $request->user()), withProblems: true));
    }

    public function show(Request $request, string $workspace, int $import): JsonResponse
    {
        return response()->json(['data' => $this->row($this->imports->show($import, $request->user()), withProblems: true)]);
    }

    /** @return array<string, mixed> */
    protected function row(ContactImport $import, int $index = 0, bool $withProblems = false): array
    {
        return [
            ...$import->only(['id', 'file_name']),
            'status' => $import->status->value,
            'total' => (int) $import->total_rows,
            'created' => (int) $import->created_rows,
            'updated' => (int) $import->updated_rows,
            'skipped' => (int) $import->skipped_rows,
            'failed' => (int) $import->failed_rows,
            'created_at' => $import->created_at?->toIso8601String(),
        ] + ($withProblems ? ['problems' => array_slice($import->errors ?? [], 0, 100)] : []);
    }
}
